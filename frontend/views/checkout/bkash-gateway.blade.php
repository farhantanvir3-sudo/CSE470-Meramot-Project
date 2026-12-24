<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#E2136E">
    <title>bKash Checkout — {{ $merchantLabel }}</title>
    <link rel="icon" type="image/svg+xml" href="/favicon.svg?v=2">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap">
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.x.x/dist/cdn.min.js"></script>
    <style>
        :root {
            --bkash-pink: #E2136E;
            --bkash-pink-dark: #c50f60;
            --bkash-bg: #f4f5f7;
            --bkash-border: #e5e7eb;
            --bkash-muted: #6b7280;
            --bkash-ink: #1f2937;
            --bkash-disabled: #d8dadd;
        }
        *, *::before, *::after {
            box-sizing: border-box;
        }
        [x-cloak] { display: none !important; }
        body {
            margin: 0;
            min-height: 100svh;
            background: var(--bkash-bg);
            color: var(--bkash-ink);
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 16px;
            -webkit-font-smoothing: antialiased;
        }
        .bk-shell {
            width: 100%;
            max-width: 440px;
            background: #ffffff;
            border-radius: 4px;
            overflow: hidden;
            box-shadow: 0 18px 45px rgba(17, 24, 39, 0.14), 0 2px 8px rgba(17, 24, 39, 0.06);
        }
        .bk-header {
            background: #ffffff;
            padding: 18px 20px 14px;
            text-align: center;
            border-bottom: 1px solid #f1f3f5;
        }
        .bk-header img {
            height: 44px;
            width: auto;
            display: block;
            margin: 0 auto;
        }
        .bk-merchant {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 14px 20px;
            background: #ffffff;
            border-top: 3px solid var(--bkash-pink);
            border-bottom: 1px solid #f1f3f5;
        }
        .bk-merchant-left {
            display: flex;
            align-items: center;
            gap: 12px;
            min-width: 0;
        }
        .bk-merchant-icon {
            width: 42px;
            height: 42px;
            border-radius: 9999px;
            border: 1px solid var(--bkash-border);
            background: #ffffff;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            overflow: hidden;
            padding: 6px;
        }
        .bk-merchant-icon img {
            width: 100%;
            height: 100%;
            object-fit: contain;
        }
        .bk-merchant-name {
            margin: 0;
            font-size: 14px;
            font-weight: 700;
            color: #111827;
            letter-spacing: 0.01em;
            line-height: 1.3;
        }
        .bk-merchant-inv {
            margin: 2px 0 0;
            font-size: 11.5px;
            color: var(--bkash-muted);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            max-width: 220px;
        }
        .bk-amount {
            font-size: 20px;
            font-weight: 700;
            color: #111827;
            white-space: nowrap;
            font-variant-numeric: tabular-nums;
        }
        .bk-body {
            background: var(--bkash-pink);
            min-height: 256px;
            padding: 36px 28px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            text-align: center;
            color: #ffffff;
            position: relative;
        }
        .bk-body-title {
            margin: 0 0 18px;
            font-size: 15px;
            font-weight: 500;
            line-height: 1.45;
            color: #ffffff;
        }
        .bk-input {
            width: 100%;
            max-width: 310px;
            height: 46px;
            background: #ffffff;
            color: #1f2937;
            border: 0;
            border-radius: 3px;
            padding: 0 14px;
            font-size: 16px;
            font-weight: 500;
            text-align: center;
            outline: none;
            box-shadow: 0 2px 6px rgba(0, 0, 0, 0.14);
            transition: box-shadow 0.15s ease;
        }
        .bk-input::placeholder {
            color: #9ca3af;
            font-weight: 400;
            letter-spacing: normal;
        }
        .bk-input:focus {
            box-shadow: 0 0 0 3px rgba(255, 255, 255, 0.35), 0 4px 12px rgba(0, 0, 0, 0.16);
        }
        .bk-input-otp {
            letter-spacing: 0.25em;
            font-variant-numeric: tabular-nums;
        }
        .bk-input-pin {
            letter-spacing: 0.32em;
            font-variant-numeric: tabular-nums;
        }
        .bk-helper {
            margin: 14px 0 0;
            font-size: 12.5px;
            color: rgba(255, 255, 255, 0.94);
            line-height: 1.45;
        }
        .bk-helper a,
        .bk-helper button.bk-link-btn {
            color: #ffffff;
            text-decoration: underline;
            text-underline-offset: 2px;
            font-weight: 600;
            background: none;
            border: 0;
            padding: 0;
            font-size: inherit;
            cursor: pointer;
        }
        .bk-helper button.bk-link-btn:disabled {
            opacity: 0.65;
            cursor: not-allowed;
        }
        .bk-error-pill {
            margin-top: 14px;
            width: 100%;
            max-width: 320px;
            background: rgba(255, 255, 255, 0.18);
            border: 1px solid rgba(255, 255, 255, 0.45);
            border-radius: 4px;
            padding: 8px 12px;
            font-size: 12.5px;
            font-weight: 500;
            color: #ffffff;
            line-height: 1.4;
        }
        .bk-demo-otp-pill {
            margin-top: 12px;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: rgba(255, 255, 255, 0.95);
            color: var(--bkash-pink-dark);
            border-radius: 9999px;
            padding: 5px 12px;
            font-size: 11.5px;
            font-weight: 600;
            box-shadow: 0 2px 6px rgba(0, 0, 0, 0.12);
        }
        .bk-demo-otp-pill code {
            font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
            font-size: 12.5px;
            letter-spacing: 0.12em;
            font-weight: 700;
        }
        .bk-result-circle {
            width: 68px;
            height: 68px;
            border-radius: 9999px;
            background: #ffffff;
            color: var(--bkash-pink);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 38px;
            font-weight: 700;
            line-height: 1;
            margin-bottom: 18px;
            box-shadow: 0 8px 20px rgba(0, 0, 0, 0.16);
        }
        .bk-result-circle.is-success {
            color: #16a34a;
        }
        .bk-result-heading {
            margin: 0 0 8px;
            font-size: 21px;
            font-weight: 700;
            color: #ffffff;
        }
        .bk-result-msg {
            margin: 0 0 18px;
            font-size: 13.5px;
            font-weight: 500;
            color: rgba(255, 255, 255, 0.95);
            max-width: 320px;
            line-height: 1.45;
        }
        .bk-result-redirect {
            margin: 0;
            font-size: 13px;
            color: rgba(255, 255, 255, 0.92);
        }
        .bk-result-redirect a {
            color: #ffffff;
            font-weight: 600;
            text-decoration: underline;
            text-underline-offset: 2px;
        }
        .bk-lower {
            background: #ffffff;
            padding: 16px 20px 12px;
        }
        .bk-shield-row {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 10px 12px;
            margin-bottom: 14px;
            border-radius: 4px;
            border: 1px solid #d1fae5;
            background: #f0fdf4;
            color: #166534;
            font-size: 12.5px;
            font-weight: 600;
        }
        .bk-scenario-box {
            border: 1px solid #e5e7eb;
            border-radius: 6px;
            padding: 12px;
            margin-bottom: 14px;
            background: #fafafa;
        }
        .bk-scenario-heading {
            margin: 0 0 8px;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: #4b5563;
        }
        .bk-scenario-option {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            padding: 8px 10px;
            border-radius: 5px;
            border: 1px solid transparent;
            cursor: pointer;
            transition: background 0.15s ease, border-color 0.15s ease;
        }
        .bk-scenario-option + .bk-scenario-option {
            margin-top: 4px;
        }
        .bk-scenario-option:hover {
            background: #f3f4f6;
        }
        .bk-scenario-option.is-active {
            background: #fdf2f8;
            border-color: #f9a8d4;
        }
        .bk-scenario-option input[type="radio"] {
            position: absolute;
            opacity: 0;
            pointer-events: none;
        }
        .bk-tick-circle {
            width: 18px;
            height: 18px;
            border-radius: 9999px;
            border: 1.5px solid #9ca3af;
            background: #ffffff;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            margin-top: 1px;
            transition: all 0.15s ease;
        }
        .bk-scenario-option.is-active .bk-tick-circle {
            background: var(--bkash-pink);
            border-color: var(--bkash-pink);
            color: #ffffff;
        }
        .bk-scenario-label {
            display: block;
            font-size: 12.5px;
            font-weight: 600;
            color: #111827;
            line-height: 1.3;
        }
        .bk-scenario-sub {
            display: block;
            font-size: 11px;
            color: #6b7280;
            margin-top: 1px;
            line-height: 1.3;
        }
        .bk-actions {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 10px;
        }
        .bk-btn {
            height: 46px;
            border: 0;
            border-radius: 3px;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            transition: background 0.15s ease, color 0.15s ease, opacity 0.15s ease;
            text-decoration: none;
            width: 100%;
        }
        .bk-btn-cancel {
            background: #e5e7eb;
            color: #374151;
        }
        .bk-btn-cancel:hover:not(:disabled) {
            background: #d1d5db;
        }
        .bk-btn-confirm {
            background: var(--bkash-pink);
            color: #ffffff;
        }
        .bk-btn-confirm:hover:not(:disabled) {
            background: var(--bkash-pink-dark);
        }
        .bk-btn-confirm:disabled {
            background: var(--bkash-disabled);
            color: #6b7280;
            cursor: not-allowed;
        }
        .bk-spinner {
            width: 16px;
            height: 16px;
            border-radius: 9999px;
            border: 2px solid rgba(255, 255, 255, 0.45);
            border-top-color: #ffffff;
            animation: bk-spin 0.7s linear infinite;
        }
        @keyframes bk-spin {
            to { transform: rotate(360deg); }
        }
        .bk-footer {
            background: #ffffff;
            padding: 12px 20px 18px;
            text-align: center;
            border-top: 1px solid #f3f4f6;
        }
        .bk-helpline {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            font-size: 14px;
            font-weight: 700;
            color: var(--bkash-pink);
            margin-bottom: 4px;
        }
        .bk-phone-circle {
            width: 24px;
            height: 24px;
            border-radius: 9999px;
            background: var(--bkash-pink);
            color: #ffffff;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }
        .bk-copy {
            margin: 0;
            font-size: 11px;
            color: #6b7280;
        }
        @media (max-width: 420px) {
            body { padding: 10px; }
            .bk-body { padding: 30px 20px; min-height: 240px; }
            .bk-merchant { padding: 12px 14px; }
            .bk-lower { padding: 14px 14px 10px; }
            .bk-merchant-inv { max-width: 155px; }
        }
    </style>
</head>
<body>
    <main class="bk-shell"
          x-data="bkashGateway({
              sendOtpUrl: @js(route('payment.bkash.send-otp', $payment->transaction_reference)),
              verifyOtpUrl: @js(route('payment.bkash.verify-otp', $payment->transaction_reference)),
              executeUrl: @js(route('payment.bkash.execute', $payment->transaction_reference)),
              returnUrl: @js($returnUrl),
              csrfToken: @js(csrf_token()),
          })">

        <!-- White Top Header -->
        <header class="bk-header">
            <img src="/images/bkash-logo.svg" alt="bKash">
        </header>

        <!-- Merchant Info Bar (hidden on result screen) -->
        <section class="bk-merchant" x-show="step !== 'result'">
            <div class="bk-merchant-left">
                <div class="bk-merchant-icon">
                    <img src="/images/meramot.svg" alt="Meramot">
                </div>
                <div style="min-width:0;">
                    <p class="bk-merchant-name">{{ $merchantLabel }}</p>
                    <p class="bk-merchant-inv">Inv No: {{ $invoiceNumber }}</p>
                </div>
            </div>
            <div class="bk-amount">৳{{ number_format((float) $payment->amount, 0) }}</div>
        </section>

        <!-- Signature bKash Magenta Body -->
        <section class="bk-body">
            <!-- Step 1: Account Number -->
            <template x-if="step === 'phone'">
                <div style="width:100%;display:flex;flex-direction:column;align-items:center;">
                    <h1 class="bk-body-title">Your bKash Account Number</h1>
                    <input type="tel"
                           class="bk-input"
                           placeholder="e.g 01XXXXXXXXX"
                           inputmode="numeric"
                           maxlength="11"
                           autocomplete="tel-national"
                           x-model="phone"
                           @input="phone = phone.replace(/\D/g, '').slice(0, 11); errorMessage = ''"
                           @keydown.enter.prevent="submitCurrentStep()">
                    <p class="bk-helper">
                        Confirm and proceed, <a href="/terms" target="_blank" rel="noopener">terms &amp; conditions</a>
                    </p>
                    <div class="bk-error-pill" x-show="errorMessage" x-text="errorMessage" role="alert"></div>
                </div>
            </template>

            <!-- Step 2: OTP Verification -->
            <template x-if="step === 'otp'">
                <div style="width:100%;display:flex;flex-direction:column;align-items:center;">
                    <h1 class="bk-body-title">
                        Enter Verification Code Sent To<br>
                        <strong x-text="maskedPhone"></strong>
                    </h1>
                    <input type="text"
                           class="bk-input bk-input-otp"
                           placeholder="Enter 6 digit code"
                           inputmode="numeric"
                           maxlength="6"
                           autocomplete="one-time-code"
                           x-model="otp"
                           @input="otp = otp.replace(/\D/g, '').slice(0, 6); errorMessage = ''"
                           @keydown.enter.prevent="submitCurrentStep()">
                    <p class="bk-helper">
                        <template x-if="resendSec > 0">
                            <span>Resend Code in <strong x-text="resendSec"></strong>s</span>
                        </template>
                        <template x-if="resendSec === 0">
                            <button type="button"
                                    class="bk-link-btn"
                                    :disabled="loading"
                                    @click="sendOtp(true)">Resend Code</button>
                        </template>
                    </p>
                    <div class="bk-error-pill" x-show="errorMessage" role="alert">
                        <span x-text="errorMessage"></span>
                        <template x-if="attemptsRemaining !== null">
                            <span x-text="' (' + attemptsRemaining + ' attempt' + (attemptsRemaining === 1 ? '' : 's') + ' left)'"></span>
                        </template>
                    </div>
                </div>
            </template>

            <!-- Step 3: PIN -->
            <template x-if="step === 'pin'">
                <div style="width:100%;display:flex;flex-direction:column;align-items:center;">
                    <h1 class="bk-body-title">
                        Enter PIN Of Your bKash Account Number<br>
                        (<span x-text="maskedPhone"></span>)
                    </h1>
                    <input type="password"
                           class="bk-input bk-input-pin"
                           placeholder="Enter PIN"
                           inputmode="numeric"
                           maxlength="5"
                           autocomplete="off"
                           x-model="pin"
                           @input="pin = pin.replace(/\D/g, '').slice(0, 5); errorMessage = ''"
                           @keydown.enter.prevent="submitCurrentStep()">
                    <div class="bk-error-pill" x-show="errorMessage" role="alert">
                        <span x-text="errorMessage"></span>
                        <template x-if="attemptsRemaining !== null">
                            <span x-text="' (' + attemptsRemaining + ' attempt' + (attemptsRemaining === 1 ? '' : 's') + ' left)'"></span>
                        </template>
                    </div>
                </div>
            </template>

            <!-- Step 4: Result Screen -->
            <template x-if="step === 'result'">
                <div style="width:100%;display:flex;flex-direction:column;align-items:center;">
                    <div class="bk-result-circle" :class="resultSuccess ? 'is-success' : ''">
                        <span x-text="resultSuccess ? '✓' : '×'"></span>
                    </div>
                    <h1 class="bk-result-heading" x-text="resultTitle"></h1>
                    <p class="bk-result-msg" x-text="resultMessage"></p>
                    <p class="bk-result-redirect">
                        Redirecting to <a :href="resultRedirectUrl">Merchant Website</a> in <strong x-text="redirectSec"></strong>s
                    </p>
                </div>
            </template>
        </section>

        <!-- White Lower Action Panel (hidden on result screen) -->
        <section class="bk-lower" x-show="step !== 'result'">
            <!-- Security Verification Row on Phone Step -->
            <div class="bk-shield-row" x-show="step === 'phone'">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path>
                    <path d="m9 12 2 2 4-4"></path>
                </svg>
                <span>Gateway Security Verified</span>
            </div>

            <!-- Demo Scenario Selector on PIN Step -->
            <div class="bk-scenario-box" x-show="step === 'pin'" x-cloak>
                <p class="bk-scenario-heading">Demo Scenario (Tick One)</p>

                <label class="bk-scenario-option" :class="demoScenario === 'success' ? 'is-active' : ''">
                    <input type="radio" name="demo_scenario" value="success" x-model="demoScenario">
                    <span class="bk-tick-circle" aria-hidden="true">
                        <svg x-show="demoScenario === 'success'" width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.2" stroke-linecap="round" stroke-linejoin="round">
                            <polyline points="20 6 9 17 4 12"></polyline>
                        </svg>
                    </span>
                    <span>
                        <span class="bk-scenario-label">Payment Success</span>
                        <span class="bk-scenario-sub">Saves transaction &amp; updates ledger</span>
                    </span>
                </label>

                <label class="bk-scenario-option" :class="demoScenario === 'insufficient_balance' ? 'is-active' : ''">
                    <input type="radio" name="demo_scenario" value="insufficient_balance" x-model="demoScenario">
                    <span class="bk-tick-circle" aria-hidden="true">
                        <svg x-show="demoScenario === 'insufficient_balance'" width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.2" stroke-linecap="round" stroke-linejoin="round">
                            <polyline points="20 6 9 17 4 12"></polyline>
                        </svg>
                    </span>
                    <span>
                        <span class="bk-scenario-label">Payment Failed (Insufficient Balance)</span>
                        <span class="bk-scenario-sub">Simulates low balance — Code 2023</span>
                    </span>
                </label>

                <label class="bk-scenario-option" :class="demoScenario === 'wrong_pin' ? 'is-active' : ''">
                    <input type="radio" name="demo_scenario" value="wrong_pin" x-model="demoScenario">
                    <span class="bk-tick-circle" aria-hidden="true">
                        <svg x-show="demoScenario === 'wrong_pin'" width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3.2" stroke-linecap="round" stroke-linejoin="round">
                            <polyline points="20 6 9 17 4 12"></polyline>
                        </svg>
                    </span>
                    <span>
                        <span class="bk-scenario-label">Wrong bKash PIN</span>
                        <span class="bk-scenario-sub">Simulates incorrect PIN (locks after 3 tries — Code 2015)</span>
                    </span>
                </label>
            </div>

            <!-- Equal-Width Cancel / Confirm Controls -->
            <div class="bk-actions">
                <form method="POST" action="{{ $cancelUrl }}" style="margin:0;">
                    @csrf
                    <button type="submit" class="bk-btn bk-btn-cancel" :disabled="loading">Cancel</button>
                </form>
                <button type="button"
                        class="bk-btn bk-btn-confirm"
                        :disabled="!canConfirm() || loading"
                        @click="submitCurrentStep()">
                    <span class="bk-spinner" x-show="loading" aria-hidden="true"></span>
                    <span x-text="loading ? 'Processing...' : 'Confirm'"></span>
                </button>
            </div>
        </section>

        <!-- White Footer -->
        <footer class="bk-footer">
            <div class="bk-helpline">
                <span class="bk-phone-circle" aria-hidden="true">
                    <svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor">
                        <path d="M6.62 10.79a15.05 15.05 0 0 0 6.59 6.59l2.2-2.2a1 1 0 0 1 1.01-.24c1.12.37 2.33.57 3.58.57a1 1 0 0 1 1 1V20a1 1 0 0 1-1 1A17 17 0 0 1 3 4a1 1 0 0 1 1-1h3.5a1 1 0 0 1 1 1c0 1.25.2 2.45.57 3.57a1 1 0 0 1-.25 1.02l-2.2 2.2z"/>
                    </svg>
                </span>
                <span>16247</span>
            </div>
            <p class="bk-copy">&copy; 2026 bKash, All Rights Reserved</p>
        </footer>
    </main>

    <script>
        function bkashGateway(config) {
            return {
                step: 'phone',
                phone: '',
                maskedPhone: '',
                otp: '',
                pin: '',
                demoScenario: 'success',
                loading: false,
                errorMessage: '',
                attemptsRemaining: null,
                resendSec: 0,
                resendTimer: null,
                resultSuccess: false,
                resultTitle: '',
                resultMessage: '',
                resultRedirectUrl: config.returnUrl,
                redirectSec: 4,
                redirectTimer: null,

                canConfirm() {
                    if (this.step === 'phone') {
                        return /^01[3-9]\d{8}$/.test(this.phone);
                    }
                    if (this.step === 'otp') {
                        return /^\d{6}$/.test(this.otp);
                    }
                    if (this.step === 'pin') {
                        return /^\d{4,5}$/.test(this.pin);
                    }
                    return false;
                },

                submitCurrentStep() {
                    if (!this.canConfirm() || this.loading) return;
                    if (this.step === 'phone') {
                        this.sendOtp(false);
                    } else if (this.step === 'otp') {
                        this.verifyOtp();
                    } else if (this.step === 'pin') {
                        this.executePin();
                    }
                },

                startResendCountdown(seconds) {
                    if (this.resendTimer) clearInterval(this.resendTimer);
                    this.resendSec = Number(seconds || 30);
                    this.resendTimer = setInterval(() => {
                        if (this.resendSec > 0) {
                            this.resendSec--;
                        } else {
                            clearInterval(this.resendTimer);
                            this.resendTimer = null;
                        }
                    }, 1000);
                },

                showResult(success, title, message, redirectUrl) {
                    if (this.resendTimer) clearInterval(this.resendTimer);
                    this.resultSuccess = !!success;
                    this.resultTitle = title;
                    this.resultMessage = message;
                    this.resultRedirectUrl = redirectUrl || config.returnUrl;
                    this.step = 'result';
                    this.redirectSec = 4;

                    if (this.redirectTimer) clearInterval(this.redirectTimer);
                    this.redirectTimer = setInterval(() => {
                        if (this.redirectSec > 1) {
                            this.redirectSec--;
                        } else {
                            clearInterval(this.redirectTimer);
                            window.location.href = this.resultRedirectUrl;
                        }
                    }, 1000);
                },

                async postJson(url, payload) {
                    const res = await fetch(url, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': config.csrfToken,
                        },
                        body: JSON.stringify(payload),
                    });
                    const data = await res.json().catch(() => ({}));
                    return { ok: res.ok, status: res.status, data };
                },

                async sendOtp(isResend) {
                    this.loading = true;
                    this.errorMessage = '';
                    this.attemptsRemaining = null;
                    try {
                        const { ok, data } = await this.postJson(config.sendOtpUrl, {
                            phone: this.phone,
                        });
                        if (!ok || !data.ok) {
                            if (data.redirect_url) {
                                this.showResult(false, 'Payment Unavailable', data.statusMessage || 'Unable to continue.', data.redirect_url);
                                return;
                            }
                            if (typeof data.resend_in === 'number') {
                                this.startResendCountdown(data.resend_in);
                            }
                            this.errorMessage = data.statusMessage || 'Could not send verification code. Please try again.';
                            return;
                        }
                        this.maskedPhone = data.masked_phone || this.phone;
                        this.otp = '';
                        this.step = 'otp';
                        this.startResendCountdown(data.resend_in || 30);
                        if (isResend) {
                            this.errorMessage = '';
                        }
                    } catch (e) {
                        this.errorMessage = 'Network error while sending OTP. Please try again.';
                    } finally {
                        this.loading = false;
                    }
                },

                async verifyOtp() {
                    this.loading = true;
                    this.errorMessage = '';
                    try {
                        const { ok, data } = await this.postJson(config.verifyOtpUrl, {
                            otp: this.otp,
                        });
                        if (!ok || !data.ok) {
                            if (data.locked) {
                                this.showResult(
                                    false,
                                    data.title || 'Payment Failed',
                                    data.statusMessage || 'Verification failed.',
                                    data.redirect_url || config.returnUrl
                                );
                                return;
                            }
                            this.attemptsRemaining = (typeof data.attempts_remaining === 'number')
                                ? data.attempts_remaining
                                : null;
                            this.errorMessage = data.statusMessage || 'Invalid verification code.';
                            return;
                        }
                        if (this.resendTimer) clearInterval(this.resendTimer);
                        this.maskedPhone = data.masked_phone || this.maskedPhone;
                        this.attemptsRemaining = null;
                        this.pin = '';
                        this.step = 'pin';
                    } catch (e) {
                        this.errorMessage = 'Network error while verifying OTP. Please try again.';
                    } finally {
                        this.loading = false;
                    }
                },

                async executePin() {
                    this.loading = true;
                    this.errorMessage = '';
                    this.attemptsRemaining = null;
                    try {
                        const { data } = await this.postJson(config.executeUrl, {
                            pin: this.pin,
                            demo_scenario: this.demoScenario,
                        });
                        if (data.outcome === 'success' && data.ok) {
                            this.showResult(
                                true,
                                data.title || 'Payment Successful',
                                data.message || 'Payment completed successfully.',
                                data.redirect_url || config.returnUrl
                            );
                            return;
                        }
                        if (data.outcome === 'retry') {
                            this.pin = '';
                            this.attemptsRemaining = (typeof data.attempts_remaining === 'number')
                                ? data.attempts_remaining
                                : null;
                            this.errorMessage = data.statusMessage || 'Wrong PIN. Please try again.';
                            return;
                        }
                        if (data.outcome === 'failed' || data.locked || data.redirect_url) {
                            this.showResult(
                                false,
                                data.title || 'Payment Failed',
                                data.message || data.statusMessage || 'Transaction could not be completed.',
                                data.redirect_url || config.returnUrl
                            );
                            return;
                        }
                        this.errorMessage = data.statusMessage || 'Invalid PIN. Please enter a 4 or 5 digit PIN.';
                    } catch (e) {
                        this.errorMessage = 'Network error while processing payment. Please try again.';
                    } finally {
                        this.loading = false;
                    }
                },
            };
        }
    </script>
</body>
</html>
