<?php

namespace Tests\Unit\Services;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Event;
use App\Services\EventService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EventServiceTest extends TestCase
{
    protected EventService $service;

    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
        $this->service = new EventService();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    #[Test]
    public function get_event_details_returns_array()
    {
        $this->assertTrue(method_exists($this->service, 'getEventDetails'));
        
        $reflection = new \ReflectionMethod($this->service, 'getEventDetails');
        $this->assertEquals('array', $reflection->getReturnType()->getName());
    }

    #[Test]
    public function get_user_event_status_returns_string()
    {
        $this->assertTrue(method_exists($this->service, 'getUserEventStatus'));
        
        $reflection = new \ReflectionMethod($this->service, 'getUserEventStatus');
        $this->assertEquals('string', $reflection->getReturnType()->getName());
    }

    #[Test]
    public function get_active_events_returns_array()
    {
        $this->assertTrue(method_exists($this->service, 'getActiveEvents'));
        
        $reflection = new \ReflectionMethod($this->service, 'getActiveEvents');
        $this->assertEquals('array', $reflection->getReturnType()->getName());
    }

    #[Test]
    public function get_upcoming_events_returns_array()
    {
        $this->assertTrue(method_exists($this->service, 'getUpcomingEvents'));
        
        $reflection = new \ReflectionMethod($this->service, 'getUpcomingEvents');
        $this->assertEquals('array', $reflection->getReturnType()->getName());
    }

    #[Test]
    public function get_user_event_history_returns_array()
    {
        $this->assertTrue(method_exists($this->service, 'getUserEventHistory'));
        
        $reflection = new \ReflectionMethod($this->service, 'getUserEventHistory');
        $this->assertEquals('array', $reflection->getReturnType()->getName());
    }

    #[Test]
    public function attend_event_returns_array()
    {
        $this->assertTrue(method_exists($this->service, 'attendEvent'));
        
        $reflection = new \ReflectionMethod($this->service, 'attendEvent');
        $this->assertEquals('array', $reflection->getReturnType()->getName());
    }

    #[Test]
    public function attend_event_accepts_event_id_and_user_id()
    {
        $reflection = new \ReflectionMethod($this->service, 'attendEvent');
        $params = $reflection->getParameters();
        
        $this->assertEquals('eventId', $params[0]->getName());
        $this->assertEquals('int', $params[0]->getType()->getName());
        $this->assertEquals('userId', $params[1]->getName());
        $this->assertEquals('int', $params[1]->getType()->getName());
    }

    #[Test]
    public function get_event_by_id_returns_nullable_array()
    {
        $this->assertTrue(method_exists($this->service, 'getEventById'));
        
        $reflection = new \ReflectionMethod($this->service, 'getEventById');
        $this->assertTrue($reflection->getReturnType()->allowsNull());
    }

    #[Test]
    public function all_public_methods_exist()
    {
        $methods = [
            'getEventDetails',
            'getUserEventStatus',
            'getActiveEvents',
            'getUpcomingEvents',
            'getUserEventHistory',
            'attendEvent',
            'getEventById',
        ];

        foreach ($methods as $method) {
            $this->assertTrue(method_exists($this->service, $method), "Method $method should exist");
        }
    }

    #[Test]
    public function get_event_details_includes_iso8601_updated_at_and_frontend_fields()
    {
        DB::table('bahasa')->insertOrIgnore(['id_bahasa' => 1, 'bahasa' => 'Bahasa Indonesia']);
        $now = time();
        $hosterId = DB::table('user')->insertGetId([
            'id_bahasa' => 1,
            'name' => 'Ustadz Hoster',
            'email' => 'event.hoster.' . uniqid() . '@mail.test',
            'api_token' => hash('sha256', 'event-hoster-' . uniqid()),
            'type' => 'teacher',
            'created_at' => $now,
            'updated_at' => $now,
        ], 'id_user');

        $updatedTs = $now - 3600;
        $eventId = DB::table('event')->insertGetId([
            'owner' => $hosterId,
            'id_bahasa' => 1,
            'title' => 'Kajian Nahwu',
            'image' => 'event-banner.png',
            'desc' => 'Deskripsi kajian',
            'start' => $now + 3600,
            'end' => $now + 7200,
            'place' => 'Zoom',
            'location' => 'https://zoom.us/j/123',
            'quota' => 50,
            'speaker' => 'Ustadz Ahmad',
            'status' => 'Webinar',
            'created_at' => $now - 7200,
            'updated_at' => $updatedTs,
        ], 'id_event');

        $event = Event::findOrFail($eventId);
        $details = $this->service->getEventDetails($event, $hosterId);

        foreach ([
            'id_event', 'title', 'type', 'place', 'location', 'speaker',
            'hoster', 'start', 'end', 'quota', 'status', 'user_status',
            'image', 'desc', 'updated_at',
        ] as $field) {
            $this->assertArrayHasKey($field, $details, "Missing expected event field: {$field}");
        }

        $this->assertArrayNotHasKey('id_bahasa', $details);
        $this->assertArrayNotHasKey('created_at', $details);
        $this->assertSame('Webinar', $details['type']);
        $this->assertSame('On-Going', $details['status']);
        $this->assertSame('Available', $details['user_status']);
        $this->assertSame('Ustadz Hoster', $details['hoster']);
        $this->assertSame('Ustadz Ahmad', $details['speaker']);
        $this->assertSame(
            Carbon::createFromTimestamp($updatedTs, config('app.timezone'))->toIso8601String(),
            $details['updated_at']
        );
        $this->assertNotFalse(strtotime($details['updated_at']));
    }

    #[Test]
    public function get_event_details_formats_numeric_string_and_null_updated_at_safely()
    {
        $now = time();

        $numericEvent = new Event();
        $numericEvent->setRawAttributes([
            'id_event' => 1,
            'owner' => null,
            'title' => 'Numeric UpdatedAt',
            'image' => null,
            'desc' => 'Desc',
            'start' => $now + 100,
            'end' => $now + 200,
            'place' => 'Online',
            'location' => 'Meet',
            'quota' => 10,
            'speaker' => 'Speaker A',
            'status' => 'Meet-up',
            'updated_at' => $now - 120,
        ]);
        $numericDetails = $this->service->getEventDetails($numericEvent);
        $this->assertSame(
            Carbon::createFromTimestamp($now - 120, config('app.timezone'))->toIso8601String(),
            $numericDetails['updated_at']
        );

        $nullEvent = new Event();
        $nullEvent->setRawAttributes([
            'id_event' => 2,
            'owner' => null,
            'title' => 'Null UpdatedAt',
            'image' => null,
            'desc' => 'Desc',
            'start' => $now + 100,
            'end' => $now + 200,
            'place' => 'Online',
            'location' => 'Meet',
            'quota' => 10,
            'speaker' => 'Speaker B',
            'status' => 'Meet-up',
            'updated_at' => null,
        ]);
        $nullDetails = $this->service->getEventDetails($nullEvent);
        $this->assertArrayHasKey('updated_at', $nullDetails);
        $this->assertNull($nullDetails['updated_at']);
    }
}
