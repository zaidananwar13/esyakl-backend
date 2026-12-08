<?php

namespace Tests\Feature;

use App\Mail\RegistrationAttemptNoticeMail;
use App\Mail\VerificationMail;
use App\Models\EmailVerification;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RegisterEnumerationTest extends TestCase
{
    use DatabaseTransactions;

    private static int $ipSequence = 1;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        DB::table('bahasa')->insertOrIgnore([
            'id_bahasa' => 1,
            'bahasa' => 'Bahasa Indonesia',
        ]);
    }

    private function nextIp(): array
    {
        $seq = self::$ipSequence++;

        return [
            'REMOTE_ADDR' => sprintf('10.30.%d.%d', intdiv($seq, 250), ($seq % 250) + 1),
        ];
    }

    private function createUser(string $email, ?int $verifiedAt, string $password = 'Secret123!'): User
    {
        $now = time();
        $id = DB::table('user')->insertGetId([
            'id_bahasa' => 1,
            'name' => 'Existing User',
            'email' => $email,
            'password' => Hash::make($password),
            'email_verified_at' => $verifiedAt,
            'api_token' => hash('sha256', Str::random(40) . $email),
            'type' => 'student',
            'created_at' => $now,
            'updated_at' => $now,
        ], 'id_user');

        return User::findOrFail($id);
    }

    #[Test]
    public function verified_existing_email_returns_identical_response_to_brand_new_email(): void
    {
        $existingEmail = 'verified.' . uniqid() . '@mail.test';
        $this->createUser($existingEmail, time(), 'OriginalPass123!');
        $newEmail = 'brandnew.' . uniqid() . '@mail.test';

        $newResponse = $this->withServerVariables($this->nextIp())
            ->post('/register', [
                'name' => 'Brand New',
                'email' => $newEmail,
                'password' => 'Secret123!',
                'repassword' => 'Secret123!',
            ]);

        $existingResponse = $this->withServerVariables($this->nextIp())
            ->post('/register', [
                'name' => 'Attacker Guess',
                'email' => $existingEmail,
                'password' => 'Secret123!',
                'repassword' => 'Secret123!',
            ]);

        // Status, Content-Type, and body must be indistinguishable.
        $this->assertSame(200, $newResponse->getStatusCode());
        $this->assertSame($newResponse->getStatusCode(), $existingResponse->getStatusCode());
        $this->assertSame($newResponse->headers->get('Content-Type'), $existingResponse->headers->get('Content-Type'));
        $this->assertSame('check your email :)', $newResponse->getContent());
        $this->assertSame($newResponse->getContent(), $existingResponse->getContent());
    }

    #[Test]
    public function brand_new_email_creates_unverified_account_and_sends_verification_mail(): void
    {
        $newEmail = 'brandnew.' . uniqid() . '@mail.test';

        $response = $this->withServerVariables($this->nextIp())
            ->post('/register', [
                'name' => 'Brand New',
                'email' => $newEmail,
                'password' => 'Secret123!',
                'repassword' => 'Secret123!',
            ]);

        $response->assertStatus(200);
        $this->assertSame('check your email :)', $response->getContent());

        $createdUser = User::where('email', $newEmail)->first();
        $this->assertNotNull($createdUser);
        $this->assertNull($createdUser->email_verified_at);
        $this->assertDatabaseHas('email_verification', ['id_user' => $createdUser->id_user]);

        Mail::assertSent(VerificationMail::class, 1);
        Mail::assertSent(VerificationMail::class, fn (VerificationMail $mail) => $mail->hasTo($newEmail));
        Mail::assertNotSent(RegistrationAttemptNoticeMail::class);
    }

    #[Test]
    public function verified_existing_email_leaves_account_unchanged_and_sends_notice_mail_only(): void
    {
        config(['app-settings.frontend_url' => 'https://arabic-go.com']);
        $existingEmail = 'verified.' . uniqid() . '@mail.test';
        $existingUser = $this->createUser($existingEmail, time(), 'OriginalPass123!');
        $originalPassword = $existingUser->password;
        $originalVerifiedAt = $existingUser->email_verified_at?->getTimestamp();

        $response = $this->withServerVariables($this->nextIp())
            ->post('/register', [
                'name' => 'Attacker Guess',
                'email' => $existingEmail,
                'password' => 'Secret123!',
                'repassword' => 'Secret123!',
            ]);

        $response->assertStatus(200);
        $this->assertSame('check your email :)', $response->getContent());

        // Existing verified user unchanged.
        $this->assertSame(1, User::where('email', $existingEmail)->count());
        $existingUser->refresh();
        $this->assertSame($originalPassword, $existingUser->password);
        $this->assertSame($originalVerifiedAt, $existingUser->email_verified_at?->getTimestamp());

        Mail::assertNotSent(VerificationMail::class);
        Mail::assertSent(RegistrationAttemptNoticeMail::class, 1);
        Mail::assertSent(RegistrationAttemptNoticeMail::class, function (RegistrationAttemptNoticeMail $mail) use ($existingEmail) {
            $html = $mail->render();
            $this->assertStringContainsString('https://arabic-go.com/sign-in', $html);
            $this->assertStringContainsString('Lupa Password', $html);
            $this->assertStringNotContainsString('mail-verify', $html);
            $this->assertStringNotContainsString('token=', $html);

            return $mail->hasTo($existingEmail);
        });
    }

    #[Test]
    public function unverified_existing_email_returns_identical_response_and_resends_fresh_verification_mail(): void
    {
        $email = 'unverified.' . uniqid() . '@mail.test';
        $user = $this->createUser($email, null);
        $oldToken = hash('sha256', 'old-verification-token');

        DB::table('email_verification')->insert([
            'id_user' => $user->id_user,
            'email' => $email,
            'token' => $oldToken,
            'expired_at' => time() + 600,
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        $response = $this->withServerVariables($this->nextIp())
            ->post('/register', [
                'name' => 'Retry User',
                'email' => $email,
                'password' => 'Secret123!',
                'repassword' => 'Secret123!',
            ]);

        $response->assertStatus(200);
        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));
        $this->assertSame('check your email :)', $response->getContent());

        // Still only 1 user row.
        $this->assertSame(1, User::where('email', $email)->count());

        // Old token replaced with a new token and VerificationMail resent (no notice mail).
        $this->assertDatabaseMissing('email_verification', ['token' => $oldToken]);
        $tokens = EmailVerification::where('id_user', $user->id_user)->get();
        $this->assertCount(1, $tokens);
        $this->assertNotSame($oldToken, $tokens->first()->token);

        Mail::assertSent(VerificationMail::class, 1);
        Mail::assertSent(VerificationMail::class, fn (VerificationMail $mail) => $mail->hasTo($email));
        Mail::assertNotSent(RegistrationAttemptNoticeMail::class);
    }

    #[Test]
    public function validation_errors_run_before_email_existence_check(): void
    {
        $existingEmail = 'existing.val.' . uniqid() . '@mail.test';
        $this->createUser($existingEmail, time());

        // Invalid email format -> 422
        $invalidEmail = $this->withServerVariables($this->nextIp())
            ->post('/register', [
                'name' => 'Tester',
                'email' => 'not-an-email',
                'password' => 'Secret123!',
                'repassword' => 'Secret123!',
            ]);
        $invalidEmail->assertStatus(422);

        // Short password on existing email -> 422 (must NOT leak or return check your email)
        $shortPass = $this->withServerVariables($this->nextIp())
            ->post('/register', [
                'name' => 'Tester',
                'email' => $existingEmail,
                'password' => '123',
                'repassword' => '123',
            ]);
        $shortPass->assertStatus(422)
            ->assertJson([
                'code' => 422,
                'status' => 422,
                'message' => 'Invalid Input. Please check password length!',
            ]);

        // Password mismatch on existing email -> legacy 200 JSON "password ga sama"
        $mismatch = $this->withServerVariables($this->nextIp())
            ->post('/register', [
                'name' => 'Tester',
                'email' => $existingEmail,
                'password' => 'Secret123!',
                'repassword' => 'Different123!',
            ]);
        $mismatch->assertStatus(200)
            ->assertJson([
                'code' => 200,
                'message' => 'password ga sama',
            ]);

        Mail::assertNothingSent();
    }

    #[Test]
    public function case_insensitive_single_match_notifies_existing_owner_without_creating_duplicate(): void
    {
        $user = $this->createUser('SingleCase.User@mail.test', time());
        $beforeCount = User::count();

        $response = $this->withServerVariables($this->nextIp())
            ->post('/register', [
                'name' => 'Case Variant',
                'email' => 'singlecase.user@mail.test',
                'password' => 'Secret123!',
                'repassword' => 'Secret123!',
            ]);

        $response->assertStatus(200);
        $this->assertSame('check your email :)', $response->getContent());
        $this->assertSame($beforeCount, User::count());

        Mail::assertSent(RegistrationAttemptNoticeMail::class, 1);
        Mail::assertSent(RegistrationAttemptNoticeMail::class, fn (RegistrationAttemptNoticeMail $mail) => $mail->hasTo($user->email));
        Mail::assertNotSent(VerificationMail::class);
    }

    #[Test]
    public function case_insensitive_duplicate_pair_creates_no_account_and_sends_no_mail(): void
    {
        $this->createUser('dup.pair@mail.test', time());
        $this->createUser('Dup.Pair@mail.test', time());
        $beforeCount = User::count();

        $response = $this->withServerVariables($this->nextIp())
            ->post('/register', [
                'name' => 'Ambiguous Case',
                'email' => 'DUP.PAIR@MAIL.TEST',
                'password' => 'Secret123!',
                'repassword' => 'Secret123!',
            ]);

        $response->assertStatus(200);
        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));
        $this->assertSame('check your email :)', $response->getContent());
        $this->assertSame($beforeCount, User::count());

        Mail::assertNothingSent();
    }

    #[Test]
    public function legacy_registration_endpoints_are_removed_and_create_no_user(): void
    {
        $beforeCount = User::count();

        foreach (['/registerPost', '/v2/registerPost', '/user-registerPost', '/v2/user-registerPost'] as $uri) {
            $email = 'legacy.' . uniqid() . '@mail.test';
            $response = $this->withServerVariables($this->nextIp())
                ->post($uri, [
                    'email' => $email,
                    'password' => 'a',
                    'repassword' => 'a',
                ]);

            $response->assertStatus(404);
            $this->assertNull(User::where('email', $email)->first());
        }

        $this->assertSame($beforeCount, User::count());

        foreach (['/register', '/v2/register', '/user-register', '/v2/user-register'] as $uri) {
            $response = $this->withServerVariables($this->nextIp())->get($uri);
            $this->assertContains($response->getStatusCode(), [404, 405], "Expected 404 or 405 for GET {$uri}");
        }
    }
}
