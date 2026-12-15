<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->is_active === false) {
            if ($token = $user->currentAccessToken()) {
                $token->delete();
            }

            if ($request->hasSession()) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            if ($request->is('api/*')) {
                return response()->json(['message' => 'This account is inactive.'], 403);
            }

            return redirect()
                ->route('login')
                ->withErrors(['email' => 'This account is inactive.']);
        }

        // DEC15-001: an account whose email address is not verified cannot use the system;
        // it is sent back to the verification code page.
        if ($user && method_exists($user, 'isAwaitingEmailVerification') && $user->isAwaitingEmailVerification()) {
            if ($token = $user->currentAccessToken()) {
                $token->delete();
            }
            if ($request->is('api/*')) {
                return response()->json(['message' => 'Verify your email address before using this account.'], 403);
            }
            if ($request->hasSession()) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
                $request->session()->put('registration_user_id', $user->id);
            }

            return redirect()->route('register.verify');
        }

        return $next($request);
    }
}
