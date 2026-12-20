<?php

namespace Tests\Feature\Payment;

use App\Models\LiveSession;
use App\Models\LiveSessionPayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentInitiationAndReferenceTest extends TestCase
{
    use RefreshDatabase;

    protected function makeSession(User $admin): LiveSession
    {
        return LiveSession::create([
            'admin_id' => $admin->id,
            'title' => 'Group Therapy Session',
            'status' => 'scheduled',
            'livekit_room_name' => 'room_'.uniqid(),
            'fee_amount' => 500,
            'fee_currency' => 'EGP',
        ]);
    }

    public function test_instapay_static_link_initiation_and_manual_reference_persist(): void
    {
        config([
            'services.instapay.mode' => 'direct',
            'services.instapay.payment_link' => 'https://ipn.eg/S/emanyasso123./instapay/775D3W',
        ]);

        $admin = User::factory()->create(['role' => 'admin']);
        $patient = User::factory()->create(['role' => 'patient']);
        $session = $this->makeSession($admin);

        $initRes = $this->actingAs($patient)
            ->postJson("/api/v1/live-sessions/{$session->id}/pay/initiate", [
                'payment_method' => 'instapay',
            ]);

        $initRes->assertStatus(201)
            ->assertJsonPath('deep_link', 'https://ipn.eg/S/emanyasso123./instapay/775D3W')
            ->assertJsonPath('payment_method', 'instapay');

        $payRes = $this->actingAs($patient)
            ->postJson("/api/v1/live-sessions/{$session->id}/pay", [
                'reference' => '412345678901',
                'payment_method' => 'instapay',
            ]);

        $payRes->assertStatus(200)
            ->assertJsonPath('data.provider_reference', '412345678901')
            ->assertJsonPath('data.instapay_reference_number', '412345678901');

        $payment = LiveSessionPayment::where('live_session_id', $session->id)
            ->where('patient_id', $patient->id)
            ->firstOrFail();

        $this->assertSame('instapay', $payment->payment_method);
        $this->assertSame('412345678901', $payment->provider_reference);
        $this->assertSame('412345678901', $payment->instapay_reference_number);

        $this->actingAs($patient)
            ->getJson("/api/v1/live-sessions/{$session->id}/pay/status?refresh=1")
            ->assertStatus(200)
            ->assertJsonPath('provider_reference', '412345678901')
            ->assertJsonPath('instapay_reference_number', '412345678901');
    }

    public function test_admin_pricing_settings_store_and_enable_instapay_and_fawry_links(): void
    {
        config([
            'services.instapay.payment_link' => null,
            'services.instapay.clinic_ipa' => null,
            'services.fawry.merchant_code' => null,
            'services.fawry.security_key' => null,
            'services.fawry.payment_link' => null,
        ]);

        $admin = User::factory()->create(['role' => 'admin']);
        $patient = User::factory()->create(['role' => 'patient']);
        $session = $this->makeSession($admin);

        $this->actingAs($admin)
            ->putJson('/api/v1/admin/pricing', [
                'price' => 500,
                'instapay_payment_link' => 'https://ipn.eg/S/emanyasso123./instapay/775D3W',
                'fawry_payment_link' => 'https://myfawry.com/pay/clinic-demo',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.instapay_payment_link', 'https://ipn.eg/S/emanyasso123./instapay/775D3W')
            ->assertJsonPath('data.fawry_payment_link', 'https://myfawry.com/pay/clinic-demo');

        $this->actingAs($patient)
            ->getJson('/api/v1/live-sessions')
            ->assertStatus(200)
            ->assertJsonPath('enabled_payment_methods.instapay', true)
            ->assertJsonPath('enabled_payment_methods.fawry', true);

        $this->actingAs($patient)
            ->postJson("/api/v1/live-sessions/{$session->id}/pay/initiate", [
                'payment_method' => 'fawry',
            ])
            ->assertStatus(201)
            ->assertJsonPath('checkout_url', 'https://myfawry.com/pay/clinic-demo')
            ->assertJsonPath('deep_link', 'https://myfawry.com/pay/clinic-demo');
    }
}
