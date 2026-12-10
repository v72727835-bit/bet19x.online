<?php

namespace App\Http\Controllers;

use App\Models\Wallet;
use App\Services\IGamingApi;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Webhooks from our iGaming API. Each finished round arrives as a signed
 * "round.settled" event; we take the bet from the player's wallet and add the win.
 * Rounds are stored in astech_bet_logs (transaction_id "ig_{roundId}") so the
 * existing bet history / reports keep working. Same round twice = applied once.
 */
class IGamingController extends Controller
{
    public function webhook(Request $request, IGamingApi $api)
    {
        $raw = $request->getContent();
        $ok = $api->verifyWebhook($raw,
            (string) $request->header('X-Webhook-Timestamp'),
            (string) $request->header('X-Webhook-Signature'));
        if (! $ok) {
            return response()->json(['ok' => false, 'error' => 'Invalid signature'], 401);
        }

        $p = json_decode($raw, true);
        if (! is_array($p)) {
            return response()->json(['ok' => false, 'error' => 'Invalid JSON'], 400);
        }
        $event = (string) ($p['event'] ?? $request->header('X-Webhook-Event', ''));
        if ($event !== 'round.settled') {
            return response()->json(['ok' => true, 'ignored' => $event]); // e.g. "ping" test
        }

        $d = (array) ($p['data'] ?? []);
        $roundId = (string) ($d['roundId'] ?? '');
        $login = (string) ($d['playerId'] ?? '');
        $bet = round((float) ($d['betAmount'] ?? 0), 2);
        $win = round((float) ($d['winAmount'] ?? 0), 2);
        $cur = strtoupper((string) ($d['currency'] ?? ''));
        $game = (string) ($d['gameId'] ?? '');
        if ($roundId === '' || $login === '') {
            return response()->json(['ok' => false, 'error' => 'roundId and playerId required'], 422);
        }
        if ($bet < 0 || $win < 0 || $bet > 10000000 || $win > 10000000) {
            return response()->json(['ok' => false, 'error' => 'Invalid amount'], 422);
        }
        $want = strtoupper((string) (IGamingApi::settings()['currency'] ?? 'INR'));
        if ($cur !== '' && $cur !== $want) {
            return response()->json(['ok' => false, 'error' => 'Currency mismatch'], 422);
        }
        IGamingApi::rememberGame($game, (string) ($d['gameName'] ?? ''), '');

        $txn = 'ig_' . $roundId;
        $db = DB::connection((new Wallet)->getConnectionName());
        try {
            $r = $db->transaction(function () use ($db, $txn, $login, $bet, $win, $game, $d, $want) {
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
                    'round_id' => (string) ($d['providerRoundId'] ?? ''), 'bet' => $bet, 'win' => $win,
                    'from_deposit' => $fromDep, 'from_winnings' => $fromWin,
                    'balance_before' => $bal, 'balance_after' => $new,
                    'currency' => $want, 'rolled_back' => 0,
                    'created_at' => now(), 'updated_at' => now(),
                ]);

                return ['ok', $new, false];
            });
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['ok' => false, 'error' => 'Server error'], 500); // API retries later
        }

        if ($r[0] !== 'ok') {
            // Unknown player: ack so the API does not retry forever.
            return response()->json(['ok' => false, 'error' => $r[1]]);
        }

        return response()->json(['ok' => true, 'balance' => $r[1], 'duplicate' => $r[2]]);
    }
}
