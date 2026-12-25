{{--
=============================================================================
FEATURE R17: Bangladeshi SSLCommerz / MFS Escrow Sandbox Simulator
=============================================================================
Assigned Member: Md. Nawshad Zaman Khan [Student ID: 23301622]
Controller: PaymentGatewayController@showSandbox, handleSuccess, handleFail, handleCancel
=============================================================================
--}}
@extends('layouts.app')

@section('title', 'SSLCommerz Secure Payment | Meramot')

@section('content')
@php
    $req = $payment->repairRequest;
    $inv = $payment->invoice;
    $initialTab = in_array($activeChannel ?? 'BKASH', ['BKASH', 'NAGAD', 'ROCKET', 'CARD'], true)
        ? $activeChannel
        : 'BKASH';
@endphp

<div class="mx-auto max-w-2xl px-4 py-6 sm:py-8 md:px-6 space-y-4"
     x-data="{
        tab: '{{ $initialTab }}',
        walletNumber: '01700000000',
        cardNumber: '4321 8899 0011 4242',
        otpCode: '123456',
        pinCode: '12121'
     }">

    <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-[var(--muted-foreground)]">
        <div class="flex items-center gap-2 min-w-0">
            <a href="/" class="hover:underline">Home</a>
            <span>›</span>
            <a href="{{ route('requests.track', $payment->repair_request_id) }}" class="hover:underline">Order #{{ $payment->repair_request_id }}</a>
            <span>›</span>
            <span class="text-[var(--foreground)] font-semibold">SSLCommerz Sandbox</span>
        </div>
        <a href="{{ route('requests.track', $payment->repair_request_id) }}" class="meramot-btn-secondary !px-3.5 !py-1.5 text-[11px] font-semibold shrink-0">
            <i class="fa-solid fa-arrow-left text-[10px]"></i> Back to Order Tracker
        </a>
    </div>

    <div class="meramot-panel border-2 border-[var(--accent-dark)]/25 shadow-xl overflow-hidden">
        <!-- Gateway Top Bar -->
        <div class="bg-[var(--accent-dark)] text-[var(--accent-foreground)] px-5 sm:px-6 py-5 flex flex-wrap items-center justify-between gap-4">
            <div class="flex items-center gap-3 min-w-0">
                <div class="h-11 w-11 rounded-lg bg-white/15 dark:bg-black/15 flex items-center justify-center shrink-0">
                    <i class="fa-solid fa-shield-halved text-lg"></i>
                </div>
                <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-2">
                        <h1 class="text-base font-bold tracking-tight">SSLCommerz × Meramot Secure Pay</h1>
                        <span class="rounded bg-amber-300/95 px-2.5 py-0.5 text-[10px] font-bold uppercase text-amber-950">Sandbox Simulator</span>
                    </div>
                    <p class="text-[11px] opacity-80 font-mono mt-0.5 truncate">TXN: {{ $payment->transaction_reference }} • {{ $inv?->invoice_number ?? 'INV-PENDING' }}</p>
                </div>
            </div>
            <div class="text-right tabular-nums">
                <p class="text-[10px] uppercase tracking-wider opacity-75 font-bold">Amount to Pay</p>
                <p class="text-2xl font-bold">৳{{ number_format((float) $payment->amount, 2) }}</p>
            </div>
        </div>

        <!-- Channel Tabs -->
        <div class="grid grid-cols-2 sm:grid-cols-4 border-b border-[var(--border)] bg-[var(--mint-100)] text-xs font-semibold">
            <button type="button" data-console-plain @click="tab = 'BKASH'"
                    :class="tab === 'BKASH' ? 'bg-white dark:bg-[var(--card)] text-pink-700 dark:text-pink-300 border-b-2 border-pink-600 dark:border-pink-400' : 'text-[var(--muted-foreground)] hover:text-[var(--foreground)]'"
                    class="py-3.5 px-2 text-center transition">
                <i class="fa-solid fa-mobile-screen-button mr-1"></i> bKash
            </button>
            <button type="button" data-console-plain @click="tab = 'NAGAD'"
                    :class="tab === 'NAGAD' ? 'bg-white dark:bg-[var(--card)] text-orange-700 dark:text-orange-300 border-b-2 border-orange-600 dark:border-orange-400' : 'text-[var(--muted-foreground)] hover:text-[var(--foreground)]'"
                    class="py-3.5 px-2 text-center transition">
                <i class="fa-solid fa-wallet mr-1"></i> Nagad
            </button>
            <button type="button" data-console-plain @click="tab = 'ROCKET'"
                    :class="tab === 'ROCKET' ? 'bg-white dark:bg-[var(--card)] text-purple-700 dark:text-purple-300 border-b-2 border-purple-600 dark:border-purple-400' : 'text-[var(--muted-foreground)] hover:text-[var(--foreground)]'"
                    class="py-3.5 px-2 text-center transition">
                <i class="fa-solid fa-bolt mr-1"></i> Rocket
            </button>
            <button type="button" data-console-plain @click="tab = 'CARD'"
                    :class="tab === 'CARD' ? 'bg-white dark:bg-[var(--card)] text-sky-800 dark:text-sky-300 border-b-2 border-sky-700 dark:border-sky-400' : 'text-[var(--muted-foreground)] hover:text-[var(--foreground)]'"
                    class="py-3.5 px-2 text-center transition">
                <i class="fa-solid fa-credit-card mr-1"></i> Card
            </button>
        </div>

        <div class="p-5 sm:p-6 md:p-7 space-y-5">
            <!-- Order Context -->
            @php
                $isPurePartPayment = $req?->isPureSparePartOrder() ?? false;
            @endphp
            <div class="meramot-console-tile p-4 text-xs flex flex-wrap justify-between gap-3">
                <div class="min-w-0">
                    <p class="font-bold text-[var(--foreground)]">{{ $req?->title ?? ($isPurePartPayment ? 'Spare Parts Order' : 'Verified Electronics Repair') }}</p>
                    <p class="text-[var(--muted-foreground)] mt-0.5">
                        Customer: {{ $req?->customer?->name ?? 'Meramot Customer' }} • {{ $isPurePartPayment ? 'Store' : 'Workshop' }}: {{ $inv?->shop?->name ?? ($isPurePartPayment ? 'Spare Parts Store' : 'Assigned Partner Shop') }}
                    </p>
                </div>
                <span class="self-start rounded-full border border-[var(--border)] bg-[var(--mint-100)] px-3 py-1 text-[11px] font-bold text-[var(--accent-dark)] tabular-nums">
                    Order #{{ $payment->repair_request_id }}
                </span>
            </div>

            <!-- Interactive Sandbox Credentials Form -->
            <form method="POST" action="{{ route('payment.success') }}" class="space-y-4">
                @csrf
                <input type="hidden" name="tran_id" value="{{ $payment->transaction_reference }}">
                <input type="hidden" name="mode" value="sandbox_simulator">
                <input type="hidden" name="sandbox_sig" value="{{ $sandboxSigSuccess ?? \App\Http\Controllers\PaymentGatewayController::generateSandboxSignature($payment->transaction_reference, 'success') }}">
                <input type="hidden" name="channel" :value="tab">
                <input type="hidden" name="gateway_mode" value="meramot_sandbox_escrow">
                <input type="hidden" name="wallet_masked" :value="tab === 'CARD' ? '4321-****-****-4242' : walletNumber">

                <div x-show="tab !== 'CARD'" class="grid grid-cols-1 sm:grid-cols-3 gap-3 text-xs">
                    <div>
                        <label class="block font-bold text-[var(--foreground)] mb-1">
                            <span x-text="tab"></span> Account Number
                        </label>
                        <input type="text" x-model="walletNumber" required
                               class="meramot-input font-mono text-xs">
                    </div>
                    <div>
                        <label class="block font-bold text-[var(--foreground)] mb-1">Sandbox OTP</label>
                        <input type="text" x-model="otpCode" maxlength="6" required
                               class="meramot-input font-mono text-xs tracking-widest">
                    </div>
                    <div>
                        <label class="block font-bold text-[var(--foreground)] mb-1">Sandbox Wallet PIN</label>
                        <input type="password" x-model="pinCode" maxlength="6" required
                               class="meramot-input font-mono text-xs tracking-widest">
                    </div>
                </div>

                <div x-show="tab === 'CARD'" style="display: none;" class="grid grid-cols-1 sm:grid-cols-3 gap-3 text-xs">
                    <div class="sm:col-span-2">
                        <label class="block font-bold text-[var(--foreground)] mb-1">Sandbox Visa / Mastercard Number</label>
                        <input type="text" x-model="cardNumber"
                               class="meramot-input font-mono text-xs">
                    </div>
                    <div>
                        <label class="block font-bold text-[var(--foreground)] mb-1">3DS OTP</label>
                        <input type="text" x-model="otpCode" maxlength="6"
                               class="meramot-input font-mono text-xs tracking-widest">
                    </div>
                </div>

                <div class="rounded-[14px] bg-emerald-50 dark:bg-emerald-950/35 border border-emerald-200 dark:border-emerald-500/35 px-3.5 py-2.5 text-[11px] text-emerald-950 dark:text-emerald-200 flex items-center justify-between gap-2">
                    <span><i class="fa-solid fa-flask mr-1 text-emerald-700 dark:text-emerald-400"></i> <strong>Sandbox Test Mode:</strong> Pre-filled test wallet &amp; OTP <code class="font-mono font-bold">123456</code> simulate real SSLCommerz callback &amp; payment settlement.</span>
                </div>

                <button type="submit" class="meramot-btn-primary w-full min-h-[44px] py-3.5 px-6 text-xs font-bold tracking-wide flex items-center justify-center gap-2 tabular-nums">
                    <i class="fa-solid fa-circle-check"></i>
                    <span>Pay ৳{{ number_format((float) $payment->amount, 2) }}</span>
                </button>
            </form>

            <!-- Secondary Sandbox Outcome Controls (Decline / Cancel) -->
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5 pt-2 border-t border-[var(--border)]">
                <form method="POST" action="{{ route('payment.fail') }}">
                    @csrf
                    <input type="hidden" name="tran_id" value="{{ $payment->transaction_reference }}">
                    <input type="hidden" name="sandbox_sig" value="{{ $sandboxSigFail ?? \App\Http\Controllers\PaymentGatewayController::generateSandboxSignature($payment->transaction_reference, 'fail') }}">
                    <input type="hidden" name="error_reason" value="Simulated issuer decline / insufficient wallet balance">
                    <button type="submit" class="meramot-btn-secondary w-full min-h-[42px] !border-red-300 dark:!border-rose-500/40 !bg-red-50 dark:!bg-rose-950/35 hover:!bg-red-100 dark:hover:!bg-rose-950/55 !text-red-800 dark:!text-rose-200 py-2.5 px-4 text-xs font-bold">
                        <i class="fa-solid fa-ban mr-1"></i> Simulate Declined Payment
                    </button>
                </form>

                <form method="POST" action="{{ route('payment.cancel') }}">
                    @csrf
                    <input type="hidden" name="tran_id" value="{{ $payment->transaction_reference }}">
                    <input type="hidden" name="sandbox_sig" value="{{ $sandboxSigCancel ?? \App\Http\Controllers\PaymentGatewayController::generateSandboxSignature($payment->transaction_reference, 'cancel') }}">
                    <button type="submit" class="meramot-btn-secondary w-full min-h-[42px] py-2.5 px-4 text-xs font-bold">
                        <i class="fa-solid fa-arrow-rotate-left mr-1"></i> Cancel &amp; Return to Checkout
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection
