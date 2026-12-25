@extends('layouts.app')

@section('title', 'Alert & SMS Settings | Meramot')

@section('content')
@php
    $vp = $vendorProfile ?? null;
    $gw = $gatewayStatus ?? ['simulated' => true, 'balance' => 'Sandbox Mode', 'sender_id' => '8809648908088', 'note' => ''];
    $smsProActive = (bool) ($isSmsProActive ?? ($vp?->hasActiveSmsLeadSubscription() ?? false));
    $pendingSub = $pendingSubscription ?? null;
    $latestSub = $latestSubscription ?? null;
    $bkashNo = $merchantBkash ?? '01903514278';
    $planFee = (float) ($monthlyPrice ?? 499);
@endphp

<div class="mx-auto max-w-4xl px-3 py-5 sm:px-4 sm:py-6 md:px-6 space-y-5 sm:space-y-6">
    <!-- Top Header -->
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="min-w-0">
            <h1 class="text-xl sm:text-2xl font-bold tracking-tight text-[var(--foreground)] leading-tight">Alert &amp; SMS Settings</h1>
            <p class="text-xs text-[var(--muted-foreground)] mt-1">Configure BulkSMS BD, email, and in-app notifications for workshop leads, bids, and payouts.</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <a href="/vendor/dashboard?tab=payouts" class="meramot-btn-secondary min-h-[40px] sm:min-h-0">
                <i class="fa-solid fa-money-bill-transfer"></i> Earnings &amp; Payouts
            </a>
            <a href="/notifications" class="meramot-btn-secondary min-h-[40px] sm:min-h-0">
                <i class="fa-solid fa-bell"></i> Notifications
            </a>
            <a href="/vendor/dashboard" class="meramot-btn-primary min-h-[40px] sm:min-h-0">
                &larr; Back to Dashboard
            </a>
        </div>
    </div>

    @if(session('success'))
        <div class="rounded-xl border border-emerald-400 dark:border-emerald-700/60 bg-emerald-50 dark:bg-emerald-950/40 p-4 text-xs font-bold text-emerald-950 dark:text-emerald-200 flex items-center gap-3">
            <i class="fa-solid fa-circle-check text-emerald-700 dark:text-emerald-400 text-base shrink-0"></i>
            <span>{{ session('success') }}</span>
        </div>
    @endif

    @if(session('error') || $errors->any())
        <div class="rounded-xl border border-rose-300 dark:border-rose-800/60 bg-rose-50 dark:bg-rose-950/40 p-4 text-xs font-bold text-rose-900 dark:text-rose-200">
            {{ session('error') ?? $errors->first() }}
        </div>
    @endif

    <!-- BulkSMS BD Gateway Status Banner -->
    <div class="meramot-console-tile p-4 sm:p-5 flex flex-wrap items-center justify-between gap-4 text-xs">
        <div class="flex items-start gap-3 min-w-0">
            <div class="h-11 w-11 rounded-xl bg-[var(--accent-dark)] text-[var(--accent-foreground)] flex items-center justify-center shrink-0">
                <i class="fa-solid fa-tower-broadcast text-base"></i>
            </div>
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="font-bold text-sm text-[var(--foreground)]">BulkSMS BD Telecom Gateway</span>
                    <span class="rounded-full px-2.5 py-0.5 text-[10px] font-semibold {{ !empty($gw['simulated']) ? 'bg-amber-100 dark:bg-amber-950/50 text-amber-950 dark:text-amber-200 border border-amber-300 dark:border-amber-700/60' : 'bg-emerald-100 dark:bg-emerald-950/50 text-emerald-950 dark:text-emerald-200 border border-emerald-300 dark:border-emerald-700/60' }}">
                        {{ $gw['balance'] ?? 'Active' }}
                    </span>
                </div>
                <p class="text-[var(--muted-foreground)] mt-0.5 break-words">
                    Sender ID: <span class="font-mono font-bold text-[var(--foreground)] tabular-nums">{{ $gw['sender_id'] ?? '8809648908088' }}</span>
                    @if(!empty($gw['note'])) • {{ $gw['note'] }} @endif
                </p>
            </div>
        </div>

        <form method="POST" action="{{ route('vendor.alert-settings.test') }}" class="w-full sm:w-auto">
            @csrf
            <button type="submit" class="meramot-btn-secondary w-full sm:w-auto min-h-[40px] sm:min-h-0 border-[var(--accent-dark)] text-[var(--accent-dark)]">
                <i class="fa-solid fa-paper-plane"></i> Send Test Alert
            </button>
        </form>
    </div>

    <!-- SMS Lead Pro Subscription Banner / bKash Payment Card -->
    <div class="meramot-console-tile p-4 sm:p-5 text-xs space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="space-y-0.5">
                <div class="flex flex-wrap items-center gap-2">
                    <h2 class="text-sm sm:text-base font-bold text-[var(--foreground)]">SMS Repair Lead Alerts Subscription</h2>
                    @if($smsProActive)
                        <span class="rounded-full px-2.5 py-0.5 text-[10px] font-bold bg-emerald-100 dark:bg-emerald-950/50 text-emerald-900 dark:text-emerald-200 border border-emerald-300 dark:border-emerald-700/60 tabular-nums">
                            Pro Active until {{ \App\Support\BdTime::format($vp->sms_lead_subscription_expires_at, 'M d, Y') }}
                        </span>
                    @elseif($pendingSub)
                        <span class="rounded-full px-2.5 py-0.5 text-[10px] font-bold bg-amber-100 dark:bg-amber-950/50 text-amber-900 dark:text-amber-200 border border-amber-300 dark:border-amber-700/60">
                            Pending Admin Verification
                        </span>
                    @else
                        <span class="rounded-full px-2.5 py-0.5 text-[10px] font-bold bg-[var(--mint-100)] text-[var(--foreground)] border border-[var(--border)]">
                            Free Plan (Email &amp; In-App Only)
                        </span>
                    @endif
                </div>
                <p class="text-[var(--muted-foreground)] tabular-nums">
                    Email &amp; In-App lead notifications are free. SMS alerts for matching repair requests require the Monthly SMS Pro plan (৳{{ number_format($planFee, 0) }}/30 days).
                </p>
            </div>
        </div>

        @if(!$smsProActive)
            @if($pendingSub)
                <div class="rounded-xl border border-amber-300 dark:border-amber-700/60 bg-amber-50 dark:bg-amber-950/35 p-4 text-amber-950 dark:text-amber-200 flex flex-wrap items-center justify-between gap-3">
                    <div class="space-y-0.5">
                        <p class="font-bold">Payment submitted for review</p>
                        <p class="text-[11px] tabular-nums">
                            bKash Sender: <span class="font-mono font-bold">{{ $pendingSub->sender_phone }}</span> •
                            TrxID: <span class="font-mono font-bold">{{ $pendingSub->transaction_id }}</span> •
                            Amount: ৳{{ number_format((float) $pendingSub->amount_bdt, 0) }}
                        </p>
                    </div>
                    <span class="text-[11px] font-semibold">Submitted {{ optional($pendingSub->created_at)->diffForHumans() }}</span>
                </div>
            @else
                @if($latestSub && $latestSub->status === 'REJECTED')
                    <div class="rounded-xl border border-rose-300 dark:border-rose-800/60 bg-rose-50 dark:bg-rose-950/35 p-3.5 text-rose-900 dark:text-rose-200 text-[11px]">
                        <strong>Previous submission declined ({{ $latestSub->transaction_id }}):</strong>
                        {{ $latestSub->admin_note ?: 'Could not verify transaction ID.' }}
                    </div>
                @endif

                <!-- bKash Tokenized Checkout Gateway -->
                <div class="rounded-xl border p-4 flex flex-wrap items-center justify-between gap-4" style="border-color: rgba(226, 19, 110, 0.35); background-color: rgba(226, 19, 110, 0.06);">
                    <div class="flex items-center gap-3 min-w-0">
                        <span data-keep-light class="inline-flex items-center justify-center rounded-md bg-white border border-pink-200 px-2.5 py-1.5 shrink-0">
                            <img src="/images/bkash-logo.svg" alt="bKash" class="h-6 w-auto object-contain">
                        </span>
                        <div class="min-w-0">
                            <p class="text-sm font-bold text-[var(--foreground)]">Activate via bKash</p>
                            <p class="text-[11px] text-[var(--muted-foreground)] mt-0.5 tabular-nums">Pay ৳{{ number_format($planFee, 0) }} for 30 days of SMS repair lead alerts.</p>
                        </div>
                    </div>

                    <form method="POST" action="{{ route('vendor.sms-subscription.bkash') }}" class="w-full sm:w-auto shrink-0">
                        @csrf
                        <button
                            type="submit"
                            class="w-full sm:w-auto inline-flex items-center justify-center gap-2.5 rounded-full px-5 py-2.5 text-xs font-bold shadow-sm hover:opacity-90 transition cursor-pointer tabular-nums"
                            style="background-color: #E2136E; color: #FFFFFF;"
                        >
                            <span data-keep-light class="inline-flex items-center rounded bg-white px-1.5 py-0.5 shrink-0">
                                <img src="/images/bkash-logo.svg" alt="bKash" class="h-4 w-auto object-contain">
                            </span>
                            <span>Submit bKash Payment (৳{{ number_format($planFee, 0) }})</span>
                        </button>
                    </form>
                </div>

                <!-- Manual Send Money TrxID Fallback -->
                <details class="meramot-inset group">
                    <summary class="flex items-center justify-between gap-2 px-4 py-3 cursor-pointer select-none text-xs font-bold text-[var(--foreground)] list-none">
                        <span class="inline-flex items-center gap-2">
                            <i class="fa-solid fa-receipt text-[var(--muted-foreground)]"></i>
                            <span>Or pay manually via bKash Send Money (TrxID verification)</span>
                        </span>
                        <i class="fa-solid fa-chevron-down text-[11px] text-[var(--muted-foreground)] transition-transform group-open:rotate-180"></i>
                    </summary>

                    <div class="grid grid-cols-1 md:grid-cols-12 gap-4 items-start border-t border-[var(--border)] p-4">
                        <div class="md:col-span-5 space-y-2.5">
                            <div class="flex items-center justify-between gap-2">
                                <p class="font-bold text-[var(--foreground)]">Step 1: Send Money via bKash</p>
                                <span data-keep-light class="inline-flex items-center rounded-md border border-pink-200 bg-white px-2.5 py-1 shadow-2xs">
                                    <img src="/images/bkash-logo.svg" alt="bKash" class="h-6 w-auto object-contain">
                                </span>
                            </div>
                            <div data-keep-light class="flex items-center justify-between gap-2 rounded-md border border-pink-200 bg-white px-3 py-2.5">
                                <div class="flex items-center gap-2.5 min-w-0">
                                    <img src="/images/bkash-logo.svg" alt="bKash" class="h-5 w-auto object-contain shrink-0">
                                    <div class="min-w-0">
                                        <span class="block text-[10px] uppercase font-bold text-slate-500">Merchant bKash Number</span>
                                        <span class="font-mono text-sm font-bold text-slate-900 tabular-nums">{{ $bkashNo }}</span>
                                    </div>
                                </div>
                                <button
                                    type="button"
                                    onclick="navigator.clipboard?.writeText('{{ $bkashNo }}'); this.textContent='Copied'; setTimeout(() => this.textContent='Copy', 1500);"
                                    class="rounded-md border border-slate-300 bg-slate-100 px-2.5 py-1 text-[11px] font-bold text-slate-900 hover:bg-slate-200 shrink-0"
                                >
                                    Copy
                                </button>
                            </div>
                            <p class="text-[11px] text-[var(--muted-foreground)] leading-relaxed tabular-nums">
                                Use bKash <strong>Send Money</strong> to <strong>{{ $bkashNo }}</strong> for <strong>৳{{ number_format($planFee, 0) }}</strong> (including send-money / bank charge), then paste your TrxID.
                            </p>
                        </div>

                        <form method="POST" action="{{ route('vendor.sms-subscription.submit') }}" class="md:col-span-7 grid grid-cols-1 sm:grid-cols-2 gap-3">
                            @csrf
                            <div>
                                <label class="block font-bold text-[var(--foreground)] mb-1">Your bKash Number *</label>
                                <input
                                    type="text"
                                    name="sender_phone"
                                    value="{{ old('sender_phone', $vp?->alert_phone ?? $vp?->phone ?? auth()->user()?->phone ?? '') }}"
                                    placeholder="01XXXXXXXXX"
                                    required
                                    class="meramot-input font-mono font-bold tabular-nums"
                                >
                            </div>
                            <div>
                                <label class="block font-bold text-[var(--foreground)] mb-1">bKash Transaction ID (TrxID) *</label>
                                <input
                                    type="text"
                                    name="transaction_id"
                                    value="{{ old('transaction_id') }}"
                                    placeholder="e.g. BK9X72LM4Q"
                                    required
                                    class="meramot-input font-mono uppercase font-bold"
                                >
                            </div>
                            <div class="sm:col-span-2">
                                <button type="submit" class="meramot-btn-primary w-full sm:w-auto py-2.5 tabular-nums">
                                    Submit TrxID for Verification (৳{{ number_format($planFee, 0) }}/mo)
                                </button>
                            </div>
                        </form>
                    </div>
                </details>
            @endif
        @endif
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
        <!-- Preferences Form -->
        <div class="lg:col-span-7 meramot-panel p-5 sm:p-6">
            <h2 class="text-base font-bold text-[var(--foreground)] mb-4">Channel &amp; Event Subscriptions</h2>

            <form method="POST" action="{{ route('vendor.alert-settings.update') }}" class="space-y-4 text-xs">
                @csrf

                <div>
                    <label class="block font-bold text-[var(--foreground)] mb-1">Dedicated Workshop SMS Alert Number (Bangladesh)</label>
                    <input type="text" name="alert_phone"
                           value="{{ old('alert_phone', $vp?->alert_phone ?? $vp?->phone ?? auth()->user()?->phone ?? '') }}"
                           placeholder="017XXXXXXXX"
                           class="meramot-input font-mono font-bold tabular-nums">
                    <p class="text-[11px] text-[var(--muted-foreground)] mt-1">Normalized automatically to <code class="font-mono">8801XXXXXXXXX</code> for BulkSMS BD dispatch.</p>
                </div>

                <div class="space-y-2.5 pt-1">
                    <p class="text-[10px] font-bold uppercase tracking-wider text-[var(--muted-foreground)]">Delivery Channels</p>

                    <label class="flex items-start gap-3 p-3.5 rounded-2xl border border-[var(--border)] {{ $smsProActive ? 'bg-[var(--mint-100)] cursor-pointer' : 'bg-[var(--mint-100)]/50 opacity-75 cursor-not-allowed' }}">
                        <input
                            type="checkbox"
                            name="notify_sms_enabled"
                            value="1"
                            @checked($smsProActive && ($vp?->notify_sms_enabled ?? false))
                            @disabled(!$smsProActive)
                            class="mt-0.5 rounded text-[var(--accent-dark)]"
                        >
                        <div class="flex-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-bold text-[var(--foreground)]">BulkSMS Mobile Alerts</span>
                                @if(!$smsProActive)
                                    <span class="rounded-full bg-amber-100 dark:bg-amber-950/50 px-2 py-0.5 text-[10px] font-bold text-amber-900 dark:text-amber-200 border border-amber-300 dark:border-amber-700/60">Pro Required</span>
                                @endif
                            </div>
                            <span class="text-[var(--muted-foreground)] text-[11px] block">
                                {{ $smsProActive
                                    ? 'SMS push when matching repair leads appear or when a customer accepts your bid.'
                                    : 'Locked on Free Plan. Subscribe to SMS Pro above to enable mobile SMS lead alerts.' }}
                            </span>
                        </div>
                    </label>

                    <label class="flex items-start gap-3 p-3.5 meramot-inset cursor-pointer">
                        <input type="checkbox" name="notify_email_enabled" value="1" @checked($vp?->notify_email_enabled ?? true) class="mt-0.5 rounded text-[var(--accent-dark)]">
                        <div>
                            <span class="font-bold text-[var(--foreground)] block">Transactional Email Summaries</span>
                            <span class="text-[var(--muted-foreground)] text-[11px]">Structured HTML digests with AI fault triage, Quote 2 approvals, and payout receipts.</span>
                        </div>
                    </label>

                    <label class="flex items-start gap-3 p-3.5 meramot-inset cursor-pointer">
                        <input type="checkbox" name="notify_in_app_enabled" value="1" @checked($vp?->notify_in_app_enabled ?? true) class="mt-0.5 rounded text-[var(--accent-dark)]">
                        <div>
                            <span class="font-bold text-[var(--foreground)] block">In-App Bell Notifications</span>
                            <span class="text-[var(--muted-foreground)] text-[11px]">Unread badge alerts inside the Meramot top navigation bar.</span>
                        </div>
                    </label>
                </div>

                <div class="space-y-2.5 pt-2">
                    <p class="text-[10px] font-bold uppercase tracking-wider text-[var(--muted-foreground)]">Trigger Events</p>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
                        <label class="flex items-center gap-2 rounded-2xl border border-[var(--border)] bg-[var(--mint-100)] p-3 cursor-pointer font-bold text-[var(--foreground)]">
                            <input type="checkbox" name="notify_new_requests" value="1" @checked($vp?->notify_new_requests ?? true)>
                            <span>New Repair Leads</span>
                        </label>
                        <label class="flex items-center gap-2 rounded-2xl border border-[var(--border)] bg-[var(--mint-100)] p-3 cursor-pointer font-bold text-[var(--foreground)]">
                            <input type="checkbox" name="notify_bid_updates" value="1" @checked($vp?->notify_bid_updates ?? true)>
                            <span>Quote Approvals</span>
                        </label>
                        <label class="flex items-center gap-2 rounded-2xl border border-[var(--border)] bg-[var(--mint-100)] p-3 cursor-pointer font-bold text-[var(--foreground)]">
                            <input type="checkbox" name="notify_payout_updates" value="1" @checked($vp?->notify_payout_updates ?? true)>
                            <span>Payout Releases</span>
                        </label>
                    </div>
                </div>

                <div class="pt-3">
                    <button type="submit" class="meramot-btn-primary w-full py-3">
                        Save Alert Preferences
                    </button>
                </div>
            </form>
        </div>

        <!-- Recent Dispatch Audit Trail -->
        <div class="lg:col-span-5 meramot-panel p-5 sm:p-6 flex flex-col">
            <div class="flex items-center justify-between mb-4">
                <h2 class="text-base font-bold text-[var(--foreground)]">Recent Dispatch Audit Log</h2>
                <span class="text-[10px] font-semibold uppercase rounded-full bg-[var(--mint-100)] border border-[var(--border)] px-2.5 py-0.5 text-[var(--accent-dark)] tabular-nums">
                    {{ isset($recentLogs) ? $recentLogs->count() : 0 }} Logged
                </span>
            </div>

            <div class="space-y-2.5 max-h-[460px] overflow-y-auto pr-1 text-xs">
                @forelse($recentLogs ?? [] as $log)
                    <div class="meramot-inset p-3.5 space-y-1">
                        <div class="flex items-center justify-between gap-2">
                            <span class="rounded-full bg-[var(--accent-dark)] text-[var(--accent-foreground)] px-2.5 py-0.5 text-[10px] font-bold">
                                {{ $log->channel }}
                            </span>
                            <span class="text-[10px] font-bold text-emerald-800 dark:text-emerald-300">{{ $log->status }} • {{ optional($log->created_at)->diffForHumans() }}</span>
                        </div>
                        <p class="font-bold text-[var(--foreground)] truncate">{{ $log->subject ?: 'Marketplace Dispatch' }}</p>
                        <p class="text-[11px] text-[var(--muted-foreground)] line-clamp-2">{{ $log->body }}</p>
                        <p class="text-[10px] font-mono text-[var(--muted-foreground)] truncate">
                            To: {{ $log->recipient }} • {{ $log->provider ?? 'Gateway' }} ({{ $log->provider_ref ?? 'N/A' }})
                        </p>
                    </div>
                @empty
                    <div class="rounded-lg border border-dashed border-[var(--border)] bg-[var(--mint-100)]/50 p-6 text-center text-[var(--muted-foreground)]">
                        Click <strong>Send Test Alert</strong> above to verify SMS, Email, and In-App dispatch logging.
                    </div>
                @endforelse
            </div>
        </div>
    </div>
</div>
@endsection
