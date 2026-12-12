<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="referrer" content="no-referrer-when-downgrade">
    <title>{{ $title }} - {{ config('app.name', 'BET19X') }}</title>
    <style>
        html,body{margin:0;height:100%;background:#000;overflow:hidden}
        .bar{position:fixed;top:0;left:0;right:0;height:44px;display:flex;align-items:center;gap:10px;padding:0 12px;background:#14070f;color:#f2c14e;font:700 14px system-ui,sans-serif;z-index:2}
        .bar a{color:#f2c14e;text-decoration:none;border:1px solid #f2c14e55;border-radius:8px;padding:5px 10px}
        iframe{position:fixed;top:44px;left:0;width:100%;height:calc(100% - 44px);border:0;background:#000}
    </style>
</head>
<body>
    <div class="bar"><a href="{{ url('/dashboard') }}">&larr; Back</a><span>{{ config('app.name', 'BET19X') }}</span>@if(!empty($walletUrl))<span style="margin-left:auto">Wallet: ₹<b id="wbal">{{ $balance ?? '' }}</b></span>@endif</div>
    <iframe src="{{ $gameUrl }}" allow="autoplay; fullscreen; clipboard-write; payment" allowfullscreen referrerpolicy="no-referrer-when-downgrade"></iframe>
    @if(!empty($walletUrl))
    <script>
    (function () {
        var el = document.getElementById('wbal');
        function tick() {
            fetch(@json($walletUrl), { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (d) { if (d && d.formatted) el.textContent = d.formatted; })
                .catch(function () {});
        }
        setInterval(tick, 10000);
    })();
    </script>
    @endif
</body>
</html>
