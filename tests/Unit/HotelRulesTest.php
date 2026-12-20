<?php

namespace Tests\Unit;

use App\Services\HotelRules;
use PHPUnit\Framework\TestCase;

class HotelRulesTest extends TestCase
{
    public function test_room_type_is_derived_from_last_digit(): void
    {
        $rules = new HotelRules();
        self::assertSame('single', $rules->roomTypeForRoom(301));
        self::assertSame('single', $rules->roomTypeForRoom(302));
        self::assertSame('double', $rules->roomTypeForRoom(303));
        self::assertSame('double', $rules->roomTypeForRoom(304));
        self::assertSame('family', $rules->roomTypeForRoom(305));
    }

    public function test_floor_is_derived_from_room_number(): void
    {
        self::assertSame(3, (new HotelRules())->floorForRoom(304));
    }

    public function test_bigger_room_is_allowed_but_smaller_is_not(): void
    {
        $rules = new HotelRules();
        $booking = ['room_type' => 'double'];
        self::assertGreaterThanOrEqual(
            $rules->typeRank('double'),
            $rules->typeRank('family')
        );
        self::assertLessThan(
            $rules->typeRank('double'),
            $rules->typeRank('single')
        );
    }
}
