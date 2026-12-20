<?php

return [
    'api_base_url' => env('HOTEL_API_BASE_URL', 'https://ai-interview.azzurrohotels.com/api/hotel/v1'),
    'api_key' => env('HOTEL_API_KEY'),
    'poll_seconds' => (int) env('HOTEL_POLL_SECONDS', 10),
    'auto_actions' => (bool) env('HOTEL_AUTO_ACTIONS', false),
    'day_start' => '06:00',
    'day_end' => '22:00',
    'cleaning_minutes' => 30,
    'cleaning_deadline_minutes' => 240,
    'cleaner_count' => 2,
    'repair_minutes' => 45,
    'repair_deadline_minutes' => 120,
    'repair_person_count' => 1,
    'message_deadline_minutes' => 120,
    'safety_deadline_minutes' => 30,
    'arrival_wait_minutes' => 30,
];
