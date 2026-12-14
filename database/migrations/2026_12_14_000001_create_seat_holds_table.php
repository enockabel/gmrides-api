<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('seat_holds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_id')->constrained()->cascadeOnDelete();
            // from|to|travel_date|departure_time identifies one bus departure
            $table->string('trip_key');
            $table->string('seat_number', 10);
            // 1 while the seat is taken, NULL once released.
            // Unique index ignores NULLs, so released rows never block a resale.
            $table->boolean('active')->nullable()->default(true);
            // NULL once paid (permanent); otherwise the time the hold lapses
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->unique(['trip_key', 'seat_number', 'active'], 'seat_holds_one_active');
            $table->index(['active', 'expires_at']);
        });

        // Protect seats already sold for upcoming trips
        $bookings = DB::table('bookings')
            ->where('status', 'confirmed')
            ->whereDate('travel_date', '>=', now()->toDateString())
            ->get();

        foreach ($bookings as $b) {
            $key = implode('|', [$b->from_location, $b->to_location, substr($b->travel_date, 0, 10), $b->departure_time]);
            foreach ((array) json_decode($b->seats, true) as $seat) {
                DB::table('seat_holds')->insertOrIgnore([
                    'booking_id' => $b->id,
                    'trip_key' => $key,
                    'seat_number' => (string) $seat,
                    'active' => true,
                    'expires_at' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void {
        Schema::dropIfExists('seat_holds');
    }
};
