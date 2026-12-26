{{--
=============================================================================
FEATURE R3: Delivery Agent Earnings Ledger & Payout Tracker
=============================================================================
Assigned Member: Md. Nafiul Islam [Student ID: 22299035]
Sprint: Sprint 3
Architectural Layer: View (Delivery/Earnings)
Controller: RiderLedgerController@index, savePayoutSettings, requestPayout
=============================================================================
--}}
@extends('delivery.layout')

@section('title', 'Rider Earnings & Payout Ledger | Meramot')

@section('content')
@php
    use App\Support\BdTime;
    use Illuminate\Pagination\AbstractPaginator;

    $threshold = $minThreshold ?? 500.00;
    $pendingCodList = $pendingCodJobs ?? collect();
    $codHeldTotal = (float) ($codCashHeldTotal ?? $pendingCodList->sum('cod_amount'));
    $hasUnremittedCod = (bool) ($hasUnremittedCod ?? ($pendingCodList->isNotEmpty() || $codHeldTotal > 0));
    $canWithdraw = (bool) (($agent ?? null) && ($unsettledBalance ?? 0) >= $threshold && !$hasUnremittedCod);
    $completedTripsCount = (int) ($totalCompletedTrips ?? ($earnings instanceof AbstractPaginator ? $earnings->total() : (isset($earnings) ? $earnings->count() : 0)));
    $savedMethod = $agent?->payout_method ?? 'BKASH';
    $savedAccount = $agent?->payout_account_number ?? auth()->user()?->phone ?? '';
@endphp

<div class="space-y-5 sm:space-y-6">
    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        <div>
            <p class="text-[11px] font-bold uppercase tracking-[0.14em] text-[var(--muted-foreground)]">Courier Wallet</p>
            <h1 class="mt-0.5 text-xl sm:text-2xl font-bold tracking-tight text-[var(--foreground)]">Rider Earnings &amp; Payout Ledger</h1>
            <p class="text-xs text-[var(--muted-foreground)] mt-1">Trip commissions, courier bonuses, and wallet withdrawals</p>
        </div>
        <div class="flex flex-wrap items-center gap-2 self-start sm:self-auto shrink-0">
            <a href="/delivery/jobs-queue" class="meramot-btn-secondary min-h-[40px]">
                <i class="fa-solid fa-boxes-packing"></i>
                <span>Job Queue</span>
            </a>
            <a href="/delivery" class="meramot-btn-primary min-h-[40px]">
                <i class="fa-solid fa-arrow-left"></i>
                <span>Delivery Dashboard</span>
            </a>
        </div>
    </div>

    @if(session('success'))
        <div class="rounded-lg border border-emerald-300 bg-emerald-50 p-4 text-xs font-semibold text-emerald-950 flex items-center gap-3">
            <i class="fa-solid fa-circle-check text-emerald-700 text-base"></i>
            <span>{{ session('success') }}</span>
        </div>
    @endif

    @if(session('warning'))
        <div class="rounded-lg border border-amber-300 bg-amber-50 p-4 text-xs font-semibold text-amber-950 flex items-center gap-3">
            <i class="fa-solid fa-triangle-exclamation text-amber-700 text-base"></i>
            <span>{{ session('warning') }}</span>
        </div>
    @endif

    @if(session('error') || $errors->any())
        <div class="rounded-lg border border-rose-300 bg-rose-50 p-4 text-xs font-semibold text-rose-900">
            {{ session('error') ?? $errors->first() }}
        </div>
    @endif

    <!-- 4-Card Wallet KPI Strip -->
    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-3.5 sm:gap-4">
        <div class="meramot-console-tile p-4 sm:p-5 min-w-0">
            <span class="text-xs text-[var(--muted-foreground)] block font-semibold">Cumulative Lifetime Earned</span>
            <span class="text-2xl font-bold text-[var(--foreground)] mt-1.5 block font-mono tabular-nums">BDT {{ number_format($totalEarned ?? 0, 2) }}</span>
            <span class="text-[11px] text-[var(--muted-foreground)] mt-1 block tabular-nums">{{ $completedTripsCount }} completed courier trips</span>
        </div>

        <div class="meramot-console-tile p-4 sm:p-5 min-w-0">
            <span class="text-xs text-emerald-800 dark:text-emerald-300 block font-bold">Available Unsettled Balance</span>
            <span class="text-2xl font-bold text-emerald-700 dark:text-emerald-400 mt-1.5 block font-mono tabular-nums">BDT {{ number_format($unsettledBalance ?? 0, 2) }}</span>
            <span class="text-[11px] text-emerald-800/80 dark:text-emerald-300/80 mt-1 block tabular-nums">Min withdrawal: BDT {{ number_format($threshold, 0) }}</span>
        </div>

        <div class="meramot-console-tile p-4 sm:p-5 min-w-0">
            <span class="text-xs text-amber-800 dark:text-amber-300 block font-semibold">Pending Treasury Disbursement</span>
            <span class="text-2xl font-bold text-amber-700 dark:text-amber-400 mt-1.5 block font-mono tabular-nums">BDT {{ number_format($pendingWithdrawal ?? 0, 2) }}</span>
            <span class="text-[11px] text-[var(--muted-foreground)] mt-1 block">Awaiting Admin payout release</span>
        </div>

        <div class="meramot-console-tile p-4 sm:p-5 min-w-0">
            <span class="text-xs text-[var(--muted-foreground)] block font-semibold">Settled &amp; Paid Out</span>
            <span class="text-2xl font-bold text-[var(--foreground)] mt-1.5 block font-mono tabular-nums">BDT {{ number_format($settledBalance ?? 0, 2) }}</span>
            <span class="text-[11px] text-[var(--muted-foreground)] mt-1 block">Disbursed to mobile wallet</span>
        </div>
    </div>

    <!-- COD Cash Held (Pending Admin Remittance) -->
    <div class="rounded-lg border border-amber-300 bg-amber-50/75 dark:bg-amber-950/35 dark:border-amber-700/60 p-5 sm:p-6 shadow-sm space-y-3">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
            <div>
                <h2 class="text-base font-bold text-amber-950 dark:text-amber-100">COD Cash Held (Pending Remittance)</h2>
                <p class="text-xs text-amber-900/80 dark:text-amber-200/85 mt-0.5">Cash collected from customers awaiting Admin remittance confirmation.</p>
            </div>
            <div class="shrink-0 rounded-md border border-amber-300 dark:border-amber-700/60 bg-[var(--card)] px-4 py-2 text-right">
                <span class="block text-[10px] font-bold uppercase tracking-wider text-amber-900/80 dark:text-amber-200">Total Cash Held</span>
                <span class="font-mono text-lg font-bold text-amber-950 dark:text-amber-100 tabular-nums">৳{{ number_format($codHeldTotal, 2) }}</span>
            </div>
        </div>

        @if($pendingCodList->isNotEmpty())
            <div class="divide-y divide-amber-200/80 dark:divide-[var(--border)] rounded-lg border border-amber-200 dark:border-[var(--border)] bg-[var(--card)]">
                @foreach($pendingCodList as $codJob)
                    @php $codReq = $codJob->repairRequest; @endphp
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 px-4 py-3 text-xs">
                        <div class="min-w-0">
                            <p class="font-bold text-[var(--foreground)] break-words">
                                Order #{{ $codReq?->id ?? $codJob->repair_request_id }}
                                @if($codJob->tracking_code)
                                    <span class="ml-1.5 font-mono text-[11px] text-[var(--muted-foreground)]">({{ $codJob->tracking_code }})</span>
                                @endif
                            </p>
                            <p class="text-[11px] text-[var(--muted-foreground)]">
                                Collected {{ BdTime::format($codJob->cod_collected_at) }}
                                @if($codReq?->requestedShop?->name)
                                    &bull; {{ $codReq->requestedShop->name }}
                                @endif
                            </p>
                        </div>
                        <div class="flex items-center gap-3 shrink-0">
                            <span class="rounded border border-amber-300 bg-amber-100 dark:bg-amber-900/60 dark:border-amber-700/60 px-2.5 py-0.5 text-[10px] font-bold text-amber-950 dark:text-amber-100">Pending Remittance</span>
                            <span class="font-mono text-sm font-bold text-amber-950 dark:text-amber-100 tabular-nums">৳{{ number_format((float) ($codJob->cod_amount ?? 0), 2) }}</span>
                        </div>
                    </div>
                @endforeach
            </div>
        @else
            <p class="text-xs text-amber-900/80 dark:text-amber-200/85">No unremitted COD cash held right now.</p>
        @endif
    </div>

    <!-- Payout Destination & Withdrawal Request -->
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
        <div class="lg:col-span-7 meramot-panel p-5 sm:p-6 space-y-4">
            <div class="flex items-center justify-between gap-2">
                <div>
                    <h2 class="text-base font-bold text-[var(--foreground)]">Request Wallet Withdrawal</h2>
                    <p class="text-xs text-[var(--muted-foreground)] mt-0.5">Withdraw unsettled courier commissions directly to bKash, Nagad, Rocket, or Bank</p>
                </div>
                <span class="rounded-md bg-[var(--mint-100)] border border-[var(--border)] px-3 py-1 text-[11px] font-bold text-[var(--foreground)] shrink-0">
                    0% Rider Fee
                </span>
            </div>

            <form method="POST" action="{{ route('delivery.payout.request') }}" class="space-y-4 text-xs">
                @csrf
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block font-bold text-[var(--foreground)] mb-1">Payout Channel</label>
                        <select name="payout_method" class="meramot-input font-semibold min-h-[42px]">
                            @foreach(['BKASH' => 'bKash Personal / Agent', 'NAGAD' => 'Nagad Mobile Wallet', 'ROCKET' => 'DBBL Rocket', 'BANK' => 'BEFTN Bank Account'] as $code => $label)
                                <option value="{{ $code }}" @selected($savedMethod === $code)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="block font-bold text-[var(--foreground)] mb-1">Wallet / Account Number</label>
                        <input type="text" name="payout_account_number" value="{{ old('payout_account_number', $savedAccount) }}"
                               placeholder="017XXXXXXXX" required
                               class="meramot-input font-mono font-bold min-h-[42px]">
                    </div>
                </div>

                @if($hasUnremittedCod)
                    <div class="rounded-lg border border-rose-300 bg-rose-50 dark:border-rose-700/60 dark:bg-rose-950/40 px-4 py-3 text-xs font-semibold text-rose-900 dark:text-rose-200 flex items-start gap-2.5">
                        <i class="fa-solid fa-lock text-rose-700 dark:text-rose-400 mt-0.5 shrink-0"></i>
                        <span class="tabular-nums">Withdrawal locked: remit <strong>BDT {{ number_format($codHeldTotal, 2) }}</strong> in collected Cash on Delivery ({{ $pendingCodList->count() }} trip{{ $pendingCodList->count() === 1 ? '' : 's' }}) to Meramot before withdrawing earnings.</span>
                    </div>
                @endif

                <div class="meramot-inset flex flex-wrap items-center justify-between gap-3 px-4 py-3">
                    <div>
                        <p class="font-bold text-[var(--foreground)]">Eligible Withdrawal Amount: <span class="text-emerald-700 dark:text-emerald-400 font-mono tabular-nums">BDT {{ number_format($unsettledBalance ?? 0, 2) }}</span></p>
                        <p class="text-[11px] text-[var(--muted-foreground)]">
                            @if($hasUnremittedCod)
                                Remit pending COD cash held above to unlock wallet withdrawals.
                            @elseif(($unsettledBalance ?? 0) >= $threshold)
                                Ready for disbursement approval by Meramot Treasury.
                            @else
                                Complete trips worth BDT {{ number_format(max(0, $threshold - ($unsettledBalance ?? 0)), 2) }} more to unlock withdrawal.
                            @endif
                        </p>
                    </div>
                    <button type="submit"
                            @if(!$canWithdraw) disabled aria-disabled="true" @endif
                            class="meramot-btn-primary min-h-[40px] px-5 disabled:opacity-50 disabled:cursor-not-allowed">
                        <i class="fa-solid fa-paper-plane"></i>
                        <span class="tabular-nums">Withdraw BDT {{ number_format($unsettledBalance ?? 0, 0) }}</span>
                    </button>
                </div>
            </form>
        </div>

        <!-- Saved Payout Preferences Quick Card -->
        <div class="lg:col-span-5 meramot-panel p-5 sm:p-6 space-y-4">
            <div>
                <h2 class="text-base font-bold text-[var(--foreground)]">Default Payout Account</h2>
                <p class="text-xs text-[var(--muted-foreground)] mt-0.5">Update your default mobile banking number anytime</p>
            </div>
            <form method="POST" action="{{ route('delivery.payout.settings') }}" class="space-y-3 text-xs">
                @csrf
                <div>
                    <label class="block font-bold text-[var(--foreground)] mb-1">Preferred Method</label>
                    <select name="payout_method" class="meramot-input font-semibold min-h-[40px]">
                        @foreach(['BKASH' => 'bKash', 'NAGAD' => 'Nagad', 'ROCKET' => 'Rocket', 'BANK' => 'Bank Transfer'] as $code => $label)
                            <option value="{{ $code }}" @selected($savedMethod === $code)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block font-bold text-[var(--foreground)] mb-1">Registered Account Number</label>
                    <input type="text" name="payout_account_number" value="{{ $savedAccount }}" placeholder="017XXXXXXXX" required
                           class="meramot-input font-mono font-bold min-h-[40px]">
                </div>
                <button type="submit" class="meramot-btn-secondary w-full min-h-[40px]">
                    Save Default Wallet
                </button>
            </form>
        </div>
    </div>

    <!-- Withdrawal History Table -->
    @if(isset($payoutHistory) && $payoutHistory->count() > 0)
        <div class="meramot-panel p-5 sm:p-6 space-y-4">
            <h2 class="text-base font-bold text-[var(--foreground)]">Withdrawal Disbursement History</h2>
            <div class="meramot-table-wrap shadow-none">
                <table class="meramot-table">
                    <thead>
                        <tr>
                            <th>Reference</th>
                            <th>Channel &amp; Account</th>
                            <th>Requested At</th>
                            <th>Status</th>
                            <th class="text-right">Amount</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($payoutHistory as $pyt)
                            <tr>
                                <td class="font-mono font-bold text-[var(--foreground)] whitespace-nowrap">
                                    {{ $pyt->reference_code }}
                                    @if($pyt->transaction_ref)
                                        <span class="block text-[10px] text-emerald-700 dark:text-emerald-400">TXN: {{ $pyt->transaction_ref }}</span>
                                    @endif
                                </td>
                                <td class="font-semibold text-[var(--foreground)] whitespace-nowrap">{{ $pyt->payout_method ?? 'BKASH' }} &bull; {{ $pyt->payout_account ?? 'N/A' }}</td>
                                <td class="text-[var(--muted-foreground)] whitespace-nowrap tabular-nums">{{ BdTime::format($pyt->created_at) }}</td>
                                <td class="whitespace-nowrap">
                                    @php
                                        $st = strtoupper((string) $pyt->status);
                                        $badgeCls = $st === 'PAID'
                                            ? 'bg-emerald-100 text-emerald-900 border-emerald-300'
                                            : ($st === 'PENDING' ? 'bg-amber-100 text-amber-900 border-amber-300' : 'bg-rose-100 text-rose-900 border-rose-300');
                                    @endphp
                                    <span class="rounded border px-2.5 py-0.5 text-[10px] font-semibold {{ $badgeCls }}">{{ $st }}</span>
                                </td>
                                <td class="text-right font-mono font-bold text-[var(--foreground)] whitespace-nowrap tabular-nums">BDT {{ number_format((float) $pyt->amount, 2) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    <!-- Completed Trip Earnings Breakdown -->
    <div class="meramot-panel p-5 sm:p-6">
        <h2 class="text-base font-bold text-[var(--foreground)] mb-4">Completed Trip Earnings Ledger</h2>
        @if(isset($earnings) && $earnings->count() > 0)
            <div class="space-y-2.5">
                @foreach($earnings as $row)
                    @php
                        $pStatus = strtolower((string) $row->payout_status);
                        $rowBadge = $pStatus === 'settled'
                            ? 'bg-emerald-100 border-emerald-300 text-emerald-900'
                            : ($pStatus === 'requested' ? 'bg-sky-100 border-sky-300 text-sky-900' : 'bg-amber-100 border-amber-300 text-amber-900');
                    @endphp
                    <div class="meramot-console-tile flex flex-col sm:flex-row sm:items-center justify-between gap-2 px-4 py-3 text-xs">
                        <div class="min-w-0 flex flex-wrap items-center gap-x-2 gap-y-1">
                            <span class="font-bold text-[var(--foreground)]">Delivery Trip #{{ $row->delivery_job_id }}</span>
                            @if($row->deliveryJob?->direction)
                                <span class="text-[10px] font-bold px-2 py-0.5 rounded bg-[var(--card)] border border-[var(--border)] text-[var(--foreground)]">{{ $row->deliveryJob->direction }}</span>
                            @endif
                            <span class="text-[var(--muted-foreground)] tabular-nums">{{ BdTime::format($row->deliveryJob?->delivered_at ?? $row->created_at) }}</span>
                            @if((float) $row->bonus_amount > 0)
                                <span class="text-emerald-700 dark:text-emerald-400 font-semibold tabular-nums">(Base ৳{{ number_format((float) $row->trip_fee, 0) }} + Express Bonus ৳{{ number_format((float) $row->bonus_amount, 0) }})</span>
                            @endif
                        </div>
                        <div class="flex items-center gap-3 shrink-0">
                            @if($row->payout_reference)
                                <span class="font-mono text-[10px] text-[var(--muted-foreground)]">{{ $row->payout_reference }}</span>
                            @endif
                            <span class="rounded border px-2.5 py-0.5 text-[10px] font-bold uppercase {{ $rowBadge }}">{{ $row->payout_status }}</span>
                            <span class="font-mono font-bold text-[var(--foreground)] tabular-nums">BDT {{ number_format((float) $row->total_earned, 2) }}</span>
                        </div>
                    </div>
                @endforeach
            </div>
            @if($earnings instanceof AbstractPaginator && $earnings->hasPages())
                <div class="mt-4 pt-4 border-t border-[var(--border)]">
                    {{ $earnings->links() }}
                </div>
            @endif
        @else
            <div class="rounded-lg border border-dashed border-[var(--border)] bg-[var(--mint-100)]/60 p-8 text-center text-xs text-[var(--muted-foreground)]">
                <i class="fa-solid fa-route text-2xl opacity-45 mb-2 block"></i>
                No completed courier trips credited yet. Accept and complete a dispatch from the <a href="/delivery/jobs-queue" class="font-bold text-[var(--accent-dark)] underline">Open Job Pool</a> to start earning.
            </div>
        @endif
    </div>
</div>
@endsection
