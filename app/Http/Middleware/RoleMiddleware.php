<?php
namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class RoleMiddleware
{
    public function handle(Request $request, Closure $next, string ...$roles): mixed
    {
        if (!Auth::check()) {
            abort(403, 'Unauthorized');
        }

        if (self::allows(Auth::user(), $roles)) {
            return $next($request);
        }

        abort(403, 'Unauthorized');
    }

    /** Does the user have any of the required roles? (Also used to validate Back links.) */
    public static function allows(User $user, array $roles): bool
    {
        foreach ($roles as $role) {
            if ($role === 'custodian' && $user->isCustodian()) {
                return true;
            }

            if ($role === 'admin' && $user->hasRole('admin')) {
                return true;
            }

            if ($role === 'system_admin' && $user->isSystemAdmin()) {
                return true;
            }

            if ($role === 'supply_office' && $user->isSupplyOffice()) {
                return true;
            }

            if ($role === 'requestor' && $user->isRequestee()) {
                return true;
            }

            if ($user->hasRole($role)) {
                return true;
            }
        }

        return false;
    }
}
