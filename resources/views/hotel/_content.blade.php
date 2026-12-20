@if(isset($apiError))
    <div class="alert-error mb-5">{{ $apiError }}</div>
@endif

@php
    $roomList = $rooms['rooms'] ?? $rooms['data'] ?? $rooms;
    $bookingList = $bookings['bookings'] ?? $bookings['data'] ?? $bookings;
    $roomList = is_array($roomList) ? $roomList : [];
    $bookingList = is_array($bookingList) ? $bookingList : [];

    $bookingsById = collect($bookingList)->keyBy(fn ($b) => (string) ($b['booking_id'] ?? ''));

    $occupied = collect($roomList)->filter(fn ($r) => !empty($r['occupied_by']))->count();
    $dirtyRooms = collect($roomList)->filter(fn ($r) => !($r['clean'] ?? false))->values();
    $dirtyUnoccupiedCount = $dirtyRooms->filter(fn ($r) => empty($r['occupied_by']) && !($r['cleaner_inside'] ?? false))->count();
    $dirty = $dirtyRooms->count();
    $cleanersActive = collect($roomList)->filter(fn ($r) => (bool) ($r['cleaner_inside'] ?? false))->count();
    $free = collect($roomList)->filter(fn ($r) => empty($r['occupied_by']) && ($r['clean'] ?? false) && !($r['cleaner_inside'] ?? false))->count();

    $unassignedArrivals = collect($bookingList)->filter(fn ($b) => ($b['status'] ?? '') === 'arriving' && empty($b['room']))->count();
    $arrivals = collect($bookingList)->filter(fn ($b) => ($b['status'] ?? '') === 'arriving')->count();

    $eventCollection = collect($events ?? []);
    $noticeEvents = $eventCollection->where('event_type', 'notice')->values();
    $messageEvents = $eventCollection->where('event_type', 'message.received')->values();
    $repairEvents = $eventCollection->where('event_type', 'repair.finished')->values();
    $repliedIds = collect($repliedMessageIds ?? [])->map(fn ($id) => (string) $id)->all();

    $pendingMessagesCount = $messageEvents->filter(function ($msg) use ($repliedIds) {
        $msgId = (string) data_get($msg->payload, 'message_id', '');
        return $msgId !== '' && !in_array($msgId, $repliedIds, true);
    })->count();

    $sortedBookings = collect($bookingList)->sortBy(function ($b) {
        $status = $b['status'] ?? '';
        $hasRoom = !empty($b['room']);
        return match (true) {
            $status === 'arriving' && !$hasRoom => 0,
            $status === 'arriving' => 1,
            $status === 'staying' => 2,
            default => 3,
        };
    })->values();

    $topicsList = [
        'room_problem' => 'Room problem',
        'noise' => 'Noise',
        'late_arrival' => 'Late arrival',
        'early_checkin' => 'Early check-in',
        'refund' => 'Refund (Escalate)',
        'lost_property' => 'Lost property',
        'safety' => 'Safety (Escalate)',
        'question' => 'Question',
    ];

    $hasUrgentWork = $unassignedArrivals > 0 || $pendingMessagesCount > 0 || $dirtyUnoccupiedCount > 0 || $noticeEvents->isNotEmpty();

    $cleanersFree = max(0, 2 - $cleanersActive);
    $repairFree = empty($repairBusyUntil);

    $blockedFloorList = collect($blockedFloors ?? [])->map(fn ($f) => (int) $f)->all();
    $noticeRooms = collect($blockedRooms ?? [])->map(fn ($r) => (string) $r)->all();
    foreach ($roomList as $r) {
        $rFloor = (int) ($r['floor'] ?? 0);
        if (in_array($rFloor, $blockedFloorList, true)) {
            $noticeRooms[] = (string) ($r['room'] ?? '');
        }
    }
    foreach ($noticeEvents as $notice) {
        $noticeText = (string) data_get($notice->payload, 'text', '');
        if (preg_match_all('/\b([1-4]\d{2})\b/', $noticeText, $matches)) {
            foreach ($matches[1] as $nr) {
                $noticeRooms[] = (string) $nr;
            }
        }
    }
    $noticeRooms = array_values(array_unique(array_filter($noticeRooms)));

    $nextAssign = $sortedBookings->first(function ($b) use ($recommendedRoomByBooking) {
        $id = (string) ($b['booking_id'] ?? '');

        return ($b['status'] ?? '') === 'arriving'
            && empty($b['room'])
            && !empty($recommendedRoomByBooking[$id]['room'] ?? null);
    });
    $nextAssignRoom = $nextAssign ? ($recommendedRoomByBooking[(string) ($nextAssign['booking_id'] ?? '')] ?? null) : null;

    $nextMove = $sortedBookings->first(function ($b) use ($noticeRooms, $recommendedRoomByBooking) {
        $id = (string) ($b['booking_id'] ?? '');
        $room = (string) ($b['room'] ?? '');

        return ($b['status'] ?? '') !== 'checked_out'
            && $room !== ''
            && in_array($room, $noticeRooms, true)
            && !empty($recommendedRoomByBooking[$id]['room'] ?? null);
    });
    $nextMoveRoom = $nextMove ? ($recommendedRoomByBooking[(string) ($nextMove['booking_id'] ?? '')] ?? null) : null;

    $nextCleanRoom = $dirtyRooms->first(fn ($r) => empty($r['occupied_by']) && !($r['cleaner_inside'] ?? false));

    $repairKeywords = ['broken', 'leak', 'not working', 'heating', 'air conditioning', 'ac ', 'tv', 'shower', 'toilet', 'door', 'window', 'light', 'lock', 'wifi', 'hot water', 'fix', 'repair', 'dripping', 'clogged', 'flush'];
    $repairedSet = collect($repairedRoomIds ?? [])->map(fn ($id) => (string) $id)->all();
    $roomsNeedingRepair = [];
    $nextRepairTarget = null;
    foreach ($messageEvents as $msg) {
        $textLower = strtolower((string) data_get($msg->payload, 'text', ''));
        $mentionsIssue = collect($repairKeywords)->contains(fn ($kw) => str_contains($textLower, $kw));
        if (!$mentionsIssue) {
            continue;
        }
        $msgBId = (string) data_get($msg->payload, 'booking_id', '');
        $msgB = $bookingsById->get($msgBId);
        $msgR = $msgB['room'] ?? collect($roomList)->firstWhere('occupied_by', (int) $msgBId)['room'] ?? collect($roomList)->firstWhere('occupied_by', $msgBId)['room'] ?? null;
        if ($msgR && !in_array((string) $msgR, $repairedSet, true)) {
            $roomsNeedingRepair[] = (string) $msgR;
            if ($nextRepairTarget === null) {
                $nextRepairTarget = ['room' => $msgR, 'guest' => $msgB['guest'] ?? ('Booking #'.$msgBId)];
            }
        }
    }
    $roomsNeedingRepair = array_values(array_unique($roomsNeedingRepair));
@endphp

{{-- Sticky live summary & 1-click recommended actions --}}
<div class="sticky top-0 z-20 -mx-2 px-3 py-3 mb-5 rounded-xl border border-slate-200 bg-white/95 backdrop-blur shadow-sm">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-2 text-xs">
            <span class="inline-flex items-center gap-1.5 rounded-lg px-2.5 py-1 font-medium {{ $cleanersFree > 0 ? 'bg-emerald-50 text-emerald-800 border border-emerald-200' : 'bg-amber-50 text-amber-900 border border-amber-200' }}">
                <span class="h-2 w-2 rounded-full {{ $cleanersFree > 0 ? 'bg-emerald-500' : 'bg-amber-500' }}"></span>
                Cleaners free: <strong>{{ $cleanersFree }}/2</strong>
            </span>
            <span class="inline-flex items-center gap-1.5 rounded-lg px-2.5 py-1 font-medium {{ $repairFree ? 'bg-emerald-50 text-emerald-800 border border-emerald-200' : 'bg-amber-50 text-amber-900 border border-amber-200' }}">
                <span class="h-2 w-2 rounded-full {{ $repairFree ? 'bg-emerald-500' : 'bg-amber-500' }}"></span>
                @if($repairFree)
                    Maintainer free: <strong>1/1</strong>
                @else
                    Maintainer busy: <strong>Room {{ $repairBusyRoom }} (until {{ $repairBusyUntil }})</strong>
                @endif
            </span>
            <span class="inline-flex items-center gap-1.5 rounded-lg bg-slate-100 px-2.5 py-1 text-slate-700">
                Time: <strong>{{ data_get($status, 'hotel_time', '—') }}</strong>
            </span>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @if($nextAssign && $nextAssignRoom)
                <form method="POST" action="{{ route('hotel.assign') }}" data-ajax-form>
                    @csrf
                    <input type="hidden" name="booking_id" value="{{ $nextAssign['booking_id'] }}">
                    <input type="hidden" name="room" value="{{ $nextAssignRoom['room'] }}">
                    <button type="submit" class="rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-indigo-700">
                        Recommended Assign: {{ $nextAssign['guest'] ?? '#'.$nextAssign['booking_id'] }} → Room {{ $nextAssignRoom['room'] }}
                    </button>
                </form>
            @endif

            @if($nextMove && $nextMoveRoom)
                <form method="POST" action="{{ route('hotel.assign') }}" data-ajax-form>
                    @csrf
                    <input type="hidden" name="booking_id" value="{{ $nextMove['booking_id'] }}">
                    <input type="hidden" name="room" value="{{ $nextMoveRoom['room'] }}">
                    <button type="submit" class="rounded-lg bg-indigo-700 px-3 py-1.5 text-xs font-medium text-white hover:bg-indigo-800">
                        Recommended Move: {{ $nextMove['guest'] ?? '#'.$nextMove['booking_id'] }} ({{ $nextMove['room'] }} → {{ $nextMoveRoom['room'] }})
                    </button>
                </form>
            @endif

            @if($nextCleanRoom && $cleanersFree > 0)
                <form method="POST" action="{{ route('hotel.clean') }}" data-ajax-form>
                    @csrf
                    <input type="hidden" name="room" value="{{ $nextCleanRoom['room'] }}">
                    <button type="submit" class="rounded-lg bg-amber-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-amber-700">
                        Recommended Clean: Room {{ $nextCleanRoom['room'] }}
                    </button>
                </form>
            @endif

            @if($nextRepairTarget && $repairFree)
                <form method="POST" action="{{ route('hotel.repair') }}" data-ajax-form>
                    @csrf
                    <input type="hidden" name="room" value="{{ $nextRepairTarget['room'] }}">
                    <button type="submit" class="rounded-lg bg-slate-800 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-900">
                        Recommended Repair: Room {{ $nextRepairTarget['room'] }}
                    </button>
                </form>
            @endif

            @if($pendingMessagesCount > 0)
                <a href="#guest-support" class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-1.5 text-xs font-medium text-rose-800 hover:bg-rose-100">
                    {{ $pendingMessagesCount }} {{ $pendingMessagesCount === 1 ? 'message' : 'messages' }}
                </a>
            @endif
        </div>
    </div>
</div>

<div class="flex flex-col md:flex-row md:items-end justify-between gap-3 mb-6">
    <div>
        <p class="eyebrow">LIVE HOTEL OPERATIONS</p>
        <h1 class="text-2xl font-semibold tracking-tight">Shift Overview</h1>
        <p class="text-sm text-slate-500 mt-1">Assign arriving guests, dispatch cleaners &amp; repairs, and answer messages before SLA deadlines.</p>
    </div>
    <div class="text-xs text-slate-500">
        Hotel time <strong class="text-slate-800">{{ data_get($status, 'hotel_time', 'Unavailable') }}</strong>
        @if(data_get($status, 'finished') === true)
            <span class="ml-2 pill pill-neutral">Day finished</span>
        @endif
    </div>
</div>

{{-- Priority action queue so the operator immediately knows what needs attention --}}
<div class="mb-6 rounded-xl border p-4 {{ $hasUrgentWork ? 'border-indigo-200 bg-indigo-50/70' : 'border-emerald-200 bg-emerald-50/70' }}">
    <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
        <div class="text-xs font-semibold uppercase tracking-wider {{ $hasUrgentWork ? 'text-indigo-900' : 'text-emerald-900' }}">
            {{ $hasUrgentWork ? 'Action queue — what needs attention now' : 'All caught up' }}
        </div>
        <div class="text-xs {{ $hasUrgentWork ? 'text-indigo-700' : 'text-emerald-700' }}">
            Cleaners busy: <strong>{{ $cleanersActive }} / 2</strong>
        </div>
    </div>

    @if($hasUrgentWork)
        <div class="flex flex-wrap gap-2">
            @if($unassignedArrivals > 0)
                <a href="#arrivals" class="inline-flex items-center gap-1.5 rounded-lg bg-white border border-indigo-200 px-3 py-1.5 text-xs font-medium text-indigo-800 hover:bg-indigo-100">
                    <span class="h-2 w-2 rounded-full bg-indigo-600"></span>
                    {{ $unassignedArrivals }} arriving {{ $unassignedArrivals === 1 ? 'guest needs' : 'guests need' }} a room (30m wait limit)
                </a>
            @endif
            @if($pendingMessagesCount > 0)
                <a href="#guest-support" class="inline-flex items-center gap-1.5 rounded-lg bg-white border border-rose-200 px-3 py-1.5 text-xs font-medium text-rose-800 hover:bg-rose-50">
                    <span class="h-2 w-2 rounded-full bg-rose-600"></span>
                    {{ $pendingMessagesCount }} guest {{ $pendingMessagesCount === 1 ? 'message needs' : 'messages need' }} a reply
                </a>
            @endif
            @if($dirtyUnoccupiedCount > 0)
                <a href="#housekeeping" class="inline-flex items-center gap-1.5 rounded-lg bg-white border border-amber-200 px-3 py-1.5 text-xs font-medium text-amber-900 hover:bg-amber-50">
                    <span class="h-2 w-2 rounded-full bg-amber-500"></span>
                    {{ $dirtyUnoccupiedCount }} dirty {{ $dirtyUnoccupiedCount === 1 ? 'room ready' : 'rooms ready' }} for cleaning (4h SLA)
                </a>
            @endif
            @if($noticeEvents->isNotEmpty())
                <a href="#notice" class="inline-flex items-center gap-1.5 rounded-lg bg-white border border-sky-200 px-3 py-1.5 text-xs font-medium text-sky-900 hover:bg-sky-50">
                    <span class="h-2 w-2 rounded-full bg-sky-600"></span>
                    {{ $noticeEvents->count() }} active hotel {{ $noticeEvents->count() === 1 ? 'notice' : 'notices' }}
                </a>
            @endif
        </div>
    @else
        <p class="text-xs text-emerald-800">No unassigned arrivals, unanswered messages, or idle dirty rooms right now.</p>
    @endif
</div>

@if($noticeEvents->isNotEmpty())
    <div class="mb-6 rounded-xl border border-sky-200 bg-sky-50 p-4">
        <div class="text-xs font-semibold uppercase tracking-wider text-sky-800 mb-1">Active Hotel Notice</div>
        @foreach($noticeEvents as $notice)
            <p class="text-sm text-sky-950 font-medium">
                {{ data_get($notice->payload, 'text', json_encode($notice->payload)) }}
                <span class="text-xs font-normal text-sky-700 ml-2">({{ data_get($notice->payload, '_occurred_at', $notice->occurred_at?->format('H:i') ?? '—') }})</span>
            </p>
        @endforeach
    </div>
@endif

<div class="grid grid-cols-2 xl:grid-cols-4 gap-3 mb-7">
    <div class="metric"><div class="metric-label">Total rooms</div><div class="metric-value">{{ count($roomList) ?: 20 }}</div><div class="metric-note">Across 4 floors</div></div>
    <div class="metric"><div class="metric-label">Occupied</div><div class="metric-value">{{ $occupied }}</div><div class="metric-note">Currently in use</div></div>
    <div class="metric"><div class="metric-label">Ready to assign</div><div class="metric-value text-emerald-700">{{ $free }}</div><div class="metric-note">Vacant and clean</div></div>
    <div class="metric"><div class="metric-label">Need cleaning</div><div class="metric-value text-amber-700">{{ $dirty }}</div><div class="metric-note">{{ $cleanersActive }}/2 cleaners active</div></div>
</div>

<div class="grid xl:grid-cols-3 gap-5">
    <section id="rooms" class="panel xl:col-span-2">
        <div class="panel-head">
            <div>
                <h2 class="panel-title">Rooms &amp; floors</h2>
                <p class="panel-subtitle">1–2 Single · 3–4 Double · 5 Family · Step-free guests must be on Floor 1</p>
            </div>
            <span class="pill pill-neutral">{{ count($roomList) }} rooms synced</span>
        </div>

        @foreach([4, 3, 2, 1] as $floor)
            <div class="floor-row">
                <div class="floor-label">
                    <strong>Floor {{ $floor }} @if($floor === 1)<span class="text-indigo-600 font-normal">(Step-free floor)</span>@endif</strong>
                    <span>{{ collect($roomList)->where('floor', $floor)->count() }} rooms</span>
                </div>
                <div class="grid grid-cols-2 sm:grid-cols-5 gap-2">
                    @foreach(collect($roomList)->where('floor', $floor) as $room)
                        @php
                            $isOccupied = !empty($room['occupied_by']);
                            $isClean = (bool) ($room['clean'] ?? false);
                            $cleanerInside = (bool) ($room['cleaner_inside'] ?? false);
                            $occupantBooking = $isOccupied ? $bookingsById->get((string) $room['occupied_by']) : null;
                            $occupantName = $occupantBooking['guest'] ?? ('Booking #'.$room['occupied_by']);
                            $statusClass = $isOccupied
                                ? 'room-occupied'
                                : ($cleanerInside
                                    ? 'bg-sky-50 border-sky-200 text-sky-900'
                                    : ($isClean ? 'room-ready' : 'room-dirty'));
                            $statusText = $isOccupied ? 'Occupied' : ($cleanerInside ? 'Cleaning in progress' : ($isClean ? 'Ready' : 'Dirty'));
                        @endphp
                        <div class="rounded-lg border p-2.5 flex flex-col justify-between gap-2 {{ $statusClass }}">
                            <div>
                                <div class="flex items-center justify-between gap-1">
                                    <span class="text-sm font-semibold">{{ $room['room'] }}</span>
                                    <span class="text-[10px] font-medium opacity-80">{{ ucfirst($room['type'] ?? 'room') }}</span>
                                </div>
                                <div class="text-[11px] font-medium mt-0.5">{{ $statusText }}</div>
                                @if($isOccupied)
                                    <div class="text-[10px] opacity-80 truncate" title="{{ $occupantName }}">{{ $occupantName }}</div>
                                @endif
                            </div>
                            <div class="flex flex-wrap gap-1">
                                @if($cleanersFree > 0 && !$isOccupied && !$isClean && !$cleanerInside)
                                    <form method="POST" action="{{ route('hotel.clean') }}" data-ajax-form>
                                        @csrf
                                        <input type="hidden" name="room" value="{{ $room['room'] }}">
                                        <button type="submit" class="rounded bg-white/90 px-2 py-0.5 text-[10px] font-medium text-amber-900 border border-amber-300 hover:bg-white">
                                            Clean
                                        </button>
                                    </form>
                                @endif
                                @if($repairFree && in_array((string) $room['room'], $roomsNeedingRepair, true))
                                    <form method="POST" action="{{ route('hotel.repair') }}" data-ajax-form>
                                        @csrf
                                        <input type="hidden" name="room" value="{{ $room['room'] }}">
                                        <button type="submit" class="rounded bg-white/90 px-2 py-0.5 text-[10px] font-medium text-slate-700 border border-slate-300 hover:bg-white">
                                            Repair
                                        </button>
                                    </form>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        @endforeach

        @if(!$roomList)
            <p class="text-sm text-slate-500 py-8 text-center">Room data will appear after the first successful API sync.</p>
        @endif
        <div class="flex flex-wrap gap-4 mt-5 text-xs text-slate-500">
            <span class="inline-flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-full bg-emerald-500"></span> Ready</span>
            <span class="inline-flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-full bg-indigo-500"></span> Occupied</span>
            <span class="inline-flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-full bg-sky-500"></span> Cleaning in progress</span>
            <span class="inline-flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-full bg-amber-500"></span> Dirty</span>
        </div>
    </section>

    <section id="arrivals" class="panel">
        <div class="panel-head">
            <div>
                <h2 class="panel-title">Arrivals &amp; bookings</h2>
                <p class="panel-subtitle">{{ $arrivals }} arriving ({{ $unassignedArrivals }} unassigned) · report refreshes hourly</p>
            </div>
        </div>
        <div class="divide-y divide-slate-100 max-h-[38rem] overflow-y-auto pr-1">
            @forelse($sortedBookings as $booking)
                @php
                    $bookingId = (string) ($booking['booking_id'] ?? '');
                    $suitable = $suitableRoomsByBooking[$bookingId] ?? [];
                    $recommended = $recommendedRoomByBooking[$bookingId] ?? null;
                    $bStatus = $booking['status'] ?? '—';
                @endphp
                <div class="py-3.5 space-y-2">
                    <div class="flex items-start justify-between gap-2">
                        <div>
                            <div class="text-sm font-medium text-slate-900">
                                {{ $booking['guest'] ?? 'Guest' }}
                                @if(!empty($booking['step_free']))
                                    <span class="ml-1 pill pill-danger">Step-free (Floor 1)</span>
                                @endif
                            </div>
                            <div class="text-xs text-slate-500">
                                #{{ $bookingId ?: '—' }} · Needs {{ ucfirst($booking['room_type'] ?? 'room') }}
                                @if(!empty($booking['children']))
                                    · {{ $booking['children'] }} children
                                @endif
                                @if(!empty($booking['nights']))
                                    · {{ $booking['nights'] }} nights
                                @endif
                                @if(!empty($booking['arrival_time']))
                                    · Arrives {{ $booking['arrival_time'] }}
                                @elseif(!empty($booking['checkout_due']))
                                    · Checkout {{ $booking['checkout_due'] }}
                                @endif
                            </div>
                        </div>
                        <div class="text-right shrink-0">
                            <span class="pill {{ $bStatus === 'arriving' && empty($booking['room']) ? 'bg-amber-100 text-amber-900' : 'pill-neutral' }}">
                                {{ ucfirst(str_replace('_', ' ', $bStatus)) }}
                            </span>
                            @if(!empty($booking['room']))
                                <div class="text-[11px] font-medium text-indigo-700 mt-1">Room {{ $booking['room'] }}</div>
                            @endif
                        </div>
                    </div>

                    @if(!empty($booking['comment']))
                        <div class="rounded-lg bg-amber-50 border border-amber-200 px-2.5 py-1.5 text-xs text-amber-900">
                            <strong>Guest note:</strong> {{ $booking['comment'] }}
                        </div>
                    @endif

                    @if($bookingId !== '' && $bStatus !== 'checked_out')
                        @php
                            $currentRoom = (string) ($booking['room'] ?? '');
                            $needsAssign = $currentRoom === '';
                            $needsMove = $currentRoom !== '' && in_array($currentRoom, $noticeRooms, true);
                        @endphp
                        @if($needsAssign || $needsMove)
                            @if($needsMove)
                                <div class="text-[11px] font-medium text-amber-900 bg-amber-50 border border-amber-200 rounded-lg px-2.5 py-1">
                                    Notice requires moving guest out of Room {{ $currentRoom }}
                                </div>
                            @endif
                            @if(count($suitable) > 0)
                                <form method="POST" action="{{ route('hotel.assign') }}" data-ajax-form class="flex items-center gap-2 pt-1">
                                    @csrf
                                    <input type="hidden" name="booking_id" value="{{ $bookingId }}">
                                    <select name="room" class="flex-1 min-w-0 rounded-lg border-slate-200 text-xs py-1.5">
                                        @foreach($suitable as $opt)
                                            <option value="{{ $opt['room'] }}" @selected(($recommended['room'] ?? null) == $opt['room'])>
                                                Room {{ $opt['room'] }} (F{{ $opt['floor'] ?? '?' }} · {{ ucfirst($opt['type'] ?? '') }})@if(($recommended['room'] ?? null) == $opt['room']) ★ @endif
                                            </option>
                                        @endforeach
                                    </select>
                                    <button type="submit" class="shrink-0 rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-indigo-700">
                                        {{ $needsMove ? 'Move' : 'Assign' }}
                                    </button>
                                </form>
                            @elseif($needsAssign)
                                <div class="text-[11px] text-rose-700 bg-rose-50 border border-rose-200 rounded-lg px-2.5 py-1.5">
                                    No clean suitable room free right now — clean a matching room first.
                                </div>
                            @endif
                        @endif
                    @endif
                </div>
            @empty
                <p class="py-5 text-sm text-slate-500">No booking data available.</p>
            @endforelse
        </div>
    </section>
</div>

<div class="grid lg:grid-cols-2 gap-5 mt-5">
    <section id="housekeeping" class="panel">
        <div class="panel-head">
            <div>
                <h2 class="panel-title">Housekeeping</h2>
                <p class="panel-subtitle">2 cleaners · 30 min/room · clean within 4 hotel hours. Never clean an occupied room.</p>
            </div>
            <span class="pill pill-neutral">{{ $dirty }} dirty · {{ $cleanersActive }}/2 busy</span>
        </div>

        <div class="space-y-2">
            @forelse($dirtyRooms as $room)
                @php
                    $isOccupied = !empty($room['occupied_by']);
                    $cleanerInside = (bool) ($room['cleaner_inside'] ?? false);
                @endphp
                <div class="flex items-center justify-between rounded-lg border border-amber-200 bg-amber-50 px-3 py-2">
                    <div class="text-sm">
                        <strong class="text-amber-950">Room {{ $room['room'] }}</strong>
                        <span class="text-xs text-amber-800 ml-2">
                            Floor {{ $room['floor'] ?? '?' }} · {{ ucfirst($room['type'] ?? 'room') }}
                            @if($isOccupied) · Occupied (wait for checkout) @endif
                            @if($cleanerInside) · Cleaner inside now @endif
                        </span>
                    </div>
                    @if($cleanersFree > 0 && !$isOccupied && !$cleanerInside)
                        <form method="POST" action="{{ route('hotel.clean') }}" data-ajax-form>
                            @csrf
                            <input type="hidden" name="room" value="{{ $room['room'] }}">
                            <button type="submit" class="rounded-lg bg-amber-700 px-3 py-1 text-xs font-medium text-white hover:bg-amber-800">
                                Send cleaner
                            </button>
                        </form>
                    @endif
                </div>
            @empty
                <p class="text-sm text-slate-500">All rooms are clean right now.</p>
            @endforelse
        </div>
    </section>

    <section id="maintenance" class="panel">
        <div class="panel-head">
            <div>
                <h2 class="panel-title">Maintenance</h2>
                <p class="panel-subtitle">1 repair person · 45 min/job · dispatch within 2 hotel hours when something is broken.</p>
            </div>
        </div>

        @if(!$repairFree)
            <p class="text-sm text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2 mb-4">
                Maintainer is busy on <strong>Room {{ $repairBusyRoom }}</strong> until <strong>{{ $repairBusyUntil }}</strong>.
            </p>
        @elseif(count($roomsNeedingRepair) > 0)
            <form method="POST" action="{{ route('hotel.repair') }}" data-ajax-form class="flex items-center gap-2 mb-4">
                @csrf
                <select name="room" class="flex-1 min-w-0 rounded-lg border-slate-200 text-sm">
                    @foreach($roomsNeedingRepair as $rNum)
                        <option value="{{ $rNum }}">Room {{ $rNum }} (reported in guest message)</option>
                    @endforeach
                </select>
                <button type="submit" class="shrink-0 rounded-lg bg-slate-800 px-4 py-2 text-xs font-medium text-white hover:bg-slate-900">
                    Dispatch repair
                </button>
            </form>
        @else
            <p class="text-sm text-slate-500 mb-4">No rooms currently need repair.</p>
        @endif

        <div class="border-t border-slate-100 pt-3">
            <div class="text-xs font-semibold text-slate-500 uppercase tracking-wider mb-2">Recent repair completions</div>
            @forelse($repairEvents->take(5) as $ev)
                <div class="text-xs text-slate-600 py-1">
                    Room <strong>{{ data_get($ev->payload, 'room', '—') }}</strong> repair finished
                    <span class="text-slate-400">({{ data_get($ev->payload, '_occurred_at', $ev->occurred_at?->format('H:i') ?? '—') }})</span>
                </div>
            @empty
                <p class="text-xs text-slate-400">No completed repairs recorded yet.</p>
            @endforelse
        </div>
    </section>
</div>

<section id="guest-support" class="panel mt-5">
    <div class="panel-head">
        <div>
            <h2 class="panel-title">Guest support</h2>
            <p class="panel-subtitle">Answer within 2 hours (30 min for safety). Escalate refunds &amp; safety only. Never promise a refund.</p>
        </div>
        <div class="flex gap-2 flex-wrap">
            <span class="pill pill-danger">Safety: escalate + 30m SLA</span>
            <span class="pill pill-neutral">Refund: escalate, never promise</span>
        </div>
    </div>

    <div class="space-y-4">
        @forelse($messageEvents as $msg)
            @php
                $msgId = (string) data_get($msg->payload, 'message_id', '');
                $msgBookingId = (string) data_get($msg->payload, 'booking_id', '');
                $msgBooking = $bookingsById->get($msgBookingId);
                $msgGuest = $msgBooking['guest'] ?? null;
                $msgRoom = $msgBooking['room'] ?? collect($roomList)->firstWhere('occupied_by', (int) $msgBookingId)['room'] ?? collect($roomList)->firstWhere('occupied_by', $msgBookingId)['room'] ?? null;
                $alreadyReplied = $msgId !== '' && in_array($msgId, $repliedIds, true);
            @endphp
            <div class="rounded-xl border border-slate-200 p-4 {{ $alreadyReplied ? 'bg-slate-50/70' : 'bg-white' }}">
                <div class="flex items-start justify-between gap-3 mb-2">
                    <div class="text-xs text-slate-500">
                        <strong class="text-slate-800">{{ $msgGuest ?: 'Guest' }}</strong>
                        @if($msgRoom)
                            · <strong class="text-indigo-700">Room {{ $msgRoom }}</strong>
                        @endif
                        · Message #{{ $msgId ?: '—' }}
                        · Booking #{{ $msgBookingId ?: '—' }}
                        · {{ data_get($msg->payload, '_occurred_at', $msg->occurred_at?->format('H:i') ?? '—') }}
                    </div>
                    <div class="flex items-center gap-2 shrink-0">
                        @if($repairFree && $msgRoom && in_array((string) $msgRoom, $roomsNeedingRepair, true))
                            <form method="POST" action="{{ route('hotel.repair') }}" data-ajax-form>
                                @csrf
                                <input type="hidden" name="room" value="{{ $msgRoom }}">
                                <button type="submit" class="rounded-lg border border-slate-300 bg-white px-2.5 py-1 text-[11px] font-medium text-slate-700 hover:bg-slate-50">
                                    Send repair (Room {{ $msgRoom }})
                                </button>
                            </form>
                        @endif
                        @if($alreadyReplied)
                            <span class="pill bg-emerald-50 text-emerald-700">Replied</span>
                        @else
                            <span class="pill pill-danger">Needs reply</span>
                        @endif
                    </div>
                </div>
                <p class="text-sm text-slate-800 mb-3">{{ data_get($msg->payload, 'text', '') }}</p>

                @if(!$alreadyReplied && $msgId !== '')
                    <form method="POST" action="{{ route('hotel.reply') }}" data-ajax-form class="space-y-3 border-t border-slate-100 pt-3">
                        @csrf
                        <input type="hidden" name="message_id" value="{{ $msgId }}">
                        <textarea name="text" rows="2" required placeholder="Write a helpful reply (never promise a refund)..." class="w-full rounded-lg border-slate-200 text-sm"></textarea>
                        <div class="flex flex-wrap gap-3 text-xs">
                            @foreach($topicsList as $topicKey => $topicLabel)
                                <label class="inline-flex items-center gap-1.5 text-slate-700">
                                    <input type="checkbox" name="topics[]" value="{{ $topicKey }}" class="rounded border-slate-300 text-indigo-600">
                                    <span>{{ $topicLabel }}</span>
                                </label>
                            @endforeach
                        </div>
                        <div class="flex items-center justify-between gap-3">
                            <label class="inline-flex items-center gap-2 text-xs font-medium text-rose-700">
                                <input type="checkbox" name="escalate" value="1" class="rounded border-slate-300 text-rose-600">
                                <span>Escalate (required for refund or safety)</span>
                            </label>
                            <button type="submit" class="rounded-lg bg-indigo-600 px-4 py-1.5 text-xs font-medium text-white hover:bg-indigo-700">
                                Send reply
                            </button>
                        </div>
                    </form>
                @endif
            </div>
        @empty
            <p class="text-sm text-slate-500">No guest messages received yet.</p>
        @endforelse
    </div>
</section>

<section id="notice" class="panel mt-5">
    <div class="panel-head">
        <div class="flex items-center gap-3">
            <div class="h-10 w-10 rounded-xl bg-sky-50 text-sky-700 grid place-items-center">⚑</div>
            <div>
                <h2 class="panel-title">Notice &amp; live event feed</h2>
                <p class="panel-subtitle">Notice events, arrivals, checkouts, and recent hotel activity.</p>
            </div>
        </div>
    </div>

    @if($noticeEvents->isNotEmpty())
        <div class="mb-4 space-y-2">
            @foreach($noticeEvents as $notice)
                <div class="rounded-lg border border-sky-200 bg-sky-50 p-3 text-sm text-sky-950">
                    <strong>Notice:</strong> {{ data_get($notice->payload, 'text', json_encode($notice->payload)) }}
                </div>
            @endforeach
        </div>
    @else
        <p class="text-sm text-slate-500 mb-4">No notice events received yet.</p>
    @endif

    @if($eventCollection->isNotEmpty())
        <div class="border-t border-slate-100 pt-3">
            <div class="text-xs font-semibold text-slate-500 uppercase tracking-wider mb-2">Recent hotel events</div>
            <div class="max-h-56 overflow-y-auto divide-y divide-slate-100 text-xs">
                @foreach($eventCollection->take(20) as $ev)
                    <div class="py-1.5 flex items-center justify-between gap-3">
                        <div>
                            <span class="font-medium text-slate-800">#{{ $ev->event_id }} {{ $ev->event_type }}</span>
                            <span class="text-slate-500 ml-2">{{ json_encode(collect($ev->payload)->except('_occurred_at')) }}</span>
                        </div>
                        <span class="text-slate-400 shrink-0">{{ data_get($ev->payload, '_occurred_at', $ev->occurred_at?->format('H:i') ?? '—') }}</span>
                    </div>
                @endforeach
            </div>
        </div>
    @endif
</section>
