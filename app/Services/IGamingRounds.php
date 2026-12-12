<?php

namespace App\Services;

use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Applies iGaming API rounds to player wallets: the bet is taken from the wallet and the
 * win is added. Each round is stored once in astech_bet_logs (transaction_id "ig_{roundId}")
 * and as wallet_transactions rows (game_bet / game_win), so admin sees every movement.
 *
 * Rounds reach us two ways, both safe to repeat:
 *  - the signed "round.settled" webhook (instant), and
 *  - sync(): pulls /v1/rounds with the API key, so nothing is missed if a webhook fails.
 */
class IGamingRounds
{
    /** Only rounds newer than this are pulled in by sync(). */
    private const SYNC_DAYS = 7;

    public function __construct(private IGamingApi $api)
    {
    }

    /**
     * @param  array  $r  id, playerId, gameId, gameName, currency, bet, win, providerRoundId
     * @return array ['ok'|'fail', balance|error, duplicate]
     */
    public function apply(array $r): array
    {
        $roundId = (string) ($r['id'] ?? '');
        $login = (string) ($r['playerId'] ?? '');
        $bet = round((float) ($r['bet'] ?? 0), 2);
        $win = round((float) ($r['win'] ?? 0), 2);
        $game = (string) ($r['gameId'] ?? '');
        $gameName = (string) ($r['gameName'] ?? '');
        $cur = strtoupper((string) ($r['currency'] ?? ''));
        $want = strtoupper((string) (IGamingApi::settings()['currency'] ?? 'INR'));

        if ($roundId === '' || $login === '') {
            return ['fail', 'roundId and playerId required', false];
        }
        if ($bet < 0 || $win < 0 || $bet > 10000000 || $win > 10000000) {
            return ['fail', 'Invalid amount', false];
        }
        if ($cur !== '' && $cur !== $want) {
            return ['fail', 'Currency mismatch', false];
        }
        IGamingApi::rememberGame($game, $gameName, '');

        $txn = 'ig_' . $roundId;
        $db = DB::connection((new Wallet)->getConnectionName());
        $canLog = WalletTransfer::ready();

        return $db->transaction(function () use ($db, $txn, $login, $bet, $win, $game, $gameName, $r, $want, $canLog) {
            $dup = $db->table('astech_bet_logs')->where('transaction_id', $txn)->first();
            if ($dup) {
                return ['ok', (float) $dup->balance_after, true];
            }
            $w = Wallet::where('user_id', $login)->lockForUpdate()->first();
            if (! $w) {
                return ['fail', 'Player not found', false];
            }

            $dep = (float) $w->deposit_balance;
            $wn = (float) $w->winnings_balance;
            $bal = round($dep + $wn, 2);
            // The round already happened at the game, so never go below zero.
            $take = round(min($bet, $bal), 2);
            $fromDep = round(min($dep, $take), 2);
            $fromWin = round($take - $fromDep, 2);
            $w->deposit_balance = round($dep - $fromDep, 2);
            $w->winnings_balance = round($wn - $fromWin + $win, 2);
            $w->save();
            $new = round((float) $w->deposit_balance + (float) $w->winnings_balance, 2);

            $db->table('astech_bet_logs')->insert([
                'transaction_id' => $txn, 'user_id' => $login, 'game_id' => $game,
                'round_id' => (string) ($r['providerRoundId'] ?? ''), 'bet' => $bet, 'win' => $win,
                'from_deposit' => $fromDep, 'from_winnings' => $fromWin,
                'balance_before' => $bal, 'balance_after' => $new,
                'currency' => $want, 'rolled_back' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            if ($canLog) {
                $label = $gameName !== '' ? $gameName : $game;
                if ($take > 0) {
                    WalletTransaction::create(['wallet_id' => $w->id, 'type' => 'game_bet', 'amount' => $take,
                        'description' => "Game bet: {$label}", 'reference_id' => $txn]);
                }
                if ($win > 0) {
                    WalletTransaction::create(['wallet_id' => $w->id, 'type' => 'game_win', 'amount' => $win,
                        'description' => "Game win: {$label}", 'reference_id' => $txn]);
                }
            }

            return ['ok', $new, false];
        });
    }

    /**
     * Pull recent rounds from the API and apply any we have not seen. Runs at most once
     * every few seconds across the site; errors are swallowed (the next call retries).
     * Returns how many new rounds were applied.
     */
    public function sync(bool $force = false): int
    {
        if (! IGamingApi::enabled()) {
            return 0;
        }
        if (! $force && ! Cache::add('igaming_sync_lock', 1, 5)) {
            return 0;
        }

        $applied = 0;
        $from = now()->subDays(self::SYNC_DAYS)->toIso8601String();
        try {
            for ($page = 1; $page <= 10; $page++) {
                $d = $this->api->call('GET', '/v1/rounds', ['from' => $from, 'page' => $page, 'limit' => 200]);
                $items = $d['items'] ?? [];
                if (! $items) {
                    break;
                }
                $txns = array_map(fn ($i) => 'ig_' . ($i['id'] ?? ''), $items);
                $seen = DB::connection((new Wallet)->getConnectionName())->table('astech_bet_logs')
                    ->whereIn('transaction_id', $txns)->pluck('transaction_id')->flip();
                // Oldest first, so wallet history reads in play order.
                foreach (array_reverse($items) as $i) {
                    if (isset($seen['ig_' . ($i['id'] ?? '')])) {
                        continue;
                    }
                    $res = $this->apply($i);
                    if ($res[0] === 'ok' && ! $res[2]) {
                        $applied++;
                    }
                }
                // Newest first from the API: a page that was fully known means we are caught up.
                if (count($seen) === count($items) || count($items) < 200) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return $applied;
    }
}
