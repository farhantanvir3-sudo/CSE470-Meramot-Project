@extends('delivery.layout')

@section('title', 'Delivery Dashboard | Meramot')

@section('content')
<div class="space-y-5 sm:space-y-6">
    <!-- Welcome Banner -->
    <section class="meramot-panel p-5 sm:p-6">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <div class="min-w-0">
                <p class="text-[11px] font-bold uppercase tracking-[0.14em] text-[var(--muted-foreground)]">Delivery Dashboard</p>
                <h1 class="mt-1 text-xl sm:text-2xl font-bold tracking-tight text-[var(--foreground)] leading-tight">
                    Welcome, {{ $user->name ?? $user->username ?? 'Partner' }}
                </h1>
                <p class="mt-1 text-xs sm:text-sm text-[var(--muted-foreground)]">
                    Track assigned orders, delivery status, and current earnings.
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-2 shrink-0">
                @if(($agent->registration_status ?? 'APPROVED') === 'APPROVED' && !empty($agent?->id))
                    <a href="{{ route('support.rider-chat.show', ['riderId' => $agent->id]) }}" class="meramot-btn-secondary min-h-[40px]">
                        <i class="fa-solid fa-comments"></i>
                        <span>Support Chat</span>
                    </a>
                @endif
                <a href="/delivery/map" class="meramot-btn-primary group min-h-[40px]">
                    <i class="fa-solid fa-map-location-dot transition-transform duration-200 group-hover:scale-110"></i>
                    <span>Delivery Map</span>
                </a>
            </div>
        </div>
    </section>

    @if(($agent->registration_status ?? 'APPROVED') !== 'APPROVED')
        <section class="meramot-panel p-5 sm:p-6">
            <h2 class="text-base sm:text-lg font-bold tracking-tight text-[var(--foreground)]">Account review in progress</h2>
            <p class="mt-2 text-xs sm:text-sm text-[var(--muted-foreground)]">
                Your rider profile is currently <span class="font-semibold text-[var(--foreground)]">{{ $agent->registration_status }}</span>. You can access order dashboard features after admin approval.
            </p>
        </section>
    @else
        <!-- 3 KPI Stat Cards -->
        <section class="grid gap-3.5 sm:gap-4 grid-cols-1 sm:grid-cols-2 xl:grid-cols-3">
            <a href="/delivery/jobs-queue?tab=active" class="meramot-console-tile group block p-4 sm:p-5 min-w-0">
                <div class="flex items-center justify-between gap-2">
                    <p class="text-xs font-semibold text-[var(--muted-foreground)]">Active deliveries</p>
                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-[12px] border border-[var(--border)] bg-[var(--mint-100)] text-[var(--accent-dark)]"><i class="fa-solid fa-motorcycle text-xs"></i></span>
                </div>
                <p class="mt-2 text-2xl sm:text-3xl font-bold text-[var(--foreground)] tabular-nums">{{ $activeCount }}</p>
                <span class="mt-1.5 inline-flex items-center gap-1 text-[11px] font-semibold text-[var(--accent-dark)] group-hover:underline">View active queue &rarr;</span>
            </a>
            <a href="/delivery/jobs-queue?tab=completed" class="meramot-console-tile group block p-4 sm:p-5 min-w-0">
                <div class="flex items-center justify-between gap-2">
                    <p class="text-xs font-semibold text-[var(--muted-foreground)]">Completed trips</p>
                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-[12px] border border-emerald-300/60 bg-emerald-100 text-emerald-800"><i class="fa-solid fa-circle-check text-xs"></i></span>
                </div>
                <p class="mt-2 text-2xl sm:text-3xl font-bold text-[var(--foreground)] tabular-nums">{{ $completedCount }}</p>
                <span class="mt-1.5 inline-flex items-center gap-1 text-[11px] font-semibold text-[var(--accent-dark)] group-hover:underline">View trip history &rarr;</span>
            </a>
            <a href="/delivery/earnings" class="meramot-console-tile group block p-4 sm:p-5 min-w-0 sm:col-span-2 xl:col-span-1">
                <div class="flex items-center justify-between gap-2">
                    <p class="text-xs font-semibold text-[var(--muted-foreground)]">Completed earnings</p>
                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-[12px] border border-amber-300/60 bg-amber-100 text-amber-800"><i class="fa-solid fa-wallet text-xs"></i></span>
                </div>
                <p class="mt-2 text-2xl xl:text-3xl font-bold text-[var(--foreground)] font-mono tabular-nums">BDT {{ number_format($completedEarnings, 2) }}</p>
                <span class="mt-1.5 inline-flex items-center gap-1 text-[11px] font-semibold text-[var(--accent-dark)] group-hover:underline">Open earnings ledger &rarr;</span>
            </a>
        </section>

        @if(($openPoolCount ?? 0) > 0)
            <section class="meramot-panel p-5 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div class="min-w-0 space-y-1">
                    <div class="flex items-center gap-2">
                        <span class="inline-flex h-2 w-2 rounded-full bg-emerald-600 dark:bg-emerald-400"></span>
                        <p class="text-[11px] font-bold uppercase tracking-[0.14em] text-emerald-800 dark:text-emerald-300">Open Job Queue</p>
                    </div>
                    <h2 class="text-base font-bold tracking-tight text-[var(--foreground)]">
                        {{ $openPoolCount }} unassigned {{ $openPoolCount === 1 ? 'task ready' : 'tasks ready' }} for pickup or return dispatch
                    </h2>
                    <p class="text-xs text-[var(--muted-foreground)]">Review route fees and accept jobs directly in the courier queue.</p>
                </div>
                <a href="/delivery/jobs-queue?tab=pool" class="meramot-btn-primary shrink-0 min-h-[40px] px-5">
                    <span>Open Job Queue</span>
                    <span>&rarr;</span>
                </a>
            </section>
        @endif

        <!-- Delivery Queue -->
        <section class="meramot-panel p-4 sm:p-6">
            <div class="mb-5 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div>
                    <h2 class="text-base sm:text-lg font-bold tracking-tight text-[var(--foreground)]">Delivery Queue</h2>
                    <p class="text-xs text-[var(--muted-foreground)]">Switch between active and all assigned deliveries</p>
                </div>

                <div class="flex flex-wrap items-center gap-2.5">
                    <div class="inline-flex rounded-full border border-[var(--border)] bg-[var(--mint-100)] p-1 text-xs font-bold">
                        <a
                            href="/delivery?view=ACTIVE"
                            class="rounded-full px-3.5 py-1.5 transition tabular-nums {{ $viewMode === 'ACTIVE' ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] shadow-sm' : 'text-[var(--muted-foreground)] hover:text-[var(--foreground)]' }}"
                        >
                            Active ({{ $activeCount }})
                        </a>
                        <a
                            href="/delivery?view=ASSIGNED"
                            class="rounded-full px-3.5 py-1.5 transition tabular-nums {{ $viewMode === 'ASSIGNED' ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] shadow-sm' : 'text-[var(--muted-foreground)] hover:text-[var(--foreground)]' }}"
                        >
                            All Assigned ({{ $deliveries->count() }})
                        </a>
                    </div>

                    <a href="/delivery/map" class="text-xs sm:text-sm font-semibold text-[var(--accent-dark)] hover:underline ml-1">
                        Open delivery map &rarr;
                    </a>
                </div>
            </div>

            @if($visibleDeliveries->isEmpty())
                <div class="rounded-lg border border-dashed border-[var(--border)] bg-[var(--mint-100)]/60 p-8 text-center">
                    <p class="text-sm font-semibold text-[var(--muted-foreground)]">
                        {{ $viewMode === 'ACTIVE' ? 'No active deliveries right now.' : 'No deliveries assigned yet.' }}
                    </p>
                </div>
            @else
                <div class="space-y-3">
                    @foreach($visibleDeliveries as $d)
                        @php
                            $req = $d->repairRequest ?? $d->repairJob?->repairRequest;
                            $shop = $d->repairJob?->shop ?? $req?->requestedShop;
                            $title = $req?->title ?? ('Delivery Order #' . $d->id);
                            $isPartsDelivery = strtoupper((string) ($d->shipment_purpose ?? '')) === 'PARTS_DELIVERY';
                            $statusUpper = strtoupper((string) $d->status);
                            $delayInfo = ($delayByJobId ?? [])[$d->id] ?? (method_exists(\App\Services\DeliveryLifecycleService::class, 'delayInfo') ? \App\Services\DeliveryLifecycleService::delayInfo($d) : null);
                            $badgeClass = match ($statusUpper) {
                                'DELIVERED' => 'bg-emerald-100 text-emerald-900 border-emerald-300',
                                'IN_TRANSIT', 'PICKED_UP' => 'bg-sky-100 text-sky-900 border-sky-300',
                                'DISPATCHED', 'SCHEDULED' => 'bg-amber-100 text-amber-900 border-amber-300',
                                default => 'bg-[var(--card)] text-[var(--foreground)] border-[var(--border)]',
                            };
                        @endphp
                        <div class="meramot-console-tile group p-4">
                            <a href="/delivery/order/{{ $d->id }}" class="block">
                                <div class="flex items-start justify-between gap-3">
                                    <div class="min-w-0 flex-1">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <p class="break-words text-sm font-bold text-[var(--foreground)]">{{ $title }}</p>
                                            @if($d->tracking_code)
                                                <span class="font-mono text-[11px] text-[var(--muted-foreground)]">({{ $d->tracking_code }})</span>
                                            @endif
                                            @if($isPartsDelivery)
                                                <span class="rounded border border-sky-200 bg-sky-50 px-2 py-0.5 text-[10px] font-bold text-sky-900">Parts Delivery</span>
                                            @endif
                                            @if($d->is_cod && !$d->cod_collected_at)
                                                <span class="rounded border border-amber-300 bg-amber-100 px-2 py-0.5 text-[10px] font-bold text-amber-950 tabular-nums">COLLECT COD: ৳{{ number_format((float) ($d->cod_amount ?? 0), 2) }}</span>
                                            @elseif(!$d->is_cod)
                                                <span class="rounded border border-emerald-300 bg-emerald-100 px-2 py-0.5 text-[10px] font-bold text-emerald-900">PREPAID ONLINE</span>
                                            @else
                                                <span class="rounded border border-emerald-300 bg-emerald-50 px-2 py-0.5 text-[10px] font-bold text-emerald-900 tabular-nums">COD COLLECTED: ৳{{ number_format((float) ($d->cod_amount ?? 0), 2) }}</span>
                                            @endif
                                        </div>
                                        <p class="mt-1 text-xs font-medium text-[var(--muted-foreground)] break-words">
                                            {{ strtoupper((string) $d->direction) === 'TO_SHOP' ? 'Customer to ' . ($isPartsDelivery ? 'store' : 'shop') : ($isPartsDelivery ? 'Store' : 'Shop') . ' to customer' }}
                                            @if($shop?->name)
                                                &bull; <span class="font-semibold text-[var(--foreground)]">{{ $shop->name }}</span>
                                            @endif
                                        </p>
                                        <p class="mt-1.5 text-xs text-[var(--muted-foreground)] break-words">
                                            <span class="font-semibold text-[var(--foreground)]">Pickup:</span> {{ $d->pickup_address }}
                                            <span class="mx-1.5">&rarr;</span>
                                            <span class="font-semibold text-[var(--foreground)]">Dropoff:</span> {{ $d->dropoff_address }}
                                        </p>
                                    </div>
                                    <div class="flex flex-col items-end gap-1 shrink-0">
                                        <div class="flex flex-wrap items-center justify-end gap-1.5">
                                            @if(!empty($delayInfo))
                                                <span class="rounded border border-rose-300 bg-rose-100 dark:border-rose-700/60 dark:bg-rose-950/60 px-2 py-0.5 text-[10px] font-bold text-rose-900 dark:text-rose-200">
                                                    <i class="fa-solid fa-clock mr-1"></i>{{ $delayInfo['label'] ?? 'Delayed' }}
                                                </span>
                                            @endif
                                            <span class="rounded border px-2.5 py-1 text-[11px] font-bold {{ $badgeClass }}">
                                                {{ $d->milestone_label }}
                                            </span>
                                        </div>
                                        <span class="font-mono text-[10px] font-semibold text-[var(--muted-foreground)]">
                                            {{ $statusUpper }}
                                        </span>
                                    </div>
                                </div>
                            </a>
                            <div class="mt-3 pt-2.5 border-t border-[var(--border)] flex flex-wrap items-center justify-between gap-2 text-xs text-[var(--muted-foreground)]">
                                <div class="flex flex-wrap items-center gap-2">
                                    <p class="font-semibold text-[var(--foreground)] font-mono tabular-nums">Fee: BDT {{ number_format((float) ($d->fee ?? 0), 2) }}</p>
                                    @if($d->delivered_at || $d->updated_at)
                                        <span class="text-[11px] tabular-nums">&bull; {{ \App\Support\BdTime::format($d->delivered_at ?? $d->updated_at) }}</span>
                                    @endif
                                </div>
                                <div class="flex items-center gap-3">
                                    @if($d->delivery_agent_id && in_array($statusUpper, ['PENDING', 'SCHEDULED', 'DISPATCHED', 'PICKED_UP', 'IN_TRANSIT'], true))
                                        <a href="{{ route('support.rider-chat.show', ['riderId' => $d->delivery_agent_id, 'delivery_job_id' => $d->id]) }}" class="meramot-btn-primary px-2.5 py-1 text-[11px]">
                                            <i class="fa-solid fa-comments"></i>
                                            <span>Chat</span>
                                        </a>
                                    @endif
                                    <a href="/delivery/order/{{ $d->id }}" class="font-bold text-[var(--accent-dark)] hover:underline">View details &rarr;</a>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </section>
    @endif
</div>
@endsection
