<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Security\AuthCookieService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

class CookieAuthTest extends TestCase
{
    use DatabaseTransactions;

    private static int $ipSequence = 1;

    private User $student;
    private User $otherStudent;
    private string $token;
    private string $otherToken;
    private int $blogId;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('bahasa')->insertOrIgnore([
            'id_bahasa' => 1,
            'bahasa' => 'Bahasa Indonesia',
        ]);

        $now = time();
        $this->token = hash('sha256', 'cookie-auth-student-' . uniqid());
        $this->otherToken = hash('sha256', 'cookie-auth-other-' . uniqid());

        $userId = DB::table('user')->insertGetId([
            'id_bahasa' => 1,
            'name' => 'Cookie Student',
            'email' => 'cookie.student.' . uniqid() . '@mail.test',
            'password' => Hash::make('Secret123!'),
            'email_verified_at' => $now,
            'api_token' => $this->token,
            'type' => 'student',
            'created_at' => $now,
            'updated_at' => $now,
        ], 'id_user');
        $this->student = User::findOrFail($userId);

        $otherId = DB::table('user')->insertGetId([
            'id_bahasa' => 1,
            'name' => 'Other Student',
            'email' => 'cookie.other.' . uniqid() . '@mail.test',
            'password' => Hash::make('Secret123!'),
            'email_verified_at' => $now,
            'api_token' => $this->otherToken,
            'type' => 'student',
            'created_at' => $now,
            'updated_at' => $now,
        ], 'id_user');
        $this->otherStudent = User::findOrFail($otherId);

        $this->blogId = DB::table('blog')->insertGetId([
            'owner' => $this->student->id_user,
            'id_bahasa' => 1,
            'image' => 'blog.png',
            'title' => 'Cookie Blog',
            'content' => '<p>Body</p>',
            'category' => 'General',
            'status' => 'publish',
            'created_at' => $now,
            'updated_at' => $now,
        ], 'id_blog');

        DB::table('comment')->insert([
            'owner' => $this->student->id_user,
            'commented' => 'blog',
            'id_commented' => $this->blogId,
            'content' => '<p>Cookie user comment</p>',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function nextIp(): array
    {
        $seq = self::$ipSequence++;

        return [
            'REMOTE_ADDR' => sprintf('10.40.%d.%d', intdiv($seq, 250), ($seq % 250) + 1),
        ];
    }

    private function findCookie($response, string $name = AuthCookieService::COOKIE_NAME): ?Cookie
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $name) {
                return $cookie;
            }
        }

        return null;
    }

    #[Test]
    public function login_sets_ag_token_cookie_with_expected_attributes_and_respects_x_auth_mode(): void
    {
        config(['app-settings.auth_cookie.secure' => true, 'app-settings.auth_cookie.minutes' => 43200]);

        // Without X-Auth-Mode header: real token returned in JSON + cookie set.
        $legacyResponse = $this->withServerVariables($this->nextIp())
            ->postJson('/login', [
                'email' => $this->student->email,
                'password' => 'Secret123!',
            ]);

        $legacyResponse->assertStatus(200);
        $this->assertSame($this->token, $legacyResponse->json('api_token'));
        $this->assertSame($this->token, $legacyResponse->json('data.api_token'));

        $cookie = $this->findCookie($legacyResponse);
        $this->assertNotNull($cookie);
        $this->assertSame($this->token, $cookie->getValue());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertTrue($cookie->isSecure());
        $this->assertSame(Cookie::SAMESITE_STRICT, $cookie->getSameSite());
        $this->assertSame('/', $cookie->getPath());
        $this->assertNull($cookie->getDomain());

        // With X-Auth-Mode: cookie on /v2/login + secure=false config override.
        config(['app-settings.auth_cookie.secure' => false]);
        $cookieModeResponse = $this->withServerVariables($this->nextIp())
            ->withHeader('X-Auth-Mode', 'cookie')
            ->postJson('/v2/login', [
                'email' => $this->student->email,
                'password' => 'Secret123!',
            ]);

        $cookieModeResponse->assertStatus(200);
        $this->assertSame('cookie', $cookieModeResponse->json('api_token'));
        $this->assertSame('cookie', $cookieModeResponse->json('data.api_token'));
        $this->assertSame($this->student->email, $cookieModeResponse->json('email'));
        $this->assertSame($this->student->email, $cookieModeResponse->json('data.email'));

        $cookie2 = $this->findCookie($cookieModeResponse);
        $this->assertNotNull($cookie2);
        $this->assertSame($this->token, $cookie2->getValue());
        $this->assertFalse($cookie2->isSecure());
    }

    #[Test]
    public function google_oauth_callback_and_exchange_set_unencrypted_cookie_and_respect_x_auth_mode(): void
    {
        // Legacy redirect mode sets unencrypted ag_token cookie.
        config(['app-settings.oauth.legacy_redirect' => true, 'app-settings.frontend_url' => 'https://arabic-go.com']);

        Socialite::shouldReceive('driver')
            ->with('google')
            ->twice()
            ->andReturnSelf();
        Socialite::shouldReceive('redirectUrl')->twice()->andReturnSelf();
        Socialite::shouldReceive('stateless')->twice()->andReturnSelf();
        Socialite::shouldReceive('user')->twice()->andReturn((object) [
            'id' => 'google-123',
            'name' => $this->student->name,
            'email' => $this->student->email,
            'avatar_original' => null,
        ]);

        $legacyCallback = $this->withServerVariables($this->nextIp())->get('/auth/callback');
        $legacyCallback->assertStatus(302);
        $this->assertStringContainsString('api_token=' . $this->token, (string) $legacyCallback->headers->get('Location'));

        $legacyCookie = $this->findCookie($legacyCallback);
        $this->assertNotNull($legacyCookie);
        $this->assertSame($this->token, $legacyCookie->getValue());
        $this->assertTrue($legacyCookie->isHttpOnly());
        $this->assertSame(Cookie::SAMESITE_STRICT, $legacyCookie->getSameSite());

        // Code mode sets cookie on redirect and on POST /auth/exchange.
        config(['app-settings.oauth.legacy_redirect' => false]);
        $codeCallback = $this->withServerVariables($this->nextIp())->get('/auth/callback');
        $codeCallback->assertStatus(302);

        $location = (string) $codeCallback->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertArrayHasKey('code', $query);
        $this->assertArrayNotHasKey('api_token', $query);

        $codeCookie = $this->findCookie($codeCallback);
        $this->assertNotNull($codeCookie);
        $this->assertSame($this->token, $codeCookie->getValue());

        // Exchange with X-Auth-Mode: cookie masks data.api_token as "cookie" and sets cookie.
        $exchangeCookieMode = $this->withServerVariables($this->nextIp())
            ->withHeader('X-Auth-Mode', 'cookie')
            ->postJson('/auth/exchange', ['code' => $query['code']]);

        $exchangeCookieMode->assertStatus(200)
            ->assertJson([
                'success' => true,
                'data' => [
                    'api_token' => 'cookie',
                    'email' => $this->student->email,
                ],
            ]);

        $exchangeCookie = $this->findCookie($exchangeCookieMode);
        $this->assertNotNull($exchangeCookie);
        $this->assertSame($this->token, $exchangeCookie->getValue());

        // Exchange without X-Auth-Mode keeps real api_token in data.
        $this->flushHeaders();
        $plainCode = Str::random(64);
        Cache::put("oauth_exchange:{$plainCode}", [
            'api_token' => $this->token,
            'name' => $this->student->name,
            'email' => $this->student->email,
            'img' => 'user.png',
        ], now()->addMinutes(5));

        $exchangePlain = $this->withServerVariables($this->nextIp())
            ->postJson('/v2/auth/exchange', ['code' => $plainCode]);

        $exchangePlain->assertStatus(200)
            ->assertJson([
                'success' => true,
                'data' => ['api_token' => $this->token],
            ]);
        $this->assertNotNull($this->findCookie($exchangePlain));
    }

    #[Test]
    public function protected_route_with_sentinel_and_cookie_resolves_cookie_user_and_cookie_beats_body_token(): void
    {
        // Sentinel + cookie -> authenticates cookie user.
        $sentinelResponse = $this->withServerVariables($this->nextIp())
            ->withCredentials()
            ->withUnencryptedCookie(AuthCookieService::COOKIE_NAME, $this->token)
            ->postJson('/profile', ['api_token' => 'cookie']);

        $sentinelResponse->assertStatus(200);
        $this->assertSame($this->student->email, $sentinelResponse->json('data.my-profile.email'));

        // Cookie beats a different valid token in body/query.
        $overrideResponse = $this->withServerVariables($this->nextIp())
            ->withCredentials()
            ->withUnencryptedCookie(AuthCookieService::COOKIE_NAME, $this->token)
            ->postJson('/profile', ['api_token' => $this->otherToken]);

        $overrideResponse->assertStatus(200);
        $this->assertSame($this->student->email, $overrideResponse->json('data.my-profile.email'));

        // Bearer header beats cookie per CheckApiToken order (Bearer -> cookie -> input).
        $bearerResponse = $this->withServerVariables($this->nextIp())
            ->withCredentials()
            ->withUnencryptedCookie(AuthCookieService::COOKIE_NAME, $this->token)
            ->withHeader('Authorization', 'Bearer ' . $this->otherToken)
            ->postJson('/profile', ['api_token' => 'cookie']);

        $bearerResponse->assertStatus(200);
        $this->assertSame($this->otherStudent->email, $bearerResponse->json('data.my-profile.email'));
    }

    #[Test]
    public function protected_route_with_sentinel_and_no_cookie_returns_401(): void
    {
        $noCookieResponse = $this->withServerVariables($this->nextIp())
            ->postJson('/profile', ['api_token' => 'cookie']);

        $noCookieResponse->assertStatus(401)
            ->assertJson([
                'code' => 401,
                'message' => 'Invalid Token! Access Prohibited',
            ]);
    }

    #[Test]
    public function auth_session_migrates_valid_token_and_rejects_invalid_or_missing_tokens(): void
    {
        $valid = $this->withServerVariables($this->nextIp())
            ->postJson('/auth/session', ['api_token' => $this->token]);

        $valid->assertStatus(200)
            ->assertExactJson(['code' => 200, 'message' => 'Session established']);

        $cookie = $this->findCookie($valid);
        $this->assertNotNull($cookie);
        $this->assertSame($this->token, $cookie->getValue());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame(Cookie::SAMESITE_STRICT, $cookie->getSameSite());

        // Even if an old stale cookie is present, /auth/session uses the body token.
        $withStaleCookie = $this->withServerVariables($this->nextIp())
            ->withCredentials()
            ->withUnencryptedCookie(AuthCookieService::COOKIE_NAME, $this->otherToken)
            ->postJson('/v2/auth/session', ['api_token' => $this->token]);

        $withStaleCookie->assertStatus(200);
        $this->assertSame($this->token, $this->findCookie($withStaleCookie)?->getValue());

        // Sentinel / invalid format / unknown token / missing -> 401 with no cookie.
        foreach (['cookie', 'short', hash('sha256', 'nonexistent'), ''] as $badToken) {
            $badResponse = $this->withServerVariables($this->nextIp())
                ->postJson('/auth/session', ['api_token' => $badToken]);

            $badResponse->assertStatus(401);
            $this->assertNull($this->findCookie($badResponse));
        }

        $missingResponse = $this->withServerVariables($this->nextIp())
            ->postJson('/auth/session', []);
        $missingResponse->assertStatus(401);
        $this->assertNull($this->findCookie($missingResponse));
    }

    #[Test]
    public function logout_expires_cookie_with_or_without_existing_cookie(): void
    {
        $withCookie = $this->withServerVariables($this->nextIp())
            ->withUnencryptedCookie(AuthCookieService::COOKIE_NAME, $this->token)
            ->postJson('/logout');

        $withCookie->assertStatus(200)
            ->assertExactJson(['code' => 200, 'message' => 'Logged out']);

        $expiredCookie = $this->findCookie($withCookie);
        $this->assertNotNull($expiredCookie);
        $this->assertSame('', (string) $expiredCookie->getValue());
        $this->assertLessThan(time(), $expiredCookie->getExpiresTime());
        $this->assertTrue($expiredCookie->isHttpOnly());
        $this->assertSame(Cookie::SAMESITE_STRICT, $expiredCookie->getSameSite());

        $withoutCookie = $this->withServerVariables($this->nextIp())
            ->postJson('/v2/logout');

        $withoutCookie->assertStatus(200)
            ->assertExactJson(['code' => 200, 'message' => 'Logged out']);
        $this->assertNotNull($this->findCookie($withoutCookie));
    }

    #[Test]
    public function cors_preflight_from_allowed_origin_returns_credentials_and_allows_x_auth_mode(): void
    {
        $preflight = $this->withServerVariables($this->nextIp())
            ->withHeaders([
                'Origin' => 'https://arabic-go.com',
                'Access-Control-Request-Method' => 'POST',
                'Access-Control-Request-Headers' => 'content-type, x-auth-mode',
            ])
            ->options('/login');

        $preflight->assertStatus(204);
        $this->assertSame('true', $preflight->headers->get('Access-Control-Allow-Credentials'));
        $this->assertSame('https://arabic-go.com', $preflight->headers->get('Access-Control-Allow-Origin'));
        $this->assertStringContainsString('x-auth-mode', strtolower((string) $preflight->headers->get('Access-Control-Allow-Headers')));
    }

    #[Test]
    public function cors_preflight_caches_max_age_for_allowed_origin_and_rejects_disallowed_origin(): void
    {
        $allowedPreflight = $this->withServerVariables($this->nextIp())
            ->options('/blog/' . $this->blogId, [], [
                'Origin' => 'https://arabic-go.com',
                'Access-Control-Request-Method' => 'GET',
                'Access-Control-Request-Headers' => 'x-auth-mode',
            ]);

        $allowedPreflight->assertStatus(204);
        $this->assertSame('7200', $allowedPreflight->headers->get('Access-Control-Max-Age'));
        $this->assertSame('https://arabic-go.com', $allowedPreflight->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame('true', $allowedPreflight->headers->get('Access-Control-Allow-Credentials'));

        $evilPreflight = $this->withServerVariables($this->nextIp())
            ->options('/blog/' . $this->blogId, [], [
                'Origin' => 'https://evil.example',
                'Access-Control-Request-Method' => 'GET',
                'Access-Control-Request-Headers' => 'x-auth-mode',
            ]);

        $this->assertNull($evilPreflight->headers->get('Access-Control-Allow-Origin'));
    }

    #[Test]
    public function public_route_sees_cookie_user_even_with_sentinel_or_no_query_token(): void
    {
        // Without cookie: is_commented is false.
        $anon = $this->withServerVariables($this->nextIp())
            ->getJson('/blog/' . $this->blogId);

        $anon->assertStatus(200);
        $this->assertFalse($anon->json('data.comments.0.is_commented'));

        // With cookie only (no ?api_token=): is_commented is true.
        $cookieOnly = $this->withServerVariables($this->nextIp())
            ->withCredentials()
            ->withUnencryptedCookie(AuthCookieService::COOKIE_NAME, $this->token)
            ->getJson('/blog/' . $this->blogId);

        $cookieOnly->assertStatus(200);
        $this->assertTrue($cookieOnly->json('data.comments.0.is_commented'));

        // With cookie + sentinel ?api_token=cookie: cookie wins, is_commented is true.
        $withSentinel = $this->withServerVariables($this->nextIp())
            ->withCredentials()
            ->withUnencryptedCookie(AuthCookieService::COOKIE_NAME, $this->token)
            ->getJson('/blog/' . $this->blogId . '?api_token=cookie');

        $withSentinel->assertStatus(200);
        $this->assertTrue($withSentinel->json('data.comments.0.is_commented'));
    }
}
