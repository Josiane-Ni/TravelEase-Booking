<?php

namespace Tests\Feature;

use App\Models\AgentCommission;
use App\Models\Airline;
use App\Models\Booking;
use App\Models\CancellationPolicy;
use App\Models\CorporateClient;
use App\Models\Flight;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GapClosureTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_create_users_and_non_admins_are_forbidden(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);
        $this->actingAs($customer)->postJson('/api/v1/admin/users', [
            'name' => 'Blocked User',
            'email' => 'blocked@example.test',
            'phone' => '+250788000111',
            'password' => 'Secure!Pass123',
            'role' => 'agent',
            'status' => 'active',
        ])->assertForbidden();

        $admin = User::factory()->create(['role' => 'admin']);
        $res = $this->actingAs($admin)->postJson('/api/v1/admin/users', [
            'name' => 'Created Agent',
            'email' => 'created.agent@example.test',
            'phone' => '+250788000222',
            'password' => 'Secure!Pass123',
            'role' => 'agent',
            'status' => 'active',
        ]);

        $res->assertCreated()->assertJsonPath('data.role', 'agent');
        $created = User::where('email', 'created.agent@example.test')->first();
        $this->assertNotNull($created?->email_verified_at);
        $this->assertNotNull($created?->wallet);
        $this->assertNotNull($created?->loyaltyAccount);
        $this->assertNotNull($created?->agentProfile);
    }

    public function test_admin_can_crud_cancellation_policies(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $create = $this->actingAs($admin)->postJson('/api/v1/admin/cancellation-policies', [
            'service_type' => 'hotel',
            'policy_name' => 'Flexible 48h Hotel Policy',
            'hours_before' => 48,
            'fee_percent' => 15,
            'description' => '15% fee within 48 hours of check-in.',
            'status' => 'active',
        ])->assertCreated();

        $policyId = $create->json('data.id');
        $this->actingAs($admin)->getJson('/api/v1/admin/cancellation-policies')
            ->assertOk()
            ->assertJsonFragment(['policy_name' => 'Flexible 48h Hotel Policy']);

        $this->actingAs($admin)->putJson("/api/v1/admin/cancellation-policies/{$policyId}", [
            'service_type' => 'hotel',
            'policy_name' => 'Updated Hotel Policy',
            'hours_before' => 24,
            'fee_percent' => 10,
            'status' => 'inactive',
        ])->assertOk()->assertJsonPath('data.status', 'inactive');

        $this->actingAs($admin)->deleteJson("/api/v1/admin/cancellation-policies/{$policyId}")
            ->assertOk();
        $this->assertNull(CancellationPolicy::find($policyId));
    }

    public function test_admin_can_approve_pending_refund_and_cannot_reprocess(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $customer = User::factory()->create(['role' => 'customer']);
        $wallet = $customer->wallet()->firstOrCreate([], ['balance_minor' => 0]);
        $wallet->update(['balance_minor' => 1000]);

        $booking = Booking::create([
            'reference' => 'TE-REFUND-001',
            'user_id' => $customer->id,
            'type' => 'flight',
            'destination' => 'Dubai',
            'travel_at' => now()->addDays(5),
            'subtotal_minor' => 22500,
            'tax_minor' => 2500,
            'total_minor' => 25000,
            'status' => 'cancelled',
            'cancellation_policy' => ['hours' => 24, 'fee_percent' => 10],
        ]);

        $payment = Payment::create([
            'reference' => 'PAY-001',
            'booking_id' => $booking->id,
            'user_id' => $customer->id,
            'method' => 'wallet',
            'amount_minor' => 25000,
            'status' => 'succeeded',
            'paid_at' => now(),
        ]);

        $refund = Refund::create([
            'reference' => 'REF-001',
            'booking_id' => $booking->id,
            'payment_id' => $payment->id,
            'amount_minor' => 22500,
            'status' => 'pending',
        ]);

        $this->actingAs($admin)->getJson('/api/v1/admin/refunds')
            ->assertOk()
            ->assertJsonFragment(['reference' => 'REF-001']);

        $this->actingAs($admin)->putJson("/api/v1/admin/refunds/{$refund->id}", [
            'status' => 'processed',
            'notes' => 'Exception approved',
        ])->assertOk()->assertJsonPath('data.status', 'processed');

        $this->assertEquals(23500, $wallet->fresh()->balance_minor);

        // Duplicate processing is blocked
        $this->actingAs($admin)->putJson("/api/v1/admin/refunds/{$refund->id}", [
            'status' => 'processed',
        ])->assertUnprocessable();
    }

    public function test_admin_can_send_simulated_flight_delay_notifications(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $customer = User::factory()->create(['role' => 'customer']);
        $airline = Airline::create(['name' => 'RwandAir', 'code' => 'WB']);
        $flight = Flight::create([
            'airline_id' => $airline->id,
            'flight_number' => 'WB500',
            'origin' => 'Kigali',
            'destination' => 'Nairobi',
            'departure_at' => now()->addDays(2),
            'arrival_at' => now()->addDays(2)->addHours(2),
            'status' => 'scheduled',
            'cancellation_hours' => 24,
            'cancellation_fee_percent' => 10,
        ]);

        $class = $flight->classes()->create([
            'name' => 'Economy',
            'fare_minor' => 24000,
            'tax_minor' => 2500,
        ]);

        $booking = Booking::create([
            'reference' => 'TE-DELAY-001',
            'user_id' => $customer->id,
            'type' => 'flight',
            'destination' => 'Nairobi',
            'travel_at' => now()->addDays(2),
            'subtotal_minor' => 21500,
            'tax_minor' => 2500,
            'total_minor' => 24000,
            'status' => 'confirmed',
            'cancellation_policy' => ['hours' => 24, 'fee_percent' => 10],
        ]);
        $booking->items()->create([
            'flight_class_id' => $class->id,
            'quantity' => 1,
            'unit_fare_minor' => 24000,
            'unit_tax_minor' => 2500,
            'snapshot' => ['flight_number' => 'WB500'],
        ]);

        $this->actingAs($admin)->postJson("/api/v1/admin/flights/{$flight->id}/notify-delay", [
            'delay_minutes' => 45,
            'reason' => 'Weather hold',
        ])->assertOk()->assertJsonPath('notified_count', 1);

        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $customer->id,
        ]);
    }

    public function test_agent_can_view_commissions_and_filtered_bookings(): void
    {
        $agent = User::factory()->create(['role' => 'agent']);
        $client = CorporateClient::create([
            'agent_id' => $agent->id,
            'name' => 'Acme Corp',
            'contact_email' => 'travel@acme.test',
            'phone' => '+250788123123',
        ]);

        $booking = Booking::create([
            'reference' => 'TE-AGT-001',
            'user_id' => $agent->id,
            'agent_id' => $agent->id,
            'corporate_client_id' => $client->id,
            'type' => 'flight',
            'destination' => 'Paris',
            'travel_at' => now()->addDays(7),
            'subtotal_minor' => 90000,
            'tax_minor' => 10000,
            'total_minor' => 100000,
            'status' => 'confirmed',
            'cancellation_policy' => ['hours' => 24, 'fee_percent' => 10],
        ]);

        AgentCommission::create([
            'agent_id' => $agent->id,
            'booking_id' => $booking->id,
            'amount_minor' => 5000,
            'status' => 'earned',
        ]);

        $this->actingAs($agent)->getJson('/api/v1/agent/commissions?search=TE-AGT-001')
            ->assertOk()
            ->assertJsonPath('summary.total_earned_minor', 5000)
            ->assertJsonFragment(['reference' => 'TE-AGT-001']);
    }

    public function test_admin_can_monitor_bookings_payments_agents_clients_and_settings(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $agent = User::factory()->create(['role' => 'agent']);
        $profile = $agent->agentProfile()->create([
            'agency_name' => 'Kigali Travels',
            'commission_rate' => 5.00,
            'status' => 'active',
        ]);
        $client = CorporateClient::create([
            'agent_id' => $agent->id,
            'name' => 'Rwanda Tech Corp',
            'contact_email' => 'ops@rwandatech.test',
            'phone' => '+250788333444',
        ]);

        $booking = Booking::create([
            'reference' => 'TE-MON-001',
            'user_id' => $agent->id,
            'agent_id' => $agent->id,
            'corporate_client_id' => $client->id,
            'type' => 'flight',
            'destination' => 'London',
            'travel_at' => now()->addDays(4),
            'subtotal_minor' => 50000,
            'tax_minor' => 5000,
            'total_minor' => 55000,
            'status' => 'confirmed',
            'cancellation_policy' => ['hours' => 24, 'fee_percent' => 10],
        ]);
        Payment::create([
            'reference' => 'PAY-MON-001',
            'booking_id' => $booking->id,
            'user_id' => $agent->id,
            'method' => 'wallet',
            'amount_minor' => 55000,
            'status' => 'succeeded',
            'paid_at' => now(),
        ]);

        $this->actingAs($admin)->getJson('/api/v1/admin/bookings?search=TE-MON-001')
            ->assertOk()->assertJsonFragment(['reference' => 'TE-MON-001']);
        $this->actingAs($admin)->getJson('/api/v1/admin/payments?status=succeeded')
            ->assertOk()->assertJsonFragment(['reference' => 'PAY-MON-001']);
        $this->actingAs($admin)->getJson('/api/v1/admin/agents')
            ->assertOk()->assertJsonFragment(['agency_name' => 'Kigali Travels']);
        $this->actingAs($admin)->putJson("/api/v1/admin/agents/{$profile->id}", [
            'agency_name' => 'Kigali Travels Ltd',
            'commission_rate' => 7.5,
            'status' => 'active',
        ])->assertOk()->assertJsonPath('data.agency_name', 'Kigali Travels Ltd');
        $this->actingAs($admin)->getJson('/api/v1/admin/corporate-clients')
            ->assertOk()->assertJsonFragment(['name' => 'Rwanda Tech Corp']);
        $this->actingAs($admin)->putJson('/api/v1/admin/settings', [
            'hold_minutes' => 15,
            'loyalty_points_per_10_usd' => 2,
            'default_commission_rate' => 6.0,
            'simulation_notice' => 'Simulation environment notice.',
        ])->assertOk()->assertJsonPath('data.hold_minutes', 15);
        $this->actingAs($admin)->getJson('/api/v1/admin/settings')
            ->assertOk()->assertJsonPath('data.hold_minutes', '15');

        // Non-admin cannot access settings
        $this->actingAs($agent)->putJson('/api/v1/admin/settings', [
            'hold_minutes' => 15,
            'loyalty_points_per_10_usd' => 2,
            'default_commission_rate' => 6.0,
            'simulation_notice' => 'Nope',
        ])->assertForbidden();
    }
}
