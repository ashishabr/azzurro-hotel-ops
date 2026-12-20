<?php

namespace App\Http\Controllers;

use App\Models\HotelEvent;
use App\Services\HotelApi;
use App\Services\HotelEventPoller;
use App\Services\HotelRules;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class HotelActionController extends Controller
{
    public function poll(Request $request, HotelEventPoller $poller): RedirectResponse|JsonResponse
    {
        $this->clearHotelCaches();

        try {
            $count = $poller->poll();

            return $this->respondSuccess($request, "Synced with hotel API ({$count} new events).");
        } catch (RequestException $e) {
            return $this->respondError($request, $this->extractApiError($e));
        }
    }

    public function assign(Request $request, HotelApi $api, HotelRules $rules): RedirectResponse|JsonResponse
    {
        $data = $request->validate(['booking_id' => ['required'], 'room' => ['required']]);
        $bookings = $api->bookings();
        $rooms = $api->rooms();
        $bookingList = $bookings['bookings'] ?? $bookings['data'] ?? $bookings;
        $roomList = $rooms['rooms'] ?? $rooms['data'] ?? $rooms;
        $booking = collect($bookingList)->firstWhere('booking_id', $data['booking_id']);
        $room = collect($roomList)->firstWhere('room', $data['room']);

        if (! $booking || ! $room) {
            $this->clearHotelCaches();

            return $this->respondError($request, 'Booking or room not found in latest API data.');
        }

        $noticeTexts = HotelEvent::query()
            ->where('event_type', 'notice')
            ->get()
            ->map(fn ($ev) => (string) data_get($ev->payload, 'text', ''))
            ->all();
        $restrictions = $rules->parseNoticeRestrictions($noticeTexts);

        if (! $rules->isSuitable($booking, $room, $restrictions['floors'], $restrictions['rooms'])) {
            $this->clearHotelCaches();

            return $this->respondError($request, 'Room is not suitable, available, or is blocked by an active notice.');
        }

        try {
            $response = $api->assign($data['booking_id'], $data['room']);
            $this->audit('assign', 'booking', (string) $data['booking_id'], $data, $response);
            $this->clearHotelCaches();

            return $this->respondSuccess($request, "Assigned booking #{$data['booking_id']} to room {$data['room']}.");
        } catch (RequestException $e) {
            return $this->respondError($request, $this->extractApiError($e));
        }
    }

    public function clean(Request $request, HotelApi $api): RedirectResponse|JsonResponse
    {
        $data = $request->validate(['room' => ['required']]);
        $rooms = $api->rooms();
        $list = $rooms['rooms'] ?? $rooms['data'] ?? $rooms;
        $room = collect($list)->firstWhere('room', $data['room']);
        if (! $room) {
            $this->clearHotelCaches();

            return $this->respondError($request, 'Room not found.', 404);
        }

        if (($room['occupied_by'] ?? null) !== null) {
            $this->clearHotelCaches();

            return $this->respondError($request, 'Cannot clean an occupied room.');
        }

        if (($room['cleaner_inside'] ?? false) === true) {
            $this->clearHotelCaches();

            return $this->respondError($request, 'A cleaner is already inside this room.');
        }

        try {
            $response = $api->clean($data['room']);
            $this->audit('clean', 'room', (string) $data['room'], $data, $response);
            $this->clearHotelCaches();
            $readyAt = data_get($response, 'ready_at');
            $suffix = is_string($readyAt) && $readyAt !== '' ? " (ready at {$readyAt})" : '';

            return $this->respondSuccess($request, "Cleaner dispatched to room {$data['room']}{$suffix}.");
        } catch (RequestException $e) {
            return $this->respondError($request, $this->extractApiError($e));
        }
    }

    public function repair(Request $request, HotelApi $api): RedirectResponse|JsonResponse
    {
        $data = $request->validate(['room' => ['required']]);
        $rooms = $api->rooms();
        $list = $rooms['rooms'] ?? $rooms['data'] ?? $rooms;
        $room = collect($list)->firstWhere('room', $data['room']);
        if (! $room) {
            $this->clearHotelCaches();

            return $this->respondError($request, 'Room not found.', 404);
        }

        try {
            $response = $api->repair($data['room']);
            $this->audit('repair', 'room', (string) $data['room'], $data, $response);
            $this->clearHotelCaches();
            $readyAt = data_get($response, 'ready_at');
            $suffix = is_string($readyAt) && $readyAt !== '' ? " (ready at {$readyAt})" : '';

            return $this->respondSuccess($request, "Repair person dispatched to room {$data['room']}{$suffix}.");
        } catch (RequestException $e) {
            return $this->respondError($request, $this->extractApiError($e));
        }
    }

    public function reply(Request $request, HotelApi $api): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'message_id' => ['required'],
            'text' => ['required', 'string', 'max:2000'],
            'topics' => ['required', 'array', 'min:1'],
            'topics.*' => [Rule::in(['room_problem', 'noise', 'late_arrival', 'early_checkin', 'refund', 'lost_property', 'safety', 'question'])],
            'escalate' => ['sometimes', 'boolean'],
        ]);

        $escalate = (bool) ($data['escalate'] ?? false);
        $mustEscalate = in_array('refund', $data['topics'], true) || in_array('safety', $data['topics'], true);
        if ($mustEscalate && ! $escalate) {
            return $this->respondError($request, 'Refund and safety messages must be escalated.');
        }

        try {
            $response = $api->reply($data['message_id'], $data['text'], $data['topics'], $escalate);
            $this->audit('reply', 'message', (string) $data['message_id'], [
                ...$data,
                'escalate' => $escalate,
            ], $response);
            $this->clearHotelCaches();

            return $this->respondSuccess($request, "Reply sent for message #{$data['message_id']}.");
        } catch (RequestException $e) {
            return $this->respondError($request, $this->extractApiError($e));
        }
    }

    private function respondSuccess(Request $request, string $message): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'message' => $message]);
        }

        return back()->with('success', $message);
    }

    private function respondError(Request $request, string $message, int $status = 422): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['ok' => false, 'message' => $message], $status);
        }

        return back()->withInput()->withErrors(['action' => $message]);
    }

    private function clearHotelCaches(): void
    {
        Cache::forget('hotel.status');
        Cache::forget('hotel.rooms');
        Cache::forget('hotel.bookings');
        Cache::forget('hotel.events.polled');
    }

    private function extractApiError(RequestException $e): string
    {
        $message = $e->response?->json('error') ?? $e->response?->json('message');
        if (is_string($message) && $message !== '') {
            return "Hotel API error (HTTP {$e->response?->status()}): {$message}";
        }

        return 'Hotel API request failed: '.$e->getMessage();
    }

    private function audit(string $action, string $type, string $id, array $request, array $response): void
    {
        DB::table('hotel_audits')->insert([
            'user_id' => auth()->id(),
            'action' => $action,
            'entity_type' => $type,
            'entity_id' => $id,
            'request_payload' => json_encode($request),
            'response_payload' => json_encode($response),
            'result' => 'success',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
