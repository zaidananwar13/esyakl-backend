<?php
/**
 * SUB-08.3 – 8.5: create the 6 security-testing accounts (2 student, 2 teacher, 2 superadmin).
 *
 * Run ON THE SERVER as root, with the PHP version the live API uses:
 *
 *   php8.4 /root/sectest/create_sectest_accounts.php            # dry run: shows what would happen, writes nothing
 *   php8.4 /root/sectest/create_sectest_accounts.php --apply    # creates the accounts and prints the passwords ONCE
 *
 * - Passwords are generated here and printed once. They are never stored in a file or passed on the
 *   command line (so they don't end up in shell history). Copy them straight into a password manager.
 * - Refuses to run if any of the emails/usernames already exist. Nothing is overwritten.
 * - Everything happens in one DB transaction: either all 6 accounts are created, or none.
 * - Does NOT run migrations or seeders.
 */

// ---------------------------------------------------------------------------
// CONFIG: adjust before running (decisions from SUB-08.1)
// ---------------------------------------------------------------------------

// Laravel app that serves api.arabic-go.com (override with env SECTEST_APP for local testing).
$APP = getenv('SECTEST_APP') ?: '/var/www/api.arabic-go.com-l13';

// Free, published class to enroll both students in (null = no enrollment).
// List candidates: sudo -u postgres psql arabic_go -c "select id_class, title, type, status from class order by 1;"
$STUDENT_CLASS_ID = null;
if (getenv('SECTEST_CLASS') !== false) {
    $STUDENT_CLASS_ID = (int) getenv('SECTEST_CLASS'); // env override, e.g. SECTEST_CLASS=3
}

// Replace the emails with the tester's addresses (e.g. tester+student1@gmail.com) if they need to
// test password reset. The @mail.test addresses can log in but cannot receive mail.
$ACCOUNTS = [
    ['type' => 'student',    'username' => 'sectest_student1', 'name' => 'SECTEST Student 1', 'email' => 'sectest.student1@mail.test'],
    ['type' => 'student',    'username' => 'sectest_student2', 'name' => 'SECTEST Student 2', 'email' => 'sectest.student2@mail.test'],
    ['type' => 'teacher',    'username' => 'sectest_teacher1', 'name' => 'SECTEST Teacher 1', 'email' => 'sectest.teacher1@mail.test'],
    ['type' => 'teacher',    'username' => 'sectest_teacher2', 'name' => 'SECTEST Teacher 2', 'email' => 'sectest.teacher2@mail.test'],
    ['type' => 'superadmin', 'username' => 'sectest_admin1',   'name' => 'SECTEST Admin 1',   'email' => 'sectest.admin1@mail.test'],
    ['type' => 'superadmin', 'username' => 'sectest_admin2',   'name' => 'SECTEST Admin 2',   'email' => 'sectest.admin2@mail.test'],
];

// Written into user.about so the accounts are easy to recognise and clean up later (SUB-08.9).
$ABOUT = 'SECURITY TEST ACCOUNT (SUB-08) - created ' . date('Y-m-d') . ' - deactivate after testing';

// ---------------------------------------------------------------------------

$apply = in_array('--apply', $argv, true);

if (!is_file($APP . '/vendor/autoload.php') || !is_file($APP . '/bootstrap/app.php')) {
    fwrite(STDERR, "Laravel app not found at {$APP}\n");
    exit(1);
}

chdir($APP);
require $APP . '/vendor/autoload.php';
$app = require $APP . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\ClassService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

function generatePassword(int $length = 16): string
{
    // No look-alike characters (0/O, 1/l/I) so the password can be read off a screen.
    $sets = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnpqrstuvwxyz', '23456789', '!@#%^*-_=+'];
    $all = implode('', $sets);
    $chars = [];
    foreach ($sets as $set) {
        $chars[] = $set[random_int(0, strlen($set) - 1)];
    }
    while (count($chars) < $length) {
        $chars[] = $all[random_int(0, strlen($all) - 1)];
    }
    shuffle($chars);

    return implode('', $chars);
}

echo "App      : {$APP}\n";
echo "Database : " . config('database.connections.' . config('database.default') . '.database') . "\n";
echo "Mode     : " . ($apply ? 'APPLY (writes to the database)' : 'DRY RUN (nothing is written; add --apply to create)') . "\n\n";

// 1. Pre-flight checks
$errors = [];
$emails = array_column($ACCOUNTS, 'email');
$usernames = array_column($ACCOUNTS, 'username');

$existing = DB::table('user')
    ->select('id_user', 'email', 'username', 'type')
    ->where(function ($q) use ($emails, $usernames) {
        $q->whereIn(DB::raw('LOWER(email)'), array_map('strtolower', $emails))
          ->orWhereIn(DB::raw('LOWER(username)'), array_map('strtolower', $usernames));
    })
    ->get();
foreach ($existing as $row) {
    $errors[] = "Already exists: id_user={$row->id_user} email={$row->email} username={$row->username} type={$row->type}";
}

$validTypes = DB::table('user')->distinct()->pluck('type')->all();
foreach ($ACCOUNTS as $acc) {
    if (!in_array($acc['type'], $validTypes, true)) {
        $errors[] = "Role '{$acc['type']}' does not occur in user.type (found: " . implode(', ', $validTypes) . ')';
    }
}

if ($STUDENT_CLASS_ID !== null) {
    $class = DB::table('class')->select('id_class', 'title', 'type', 'status')->where('id_class', $STUDENT_CLASS_ID)->first();
    if (!$class) {
        $errors[] = "Class {$STUDENT_CLASS_ID} does not exist";
    } else {
        echo "Students will be enrolled in class {$class->id_class}: {$class->title} ({$class->type}, {$class->status})\n\n";
        if ($class->type === 'paid' || $class->type === 'premium') {
            $errors[] = "Class {$STUDENT_CLASS_ID} is {$class->type}; pick a free class";
        }
    }
}

if ($errors) {
    echo "STOPPED, nothing was changed:\n - " . implode("\n - ", array_unique($errors)) . "\n";
    exit(1);
}

echo "Max id_user before: " . DB::table('user')->max('id_user') . "\n\n";

if (!$apply) {
    foreach ($ACCOUNTS as $acc) {
        printf("  would create  %-10s  %-17s  %s\n", $acc['type'], $acc['username'], $acc['email']);
    }
    echo "\nChecks passed. Re-run with --apply to create the accounts.\n";
    exit(0);
}

// 2. Create everything in one transaction
$created = [];
DB::transaction(function () use ($ACCOUNTS, $ABOUT, $STUDENT_CLASS_ID, &$created) {
    $now = time();
    foreach ($ACCOUNTS as $acc) {
        $password = generatePassword();
        $id = DB::table('user')->insertGetId([
            'type' => $acc['type'],
            'name' => $acc['name'],
            'username' => $acc['username'],
            'email' => $acc['email'],
            'password' => Hash::make($password),
            'api_token' => hash('sha256', Str::random(60)), // same format as AuthService::generateApiToken()
            'email_verified_at' => $now,
            'avatar_original' => 'user.png', // same default as AuthService::register(); NULL crashed the settings page
            'about' => $ABOUT,
            'created_at' => $now,
            'updated_at' => $now,
        ], 'id_user');

        $enrolled = '-';
        if ($acc['type'] === 'student' && $STUDENT_CLASS_ID !== null) {
            $result = app(ClassService::class)->enrollUserToClass((int) $STUDENT_CLASS_ID, $id);
            if (empty($result['success'])) {
                throw new RuntimeException("Enrollment failed for {$acc['username']}: " . ($result['message'] ?? 'unknown'));
            }
            $enrolled = "class {$STUDENT_CLASS_ID}";
        }

        $created[] = $acc + ['id_user' => $id, 'password' => $password, 'enrolled' => $enrolled];
    }
});

// 3. Print the result ONCE
echo "CREATED. Copy the passwords now; they are not stored anywhere else.\n\n";
printf("%-8s %-10s %-17s %-28s %-18s %s\n", 'id_user', 'role', 'username', 'email', 'password', 'enrolled');
echo str_repeat('-', 100) . "\n";
foreach ($created as $c) {
    printf("%-8s %-10s %-17s %-28s %-18s %s\n", $c['id_user'], $c['type'], $c['username'], $c['email'], $c['password'], $c['enrolled']);
}
echo "\nNext: SUB-08.6 verification. Clear this terminal afterwards (and the SSH client's session log, if enabled).\n";
