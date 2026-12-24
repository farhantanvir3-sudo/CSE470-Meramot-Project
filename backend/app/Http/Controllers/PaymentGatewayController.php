<?php

namespace App\Http\Controllers;

use App\Library\SslCommerz\SslCommerzNotification;
use App\Models\AuditLog;
use App\Models\FinancialLedger;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\ShopService;
use App\Models\VendorProfile;
use App\Services\MultiChannelNotificationService;
use App\Services\OrderPricingEngine;
use App\Services\OrderWorkflowResolver;
use App\Services\PdfInvoiceService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * ============================================================================
 * FEATURE R17: Online Payment Gateway (SSLCommerz / MFS Escrow) & PDF Invoice
 * ============================================================================
 * Assigned Member: Md. Nawshad Zaman Khan [Student ID: 23301622]
 * Sprint: Sprint 2
 * Architectural Layer: Controller (PaymentGatewayController)
 * Models Touched: PaymentTransaction, Invoice, InvoiceLineItem, EscrowLedger,
 *                 FinancialLedger, AuditLog
 * Views Rendered: checkout/payment.blade.php, checkout/sandbox-gateway.blade.php,
 *                 invoices/show.blade.php
 * ============================================================================
 */
class PaymentGatewayController extends Controller
{
    /**
     * Compute deterministic checkout subtotal, delivery fee, discount, and line items.
     */
    public static function computeCheckoutBreakdown(RepairRequest $repairRequest): array
    {
        return \App\Services\OrderPricingEngine::forRepairRequest($repairRequest);
    }

    /**
     * Show payment checkout screen.
     * Route: GET /checkout/payment/{requestId}
     */
    public function showCheckout(Request $request, $requestId)
    {
        $user = $request->user();
        if (!$user) {
            return redirect()->guest(route('login'))->with('warning', 'Please sign in to complete your payment.');
        }

        $repairRequest = RepairRequest::with([
            'bids.shop',
            'requestedShop',
            'repairJob.acceptedBid',
            'repairJob.shop',
            'voucher',
            'invoices.lineItems',
            'payments',
        ])->find($requestId);

        if (!$repairRequest) {
            return app(ComingSoonController::class)->show($request, 'sslcommerz-payment');
        }

        if ((int) $repairRequest->customer_id !== (int) $user->id && $user->role !== 'admin') {
            abort(403, 'Only the order owner or an administrator can access checkout for this order.');
        }

        if ($blockReason = $this->resolveCheckoutBlockReason($repairRequest)) {
            return redirect()
                ->route('requests.track', $repairRequest->id)
                ->with('warning', $blockReason);
        }

        $breakdown = self::computeCheckoutBreakdown($repairRequest);
        if (!empty($breakdown['has_pending_installation_quote'])) {
            return redirect()
                ->route('requests.track', $repairRequest->id)
                ->with('warning', 'Confirm or skip the workshop installation quote before completing online payment.');
        }
        $paidTransaction = $repairRequest->payments
            ->where('status', 'PAID')
            ->sortByDesc('id')
            ->first();
        $latestInvoice = $repairRequest->invoices->sortByDesc('id')->first();

        $shopId = $repairRequest->repairJob?->shop_id
            ?? $repairRequest->requested_shop_id
            ?? $repairRequest->bids?->firstWhere('id', $repairRequest->selected_bid_id)?->shop_id;
        $checkoutShop = $shopId ? RepairShop::with('vendorProfile')->find($shopId) : null;

        $requiredPayMethod = $repairRequest->voucher?->required_payment_method;
        $preselected = session('preselected_payment_method');
        $resolvedMethod = $repairRequest->resolvedPaymentMethod();
        $rawPreferred = strtoupper((string) $request->query(
            'method',
            $requiredPayMethod ?: ($preselected ?: ($resolvedMethod ?: 'BKASH'))
        ));
        $preferredChannel = match ($rawPreferred) {
            'SSLCOMMERZ' => 'CARD',
            'CASH', 'CARD', 'BKASH' => $rawPreferred,
            default => 'BKASH',
        };

        $availableCheckoutVouchers = !$paidTransaction
            ? app(\App\Services\VoucherService::class)->buildCheckoutVoucherCatalog(
                $checkoutShop,
                $request->user(),
                (float) ($breakdown['services_subtotal'] ?? $breakdown['invoice_subtotal'] ?? 0),
                (float) ($breakdown['delivery_fee'] ?? 0),
                $repairRequest->requiresCourierLogistics(),
                (int) $repairRequest->id
            )
            : [];

        return view('checkout.payment', compact(
            'repairRequest',
            'breakdown',
            'paidTransaction',
            'latestInvoice',
            'preferredChannel',
            'checkoutShop',
            'availableCheckoutVouchers'
        ));
    }

    /**
     * Apply or replace a single voucher on an unpaid RepairRequest at Secure Checkout.
     * Route: POST /checkout/payment/{requestId}/voucher
     */
    public function applyRequestVoucher(Request $request, $requestId)
    {
        $user = $request->user();
        if (!$user) {
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => 'Please sign in first.'], 401)
                : redirect('/login');
        }

        $validated = $request->validate([
            'voucher_code' => 'required|string|max:40',
            'payment_method' => 'nullable|string|max:24',
        ]);

        $repairRequest = RepairRequest::with(['bids.shop', 'requestedShop', 'repairJob.acceptedBid', 'repairJob.shop', 'payments'])->findOrFail($requestId);
        if ((int) $repairRequest->customer_id !== (int) $user->id && $user->role !== 'admin') {
            abort(403);
        }

        if ($repairRequest->payments->where('status', 'PAID')->isNotEmpty()) {
            $msg = 'This order has already been paid.';
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $msg], 422)
                : back()->with('error', $msg);
        }

        $shopId = $repairRequest->repairJob?->shop_id
            ?? $repairRequest->requested_shop_id
            ?? $repairRequest->bids?->firstWhere('id', $repairRequest->selected_bid_id)?->shop_id;
        $shop = $shopId ? RepairShop::with('vendorProfile')->find($shopId) : null;

        // Compute base subtotal & delivery fee before voucher discount
        $priorDiscount = (float) ($repairRequest->discount_amount ?? 0);
        $repairRequest->discount_amount = 0;
        if (($repairRequest->source ?? '') === 'DIRECT_SERVICE' && $repairRequest->quoted_final_amount !== null) {
            $repairRequest->quoted_final_amount = round((float) $repairRequest->quoted_final_amount + $priorDiscount, 2);
        }
        $baseBreakdown = self::computeCheckoutBreakdown($repairRequest);
        $subtotal = (float) ($baseBreakdown['services_subtotal'] ?? $baseBreakdown['invoice_subtotal'] ?? 0);
        $deliveryFee = (float) ($baseBreakdown['delivery_fee'] ?? 0);
        $escrowFee = (float) ($baseBreakdown['escrow_fee'] ?? 0);

        $voucherSvc = app(\App\Services\VoucherService::class);
        $eval = $voucherSvc->evaluate(
            $validated['voucher_code'],
            $subtotal,
            $deliveryFee,
            $shop,
            $user,
            (float) ($baseBreakdown['commission_rate_pct'] ?? 8),
            $validated['payment_method'] ?? null,
            $repairRequest->requiresCourierLogistics(),
            false,
            (int) $repairRequest->id
        );

        if (!$eval['valid']) {
            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $eval['error']], 422)
                : back()->with('error', $eval['error'] ?: 'Invalid voucher code.');
        }

        $newDiscount = round((float) $eval['discount'], 2);
        $newTotal = max(0.0, round($subtotal + $escrowFee + $deliveryFee - $newDiscount, 2));

        DB::transaction(function () use ($repairRequest, $eval, $newDiscount, $newTotal, $user, $shop, $voucherSvc) {
            $updates = [
                'voucher_id' => $eval['voucher_id'],
                'voucher_code' => $eval['code'],
                'discount_amount' => $newDiscount,
            ];
            if (($repairRequest->source ?? '') === 'DIRECT_SERVICE') {
                $updates['quoted_final_amount'] = $newTotal;
                if ($repairRequest->repairJob) {
                    $repairRequest->repairJob->update(['final_quoted_amount' => $newTotal]);
                }
            }
            $repairRequest->update($updates);

            $repairRequest->payments()
                ->where('status', 'PENDING')
                ->update(['amount' => $newTotal]);

            if ($eval['voucher']) {
                $voucherSvc->recordRedemption($eval['voucher'], $user, $repairRequest, $shop, $newDiscount);
            }
        });

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'voucher_code' => $eval['code'],
                'discount' => $newDiscount,
                'total_payable' => $newTotal,
                'required_payment_method' => $eval['required_payment_method'],
                'label' => $eval['label'],
            ]);
        }

        return back()->with('success', "Voucher {$eval['code']} applied (-৳" . number_format($newDiscount, 0) . ').');
    }

    /**
     * Remove the active voucher from an unpaid RepairRequest at Secure Checkout.
     * Route: POST|DELETE /checkout/payment/{requestId}/voucher/remove
     */
    public function removeRequestVoucher(Request $request, $requestId)
    {
        $user = $request->user();
        abort_unless($user, 403);

        $repairRequest = RepairRequest::with(['bids.shop', 'requestedShop', 'repairJob', 'payments'])->findOrFail($requestId);
        abort_unless((int) $repairRequest->customer_id === (int) $user->id || $user->role === 'admin', 403);

        if ($repairRequest->payments->where('status', 'PAID')->isEmpty()) {
            $priorDiscount = (float) ($repairRequest->discount_amount ?? 0);
            DB::transaction(function () use ($repairRequest, $priorDiscount) {
                app(\App\Services\VoucherService::class)->releaseRedemptionForCancelledOrder($repairRequest);

                $updates = [
                    'voucher_id' => null,
                    'voucher_code' => null,
                    'discount_amount' => 0.00,
                ];
                if (($repairRequest->source ?? '') === 'DIRECT_SERVICE' && $repairRequest->quoted_final_amount !== null) {
                    $restoredTotal = round((float) $repairRequest->quoted_final_amount + $priorDiscount, 2);
                    $updates['quoted_final_amount'] = $restoredTotal;
                    if ($repairRequest->repairJob) {
                        $repairRequest->repairJob->update(['final_quoted_amount' => $restoredTotal]);
                    }
                    $repairRequest->payments()->where('status', 'PENDING')->update(['amount' => $restoredTotal]);
                }
                $repairRequest->update($updates);
            });
        }

        if ($request->expectsJson()) {
            return response()->json(['success' => true]);
        }

        return back()->with('success', 'Voucher removed.');
    }

    /**
     * Initiate payment transaction via official SSLCommerz-Laravel Hosted Checkout.
     * Route: POST /payment/initiate
     */
    public function initiatePayment(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return redirect('/login')->with('warning', 'Please sign in to complete your payment.');
        }

        $validated = $request->validate([
            'repair_request_id' => 'required|integer|exists:repair_requests,id',
            'payment_method' => 'nullable|string|in:CASH,SSLCOMMERZ,BKASH,NAGAD,CARD,ROCKET',
        ]);

        $repairRequest = RepairRequest::with([
            'customer',
            'bids.shop',
            'requestedShop',
            'repairJob.acceptedBid',
            'repairJob.shop',
            'invoices',
            'payments',
        ])->findOrFail($validated['repair_request_id']);

        if ((int) $repairRequest->customer_id !== (int) $user->id && $user->role !== 'admin') {
            abort(403, 'Only the order owner or an administrator can initiate payment for this repair request.');
        }

        $alreadyPaid = $repairRequest->payments->where('status', 'PAID')->sortByDesc('id')->first();
        if ($alreadyPaid && $alreadyPaid->invoice_id) {
            return redirect()
                ->route('invoices.show', $alreadyPaid->invoice_id)
                ->with('success', 'This repair order has already been paid and secured with Meramot Buyer Protection.');
        }

        if ($blockReason = $this->resolveCheckoutBlockReason($repairRequest)) {
            return redirect()
                ->route('requests.track', $repairRequest->id)
                ->with('warning', $blockReason);
        }

        $rawChannel = strtoupper((string) ($validated['payment_method'] ?? 'SSLCOMMERZ'));

        if ($err = $this->validateVoucherPaymentChannel($repairRequest, $rawChannel)) {
            return back()->with('error', $err);
        }

        $breakdown = self::computeCheckoutBreakdown($repairRequest);
        if (!empty($breakdown['has_pending_installation_quote'])) {
            return redirect()
                ->route('requests.track', $repairRequest->id)
                ->with('warning', 'Confirm or skip the workshop installation quote before completing online payment.');
        }

        if ($rawChannel === 'CASH') {
            $payableAmount = round((float) ($breakdown['total_payable'] ?? 0), 2);
            $latestInvoiceId = $repairRequest->invoices->sortByDesc('id')->first()?->id;

            DB::transaction(function () use ($repairRequest, $payableAmount, $latestInvoiceId) {
                $repairRequest->update(['payment_method' => 'CASH']);
                Order::syncFromRepairRequest($repairRequest, ['payment_method' => 'CASH']);

                $staleOnline = PaymentTransaction::where('repair_request_id', $repairRequest->id)
                    ->where('status', 'PENDING')
                    ->whereIn('payment_method', ['BKASH', 'CARD', 'SSLCOMMERZ', 'NAGAD'])
                    ->get();

                foreach ($staleOnline as $staleTxn) {
                    $meta = json_decode((string) $staleTxn->gateway_response, true);
                    if (!is_array($meta)) {
                        $meta = $staleTxn->gateway_response ? ['raw_gateway_response' => (string) $staleTxn->gateway_response] : [];
                    }
                    $meta['reason'] = 'switched_to_cash';
                    $meta['void_reason'] = 'Switched to Cash payment';
                    $meta['switched_to_cash_at'] = now()->toIso8601String();
                    $staleTxn->update([
                        'status' => 'FAILED',
                        'gateway_response' => json_encode($meta),
                    ]);
                }

                $pendingCashRows = PaymentTransaction::where('repair_request_id', $repairRequest->id)
                    ->where('payment_method', 'CASH')
                    ->where('status', 'PENDING')
                    ->orderByDesc('id')
                    ->get();

                if ($pendingCashRows->isNotEmpty()) {
                    $primaryCash = $pendingCashRows->first();
                    $primaryCash->update([
                        'amount' => $payableAmount,
                        'currency' => 'BDT',
                        'invoice_id' => $primaryCash->invoice_id ?? $latestInvoiceId,
                    ]);

                    foreach ($pendingCashRows->slice(1) as $dup) {
                        $dupMeta = json_decode((string) $dup->gateway_response, true);
                        if (!is_array($dupMeta)) {
                            $dupMeta = $dup->gateway_response ? ['raw_gateway_response' => (string) $dup->gateway_response] : [];
                        }
                        $dup->update([
                            'status' => 'FAILED',
                            'gateway_response' => json_encode(array_merge($dupMeta, [
                                'reason' => 'superseded_duplicate_cash',
                                'void_reason' => 'Superseded by newer Cash selection',
                                'superseded_at' => now()->toIso8601String(),
                            ])),
                        ]);
                    }
                } else {
                    PaymentTransaction::create([
                        'user_id' => $repairRequest->customer_id,
                        'repair_request_id' => $repairRequest->id,
                        'invoice_id' => $latestInvoiceId,
                        'amount' => $payableAmount,
                        'currency' => 'BDT',
                        'payment_method' => 'CASH',
                        'status' => 'PENDING',
                        'transaction_reference' => 'MRM-COD-' . strtoupper(Str::random(10)),
                        'gateway_response' => json_encode([
                            'mode' => 'cash_selection',
                            'selected_at' => now()->toIso8601String(),
                        ]),
                    ]);
                }
            });

            $repairRequest->unsetRelation('payments');
            $payCtx = OrderWorkflowResolver::resolvePaymentContext($repairRequest, $breakdown);

            return redirect()
                ->route('requests.track', $repairRequest->id)
                ->with('success', $payCtx['cod_confirmed_flash']);
        }

        [$invoice, $payment] = $this->createPendingInvoiceAndTransaction($repairRequest, $user, $breakdown, $rawChannel);

        if ($rawChannel === 'BKASH') {
            return redirect()->route('payment.bkash', [
                'transactionRef' => $payment->transaction_reference,
            ]);
        }

        if ($this->shouldCallLiveSslCommerzGateway()) {
            $postData = $this->buildSslCommerzPayload($repairRequest, $invoice, $payment, $rawChannel);
            $sslc = new SslCommerzNotification();
            $gatewayResp = $sslc->makePayment($postData, 'hosted');

            if (is_array($gatewayResp) && !empty($gatewayResp['GatewayPageURL'])) {
                $payment->update([
                    'gateway_response' => json_encode([
                        'mode' => 'sslcommerz_official_hosted',
                        'requested_channel' => $rawChannel,
                        'sessionkey' => $gatewayResp['sessionkey'] ?? null,
                        'gateway_page_url' => $gatewayResp['GatewayPageURL'],
                        'initiated_at' => now()->toIso8601String(),
                    ]),
                ]);
                return redirect()->away($gatewayResp['GatewayPageURL']);
            }
        }

        return redirect()->route('payment.sandbox', [
            'transactionRef' => $payment->transaction_reference,
            'channel' => strtolower($rawChannel),
        ]);
    }

    /**
     * Initiate SSLCommerz EasyCheckout AJAX Popup session.
     * Route: POST /payment/pay-via-ajax (CSRF-exempt for embed.min.js)
     */
    public function payViaAjax(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['status' => 'fail', 'data' => null, 'message' => 'Unauthenticated.'], 401);
        }

        $cartJson = json_decode((string) $request->input('cart_json', '{}'), true);
        if (!is_array($cartJson)) {
            $cartJson = [];
        }

        $requestId = $request->input('repair_request_id')
            ?? ($cartJson['repair_request_id'] ?? $cartJson['order'] ?? null);
        $rawChannel = strtoupper((string) (
            $request->input('payment_method')
            ?? $cartJson['payment_method']
            ?? 'SSLCOMMERZ'
        ));
        if (!in_array($rawChannel, ['SSLCOMMERZ', 'BKASH', 'NAGAD', 'CARD', 'ROCKET'], true)) {
            $rawChannel = 'SSLCOMMERZ';
        }

        if (!$requestId) {
            return response()->json(['status' => 'fail', 'data' => null, 'message' => 'Missing repair_request_id.'], 422);
        }

        $repairRequest = RepairRequest::with([
            'customer',
            'bids.shop',
            'requestedShop',
            'repairJob.acceptedBid',
            'repairJob.shop',
            'invoices',
            'payments',
        ])->find($requestId);

        if (!$repairRequest) {
            return response()->json(['status' => 'fail', 'data' => null, 'message' => 'Repair order not found.'], 404);
        }

        if ((int) $repairRequest->customer_id !== (int) $user->id && $user->role !== 'admin') {
            return response()->json(['status' => 'fail', 'data' => null, 'message' => 'Unauthorized payment session.'], 403);
        }

        if ($repairRequest->payments->where('status', 'PAID')->isNotEmpty()) {
            return response()->json(['status' => 'fail', 'data' => null, 'message' => 'This order is already paid.'], 422);
        }

        if ($err = $this->validateVoucherPaymentChannel($repairRequest, $rawChannel)) {
            return response()->json(['status' => 'fail', 'data' => null, 'message' => $err], 422);
        }

        $breakdown = self::computeCheckoutBreakdown($repairRequest);
        if (!empty($breakdown['has_pending_installation_quote'])) {
            return response()->json(['status' => 'fail', 'data' => null, 'message' => 'Confirm pending installation quote first.'], 422);
        }

        [$invoice, $payment] = $this->createPendingInvoiceAndTransaction($repairRequest, $user, $breakdown, $rawChannel);
        $postData = $this->buildSslCommerzPayload($repairRequest, $invoice, $payment, $rawChannel);

        $sslc = new SslCommerzNotification();
        $jsonBody = $sslc->makePayment($postData, 'checkout', 'json');

        return response($jsonBody, 200, ['Content-Type' => 'application/json']);
    }

    protected function resolveCheckoutBlockReason(RepairRequest $repairRequest): ?string
    {
        $status = strtoupper(trim((string) ($repairRequest->status ?? '')));
        if ($status === RepairRequest::STATUS_CANCELLED) {
            return 'This order has been cancelled and cannot proceed to checkout.';
        }
        if ($status === RepairRequest::STATUS_REJECTED) {
            return 'This order was declined and cannot proceed to checkout.';
        }
        if ($status === RepairRequest::STATUS_WAITING_APPROVAL) {
            return 'Approve or decline the pending final quote before proceeding to checkout.';
        }
        if (
            $status === RepairRequest::STATUS_BIDDING
            && empty($repairRequest->selected_bid_id)
            && (float) ($repairRequest->quoted_final_amount ?? 0) <= 0
        ) {
            return 'Accept a workshop quote before proceeding to checkout.';
        }

        return null;
    }

    protected function validateVoucherPaymentChannel(RepairRequest $repairRequest, string $rawChannel): ?string
    {
        if (!empty($repairRequest->voucher_code) && \Illuminate\Support\Facades\Schema::hasTable('vouchers')) {
            $linkedVoucher = $repairRequest->voucher_id
                ? \App\Models\Voucher::find($repairRequest->voucher_id)
                : \App\Models\Voucher::where('code', strtoupper($repairRequest->voucher_code))->first();
            if ($linkedVoucher && !empty($linkedVoucher->required_payment_method)) {
                $reqPay = strtoupper(trim($linkedVoucher->required_payment_method));
                if ($rawChannel !== $reqPay) {
                    $payLbl = $linkedVoucher->paymentMethodLabel() ?: $reqPay;
                    return "Applied voucher {$linkedVoucher->code} requires paying with {$payLbl}. Select {$payLbl} or remove the voucher first.";
                }
            }
        }
        return null;
    }

    protected function shouldCallLiveSslCommerzGateway(): bool
    {
        $storeId = (string) config('sslcommerz.apiCredentials.store_id', '');
        $storePass = (string) config('sslcommerz.apiCredentials.store_password', '');
        $hasRealCreds = $storeId !== '' && $storePass !== '' && !in_array($storeId, ['meramot_sandbox', 'testbox'], true);
        if (!$hasRealCreds) {
            return false;
        }
        return !app()->runningUnitTests() || (bool) config('sslcommerz.force_live_in_tests', false);
    }

    protected function createPendingInvoiceAndTransaction(
        RepairRequest $repairRequest,
        $user,
        array $breakdown,
        string $rawChannel
    ): array {
        $dbPaymentMethod = $rawChannel === 'ROCKET' ? 'SSLCOMMERZ' : $rawChannel;
        $shopId = $repairRequest->repairJob?->shop_id
            ?? $repairRequest->requested_shop_id
            ?? $repairRequest->bids?->firstWhere('id', $repairRequest->selected_bid_id)?->shop_id;
        $primarySvcId = $shopId ? ShopService::where('shop_id', $shopId)->value('id') : null;

        return DB::transaction(function () use ($repairRequest, $user, $breakdown, $shopId, $primarySvcId, $dbPaymentMethod, $rawChannel) {
            $now = now();
            $invoiceSubtotal = $breakdown['invoice_subtotal'];
            $commissionAmount = round((float) ($breakdown['escrow_fee'] ?? 0), 2);

            $invoice = Invoice::where('repair_request_id', $repairRequest->id)
                ->orderByDesc('id')
                ->first();

            if ($invoice) {
                $invoice->update([
                    'repair_job_id' => $repairRequest->repairJob?->id ?? $invoice->repair_job_id,
                    'shop_id' => $shopId ?? $invoice->shop_id,
                    'type' => 'FINAL',
                    'status' => $invoice->status === 'PAID' ? 'PAID' : 'ISSUED',
                    'subtotal_amount' => $invoiceSubtotal,
                    'delivery_amount' => $breakdown['delivery_fee'],
                    'discount_amount' => $breakdown['discount_amount'],
                    'commission_amount' => $commissionAmount,
                    'total_amount' => $breakdown['total_payable'],
                    'issued_at' => $invoice->issued_at ?? $now,
                    'due_at' => $invoice->due_at ?? $now->copy()->addDays(2),
                ]);
                $invoice->lineItems()->delete();
            } else {
                $invoice = Invoice::create([
                    'repair_request_id' => $repairRequest->id,
                    'repair_job_id' => $repairRequest->repairJob?->id,
                    'shop_id' => $shopId,
                    'type' => 'FINAL',
                    'status' => 'ISSUED',
                    'invoice_number' => 'INV-' . $now->format('Y') . '-' . str_pad((string) $repairRequest->id, 4, '0', STR_PAD_LEFT) . '-' . strtoupper(Str::random(3)),
                    'subtotal_amount' => $invoiceSubtotal,
                    'delivery_amount' => $breakdown['delivery_fee'],
                    'discount_amount' => $breakdown['discount_amount'],
                    'commission_amount' => $commissionAmount,
                    'total_amount' => $breakdown['total_payable'],
                    'issued_at' => $now,
                    'due_at' => $now->copy()->addDays(2),
                ]);
            }

            foreach ($breakdown['line_items'] as $item) {
                $invoice->lineItems()->create([
                    'shop_service_id' => $item['shop_service_id'] ?? $primarySvcId,
                    'title' => $item['title'],
                    'description' => $item['description'],
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price'],
                    'total_price' => $item['total_price'],
                ]);
            }

            $stalePendingTxns = PaymentTransaction::where('repair_request_id', $repairRequest->id)
                ->where('status', 'PENDING')
                ->get();

            foreach ($stalePendingTxns as $staleTxn) {
                $staleMeta = json_decode((string) $staleTxn->gateway_response, true);
                if (!is_array($staleMeta)) {
                    $staleMeta = $staleTxn->gateway_response ? ['raw_gateway_response' => (string) $staleTxn->gateway_response] : [];
                }
                $staleMeta['void_reason'] = 'Superseded by new checkout attempt';
                $staleMeta['superseded_at'] = $now->toIso8601String();
                $staleTxn->update([
                    'status' => 'FAILED',
                    'gateway_response' => json_encode($staleMeta),
                ]);
            }

            $payment = PaymentTransaction::create([
                'user_id' => $repairRequest->customer_id,
                'repair_request_id' => $repairRequest->id,
                'invoice_id' => $invoice->id,
                'amount' => $breakdown['total_payable'],
                'currency' => 'BDT',
                'payment_method' => $dbPaymentMethod,
                'status' => 'PENDING',
                'transaction_reference' => 'MRM-TXN-' . strtoupper(Str::random(10)),
                'gateway_response' => json_encode([
                    'mode' => 'escrow_gateway_init',
                    'requested_channel' => $rawChannel,
                    'initiated_by_user_id' => $user->id,
                    'initiated_at' => $now->toIso8601String(),
                ]),
            ]);

            return [$invoice, $payment];
        });
    }

    protected function buildSslCommerzPayload(
        RepairRequest $repairRequest,
        Invoice $invoice,
        PaymentTransaction $payment,
        string $rawChannel
    ): array {
        $multiCard = match ($rawChannel) {
            'BKASH' => 'bkash',
            'NAGAD' => 'nagad',
            'CARD' => 'visacard,mastercard,amexcard',
            default => null,
        };

        $isPureSparePart = $repairRequest->isPureSparePartOrder();
        $resolvedCity = trim((string) ($repairRequest->customer?->city ?? ''));
        if ($resolvedCity === '' && !empty($repairRequest->dropoff_address)) {
            $addrParts = array_values(array_filter(array_map('trim', explode(',', (string) $repairRequest->dropoff_address))));
            $lastPart = end($addrParts) ?: '';
            $resolvedCity = (strcasecmp($lastPart, 'Bangladesh') === 0 && count($addrParts) >= 2)
                ? $addrParts[count($addrParts) - 2]
                : $lastPart;
        }
        if ($resolvedCity === '') {
            $resolvedCity = 'Dhaka';
        }

        return [
            'total_amount' => number_format(max(10.0, (float) $payment->amount), 2, '.', ''),
            'currency' => $payment->currency ?: 'BDT',
            'tran_id' => $payment->transaction_reference,
            'multi_card_name' => $multiCard,
            'cus_name' => $repairRequest->customer?->name ?? 'Meramot Customer',
            'cus_email' => $repairRequest->customer?->email ?? 'customer@meramot.demo',
            'cus_add1' => $repairRequest->pickup_address ?: ($repairRequest->dropoff_address ?: 'Dhaka, Bangladesh'),
            'cus_add2' => '',
            'cus_city' => $resolvedCity,
            'cus_state' => $resolvedCity,
            'cus_postcode' => '1205',
            'cus_country' => 'Bangladesh',
            'cus_phone' => $repairRequest->contact_phone ?: ($repairRequest->customer?->phone ?? '01700000000'),
            'cus_fax' => '',
            'shipping_method' => $repairRequest->requiresCourierLogistics() ? 'YES' : 'NO',
            'num_of_item' => max(1, $invoice->lineItems()->count()),
            'ship_name' => 'Meramot Logistics',
            'ship_add1' => $repairRequest->dropoff_address ?: ($repairRequest->pickup_address ?: 'Dhaka'),
            'ship_add2' => '',
            'ship_city' => $resolvedCity,
            'ship_state' => $resolvedCity,
            'ship_postcode' => '1205',
            'ship_country' => 'Bangladesh',
            'product_name' => Str::limit((string) ($repairRequest->title ?: ($isPureSparePart ? 'Spare Parts Order' : 'Electronics Repair Order')), 200, ''),
            'product_category' => $isPureSparePart ? 'Spare Parts' : 'Electronics Repair',
            'product_profile' => $isPureSparePart ? 'physical-goods' : 'non-physical-goods',
            'value_a' => (string) $repairRequest->id,
            'value_b' => (string) $invoice->invoice_number,
            'value_c' => (string) $rawChannel,
            'value_d' => (string) $payment->id,
        ];
    }

    /**
     * Interactive Bangladeshi SSLCommerz / MFS Escrow Sandbox Simulator.
     * Route: GET /payment/sandbox/{transactionRef}
     */
    public function showSandbox(Request $request, string $transactionRef)
    {
        $user = $request->user();
        if (!$user) {
            return redirect()->guest(route('login'))->with('warning', 'Please sign in to access this payment session.');
        }

        $payment = PaymentTransaction::with([
            'repairRequest.customer',
            'invoice.lineItems',
            'invoice.shop',
        ])->where('transaction_reference', $transactionRef)->firstOrFail();

        if ((int) $payment->user_id !== (int) $user->id && $user->role !== 'admin') {
            abort(403, 'Unauthorized payment session.');
        }

        if ($payment->status === 'PAID' && $payment->invoice_id) {
            return redirect()->route('invoices.show', ['invoice' => $payment->invoice_id, 'paid' => 1]);
        }

        $gatewayMeta = json_decode((string) $payment->gateway_response, true) ?: [];
        $activeChannel = strtoupper((string) ($request->query('channel') ?: ($gatewayMeta['requested_channel'] ?? $payment->payment_method ?: 'BKASH')));
        if (!in_array($activeChannel, ['BKASH', 'NAGAD', 'ROCKET', 'CARD', 'SSLCOMMERZ'], true)) {
            $activeChannel = 'BKASH';
        }

        return view('checkout.sandbox-gateway', compact('payment', 'activeChannel'));
    }

    /**
     * SSLCommerz / Sandbox success callback handler.
     * Route: POST|GET /payment/success (CSRF-exempt)
     */
    public function handleSuccess(Request $request, MultiChannelNotificationService $notifier)
    {
        $tranRef = (string) ($request->input('tran_id') ?: $request->input('transaction_reference'));
        if ($tranRef === '') {
            return redirect('/')->with('error', 'Missing payment transaction reference.');
        }

        $payment = PaymentTransaction::with([
            'repairRequest.customer',
            'repairRequest.repairJob.shop.vendorProfile',
            'invoice',
        ])->where('transaction_reference', $tranRef)->firstOrFail();

        $payload = $request->all();
        if ($payment->status === 'PAID' && $payment->invoice_id) {
            return redirect()
                ->route('invoices.show', ['invoice' => $payment->invoice_id, 'paid' => 1])
                ->with('success', "Transaction already verified! Official receipt {$payment->invoice?->invoice_number} is ready.");
        }

        $shouldValidate = $request->filled('val_id')
            && $request->input('mode') !== 'sandbox_simulator'
            && (!app()->runningUnitTests() || (bool) config('sslcommerz.force_live_in_tests', false));

        if ($shouldValidate) {
            $sslc = new SslCommerzNotification();
            $valid = $sslc->orderValidate($request->all(), $tranRef, (float) $payment->amount, $payment->currency ?: 'BDT');
            if (!$valid) {
                $payment->update([
                    'status' => 'FAILED',
                    'gateway_response' => json_encode([
                        'mode' => 'sslcommerz_validation_failed',
                        'error' => $sslc->getError() ?: 'Validation failed',
                        'val_id' => $request->input('val_id'),
                        'failed_at' => now()->toIso8601String(),
                    ]),
                ]);
                return redirect()
                    ->route('payment.checkout', $payment->repair_request_id)
                    ->with('error', 'SSLCommerz transaction validation failed: ' . ($sslc->getError() ?: 'Invalid transaction.'));
            }
            $sslcData = $sslc->getSslcData();
            if ($sslcData) {
                $payload['gateway_mode'] = 'sslcommerz_official_validated';
                $payload['val_id'] = $sslcData->val_id ?? $request->input('val_id');
                $payload['bank_tran_id'] = $sslcData->bank_tran_id ?? $request->input('bank_tran_id');
                $payload['card_type'] = $sslcData->card_type ?? $request->input('card_type');
                $payload['card_issuer'] = $sslcData->card_issuer ?? $request->input('card_issuer');
                $payload['store_amount'] = $sslcData->store_amount ?? null;
                $payload['tran_date'] = $sslcData->tran_date ?? null;
            }
        }

        $invoice = $this->finalizeSuccessfulPayment($payment, $payload, $notifier);

        return redirect()
            ->route('invoices.show', ['invoice' => $invoice->id, 'paid' => 1])
            ->with('success', "Payment of ৳" . number_format((float) $payment->amount, 2) . " authorized! Official receipt {$invoice->invoice_number} is ready.");
    }

    /**
     * SSLCommerz / Sandbox failed payment callback handler.
     * Route: POST|GET /payment/fail (CSRF-exempt)
     */
    public function handleFail(Request $request)
    {
        $tranRef = (string) ($request->input('tran_id') ?: $request->input('transaction_reference'));
        $payment = PaymentTransaction::where('transaction_reference', $tranRef)->firstOrFail();

        if ($payment->status !== 'PAID') {
            $payment->update([
                'status' => 'FAILED',
                'gateway_response' => json_encode([
                    'mode' => 'sslcommerz_fail_callback',
                    'outcome' => 'FAILED',
                    'reason' => $request->input('error_reason', $request->input('error', 'Authorization declined by issuer / sandbox test failure.')),
                    'failed_at' => now()->toIso8601String(),
                ]),
            ]);
        }

        return redirect()
            ->route('payment.checkout', $payment->repair_request_id)
            ->with('error', 'Payment authorization failed or was declined. No funds were deducted — please retry with another MFS wallet or card.');
    }

    /**
     * SSLCommerz / Sandbox customer cancellation handler.
     * Route: POST|GET /payment/cancel (CSRF-exempt)
     */
    public function handleCancel(Request $request)
    {
        $tranRef = (string) ($request->input('tran_id') ?: $request->input('transaction_reference'));
        $payment = PaymentTransaction::where('transaction_reference', $tranRef)->firstOrFail();

        if ($payment->status === 'PENDING') {
            $payment->update([
                'status' => 'FAILED',
                'gateway_response' => json_encode([
                    'mode' => 'sslcommerz_cancel_callback',
                    'outcome' => 'CANCELLED',
                    'cancelled_at' => now()->toIso8601String(),
                ]),
            ]);
        }

        return redirect()
            ->route('payment.checkout', $payment->repair_request_id)
            ->with('warning', 'Payment session cancelled. Your repair order remains active and can be paid online or upon return.');
    }

    /**
     * Asynchronous SSLCommerz Instant Payment Notification (IPN) webhook.
     * Route: POST /payment/ipn (CSRF-exempt)
     */
    public function handleIpn(Request $request, MultiChannelNotificationService $notifier)
    {
        $tranRef = (string) ($request->input('tran_id') ?: $request->input('transaction_reference'));
        if ($tranRef === '') {
            return response()->json(['ok' => false, 'message' => 'Missing tran_id'], 422);
        }

        $payment = PaymentTransaction::with([
            'repairRequest.customer',
            'repairRequest.repairJob.shop.vendorProfile',
            'invoice',
        ])->where('transaction_reference', $tranRef)->first();

        if (!$payment) {
            return response()->json(['ok' => false, 'message' => 'Transaction not found'], 404);
        }

        if ($payment->status === 'PAID') {
            return response()->json([
                'ok' => true,
                'status' => 'PAID',
                'transaction_reference' => $payment->transaction_reference,
                'invoice_number' => $payment->invoice?->invoice_number,
            ]);
        }

        $gatewayStatus = strtoupper((string) $request->input('status', 'VALID'));
        $payload = $request->all();

        $shouldValidate = $request->filled('val_id')
            && $request->input('mode') !== 'sandbox_simulator'
            && (!app()->runningUnitTests() || (bool) config('sslcommerz.force_live_in_tests', false));

        if ($shouldValidate && in_array($gatewayStatus, ['VALID', 'VALIDATED', 'PAID', 'SUCCESS'], true)) {
            $sslc = new SslCommerzNotification();
            if (!$sslc->orderValidate($request->all(), $tranRef, (float) $payment->amount, $payment->currency ?: 'BDT')) {
                $payment->update([
                    'status' => 'FAILED',
                    'gateway_response' => json_encode([
                        'mode' => 'ipn_validation_failed',
                        'error' => $sslc->getError() ?: 'IPN validation failed',
                        'val_id' => $request->input('val_id'),
                    ]),
                ]);
                return response()->json([
                    'ok' => false,
                    'status' => 'FAILED',
                    'message' => $sslc->getError() ?: 'Invalid Transaction',
                ], 422);
            }
            $sslcData = $sslc->getSslcData();
            if ($sslcData) {
                $payload['gateway_mode'] = 'sslcommerz_ipn_validated';
                $payload['val_id'] = $sslcData->val_id ?? $request->input('val_id');
                $payload['bank_tran_id'] = $sslcData->bank_tran_id ?? $request->input('bank_tran_id');
                $payload['card_type'] = $sslcData->card_type ?? $request->input('card_type');
                $payload['card_issuer'] = $sslcData->card_issuer ?? $request->input('card_issuer');
                $payload['store_amount'] = $sslcData->store_amount ?? null;
                $payload['tran_date'] = $sslcData->tran_date ?? null;
            }
        }

        if (in_array($gatewayStatus, ['VALID', 'VALIDATED', 'PAID', 'SUCCESS'], true)) {
            $invoice = $this->finalizeSuccessfulPayment($payment, $payload, $notifier);
            return response()->json([
                'ok' => true,
                'status' => 'PAID',
                'transaction_reference' => $payment->transaction_reference,
                'invoice_number' => $invoice->invoice_number,
            ]);
        }

        $payment->update([
            'status' => 'FAILED',
            'gateway_response' => json_encode([
                'mode' => 'ipn_webhook',
                'gateway_status' => $gatewayStatus,
                'payload' => $request->except(['store_passwd']),
            ]),
        ]);

        return response()->json([
            'ok' => true,
            'status' => $payment->status,
            'transaction_reference' => $payment->transaction_reference,
        ]);
    }

    /**
     * View official HTML Invoice & Escrow Receipt.
     * Route: GET /invoices/{invoice}
     */
    public function showInvoice(Request $request, Invoice $invoice)
    {
        $invoice->loadMissing([
            'lineItems',
            'shop.vendorProfile',
            'repairRequest.customer',
            'repairRequest.requestedShop.vendorProfile',
            'repairJob.shop.vendorProfile',
            'repairJob.warranty',
            'paymentTransactions',
        ]);

        $this->authorizeInvoiceViewer($request, $invoice);

        $paidTransaction = $invoice->paymentTransactions
            ->where('status', 'PAID')
            ->sortByDesc('id')
            ->first();

        return view('invoices.show', compact('invoice', 'paidTransaction'));
    }

    /**
     * Convenience redirect from RepairRequest ID to its latest official Invoice.
     * Route: GET /requests/{requestId}/invoice
     */
    public function showRequestInvoice(Request $request, $requestId)
    {
        $user = $request->user();
        if (!$user) {
            return redirect()->guest(route('login'))->with('warning', 'Please sign in to view this invoice.');
        }

        $req = RepairRequest::with([
            'bids.shop.vendorProfile',
            'requestedShop.vendorProfile',
            'repairJob.acceptedBid',
            'repairJob.shop.vendorProfile',
        ])->findOrFail($requestId);

        $isAdmin = $user->role === 'admin';
        $isCustomerOwner = (int) $req->customer_id === (int) $user->id;
        $isVendorOwner = false;
        if ($user->role === 'vendor') {
            $vpId = (int) (VendorProfile::where('user_id', $user->id)->value('id') ?? 0);
            $jobShopVpId = (int) ($req->repairJob?->shop?->vendor_profile_id ?? 0);
            $reqShopVpId = (int) ($req->requestedShop?->vendor_profile_id ?? 0);
            $isVendorOwner = $vpId > 0 && ($jobShopVpId === $vpId || $reqShopVpId === $vpId);
        }

        if (!$isAdmin && !$isCustomerOwner && !$isVendorOwner) {
            abort(403, 'You do not have permission to access this invoice.');
        }

        $invoice = Invoice::where('repair_request_id', $req->id)
            ->orderByRaw("CASE WHEN status = 'PAID' THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->first();

        if (!$invoice) {
            if (in_array(strtoupper((string) $req->status), [
                RepairRequest::STATUS_BIDDING,
                RepairRequest::STATUS_CANCELLED,
                RepairRequest::STATUS_REJECTED,
            ], true)) {
                abort(404, 'No invoice is available for this order.');
            }

            $breakdown = OrderPricingEngine::forRepairRequest($req);
            $shopId = $req->repairJob?->shop_id
                ?? $req->requested_shop_id
                ?? $req->bids?->firstWhere('id', $req->selected_bid_id)?->shop_id;
            $primarySvcId = $shopId ? ShopService::where('shop_id', $shopId)->value('id') : null;
            $now = now();

            $invoice = DB::transaction(function () use ($req, $breakdown, $shopId, $primarySvcId, $now) {
                $inv = Invoice::create([
                    'repair_request_id' => $req->id,
                    'repair_job_id' => $req->repairJob?->id,
                    'shop_id' => $shopId,
                    'type' => 'FINAL',
                    'status' => 'ISSUED',
                    'invoice_number' => 'INV-' . $now->format('Y') . '-' . str_pad((string) $req->id, 4, '0', STR_PAD_LEFT) . '-' . strtoupper(Str::random(3)),
                    'subtotal_amount' => $breakdown['invoice_subtotal'],
                    'delivery_amount' => $breakdown['delivery_fee'],
                    'discount_amount' => $breakdown['discount_amount'],
                    'commission_amount' => round((float) ($breakdown['escrow_fee'] ?? 0), 2),
                    'total_amount' => $breakdown['total_payable'],
                    'issued_at' => $now,
                    'due_at' => $now->copy()->addDays(2),
                ]);

                foreach ($breakdown['line_items'] ?? [] as $item) {
                    $inv->lineItems()->create([
                        'shop_service_id' => $item['shop_service_id'] ?? $primarySvcId,
                        'title' => $item['title'],
                        'description' => $item['description'],
                        'quantity' => $item['quantity'],
                        'unit_price' => $item['unit_price'],
                        'total_price' => $item['total_price'],
                    ]);
                }

                return $inv;
            });
        }

        return redirect()->route('invoices.show', $invoice->id);
    }

    /**
     * Download Official Pure-PHP PDF 1.4 Invoice.
     * Route: GET /invoices/{invoice}/pdf
     */
    public function downloadPdf(Request $request, Invoice $invoice, PdfInvoiceService $pdfService)
    {
        $invoice->loadMissing([
            'lineItems',
            'shop.vendorProfile',
            'repairRequest.customer',
            'repairRequest.requestedShop.vendorProfile',
            'repairJob.shop.vendorProfile',
            'repairJob.warranty',
            'paymentTransactions',
        ]);

        $this->authorizeInvoiceViewer($request, $invoice);

        $pdfBytes = $pdfService->generate($invoice);
        $safeFilename = preg_replace('/[^A-Za-z0-9\-_]/', '_', $invoice->invoice_number ?: ('INV-' . $invoice->id)) . '.pdf';

        return response($pdfBytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $safeFilename . '"',
            'Content-Length' => (string) strlen($pdfBytes),
            'Cache-Control' => 'private, max-age=0, must-revalidate',
        ]);
    }

    /**
     * Public settlement bridge used by BkashGatewayController after verified PIN execution.
     */
    public function settleSuccessfulPayment(
        PaymentTransaction $payment,
        array $payload,
        MultiChannelNotificationService $notifier
    ): Invoice {
        return $this->finalizeSuccessfulPayment($payment, $payload, $notifier);
    }

    /**
     * Atomically settle a successful online payment into PaymentTransaction, Invoice, EscrowLedger & FinancialLedger.
     */
    protected function finalizeSuccessfulPayment(
        PaymentTransaction $payment,
        array $payload,
        MultiChannelNotificationService $notifier
    ): Invoice {
        $wasAlreadyPaid = $payment->status === 'PAID';

        $invoice = DB::transaction(function () use ($payment, $payload) {
            $now = now();
            $req = $payment->repairRequest;
            $job = $req?->repairJob;
            $selectedChannel = strtoupper((string) ($payload['channel'] ?? $payload['card_type'] ?? $payment->payment_method ?? 'SSLCOMMERZ'));
            $dbMethod = in_array($selectedChannel, ['BKASH', 'NAGAD', 'CARD', 'CASH', 'SSLCOMMERZ'], true)
                ? $selectedChannel
                : 'SSLCOMMERZ';

            $shopId = $payment->invoice?->shop_id
                ?? $job?->shop_id
                ?? $req?->requested_shop_id
                ?? $req?->bids?->firstWhere('id', $req->selected_bid_id)?->shop_id;

            $invoice = $payment->invoice;
            if (!$invoice) {
                $breakdown = $req ? self::computeCheckoutBreakdown($req) : [
                    'invoice_subtotal' => (float) $payment->amount,
                    'escrow_fee' => 0.0,
                    'delivery_fee' => 0.0,
                    'discount_amount' => 0.0,
                    'total_payable' => (float) $payment->amount,
                    'line_items' => [[
                        'shop_service_id' => null,
                        'title' => $req?->title ?: 'Repair Payment',
                        'description' => 'Verified workshop service & hardware listing',
                        'quantity' => 1,
                        'unit_price' => (float) $payment->amount,
                        'total_price' => (float) $payment->amount,
                    ]],
                ];

                $invoice = Invoice::create([
                    'repair_request_id' => $req?->id,
                    'repair_job_id' => $job?->id,
                    'shop_id' => $shopId,
                    'type' => 'FINAL',
                    'status' => 'PAID',
                    'invoice_number' => 'INV-' . $now->format('Y') . '-' . str_pad((string) ($req?->id ?? $payment->id), 4, '0', STR_PAD_LEFT) . '-' . strtoupper(Str::random(3)),
                    'subtotal_amount' => $breakdown['invoice_subtotal'],
                    'delivery_amount' => $breakdown['delivery_fee'],
                    'discount_amount' => $breakdown['discount_amount'],
                    'commission_amount' => round((float) ($breakdown['escrow_fee'] ?? 0), 2),
                    'total_amount' => $breakdown['total_payable'],
                    'issued_at' => $now,
                    'due_at' => $now,
                    'paid_at' => $now,
                ]);

                foreach ($breakdown['line_items'] as $li) {
                    $invoice->lineItems()->create($li);
                }
            } else {
                $invoice->update([
                    'status' => 'PAID',
                    'shop_id' => $invoice->shop_id ?? $shopId,
                    'repair_job_id' => $invoice->repair_job_id ?? $job?->id,
                    'paid_at' => $invoice->paid_at ?? $now,
                ]);
            }

            $bankTxnId = (string) ($payload['bank_tran_id'] ?? ('SBX-BNK-' . strtoupper(Str::random(8))));
            $valId = (string) ($payload['val_id'] ?? ('SBX-VAL-' . strtoupper(Str::random(8))));
            $payerPhone = !empty($payload['payer_phone']) ? trim((string) $payload['payer_phone']) : null;
            $payerSuffix = $payerPhone ? " • bKash {$payerPhone}" : '';

            $payment->update([
                'invoice_id' => $invoice->id,
                'payment_method' => $dbMethod,
                'status' => 'PAID',
                'payer_phone' => $payerPhone ?: $payment->payer_phone,
                'paid_at' => $payment->paid_at ?? $now,
                'gateway_response' => json_encode([
                    'mode' => $payload['gateway_mode'] ?? 'meramot_sandbox_escrow',
                    'channel' => $selectedChannel,
                    'wallet_masked' => $payload['wallet_masked'] ?? '017****0000',
                    'payer_phone' => $payerPhone,
                    'val_id' => $valId,
                    'bank_tran_id' => $bankTxnId,
                    'authorized_at' => $now->toIso8601String(),
                ]),
            ]);

            if ($req) {
                $stalePending = PaymentTransaction::where('repair_request_id', $req->id)
                    ->where('id', '!=', $payment->id)
                    ->where('status', 'PENDING')
                    ->get();

                foreach ($stalePending as $staleTxn) {
                    $staleMeta = json_decode((string) $staleTxn->gateway_response, true);
                    if (!is_array($staleMeta)) {
                        $staleMeta = $staleTxn->gateway_response ? ['raw_gateway_response' => (string) $staleTxn->gateway_response] : [];
                    }
                    $staleMeta['void_reason'] = 'Superseded by completed online payment';
                    $staleMeta['superseded_by_payment_id'] = (int) $payment->id;
                    $staleMeta['superseded_at'] = $now->toIso8601String();
                    $staleTxn->update([
                        'status' => 'FAILED',
                        'gateway_response' => json_encode($staleMeta),
                    ]);
                }

                $reqUpdates = ['payment_method' => $dbMethod];
                if (is_string($req->description) && preg_match('/Payment:\s*(BKASH|NAGAD|CARD|CASH|SSLCOMMERZ)\b/i', $req->description)) {
                    $syncedDescription = preg_replace(
                        '/Payment:\s*(BKASH|NAGAD|CARD|CASH|SSLCOMMERZ)\b/i',
                        'Payment: ' . $dbMethod,
                        $req->description
                    );
                    if (is_string($syncedDescription) && $syncedDescription !== $req->description) {
                        $reqUpdates['description'] = $syncedDescription;
                    }
                }

                $req->update($reqUpdates);
                Order::syncFromRepairRequest($req->fresh(), ['payment_method' => $dbMethod]);
            }

            $vendorNet = round((float) $invoice->subtotal_amount, 2);
            $shopForRate = $job?->shop ?? ($shopId ? RepairShop::with('vendorProfile')->find($shopId) : null);
            $ratePct = ServicePackageController::resolveCommissionRatePct($shopForRate);
            $rateDecimal = $ratePct / 100.0;
            $commission = (float) $invoice->commission_amount > 0
                ? round((float) $invoice->commission_amount, 2)
                : round($vendorNet * $rateDecimal, 2);
            $effectiveRateDecimal = $vendorNet > 0 ? ($commission / $vendorNet) : $rateDecimal;
            $subtotalGross = round($vendorNet + $commission, 2);
            $vendorUserId = $job?->shop?->vendorProfile?->user_id
                ?? $invoice->shop?->vendorProfile?->user_id;

            $hasHold = DB::table('escrow_ledgers')
                ->where('payment_id', $payment->id)
                ->where('action', 'HOLD')
                ->exists();

            if (!$hasHold) {
                DB::table('escrow_ledgers')->insert([
                    'payment_id' => $payment->id,
                    'repair_request_id' => $req?->id,
                    'customer_user_id' => $payment->user_id,
                    'vendor_user_id' => $vendorUserId,
                    'amount' => (float) $payment->amount,
                    'gross_amount' => $subtotalGross,
                    'platform_commission_amount' => $commission,
                    'vendor_net_amount' => $vendorNet,
                    'action' => 'HOLD',
                    'note' => "Online {$selectedChannel} payment secured in Meramot Escrow ({$payment->transaction_reference})",
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $isJobAlreadyCompleted = ($req?->status === 'COMPLETED') || ($job?->status === 'COMPLETED');

            $hasCustomerLedger = FinancialLedger::where('payment_id', $payment->id)
                ->where('entry_type', 'CUSTOMER_PAYMENT')
                ->exists();

            if (!$hasCustomerLedger) {
                if ($isJobAlreadyCompleted && $shopId) {
                    AdminLedgerController::settleOrderWithCommission(
                        $vendorNet,
                        (int) $shopId,
                        (int) $payment->id,
                        (int) $invoice->id,
                        $effectiveRateDecimal,
                        "Online {$selectedChannel} settlement ({$payment->transaction_reference}){$payerSuffix}"
                    );
                } else {
                    AdminLedgerController::logEntry(
                        'CUSTOMER_PAYMENT',
                        'CREDIT',
                        $subtotalGross,
                        "Online {$selectedChannel} escrow inflow received (Vendor ৳{$vendorNet} + Fee ৳{$commission}) ({$payment->transaction_reference}){$payerSuffix}",
                        [
                            'shop_id' => $shopId ? (int) $shopId : null,
                            'payment_id' => (int) $payment->id,
                            'invoice_id' => (int) $invoice->id,
                        ]
                    );
                }

                $deliveryAmt = round((float) ($invoice->delivery_amount ?? 0), 2);
                $voucherCodeUpper = strtoupper((string) ($req?->voucher_code ?? ''));
                $isFreeCourierVoucher = in_array($voucherCodeUpper, ['FREEDELIVERY', 'SHOPFREE', 'FREECOURIER'], true);
                if (!$isFreeCourierVoucher && $voucherCodeUpper !== '' && \Illuminate\Support\Facades\Schema::hasTable('vouchers')) {
                    $vRow = $req?->voucher_id
                        ? \App\Models\Voucher::find($req->voucher_id)
                        : \App\Models\Voucher::where('code', $voucherCodeUpper)->first();
                    $isFreeCourierVoucher = $vRow && $vRow->discount_type === \App\Models\Voucher::DISCOUNT_FREE_COURIER;
                }
                $deliveryDiscounted = $isFreeCourierVoucher
                    ? min($deliveryAmt, (float) ($invoice->discount_amount ?? 0))
                    : 0.0;
                $netLogisticsInflow = max(0.0, round($deliveryAmt - $deliveryDiscounted, 2));
                if ($netLogisticsInflow > 0.009) {
                    AdminLedgerController::logEntry(
                        'DELIVERY_FEE',
                        'CREDIT',
                        $netLogisticsInflow,
                        "Platform pickup & delivery logistics fee collected via {$selectedChannel} ({$payment->transaction_reference}){$payerSuffix}",
                        [
                            'shop_id' => $shopId ? (int) $shopId : null,
                            'payment_id' => (int) $payment->id,
                            'invoice_id' => (int) $invoice->id,
                        ]
                    );
                }
            }

            if ($isJobAlreadyCompleted) {
                $hasRelease = DB::table('escrow_ledgers')
                    ->where('payment_id', $payment->id)
                    ->where('action', 'RELEASE')
                    ->exists();

                if (!$hasRelease) {
                    DB::table('escrow_ledgers')->insert([
                        'payment_id' => $payment->id,
                        'repair_request_id' => $req?->id,
                        'customer_user_id' => $payment->user_id,
                        'vendor_user_id' => $vendorUserId,
                        'amount' => (float) $payment->amount,
                        'gross_amount' => $subtotalGross,
                        'platform_commission_amount' => $commission,
                        'vendor_net_amount' => $vendorNet,
                        'action' => 'RELEASE',
                        'note' => "Escrow released for completed Repair Request #{$req?->id}",
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }

            $auditPayloadAfter = [
                'status' => 'PAID',
                'channel' => $selectedChannel,
                'amount' => (float) $payment->amount,
                'invoice_number' => $invoice->invoice_number,
            ];
            if ($payerPhone !== null) {
                $auditPayloadAfter['payer_phone'] = $payerPhone;
            }

            AuditLog::create([
                'actor_id' => auth()->id() ?? $payment->user_id,
                'action' => 'online_escrow_payment_authorized',
                'target_resource' => "payment_transactions:{$payment->id}",
                'payload_before' => ['status' => 'PENDING'],
                'payload_after' => $auditPayloadAfter,
                'ip_address' => request()->ip() ?? '127.0.0.1',
            ]);

            return $invoice;
        });

        if (!$wasAlreadyPaid && $payment->repairRequest?->customer) {
            try {
                $reqForCopy = $payment->repairRequest;
                $isPurePart = OrderWorkflowResolver::isPureSparePart($reqForCopy);
                $protectionHoldMsg = $isPurePart
                    ? ($reqForCopy->hasReturnCourierLeg()
                        ? 'until your spare parts are delivered.'
                        : 'until you collect your spare parts at the store.')
                    : 'until your repair is complete.';

                $notifier->notifyUser(
                    user: $reqForCopy->customer,
                    eventType: 'PAYMENT_CONFIRMED',
                    title: "Payment Confirmed ({$invoice->invoice_number})",
                    message: "Your payment of BDT " . number_format((float) $payment->amount, 2) . " ({$payment->transaction_reference}) is held safely by Meramot {$protectionHoldMsg}",
                    actionUrl: "/invoices/{$invoice->id}",
                    repairRequestId: $payment->repair_request_id,
                    severity: 'success',
                    sendEmail: true,
                    sendSms: true
                );
            } catch (\Throwable $e) {
                // Non-blocking notification dispatch
            }
        }

        return $invoice;
    }

    protected function authorizeInvoiceViewer(Request $request, Invoice $invoice): void
    {
        $user = $request->user();
        if (!$user) {
            abort(403, 'Please sign in to view this official invoice.');
        }

        if ($user->role === 'admin') {
            return;
        }

        $customerId = (int) ($invoice->repairRequest?->customer_id ?? 0);
        if ($customerId > 0 && (int) $user->id === $customerId) {
            return;
        }

        $vendorUserId = (int) (
            $invoice->shop?->vendorProfile?->user_id
            ?? $invoice->repairJob?->shop?->vendorProfile?->user_id
            ?? $invoice->repairRequest?->requestedShop?->vendorProfile?->user_id
            ?? 0
        );

        if ($vendorUserId > 0 && (int) $user->id === $vendorUserId) {
            return;
        }

        abort(403, 'You do not have permission to access this invoice.');
    }
}
