<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\IGamingApi;
use Illuminate\Http\Request;

/** Admin -> Game API: paste the iGaming API key/secret (no server .env edit needed). */
class GameApiController extends Controller
{
    public function index(IGamingApi $api)
    {
        $s = IGamingApi::settings();
        $status = null;
        if (IGamingApi::enabled()) {
            try {
                $games = $api->games([], 1, 1);
                $status = ['ok' => true, 'text' => 'Connected. ' . number_format((int) ($games['total'] ?? 0)) . ' games available.'];
            } catch (\Throwable $e) {
                $status = ['ok' => false, 'text' => 'Not connected: ' . $e->getMessage()];
            }
        }

        return view('admin.game-api.index', [
            'enabled' => IGamingApi::enabled(),
            'on' => (bool) ($s['enabled'] ?? true),
            'baseUrl' => $s['base_url'] ?? '',
            'key' => $s['key'] ?? '',
            'hasSecret' => ! empty($s['secret']),
            'hasWebhookSecret' => ! empty($s['webhook_secret']),
            'currency' => $s['currency'] ?? 'INR',
            'callbackUrl' => url('/api/igaming/webhook'),
            'status' => $status,
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'base_url' => 'required|url|max:200',
            'key' => 'nullable|string|max:120',
            'secret' => 'nullable|string|max:200',
            'webhook_secret' => 'nullable|string|max:200',
            'currency' => 'required|string|min:3|max:5',
        ]);
        $file = IGamingApi::settingsFile();
        $old = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $new = [
            'enabled' => $request->boolean('enabled'),
            'base_url' => rtrim($data['base_url'], '/'),
            'key' => trim((string) ($data['key'] ?? '')),
            // Blank secret fields keep the saved value.
            'secret' => trim((string) ($data['secret'] ?? '')) ?: ($old['secret'] ?? ''),
            'webhook_secret' => trim((string) ($data['webhook_secret'] ?? '')) ?: ($old['webhook_secret'] ?? ''),
            'currency' => strtoupper($data['currency']),
        ];
        IGamingApi::saveSettings($new);
        AuditLog::record('Settings', 'Game API', 'Updated iGaming API settings (key ' . $new['key'] . ')');

        return back()->with('status', 'Game API settings saved.');
    }
}
