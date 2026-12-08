<?php

namespace Tests\Unit\Services;

use PHPUnit\Framework\Attributes\Test;

use App\Mail\VerificationMail;
use App\Models\User;
use App\Services\AuthService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AuthServiceTest extends TestCase
{
    protected AuthService $service;

    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
        $this->service = new AuthService();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    #[Test]
    public function resolve_user_from_token_returns_null_for_empty_token()
    {
        $result = $this->service->resolveUserFromToken('');
        $this->assertNull($result);
        
        $result = $this->service->resolveUserFromToken(null);
        $this->assertNull($result);
    }

    #[Test]
    public function get_user_id_from_token_returns_null_for_empty_token()
    {
        $result = $this->service->getUserIdFromToken('');
        $this->assertNull($result);
    }

    #[Test]
    public function login_method_exists_and_returns_array()
    {
        $this->assertTrue(method_exists($this->service, 'login'));
        
        $reflection = new \ReflectionMethod($this->service, 'login');
        $this->assertEquals('array', $reflection->getReturnType()->getName());
    }

    #[Test]
    public function register_method_exists_and_returns_array()
    {
        $this->assertTrue(method_exists($this->service, 'register'));
        
        $reflection = new \ReflectionMethod($this->service, 'register');
        $this->assertEquals('array', $reflection->getReturnType()->getName());
    }

    #[Test]
    public function generate_api_token_returns_string()
    {
        $token = $this->service->generateApiToken();
        
        $this->assertIsString($token);
        $this->assertEquals(64, strlen($token)); // sha256 hash is 64 characters
    }

    #[Test]
    public function generate_api_token_returns_unique_tokens()
    {
        $token1 = $this->service->generateApiToken();
        $token2 = $this->service->generateApiToken();
        
        $this->assertNotEquals($token1, $token2);
    }

    #[Test]
    public function generate_verification_token_returns_string()
    {
        $token = $this->service->generateVerificationToken();
        
        $this->assertIsString($token);
        $this->assertEquals(64, strlen($token));
    }

    #[Test]
    public function verify_email_method_exists()
    {
        $this->assertTrue(method_exists($this->service, 'verifyEmail'));
        
        $reflection = new \ReflectionMethod($this->service, 'verifyEmail');
        $this->assertEquals('array', $reflection->getReturnType()->getName());
    }

    #[Test]
    public function handle_oauth_login_method_exists()
    {
        $this->assertTrue(method_exists($this->service, 'handleOAuthLogin'));
        
        $reflection = new \ReflectionMethod($this->service, 'handleOAuthLogin');
        $this->assertEquals('array', $reflection->getReturnType()->getName());
    }

    #[Test]
    public function get_oauth_redirect_url_returns_string()
    {
        $url = $this->service->getOAuthRedirectUrl();
        
        $this->assertIsString($url);
        $this->assertStringContainsString('my-class', $url);
    }

    #[Test]
    public function send_verification_email_method_exists()
    {
        $this->assertTrue(method_exists($this->service, 'sendVerificationEmail'));
    }

    #[Test]
    public function resend_verification_email_method_exists()
    {
        $this->assertTrue(method_exists($this->service, 'resendVerificationEmail'));
    }

    #[Test]
    public function create_from_google_method_exists()
    {
        $this->assertTrue(method_exists($this->service, 'createFromGoogle'));
    }

    #[Test]
    public function all_public_methods_exist()
    {
        $methods = [
            'resolveUserFromToken',
            'getUserIdFromToken',
            'login',
            'register',
            'generateApiToken',
            'generateVerificationToken',
            'sendVerificationEmail',
            'resendVerificationEmail',
            'verifyEmail',
            'createFromGoogle',
            'handleOAuthLogin',
            'getOAuthRedirectUrl',
        ];

        foreach ($methods as $method) {
            $this->assertTrue(method_exists($this->service, $method), "Method $method should exist");
        }
    }

    #[Test]
    public function register_requires_email_verification_and_sends_verification_mail()
    {
        Mail::fake();
        DB::table('bahasa')->insertOrIgnore(['id_bahasa' => 1, 'bahasa' => 'Bahasa Indonesia']);

        $email = 'verify_' . uniqid() . '@mail.test';
        $result = $this->service->register([
            'name' => 'Verify Test',
            'email' => $email,
            'password' => 'Secret123!',
            'repassword' => 'Secret123!',
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame(200, $result['code']);
        $this->assertNull($result['user']->email_verified_at);

        // Verification mail is dispatched afterResponse(); terminate app to flush in unit test.
        $this->app->terminate();

        Mail::assertSent(VerificationMail::class, function (VerificationMail $mail) use ($email) {
            $html = $mail->render();
            $this->assertStringContainsString('alt="Arabic-Go"', $html);
            $this->assertStringNotContainsString('stripocdn.email', $html);
            return $mail->hasTo($email);
        });

        $loginResult = $this->service->login($email, 'Secret123!');
        $this->assertFalse($loginResult['success']);
        $this->assertSame(403, $loginResult['code']);
    }

    #[Test]
    public function register_keeps_user_and_returns_200_when_verification_email_fails()
    {
        DB::table('bahasa')->insertOrIgnore(['id_bahasa' => 1, 'bahasa' => 'Bahasa Indonesia']);
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('SMTP connection failed'));

        $email = 'smtp_fail_' . uniqid() . '@mail.test';
        $result = $this->service->register([
            'name' => 'SMTP Fail',
            'email' => $email,
            'password' => 'Secret123!',
            'repassword' => 'Secret123!',
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame(200, $result['code']);
        $this->assertSame('check your email :)', $result['message']);

        // Flush afterResponse() callback; SMTP exception is logged and does not delete the account.
        $this->app->terminate();
        $this->assertNotNull(User::where('email', $email)->first());
    }
}
