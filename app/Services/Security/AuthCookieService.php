<?php

namespace App\Services\Security;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

class AuthCookieService
{
    public const COOKIE_NAME = 'ag_token';
    public const SENTINEL = 'cookie';
    public const AUTH_MODE_HEADER = 'X-Auth-Mode';

    public static function isValidTokenFormat(mixed $token): bool
    {
        return is_string($token) && preg_match('/^[a-f0-9]{64}$/i', trim($token)) === 1;
    }

    public static function extractValidCookieToken(Request $request): ?string
    {
        $cookieToken = $request->cookie(self::COOKIE_NAME);

        if (!self::isValidTokenFormat($cookieToken)) {
            return null;
        }

        return trim($cookieToken);
    }

    public static function isCookieMode(Request $request): bool
    {
        return strtolower(trim((string) $request->header(self::AUTH_MODE_HEADER))) === self::SENTINEL;
    }

    public static function makeCookie(string $token): Cookie
    {
        $minutes = max(1, (int) config('app-settings.auth_cookie.minutes', 43200));

        return Cookie::create(
            name: self::COOKIE_NAME,
            value: $token,
            expire: time() + ($minutes * 60),
            path: '/',
            domain: null,
            secure: (bool) config('app-settings.auth_cookie.secure', true),
            httpOnly: true,
            raw: false,
            sameSite: Cookie::SAMESITE_STRICT,
        );
    }

    public static function expireCookie(): Cookie
    {
        return Cookie::create(
            name: self::COOKIE_NAME,
            value: '',
            expire: 1,
            path: '/',
            domain: null,
            secure: (bool) config('app-settings.auth_cookie.secure', true),
            httpOnly: true,
            raw: false,
            sameSite: Cookie::SAMESITE_STRICT,
        );
    }
}
