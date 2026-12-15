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

        // DEC15-005: an applicant not yet verified by the Supply Office has no system access,
        // also for a session or token that existed before this rule.
        if ($user && method_exists($user, 'isLoginBlockedByVerification') && $user->isLoginBlockedByVerification()) {
            if ($token = $user->currentAccessToken()) {
                $token->delete();
            }
            if ($request->is('api/*')) {
                return response()->json(['message' => 'This account is waiting for Account Verification.'], 403);
            }
            if ($request->hasSession()) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            return redirect()
                ->route('login')
                ->withErrors(['email' => 'Your account is pending verification by the Supply Office. You can sign in after your account is approved.']);
        }

        return $next($request);
    }
}
