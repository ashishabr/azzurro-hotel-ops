<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\HotelActionController;
use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth'])->group(function () {

    Route::get('/', DashboardController::class)
        ->name('dashboard');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::post('/actions/assign',
        [HotelActionController::class, 'assign']
    )->name('hotel.assign');

    Route::post('/actions/clean',
        [HotelActionController::class, 'clean']
    )->name('hotel.clean');

    Route::post('/actions/repair',
        [HotelActionController::class, 'repair']
    )->name('hotel.repair');

    Route::post('/actions/reply',
        [HotelActionController::class, 'reply']
    )->name('hotel.reply');

    Route::post('/actions/poll',
        [HotelActionController::class, 'poll']
    )->name('hotel.poll');

});

require __DIR__.'/auth.php';
