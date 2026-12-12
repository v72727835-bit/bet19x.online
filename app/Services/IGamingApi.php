<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Client for our own game API, iGaming API (https://igameingapi.live).
 *
 * Every /v1 call is signed: X-Api-Key, X-Timestamp (unix seconds) and
 * X-Signature = hex HMAC-SHA256(secret, "{timestamp}.{rawBody}") (empty body for GET).
 * Rounds come back as signed "round.settled" webhooks (see IGamingController).
 */
class IGamingApi
{
    public const CATEGORIES = ['slots', 'live', 'sports', 'table', 'crash', 'fishing', 'lottery', 'other'];

    /** Settings saved from Admin -> Game API win over .env. */
    public static function settings(): array
    {
        $saved = [];
        $file = self::settingsFile();
        if (is_file($file)) {
            $saved = json_decode((string) file_get_contents($file), true) ?: [];
        }
        $cfg = config('igaming', []);
        foreach (['base_url', 'key', 'secret', 'webhook_secret', 'currency'] as $k) {
            if (! empty($saved[$k])) {
                $cfg[$k] = $saved[$k];
            }
        }
        if (array_key_exists('enabled', $saved)) {
            $cfg['enabled'] = (bool) $saved['enabled'];
        }

        return $cfg;
    }

    public static function settingsFile(): string
    {
        return storage_path('app/igaming.json');
    }

    public static function saveSettings(array $data): void
    {
        $file = self::settingsFile();
        @mkdir(dirname($file), 0775, true);
        file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        @chmod($file, 0600);
        self::flushCache();
    }

    public static function flushCache(): void
    {
        Cache::forget('igaming_meta');
        Cache::increment('igaming_ver');
    }

    /** On when it has a key + secret and is not switched off. Otherwise the site falls back to AS Tech. */
    public static function enabled(): bool
    {
        $s = self::settings();

        return ($s['enabled'] ?? true) && ! empty($s['key']) && ! empty($s['secret']);
    }

    public function sign(string $timestamp, string $body, ?string $secret = null): string
    {
        return hash_hmac('sha256', $timestamp . '.' . $body, (string) ($secret ?? self::settings()['secret']));
    }

    public function call(string $method, string $path, array $query = [], ?array $body = null): array
    {
        $s = self::settings();
        $raw = $body === null ? '' : json_encode($body, JSON_UNESCAPED_SLASHES);
        $ts = (string) time();
        $url = rtrim((string) $s['base_url'], '/') . $path . ($query ? '?' . http_build_query($query) : '');

        $req = Http::timeout(20)->acceptJson()->withHeaders([
            'X-Api-Key' => (string) $s['key'],
            'X-Timestamp' => $ts,
            'X-Signature' => $this->sign($ts, $raw, (string) $s['secret']),
        ]);
        $res = $body === null ? $req->send($method, $url) : $req->withBody($raw, 'application/json')->send($method, $url);

        $json = $res->json();
        if (! is_array($json) || empty($json['ok'])) {
            throw new \RuntimeException($json['error']['message'] ?? ('Game API error HTTP ' . $res->status()));
        }

        return $json['data'] ?? [];
    }

    /** One page of games: ['items' => [...], 'total' => n]. Cached 5 minutes per query. */
    public function games(array $filters, int $page, int $limit): array
    {
        $q = array_filter([
            'q' => $filters['q'] ?? null,
            'provider' => $filters['provider'] ?? null,
            'category' => $filters['category'] ?? null,
        ], fn ($v) => $v !== null && $v !== '') + ['page' => $page, 'limit' => $limit];
        $key = 'igaming_games:' . Cache::get('igaming_ver', 0) . ':' . md5(json_encode($q));

        return Cache::remember($key, 300, fn () => $this->call('GET', '/v1/games', $q));
    }

    /** Providers with game counts, categories and logo. */
    public function providers(): array
    {
        return $this->call('GET', '/v1/providers');
    }

    /** Game counts per category (categories with no games are left out). */
    public function categoryCounts(): array
    {
        $out = [];
        foreach (self::CATEGORIES as $c) {
            $n = (int) ($this->games(['category' => $c], 1, 1)['total'] ?? 0);
            if ($n > 0) {
                $out[$c] = $n;
            }
        }
        arsort($out);

        return $out;
    }

    public function launch(string $playerId, string $gameId, float $balance, ?string $nickname = null): array
    {
        $s = self::settings();
        $body = [
            'playerId' => $playerId,
            'balance' => round(max(0, $balance), 2),
            'currency' => (string) ($s['currency'] ?? 'INR'),
            'gameId' => $gameId,
            'language' => (string) ($s['language'] ?? 'en'),
        ];
        // Where the player lands after leaving the game. Some games (9Wicket) need a
        // plain URL with no "?" query, so default to our dashboard.
        // Where the player lands after leaving the game: our return page cashes out
        // transfer-wallet games (9Wicket) and then shows the dashboard. No "?" allowed.
        $body['returnUrl'] = url('/games/return/' . rawurlencode($gameId));
        if ($nickname) {
            $body['nickname'] = mb_substr($nickname, 0, 40);
        }

        return $this->call('POST', '/v1/game/launch', [], $body);
    }

    /**
     * Transfer-wallet games (9Wicket): bring the player's chips back to the site wallet.
     * The API records them as a win round; we apply it right away. Returns the amount.
     */
    public function cashout(string $playerId, string $gameId): float
    {
        try {
            $d = $this->call('POST', '/v1/game/cashout', [], ['playerId' => $playerId, 'gameId' => $gameId]);
        } catch (\Throwable $e) {
            report($e);

            return 0.0; // keep it marked open; we try again next time
        }
        self::setOpenTransferGame($playerId, null);
        app(IGamingRounds::class)->sync(true);

        return (float) ($d['amount'] ?? 0);
    }

    public static function openTransferGame(string $playerId): ?string
    {
        return Cache::get('igaming_transfer:' . $playerId);
    }

    public static function setOpenTransferGame(string $playerId, ?string $gameId): void
    {
        $gameId === null ? Cache::forget('igaming_transfer:' . $playerId) : Cache::forever('igaming_transfer:' . $playerId, $gameId);
    }

    /** Webhook check: hex HMAC-SHA256(webhookSecret, "{timestamp}.{rawBody}"), max 10 minutes old. */
    public function verifyWebhook(string $raw, string $timestamp, string $signature): bool
    {
        $secret = (string) (self::settings()['webhook_secret'] ?? '');
        if ($secret === '' || $signature === '' || ! ctype_digit($timestamp)) {
            return false;
        }
        if (abs(time() - (int) $timestamp) > 600) {
            return false;
        }

        return hash_equals($this->sign($timestamp, $raw, $secret), strtolower(trim($signature)));
    }

    /** Remember a game's title/provider so bet history can show names (game ids are slugs). */
    public static function rememberGame(string $id, string $title, string $provider): void
    {
        if ($id === '' || $title === '') {
            return;
        }
        $names = Cache::get('igaming_game_names', []);
        $provider = $provider !== '' ? $provider : (string) ($names[$id]['provider'] ?? '');
        if (($names[$id]['title'] ?? null) === $title && ($names[$id]['provider'] ?? '') === $provider) {
            return;
        }
        unset($names[$id]);
        $names[$id] = ['title' => $title, 'provider' => $provider];
        if (count($names) > 5000) {
            $names = array_slice($names, -5000, null, true);
        }
        Cache::forever('igaming_game_names', $names);
    }

    public static function knownGames(): array
    {
        return Cache::get('igaming_game_names', []);
    }
}
