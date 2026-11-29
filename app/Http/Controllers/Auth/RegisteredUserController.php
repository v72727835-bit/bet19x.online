<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use App\Models\Wallet;
use Illuminate\View\View;

class RegisteredUserController extends Controller
{
    /**
     * Display the registration view.
     */
    public function create(): View
    {
        return view('auth.register');
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ]);

        // Joining needs a valid referral code (an active agent's code). No code, no account.
        $code = trim((string) ($request->input('ref') ?: $request->session()->get('ref_code') ?: $request->cookie('bx_ref')));
        if ($code === '') {
            throw ValidationException::withMessages(['ref' => 'Referral code zaroori hai. Apne agent se code lekar daalo.']);
        }
        $referrer = \App\Models\Agent::findByReferralCode($code);
        if (! $referrer) {
            throw ValidationException::withMessages(['ref' => 'Ye referral code galat hai ya active nahi hai. Sahi code daalo.']);
        }

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'agent_id' => $referrer?->id,
        ]);
        $request->session()->forget('ref_code');

        Wallet::create(['user_id' => $user->id]);

        event(new Registered($user));

        Auth::login($user);

        return redirect(route('dashboard', absolute: false));
    }
}
