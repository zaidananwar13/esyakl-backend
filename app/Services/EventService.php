<?php

namespace App\Services;

use App\Helpers\DateHelper;
use App\Helpers\MediaHelper;
use App\Models\Event;
use App\Models\EventParticipant;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class EventService
{
    public function getEventDetails(Event $event, ?int $userId = null, ?array $context = null): array
    {
        $data = $event->toArray();

        $hoster = $context !== null
            ? $context['hosters']->get($event->owner)
            : User::where('id_user', $event->owner)->first();
        $data['hoster'] = $hoster ? $hoster->name : 'Unknown';
        $data['image'] = MediaHelper::getMediaUrl($event->image);
        $data['type'] = $event->status;

        $endDate = Carbon::parse($event->end)->addHours(
            config('app-settings.timezone.display_offset_hours', 7)
        );
        $data['status'] = $endDate->lt(Carbon::now()) ? 'End' : 'On-Going';

        $data['start'] = DateHelper::formatDateTime($event->start);
        $data['end'] = DateHelper::formatDateTime($event->end);

        if ($userId) {
            $data['user_status'] = $context !== null
                ? $this->eventStatusLabel($context['joined']->has($event->id_event), $data['status'])
                : $this->getUserEventStatus($event, $userId, $data['status']);
        }

        $data['updated_at'] = $this->formatUpdatedAt($event->updated_at, $data['updated_at'] ?? null);

        unset($data['id_bahasa']);
        unset($data['created_at']);

        return $data;
    }

    private function formatUpdatedAt(mixed $modelUpdatedAt, mixed $arrayUpdatedAt): ?string
    {
        $value = $modelUpdatedAt ?? $arrayUpdatedAt;

        if ($value === null || $value === '') {
            return null;
        }

        $timezone = config('app.timezone');

        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value)->setTimezone($timezone)->toIso8601String();
        }

        if (is_numeric($value)) {
            return Carbon::createFromTimestamp((int) $value, $timezone)->toIso8601String();
        }

        if (is_string($value)) {
            return Carbon::parse($value, $timezone)->setTimezone($timezone)->toIso8601String();
        }

        return null;
    }

    public function getUserEventStatus(Event $event, int $userId, string $eventStatus): string
    {
        $participation = EventParticipant::where('id_event', $event->id_event)
            ->where('participant', $userId)
            ->first();

        return $this->eventStatusLabel((bool) $participation, $eventStatus);
    }

    private function eventStatusLabel(bool $participated, string $eventStatus): string
    {
        if ($eventStatus === 'End') {
            return $participated ? 'Completed' : 'Unavailable';
        }

        return $participated ? 'Taken' : 'Available';
    }

    /**
     * Hosters + the user's participations for a list of events (was 2 queries per event).
     */
    private function loadEventContext($events, ?int $userId): array
    {
        $hosters = User::whereIn('id_user', $events->pluck('owner')->filter()->unique()->values()->all())
            ->get()
            ->keyBy('id_user');

        $joined = collect();
        if ($userId) {
            $joined = EventParticipant::whereIn('id_event', $events->pluck('id_event')->all())
                ->where('participant', $userId)
                ->toBase()
                ->pluck('id_event')
                ->flip();
        }

        return ['hosters' => $hosters, 'joined' => $joined];
    }

    private function formatEvents($events, ?int $userId): array
    {
        $result = [];

        if ($events->isEmpty()) {
            return $result;
        }

        $context = $this->loadEventContext($events, $userId);

        foreach ($events as $event) {
            $result[] = $this->getEventDetails($event, $userId, $context);
        }

        return $result;
    }

    public function getActiveEvents(?int $userId = null): array
    {
        $events = Event::where('end', '>=', Carbon::now()->format('U'))->get();

        return $this->formatEvents($events, $userId);
    }

    public function getUpcomingEvents(?int $userId = null): array
    {
        $today = Carbon::parse(Carbon::now()->format('Y-m-d'))->format('U');
        $threeDaysLater = Carbon::parse(Carbon::now()->addDays(3)->format('Y-m-d'))->format('U');

        $events = Event::where('start', '<=', $threeDaysLater)
            ->where('end', '>=', $today)
            ->get();

        return $this->formatEvents($events, $userId);
    }

    public function getUserEventHistory(int $userId): array
    {
        $participations = EventParticipant::where('participant', $userId)->get();

        // All referenced events in one query (was one per participation).
        $events = $participations->isEmpty() ? collect() : Event::whereIn(
            'id_event',
            $participations->pluck('id_event')->filter()->unique()->values()->all()
        )->get()->keyBy('id_event');

        $history = [];
        $now = Carbon::now()->format('Y-m-d H:i:s');

        foreach ($participations as $participation) {
            $eventDate = Carbon::parse($participation->created_at)->addHours(
                config('app-settings.timezone.display_offset_hours', 8)
            );
            
            if ($eventDate->format('Y-m-d H:i:s') >= $now) {
                continue;
            }

            $event = $events->get($participation->id_event);
            if (!$event) {
                continue;
            }

            $history[] = [
                'id_participant' => $participation->id_participant,
                'id_event' => $participation->id_event,
                'title' => $event->title,
                'date' => $eventDate->format('d M Y'),
            ];
        }

        return $history;
    }

    public function attendEvent(int $eventId, int $userId): array
    {
        return DB::transaction(function () use ($eventId, $userId) {
            $event = Event::where('id_event', $eventId)
                ->lockForUpdate()
                ->first();

            if (!$event) {
                return [
                    'success' => false,
                    'code' => 404,
                    'message' => 'Event not found.'
                ];
            }

            $existing = EventParticipant::where('participant', $userId)
                ->where('id_event', $eventId)
                ->first();

            if ($existing) {
                return [
                    'success' => false,
                    'code' => 409,
                    'message' => 'Already attended.'
                ];
            }

            if ($event->quota <= 0) {
                return [
                    'success' => false,
                    'code' => 400,
                    'message' => 'Event is full.'
                ];
            }

            $participant = new EventParticipant();
            $participant->participant = $userId;
            $participant->id_event = $eventId;
            $participant->save();

            $event->decrement('quota');

            return [
                'success' => true,
                'code' => 200,
                'message' => 'Successfully registered for event'
            ];
        });
    }

    public function getEventById(int $eventId, ?int $userId = null): ?array
    {
        $event = Event::where('id_event', $eventId)->first();
        
        if (!$event) {
            return null;
        }

        return $this->getEventDetails($event, $userId);
    }
}
