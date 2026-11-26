<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\SessionIdentity;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class VerifySessionIdentity
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('api/v1/*', 'auth/google/*', 'broadcasting/auth', 'email/change/*', 'email/verify/*') || $request->is('api/v1/auth/login', 'api/v1/auth/admin/login', 'api/v1/auth/register', 'api/v1/auth/forgot-password', 'api/v1/auth/reset-password')) {
            return $next($request);
        }
        if ($request->hasSession() && $request->user()) {
            $user = User::find($request->user()->getAuthIdentifier());
            $stored = $request->session()->get(SessionIdentity::KEY);
            if (! $user || ! is_string($stored) || ! hash_equals(SessionIdentity::fingerprint($user), $stored) || ! SessionIdentity::authorized($request->session(), $user)) {
                SessionIdentity::revoke($request->session());
                Auth::guard('web')->logoutCurrentDevice();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                throw new AuthenticationException('Your session has expired. Sign in again to continue.');
            }
            Auth::guard('web')->setUser($user);
        }

        return $next($request);
    }
}
