<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class HotelApi
{
    private function client(): PendingRequest
    {
        $key = config('hotel.api_key');
        if (!$key) {
            throw new RuntimeException('HOTEL_API_KEY is not configured.');
        }

        return Http::baseUrl(rtrim(config('hotel.api_base_url'), '/'))
            ->withToken($key)
            ->acceptJson()
            ->asJson()
            ->connectTimeout(5)
            ->timeout(15)
            ->retry(2, 250, throw: false);
    }

    public function get(string $path, array $query = []): array
    {
        return $this->client()->get($path, $query)->throw()->json() ?? [];
    }

    public function post(string $path, array $payload): array
    {
        return $this->client()->post($path, $payload)->throw()->json() ?? [];
    }

    public function status(): array { return $this->get('/status'); }
    public function rooms(): array { return $this->get('/rooms'); }
    public function bookings(): array { return $this->get('/bookings'); }
    public function events(int $after = 0): array { return $this->get('/events', ['after' => $after]); }

    public function assign(string|int $bookingId, string|int $room): array
    {
        return $this->post('/assign', ['booking_id' => $bookingId, 'room' => $room]);
    }

    public function clean(string|int $room): array
    {
        return $this->post('/clean', ['room' => $room]);
    }

    public function repair(string|int $room): array
    {
        return $this->post('/repair', ['room' => $room]);
    }

    public function reply(string|int $messageId, string $text, array $topics, bool $escalate): array
    {
        return $this->post('/reply', [
            'message_id' => $messageId,
            'text' => $text,
            'topics' => array_values(array_unique($topics)),
            'escalate' => $escalate,
        ]);
    }
}
