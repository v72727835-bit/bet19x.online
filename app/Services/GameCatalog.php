<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/** Looks up game titles / providers for bet history rows (logs only store the game id). */
class GameCatalog
{
    public static function lookup(): array
    {
        // iGaming API: names are remembered at launch / webhook time.
        $map = IGamingApi::knownGames();
        foreach ($map as $id => $g) {
            if (empty($g['title'])) {
                $map[$id]['title'] = $id;
            }
        }
        if (IGamingApi::enabled()) {
            return $map;
        }

        try {
            $games = Cache::remember('astech_games', 1800, fn () => app(AsTechApi::class)->games());
        } catch (\Throwable $e) {
            return $map;
        }

        foreach ($games as $g) {
            if (! empty($g['gameId'])) {
                $map[$g['gameId']] = ['title' => $g['title'] ?? $g['gameId'], 'provider' => $g['provider'] ?? ''];
            }
        }

        return $map;
    }
}
