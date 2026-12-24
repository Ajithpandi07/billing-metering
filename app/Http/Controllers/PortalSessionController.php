<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PortalSessionController extends Controller
{
    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate(['email' => 'required|email|max:255', 'password' => 'required|string|max:255']);
        if (! Auth::attempt($credentials + ['merchant_id' => fn ($q) => $q->whereNotNull('merchant_id')])) {
            throw ValidationException::withMessages(['email' => 'Check your email and password.']);
        }
        $request->session()->regenerate();

        return redirect($request->user()->customer_id === null ? '/portal/dashboard' : '/portal');
    }

    /** Rotating the customer token immediately invalidates its previous value. */
    public function token(Request $request): RedirectResponse
    {
        abort_unless($request->user()->customer_id, 403);
        $token = Str::random(64);
        $request->user()->forceFill(['token_digest' => hash('sha256', $token)])->save();

        return redirect('/portal')->with('new_token', $token);
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    }
}
