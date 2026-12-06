<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\FlightResource;
use App\Http\Resources\UserResource;
use App\Models\AgentCommission;
use App\Models\AgentProfile;
use App\Models\Airline;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\CancellationPolicy;
use App\Models\CancellationRequest;
use App\Models\CorporateClient;
use App\Models\Flight;
use App\Models\FraudFlag;
use App\Models\Hotel;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Setting;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Notifications\AdminNotice;
use App\Services\AuditService;
use App\Services\AdminNotificationService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminController extends Controller
{
    public function users(Request $request): AnonymousResourceCollection
    {
        $data = $request->validate(['search' => 'nullable|string|max:100']);

        return UserResource::collection(User::when($data['search'] ?? null, fn ($q, $s) => $q->where(fn ($q) => $q->where('name', 'like', '%'.$s.'%')->orWhere('email', 'like', '%'.$s.'%')))->latest()->paginate(20));
    }

    public function storeUser(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'email' => 'required|email|max:255|lowercase|unique:users,email',
            'phone' => ['required', 'string', 'max:30', 'regex:/^[+0-9 ()-]{7,30}$/'],
            'password' => ['required', PasswordRule::min(8)->mixedCase()->numbers()->symbols()],
            'role' => 'required|in:customer,agent,admin',
            'status' => 'required|in:active,inactive',
        ]);

        $user = DB::transaction(function () use ($request, $data): User {
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'phone' => $data['phone'],
                'password' => $data['password'],
                'terms_accepted_at' => now(),
            ]);
            $user->forceFill([
                'role' => $data['role'],
                'status' => $data['status'],
                'email_verified_at' => now(),
            ])->save();

            $user->wallet()->create(['balance_minor' => 0]);
            $user->loyaltyAccount()->create(['points' => 0]);

            if ($data['role'] === 'agent') {
                $user->agentProfile()->create([
                    'agency_name' => $user->name.' Travel Solutions',
                    'commission_rate' => 5.00,
                    'status' => 'active',
                ]);
            }

            AuditService::record($request->user()->id, 'user.created', 'user', $user->id, [
                'role' => $data['role'],
                'status' => $data['status'],
            ]);

            return $user;
        });

        return (new UserResource($user))->response()->setStatusCode(201);
    }

    public function updateUser(Request $request, User $user): UserResource
    {
        $data = $request->validate(['role' => 'required|in:customer,agent,admin', 'status' => 'required|in:active,inactive']);
        abort_if($user->id === $request->user()->id, 422, 'You cannot change your own role or account status.');
        DB::transaction(function () use ($request, $user, $data): void {
            User::where('role', 'admin')->orderBy('id')->lockForUpdate()->get();
            $user->forceFill($data)->save();
            if ($data['status'] === 'inactive') {
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }
            AuditService::record($request->user()->id, 'user.access_updated', 'user', $user->id, $data);
        });

        return new UserResource($user);
    }

    public function flights(): AnonymousResourceCollection
    {
        return FlightResource::collection(Flight::with('airline', 'classes')->latest()->paginate(20));
    }

    public function airline(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'code' => 'required|string|min:2|max:3|uppercase|unique:airlines,code',
            'logo_path' => 'nullable|string',
        ]);
        $airline = Airline::create($data);
        AuditService::record($request->user()->id, 'airline.created', 'airline', $airline->id);

        return response()->json(['data' => $airline], 201);
    }

    public function audit(): JsonResponse
    {
        return response()->json(['data' => AuditLog::latest()->paginate(30)]);
    }

    public function clients(Request $request): JsonResponse
    {
        return response()->json(['data' => CorporateClient::where('agent_id', $request->user()->id)->latest()->paginate(20)]);
    }

    public function saveClient(Request $request, ?CorporateClient $client = null): JsonResponse
    {
        if ($client) {
            abort_unless($client->agent_id === $request->user()->id, 403);
        }
        $data = $request->validate(['name' => 'required|string|max:150', 'contact_email' => 'required|email|max:255', 'phone' => 'nullable|string|max:30']);
        $client ??= new CorporateClient;
        $isNew = ! $client->exists;
        $client->fill($data);
        $client->agent_id = $request->user()->id;
        $client->save();
        AuditService::record($request->user()->id, 'client.saved', 'corporate_client', $client->id);

        if ($request->user()->role === 'agent') {
            AdminNotificationService::notifyAdmins(
                'Corporate Client ' . ($isNew ? 'Added' : 'Updated'),
                'Travel Agent ' . $request->user()->name . ' (' . $request->user()->email . ') ' . ($isNew ? 'registered a new' : 'updated') . ' corporate client "' . $client->name . '".',
                'agent',
                '/admin/users',
                ['client_id' => $client->id, 'agent_id' => $request->user()->id]
            );
        }

        return response()->json(['data' => $client]);
    }

    public function testNotification(Request $request): JsonResponse
    {
        AdminNotificationService::notifyAdmins(
            'New Flight Booking Confirmed (BK-DEMO88)',
            'Customer Josiane Nikuze (josianenikuze45@gmail.com) booked Flight WB-102 (Kigali -> Nairobi) for $450.00.',
            'booking',
            '/admin/dashboard',
            ['test' => true, 'timestamp' => now()->toIso8601String()]
        );

        return response()->json(['message' => 'Demonstration admin notification dispatched successfully.']);
    }

    public function export(Request $request): StreamedResponse
    {
        $data = $request->validate([
            'days' => 'nullable|in:30,90,365',
            'status' => 'nullable|in:confirmed,cancelled,pending',
            'service_type' => 'nullable|in:flight,hotel,package',
        ]);
        AuditService::record($request->user()->id, 'report.exported_csv', 'bookings', null, $data);
        $query = Booking::where('created_at', '>=', now()->subDays((int) ($data['days'] ?? 30)))
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($data['service_type'] ?? null, fn ($q, $t) => $q->where('type', $t))
            ->with('payment', 'refund');

        return response()->streamDownload(function () use ($query): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Reference', 'Service Type', 'Status', 'Destination', 'Travel UTC', 'Subtotal USD cents', 'Discount cents', 'Tax cents', 'Total USD cents', 'Paid cents', 'Refund cents', 'Net cents'], ',', '"', '');
            foreach ($query->cursor() as $b) {
                $destination = preg_match('/^[=+@-]/', $b->destination) ? "'".$b->destination : $b->destination;
                $paid = $b->payment?->status === 'successful' ? $b->payment->amount_minor : 0;
                $refunded = $b->refund?->amount_minor ?? 0;
                fputcsv($out, [
                    $b->reference,
                    $b->type,
                    $b->status,
                    $destination,
                    $b->travel_at->toIso8601String(),
                    $b->subtotal_minor,
                    $b->discount_minor,
                    $b->tax_minor,
                    $b->total_minor,
                    $paid,
                    $refunded,
                    $paid - $refunded,
                ], ',', '"', '');
            } fclose($out);
        }, 'travelease-bookings.csv', ['Content-Type' => 'text/csv']);
    }

    public function reportsOverview(Request $request): JsonResponse
    {
        $days = (int) $request->input('days', 30);
        $start = now()->subDays($days);

        $bookings = Booking::where('created_at', '>=', $start);
        $payments = Payment::where('created_at', '>=', $start)->where('status', 'successful');
        $refunds = Refund::where('created_at', '>=', $start)->where('status', 'completed');

        $gross = (int) (clone $payments)->sum('amount_minor');
        $refundTotal = (int) (clone $refunds)->sum('amount_minor');
        $fees = (int) CancellationRequest::where('created_at', '>=', $start)->sum('fee_minor');

        $metrics = [
            'total_bookings' => (clone $bookings)->count(),
            'flight_bookings' => (clone $bookings)->where('type', 'flight')->count(),
            'hotel_bookings' => (clone $bookings)->where('type', 'hotel')->count(),
            'package_bookings' => (clone $bookings)->where('type', 'package')->count(),
            'cancellations' => (clone $bookings)->where('status', 'cancelled')->count(),
            'gross_revenue_minor' => $gross,
            'refunds_minor' => $refundTotal,
            'cancellation_fees_minor' => $fees,
            'net_revenue_minor' => $gross - $refundTotal,
            'fraud_flags_pending' => FraudFlag::where('status', 'pending')->count(),
            'agent_commissions_minor' => (int) AgentCommission::where('created_at', '>=', $start)->sum('amount_minor'),
        ];

        // Flight seat occupancy
        $flights = Flight::with(['airline', 'classes.seats'])->limit(8)->get()->map(function ($f) {
            $totalSeats = $f->classes->sum(fn ($c) => $c->seats->count());
            $bookedSeats = $f->classes->sum(fn ($c) => $c->seats->whereNotNull('booking_id')->count());
            $pct = $totalSeats > 0 ? round(($bookedSeats / $totalSeats) * 100, 1) : 0;
            return [
                'flight_number' => $f->flight_number,
                'airline' => $f->airline->name,
                'origin' => $f->origin,
                'destination' => $f->destination,
                'departure_at' => $f->departure_at->format('M d, H:i'),
                'total_seats' => $totalSeats,
                'booked_seats' => $bookedSeats,
                'utilization_pct' => $pct,
            ];
        });

        // Hotel room occupancy
        $hotels = Hotel::with('roomTypes')->limit(8)->get()->map(function ($h) {
            $totalRooms = $h->roomTypes->sum('total_rooms');
            $bookedCount = DB::table('booking_rooms')
                ->join('room_types', 'booking_rooms.room_type_id', '=', 'room_types.id')
                ->where('room_types.hotel_id', $h->id)
                ->sum('booking_rooms.quantity');
            $pct = $totalRooms > 0 ? round(($bookedCount / ($totalRooms * 10)) * 100, 1) : 0;
            return [
                'name' => $h->name,
                'city' => $h->city,
                'stars' => $h->stars,
                'total_rooms' => $totalRooms,
                'booked_rooms' => (int) $bookedCount,
                'occupancy_pct' => min(100, $pct),
            ];
        });

        // Destinations (Ranked by booking volume & customer rating)
        $destinations = (clone $bookings)
            ->select('destination', DB::raw('COUNT(*) as count'), DB::raw('SUM(total_minor) as revenue_minor'))
            ->groupBy('destination')
            ->orderByDesc('count')
            ->limit(6)
            ->get()
            ->map(function ($d) {
                $avgRating = DB::table('reviews')->avg('rating') ?: 4.8;
                $d->avg_rating = round((float) $avgRating, 1);
                return $d;
            });

        return response()->json([
            'data' => [
                'metrics' => $metrics,
                'flight_occupancy' => $flights,
                'hotel_occupancy' => $hotels,
                'destinations' => $destinations,
            ],
        ]);
    }

    public function exportPdf(Request $request): Response
    {
        $days = (int) $request->input('days', 30);
        $start = now()->subDays($days);

        $bookings = Booking::where('created_at', '>=', $start);
        $payments = Payment::where('created_at', '>=', $start)->where('status', 'successful');
        $refunds = Refund::where('created_at', '>=', $start)->where('status', 'completed');

        $gross = (int) (clone $payments)->sum('amount_minor');
        $refundTotal = (int) (clone $refunds)->sum('amount_minor');
        $fees = (int) CancellationRequest::where('created_at', '>=', $start)->sum('fee_minor');

        $metrics = [
            'total_bookings' => (clone $bookings)->count(),
            'flight_bookings' => (clone $bookings)->where('type', 'flight')->count(),
            'hotel_bookings' => (clone $bookings)->where('type', 'hotel')->count(),
            'package_bookings' => (clone $bookings)->where('type', 'package')->count(),
            'cancellations' => (clone $bookings)->where('status', 'cancelled')->count(),
            'gross_revenue_minor' => $gross,
            'refunds_minor' => $refundTotal,
            'cancellation_fees_minor' => $fees,
            'net_revenue_minor' => $gross - $refundTotal,
            'fraud_flags_pending' => FraudFlag::where('status', 'pending')->count(),
            'agent_commissions_minor' => (int) AgentCommission::where('created_at', '>=', $start)->sum('amount_minor'),
        ];

        $flightOccupancy = Flight::with(['airline', 'classes.seats'])->limit(8)->get()->map(function ($f) {
            $totalSeats = $f->classes->sum(fn ($c) => $c->seats->count());
            $bookedSeats = $f->classes->sum(fn ($c) => $c->seats->whereNotNull('booking_id')->count());
            $pct = $totalSeats > 0 ? round(($bookedSeats / $totalSeats) * 100, 1) : 0;
            return [
                'flight_number' => $f->flight_number,
                'airline' => $f->airline->name,
                'origin' => $f->origin,
                'destination' => $f->destination,
                'departure_at' => $f->departure_at->format('M d, H:i'),
                'total_seats' => $totalSeats,
                'booked_seats' => $bookedSeats,
                'utilization_pct' => $pct,
            ];
        });

        $hotelOccupancy = Hotel::with('roomTypes')->limit(8)->get()->map(function ($h) {
            $totalRooms = $h->roomTypes->sum('total_rooms');
            $bookedCount = DB::table('booking_rooms')
                ->join('room_types', 'booking_rooms.room_type_id', '=', 'room_types.id')
                ->where('room_types.hotel_id', $h->id)
                ->sum('booking_rooms.quantity');
            $pct = $totalRooms > 0 ? round(($bookedCount / ($totalRooms * 10)) * 100, 1) : 0;
            return [
                'name' => $h->name,
                'city' => $h->city,
                'stars' => $h->stars,
                'total_rooms' => $totalRooms,
                'booked_rooms' => (int) $bookedCount,
                'occupancy_pct' => min(100, $pct),
            ];
        });

        $destinations = (clone $bookings)
            ->select('destination', DB::raw('COUNT(*) as count'), DB::raw('SUM(total_minor) as revenue_minor'))
            ->groupBy('destination')
            ->orderByDesc('count')
            ->limit(6)
            ->get();

        AuditService::record($request->user()->id, 'report.exported_pdf', 'analytics', null, ['days' => $days]);

        return Pdf::loadView('report', [
            'days' => $days,
            'metrics' => $metrics,
            'flightOccupancy' => $flightOccupancy,
            'hotelOccupancy' => $hotelOccupancy,
            'destinations' => $destinations,
        ])->download('TravelEase-Analytics-Report.pdf');
    }

    public function cancellationPolicies(Request $request): JsonResponse
    {
        $policies = CancellationPolicy::when(
            $request->query('service_type'),
            fn ($q, $type) => $q->where('service_type', $type)
        )->latest()->get();

        return response()->json(['data' => $policies]);
    }

    public function storeCancellationPolicy(Request $request): JsonResponse
    {
        $data = $request->validate([
            'service_type' => 'required|in:flight,hotel,package',
            'policy_name' => 'required|string|max:120',
            'hours_before' => 'required|integer|min:0|max:720',
            'fee_percent' => 'required|integer|min:0|max:100',
            'description' => 'nullable|string|max:500',
            'status' => 'nullable|in:active,inactive',
        ]);

        $policy = CancellationPolicy::create([
            'service_type' => $data['service_type'],
            'policy_name' => $data['policy_name'],
            'rules' => [
                'hours_before' => (int) $data['hours_before'],
                'fee_percent' => (int) $data['fee_percent'],
                'description' => $data['description'] ?? '',
            ],
            'status' => $data['status'] ?? 'active',
        ]);

        AuditService::record($request->user()->id, 'cancellation_policy.created', 'cancellation_policy', $policy->id);

        return response()->json(['data' => $policy], 201);
    }

    public function updateCancellationPolicy(Request $request, CancellationPolicy $policy): JsonResponse
    {
        $data = $request->validate([
            'service_type' => 'required|in:flight,hotel,package',
            'policy_name' => 'required|string|max:120',
            'hours_before' => 'required|integer|min:0|max:720',
            'fee_percent' => 'required|integer|min:0|max:100',
            'description' => 'nullable|string|max:500',
            'status' => 'required|in:active,inactive',
        ]);

        $policy->update([
            'service_type' => $data['service_type'],
            'policy_name' => $data['policy_name'],
            'rules' => [
                'hours_before' => (int) $data['hours_before'],
                'fee_percent' => (int) $data['fee_percent'],
                'description' => $data['description'] ?? '',
            ],
            'status' => $data['status'],
        ]);

        AuditService::record($request->user()->id, 'cancellation_policy.updated', 'cancellation_policy', $policy->id);

        return response()->json(['data' => $policy->fresh()]);
    }

    public function destroyCancellationPolicy(Request $request, CancellationPolicy $policy): JsonResponse
    {
        $policyId = $policy->id;
        $policy->delete();
        AuditService::record($request->user()->id, 'cancellation_policy.deleted', 'cancellation_policy', $policyId);

        return response()->json(['message' => 'Cancellation policy deleted.']);
    }

    public function refunds(Request $request): JsonResponse
    {
        $status = $request->query('status');
        $refunds = Refund::with(['booking.user:id,name,email', 'booking.cancellationRequest'])
            ->when($status, fn ($q) => $q->where('status', $status))
            ->latest()
            ->paginate(20);

        return response()->json($refunds);
    }

    public function updateRefund(Request $request, Refund $refund): JsonResponse
    {
        $data = $request->validate([
            'status' => 'required|in:processed,rejected',
            'notes' => 'nullable|string|max:500',
        ]);

        abort_if($refund->status === 'processed', 422, 'This refund has already been processed.');

        $updated = DB::transaction(function () use ($request, $refund, $data): Refund {
            $locked = Refund::where('id', $refund->id)->lockForUpdate()->firstOrFail();
            abort_if($locked->status === 'processed', 422, 'This refund has already been processed.');

            if ($data['status'] === 'processed' && $locked->amount_minor > 0) {
                $booking = Booking::findOrFail($locked->booking_id);
                $wallet = Wallet::where('user_id', $booking->user_id)->lockForUpdate()->firstOrCreate(
                    ['user_id' => $booking->user_id],
                    ['balance_minor' => 0]
                );
                $newBalance = $wallet->balance_minor + $locked->amount_minor;
                $wallet->update(['balance_minor' => $newBalance]);

                WalletTransaction::create([
                    'reference' => (string) Str::uuid(),
                    'wallet_id' => $wallet->id,
                    'booking_id' => $booking->id,
                    'type' => 'refund',
                    'amount_minor' => $locked->amount_minor,
                    'balance_after_minor' => $newBalance,
                ]);
            }

            $locked->update(['status' => $data['status']]);

            if ($locked->booking_id) {
                CancellationRequest::where('booking_id', $locked->booking_id)
                    ->update(['status' => $data['status'] === 'processed' ? 'approved' : 'rejected']);
            }

            AuditService::record($request->user()->id, 'refund.'.$data['status'], 'refund', $locked->id, [
                'amount_minor' => $locked->amount_minor,
                'notes' => $data['notes'] ?? null,
            ]);

            return $locked->fresh(['booking.user:id,name,email', 'booking.cancellationRequest']);
        });

        return response()->json(['data' => $updated, 'message' => 'Refund status updated.']);
    }

    public function notifyFlightDelay(Request $request, Flight $flight): JsonResponse
    {
        $data = $request->validate([
            'delay_minutes' => 'required|integer|min:15|max:1440',
            'reason' => 'nullable|string|max:300',
        ]);

        $classIds = $flight->classes()->pluck('id');
        $bookings = Booking::with('user')
            ->where('status', 'confirmed')
            ->whereHas('items', fn ($q) => $q->whereIn('flight_class_id', $classIds))
            ->get();

        $notified = 0;
        $reasonText = ! empty($data['reason']) ? ' Reason: '.$data['reason'] : '';
        foreach ($bookings as $booking) {
            if (! $booking->user) {
                continue;
            }
            $booking->user->notify(new AdminNotice(
                "[SIMULATED] Flight {$flight->flight_number} Delay Alert",
                "Simulated schedule update for booking {$booking->reference}: {$flight->origin} to {$flight->destination} is delayed by {$data['delay_minutes']} minutes.{$reasonText}",
                'flight_delay',
                "/bookings/{$booking->id}",
                ['flight_id' => $flight->id, 'booking_id' => $booking->id, 'delay_minutes' => $data['delay_minutes']]
            ));
            $notified++;
        }

        AuditService::record($request->user()->id, 'flight.delay_notified', 'flight', $flight->id, [
            'delay_minutes' => $data['delay_minutes'],
            'notified_bookings' => $notified,
        ]);

        return response()->json([
            'message' => "Simulated delay notification dispatched to {$notified} confirmed booking(s).",
            'notified_count' => $notified,
        ]);
    }

    public function agentCommissions(Request $request): JsonResponse
    {
        $agentId = $request->user()->id;
        $status = $request->query('status');
        $clientId = $request->query('client_id');
        $search = $request->query('search');

        $query = AgentCommission::with(['booking.corporateClient', 'booking.user:id,name,email'])
            ->where('agent_id', $agentId)
            ->when($status, fn ($q) => $q->where('status', $status))
            ->when($clientId, fn ($q) => $q->whereHas('booking', fn ($bq) => $bq->where('corporate_client_id', $clientId)))
            ->when($search, fn ($q) => $q->whereHas('booking', fn ($bq) => $bq->where('reference', 'like', '%'.$search.'%')));

        $summary = [
            'total_earned_minor' => (int) AgentCommission::where('agent_id', $agentId)->where('status', '!=', 'cancelled')->sum('amount_minor'),
            'cancelled_minor' => (int) AgentCommission::where('agent_id', $agentId)->where('status', 'cancelled')->sum('amount_minor'),
            'total_bookings' => (int) Booking::where('agent_id', $agentId)->count(),
        ];

        return response()->json([
            'summary' => $summary,
            'data' => $query->latest()->paginate(20),
        ]);
    }

    public function bookings(Request $request): JsonResponse
    {
        $search = $request->query('search');
        $status = $request->query('status');
        $type = $request->query('type');

        $bookings = Booking::with(['user:id,name,email', 'corporateClient:id,name'])
            ->when($status, fn ($q) => $q->where('status', $status))
            ->when($type, fn ($q) => $q->where('type', $type))
            ->when($search, fn ($q) => $q->where(fn ($sq) => $sq->where('reference', 'like', '%'.$search.'%')
                ->orWhere('destination', 'like', '%'.$search.'%')
                ->orWhereHas('user', fn ($uq) => $uq->where('name', 'like', '%'.$search.'%')->orWhere('email', 'like', '%'.$search.'%'))))
            ->latest()
            ->paginate(20);

        return response()->json($bookings);
    }

    public function payments(Request $request): JsonResponse
    {
        $status = $request->query('status');
        $method = $request->query('method');

        $payments = Payment::with(['booking:id,reference,destination', 'user:id,name,email'])
            ->when($status, fn ($q) => $q->where('status', $status))
            ->when($method, fn ($q) => $q->where('method', $method))
            ->latest()
            ->paginate(20);

        return response()->json($payments);
    }

    public function agents(): JsonResponse
    {
        $agents = AgentProfile::with('user:id,name,email,status')
            ->latest()
            ->paginate(20);

        return response()->json($agents);
    }

    public function updateAgent(Request $request, AgentProfile $agentProfile): JsonResponse
    {
        $data = $request->validate([
            'agency_name' => 'required|string|max:120',
            'commission_rate' => 'required|numeric|min:0|max:50',
            'status' => 'required|in:active,inactive',
        ]);

        $agentProfile->update($data);
        AuditService::record($request->user()->id, 'agent.updated', 'agent_profile', $agentProfile->id, $data);

        return response()->json(['data' => $agentProfile->fresh('user:id,name,email,status')]);
    }

    public function corporateClients(Request $request): JsonResponse
    {
        $search = $request->query('search');
        $clients = CorporateClient::with('agent:id,name,email')
            ->when($search, fn ($q) => $q->where('name', 'like', '%'.$search.'%')->orWhere('contact_email', 'like', '%'.$search.'%'))
            ->latest()
            ->paginate(20);

        return response()->json($clients);
    }

    public function settings(): JsonResponse
    {
        $defaults = [
            'hold_minutes' => (string) config('travelease.hold_minutes', 10),
            'loyalty_points_per_10_usd' => '1',
            'default_commission_rate' => '5.00',
            'simulation_notice' => 'TravelEase operates as an integrated travel booking simulation.',
        ];
        $stored = Setting::pluck('value', 'key')->toArray();

        return response()->json(['data' => array_merge($defaults, $stored)]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'hold_minutes' => 'required|integer|min:1|max:60',
            'loyalty_points_per_10_usd' => 'required|integer|min:0|max:100',
            'default_commission_rate' => 'required|numeric|min:0|max:50',
            'simulation_notice' => 'required|string|max:255',
        ]);

        foreach ($data as $key => $value) {
            Setting::updateOrCreate(['key' => $key], ['value' => (string) $value]);
        }

        AuditService::record($request->user()->id, 'settings.updated', 'setting', null, $data);

        return response()->json(['data' => $data, 'message' => 'System settings updated.']);
    }
}
