<?php

namespace App\Http\Middleware;

use App\Helper;
use App\Models\User;
use App\Services\Security\AuthCookieService;
use Closure;
use Illuminate\Http\Request;

class CheckApiToken
{
    /**
     * Handle an incoming request.
     * Validates API token from either Bearer header or request input.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        // SECURITY: Prefer Bearer token from Authorization header
        $token = $this->extractToken($request);

        if (empty($token)) {
            return $this->unauthorizedResponse('No authentication token provided');
        }

        // Validate token format (should be SHA256 hash - 64 hex characters)
        if (!$this->isValidTokenFormat($token)) {
            return $this->unauthorizedResponse('Invalid token format');
        }

        $user = User::where('api_token', $token)->first();

        if ($user === null) {
            return $this->unauthorizedResponse('Invalid or expired token');
        }

        // Store user in request for later use.
        // SECURITY: controllers look the user up again via input('api_token').
        // When the token arrived only as a Bearer header that input was null,
        // and where('api_token', null) became "api_token IS NULL", resolving
        // to an arbitrary staff account. Always expose the verified token.
        $request->merge([
            'api_token' => $token,
            'authenticated_user' => $user,
        ]);
        $request->setUserResolver(fn() => $user);

        // Throttled: at most one activity row per user per window (see Helper::touchUserActivity).
        Helper::touchUserActivity($user->id_user);

        return $next($request);
    }

    /**
     * Extract token from request (Bearer header preferred, then ag_token cookie, then input)
     */
    private function extractToken(Request $request): ?string
    {
        // First, try Bearer token from Authorization header (preferred)
        $bearerToken = $request->bearerToken();
        if (!empty($bearerToken)) {
            return trim($bearerToken);
        }

        // Next, try the httpOnly ag_token cookie
        $cookieToken = AuthCookieService::extractValidCookieToken($request);
        if ($cookieToken !== null) {
            return $cookieToken;
        }

        // Fallback to request input for backward compatibility
        $inputToken = $request->input('api_token');
        if (!empty($inputToken)) {
            return trim($inputToken);
        }

        return null;
    }

    /**
     * Validate token format (SHA256 = 64 hex characters)
     */
    private function isValidTokenFormat(string $token): bool
    {
        return AuthCookieService::isValidTokenFormat($token);
    }

    /**
     * Return unauthorized response
     */
    private function unauthorizedResponse(string $reason): \Illuminate\Http\JsonResponse
    {
        // Legacy contract: the frontend expects this exact message for every token failure.
        // The specific reason goes to the 'reason' field instead.
        return response()->json([
            'title' => config('app-settings.api.title_prefix', 'E - Syakl') . ' | Auth API',
            'code' => 401,
            'message' => 'Invalid Token! Access Prohibited',
            'reason' => $reason,
        ], 401);
    }
}
