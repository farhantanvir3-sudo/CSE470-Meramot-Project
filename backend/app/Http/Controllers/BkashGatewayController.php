<?php

namespace App\Http\Controllers;

use App\Models\Invoice;
use App\Models\PaymentTransaction;
use App\Models\VendorProfile;
use App\Models\VendorSubscriptionRequest;
use App\Services\MultiChannelNotificationService;
use App\Services\PaymentSettlementService;
use App\Services\SandboxDemoService;
use App\Services\SmsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Interactive bKash Tokenized Checkout Gateway Controller.
 *
 * Handles both customer repair order escrow payments and vendor
 * SMS Lead Pro monthly subscriptions with real BulkSMS OTP dispatch,
 * hashed cache verification, resend cooldown, and authentic bKash error codes.
 */
class BkashGatewayController extends Controller
{
    private const OTP_CACHE_PREFIX = 'bkash_otp:';
    private const OTP_EXPIRY_SECONDS = 120;
    private const RESEND_COOLDOWN_SECONDS = 30;
    private const MAX_OTP_ATTEMPTS = 3;
    private const MAX_PIN_ATTEMPTS = 3;
    private const MERCHANT_LABEL = 'MERAMOT-BD';

    /**
     * Ensure only the transaction owner or an admin can access or act on the session.
     */
    protected function authorizePayment(Request $request, PaymentTransaction $payment): void
    {
        $user = $request->user();
        if (!$user) {
            abort(401, 'Authentication required.');
        }

        if ($user->role === 'admin') {
            return;
        }

        if ((int) $payment->user_id !== (int) $user->id) {
            abort(403, 'You are not authorized to access this bKash payment session.');
        }
    }

    /**
     * Resolve transaction purpose from persisted gateway metadata.
     */
    protected function resolvePurpose(PaymentTransaction $payment): string
    {
        $meta = json_decode((string) $payment->gateway_response, true) ?: [];
        return ($meta['purpose'] ?? '') === 'vendor_sms_pro' ? 'vendor_sms_pro' : 'repair_order';
    }

    /**
     * Resolve merchant return URL for failures, cancellations, or retries.
     */
    protected function resolveReturnUrl(PaymentTransaction $payment): string
    {
        if ($this->resolvePurpose($payment) === 'vendor_sms_pro') {
            return route('vendor.alert-settings');
        }

        if ($payment->repair_request_id) {
            return route('payment.checkout', $payment->repair_request_id);
        }

        return url('/');
    }

    /**
     * Resolve success redirect destination once payment is settled.
     */
    protected function resolveSuccessUrl(PaymentTransaction $payment, ?Invoice $invoice = null): string
    {
        if ($this->resolvePurpose($payment) === 'vendor_sms_pro') {
            return route('vendor.alert-settings');
        }

        return route('invoices.show', [
            'invoice' => $invoice?->id ?? $payment->invoice_id,
            'paid' => 1,
        ]);
    }

    /**
     * Mask local 11-digit BD phone as '019 ** *** 278'.
     */
    protected function maskBangladeshiPhone(string $localPhone): string
    {
        $p = preg_replace('/\D+/', '', $localPhone) ?? '';
        if (strlen($p) < 6) {
            return $p;
        }
        return substr($p, 0, 3) . ' ** *** ' . substr($p, -3);
    }

    /**
     * Normalize input phone to strict 11-digit local BD format (01[3-9]XXXXXXXX).
     */
    protected function normalizeToLocalPhone(string $rawPhone, SmsService $smsService): ?string
    {
        $normalized = $smsService->normalizeBangladeshiPhone($rawPhone);
        $local = (str_starts_with($normalized, '8801') && strlen($normalized) === 13)
            ? substr($normalized, 2)
            : $normalized;

        return preg_match('/^01[3-9]\d{8}$/', $local) === 1 ? $local : null;
    }

    /**
     * Initiate a bKash Tokenized Checkout session for Vendor SMS Lead Pro (499 BDT / 30 days).
     * Route: POST /vendor/alert-settings/subscribe/bkash
     */
    public function initiateVendorSmsPro(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return redirect('/login')->with('warning', 'Please sign in to subscribe with bKash.');
        }

        $vp = VendorProfile::where('user_id', $user->id)->first();
        if (!$vp || $vp->verification_status !== 'approved') {
            abort(403, 'An approved vendor profile is required to subscribe to SMS Lead Pro.');
        }

        if ($vp->hasActiveSmsLeadSubscription()) {
            return redirect()
                ->route('vendor.alert-settings')
                ->with('success', 'Your SMS Lead Pro subscription is already active until ' . $vp->sms_lead_subscription_expires_at->format('d M Y') . '.');
        }

        $payment = PaymentTransaction::create([
            'user_id' => $user->id,
            'repair_request_id' => null,
            'invoice_id' => null,
            'amount' => VendorSubscriptionRequest::MONTHLY_PRICE_BDT,
            'currency' => 'BDT',
            'payment_method' => 'BKASH',
            'status' => 'PENDING',
            'transaction_reference' => 'MRM-SMSPRO-' . strtoupper(Str::random(10)),
            'gateway_response' => json_encode([
                'purpose' => 'vendor_sms_pro',
                'vendor_profile_id' => $vp->id,
                'mode' => 'bkash_tokenized_init',
                'initiated_at' => now()->toIso8601String(),
            ]),
        ]);

        return redirect()->route('payment.bkash', [
            'transactionRef' => $payment->transaction_reference,
        ]);
    }

    /**
     * Render standalone bKash Tokenized Checkout interface.
     * Route: GET /payment/bkash/{transactionRef}
     */
    public function showGateway(Request $request, string $transactionRef)
    {
        if (!$request->user()) {
            return redirect('/login')->with('warning', 'Please sign in to continue your bKash payment.');
        }

        $payment = PaymentTransaction::with([
            'repairRequest.customer',
            'invoice.shop',
            'user',
        ])->where('transaction_reference', $transactionRef)->firstOrFail();

        $this->authorizePayment($request, $payment);

        if ($payment->status === 'PAID') {
            return redirect($this->resolveSuccessUrl($payment));
        }

        $cacheKey = self::OTP_CACHE_PREFIX . $transactionRef;
        $state = Cache::get($cacheKey);
        $meta = json_decode((string) $payment->gateway_response, true) ?: [];

        $invalidPageAccess = $payment->status === 'FAILED'
            || !empty($meta['invalid_page_access'])
            || (is_array($state) && (!empty($state['otp_verified']) || (int) ($state['attempts'] ?? 0) > 0 || !empty($state['otp_entered'])));

        if ($invalidPageAccess) {
            Cache::forget($cacheKey);
            if ($payment->status !== 'PAID') {
                $payment->update([
                    'status' => 'FAILED',
                    'gateway_response' => json_encode(array_merge($meta, [
                        'mode' => 'bkash_tokenized_checkout',
                        'channel' => 'BKASH',
                        'invalid_page_access' => true,
                        'statusCode' => '2056',
                        'statusMessage' => 'Invalid page access request',
                        'failed_at' => $meta['failed_at'] ?? now()->toIso8601String(),
                    ])),
                ]);
            }
        }

        $purpose = $this->resolvePurpose($payment);
        $invoiceNumber = $payment->invoice?->invoice_number ?? $payment->transaction_reference;
        $merchantLabel = self::MERCHANT_LABEL;
        $returnUrl = $this->resolveReturnUrl($payment);
        $cancelUrl = route('payment.bkash.cancel', $payment->transaction_reference);

        return view('checkout.bkash-gateway', compact(
            'payment',
            'purpose',
            'invoiceNumber',
            'merchantLabel',
            'returnUrl',
            'cancelUrl',
            'invalidPageAccess'
        ));
    }

    /**
     * Validate wallet number and dispatch 6-digit bKash payment OTP via BulkSMS BD.
     * Route: POST /payment/bkash/{transactionRef}/send-otp
     */
    public function sendOtp(Request $request, string $transactionRef, SmsService $smsService): JsonResponse
    {
        $payment = PaymentTransaction::where('transaction_reference', $transactionRef)->firstOrFail();
        $this->authorizePayment($request, $payment);

        if ($payment->status === 'PAID') {
            return response()->json([
                'ok' => false,
                'statusMessage' => 'Payment already completed.',
                'redirect_url' => $this->resolveSuccessUrl($payment),
            ], 422);
        }

        if ($payment->status !== 'PENDING') {
            return response()->json([
                'ok' => false,
                'statusCode' => '2056',
                'statusMessage' => 'This bKash payment session is no longer active. Please start a new checkout session.',
                'redirect_url' => $this->resolveReturnUrl($payment),
            ], 422);
        }

        $rawPhone = trim((string) $request->input('phone', ''));
        $localPhone = $this->normalizeToLocalPhone($rawPhone, $smsService);
        if ($localPhone === null) {
            return response()->json([
                'ok' => false,
                'statusCode' => '2001',
                'statusMessage' => 'Enter a valid 11-digit bKash account number (01XXXXXXXXX).',
            ], 422);
        }

        $cacheKey = self::OTP_CACHE_PREFIX . $transactionRef;
        $existing = Cache::get($cacheKey);
        if (is_array($existing) && isset($existing['sent_at'])) {
            $elapsed = now()->timestamp - (int) $existing['sent_at'];
            if ($elapsed < self::RESEND_COOLDOWN_SECONDS) {
                $remaining = self::RESEND_COOLDOWN_SECONDS - $elapsed;
                return response()->json([
                    'ok' => false,
                    'resend_in' => $remaining,
                    'statusMessage' => "Please wait {$remaining}s before resending OTP.",
                ], 429);
            }
        }

        $otp = (string) random_int(100000, 999999);
        $amtFormatted = number_format((float) $payment->amount, 2, '.', '');
        $msg = "Do NOT share your OTP or PIN with anyone. Your bKash OTP for PAYMENT of Tk.{$amtFormatted} to " . self::MERCHANT_LABEL . " is {$otp}. Expires in 2 min.";

        $smsRes = $smsService->sendSms(
            $localPhone,
            $msg,
            'BKASH_PAYMENT_OTP',
            $payment->repair_request_id,
            null,
            false,
            true
        );

        $isSimulated = !empty($smsRes['simulated']);
        $sandboxEnabled = SandboxDemoService::isEnabled();
        $normalizedDigits = $smsService->normalizeBangladeshiPhone($localPhone);
        $isDemoAllowed = $sandboxEnabled || app()->environment('testing') || $smsService->isDemoOrPlaceholderPhone($normalizedDigits);

        if (!($smsRes['sent'] ?? false) || ($isSimulated && !$isDemoAllowed)) {
            $errCode = (string) ($smsRes['code'] ?? '5002');
            $errReason = (string) ($smsRes['reason'] ?? 'SMS gateway error');
            return response()->json([
                'ok' => false,
                'statusCode' => $errCode,
                'statusMessage' => "Unable to send bKash verification SMS right now ({$errReason}). Please try again shortly.",
            ], 502);
        }

        $masked = $this->maskBangladeshiPhone($localPhone);
        $nowTs = now()->timestamp;

        if ($sandboxEnabled) {
            $invoiceNo = $payment->invoice?->invoice_number ?? $payment->transaction_reference;
            SandboxDemoService::recordOtp(
                'BKASH_SMS',
                'bKash Payment OTP',
                $masked,
                $otp,
                "bKash verification for {$invoiceNo} (BDT {$amtFormatted})"
            );
        }

        Cache::put($cacheKey, [
            'otp_hash' => Hash::make($otp),
            'phone' => $localPhone,
            'masked' => $masked,
            'attempts' => 0,
            'otp_verified' => false,
            'sent_at' => $nowTs,
            'expires_at' => $nowTs + self::OTP_EXPIRY_SECONDS,
        ], now()->addMinutes(3));

        return response()->json([
            'ok' => true,
            'masked_phone' => $masked,
            'resend_in' => self::RESEND_COOLDOWN_SECONDS,
            'expires_in' => self::OTP_EXPIRY_SECONDS,
            'sms_simulated' => $isSimulated,
            'sms_sent' => (bool) ($smsRes['sent'] ?? false),
            'demo_otp' => null,
            'sandbox_otp' => $sandboxEnabled ? $otp : null,
        ]);
    }

    /**
     * Verify 6-digit OTP against hashed cache state (max 3 attempts).
     * Route: POST /payment/bkash/{transactionRef}/verify-otp
     */
    public function verifyOtp(Request $request, string $transactionRef): JsonResponse
    {
        $payment = PaymentTransaction::where('transaction_reference', $transactionRef)->firstOrFail();
        $this->authorizePayment($request, $payment);

        if ($payment->status === 'PAID') {
            return response()->json([
                'ok' => false,
                'statusMessage' => 'Payment already completed.',
                'redirect_url' => $this->resolveSuccessUrl($payment),
            ], 422);
        }

        if ($payment->status !== 'PENDING') {
            return response()->json([
                'ok' => false,
                'statusCode' => '2056',
                'statusMessage' => 'This bKash payment session is no longer active. Please start a new checkout session.',
                'redirect_url' => $this->resolveReturnUrl($payment),
            ], 422);
        }

        $validated = $request->validate([
            'otp' => 'required|digits:6',
        ]);

        $cacheKey = self::OTP_CACHE_PREFIX . $transactionRef;
        $state = Cache::get($cacheKey);
        $existingMeta = json_decode((string) $payment->gateway_response, true) ?: [];

        if (!is_array($state) || empty($state['otp_hash']) || now()->timestamp > (int) ($state['expires_at'] ?? 0)) {
            $payment->update([
                'status' => 'FAILED',
                'gateway_response' => json_encode(array_merge($existingMeta, [
                    'mode' => 'bkash_tokenized_checkout',
                    'channel' => 'BKASH',
                    'statusCode' => '2005',
                    'statusMessage' => 'OTP expired — Verification failed',
                    'wallet_masked' => is_array($state) ? ($state['masked'] ?? null) : null,
                    'failed_at' => now()->toIso8601String(),
                ])),
            ]);

            Cache::forget($cacheKey);
            $request->session()->flash('error', 'bKash payment failed: Verification code expired.');

            return response()->json([
                'ok' => false,
                'statusCode' => '2005',
                'title' => 'Payment Failed',
                'statusMessage' => 'Verification code expired. Please try again.',
                'locked' => true,
                'redirect_url' => $this->resolveReturnUrl($payment),
            ], 422);
        }

        if (!Hash::check((string) $validated['otp'], (string) $state['otp_hash'])) {
            $state['attempts'] = (int) ($state['attempts'] ?? 0) + 1;

            if ($state['attempts'] >= self::MAX_OTP_ATTEMPTS) {
                $payment->update([
                    'status' => 'FAILED',
                    'gateway_response' => json_encode(array_merge($existingMeta, [
                        'mode' => 'bkash_tokenized_checkout',
                        'channel' => 'BKASH',
                        'statusCode' => '2005',
                        'statusMessage' => 'Invalid OTP — Maximum verification attempts exceeded',
                        'wallet_masked' => $state['masked'] ?? null,
                        'failed_at' => now()->toIso8601String(),
                    ])),
                ]);

                Cache::forget($cacheKey);
                $request->session()->flash('error', 'bKash payment failed: Invalid OTP — Maximum verification attempts exceeded.');

                return response()->json([
                    'ok' => false,
                    'statusCode' => '2005',
                    'title' => 'Payment Failed',
                    'statusMessage' => 'Invalid OTP — Maximum verification attempts exceeded.',
                    'locked' => true,
                    'redirect_url' => $this->resolveReturnUrl($payment),
                ], 422);
            }

            $remainingTtl = max(30, ((int) $state['expires_at'] - now()->timestamp) + 30);
            Cache::put($cacheKey, $state, now()->addSeconds($remainingTtl));

            return response()->json([
                'ok' => false,
                'statusCode' => '2005',
                'statusMessage' => 'Wrong verification code',
                'attempts_remaining' => self::MAX_OTP_ATTEMPTS - $state['attempts'],
                'locked' => false,
            ], 422);
        }

        $state['otp_verified'] = true;
        Cache::put($cacheKey, $state, now()->addMinutes(5));

        return response()->json([
            'ok' => true,
            'masked_phone' => $state['masked'],
        ]);
    }

    /**
     * Authorize bKash PIN and execute settlement or simulated failure outcome.
     * Route: POST /payment/bkash/{transactionRef}/execute
     */
    public function executePin(
        Request $request,
        string $transactionRef,
        SmsService $smsService,
        MultiChannelNotificationService $notifier,
        PaymentSettlementService $settlementService
    ): JsonResponse {
        $payment = PaymentTransaction::with([
            'repairRequest.customer',
            'repairRequest.repairJob.shop.vendorProfile',
            'invoice.shop.vendorProfile',
            'user',
        ])->where('transaction_reference', $transactionRef)->firstOrFail();

        $this->authorizePayment($request, $payment);

        $validated = $request->validate([
            'pin' => ['required', 'regex:/^\d{4,5}$/'],
            'demo_scenario' => 'nullable|string|in:success,insufficient_balance,wrong_pin',
        ]);

        if ($payment->status === 'PAID') {
            return response()->json([
                'ok' => true,
                'outcome' => 'success',
                'statusCode' => '0000',
                'title' => 'Payment Successful',
                'redirect_url' => $this->resolveSuccessUrl($payment),
            ]);
        }

        if ($payment->status !== 'PENDING') {
            return response()->json([
                'ok' => false,
                'statusCode' => '2056',
                'statusMessage' => 'This bKash payment session is no longer active. Please start a new checkout session.',
                'redirect_url' => $this->resolveReturnUrl($payment),
            ], 422);
        }

        $cacheKey = self::OTP_CACHE_PREFIX . $transactionRef;
        $state = Cache::get($cacheKey);
        if (!is_array($state) || empty($state['otp_verified'])) {
            return response()->json([
                'ok' => false,
                'statusCode' => '2056',
                'statusMessage' => 'OTP verification required before entering PIN.',
                'redirect_url' => $this->resolveReturnUrl($payment),
            ], 422);
        }

        $scenario = $validated['demo_scenario'] ?? 'success';
        $masked = (string) ($state['masked'] ?? '');
        $phone = (string) ($state['phone'] ?? '');

        if ($scenario !== 'success') {
            return $this->handlePinFailureScenario($request, $payment, $cacheKey, $state, $scenario, $masked);
        }

        $trxId = 'BK' . strtoupper(Str::random(8));
        $paymentId = 'TR0011' . strtoupper(Str::random(8));
        Cache::forget($cacheKey);

        if ($this->resolvePurpose($payment) === 'repair_order') {
            $alreadySettled = false;
            $invoice = $settlementService->settleRepairOrderPayment($payment, [
                'purpose' => 'repair_order',
                'gateway_mode' => 'bkash_tokenized_checkout',
                'channel' => 'BKASH',
                'wallet_masked' => $masked,
                'payer_phone' => $phone,
                'val_id' => $paymentId,
                'bank_tran_id' => $trxId,
                'bkash_trx_id' => $trxId,
                'bkash_payment_id' => $paymentId,
                'statusCode' => '0000',
                'statusMessage' => 'Successful',
            ], $notifier, $alreadySettled);

            if ($alreadySettled) {
                return response()->json([
                    'ok' => true,
                    'outcome' => 'success',
                    'statusCode' => '0000',
                    'title' => 'Payment Successful',
                    'redirect_url' => $this->resolveSuccessUrl($payment, $invoice),
                ]);
            }

            $successRedirect = $this->resolveSuccessUrl($payment, $invoice);
            $request->session()->flash(
                'success',
                "bKash payment received (TrxID: {$trxId}). Official receipt {$invoice->invoice_number} is ready."
            );
        } else {
            $subResult = $settlementService->settleVendorSmsProSubscription($payment, [
                'gateway_mode' => 'bkash_tokenized_checkout',
                'wallet_masked' => $masked,
                'payer_phone' => $phone,
                'bkash_trx_id' => $trxId,
                'bkash_payment_id' => $paymentId,
                'statusCode' => '0000',
                'statusMessage' => 'Successful',
            ]);

            if ($subResult['already_settled']) {
                return response()->json([
                    'ok' => true,
                    'outcome' => 'success',
                    'statusCode' => '0000',
                    'title' => 'Payment Successful',
                    'redirect_url' => route('vendor.alert-settings'),
                ]);
            }

            $successRedirect = route('vendor.alert-settings');
            $request->session()->flash(
                'success',
                "SMS Lead Pro activated for 30 days via bKash (TrxID: {$trxId})."
            );
        }

        if ($phone !== '') {
            try {
                $receiptMsg = 'Payment of Tk '
                    . number_format((float) $payment->amount, 2, '.', '')
                    . ' to ' . self::MERCHANT_LABEL
                    . " is successful. TrxID {$trxId} at "
                    . now('Asia/Dhaka')->format('d/m/Y H:i');

                $smsService->sendSms(
                    $phone,
                    $receiptMsg,
                    'BKASH_PAYMENT_RECEIPT',
                    $payment->repair_request_id
                );
            } catch (\Throwable $e) {
                // Non-blocking SMS receipt dispatch
            }
        }

        return response()->json([
            'ok' => true,
            'outcome' => 'success',
            'statusCode' => '0000',
            'trx_id' => $trxId,
            'payment_id' => $paymentId,
            'title' => 'Payment Successful',
            'message' => "Payment received — TrxID: {$trxId}",
            'redirect_url' => $successRedirect,
        ]);
    }

    /**
     * Handle bKash demo/failure PIN outcomes (insufficient balance & wrong PIN lockout).
     *
     * @param  array<string, mixed>  $state
     */
    protected function handlePinFailureScenario(
        Request $request,
        PaymentTransaction $payment,
        string $cacheKey,
        array $state,
        string $scenario,
        string $masked
    ): JsonResponse {
        $meta = json_decode((string) $payment->gateway_response, true) ?: [];

        if ($scenario === 'insufficient_balance') {
            $payment->update([
                'status' => 'FAILED',
                'gateway_response' => json_encode(array_merge($meta, [
                    'mode' => 'bkash_tokenized_checkout',
                    'channel' => 'BKASH',
                    'statusCode' => '2023',
                    'statusMessage' => 'Insufficient balance',
                    'wallet_masked' => $masked,
                    'failed_at' => now()->toIso8601String(),
                ])),
            ]);

            Cache::forget($cacheKey);
            $request->session()->flash('error', 'bKash payment failed: Insufficient balance.');

            return response()->json([
                'ok' => false,
                'outcome' => 'failed',
                'statusCode' => '2023',
                'title' => 'Payment Failed',
                'message' => 'Insufficient balance',
                'redirect_url' => $this->resolveReturnUrl($payment),
            ]);
        }

        $state['pin_attempts'] = (int) ($state['pin_attempts'] ?? 0) + 1;

        if ($state['pin_attempts'] < self::MAX_PIN_ATTEMPTS) {
            Cache::put($cacheKey, $state, now()->addMinutes(5));

            return response()->json([
                'ok' => false,
                'outcome' => 'retry',
                'statusCode' => '2015',
                'statusMessage' => 'Wrong PIN. Please enter your correct bKash PIN.',
                'attempts_remaining' => self::MAX_PIN_ATTEMPTS - $state['pin_attempts'],
                'locked' => false,
            ], 422);
        }

        $payment->update([
            'status' => 'FAILED',
            'gateway_response' => json_encode(array_merge($meta, [
                'mode' => 'bkash_tokenized_checkout',
                'channel' => 'BKASH',
                'statusCode' => '2015',
                'statusMessage' => 'Wrong PIN count exceeded',
                'wallet_masked' => $masked,
                'failed_at' => now()->toIso8601String(),
            ])),
        ]);

        Cache::forget($cacheKey);
        $request->session()->flash('error', 'bKash payment failed: Wrong PIN count exceeded (Code 2015).');

        return response()->json([
            'ok' => false,
            'outcome' => 'failed',
            'locked' => true,
            'statusCode' => '2015',
            'title' => 'Payment Failed',
            'message' => 'Wrong PIN count exceeded',
            'redirect_url' => $this->resolveReturnUrl($payment),
        ]);
    }

    /**
     * Cancel an active pending bKash checkout session and return to merchant page.
     * Route: POST /payment/bkash/{transactionRef}/cancel
     */
    public function cancelGateway(Request $request, string $transactionRef)
    {
        $payment = PaymentTransaction::where('transaction_reference', $transactionRef)->firstOrFail();
        $this->authorizePayment($request, $payment);

        if ($payment->status === 'PENDING') {
            $meta = json_decode((string) $payment->gateway_response, true) ?: [];
            $payment->update([
                'status' => 'FAILED',
                'gateway_response' => json_encode(array_merge($meta, [
                    'mode' => 'bkash_tokenized_checkout',
                    'channel' => 'BKASH',
                    'outcome' => 'CANCELLED',
                    'cancelled_at' => now()->toIso8601String(),
                ])),
            ]);
        }

        Cache::forget(self::OTP_CACHE_PREFIX . $transactionRef);

        return redirect($this->resolveReturnUrl($payment))
            ->with('warning', 'bKash payment session cancelled. No funds were deducted.');
    }

    /**
     * Invalidate an active bKash checkout session when refreshed after OTP entry.
     * Route: POST /payment/bkash/{transactionRef}/invalidate
     */
    public function invalidateSession(Request $request, string $transactionRef): JsonResponse
    {
        $payment = PaymentTransaction::where('transaction_reference', $transactionRef)->firstOrFail();
        $this->authorizePayment($request, $payment);

        Cache::forget(self::OTP_CACHE_PREFIX . $transactionRef);

        if ($payment->status !== 'PAID') {
            $meta = json_decode((string) $payment->gateway_response, true) ?: [];
            $payment->update([
                'status' => 'FAILED',
                'gateway_response' => json_encode(array_merge($meta, [
                    'mode' => 'bkash_tokenized_checkout',
                    'channel' => 'BKASH',
                    'invalid_page_access' => true,
                    'statusCode' => '2056',
                    'statusMessage' => 'Invalid page access request',
                    'failed_at' => $meta['failed_at'] ?? now()->toIso8601String(),
                ])),
            ]);
        }

        return response()->json([
            'ok' => true,
            'invalid_page_access' => true,
        ]);
    }
}
