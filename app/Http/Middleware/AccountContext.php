<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AccountContext
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->headers->has('X-Account-Context') && $request->header('X-Account-Context') !== (string) $request->user()?->id) {
            return response()->json([
                'code' => 'account_context_changed',
                'message' => 'Your account session changed. Reload before continuing.',
            ], 409);
        }

        return $next($request);
    }
}
