<?php

namespace Tests\Feature;

use App\Models\HotelEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HotelDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config([
            'hotel.api_key' => 'test-key',
            'hotel.api_base_url' => 'https://ai-interview.azzurrohotels.com/api/hotel/v1',
        ]);
    }

    public function test_dashboard_surfaces_specific_api_error_when_no_hotel_day_is_running(): void
    {
        $user = User::factory()->create();

        Http::fake([
            'https://ai-interview.azzurrohotels.com/api/hotel/v1/*' => Http::response([
                'error' => 'No hotel day is running. Start one on your interview page.',
            ], 409),
        ]);

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee('Hotel API error (HTTP 409): No hotel day is running. Start one on your interview page.');
        $response->assertSee('API offline');
        $response->assertSee('id="maintenance"', false);
    }

    public function test_dashboard_syncs_rooms_bookings_and_events(): void
    {
        $user = User::factory()->create();

        Http::fake([
            'https://ai-interview.azzurrohotels.com/api/hotel/v1/status*' => Http::response([
                'hotel_time' => '08:15',
                'finished' => false,
            ]),
            'https://ai-interview.azzurrohotels.com/api/hotel/v1/rooms*' => Http::response([
                'hotel_time' => '08:15',
                'rooms' => [
                    ['room' => 101, 'floor' => 1, 'type' => 'single', 'occupied_by' => null, 'clean' => true, 'cleaner_inside' => false],
                    ['room' => 103, 'floor' => 1, 'type' => 'double', 'occupied_by' => null, 'clean' => false, 'cleaner_inside' => false],
                ],
            ]),
            'https://ai-interview.azzurrohotels.com/api/hotel/v1/bookings*' => Http::response([
                'hotel_time' => '08:15',
                'bookings' => [
                    [
                        'booking_id' => 42,
                        'guest' => 'Ada Lovelace',
                        'room_type' => 'single',
                        'children' => 0,
                        'step_free' => true,
                        'nights' => 2,
                        'status' => 'arriving',
                        'room' => null,
                        'comment' => 'Ground floor please',
                        'arrival_time' => '08:30',
                    ],
                ],
            ]),
            'https://ai-interview.azzurrohotels.com/api/hotel/v1/events*' => Http::response([
                'hotel_time' => '08:15',
                'events' => [
                    [
                        'event_id' => 1,
                        'type' => 'message.received',
                        'occurred_at' => '08:10',
                        'data' => ['message_id' => 99, 'booking_id' => 42, 'text' => 'Can I check in early?'],
                    ],
                    [
                        'event_id' => 2,
                        'type' => 'notice',
                        'occurred_at' => '08:12',
                        'data' => ['text' => 'VIP inspection at 11:00'],
                    ],
                ],
                'next' => 2,
            ]),
        ]);

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee('API connected');
        $response->assertSee('Ada Lovelace');
        $response->assertSee('Ground floor please');
        $response->assertSee('Can I check in early?');
        $response->assertSee('VIP inspection at 11:00');
        $this->assertDatabaseHas('hotel_events', ['event_id' => 1, 'event_type' => 'message.received']);
        $this->assertDatabaseHas('hotel_events', ['event_id' => 2, 'event_type' => 'notice']);
    }

    public function test_poll_and_action_endpoints_dispatch_requests_and_audit(): void
    {
        $user = User::factory()->create();

        Http::fake([
            'https://ai-interview.azzurrohotels.com/api/hotel/v1/events*' => Http::response([
                'events' => [
                    ['event_id' => 5, 'type' => 'notice', 'occurred_at' => '09:00', 'data' => ['text' => 'Fire drill']],
                ],
                'next' => 5,
            ]),
            'https://ai-interview.azzurrohotels.com/api/hotel/v1/rooms*' => Http::response([
                'rooms' => [
                    ['room' => 101, 'floor' => 1, 'type' => 'single', 'occupied_by' => null, 'clean' => true, 'cleaner_inside' => false],
                    ['room' => 103, 'floor' => 1, 'type' => 'double', 'occupied_by' => null, 'clean' => false, 'cleaner_inside' => false],
                ],
            ]),
            'https://ai-interview.azzurrohotels.com/api/hotel/v1/bookings*' => Http::response([
                'bookings' => [
                    ['booking_id' => 42, 'guest' => 'Ada Lovelace', 'room_type' => 'single', 'step_free' => true, 'status' => 'arriving'],
                ],
            ]),
            'https://ai-interview.azzurrohotels.com/api/hotel/v1/assign' => Http::response(['ok' => true]),
            'https://ai-interview.azzurrohotels.com/api/hotel/v1/clean' => Http::response(['ok' => true]),
            'https://ai-interview.azzurrohotels.com/api/hotel/v1/repair' => Http::response(['ok' => true]),
            'https://ai-interview.azzurrohotels.com/api/hotel/v1/reply' => Http::response(['ok' => true]),
        ]);

        $this->actingAs($user)->post(route('hotel.poll'))->assertRedirect();
        $this->assertSame(1, HotelEvent::count());

        $this->actingAs($user)->post(route('hotel.assign'), ['booking_id' => 42, 'room' => 101])->assertRedirect();
        $this->actingAs($user)->post(route('hotel.clean'), ['room' => 103])->assertRedirect();
        $this->actingAs($user)->post(route('hotel.repair'), ['room' => 103])->assertRedirect();
        $this->actingAs($user)->post(route('hotel.reply'), [
            'message_id' => 99,
            'text' => 'Yes, your room is ready.',
            'topics' => ['early_checkin'],
        ])->assertRedirect();

        $this->assertDatabaseHas('hotel_audits', ['action' => 'assign', 'entity_id' => '42']);
        $this->assertDatabaseHas('hotel_audits', ['action' => 'clean', 'entity_id' => '103']);
        $this->assertDatabaseHas('hotel_audits', ['action' => 'repair', 'entity_id' => '103']);
        $this->assertDatabaseHas('hotel_audits', ['action' => 'reply', 'entity_id' => '99']);
    }

    public function test_clean_redirects_back_with_error_when_cleaner_is_already_inside(): void
    {
        $user = User::factory()->create();

        Http::fake([
            'https://ai-interview.azzurrohotels.com/api/hotel/v1/rooms*' => Http::response([
                'rooms' => [
                    ['room' => 103, 'floor' => 1, 'type' => 'double', 'occupied_by' => null, 'clean' => false, 'cleaner_inside' => true],
                ],
            ]),
        ]);

        $response = $this->actingAs($user)
            ->from(route('dashboard'))
            ->post(route('hotel.clean'), ['room' => 103]);

        $response->assertRedirect(route('dashboard'));
        $response->assertSessionHasErrors(['action' => 'A cleaner is already inside this room.']);
    }

    public function test_ajax_actions_and_partial_dashboard_return_json(): void
    {
        $user = User::factory()->create();

        Http::fake([
            'https://ai-interview.azzurrohotels.com/api/hotel/v1/status*' => Http::response(['hotel_time' => '10:00', 'finished' => false]),
            'https://ai-interview.azzurrohotels.com/api/hotel/v1/rooms*' => Http::response([
                'rooms' => [
                    ['room' => 103, 'floor' => 1, 'type' => 'double', 'occupied_by' => null, 'clean' => false, 'cleaner_inside' => false],
                ],
            ]),
            'https://ai-interview.azzurrohotels.com/api/hotel/v1/bookings*' => Http::response(['bookings' => []]),
            'https://ai-interview.azzurrohotels.com/api/hotel/v1/events*' => Http::response(['events' => [], 'next' => 0]),
            'https://ai-interview.azzurrohotels.com/api/hotel/v1/clean' => Http::response(['ok' => true]),
        ]);

        $this->actingAs($user)
            ->postJson(route('hotel.clean'), ['room' => 103])
            ->assertOk()
            ->assertJson(['ok' => true, 'message' => 'Cleaner dispatched to room 103.']);

        $this->actingAs($user)
            ->getJson(route('dashboard', ['partial' => 1]))
            ->assertOk()
            ->assertJsonStructure(['html', 'apiConnected', 'hotelTime'])
            ->assertJson(['apiConnected' => true, 'hotelTime' => '10:00']);
    }
}
