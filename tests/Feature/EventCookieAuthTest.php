<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Security\AuthCookieService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EventCookieAuthTest extends TestCase
{
    use DatabaseTransactions;

    private static int $ipSequence = 1;

    private User $student;
    private string $token;
    private int $eventId;
    private int $pastEventId;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('bahasa')->insertOrIgnore([
            'id_bahasa' => 1,
            'bahasa' => 'Bahasa Indonesia',
        ]);

        $now = time();
        $this->token = hash('sha256', 'event-cookie-auth-' . uniqid());

        $userId = DB::table('user')->insertGetId([
            'id_bahasa' => 1,
            'name' => 'Event Cookie Student',
            'email' => 'event.cookie.' . uniqid() . '@mail.test',
            'password' => Hash::make('Secret123!'),
            'email_verified_at' => $now,
            'api_token' => $this->token,
            'type' => 'student',
            'created_at' => $now,
            'updated_at' => $now,
        ], 'id_user');
        $this->student = User::findOrFail($userId);

        $this->eventId = DB::table('event')->insertGetId([
            'owner' => $this->student->id_user,
            'id_bahasa' => 1,
            'title' => 'Cookie Auth Event',
            'image' => 'event.png',
            'desc' => 'Event description',
            'start' => $now + 3600,
            'end' => $now + 7200,
            'place' => 'Zoom',
            'location' => 'https://zoom.us/j/999',
            'quota' => 25,
            'speaker' => 'Ustadz Speaker',
            'status' => 'Webinar',
            'created_at' => $now - 3600,
            'updated_at' => $now - 600,
        ], 'id_event');

        $this->pastEventId = DB::table('event')->insertGetId([
            'owner' => $this->student->id_user,
            'id_bahasa' => 1,
            'title' => 'Past Attended Event',
            'image' => 'past.png',
            'desc' => 'Past description',
            'start' => $now - 86400,
            'end' => $now - 82800,
            'place' => 'Online',
            'location' => 'Meet',
            'quota' => 10,
            'speaker' => 'Ustadz Past',
            'status' => 'Meet-up',
            'created_at' => $now - 90000,
            'updated_at' => $now - 80000,
        ], 'id_event');
    }

    private function nextIp(): array
    {
        $seq = self::$ipSequence++;

        return [
            'REMOTE_ADDR' => sprintf('10.50.%d.%d', intdiv($seq, 250), ($seq % 250) + 1),
        ];
    }

    #[Test]
    public function public_event_endpoints_authenticate_via_ag_token_cookie_without_query_token(): void
    {
        // GET /event with ag_token cookie only
        $listRes = $this->withServerVariables($this->nextIp())
            ->withCredentials()
            ->withUnencryptedCookie(AuthCookieService::COOKIE_NAME, $this->token)
            ->getJson('/event');

        $listRes->assertStatus(200);
        $events = collect($listRes->json('data'));
        $target = $events->firstWhere('id_event', $this->eventId);
        $this->assertNotNull($target);
        $this->assertSame('Available', $target['user_status']);
        $this->assertSame('Ustadz Speaker', $target['speaker']);
        $this->assertNotEmpty($target['updated_at']);
        $this->assertNotFalse(strtotime($target['updated_at']));

        // GET /event/{id} with ag_token cookie only
        $detailRes = $this->withServerVariables($this->nextIp())
            ->withCredentials()
            ->withUnencryptedCookie(AuthCookieService::COOKIE_NAME, $this->token)
            ->getJson('/event/' . $this->eventId);

        $detailRes->assertStatus(200);
        $this->assertSame('Available', $detailRes->json('data.user_status'));
        $this->assertSame('Ustadz Speaker', $detailRes->json('data.speaker'));
        $this->assertNotEmpty($detailRes->json('data.updated_at'));

        // GET /event/today with ag_token cookie only
        $todayRes = $this->withServerVariables($this->nextIp())
            ->withCredentials()
            ->withUnencryptedCookie(AuthCookieService::COOKIE_NAME, $this->token)
            ->getJson('/event/today');

        $todayRes->assertStatus(200);
        $todayTarget = collect($todayRes->json('data'))->firstWhere('id_event', $this->eventId);
        $this->assertNotNull($todayTarget);
        $this->assertSame('Available', $todayTarget['user_status']);
        $this->assertNotEmpty($todayTarget['updated_at']);
    }

    #[Test]
    public function event_attend_and_history_work_with_ag_token_cookie_only(): void
    {
        // POST /event-attend with ag_token cookie only (no ?api_token=)
        $attendRes = $this->withServerVariables($this->nextIp())
            ->withCredentials()
            ->withUnencryptedCookie(AuthCookieService::COOKIE_NAME, $this->token)
            ->postJson('/event-attend', ['event' => $this->eventId]);

        $attendRes->assertStatus(200)
            ->assertJson([
                'code' => 200,
                'message' => 'Successfully registered for event',
                'data' => null,
            ]);

        $this->assertDatabaseHas('event_participant', [
            'id_event' => $this->eventId,
            'participant' => $this->student->id_user,
        ]);

        // GET /event/{id} now reflects user_status = Taken via cookie
        $afterAttend = $this->withServerVariables($this->nextIp())
            ->withCredentials()
            ->withUnencryptedCookie(AuthCookieService::COOKIE_NAME, $this->token)
            ->getJson('/event/' . $this->eventId);

        $afterAttend->assertStatus(200);
        $this->assertSame('Taken', $afterAttend->json('data.user_status'));

        // Insert a past participation (>8h ago to pass display_offset_hours filter) and query POST /event-history via cookie
        $pastTs = time() - (10 * 3600);
        DB::table('event_participant')->insert([
            'id_event' => $this->pastEventId,
            'participant' => $this->student->id_user,
            'created_at' => $pastTs,
            'updated_at' => $pastTs,
        ]);

        $historyRes = $this->withServerVariables($this->nextIp())
            ->withCredentials()
            ->withUnencryptedCookie(AuthCookieService::COOKIE_NAME, $this->token)
            ->postJson('/event-history');

        $historyRes->assertStatus(200)
            ->assertJson([
                'code' => 200,
                'message' => 'Found.',
            ]);
        $historyItems = collect($historyRes->json('data'));
        $this->assertNotNull($historyItems->firstWhere('id_event', $this->pastEventId));
    }

    #[Test]
    public function sentinel_cookie_token_without_ag_token_cookie_never_queries_user_or_authenticates(): void
    {
        $tokenQueries = [];
        DB::listen(function ($query) use (&$tokenQueries) {
            if (stripos($query->sql, 'api_token') !== false) {
                $tokenQueries[] = $query->sql;
            }
        });

        // Public routes with ?api_token=cookie and no cookie: no api_token query, no user_status
        $listRes = $this->withServerVariables($this->nextIp())
            ->getJson('/event?api_token=cookie');
        $listRes->assertStatus(200);
        $target = collect($listRes->json('data'))->firstWhere('id_event', $this->eventId);
        $this->assertNotNull($target);
        $this->assertArrayNotHasKey('user_status', $target);

        $detailRes = $this->withServerVariables($this->nextIp())
            ->getJson('/event/' . $this->eventId . '?api_token=cookie');
        $detailRes->assertStatus(200);
        $this->assertArrayNotHasKey('user_status', $detailRes->json('data'));

        $todayRes = $this->withServerVariables($this->nextIp())
            ->getJson('/event/today?api_token=cookie');
        $todayRes->assertStatus(200);
        $todayTarget = collect($todayRes->json('data'))->firstWhere('id_event', $this->eventId);
        $this->assertNotNull($todayTarget);
        $this->assertArrayNotHasKey('user_status', $todayTarget);

        // Protected routes with api_token=cookie and no cookie: 401 and no api_token query
        $attendRes = $this->withServerVariables($this->nextIp())
            ->postJson('/event-attend', ['api_token' => 'cookie', 'event' => $this->eventId]);
        $attendRes->assertStatus(401);

        $historyRes = $this->withServerVariables($this->nextIp())
            ->postJson('/event-history', ['api_token' => 'cookie']);
        $historyRes->assertStatus(401);

        $this->assertSame([], $tokenQueries, 'Sentinel ?api_token=cookie must never query api_token on the user table');
    }
}
