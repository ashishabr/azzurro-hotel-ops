<?php

namespace App\Http\Controllers;

use App\Models\HotelEvent;
use App\Services\HotelApi;
use App\Services\HotelEventPoller;
use App\Services\HotelRules;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Throwable;

class DashboardController extends Controller
{
    public function __invoke(Request $request, HotelApi $api, HotelEventPoller $poller, HotelRules $rules): View|JsonResponse
    {
        $events = HotelEvent::query()->orderByDesc('event_id')->limit(100)->get();
        $repliedMessageIds = DB::table('hotel_audits')
            ->where('action', 'reply')
            ->where('result', 'success')
            ->pluck('entity_id')
            ->map(fn ($id) => (string) $id)
            ->all();
        $recentAudits = DB::table('hotel_audits')
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        try {
            $status = Cache::remember('hotel.status', 5, fn () => $api->status());
            $poller->resetIfNewDay(data_get($status, 'hotel_time'));
            $rooms = Cache::remember('hotel.rooms', 5, fn () => $api->rooms());
            $bookings = Cache::remember('hotel.bookings', 30, fn () => $api->bookings());

            if (Cache::add('hotel.events.polled', true, (int) config('hotel.poll_seconds', 10))) {
                $poller->poll();
                $events = HotelEvent::query()->orderByDesc('event_id')->limit(100)->get();
            }

            $roomList = $rooms['rooms'] ?? $rooms['data'] ?? $rooms;
            $bookingList = $bookings['bookings'] ?? $bookings['data'] ?? $bookings;
            $roomList = is_array($roomList) ? $roomList : [];
            $bookingList = is_array($bookingList) ? $bookingList : [];

            $noticeTexts = $events
                ->where('event_type', 'notice')
                ->map(fn (HotelEvent $ev) => (string) data_get($ev->payload, 'text', ''))
                ->all();
            $restrictions = $rules->parseNoticeRestrictions($noticeTexts);
            $blockedFloors = $restrictions['floors'];
            $blockedRooms = $restrictions['rooms'];

            $suitableRoomsByBooking = [];
            $recommendedRoomByBooking = [];
            foreach ($bookingList as $booking) {
                $bookingId = (string) ($booking['booking_id'] ?? '');
                if ($bookingId === '') {
                    continue;
                }
                $suitableRoomsByBooking[$bookingId] = array_values(array_filter(
                    $roomList,
                    fn (array $room) => $rules->isSuitable($booking, $room, $blockedFloors, $blockedRooms)
                ));
                $recommendedRoomByBooking[$bookingId] = $rules->chooseRoom($booking, $roomList, $blockedFloors, $blockedRooms);
            }

            $hotelTime = data_get($status, 'hotel_time');
            $repairBusyUntil = null;
            $repairBusyRoom = null;
            $latestRepair = $recentAudits->firstWhere('action', 'repair');
            if ($latestRepair && is_string($hotelTime) && $hotelTime !== '') {
                $resp = json_decode((string) $latestRepair->response_payload, true) ?? [];
                $readyAt = $resp['ready_at'] ?? null;
                $dispatchedAt = $resp['hotel_time'] ?? null;
                if (is_string($readyAt) && strcmp($hotelTime, $readyAt) < 0 && (! is_string($dispatchedAt) || strcmp($hotelTime, $dispatchedAt) >= 0)) {
                    $repairBusyUntil = $readyAt;
                    $repairBusyRoom = (string) $latestRepair->entity_id;
                }
            }

            $repairedRoomIds = $recentAudits
                ->where('action', 'repair')
                ->pluck('entity_id')
                ->map(fn ($id) => (string) $id)
                ->unique()
                ->values()
                ->all();

            $payload = [
                'status' => $status,
                'rooms' => $rooms,
                'bookings' => $bookings,
                'events' => $events,
                'repliedMessageIds' => $repliedMessageIds,
                'recentAudits' => $recentAudits,
                'repairBusyUntil' => $repairBusyUntil,
                'repairBusyRoom' => $repairBusyRoom,
                'repairedRoomIds' => $repairedRoomIds,
                'blockedFloors' => $blockedFloors,
                'blockedRooms' => $blockedRooms,
                'suitableRoomsByBooking' => $suitableRoomsByBooking,
                'recommendedRoomByBooking' => $recommendedRoomByBooking,
                'apiConnected' => true,
            ];

            if ($request->boolean('partial')) {
                return response()->json([
                    'html' => view('hotel._content', $payload)->render(),
                    'apiConnected' => true,
                    'hotelTime' => data_get($status, 'hotel_time', '—'),
                ]);
            }

            return view('hotel.dashboard', $payload);
        } catch (Throwable $e) {
            report($e);

            $payload = [
                'status' => [],
                'rooms' => [],
                'bookings' => [],
                'events' => $events,
                'repliedMessageIds' => $repliedMessageIds,
                'recentAudits' => $recentAudits,
                'repairBusyUntil' => null,
                'repairBusyRoom' => null,
                'repairedRoomIds' => [],
                'blockedFloors' => [],
                'blockedRooms' => [],
                'suitableRoomsByBooking' => [],
                'recommendedRoomByBooking' => [],
                'apiConnected' => false,
                'apiError' => $this->formatApiError($e),
            ];

            if ($request->boolean('partial')) {
                return response()->json([
                    'html' => view('hotel._content', $payload)->render(),
                    'apiConnected' => false,
                    'hotelTime' => '—',
                ]);
            }

            return view('hotel.dashboard', $payload);
        }
    }

    private function formatApiError(Throwable $e): string
    {
        if ($e instanceof RequestException && $e->response !== null) {
            $statusCode = $e->response->status();
            $apiMessage = $e->response->json('error') ?? $e->response->json('message');
            if (is_string($apiMessage) && $apiMessage !== '') {
                return "Hotel API error (HTTP {$statusCode}): {$apiMessage}";
            }

            return "Hotel API returned HTTP {$statusCode}. Check server logs for details.";
        }

        if ($e->getMessage() !== '') {
            return 'Unable to sync with hotel API: '.$e->getMessage();
        }

        return 'Unable to sync with hotel API. Check connection and server logs.';
    }
}
