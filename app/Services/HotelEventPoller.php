<?php

namespace App\Services;

use App\Models\HotelEvent;
use App\Models\HotelState;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

class HotelEventPoller
{
    public function __construct(private HotelApi $api) {}

    public function resetIfNewDay(?string $hotelTime): void
    {
        if (! is_string($hotelTime) || $hotelTime === '') {
            return;
        }

        $state = HotelState::firstOrCreate(['key' => 'last_hotel_time'], ['value' => ['time' => null]]);
        $previous = data_get($state->value, 'time');

        if (is_string($previous) && $previous !== '' && strcmp($hotelTime, $previous) < 0) {
            HotelEvent::query()->delete();
            HotelState::updateOrCreate(['key' => 'event_cursor'], ['value' => ['after' => 0]]);
        }

        $state->value = ['time' => $hotelTime];
        $state->save();
    }

    public function poll(): int
    {
        $state = HotelState::firstOrCreate(['key' => 'event_cursor'], ['value' => ['after' => 0]]);
        $after = (int) data_get($state->value, 'after', 0);
        if ($after > 0 && HotelEvent::query()->count() === 0) {
            $after = 0;
            $state->value = ['after' => 0];
            $state->save();
        }
        $totalNew = 0;

        for ($page = 0; $page < 20; $page++) {
            $result = $this->api->events($after);
            $events = $result['events'] ?? $result['data'] ?? [];
            if (! is_array($events) || $events === []) {
                break;
            }

            $nextCursor = $after;

            DB::transaction(function () use ($events, &$nextCursor, &$totalNew): void {
                foreach ($events as $event) {
                    $rawId = (string) ($event['event_id'] ?? '');
                    $seq = (int) ($event['seq'] ?? 0);
                    $id = $this->parseEventId($rawId);
                    if ($id <= 0) {
                        $id = $seq;
                    }
                    if ($id <= 0) {
                        continue;
                    }

                    $payload = is_array($event['data'] ?? null) ? $event['data'] : [];
                    if ($rawId !== '') {
                        $payload['_event_id'] = $rawId;
                    }
                    if (isset($event['occurred_at'])) {
                        $payload['_occurred_at'] = $event['occurred_at'];
                    }

                    $created = HotelEvent::firstOrCreate(
                        ['event_id' => $id],
                        [
                            'event_type' => $event['type'] ?? 'unknown',
                            'occurred_at' => $this->parseOccurredAt($event['occurred_at'] ?? null),
                            'payload' => $payload,
                        ]
                    );

                    if ($created->wasRecentlyCreated) {
                        $totalNew++;
                    }

                    $nextCursor = max($nextCursor, $seq > 0 ? $seq : $id);
                }
            });

            $apiNext = isset($result['next']) ? (int) $result['next'] : $nextCursor;
            $after = max($nextCursor, $apiNext);

            $state->value = ['after' => $after];
            $state->save();

            if (count($events) < 50 && $apiNext <= $nextCursor) {
                break;
            }
        }

        return $totalNew;
    }

    private function parseEventId(string $rawId): int
    {
        if (ctype_digit($rawId)) {
            return (int) $rawId;
        }

        if (preg_match('/(\d+)/', $rawId, $matches)) {
            return (int) $matches[1];
        }

        return 0;
    }

    private function parseOccurredAt(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
