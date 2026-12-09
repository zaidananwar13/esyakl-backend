<?php

namespace Tests\Unit\Controllers;

use App\Http\Controllers\API\EventController;
use App\Services\EventService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class EventControllerTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_controller_can_be_instantiated()
    {
        $mockService = Mockery::mock(EventService::class);
        $controller = new EventController($mockService);
        $this->assertInstanceOf(EventController::class, $controller);
    }

    public function test_event_today_returns_events()
    {
        $events = [['id' => 1, 'title' => 'Today Event']];

        $mockService = Mockery::mock(EventService::class);
        $mockService->shouldReceive('getUpcomingEvents')->once()->andReturn($events);

        $controller = new EventController($mockService);
        $request = new Request();

        $response = $controller->eventToday($request);

        $this->assertEquals(200, $response->getStatusCode());
    }

    public function test_event_today_returns_not_found_when_empty()
    {
        $mockService = Mockery::mock(EventService::class);
        $mockService->shouldReceive('getUpcomingEvents')->once()->andReturn([]);

        $controller = new EventController($mockService);
        $request = new Request();

        $response = $controller->eventToday($request);

        // Legacy contract the frontend relies on: HTTP 200, code 404 in the body, empty data.
        $this->assertEquals(200, $response->getStatusCode());
        $body = json_decode($response->getContent(), true);
        $this->assertSame(404, $body['code']);
        $this->assertSame([], $body['data']);
    }

    public function test_index_without_events_returns_legacy_200_without_data()
    {
        $mockService = Mockery::mock(EventService::class);
        $mockService->shouldReceive('getActiveEvents')->once()->andReturn([]);

        $controller = new EventController($mockService);
        $response = $controller->index(new Request());

        $this->assertEquals(200, $response->getStatusCode());
        $body = json_decode($response->getContent(), true);
        $this->assertSame(200, $body['code']);
        $this->assertArrayNotHasKey('data', $body);
    }

    public function test_sentinel_or_invalid_api_token_does_not_query_user_table()
    {
        $userQueries = [];
        DB::listen(function ($query) use (&$userQueries) {
            if (stripos($query->sql, 'user') !== false) {
                $userQueries[] = $query->sql;
            }
        });

        $mockService = Mockery::mock(EventService::class);
        $mockService->shouldReceive('getActiveEvents')->once()->with(null)->andReturn([]);
        $mockService->shouldReceive('getUpcomingEvents')->once()->with(null)->andReturn([]);

        $controller = new EventController($mockService);
        $controller->index(Request::create('/event?api_token=cookie', 'GET', ['api_token' => 'cookie']));
        $controller->eventToday(Request::create('/event/today?api_token=not-a-hex-token', 'GET', ['api_token' => 'not-a-hex-token']));

        $this->assertSame([], $userQueries);
    }
}
