<?php
namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\SeatHold;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class BookingController extends Controller {

    public function store(Request $request) {
        $validator = Validator::make($request->all(), [
            'from_location'    => 'required|string',
            'to_location'      => 'required|string',
            'trip_type'        => 'required|string',
            'travel_date'      => 'required|date|after_or_equal:today',
            'departure_time'   => 'required|string',
            'arrival_time'     => 'required|string',
            'duration'         => 'required|string',
            'passengers'       => 'required|integer|min:1',
            'seats'            => 'required|array|min:1',
            'seats.*'          => 'required|string|max:10|distinct',
            'passenger_name'   => 'required|string',
            'passenger_email'  => 'required|email',
            'passenger_phone'  => 'required|string',
            'fare_kes'         => 'required|numeric',
            'total_kes'        => 'required|numeric',
            'currency'         => 'required|string',
            'total_paid'       => 'required|numeric',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        $seats = array_values(array_map('strval', $request->seats));
        if (count($seats) !== (int) $request->passengers) {
            return response()->json(['success' => false, 'message' => 'Number of seats must match number of passengers.'], 422);
        }

        // Server-side authoritative pricing
        $fare = (float) $request->fare_kes;
        $passengers = (int) $request->passengers;
        $baseTotal = $fare * $passengers;

        // Loyalty: 10% off if this phone has 6+ confirmed trips
        $confirmedTrips = Booking::where('passenger_phone', $request->passenger_phone)
            ->where('status', 'confirmed')
            ->count();
        $discountPercent = $confirmedTrips >= 6 ? 10 : 0;
        $discountAmount = round($baseTotal * $discountPercent / 100, 2);
        $finalTotal = $baseTotal - $discountAmount;

        $tripKey = SeatHold::tripKey($request->from_location, $request->to_location, $request->travel_date, $request->departure_time);

        // Free seats whose unpaid hold has lapsed, so they can be sold right away
        SeatHold::where('trip_key', $tripKey)
            ->whereIn('seat_number', $seats)
            ->where('active', true)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now())
            ->update(['active' => null]);

        // Customer changed seats mid-checkout: free their own earlier unpaid hold on this trip
        $ownPending = Booking::where('passenger_phone', $request->passenger_phone)
            ->where('status', 'pending')
            ->whereDoesntHave('payment', fn ($q) => $q->where('status', 'completed'))
            ->pluck('id');
        SeatHold::where('trip_key', $tripKey)
            ->whereIn('booking_id', $ownPending)
            ->where('active', true)
            ->whereNotNull('expires_at')
            ->update(['active' => null]);

        try {
            // Booking and seat claims succeed or fail together. The unique index on
            // seat_holds means only one customer can ever hold a given seat.
            $booking = DB::transaction(function () use ($request, $seats, $tripKey, $finalTotal, $discountPercent, $discountAmount) {
                $booking = Booking::create(array_merge($request->all(), [
                    'seats'            => $seats,
                    'user_id'          => optional(\Laravel\Sanctum\PersonalAccessToken::findToken($request->bearerToken() ?? ''))->tokenable_id,
                    'total_kes'        => $finalTotal,
                    'total_paid'       => $finalTotal,
                    'discount_percent' => $discountPercent,
                    'discount_amount'  => $discountAmount,
                    'status'           => 'pending',
                ]));

                $expires = now()->addMinutes((int) env('SEAT_HOLD_MINUTES', 10));
                foreach ($seats as $seat) {
                    SeatHold::create([
                        'booking_id'  => $booking->id,
                        'trip_key'    => $tripKey,
                        'seat_number' => $seat,
                        'active'      => true,
                        'expires_at'  => $expires,
                    ]);
                }

                return $booking;
            });
        } catch (UniqueConstraintViolationException $e) {
            $taken = SeatHold::where('trip_key', $tripKey)
                ->whereIn('seat_number', $seats)
                ->where('active', true)
                ->pluck('seat_number');

            return response()->json([
                'success' => false,
                'message' => 'Sorry, some of those seats were just taken. Please pick again.',
                'taken_seats' => $taken,
            ], 409);
        }

        return response()->json([
            'success' => true,
            'booking' => $booking,
            'discount_percent' => $discountPercent,
            'discount_amount' => $discountAmount,
            'hold_expires_in_minutes' => (int) env('SEAT_HOLD_MINUTES', 10),
            'message' => 'Booking created successfully'
        ], 201);
    }

    // Seats already taken on one departure, for the seat map
    public function takenSeats(Request $request) {
        $request->validate([
            'from_location'  => 'required|string',
            'to_location'    => 'required|string',
            'travel_date'    => 'required|date',
            'departure_time' => 'required|string',
        ]);

        $tripKey = SeatHold::tripKey($request->from_location, $request->to_location, $request->travel_date, $request->departure_time);

        $taken = SeatHold::where('trip_key', $tripKey)
            ->where('active', true)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->pluck('seat_number');

        return response()->json(['success' => true, 'taken_seats' => $taken]);
    }

    // Loyalty: count confirmed bookings for a phone, return discount eligibility
    public function loyalty(Request $request) {
        $phone = $request->query('phone');
        if (! $phone) {
            return response()->json(['success' => false, 'message' => 'Phone required'], 422);
        }

        $confirmedTrips = Booking::where('passenger_phone', $phone)
            ->where('status', 'confirmed')
            ->count();

        $qualifies = $confirmedTrips >= 6;

        return response()->json([
            'success' => true,
            'confirmed_trips' => $confirmedTrips,
            'qualifies' => $qualifies,
            'discount_percent' => $qualifies ? 10 : 0,
            'trips_until_discount' => $qualifies ? 0 : max(0, 6 - $confirmedTrips),
        ]);
    }
    // Authenticated user's own bookings + loyalty status
    public function myBookings(Request $request) {
        $user = $request->user();

        // Match bookings by user_id OR by the account's email (covers guest bookings made before linking)
        $bookings = Booking::where('user_id', $user->id)
            ->orWhere('passenger_email', $user->email)
            ->orderBy('created_at', 'desc')
            ->get();

        // Loyalty counts confirmed trips by the phone numbers this user has booked with
        $phones = $bookings->pluck('passenger_phone')->filter()->unique();
        $confirmedTrips = Booking::whereIn('passenger_phone', $phones)
            ->where('status', 'confirmed')
            ->count();

        $qualifies = $confirmedTrips >= 6;

        return response()->json([
            'success' => true,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
            ],
            'bookings' => $bookings,
            'loyalty' => [
                'confirmed_trips' => $confirmedTrips,
                'qualifies' => $qualifies,
                'discount_percent' => $qualifies ? 10 : 0,
                'trips_until_discount' => $qualifies ? 0 : max(0, 6 - $confirmedTrips),
            ],
        ]);
    }

    public function show($reference) {
        $booking = Booking::with('payment')->where('booking_reference', $reference)->firstOrFail();
        return response()->json(['success' => true, 'booking' => $booking]);
    }

    public function index(Request $request) {
        $bookings = Booking::with('payment')
            ->where('passenger_email', $request->email)
            ->orderBy('created_at', 'desc')
            ->get();
        return response()->json(['success' => true, 'bookings' => $bookings]);
    }

    public function adminBookings() {
        $bookings = Booking::with('payment')
            ->orderBy('created_at', 'desc')
            ->get();
        return response()->json(['success' => true, 'bookings' => $bookings]);
    }

    public function adminUsers() {
        $users = User::orderBy('created_at', 'desc')->get()->map(function ($u) {
            $bookings = Booking::where('user_id', $u->id)
                ->orWhere('passenger_email', $u->email)
                ->get();
            $totalSpent = $bookings->where('status', 'confirmed')->sum('total_kes');
            return [
                'id'             => $u->id,
                'name'           => $u->name,
                'email'          => $u->email,
                'role'           => $u->role,
                'created_at'     => $u->created_at,
                'bookings_count' => $bookings->count(),
                'total_spent'    => (float) $totalSpent,
            ];
        });
        return response()->json(['success' => true, 'users' => $users]);
    }
}
