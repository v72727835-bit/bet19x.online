<?php

namespace Tests\Feature;

use App\Models\Wallet;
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

    public function test_without_key_site_falls_back_to_astech(): void
    {
        config(['igaming.key' => null]);
        $this->assertFalse(\App\Services\IGamingApi::enabled());
    }
}
