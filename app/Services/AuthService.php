<?php

namespace App\Services;

use App\Helpers\DateHelper;
use App\Mail\RegistrationAttemptNoticeMail;
use App\Services\Monitoring\HealthCheckService;
use App\Support\Monitoring\Monitor;
use App\Mail\VerificationMail;
use App\Models\EmailVerification;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

class AuthService
{
    public function resolveUserFromToken(?string $token): ?User
    {
        if (empty($token)) {
            return null;
        }

        return User::where('api_token', $token)->first();
    }

    public function getUserIdFromToken(?string $token): ?int
    {
        $user = $this->resolveUserFromToken($token);
        return $user?->id_user;
    }

    public function login(string $identifier, string $password): array
    {
        $identifier = trim($identifier);

        $user = User::select('id_user', 'name', 'username', 'email', 'email_verified_at', 'avatar_original', 'api_token', 'password')
            ->where(function ($query) use ($identifier) {
                $query->where('email', $identifier)
                    ->orWhere('username', $identifier)
                    ->orWhereRaw('LOWER(email) = ?', [strtolower($identifier)])
                    ->orWhereRaw('LOWER(username) = ?', [strtolower($identifier)]);
            })
            ->first();

        if (!$user) {
            Monitor::bump(HealthCheckService::FAILED_LOGINS);

            return [
                'success' => false,
                'code' => 403,
                'message' => 'Email/username atau password tidak cocok'
            ];
        }

        if (!Hash::check($password, $user->password)) {
            Monitor::bump(HealthCheckService::FAILED_LOGINS);

            return [
                'success' => false,
                'code' => 403,
                'message' => 'Email/username atau password tidak cocok'
            ];
        }

        if ($user->email_verified_at === null) {
            return [
                'success' => false,
                'code' => 403,
                'message' => 'Akun belum diverifikasi. Silakan periksa kotak masuk atau spam email Anda'
            ];
        }

        return [
            'success' => true,
            'code' => 200,
            'user' => $user,
            'data' => [
                'api_token' => $user->api_token,
                'name' => $user->name,
                'username' => $user->username,
                'email' => $user->email,
                // NULL avatar would be stored as the string "null" in the frontend's localStorage.
                'img' => $user->avatar_original ?: 'user.png',
            ]
        ];
    }

    public function register(array $data): array
    {
        $name = $data['name'] ?? null;
        $rawEmail = $data['email'] ?? null;
        $password = $data['password'] ?? null;
        $repassword = $data['repassword'] ?? null;

        if (!is_string($rawEmail) || trim($rawEmail) === '' || !filter_var(trim($rawEmail), FILTER_VALIDATE_EMAIL)) {
            return [
                'success' => false,
                'code' => 422,
                'message' => 'Invalid Input. Please check email format!',
            ];
        }

        if (!is_string($name) || trim($name) === '') {
            return [
                'success' => false,
                'code' => 422,
                'message' => 'Invalid Input. Please check name!',
            ];
        }

        if (!is_string($password) || !is_string($repassword)) {
            return [
                'success' => false,
                'code' => 422,
                'message' => 'Invalid Input. Please check password length!',
            ];
        }

        if ($password !== $repassword) {
            return [
                'success' => false,
                'code' => 200,
                'message' => 'password ga sama',
            ];
        }

        if (strlen($password) < 6) {
            return [
                'success' => false,
                'code' => 422,
                'message' => 'Invalid Input. Please check password length!',
            ];
        }

        $email = trim($rawEmail);
        $name = trim($name);

        // Exact match first; case-insensitive fallback only when unambiguous (1 match).
        $existingUser = User::where('email', $email)->first();
        if ($existingUser === null) {
            $matches = User::whereRaw('LOWER(email) = LOWER(?)', [$email])->limit(2)->get();
            if ($matches->count() === 1) {
                $existingUser = $matches->first();
            } elseif ($matches->count() > 1) {
                return $this->registerSuccessResponse();
            }
        }

        if ($existingUser !== null) {
            if ($existingUser->email_verified_at !== null) {
                $this->dispatchRegistrationAttemptNotice($existingUser);
            } else {
                $mailData = $this->createVerificationMailData($existingUser, true);
                $this->dispatchVerificationMail($mailData);
            }

            return $this->registerSuccessResponse();
        }

        $now = DateHelper::nowTimestamp();

        $user = DB::transaction(function () use ($name, $email, $password, $now) {
            $user = new User();
            $user->name = $name;
            $user->email = $email;
            $user->api_token = $this->generateApiToken();
            $user->avatar_original = 'user.png';
            $user->password = bcrypt($password);
            $user->email_verified_at = null;
            $user->created_at = $now;
            $user->updated_at = $now;
            $user->save();

            return $user;
        });

        $mailData = $this->createVerificationMailData($user);
        $this->dispatchVerificationMail($mailData);

        return $this->registerSuccessResponse($user);
    }

    public function generateApiToken(): string
    {
        return hash('sha256', Str::random(60));
    }

    public function generateVerificationToken(): string
    {
        return hash('sha256', Str::random(60));
    }

    public function sendVerificationEmail(User $user): bool
    {
        $mailData = $this->createVerificationMailData($user);

        return $this->sendVerificationMailNow(
            $mailData['email'],
            $mailData['name'],
            $mailData['link'],
            $mailData['expiryMinutes'],
            $mailData['fromAddress'],
            $mailData['fromName']
        );
    }

    public function resendVerificationEmail(User $user): void
    {
        EmailVerification::where('id_user', $user->id_user)->delete();
        $this->sendVerificationEmail($user);
    }

    private function registerSuccessResponse(?User $user = null): array
    {
        $response = [
            'success' => true,
            'code' => 200,
            'message' => 'check your email :)',
        ];

        if ($user !== null) {
            $response['user'] = $user;
        }

        return $response;
    }

    private function createVerificationMailData(User $user, bool $invalidateExisting = false): array
    {
        if ($invalidateExisting) {
            EmailVerification::where('id_user', $user->id_user)->delete();
        }

        $token = $this->generateVerificationToken();
        $expiryMinutes = (int) config('app-settings.verification.token_expiry_minutes', 10);

        EmailVerification::create([
            'id_user' => $user->id_user,
            'email' => $user->email,
            'token' => $token,
            'expired_at' => DateHelper::nowTimestamp() + ($expiryMinutes * 60),
        ]);

        return [
            'email' => (string) $user->email,
            'name' => (string) $user->name,
            'link' => URL::to('/web/mail-verify/' . $token),
            'expiryMinutes' => $expiryMinutes,
            'fromAddress' => (string) (config('mail.from.address') ?: 'noreply@arabic-go.com'),
            'fromName' => (string) (config('mail.from.name') ?: config('app.name', 'E-Syakl')),
        ];
    }

    private function dispatchVerificationMail(array $mailData): void
    {
        $emailAddress = (string) $mailData['email'];
        $name = (string) $mailData['name'];
        $link = (string) $mailData['link'];
        $expiryMinutes = (int) $mailData['expiryMinutes'];
        $fromAddress = (string) $mailData['fromAddress'];
        $fromName = (string) $mailData['fromName'];

        dispatch(function () use ($emailAddress, $name, $link, $expiryMinutes, $fromAddress, $fromName) {
            $this->sendVerificationMailNow($emailAddress, $name, $link, $expiryMinutes, $fromAddress, $fromName);
        })->afterResponse();
    }

    private function sendVerificationMailNow(
        string $emailAddress,
        string $name,
        string $link,
        int $expiryMinutes,
        string $fromAddress,
        string $fromName
    ): bool {
        try {
            $mailable = (new VerificationMail([
                'mailed' => $name,
                'content' => "Please click the link below before $expiryMinutes minutes passed",
                'link' => $link,
            ]))->from($fromAddress, $fromName);

            Mail::to($emailAddress)->send($mailable);

            return true;
        } catch (\Throwable $e) {
            Log::warning('Registration verification email failed to send: ' . $e->getMessage());

            return false;
        }
    }

    private function dispatchRegistrationAttemptNotice(User $user): void
    {
        $emailAddress = (string) $user->email;
        $name = (string) $user->name;
        $signInUrl = rtrim((string) config('app-settings.frontend_url', 'https://arabic-go.com'), '/') . '/sign-in';
        $fromAddress = (string) (config('mail.from.address') ?: 'noreply@arabic-go.com');
        $fromName = (string) (config('mail.from.name') ?: config('app.name', 'E-Syakl'));

        dispatch(function () use ($emailAddress, $name, $signInUrl, $fromAddress, $fromName) {
            try {
                $mailable = (new RegistrationAttemptNoticeMail([
                    'mailed' => $name,
                    'signInUrl' => $signInUrl,
                ]))->from($fromAddress, $fromName);

                Mail::to($emailAddress)->send($mailable);
            } catch (\Throwable $e) {
                Log::warning('Registration attempt notice email failed to send: ' . $e->getMessage());
            }
        })->afterResponse();
    }

    public function verifyEmail(string $token): array
    {
        $verification = EmailVerification::where('token', $token)->first();

        if (!$verification) {
            return [
                'success' => false,
                'message' => 'wrong token'
            ];
        }

        $now = DateHelper::nowTimestamp();

        if ($verification->expired_at <= $now) {
            return [
                'success' => false,
                'message' => 'expired',
                'view' => 'mail.false-verified'
            ];
        }

        User::where('id_user', $verification->id_user)
            ->update(['email_verified_at' => $now]);

        return [
            'success' => true,
            'view' => 'mail.true-verified'
        ];
    }

    public function createFromGoogle(object $googleUser): User
    {
        $now = DateHelper::nowTimestamp();

        $user = new User();
        $user->name = $googleUser->name;
        $user->email = $googleUser->email;
        $user->google_id = $googleUser->id;
        $user->api_token = $this->generateApiToken();
        $user->avatar_original = $googleUser->avatar_original ?? 'user.png';
        $user->email_verified_at = $now;
        $user->password = null;
        $user->save();

        return $user;
    }

        public function handleOAuthLogin(object $oauthUser): array
    {
        $existingUser = User::select('id_user', 'name', 'email', 'avatar_original', 'password', 'api_token')
            ->where('email', $oauthUser->email)
            ->first();

        if ($existingUser) {
            return [
                'success' => true,
                'is_new' => false,
                'user' => $existingUser,
                'data' => [
                    'api_token' => $existingUser->api_token,
                    'name' => $existingUser->name,
                    'email' => $existingUser->email,
                    'img' => $existingUser->avatar_original,
                ]
            ];
        }

        $newUser = $this->createFromGoogle($oauthUser);

        return [
            'success' => true,
            'is_new' => true,
            'user' => $newUser,
            'data' => [
                'api_token' => $newUser->api_token,
                'name' => $newUser->name,
                'email' => $newUser->email,
                'img' => $newUser->avatar_original,
            ]
        ];
    }

        public function getOAuthRedirectUrl(): string
    {
        // SECURITY FIX: Use environment configuration instead of database toggle
        return config('app-settings.frontend_url', 'https://arabic-go.com') . '/student/my-class';
    }
}
