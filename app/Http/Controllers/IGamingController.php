<?php

namespace App\Http\Controllers;

use App\Models\Wallet;
use App\Services\IGamingApi;
use App\Services\IGamingRounds;
use Illuminate\Http\Request;

/**
 * Webhooks from our iGaming API. Each finished round arrives as a signed
 * "round.settled" event; we take the bet from the player's wallet and add the win.
 * Rounds are stored in astech_bet_logs (transaction_id "ig_{roundId}") so the
 * existing bet history / reports keep working. Same round twice = applied once.
 */
class IGamingController extends Controller
{
    public function webhook(Request $request, IGamingApi $api, IGamingRounds $rounds)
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
        try {
            $r = $rounds->apply([
                'id' => $d['roundId'] ?? '', 'playerId' => $d['playerId'] ?? '', 'gameId' => $d['gameId'] ?? '',
                'gameName' => $d['gameName'] ?? '', 'currency' => $d['currency'] ?? '',
                'bet' => $d['betAmount'] ?? 0, 'win' => $d['winAmount'] ?? 0, 'providerRoundId' => $d['providerRoundId'] ?? '',
            ]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['ok' => false, 'error' => 'Server error'], 500); // API retries later
        }

        if ($r[0] !== 'ok') {
            // Bad data / unknown player: ack (200) so the API does not retry forever.
            $code = in_array($r[1], ['Invalid amount', 'Currency mismatch', 'roundId and playerId required'], true) ? 422 : 200;

            return response()->json(['ok' => false, 'error' => $r[1]], $code);
        }

        return response()->json(['ok' => true, 'balance' => $r[1], 'duplicate' => $r[2]]);
    }

    /** Player's live balance (pulls new rounds first). Polled by the game page. */
    public function wallet(Request $request, IGamingRounds $rounds)
    {
        $rounds->sync();
        $w = Wallet::where('user_id', (string) $request->user()->id)->first();
        $bal = $w ? round((float) $w->deposit_balance + (float) $w->winnings_balance, 2) : 0.0;

        return response()->json(['balance' => $bal, 'formatted' => number_format($bal, 2)])
            ->withHeaders(['Cache-Control' => 'no-store']);
    }

    /** Player came back from a game: cash out transfer-wallet games, then go to the dashboard. */
    public function returned(Request $request, IGamingApi $api, string $gameId)
    {
        $uid = (string) $request->user()->id;
        if (IGamingApi::enabled() && IGamingApi::openTransferGame($uid) === $gameId) {
            $amount = $api->cashout($uid, $gameId);
            if ($amount > 0) {
                return redirect('/dashboard')->with('status', '₹' . number_format($amount, 2) . ' game se wallet mein wapas aa gaye.');
            }
        }

        return redirect('/dashboard');
    }
}
