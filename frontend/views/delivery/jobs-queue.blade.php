{{--
=============================================================================
FEATURE R2: Delivery Job Queue & Status Milestone Synchronization
=============================================================================
Assigned Member: Md. Nafiul Islam [Student ID: 22299035]
Sprint: Sprint 2 (Nov 13 – Nov 27, 2026)
Architectural Layer: View (Delivery/JobsQueue)
Controller: DeliveryJobController@index, claimJob, updateMilestone
=============================================================================
--}}
@extends('delivery.layout')

@section('title', 'Delivery Job Queue | Meramot')

@section('content')
@php
    use App\Services\DeliveryLifecycleService;
    use App\Support\BdTime;
    use Illuminate\Pagination\AbstractPaginator;

    $availableList = $availableJobs ?? collect();
    $activeList = $activeJobs ?? collect();
    $completedList = $completedJobs ?? collect();
    $currentTab = $tab ?? 'all';
    $canAct = (bool) ($isApprovedAgent ?? false);
    $completedTotal = (int) ($completedTotalCount ?? ($completedList instanceof AbstractPaginator ? $completedList->total() : $completedList->count()));
    $activeCount = (int) ($activeJobsCount ?? $activeList->count());
    $maxActive = (int) ($maxActiveJobs ?? 5);
    $atJobCap = $activeCount >= $maxActive;
    $delayMap = $delayByJobId ?? [];
    $feeSummary = $completedFeeSummary ?? [
        'settled' => $completedList->filter(fn ($j) => strtolower((string) ($j->riderEarning?->payout_status ?? '')) === 'settled')->count(),
        'requested' => $completedList->filter(fn ($j) => strtolower((string) ($j->riderEarning?->payout_status ?? '')) === 'requested')->count(),
        'unpaid' => $completedList->filter(fn ($j) => strtolower((string) ($j->riderEarning?->payout_status ?? 'unpaid')) === 'unpaid')->count(),
    ];
@endphp

<div class="space-y-5 sm:space-y-6">
    <!-- Page Header -->
    <section class="meramot-panel p-5 sm:p-6">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
            <div class="min-w-0">
                <p class="text-[11px] font-bold uppercase tracking-[0.14em] text-[var(--muted-foreground)]">Courier Dispatch</p>
                <h1 class="mt-1 text-xl sm:text-2xl font-bold tracking-tight text-[var(--foreground)]">Delivery Job Queue</h1>
                <p class="mt-1 text-xs sm:text-sm text-[var(--muted-foreground)]">
                    Accept open pickup or return tasks and keep handover milestones synchronized.
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-2 shrink-0">
                <a href="/delivery" class="meramot-btn-secondary min-h-[40px]">
                    Dashboard
                </a>
                <a href="/delivery/map" class="meramot-btn-primary min-h-[40px]">
                    <i class="fa-solid fa-map-location-dot"></i>
                    <span>Delivery Map</span>
                </a>
            </div>
        </div>
    </section>

    @if(!$canAct)
        <section class="rounded-lg border border-amber-300 bg-amber-50/95 px-4 py-3.5 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div class="flex items-start gap-3 min-w-0">
                <i class="fa-solid fa-shield-halved text-amber-800 mt-0.5"></i>
                <div class="min-w-0 text-xs text-amber-950">
                    <p class="font-bold">Read-Only Queue Preview</p>
                    <p class="text-amber-900/85">Sign in with an approved <span class="font-mono">@meramotbd.com</span> courier account to accept jobs and verify handover codes.</p>
                </div>
            </div>
            <a href="/delivery/login" class="meramot-btn-primary shrink-0 min-h-[40px] text-center">
                Courier Sign In
            </a>
        </section>
    @endif

    <!-- Compact Summary KPIs -->
    <section class="grid grid-cols-1 sm:grid-cols-3 gap-3.5">
        <div class="meramot-console-tile p-4 min-w-0">
            <p class="text-xs font-semibold text-[var(--muted-foreground)]">Available to Accept</p>
            <p class="mt-1 text-2xl font-bold text-[var(--foreground)] tabular-nums">{{ $availableList->count() }}</p>
        </div>
        <div class="meramot-console-tile p-4 min-w-0">
            <div class="flex items-center justify-between gap-2">
                <p class="text-xs font-semibold text-[var(--muted-foreground)]">Active Trips</p>
                <span class="rounded-md border px-2 py-0.5 font-mono text-[10px] font-bold tabular-nums {{ $atJobCap ? 'border-amber-300 bg-amber-100 text-amber-950 dark:border-amber-700/60 dark:bg-amber-950/50 dark:text-amber-200' : 'border-[var(--border)] bg-[var(--mint-100)] text-[var(--foreground)]' }}">
                    Active: {{ $activeCount }} / {{ $maxActive }}
                </span>
            </div>
            <p class="mt-1 text-2xl font-bold text-[var(--foreground)] tabular-nums">{{ $activeCount }}</p>
        </div>
        <div class="meramot-console-tile p-4 min-w-0">
            <p class="text-xs font-semibold text-[var(--muted-foreground)]">Completed Trips</p>
            <p class="mt-1 text-2xl font-bold text-emerald-700 dark:text-emerald-400 tabular-nums">{{ $completedTotal }}</p>
        </div>
    </section>

    <div data-live-region="delivery-jobs-queue" class="space-y-6">
    <!-- Queue Filter Tabs & Search Bar -->
    <div class="space-y-3">
        <div class="flex flex-wrap items-center gap-2">
            @php
                $tabLinks = [
                    ['key' => 'all', 'label' => 'All Tasks'],
                    ['key' => 'pool', 'label' => 'Available (' . $availableList->count() . ')'],
                    ['key' => 'active', 'label' => 'Active (' . $activeCount . ')'],
                    ['key' => 'completed', 'label' => 'Completed (' . $completedTotal . ')'],
                ];
            @endphp
            @foreach($tabLinks as $t)
                <a
                    href="{{ request()->fullUrlWithQuery(['tab' => $t['key']]) }}"
                    class="min-h-[40px] sm:min-h-[36px] inline-flex items-center rounded-full px-4 py-2 text-xs font-bold border transition tabular-nums {{ $currentTab === $t['key'] ? 'meramot-btn-primary' : 'meramot-btn-secondary' }}"
                >
                    {{ $t['label'] }}
                </a>
            @endforeach
        </div>

        <form method="GET" action="/delivery/jobs-queue" class="meramot-panel p-3.5 flex flex-col lg:flex-row gap-2.5">
            <input type="hidden" name="tab" value="{{ $currentTab }}">
            <div class="flex-1 min-w-0">
                <input
                    type="text"
                    name="q"
                    value="{{ $search ?? '' }}"
                    placeholder="Search tracking code, neighbourhood, pickup or workshop..."
                    class="meramot-input min-h-[40px]"
                >
            </div>
            <div class="flex flex-wrap sm:flex-nowrap items-center gap-2">
                <select name="direction" aria-label="Filter by delivery direction" class="meramot-input w-full sm:w-auto font-semibold min-h-[40px]">
                    <option value="">All Directions</option>
                    <option value="TO_SHOP" {{ ($directionFilter ?? '') === 'TO_SHOP' ? 'selected' : '' }}>Customer &rarr; Shop</option>
                    <option value="TO_CUSTOMER" {{ ($directionFilter ?? '') === 'TO_CUSTOMER' ? 'selected' : '' }}>Shop &rarr; Customer</option>
                </select>
                <select name="type" aria-label="Filter by delivery speed" class="meramot-input w-full sm:w-auto font-semibold min-h-[40px]">
                    <option value="">All Speeds</option>
                    <option value="EXPRESS" {{ ($typeFilter ?? '') === 'EXPRESS' ? 'selected' : '' }}>Express Priority</option>
                    <option value="REGULAR" {{ ($typeFilter ?? '') === 'REGULAR' ? 'selected' : '' }}>Standard</option>
                </select>
                <button type="submit" class="meramot-btn-primary min-h-[40px] px-4">
                    Filter
                </button>
                @if(!empty($search) || !empty($directionFilter) || !empty($typeFilter))
                    <a href="/delivery/jobs-queue?tab={{ $currentTab }}" class="meramot-btn-secondary min-h-[40px] px-3">
                        Reset
                    </a>
                @endif
            </div>
        </form>
    </div>

    <!-- Section 1: Open Dispatch Pool -->
    @if(in_array($currentTab, ['all', 'pool'], true))
        <section class="meramot-panel p-4 sm:p-6 space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 class="text-base sm:text-lg font-bold tracking-tight text-[var(--foreground)]">Available Pickup &amp; Return Tasks</h2>
                    <p class="text-xs text-[var(--muted-foreground)]">Claim an unassigned job to lock dispatch and schedule courier pickup.</p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <span class="rounded-md border px-3 py-1 font-mono text-xs font-bold tabular-nums {{ $atJobCap ? 'border-amber-300 bg-amber-100 text-amber-950 dark:border-amber-700/60 dark:bg-amber-950/50 dark:text-amber-200' : 'border-[var(--border)] bg-[var(--mint-100)] text-[var(--foreground)]' }}">
                        Active: {{ $activeCount }} / {{ $maxActive }}
                    </span>
                    <span class="rounded-md border border-[var(--border)] bg-[var(--mint-100)] px-3 py-1 font-mono text-xs font-bold text-[var(--foreground)] tabular-nums">
                        {{ $availableList->count() }} Open
                    </span>
                </div>
            </div>

            @if($canAct && $atJobCap)
                <div class="rounded-lg border border-amber-300 bg-amber-50/95 dark:border-amber-700/60 dark:bg-amber-950/40 px-4 py-3 text-xs font-semibold text-amber-950 dark:text-amber-100 flex items-center gap-2.5">
                    <i class="fa-solid fa-triangle-exclamation text-amber-700 dark:text-amber-400 shrink-0"></i>
                    <span>Active job limit reached ({{ $activeCount }} / {{ $maxActive }}). Complete or release an active trip before accepting a new job.</span>
                </div>
            @endif

            @if($availableList->isEmpty())
                <div class="rounded-lg border border-dashed border-[var(--border)] bg-[var(--mint-100)]/60 p-6 text-center">
                    <p class="text-xs font-semibold text-[var(--muted-foreground)]">No unassigned pickup or return jobs waiting right now.</p>
                </div>
            @else
                <div class="grid grid-cols-1 xl:grid-cols-2 gap-4">
                    @foreach($availableList as $job)
                        @php
                            $req = $job->repairRequest ?? $job->repairJob?->repairRequest;
                            $shop = $job->repairJob?->shop ?? $req?->requestedShop;
                            $isReturn = strtoupper((string) $job->direction) === 'TO_CUSTOMER';
                            $isExpress = strtoupper((string) $job->type) === 'EXPRESS';
                            $isPartsDelivery = strtoupper((string) ($job->shipment_purpose ?? '')) === 'PARTS_DELIVERY';
                        @endphp
                        <article class="meramot-console-tile p-4 flex flex-col justify-between gap-4 min-w-0">
                            <div class="space-y-3 min-w-0">
                                <div class="flex flex-wrap items-start justify-between gap-2">
                                    <div class="flex flex-wrap items-center gap-1.5 min-w-0">
                                        <span class="rounded px-2.5 py-0.5 text-[10px] font-bold border {{ $isReturn ? 'bg-sky-50 text-sky-900 border-sky-200' : 'bg-[var(--card)] text-[var(--foreground)] border-[var(--border)]' }}">
                                            {{ $isReturn ? ($isPartsDelivery ? 'Store → Customer' : 'Shop → Customer') : 'Customer → Shop' }}
                                        </span>
                                        @if($isPartsDelivery)
                                            <span class="rounded px-2 py-0.5 text-[10px] font-bold border bg-sky-50 text-sky-900 border-sky-200">Parts Delivery</span>
                                        @endif
                                        @if($job->is_cod && !$job->cod_collected_at)
                                            <span class="rounded px-2 py-0.5 text-[10px] font-bold border bg-amber-100 text-amber-950 border-amber-300 tabular-nums">COLLECT COD: ৳{{ number_format((float) ($job->cod_amount ?? 0), 2) }}</span>
                                        @elseif(!$job->is_cod)
                                            <span class="rounded px-2 py-0.5 text-[10px] font-bold border bg-emerald-100 text-emerald-900 border-emerald-300">PREPAID ONLINE</span>
                                        @else
                                            <span class="rounded px-2 py-0.5 text-[10px] font-bold border bg-emerald-50 text-emerald-900 border-emerald-300 tabular-nums">COD COLLECTED: ৳{{ number_format((float) ($job->cod_amount ?? 0), 2) }}</span>
                                        @endif
                                        <span class="rounded px-2 py-0.5 text-[10px] font-bold border {{ $isExpress ? 'bg-amber-100 text-amber-900 border-amber-300' : 'bg-[var(--card)] text-[var(--muted-foreground)] border-[var(--border)]' }}">
                                            {{ $isExpress ? 'Express' : 'Standard' }}
                                        </span>
                                        @if($job->tracking_code)
                                            <span class="font-mono text-[11px] text-[var(--muted-foreground)]">{{ $job->tracking_code }}</span>
                                        @endif
                                    </div>
                                    <div class="text-right shrink-0">
                                        <span class="rounded bg-emerald-100 border border-emerald-300 px-2.5 py-0.5 text-xs font-mono font-semibold text-emerald-900 tabular-nums">
                                            BDT {{ number_format((float) ($job->fee ?? 120), 0) }}
                                        </span>
                                        @if($job->distance_km)
                                            <p class="mt-0.5 text-[10px] font-semibold text-[var(--muted-foreground)] tabular-nums">{{ number_format((float) $job->distance_km, 1) }} km est.</p>
                                        @endif
                                    </div>
                                </div>

                                <div class="min-w-0">
                                    <h3 class="text-sm font-bold text-[var(--foreground)] break-words">
                                        {{ $req?->title ?? ('Delivery Task #' . $job->id) }}
                                    </h3>
                                    @if($shop?->name)
                                        <p class="text-xs text-[var(--muted-foreground)] mt-0.5 break-words">{{ $isPartsDelivery ? 'Store' : 'Workshop' }}: {{ $shop->name }}</p>
                                    @endif
                                </div>

                                <div class="rounded-md border border-[var(--border)] bg-[var(--card)] p-3 space-y-1.5 text-xs text-[var(--muted-foreground)]">
                                    <p class="break-words"><strong class="text-[var(--foreground)]">Pickup:</strong> {{ $job->pickup_address }}</p>
                                    <p class="break-words"><strong class="text-[var(--foreground)]">Dropoff:</strong> {{ $job->dropoff_address }}</p>
                                </div>
                            </div>

                            <div class="flex flex-wrap items-center justify-between gap-2 pt-1">
                                @if($canAct)
                                    @if($atJobCap)
                                        <div class="flex-1 min-w-[160px] space-y-1">
                                            <button type="button" disabled aria-disabled="true" class="meramot-btn-primary w-full min-h-[40px] opacity-50 cursor-not-allowed">
                                                Accept Job (Max {{ $maxActive }} Active)
                                            </button>
                                        </div>
                                    @else
                                        <form method="POST" action="/delivery/jobs/{{ $job->id }}/claim" class="flex-1 min-w-[140px]">
                                            @csrf
                                            <button type="submit" class="meramot-btn-primary w-full min-h-[40px]">
                                                Accept Job
                                            </button>
                                        </form>
                                    @endif
                                @else
                                    <span class="text-[11px] font-semibold text-[var(--muted-foreground)]">Courier sign-in required to accept</span>
                                @endif

                                @if($canAct)
                                    <a href="/delivery/order/{{ $job->id }}" class="meramot-btn-secondary min-h-[40px] px-3.5">
                                        Details
                                    </a>
                                @endif
                            </div>
                        </article>
                    @endforeach
                </div>
            @endif
        </section>
    @endif

    <!-- Section 2: Active Assigned Tasks & Milestone Synchronization -->
    @if(in_array($currentTab, ['all', 'active'], true))
        <section class="meramot-panel p-4 sm:p-6 space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 class="text-base sm:text-lg font-bold tracking-tight text-[var(--foreground)]">Active Tasks &amp; Milestone Sync</h2>
                    <p class="text-xs text-[var(--muted-foreground)]">Update custody status from Pickup Scheduled through At Shop, Out for Delivery, and Delivered.</p>
                </div>
                <span class="rounded-md border border-[var(--border)] bg-[var(--mint-100)] px-3 py-1 font-mono text-xs font-bold text-[var(--foreground)] tabular-nums">
                    Active: {{ $activeCount }} / {{ $maxActive }}
                </span>
            </div>

            @if($activeList->isEmpty())
                <div class="rounded-lg border border-dashed border-[var(--border)] bg-[var(--mint-100)]/60 p-6 text-center space-y-3">
                    <p class="text-xs font-semibold text-[var(--muted-foreground)]">No active deliveries assigned to your account right now.</p>
                    <a href="/delivery/earnings" class="meramot-btn-secondary min-h-[40px]">
                        <i class="fa-solid fa-wallet"></i>
                        <span>View Earnings Ledger</span>
                    </a>
                </div>
            @else
                <div class="grid grid-cols-1 xl:grid-cols-2 gap-4">
                    @foreach($activeList as $active)
                        @php
                            $req = $active->repairRequest ?? $active->repairJob?->repairRequest;
                            $shop = $active->repairJob?->shop ?? $req?->requestedShop;
                            $cust = $req?->customer;
                            $isReturn = strtoupper((string) $active->direction) === 'TO_CUSTOMER';
                            $isPartsDelivery = strtoupper((string) ($active->shipment_purpose ?? '')) === 'PARTS_DELIVERY';
                            $milestoneLabel = DeliveryLifecycleService::milestoneLabel($active);
                            $stages = DeliveryLifecycleService::canonicalStages($active);
                            $nextAction = DeliveryLifecycleService::nextQueueAction($active);
                            $delayInfo = $delayMap[$active->id] ?? (method_exists(DeliveryLifecycleService::class, 'delayInfo') ? DeliveryLifecycleService::delayInfo($active) : null);
                            $statusUpper = strtoupper((string) $active->status);
                            $requiresCodConfirm = $active->is_cod && !$active->cod_collected_at && strtoupper((string) ($nextAction['target'] ?? '')) === 'DELIVERED';
                            $badgeClass = match ($statusUpper) {
                                'IN_TRANSIT', 'PICKED_UP' => 'bg-sky-100 text-sky-900 border-sky-300',
                                'DISPATCHED', 'SCHEDULED' => 'bg-amber-100 text-amber-900 border-amber-300',
                                default => 'bg-[var(--card)] text-[var(--foreground)] border-[var(--border)]',
                            };
                        @endphp
                        <article class="meramot-console-tile border-l-4 border-l-[var(--accent-dark)] p-4 space-y-3.5 min-w-0">
                            <div class="flex flex-wrap items-start justify-between gap-2">
                                <div class="flex flex-wrap items-center gap-1.5 min-w-0">
                                    <span class="rounded px-2.5 py-0.5 text-[10px] font-bold border {{ $isReturn ? 'bg-sky-50 text-sky-900 border-sky-200' : 'bg-[var(--card)] text-[var(--foreground)] border-[var(--border)]' }}">
                                        {{ $isPartsDelivery ? 'Parts Delivery' : ($isReturn ? 'Return Delivery' : 'Inbound Pickup') }}
                                    </span>
                                    @if($active->is_cod && !$active->cod_collected_at)
                                        <span class="rounded px-2 py-0.5 text-[10px] font-bold border bg-amber-100 text-amber-950 border-amber-300 tabular-nums">COLLECT COD: ৳{{ number_format((float) ($active->cod_amount ?? 0), 2) }}</span>
                                    @elseif(!$active->is_cod)
                                        <span class="rounded px-2 py-0.5 text-[10px] font-bold border bg-emerald-100 text-emerald-900 border-emerald-300">PREPAID ONLINE</span>
                                    @else
                                        <span class="rounded px-2 py-0.5 text-[10px] font-bold border bg-emerald-50 text-emerald-900 border-emerald-300 tabular-nums">COD COLLECTED: ৳{{ number_format((float) ($active->cod_amount ?? 0), 2) }}</span>
                                    @endif
                                    @if($active->tracking_code)
                                        <span class="font-mono text-[11px] font-semibold text-[var(--muted-foreground)]">{{ $active->tracking_code }}</span>
                                    @endif
                                </div>
                                <div class="flex flex-wrap items-center gap-1.5 shrink-0">
                                    @if(!empty($delayInfo))
                                        <span class="rounded border border-rose-300 bg-rose-100 dark:border-rose-700/60 dark:bg-rose-950/60 px-2.5 py-0.5 text-[11px] font-bold text-rose-900 dark:text-rose-200">
                                            <i class="fa-solid fa-clock mr-1"></i>{{ $delayInfo['label'] ?? 'Delayed' }}
                                        </span>
                                    @endif
                                    <span class="rounded border px-2.5 py-0.5 text-[11px] font-bold {{ $badgeClass }}">
                                        {{ $milestoneLabel }}
                                    </span>
                                </div>
                            </div>

                            @if(!empty($delayInfo))
                                <div class="rounded-md border border-rose-300 bg-rose-50/90 dark:border-rose-700/60 dark:bg-rose-950/40 px-3 py-2 text-[11px] font-semibold text-rose-900 dark:text-rose-200 flex items-center gap-2">
                                    <i class="fa-solid fa-triangle-exclamation text-rose-700 dark:text-rose-400 shrink-0"></i>
                                    <span>{{ $delayInfo['summary'] ?? 'Delayed in current stage — update handover or contact dispatch.' }}</span>
                                </div>
                            @endif

                            <div class="min-w-0">
                                <h3 class="text-sm font-bold text-[var(--foreground)] break-words">
                                    {{ $req?->title ?? ('Delivery Trip #' . $active->id) }}
                                </h3>
                                <p class="mt-0.5 text-xs text-[var(--muted-foreground)] break-words">
                                    @if($shop?->name)
                                        <span>{{ $shop->name }}</span>
                                    @endif
                                    @if($cust?->name)
                                        <span> &bull; {{ $cust->name }}</span>
                                    @endif
                                    <span> &bull; Fee: <strong class="text-[var(--foreground)] font-mono tabular-nums">BDT {{ number_format((float) ($active->fee ?? 0), 0) }}</strong></span>
                                </p>
                            </div>

                            <!-- 4-Step Canonical Milestone Bar -->
                            <div class="grid grid-cols-2 sm:grid-cols-4 xl:grid-cols-2 2xl:grid-cols-4 gap-1.5">
                                @foreach($stages as $stage)
                                    <div class="rounded-md border px-2.5 py-1.5 text-center {{ $stage['state'] === 'done' ? 'bg-emerald-50 border-emerald-200 text-emerald-900' : ($stage['state'] === 'current' ? 'bg-[var(--accent-dark)] border-[var(--accent-dark)] text-[var(--accent-foreground)]' : 'bg-[var(--card)] border-[var(--border)] text-[var(--muted-foreground)]') }}">
                                        <p class="text-[10px] font-bold leading-tight">{{ $stage['label'] }}</p>
                                    </div>
                                @endforeach
                            </div>

                            <!-- Addresses -->
                            <div class="rounded-md border border-[var(--border)] bg-[var(--card)] p-3 space-y-1 text-xs text-[var(--muted-foreground)]">
                                <p class="break-words"><strong class="text-[var(--foreground)]">Pickup:</strong> {{ $active->pickup_address }}</p>
                                <p class="break-words"><strong class="text-[var(--foreground)]">Dropoff:</strong> {{ $active->dropoff_address }}</p>
                            </div>

                            <!-- Inline Milestone Advance Form -->
                            @if($canAct && $nextAction)
                                <form method="POST" action="/delivery/jobs/{{ $active->id }}/milestone" class="rounded-md border border-[var(--border)] bg-[var(--card)] p-3 space-y-2.5">
                                    @csrf
                                    <input type="hidden" name="milestone" value="{{ $nextAction['target'] }}">

                                    @if($requiresCodConfirm)
                                        <input type="hidden" name="enforce_cod_gate" value="1">
                                        <label class="flex items-start gap-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-[11px] font-semibold text-amber-950 cursor-pointer">
                                            <input type="checkbox" name="cod_collected" value="1" required class="mt-0.5 h-4 w-4 rounded accent-amber-700 shrink-0">
                                            <span class="tabular-nums">I collected ৳{{ number_format((float) ($active->cod_amount ?? 0), 2) }} cash from customer</span>
                                        </label>
                                    @endif

                                    @if($nextAction['requires_otp'])
                                        <div class="flex flex-wrap items-center justify-between gap-2 text-[11px]">
                                            <span class="font-semibold text-[var(--foreground)]">{{ $nextAction['otp_prompt'] }}</span>
                                            @if($nextAction['demo_otp'] && (\App\Services\SandboxDemoService::isDevModeEnabled() || \App\Services\SandboxDemoService::isEnabled() || config('app.debug')))
                                                <details class="text-[11px]">
                                                    <summary class="cursor-pointer font-bold text-[var(--muted-foreground)] hover:text-[var(--foreground)]">Demo OTP Helper</summary>
                                                    <span class="ml-1 rounded bg-[var(--mint-100)] px-2 py-0.5 font-mono font-bold text-[var(--foreground)] border border-[var(--border)]">{{ $nextAction['demo_otp'] }}</span>
                                                </details>
                                            @endif
                                        </div>
                                        <div class="flex flex-col sm:flex-row gap-2">
                                            <input
                                                type="text"
                                                name="otp"
                                                inputmode="numeric"
                                                pattern="[0-9]{4}"
                                                data-digits-only
                                                maxlength="4"
                                                required
                                                placeholder="4-digit OTP"
                                                class="meramot-input w-full sm:w-44 min-w-[168px] text-center font-mono font-bold tracking-[0.2em] placeholder:tracking-normal min-h-[40px]"
                                            >
                                            <button type="submit" class="meramot-btn-primary flex-1 min-h-[40px]">
                                                {{ $nextAction['label'] }}
                                            </button>
                                        </div>
                                    @else
                                        <button type="submit" class="meramot-btn-primary w-full min-h-[40px]">
                                            {{ $nextAction['label'] }} &rarr;
                                        </button>
                                    @endif
                                </form>
                            @endif

                            @if($canAct)
                                <div class="flex flex-wrap items-center gap-2 pt-0.5">
                                    @if(in_array($statusUpper, ['SCHEDULED', 'DISPATCHED'], true))
                                        <form
                                            method="POST"
                                            action="/delivery/jobs/{{ $active->id }}/release"
                                            data-confirm-delete
                                            data-confirm-title="Release Trip to Open Pool?"
                                            data-confirm-item="{{ $req?->title ?? ('Delivery Trip #' . $active->id) }}"
                                            data-confirm-message="Releasing this trip removes your assignment and makes it available to other approved riders."
                                            data-confirm-cta="Release Trip"
                                        >
                                            @csrf
                                            <input type="hidden" name="reason" value="Courier released trip prior to pickup">
                                            <button type="submit" class="meramot-btn-secondary px-3 py-1.5 text-[11px] border-amber-300 bg-amber-50 text-amber-900 hover:bg-amber-100">
                                                Release to Pool
                                            </button>
                                        </form>
                                    @endif

                                    <details class="w-full">
                                        <summary class="cursor-pointer text-[11px] font-semibold text-rose-700 dark:text-rose-400 hover:underline">Report Field Exception</summary>
                                        <form method="POST" action="/delivery/jobs/{{ $active->id }}/exception" class="mt-2 flex flex-col sm:flex-row gap-2">
                                            @csrf
                                            <input type="text" name="reason" required minlength="5" maxlength="300" placeholder="Customer unreachable, road closure, address issue..." class="meramot-input flex-1 min-h-[38px]">
                                            <button type="submit" class="rounded-full bg-rose-700 px-4 py-1.5 text-xs font-bold text-white hover:bg-rose-800 transition min-h-[38px]">Send Alert</button>
                                        </form>
                                    </details>
                                </div>
                            @endif

                            <div class="flex flex-wrap items-center justify-between gap-2 pt-0.5 text-xs">
                                <a href="/delivery/order/{{ $active->id }}" class="font-bold text-[var(--accent-dark)] hover:underline">
                                    Trip Timeline &rarr;
                                </a>
                                <div class="flex items-center gap-3">
                                    @if($active->delivery_agent_id)
                                        <a href="{{ route('support.rider-chat.show', ['riderId' => $active->delivery_agent_id, 'delivery_job_id' => $active->id]) }}" class="meramot-btn-primary px-2.5 py-1 text-[11px]">
                                            <i class="fa-solid fa-comments"></i>
                                            <span>Chat</span>
                                        </a>
                                    @endif
                                    <a href="/tracking/{{ $active->id }}" class="font-semibold text-[var(--muted-foreground)] hover:text-[var(--foreground)] hover:underline">
                                        <i class="fa-solid fa-location-dot mr-1"></i>Route Map
                                    </a>
                                </div>
                            </div>
                        </article>
                    @endforeach
                </div>
            @endif
        </section>
    @endif

    <!-- Section 3: Completed Trips -->
    @if(in_array($currentTab, ['all', 'completed'], true) && ($currentTab === 'completed' || $completedList->isNotEmpty()))
        <section class="meramot-panel p-4 sm:p-6 space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 class="text-base sm:text-lg font-bold tracking-tight text-[var(--foreground)]">Completed Handovers</h2>
                    <p class="text-xs text-[var(--muted-foreground)]">
                        Verified completed trips and per-trip courier fee settlement status ({{ $feeSummary['settled'] ?? 0 }} settled, {{ $feeSummary['requested'] ?? 0 }} requested, {{ $feeSummary['unpaid'] ?? 0 }} unpaid).
                    </p>
                </div>
                <span class="rounded-md border border-[var(--border)] bg-[var(--mint-100)] px-3 py-1 font-mono text-xs font-bold text-[var(--foreground)] tabular-nums">
                    {{ $completedTotal }} Total
                </span>
            </div>

            @if($completedList->isEmpty())
                <div class="rounded-lg border border-dashed border-[var(--border)] bg-[var(--mint-100)]/60 p-6 text-center">
                    <p class="text-xs font-semibold text-[var(--muted-foreground)]">No completed delivery trips yet.</p>
                </div>
            @else
                <div class="divide-y divide-[var(--border)]">
                    @foreach($completedList as $done)
                        @php
                            $req = $done->repairRequest ?? $done->repairJob?->repairRequest;
                            $earningStatus = strtolower((string) ($done->riderEarning?->payout_status ?? 'unpaid'));
                            $earningLabel = match ($earningStatus) {
                                'settled' => 'Settled',
                                'requested' => 'Requested',
                                default => 'Unpaid',
                            };
                            $earningBadgeClass = match ($earningStatus) {
                                'settled' => 'bg-emerald-100 border-emerald-300 text-emerald-900',
                                'requested' => 'bg-sky-100 border-sky-300 text-sky-900',
                                default => 'bg-amber-100 border-amber-300 text-amber-950',
                            };
                        @endphp
                        <div class="py-3 flex flex-col sm:flex-row sm:items-center justify-between gap-2 text-xs">
                            <div class="min-w-0">
                                <p class="font-bold text-[var(--foreground)] break-words">{{ $req?->title ?? ('Delivery #' . $done->id) }}</p>
                                <p class="text-[var(--muted-foreground)] tabular-nums">
                                    {{ $done->tracking_code ?: ('Trip #' . $done->id) }}
                                    &bull; {{ DeliveryLifecycleService::milestoneLabel($done) }}
                                    @if($done->delivered_at)
                                        &bull; {{ BdTime::format($done->delivered_at) }}
                                    @endif
                                </p>
                            </div>
                            <div class="flex flex-wrap items-center gap-2 sm:gap-3 shrink-0">
                                <span class="rounded bg-emerald-100 border border-emerald-300 px-2.5 py-0.5 font-bold text-emerald-900">
                                    {{ DeliveryLifecycleService::milestoneLabel($done) }}
                                </span>
                                <span class="rounded border px-2.5 py-0.5 font-bold {{ $earningBadgeClass }}">
                                    Fee: {{ $earningLabel }}
                                </span>
                                <span class="font-mono font-semibold text-[var(--foreground)] tabular-nums">BDT {{ number_format((float) ($done->fee ?? 0), 0) }}</span>
                                <a href="/delivery/order/{{ $done->id }}" class="font-bold text-[var(--accent-dark)] hover:underline">View</a>
                            </div>
                        </div>
                    @endforeach
                </div>

                @if($completedList instanceof AbstractPaginator && $completedList->hasPages())
                    <div class="pt-3 border-t border-[var(--border)]">
                        {{ $completedList->links() }}
                    </div>
                @elseif($currentTab === 'all' && $completedTotal > 15)
                    <div class="pt-3 border-t border-[var(--border)] flex justify-end">
                        <a href="{{ request()->fullUrlWithQuery(['tab' => 'completed']) }}" class="meramot-btn-secondary min-h-[38px] text-xs font-bold">
                            View all {{ $completedTotal }} completed trips &rarr;
                        </a>
                    </div>
                @endif
            @endif
        </section>
    @endif
    </div>
</div>
@endsection
