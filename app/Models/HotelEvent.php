<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HotelEvent extends Model
{
    protected $fillable = ['event_id', 'event_type', 'occurred_at', 'payload'];
    protected $casts = ['payload' => 'array', 'occurred_at' => 'datetime'];
}
