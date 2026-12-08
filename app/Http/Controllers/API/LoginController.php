<?php

namespace App\Http\Controllers\API;

use App\Helper as Help;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuthService;
use App\Services\Security\AuthCookieService;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Laravel\Socialite\Facades\Socialite;

class LoginController extends Controller
{
    use ApiResponseTrait;

    protected const API_NAME = 'Authorizer';

    protected AuthService $authService;

    public function __construct(AuthService $authService)
    {
        $this->authService = $authService;
    }

    public function login(Request $request)
    {
        // Support both 'username' and 'email' parameters
        $identifier = $request->input('username') ?? $request->input('email');
        $password = $request->input('password');

        // Legacy contract: string message + status 422 (the frontend shows the message as-is).
        if ($identifier === null || $password === null) {
            return $this->legacyResponse(self::API_NAME, ['code' => 422, 'status' => 422, 'message' => 'Invalid Input'], 422);
        }

        // If email (contains @), check >= 7; if username, check >= 3.
        $isEmail = str_contains((string) $identifier, '@');
        $minIdentifierLength = $isEmail ? 7 : 3;

        if (strlen((string) $identifier) < $minIdentifierLength || strlen((string) $password) < 8) {
            return $this->legacyResponse(self::API_NAME, [
                'code' => 422,
                'status' => 422,
                'message' => 'Format email/username atau password tidak sesuai (password minimal 8 karakter)',
            ], 422);
        }

        $result = $this->authService->login($identifier, $password);

        if (!$result['success']) {
            // Legacy contract: code was the string "403".
            return $this->legacyResponse(self::API_NAME, ['code' => '403', 'message' => $result['message']], 403);
        }

        $user = $result['user'];

        // NOTE: the API is token based (api_token). The former
        // auth()->attempt($user->toArray()) call queried
        // "email_verified_at = '<ISO date>'" against an integer column and
        // crashed every login on PostgreSQL, so it has been removed.
        Help::setCookie('ssid', Hash::make($user->name));
        Help::updateUserLog(true, $user->id_user);

        $realToken = $result['data']['api_token'];
        $responseData = $result['data'];
        if (AuthCookieService::isCookieMode($request)) {
            $responseData['api_token'] = AuthCookieService::SENTINEL;
        }

        // api_token/name/email/img also at the top level: the current frontend reads them there.
        return $this->legacySuccessResponse(self::API_NAME, $responseData, 'Login successful')
            ->withCookie(AuthCookieService::makeCookie($realToken));
    }

    public function regis()
    {
        return view('test/register');
    }

    public function registerEmail(Request $request)
    {
        $result = $this->authService->register([
            'name' => $request->input('name'),
            'email' => $request->input('email'),
            'password' => $request->input('password'),
            'repassword' => $request->input('repassword'),
        ]);

        if (!$result['success']) {
            if ($result['code'] === 422) {
                return $this->legacyResponse(self::API_NAME, [
                    'code' => 422,
                    'status' => 422,
                    'message' => $result['message'],
                ], 422);
            }
            // Legacy contract: "password ga sama" was HTTP 200 with code 200.
            return $this->legacyResponse(self::API_NAME, ['code' => 200, 'message' => $result['message']], 200);
        }

        // Legacy contract: frontend expects plain text response `response.data == "check your email :)"`
        return response($result['message'], 200)->header('Content-Type', 'text/plain');
    }

    public function verifyEmail(Request $request, $token)
    {
        $result = $this->authService->verifyEmail($token);

        if (!$result['success']) {
            if ($result['message'] === 'wrong token') {
                return "wrong token";
            }
            return view($result['view'] ?? 'mail.false-verified');
        }

        return view($result['view'] ?? 'mail.true-verified');
    }

    public function createEmailVerifier(Request $request)
    {
        $user = User::where('api_token', $request->input('api_token'))->first();

        if (!$user) {
            return $this->unauthorizedResponse(self::API_NAME, 'User not found');
        }

        $this->authService->resendVerificationEmail($user);

        return $this->successResponse(self::API_NAME, null, 'Success, Check your E-Mail');
    }

    public function redirectToProvider()
    {
        $url = config('services.google.redirect') ?: url('/auth/callback');

        return Socialite::driver('google')
            ->redirectUrl($url)
            ->stateless()
            ->redirect();
    }

    public function handleProviderCallback(Request $request)
    {
        $redirectUrl = $this->authService->getOAuthRedirectUrl();

        if ($request->filled('error')) {
            $signInUrl = rtrim(config('app-settings.frontend_url', 'https://arabic-go.com'), '/') . '/sign-in?oauth_error=cancelled';
            return redirect()->away($signInUrl);
        }

        try {
            $callbackUrl = config('services.google.redirect') ?: url('/auth/callback');
            $oauthUser = Socialite::driver('google')
                ->redirectUrl($callbackUrl)
                ->stateless()
                ->user();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Google OAuth callback failed: ' . $e->getMessage());
            $signInUrl = rtrim(config('app-settings.frontend_url', 'https://arabic-go.com'), '/') . '/sign-in?oauth_error=failed';
            return redirect()->away($signInUrl);
        }

        $result = $this->authService->handleOAuthLogin($oauthUser);

        if (!$result['success']) {
            $signInUrl = rtrim(config('app-settings.frontend_url', 'https://arabic-go.com'), '/') . '/sign-in?oauth_error=failed';
            return redirect()->away($signInUrl);
        }

        $user = $result['user'];

        Help::updateUserLog(true, $user->id_user);

        // auth()->attempt($user->toArray()) removed - see login() above.
        Help::setCookie('ssid', Hash::make($user->name));

        $cookie = AuthCookieService::makeCookie($result['data']['api_token']);

        // Legacy flow (default): the current frontend reads the credentials from the query
        // string, exactly like the Laravel 8 version's auto-submitted GET form did.
        if (config('app-settings.oauth.legacy_redirect', true)) {
            return redirect()->away($redirectUrl . '?' . http_build_query([
                'api_token' => $result['data']['api_token'],
                'name' => $result['data']['name'],
                'email' => $result['data']['email'],
                'img' => $result['data']['img'],
            ]))->withCookie($cookie);
        }

        // SECURITY FIX: Use secure token exchange instead of passing credentials in URL
        // Generate a short-lived exchange code
        $exchangeCode = \Illuminate\Support\Str::random(64);
        \Illuminate\Support\Facades\Cache::put(
            "oauth_exchange:{$exchangeCode}",
            [
                'api_token' => $result['data']['api_token'],
                'name' => $result['data']['name'],
                'email' => $result['data']['email'],
                'img' => $result['data']['img'],
            ],
            now()->addMinutes(5)
        );

        // Only pass the exchange code in URL, not sensitive data
        return redirect()->away($redirectUrl . '?code=' . $exchangeCode)->withCookie($cookie);
    }

    /**
     * Exchange OAuth code for user data.
     * SECURITY: This endpoint allows the frontend to securely retrieve user data
     * using the exchange code instead of receiving it via URL parameters.
     */
    public function exchangeOAuthCode(Request $request)
    {
        $code = $request->input('code');

        if (empty($code) || strlen($code) !== 64) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid exchange code'
            ], 401);
        }

        $data = \Illuminate\Support\Facades\Cache::pull("oauth_exchange:{$code}");

        if (!$data) {
            return response()->json([
                'success' => false,
                'message' => 'Exchange code expired or invalid'
            ], 401);
        }

        $realToken = $data['api_token'] ?? null;
        if (AuthCookieService::isCookieMode($request) && isset($data['api_token'])) {
            $data['api_token'] = AuthCookieService::SENTINEL;
        }

        $response = response()->json([
            'success' => true,
            'data' => $data
        ]);

        if (is_string($realToken) && $realToken !== '') {
            $response->withCookie(AuthCookieService::makeCookie($realToken));
        }

        return $response;
    }

    /**
     * Migrate an existing localStorage token into an httpOnly cookie.
     */
    public function establishSession(Request $request)
    {
        $token = $request->input('api_token');

        if (!AuthCookieService::isValidTokenFormat($token)) {
            return response()->json([
                'code' => 401,
                'message' => 'Invalid Token! Access Prohibited',
            ], 401);
        }

        $user = $this->authService->resolveUserFromToken(trim($token));

        if ($user === null) {
            return response()->json([
                'code' => 401,
                'message' => 'Invalid Token! Access Prohibited',
            ], 401);
        }

        return response()->json([
            'code' => 200,
            'message' => 'Session established',
        ], 200)->withCookie(AuthCookieService::makeCookie($user->api_token));
    }

    /**
     * Expire the httpOnly auth cookie.
     */
    public function logout()
    {
        return response()->json([
            'code' => 200,
            'message' => 'Logged out',
        ], 200)->withCookie(AuthCookieService::expireCookie());
    }
}
