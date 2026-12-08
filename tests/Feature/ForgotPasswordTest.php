<?php

namespace Tests\Feature;

use App\Mail\ForgotPassword as ForgotPasswordMail;
use App\Models\ForgotPassword;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ForgotPasswordTest extends TestCase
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
            'REMOTE_ADDR' => sprintf('10.10.%d.%d', intdiv($seq, 250), ($seq % 250) + 1),
        ];
    }

    private function createUser(string $email, string $password = 'initialpass123'): User
    {
        $now = time();
        $id = DB::table('user')->insertGetId([
            'id_bahasa' => 1,
            'name' => 'Test User',
            'email' => $email,
            'password' => Hash::make($password),
            'email_verified_at' => $now,
            'api_token' => hash('sha256', Str::random(40) . $email),
            'type' => 'student',
            'created_at' => $now,
            'updated_at' => $now,
        ], 'id_user');

        return User::findOrFail($id);
    }

    #[Test]
    public function registered_email_returns_200_creates_one_token_and_sends_mail(): void
    {
        $user = $this->createUser('registered.fp@mail.test');

        $response = $this->withServerVariables($this->nextIp())
            ->postJson('/forgot-password', ['email' => 'registered.fp@mail.test']);

        $response->assertStatus(200)
            ->assertJson([
                'code' => 200,
                'message' => 'If this email exists, a password reset link will be sent.',
                'data' => null,
            ]);

        $tokens = ForgotPassword::where('id_user', $user->id_user)->get();
        $this->assertCount(1, $tokens);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $tokens->first()->token);

        Mail::assertSent(ForgotPasswordMail::class, 1);
        Mail::assertSent(ForgotPasswordMail::class, function (ForgotPasswordMail $mail) use ($user) {
            return $mail->hasTo($user->email);
        });
    }

    #[Test]
    public function unregistered_email_returns_identical_200_json_with_no_mail_or_token(): void
    {
        $user = $this->createUser('existing.compare@mail.test');
        $beforeCount = ForgotPassword::count();

        $unregisteredResponse = $this->withServerVariables($this->nextIp())
            ->postJson('/forgot-password', ['email' => 'nobody.compare@mail.test']);

        $unregisteredResponse->assertStatus(200);
        $this->assertSame($beforeCount, ForgotPassword::count());
        Mail::assertNothingSent();

        $registeredResponse = $this->withServerVariables($this->nextIp())
            ->postJson('/forgot-password', ['email' => $user->email]);

        $registeredResponse->assertStatus(200);
        $this->assertSame(
            $registeredResponse->json(),
            $unregisteredResponse->json()
        );
    }

    #[Test]
    public function registered_email_in_different_letter_case_creates_token_for_that_user(): void
    {
        $user = $this->createUser('CaseSensitive.User@Mail.Test');

        $response = $this->withServerVariables($this->nextIp())
            ->postJson('/forgot-password', ['email' => 'casesensitive.user@mail.test']);

        $response->assertStatus(200);

        $tokens = ForgotPassword::where('id_user', $user->id_user)->get();
        $this->assertCount(1, $tokens);
        Mail::assertSent(ForgotPasswordMail::class, 1);
    }

    #[Test]
    public function ambiguous_case_duplicate_emails_issue_no_token_and_return_generic_200(): void
    {
        $first = $this->createUser('ambiguous.student@mail.test');
        $second = $this->createUser('Ambiguous.Student@mail.test');

        $response = $this->withServerVariables($this->nextIp())
            ->postJson('/forgot-password', ['email' => 'AMBIGUOUS.STUDENT@MAIL.TEST']);

        $response->assertStatus(200)
            ->assertJson([
                'code' => 200,
                'message' => 'If this email exists, a password reset link will be sent.',
                'data' => null,
            ]);

        $this->assertSame(0, ForgotPassword::whereIn('id_user', [$first->id_user, $second->id_user])->count());
        Mail::assertNothingSent();
    }

    #[Test]
    public function missing_or_non_string_email_returns_422(): void
    {
        $missingResponse = $this->withServerVariables($this->nextIp())
            ->postJson('/forgot-password', []);
        $missingResponse->assertStatus(422);

        $arrayResponse = $this->withServerVariables($this->nextIp())
            ->post('/forgot-password', ['email' => ['x']]);
        $arrayResponse->assertStatus(422);

        $invalidResponse = $this->withServerVariables($this->nextIp())
            ->postJson('/forgot-password', ['email' => 'not-an-email']);
        $invalidResponse->assertStatus(422);
    }

    #[Test]
    public function valid_token_updates_password_and_deletes_token_row(): void
    {
        $user = $this->createUser('reset.valid@mail.test', 'oldpassword1');
        $token = hash('sha256', 'valid-reset-token-1');

        DB::table('forgot_password')->insert([
            'id_user' => $user->id_user,
            'token' => $token,
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        $response = $this->withServerVariables($this->nextIp())
            ->postJson('/forgot-password/' . $token, ['password' => 'newpassword123']);

        $response->assertStatus(200)
            ->assertJson([
                'code' => 200,
                'message' => 'Password updated successfully',
            ]);

        $user->refresh();
        $this->assertTrue(Hash::check('newpassword123', $user->password));
        $this->assertDatabaseMissing('forgot_password', ['token' => $token]);
    }

    #[Test]
    public function expired_token_older_than_30_minutes_returns_401(): void
    {
        $user = $this->createUser('reset.expired@mail.test', 'oldpassword1');
        $token = hash('sha256', 'expired-reset-token');
        $expiredTimestamp = time() - (31 * 60);

        DB::table('forgot_password')->insert([
            'id_user' => $user->id_user,
            'token' => $token,
            'created_at' => $expiredTimestamp,
            'updated_at' => $expiredTimestamp,
        ]);

        $response = $this->withServerVariables($this->nextIp())
            ->postJson('/forgot-password/' . $token, ['password' => 'newpassword123']);

        $response->assertStatus(401);
        $user->refresh();
        $this->assertTrue(Hash::check('oldpassword1', $user->password));
    }

    #[Test]
    public function reusing_token_after_success_returns_401(): void
    {
        $user = $this->createUser('reset.reuse@mail.test', 'oldpassword1');
        $token = hash('sha256', 'reuse-reset-token');

        DB::table('forgot_password')->insert([
            'id_user' => $user->id_user,
            'token' => $token,
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        $first = $this->withServerVariables($this->nextIp())
            ->postJson('/forgot-password/' . $token, ['password' => 'newpassword123']);
        $first->assertStatus(200);

        $second = $this->withServerVariables($this->nextIp())
            ->postJson('/forgot-password/' . $token, ['password' => 'anotherpassword123']);
        $second->assertStatus(401);
    }

    #[Test]
    public function missing_or_short_password_returns_422(): void
    {
        $user = $this->createUser('reset.short@mail.test', 'oldpassword1');
        $token = hash('sha256', 'short-pass-token');

        DB::table('forgot_password')->insert([
            'id_user' => $user->id_user,
            'token' => $token,
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        $missing = $this->withServerVariables($this->nextIp())
            ->postJson('/forgot-password/' . $token, []);
        $missing->assertStatus(422);

        $arrayPass = $this->withServerVariables($this->nextIp())
            ->post('/forgot-password/' . $token, ['password' => ['x']]);
        $arrayPass->assertStatus(422);

        $short = $this->withServerVariables($this->nextIp())
            ->postJson('/forgot-password/' . $token, ['password' => 'short77']);
        $short->assertStatus(422);
        $this->assertSame('Password must be at least 8 characters long', $short->json('message'));
    }
}
