<?php

use App\Services\HotelEventPoller;
use Illuminate\Support\Facades\Schedule;

Schedule::call(function () {
    app(HotelEventPoller::class)->poll();
})
->name('hotel-event-poll')
->everyTenSeconds()
->withoutOverlapping();
