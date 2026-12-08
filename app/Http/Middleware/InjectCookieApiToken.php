<?php

namespace App\Http\Middleware;

use App\Services\Security\AuthCookieService;
use Closure;
use Illuminate\Http\Request;

class InjectCookieApiToken
{
    /**
     * Merge the valid httpOnly auth cookie token into request input before routing
     * so public routes and controllers reading input('api_token') receive it.
     */
    public function handle(Request $request, Closure $next)
    {
        // /auth/session migrates a real body token into a fresh cookie, so a stale cookie must not override it.
        if (!$request->is('auth/session', 'v2/auth/session')) {
            $cookieToken = AuthCookieService::extractValidCookieToken($request);

            if ($cookieToken !== null) {
                $request->merge([
                    'api_token' => $cookieToken,
                ]);
            }
        }

        return $next($request);
    }
}
