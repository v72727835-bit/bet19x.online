<x-admin-layout title="Game API">
    <div class="fx-card p-4 mb-4">
        <p class="text-sm">
            Games ab hamare <b>iGaming API</b> se aate hain. Yahan API key, secret aur webhook secret daaliye
            (iGaming API panel &rarr; API keys / Settings se milenge). Key na ho to site purane AS Tech API par chalti hai.
        </p>
        @if($status)
            <p class="text-sm mt-3" style="color: {{ $status['ok'] ? 'var(--fx-green, #22c55e)' : 'var(--fx-red, #ef4444)' }};">{{ $status['text'] }}</p>
        @elseif(! $enabled)
            <p class="text-sm mt-3 fx-muted">Abhi iGaming API band hai (key/secret nahi hai ya switch off hai).</p>
        @endif
    </div>

    <form method="POST" action="{{ route('admin.game-api.update') }}" class="fx-card p-4 space-y-4" autocomplete="off">
        @csrf
        <label class="flex items-center gap-2 text-sm">
            <input type="checkbox" name="enabled" value="1" @checked($on)> iGaming API use karein
        </label>
        <div>
            <label class="text-sm fx-muted">API base URL</label>
            <input class="fx-input w-full" name="base_url" value="{{ old('base_url', $baseUrl) }}" required>
        </div>
        <div>
            <label class="text-sm fx-muted">API key (pk_...)</label>
            <input class="fx-input w-full" name="key" value="{{ old('key', $key) }}">
        </div>
        <div>
            <label class="text-sm fx-muted">API secret (sk_...) {{ $hasSecret ? '· saved, khaali chhodein to wahi rahega' : '' }}</label>
            <input class="fx-input w-full" type="password" name="secret" value="">
        </div>
        <div>
            <label class="text-sm fx-muted">Webhook secret (whsec_...) {{ $hasWebhookSecret ? '· saved, khaali chhodein to wahi rahega' : '' }}</label>
            <input class="fx-input w-full" type="password" name="webhook_secret" value="">
        </div>
        <div>
            <label class="text-sm fx-muted">Currency</label>
            <input class="fx-input w-32" name="currency" value="{{ old('currency', $currency) }}" required>
        </div>
        <div class="text-sm fx-muted">
            iGaming API panel &rarr; Settings &rarr; Callback URL mein ye daaliye:
            <code style="user-select: all;">{{ $callbackUrl }}</code>
        </div>
        <button class="fx-btn text-sm">Save</button>
    </form>
</x-admin-layout>
