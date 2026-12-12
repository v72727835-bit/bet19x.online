<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class IGamingApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'igaming.base_url' => 'https://api.test/backend',
            'igaming.key' => 'pk_test',
            'igaming.secret' => 'sk_test',
            'igaming.webhook_secret' => 'whsec_test',
            'igaming.currency' => 'INR',
        ]);
    }

    private function hook(array $payload, ?string $sig = null, ?int $ts = null)
    {
        $raw = json_encode($payload);
        $ts ??= time();
        $sig ??= hash_hmac('sha256', $ts . '.' . $raw, 'whsec_test');

        return $this->call('POST', '/api/igaming/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBHOOK_TIMESTAMP' => (string) $ts,
            'HTTP_X_WEBHOOK_SIGNATURE' => $sig,
            'HTTP_X_WEBHOOK_EVENT' => $payload['event'] ?? '',
        ], $raw);
    }

    private function round(string $id, float $bet, float $win): array
    {
        return ['event' => 'round.settled', 'data' => [
            'roundId' => $id, 'providerRoundId' => 'p' . $id, 'playerId' => '7', 'gameId' => 'jili-fortune-gems-1',
            'gameName' => 'Fortune Gems', 'currency' => 'INR', 'betAmount' => $bet, 'winAmount' => $win,
        ]];
    }

    public function test_game_list_comes_from_igaming_api_and_is_signed(): void
    {
        Http::fake(['api.test/*' => Http::response(['ok' => true, 'data' => [
            'items' => [['id' => 'jili-fortune-gems-1', 'name' => 'Fortune Gems', 'provider' => 'JILI', 'category' => 'slots', 'thumbnail' => 'https://img/x.png']],
            'page' => 1, 'limit' => 36, 'total' => 1,
        ]])]);

        $this->getJson('/games/list?provider=JILI')
            ->assertOk()
            ->assertJson(['total' => 1, 'data' => [['id' => 'jili-fortune-gems-1', 'title' => 'Fortune Gems', 'provider' => 'JILI', 'img' => 'https://img/x.png']]]);

        Http::assertSent(function ($req) {
            $ts = $req->header('X-Timestamp')[0];

            return str_starts_with($req->url(), 'https://api.test/backend/v1/games?')
                && str_contains($req->url(), 'provider=JILI')
                && $req->header('X-Api-Key')[0] === 'pk_test'
                && $req->header('X-Signature')[0] === hash_hmac('sha256', $ts . '.', 'sk_test');
        });
    }

    public function test_meta_lists_providers_and_categories(): void
    {
        Http::fake([
            'api.test/backend/v1/providers*' => Http::response(['ok' => true, 'data' => [
                ['name' => 'JILI', 'games' => 120, 'categories' => ['slots'], 'logo' => 'https://img/jili.png'],
                ['name' => 'Evolution', 'games' => 300, 'categories' => ['live'], 'logo' => ''],
            ]]),
            'api.test/backend/v1/games*' => Http::response(['ok' => true, 'data' => ['items' => [], 'page' => 1, 'limit' => 1, 'total' => 5]]),
        ]);

        $this->getJson('/games/meta')
            ->assertOk()
            ->assertJsonPath('provider_order', ['Evolution', 'JILI'])
            ->assertJsonPath('provider_info.JILI.logo', 'https://img/jili.png')
            ->assertJsonPath('categories.slots', 5);
    }

    public function test_round_webhook_updates_wallet_once(): void
    {
        Wallet::create(['user_id' => 7, 'deposit_balance' => 100, 'winnings_balance' => 50]);

        $this->hook($this->round('r1', 120, 30))->assertOk()->assertJson(['ok' => true, 'balance' => 60]);
        $this->hook($this->round('r1', 120, 30))->assertOk()->assertJson(['ok' => true, 'duplicate' => true]);

        $w = Wallet::where('user_id', 7)->first();
        $this->assertEquals(0, (float) $w->deposit_balance);
        $this->assertEquals(60, (float) $w->winnings_balance);
        $this->assertDatabaseHas('astech_bet_logs', ['transaction_id' => 'ig_r1', 'bet' => 120, 'win' => 30], 'tenant');
    }

    public function test_bad_or_old_signature_is_rejected(): void
    {
        Wallet::create(['user_id' => 7, 'deposit_balance' => 100, 'winnings_balance' => 0]);
        $this->hook($this->round('r2', 10, 0), 'deadbeef')->assertStatus(401);
        $p = $this->round('r3', 10, 0);
        $old = time() - 3600;
        $this->hook($p, hash_hmac('sha256', $old . '.' . json_encode($p), 'whsec_test'), $old)->assertStatus(401);
        $this->assertEquals(100, (float) Wallet::where('user_id', 7)->first()->deposit_balance);
    }

    public function test_ping_is_acknowledged(): void
    {
        $this->hook(['event' => 'ping', 'data' => ['message' => 'Test webhook']])->assertOk()->assertJson(['ok' => true]);
    }

    public function test_round_webhook_writes_wallet_transactions(): void
    {
        $w = Wallet::create(['user_id' => 7, 'deposit_balance' => 100, 'winnings_balance' => 0]);
        $this->hook($this->round('r9', 40, 25))->assertOk();
        $this->assertDatabaseHas('wallet_transactions', ['wallet_id' => $w->id, 'type' => 'game_bet', 'amount' => 40, 'reference_id' => 'ig_r9'], 'tenant');
        $this->assertDatabaseHas('wallet_transactions', ['wallet_id' => $w->id, 'type' => 'game_win', 'amount' => 25, 'reference_id' => 'ig_r9'], 'tenant');
        $this->assertEquals(2, WalletTransaction::count());
    }

    public function test_sync_pulls_missed_rounds_once(): void
    {
        Wallet::create(['user_id' => 7, 'deposit_balance' => 100, 'winnings_balance' => 0]);
        Http::fake(['api.test/backend/v1/rounds*' => Http::response(['ok' => true, 'data' => ['items' => [
            ['id' => 'a2', 'playerId' => '7', 'gameId' => 'g1', 'gameName' => 'Gems', 'currency' => 'INR', 'bet' => 10, 'win' => 0],
            ['id' => 'a1', 'playerId' => '7', 'gameId' => 'g1', 'gameName' => 'Gems', 'currency' => 'INR', 'bet' => 20, 'win' => 50],
        ], 'page' => 1, 'limit' => 200, 'total' => 2]])]);

        $sync = app(\App\Services\IGamingRounds::class);
        $this->assertSame(2, $sync->sync(true));
        $this->assertSame(0, $sync->sync(true)); // already applied
        // the same round arriving later by webhook is not applied again
        $this->hook(['event' => 'round.settled', 'data' => ['roundId' => 'a1', 'playerId' => '7', 'currency' => 'INR', 'betAmount' => 20, 'winAmount' => 50]])
            ->assertJson(['duplicate' => true]);

        $w = Wallet::where('user_id', 7)->first();
        $this->assertEquals(120, (float) $w->deposit_balance + (float) $w->winnings_balance);
    }

    public function test_launch_needs_wallet_balance(): void
    {
        Http::fake(['api.test/backend/v1/rounds*' => Http::response(['ok' => true, 'data' => ['items' => [], 'total' => 0]]),
                    'api.test/backend/v1/game/launch' => Http::response(['ok' => true, 'data' => ['launchUrl' => 'https://game.test/play', 'game' => ['id' => 'g1', 'name' => 'Gems', 'provider' => 'JILI']]])]);
        $u = User::create(['name' => 'P', 'email' => uniqid() . '@p.com', 'password' => 'x']);

        $this->actingAs($u)->get('/games/launch/g1')->assertRedirect('/dashboard#ag-root');
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/v1/game/launch'));

        Wallet::where('user_id', $u->id)->update(['deposit_balance' => 250]);
        $this->actingAs($u)->get('/games/launch/g1')->assertOk()->assertSee('https://game.test/play', false)->assertSee('250.00');
        Http::assertSent(fn ($r) => str_contains($r->url(), '/v1/game/launch') && $r['balance'] == 250);
    }

    public function test_9wicket_reopen_keeps_chips_and_return_cashes_out(): void
    {
        $u = User::create(['name' => 'P', 'email' => uniqid() . '@p.com', 'password' => 'x']);
        Wallet::create(['user_id' => $u->id, 'deposit_balance' => 1980, 'winnings_balance' => 0]);
        $rounds = [];
        $launch = function ($credited) use (&$rounds, $u) {
            if ($credited > 0) {
                $rounds[] = ['id' => 'in1', 'playerId' => (string) $u->id, 'gameId' => '9w', 'gameName' => '9Wicket', 'currency' => 'INR', 'bet' => $credited, 'win' => 0];
            }
            return Http::response(['ok' => true, 'data' => ['launchUrl' => 'https://9w.test/play', 'openMode' => 'tab',
                'transfer' => ['credited' => $credited, 'chips' => 1980], 'game' => ['id' => '9w', 'name' => '9Wicket', 'provider' => '9wickets']]]);
        };
        $n = 0;
        Http::fake(function ($req) use (&$rounds, &$n, $launch, $u) {
            if (str_contains($req->url(), '/v1/rounds')) {
                return Http::response(['ok' => true, 'data' => ['items' => array_reverse($rounds), 'total' => count($rounds)]]);
            }
            if (str_contains($req->url(), '/v1/game/launch')) {
                return $launch($n++ === 0 ? 1980 : 0);
            }
            if (str_contains($req->url(), '/v1/game/cashout')) {
                $rounds[] = ['id' => 'out1', 'playerId' => (string) $u->id, 'gameId' => '9w', 'gameName' => '9Wicket', 'currency' => 'INR', 'bet' => 0, 'win' => 1500];
                return Http::response(['ok' => true, 'data' => ['amount' => 1500, 'chips' => 0, 'transferWallet' => true]]);
            }
            return Http::response(['ok' => false], 404);
        });
        $bal = fn () => (float) Wallet::where('user_id', $u->id)->first()->deposit_balance + (float) Wallet::where('user_id', $u->id)->first()->winnings_balance;

        $this->actingAs($u)->get('/games/launch/9w')->assertRedirect('https://9w.test/play');
        $this->assertEquals(0, $bal()); // 1980 moved into 9Wicket

        // Re-open with wallet 0: allowed (chips are inside), nothing taken again
        $this->actingAs($u)->get('/games/launch/9w')->assertRedirect('https://9w.test/play');
        $this->assertEquals(0, $bal());
        Http::assertSent(fn ($r) => str_contains($r->url(), '/v1/game/launch') && $r['returnUrl'] === url('/games/return/9w'));

        // Player comes back: remaining 1500 returns to the wallet
        $this->actingAs($u)->get('/games/return/9w')->assertRedirect('/dashboard');
        $this->assertEquals(1500, $bal());
        $this->assertNull(\App\Services\IGamingApi::openTransferGame((string) $u->id));
    }

    public function test_without_key_site_falls_back_to_astech(): void
    {
        config(['igaming.key' => null]);
        $this->assertFalse(\App\Services\IGamingApi::enabled());
    }
}
