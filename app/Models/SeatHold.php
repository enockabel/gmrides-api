<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SeatHold extends Model
{
    protected $fillable = ['booking_id', 'trip_key', 'seat_number', 'active', 'expires_at'];

    protected $casts = [
        'active' => 'boolean',
        'expires_at' => 'datetime',
    ];

    /** One string that identifies a single bus departure. */
    public static function tripKey(string $from, string $to, string $date, string $time): string
    {
        return implode('|', [$from, $to, substr($date, 0, 10), $time]);
    }

    public static function tripKeyFor(Booking $b): string
    {
        return self::tripKey($b->from_location, $b->to_location, (string) $b->travel_date, $b->departure_time);
    }
}
