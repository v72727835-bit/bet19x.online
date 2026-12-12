<?php

use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('dashboard');
});

// Android app (APK) download
Route::get('/app/download', [App\Http\Controllers\AppDownloadController::class, 'download'])->middleware('throttle:30,1')->name('app.download');

// PWA manifest (dynamic so the name follows the site settings)
Route::get('/manifest.webmanifest', function () {
    $name = \App\Models\SiteSetting::first()?->site_name ?: 'BET19X';
    return response()->json([
        'name' => $name,
        'short_name' => \Illuminate\Support\Str::limit($name, 12, ''),
        'description' => 'Slots, live casino, crash and card games.',
        'id' => '/',
        'start_url' => '/dashboard?source=pwa',
        'scope' => '/',
        'display' => 'standalone',
        'orientation' => 'any',
        'background_color' => '#14070f',
        'theme_color' => '#14070f',
        'lang' => 'en',
        'icons' => [
            ['src' => '/icons/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
            ['src' => '/icons/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
            ['src' => '/icons/icon-maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
        ],
        'shortcuts' => [
            ['name' => 'Deposit', 'url' => '/wallet/deposit', 'icons' => [['src' => '/icons/icon-96.png', 'sizes' => '96x96']]],
            ['name' => 'Wallet', 'url' => '/wallet', 'icons' => [['src' => '/icons/icon-96.png', 'sizes' => '96x96']]],
        ],
    ], 200, ['Content-Type' => 'application/manifest+json'], JSON_UNESCAPED_SLASHES);
})->name('pwa.manifest');

// Agent referral link: remember the code for 30 days, then send to sign-up
Route::get('/r/{code}', function (\Illuminate\Http\Request $request, string $code) {
    $agent = App\Models\Agent::findByReferralCode($code);
    if (! $agent) {
        return redirect()->route('register');
    }
    $request->session()->put('ref_code', $agent->referralCode());

    return redirect()->route('register', ['ref' => $agent->referralCode()])
        ->withCookie(cookie('bx_ref', $agent->referralCode(), 60 * 24 * 30));
})->name('referral');

Route::get('/dashboard', function () {
    return view('dashboard');
})->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // Wallet routes
    Route::get('/wallet', [App\Http\Controllers\WalletController::class, 'index'])->name('wallet.index');
    Route::get('/wallet/deposit', [App\Http\Controllers\WalletController::class, 'deposit'])->name('wallet.deposit');
    Route::post('/wallet/deposit', [App\Http\Controllers\WalletController::class, 'storeDeposit'])->name('wallet.deposit.store');
    Route::get('/wallet/withdraw', [App\Http\Controllers\WalletController::class, 'withdraw'])->name('wallet.withdraw');
    Route::post('/wallet/withdraw', [App\Http\Controllers\WalletController::class, 'storeWithdraw'])->name('wallet.withdraw.store');

    // Send money to another player
    Route::get('/wallet/transfer', [App\Http\Controllers\WalletController::class, 'transfer'])->name('wallet.transfer');
    Route::get('/wallet/transfer/lookup', [App\Http\Controllers\WalletController::class, 'transferLookup'])->middleware('throttle:30,1')->name('wallet.transfer.lookup');
    Route::post('/wallet/transfer', [App\Http\Controllers\WalletController::class, 'storeTransfer'])->middleware('throttle:10,1')->name('wallet.transfer.store');
    // Send money to an agent by its agent code
    Route::get('/wallet/transfer-agent/lookup', [App\Http\Controllers\WalletController::class, 'agentLookup'])->middleware('throttle:30,1')->name('wallet.transfer.agent.lookup');
    Route::post('/wallet/transfer-agent', [App\Http\Controllers\WalletController::class, 'storeAgentTransfer'])->middleware('throttle:10,1')->name('wallet.transfer.agent');

    // Bet history (every game round the player played)
    Route::get('/bets', [App\Http\Controllers\BetHistoryController::class, 'index'])->name('bets.index');

    // Live support chat
    Route::get('/support/messages', [App\Http\Controllers\SupportChatController::class, 'messages'])->name('support.messages');
    Route::post('/support/messages', [App\Http\Controllers\SupportChatController::class, 'send'])
        ->middleware('throttle:20,1')->name('support.send');

    // Admin "login as user": return to the admin panel
    Route::post('/impersonation/leave', [App\Http\Controllers\Admin\UserManagementController::class, 'leaveImpersonation'])->name('impersonation.leave');
});

require __DIR__.'/auth.php';

Route::prefix('admin')->name('admin.')->group(function () {
    Route::middleware('guest:admin')->group(function () {
        Route::get('/login', [App\Http\Controllers\Admin\Auth\AdminLoginController::class, 'showLoginForm'])->name('login');
        Route::post('/login', [App\Http\Controllers\Admin\Auth\AdminLoginController::class, 'login']);

        Route::get('/forgot-password', [App\Http\Controllers\Admin\Auth\AdminForgotPasswordController::class, 'showLinkRequestForm'])->name('password.request');
        Route::post('/forgot-password', [App\Http\Controllers\Admin\Auth\AdminForgotPasswordController::class, 'sendResetLinkEmail'])->name('password.email');

        Route::get('/reset-password/{token}', [App\Http\Controllers\Admin\Auth\AdminResetPasswordController::class, 'showResetForm'])->name('password.reset');
        Route::post('/reset-password', [App\Http\Controllers\Admin\Auth\AdminResetPasswordController::class, 'reset'])->name('password.update');
    });

    Route::post('/logout', [App\Http\Controllers\Admin\Auth\AdminLoginController::class, 'logout'])->name('logout');

});

// ---- AS Tech games integration ----
// Browsing the catalogue is public; launching a game needs a login.
Route::get('/games', function (\Illuminate\Http\Request $request) {
    $qs = $request->getQueryString();
    return redirect('/dashboard' . ($qs ? '?' . $qs : '') . '#ag-root');
})->name('astech.games');
Route::middleware('throttle:60,1')->group(function () {
    Route::get('/games/list', [App\Http\Controllers\AsTechController::class, 'gameList'])->name('astech.list');
    Route::get('/games/meta', [App\Http\Controllers\AsTechController::class, 'gameMeta'])->name('astech.meta');
});
Route::get('/games/launch/{gameId}', [App\Http\Controllers\AsTechController::class, 'launch'])
    ->middleware('auth')->name('astech.launch');
Route::post('/api/astech/callback', [App\Http\Controllers\AsTechController::class, 'callback'])
    ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class]);
// ---- iGaming API (our own game API) round webhooks ----
Route::post('/api/igaming/webhook', [App\Http\Controllers\IGamingController::class, 'webhook'])
    ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class]);
Route::get('/games/return/{gameId}', [App\Http\Controllers\IGamingController::class, 'returned'])
    ->middleware('auth')->name('igaming.return');
Route::get('/games/wallet', [App\Http\Controllers\IGamingController::class, 'wallet'])
    ->middleware(['auth', 'throttle:30,1'])->name('igaming.wallet');
// ---- Agent panel (master agents / agents / sub-agents) ----
Route::prefix('agent')->name('agent.')->group(function () {
    Route::middleware('guest:agent')->group(function () {
        Route::get('/login', [App\Http\Controllers\Agent\AgentAuthController::class, 'showLogin'])->name('login');
        Route::post('/login', [App\Http\Controllers\Agent\AgentAuthController::class, 'login'])->name('login.submit');
    });
    Route::middleware(['auth:agent', 'agent.active'])->group(function () {
        Route::get('/', fn () => redirect()->route('agent.dashboard'));
        Route::get('/dashboard', [App\Http\Controllers\Agent\AgentPanelController::class, 'dashboard'])->name('dashboard');
        Route::get('/players', [App\Http\Controllers\Agent\AgentPanelController::class, 'players'])->name('players');
        Route::get('/bets', [App\Http\Controllers\Agent\AgentPanelController::class, 'bets'])->name('bets');
        Route::get('/deposits', [App\Http\Controllers\Agent\AgentPanelController::class, 'deposits'])->name('deposits');
        Route::get('/withdrawals', [App\Http\Controllers\Agent\AgentPanelController::class, 'withdrawals'])->name('withdrawals');
        Route::get('/agents', [App\Http\Controllers\Agent\AgentPanelController::class, 'agents'])->name('agents');
        Route::get('/profit-loss', [App\Http\Controllers\Agent\AgentPanelController::class, 'profitLoss'])->name('profit-loss');
        Route::get('/transfer', [App\Http\Controllers\Agent\AgentPanelController::class, 'transferForm'])->name('transfer');
        Route::post('/transfer', [App\Http\Controllers\Agent\AgentPanelController::class, 'transfer'])->middleware('throttle:20,1')->name('transfer.store');
        Route::get('/transfer-agent/lookup', [App\Http\Controllers\Agent\AgentPanelController::class, 'agentLookup'])->middleware('throttle:30,1')->name('transfer.agent.lookup');
        Route::post('/transfer-agent', [App\Http\Controllers\Agent\AgentPanelController::class, 'transferToAgent'])->middleware('throttle:20,1')->name('transfer.agent');
        Route::get('/transfer-user/lookup', [App\Http\Controllers\Agent\AgentPanelController::class, 'userLookup'])->middleware('throttle:30,1')->name('transfer.user.lookup');
        Route::post('/transfer-user', [App\Http\Controllers\Agent\AgentPanelController::class, 'transferToUser'])->middleware('throttle:20,1')->name('transfer.user');
        Route::post('/agents', [App\Http\Controllers\Agent\AgentPanelController::class, 'storeAgent'])->name('agents.store');
        Route::post('/agents/{child}/update', [App\Http\Controllers\Agent\AgentPanelController::class, 'updateAgent'])->name('agents.update');
        Route::post('/agents/{child}/toggle', [App\Http\Controllers\Agent\AgentPanelController::class, 'toggleAgent'])->name('agents.toggle');
        Route::post('/logout', [App\Http\Controllers\Agent\AgentAuthController::class, 'logout'])->name('logout');
    });
});

require __DIR__.'/admin.php';
