<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureAccountOpen
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->status === 'closed') {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            $publicImage = $request->isMethod('GET') && $request->is('api/v1/products/*/image');
            if (! $publicImage && ! $request->is('api/v1/bootstrap', 'api/v1/auth/*')) {
                return response()->json(['message' => 'This account is closed. Contact support.'], 401);
            }
        }

        return $next($request);
    }
}
