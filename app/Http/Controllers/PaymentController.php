<?php

namespace App\Http\Controllers;

use App\Enums\SessionStatus;
use App\Models\AppSetting;
use App\Models\LiveSession;
use App\Models\LiveSessionPayment;
use App\Models\LiveSessionPatient;
use App\Models\PaymentTransactionLog;
use App\Services\Payment\PaymentGatewayManager;
use Illuminate\Http\Request;
use Throwable;

class PaymentController extends Controller
{
    public function __construct(protected PaymentGatewayManager $gateways) {}

    /**
     * POST /api/v1/live-sessions/{session}/pay/initiate
     *
     * The price is ALWAYS resolved server-side (session fee → system default).
     * Any amount sent by the client is ignored.
     */
    public function initiate(Request $request, LiveSession $session)
    {
        $user = $request->user();
        if ($user->role !== 'patient') {
            abort(403);
        }

        if (! in_array((string) $session->status, SessionStatus::PAYABLE, true)) {
            abort(400, 'Payment is available only after the live is scheduled.');
        }

        if (! $this->canAccess($session, $user)) {
            abort(403);
        }

        $validated = $request->validate([
            'payment_method' => 'required|in:fawry,instapay',
            'channel' => 'nullable|in:kiosk,card',
            'customer_mobile' => 'nullable|string|max:20',
        ]);

        $method = $validated['payment_method'];
        $amount = $session->fee_amount ?? AppSetting::getValue('default_session_price');
        $currency = $session->fee_currency
            ?? AppSetting::getValue('session_currency', 'EGP');

        if ($amount === null || (int) $amount <= 0) {
            abort(400, 'This session has no fee.');
        }

        $payment = LiveSessionPayment::firstOrNew([
            'live_session_id' => $session->id,
            'patient_id' => $user->id,
        ]);

        if ($payment->exists && $payment->status === 'paid') {
            return response()->json(['message' => 'Already paid', 'data' => $payment]);
        }

        $merchantRef = $method === 'fawry'
            ? \App\Services\Payment\FawryPaymentService::generateMerchantRef($session, $user)
            : \App\Services\Payment\InstaPayService::generateMerchantRef($session, $user);

        $expiryHours = (int) AppSetting::getValue(
            'fawry_expiry_hours',
            \App\Services\Payment\FawryPaymentService::DEFAULT_EXPIRY_HOURS
        );

        $payment->fill([
            'amount' => (int) $amount,
            'currency' => $currency,
            'status' => 'pending',
            'payment_method' => $method,
            'merchant_order_reference' => $merchantRef,
            'gateway_status' => null,
            'gateway_response' => null,
            'ip_address' => $request->ip(),
            'expires_at' => now()->addHours($expiryHours),
        ])->save();

        try {
            $options = [
                'merchant_ref' => $merchantRef,
                'amount' => (int) $amount,
                'currency' => $currency,
                'expiry_hours' => $expiryHours,
                'method' => $validated['channel'] ?? 'kiosk',
                'customer_mobile' => $validated['customer_mobile'] ?? null,
            ];

            if ($method === 'instapay') {
                $configuredLink = self::settingString('instapay_payment_link');
                $configuredIpa = self::settingString('instapay_clinic_ipa');
                if ($configuredLink !== '') {
                    $options['payment_link'] = $configuredLink;
                }
                if ($configuredIpa !== '') {
                    $options['clinic_ipa'] = $configuredIpa;
                }
            } elseif ($method === 'fawry') {
                $configuredFawryLink = self::settingString('fawry_payment_link');
                if ($configuredFawryLink !== '') {
                    $options['payment_link'] = $configuredFawryLink;
                }
            }

            $result = $this->gateways->driver($method)->initiatePayment($session, $user, $options);
        } catch (Throwable $e) {
            $this->logEvent($payment, 'failed', ['error' => $e->getMessage()]);
            \Log::warning('Payment initiation failed: '.$e->getMessage(), ['payment_id' => $payment->id]);

            // The gateway services say "X is not configured" when their env keys
            // are missing; that is an operator problem, not a provider rejection.
            $unconfigured = str_contains($e->getMessage(), 'is not configured');

            return response()->json([
                'message' => $unconfigured
                    ? 'This payment method is not enabled yet.'
                    : 'Payment provider rejected the request.',
            ], $unconfigured ? 503 : 502);
        }

        $payment->fill([
            'fawry_reference_number' => $method === 'fawry' ? $result->referenceNumber : $payment->fawry_reference_number,
            'instapay_reference_number' => $method === 'instapay' ? $result->referenceNumber : $payment->instapay_reference_number,
            'gateway_response' => $result->rawData,
        ])->save();

        $this->logEvent($payment, 'charge_created', $result->rawData);

        return response()->json([
            'payment_id' => $payment->id,
            'merchant_reference' => $merchantRef,
            'payment_method' => $method,
            'amount' => (int) $payment->amount,
            'currency' => $payment->currency,
            'fawry_code' => $method === 'fawry' ? $result->referenceNumber : null,
            'checkout_url' => $result->checkoutUrl,
            'deep_link' => $result->deepLink,
            'qr_code_payload' => $result->rawData['qr_string'] ?? null,
            'expires_at' => $payment->expires_at?->toISOString(),
        ], 201);
    }

    /**
     * GET /api/v1/live-sessions/{session}/pay/status
     *
     * Stored payment state + invite approval state. Pass ?refresh=1 to
     * re-query the provider; a confirmed-paid remote state flips a pending
     * payment to paid (webhook-equivalent server-to-server verification).
     */
    public function status(Request $request, LiveSession $session)
    {
        $user = $request->user();

        if ($user->role !== 'admin' && ! $this->canAccess($session, $user)) {
            abort(403);
        }

        $patientId = $user->role === 'admin'
            ? (int) $request->query('patient_id', $user->id)
            : $user->id;

        $payment = LiveSessionPayment::where('live_session_id', $session->id)
            ->where('patient_id', $patientId)
            ->first();

        if ($payment && $payment->status === 'pending' && $request->boolean('refresh')) {
            $payment = $this->refreshFromGateway($payment);
        }

        $invite = LiveSessionPatient::where('live_session_id', $session->id)
            ->where('patient_id', $patientId)
            ->first();

        return response()->json([
            'payment_status' => $payment?->status ?? 'none',
            'is_paid' => ($payment?->status ?? null) === 'paid',
            'merchant_reference' => $payment?->merchant_order_reference,
            'provider_reference' => $payment?->provider_reference,
            'instapay_reference_number' => $payment?->instapay_reference_number,
            'fawry_reference_number' => $payment?->fawry_reference_number,
            'amount' => $payment ? (int) $payment->amount : null,
            'currency' => $payment?->currency,
            'payment_method' => $payment?->payment_method,
            'expires_at' => $payment?->expires_at?->toISOString(),
            'approval' => $invite ? [
                'status' => $invite->approval_status,
                'approved_at' => $invite->approved_at?->toISOString(),
                'rejection_reason' => $invite->rejection_reason,
            ] : null,
        ]);
    }

    /**
     * Resolve whether each payment method is currently configured in .env or AppSetting.
     */
    public static function enabledMethods(): array
    {
        $instaPayConfig = config('services.instapay', []);
        $instaPayMode = strtolower((string) ($instaPayConfig['mode'] ?? 'direct'));
        $instaPayEnabled = $instaPayMode === 'aggregator'
            ? (trim((string) ($instaPayConfig['aggregator_base_url'] ?? '')) !== ''
                && trim((string) ($instaPayConfig['aggregator_api_key'] ?? '')) !== '')
            : (self::settingString('instapay_payment_link') !== ''
                || self::settingString('instapay_clinic_ipa') !== ''
                || trim((string) ($instaPayConfig['payment_link'] ?? '')) !== ''
                || trim((string) ($instaPayConfig['clinic_ipa'] ?? '')) !== '');

        $fawryConfig = config('services.fawry', []);
        $fawryEnabled = (trim((string) ($fawryConfig['merchant_code'] ?? '')) !== ''
                && trim((string) ($fawryConfig['security_key'] ?? '')) !== '')
            || self::settingString('fawry_payment_link') !== ''
            || trim((string) ($fawryConfig['payment_link'] ?? '')) !== '';

        return [
            'instapay' => $instaPayEnabled,
            'fawry' => $fawryEnabled,
        ];
    }

    protected static function settingString(string $key): string
    {
        $value = AppSetting::getValue($key);

        return is_scalar($value) ? trim((string) $value) : '';
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    /**
     * Re-query the provider for a pending payment. Marks paid only when the
     * provider confirms settlement AND the paid amount covers the fee.
     */
    protected function refreshFromGateway(LiveSessionPayment $payment): LiveSessionPayment
    {
        try {
            if (! $payment->payment_method || ! $payment->merchant_order_reference) {
                return $payment;
            }

            $result = $this->gateways
                ->driver($payment->payment_method)
                ->queryStatus($payment->merchant_order_reference);

            $payment->fill([
                'gateway_status' => $result->gatewayStatus ?? $result->status,
                'gateway_response' => $result->rawData,
            ])->save();

            if ($result->isPaid
                && ($result->amount === null || $result->amount >= (float) $payment->amount)) {
                $payment->fill(['status' => 'paid', 'paid_at' => now()])->save();
                $this->logEvent($payment, 'verified', $result->rawData);
            }

            return $payment->fresh();
        } catch (Throwable $e) {
            \Log::warning('Payment status refresh failed: '.$e->getMessage(), ['payment_id' => $payment->id]);

            return $payment;
        }
    }

    protected function logEvent(LiveSessionPayment $payment, string $event, mixed $payload): void
    {
        PaymentTransactionLog::create([
            'payment_id' => $payment->id,
            'event_type' => $event,
            'payload' => is_array($payload) ? $payload : ['data' => $payload],
        ]);
    }

    /**
     * Is the user entitled to see/pay this session?
     * (invited — or open session with no invites).
     */
    protected function canAccess(LiveSession $session, \App\Models\User $user): bool
    {
        if ($user->role === 'admin') {
            return (int) $user->id === (int) $session->admin_id;
        }

        if ($session->invites()->exists()) {
            return $session->invites()->where('patient_id', $user->id)->exists();
        }

        return $session->patient_id === null || (int) $session->patient_id === (int) $user->id;
    }
}
