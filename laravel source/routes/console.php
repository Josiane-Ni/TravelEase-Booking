<?php

use App\Models\Booking;
use App\Models\FlightClass;
use App\Models\FlightSeat;
use App\Models\InventoryHold;
use App\Notifications\TravelNotice;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('travel:expire-holds', function (): void {
    $count = 0;
    foreach (InventoryHold::where('status', 'active')->where('expires_at', '<=', now())->orderBy('id')->cursor() as $hold) {
        DB::transaction(function () use ($hold, &$count): void {
            if ($hold->flight_class_id) {
                FlightClass::whereKey($hold->flight_class_id)->lockForUpdate()->first();
            }
            $locked = InventoryHold::whereKey($hold->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'active' && $locked->expires_at->isPast()) {
                $locked->update(['status' => 'expired']);
                if ($locked->flight_class_id) {
                    FlightSeat::where('inventory_hold_id', $locked->id)->update(['inventory_hold_id' => null]);
                }
                $count++;
            }
        }, 3);
    }
    $this->info('Expired '.$count.' inventory holds.');
})->purpose('Release expired demonstration flight seat and inventory holds');

Schedule::command('travel:expire-holds')->everyMinute()->withoutOverlapping();

Artisan::command('travel:send-reminders', function (): void {
    $sent = 0;
    // Reminders for upcoming trips within 48 hours
    $upcomingBookings = Booking::with(['user', 'documents'])
        ->where('status', 'confirmed')
        ->whereBetween('travel_at', [now(), now()->addHours(48)])
        ->get();

    foreach ($upcomingBookings as $booking) {
        if (! $booking->user) continue;

        // Trip reminder
        $booking->user->notify(new TravelNotice(
            'Upcoming Trip Reminder: ' . $booking->destination,
            "Your simulated reservation ({$booking->reference}) to {$booking->destination} is scheduled for {$booking->travel_at->format('M d, Y H:i')}. Please check your flight/hotel details."
        ));
        $sent++;

        // Missing documents check
        $missing = $booking->documents->where('available', false);
        if ($missing->isNotEmpty()) {
            $docList = $missing->pluck('name')->join(', ');
            $booking->user->notify(new TravelNotice(
                'Missing Travel Documents: ' . $booking->reference,
                "Please review your travel checklist for booking {$booking->reference}. Pending items: {$docList}."
            ));
            $sent++;
        }
    }

    $this->info("Dispatched {$sent} travel and document reminders.");
})->purpose('Send automated trip reminders and document checklists for upcoming travel');

Schedule::command('travel:send-reminders')->daily()->withoutOverlapping();

Artisan::command('inspire', function (): void {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
