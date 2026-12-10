<?php
/*
 | iGaming API (https://igameingapi.live) - our own game API.
 | When it has a key, it replaces AS Tech for the game list, game launch and wallet updates.
 |
 | Keys come from .env (IGAMING_*) or from Admin -> Game API (saved in storage/app/igaming.json,
 | which wins over .env). Never commit keys to the repo.
 */
return [
    'base_url'       => env('IGAMING_BASE_URL', 'https://igameingapi.live/backend'),
    'key'            => env('IGAMING_API_KEY'),
    'secret'         => env('IGAMING_API_SECRET'),
    'webhook_secret' => env('IGAMING_WEBHOOK_SECRET'),
    'currency'       => env('IGAMING_CURRENCY', 'INR'),
    'language'       => env('IGAMING_LANGUAGE', 'en'),
    'return_url'     => env('IGAMING_RETURN_URL', env('ASTECH_EXIT_URL', 'https://bet19x.online/games')),
];
