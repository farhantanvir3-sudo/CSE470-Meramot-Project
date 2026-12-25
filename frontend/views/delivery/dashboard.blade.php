@extends('delivery.layout')

@section('title', 'Delivery Dashboard | Meramot')

@section('content')
<div class="space-y-6">
    <!-- Welcome Banner -->
    <section class="rounded-lg border border-[#d9e5d5] bg-white p-6 shadow-sm">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <div>
                <p class="text-xs font-semibold uppercase tracking-wide text-[#163625]/65">Delivery Dashboard</p>
                <h1 class="mt-1 text-2xl font-semibold text-[#163625]">
                    Welcome, {{ $user->name ?? $user->username ?? 'Partner' }}
                </h1>
                <p class="mt-1.5 text-sm text-[#163625]/70">
                    Track assigned orders, delivery status, and current earnings in one place.
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                @if(($agent->registration_status ?? 'APPROVED') === 'APPROVED' && !empty($agent?->id))
                    <a href="{{ route('support.rider-chat.show', ['riderId' => $agent->id]) }}" class="inline-flex items-center gap-2 rounded-md border border-[#c8dac2] bg-[#f3faf0] px-4 py-2.5 text-xs font-bold text-[#163625] shadow-sm transition hover:bg-[#e3f2dd]">
                        <i class="fa-solid fa-comments"></i>
                        <span>Support Chat</span>
                    </a>
                @endif
                <a href="/delivery/map" class="group inline-flex items-center gap-2 rounded-md bg-[#163625] px-4 py-2.5 text-xs font-bold text-[#E4FCD5] shadow-sm transition-all duration-200 hover:bg-[#1d4630] hover:shadow-md">
                    <i class="fa-solid fa-map-location-dot transition-transform duration-200 group-hover:scale-110"></i>
                    <span>Delivery Map</span>
                </a>
            </div>
        </div>
    </section>

    @if(($agent->registration_status ?? 'APPROVED') !== 'APPROVED')
        <section class="rounded-lg border border-[#d9e5d5] bg-white p-6">
            <h2 class="text-lg font-bold text-[#163625]">Account review in progress</h2>
            <p class="mt-2 text-sm text-[#163625]/75">
                Your rider profile is currently <span class="font-semibold">{{ $agent->registration_status }}</span>. You can access order dashboard features after admin approval.
            </p>
        </section>
    @else
        <!-- 3 KPI Stat Cards -->
        <section class="grid gap-4 grid-cols-1 sm:grid-cols-2 xl:grid-cols-3">
            <div class="rounded-lg border border-[#d9e5d5] bg-white p-5 shadow-sm min-w-0">
                <div class="flex items-center justify-between gap-2">
                    <p class="text-xs font-semibold text-[#163625]/65">Active deliveries</p>
                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-[#eef4ea] text-[#163625]"><i class="fa-solid fa-motorcycle text-xs"></i></span>
                </div>
                <p class="mt-2 text-3xl font-semibold text-[#163625]">{{ $activeCount }}</p>
            </div>
            <div class="rounded-lg border border-[#d9e5d5] bg-white p-5 shadow-sm min-w-0">
                <div class="flex items-center justify-between gap-2">
                    <p class="text-xs font-semibold text-[#163625]/65">Completed trips</p>
                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-emerald-100 text-emerald-800"><i class="fa-solid fa-circle-check text-xs"></i></span>
                </div>
                <p class="mt-2 text-3xl font-semibold text-[#163625]">{{ $completedCount }}</p>
            </div>
            <div class="rounded-lg border border-[#d9e5d5] bg-white p-5 shadow-sm min-w-0 sm:col-span-2 xl:col-span-1">
                <div class="flex items-center justify-between gap-2">
                    <p class="text-xs font-semibold text-[#163625]/65">Completed earnings</p>
                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-amber-100 text-amber-800"><i class="fa-solid fa-wallet text-xs"></i></span>
                </div>
                <p class="mt-2 text-2xl xl:text-3xl font-semibold text-[#163625]">BDT {{ number_format($completedEarnings, 2) }}</p>
            </div>
        </section>

        @if(($openPoolCount ?? 0) > 0)
            <section class="rounded-lg border border-[#c8dac2] bg-white p-5 shadow-sm flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                <div class="min-w-0 space-y-1">
                    <div class="flex items-center gap-2">
                        <span class="inline-flex h-2 w-2 rounded-full bg-emerald-600"></span>
                        <p class="text-xs font-bold uppercase tracking-wider text-emerald-800">Open Job Queue</p>
                    </div>
                    <h2 class="text-base font-semibold text-[#163625]">
                        {{ $openPoolCount }} unassigned {{ $openPoolCount === 1 ? 'task ready' : 'tasks ready' }} for pickup or return dispatch
                    </h2>
                    <p class="text-xs text-[#163625]/70">Review route fees and accept jobs directly in the courier queue.</p>
                </div>
                <a href="/delivery/jobs-queue?tab=pool" class="shrink-0 inline-flex items-center justify-center gap-2 rounded-md bg-[#163625] px-5 py-2.5 text-xs font-bold text-[#E4FCD5] hover:opacity-90 transition">
                    <span>Open Job Queue</span>
                    <span>&rarr;</span>
                </a>
            </section>
        @endif

        <!-- Delivery Queue -->
        <section class="rounded-lg border border-[#d9e5d5] bg-white p-4 sm:p-6 shadow-sm">
            <div class="mb-5 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div>
                    <h2 class="text-lg font-bold text-[#163625]">Delivery Queue</h2>
                    <p class="text-xs text-[#163625]/70">Switch between active and all assigned deliveries</p>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <div class="inline-flex rounded-full border border-[#d9e5d5] bg-[#f3faf0] p-1 text-xs font-bold">
                        <a
                            href="/delivery?view=ACTIVE"
                            class="rounded-md px-3.5 py-1.5 transition {{ $viewMode === 'ACTIVE' ? 'bg-[#163625] text-[#E4FCD5]' : 'text-[#163625]/75 hover:text-[#163625]' }}"
                        >
                            Active ({{ $activeCount }})
                        </a>
                        <a
                            href="/delivery?view=ASSIGNED"
                            class="rounded-md px-3.5 py-1.5 transition {{ $viewMode === 'ASSIGNED' ? 'bg-[#163625] text-[#E4FCD5]' : 'text-[#163625]/75 hover:text-[#163625]' }}"
                        >
                            All Assigned ({{ $deliveries->count() }})
                        </a>
                    </div>

                    <a href="/delivery/map" class="text-xs sm:text-sm font-semibold text-[#163625] hover:underline ml-1">
                        Open delivery map &rarr;
                    </a>
                </div>
            </div>

            @if($visibleDeliveries->isEmpty())
                <div class="rounded-lg border border-dashed border-[#d9e5d5] bg-[#f8fbf6] p-8 text-center">
                    <p class="text-sm font-semibold text-[#163625]/70">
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
                            $badgeClass = match ($statusUpper) {
                                'DELIVERED' => 'bg-emerald-100 text-emerald-900 border-emerald-300',
                                'IN_TRANSIT', 'PICKED_UP' => 'bg-sky-100 text-sky-900 border-sky-300',
                                'DISPATCHED', 'SCHEDULED' => 'bg-amber-100 text-amber-900 border-amber-300',
                                default => 'bg-white text-[#163625] border-[#d9e5d5]',
                            };
                        @endphp
                        <div class="group rounded-lg border border-[#d9e5d5] bg-[#f8fbf6] p-4 shadow-sm transition-all duration-200 hover:bg-[#eef4ea] hover:border-[#214c34] hover:shadow-md">
                            <a href="/delivery/order/{{ $d->id }}" class="block">
                                <div class="flex items-start justify-between gap-3">
                                    <div class="min-w-0 flex-1">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <p class="break-words text-sm font-bold text-[#163625]">{{ $title }}</p>
                                            @if($d->tracking_code)
                                                <span class="font-mono text-[11px] text-[#163625]/60">({{ $d->tracking_code }})</span>
                                            @endif
                                            @if($isPartsDelivery)
                                                <span class="rounded border border-sky-200 bg-sky-50 px-2 py-0.5 text-[10px] font-bold text-sky-900">Parts Delivery</span>
                                            @endif
                                            @if($d->is_cod && !$d->cod_collected_at)
                                                <span class="rounded border border-amber-300 bg-amber-100 px-2 py-0.5 text-[10px] font-bold text-amber-950">COLLECT COD: ৳{{ number_format((float) ($d->cod_amount ?? 0), 2) }}</span>
                                            @elseif(!$d->is_cod)
                                                <span class="rounded border border-emerald-300 bg-emerald-100 px-2 py-0.5 text-[10px] font-bold text-emerald-900">PREPAID ONLINE</span>
                                            @else
                                                <span class="rounded border border-emerald-300 bg-emerald-50 px-2 py-0.5 text-[10px] font-bold text-emerald-900">COD COLLECTED: ৳{{ number_format((float) ($d->cod_amount ?? 0), 2) }}</span>
                                            @endif
                                        </div>
                                        <p class="mt-1 text-xs font-medium text-[#163625]/75 break-words">
                                            {{ strtoupper((string) $d->direction) === 'TO_SHOP' ? 'Customer to ' . ($isPartsDelivery ? 'store' : 'shop') : ($isPartsDelivery ? 'Store' : 'Shop') . ' to customer' }}
                                            @if($shop?->name)
                                                &bull; <span class="font-semibold">{{ $shop->name }}</span>
                                            @endif
                                        </p>
                                        <p class="mt-1.5 text-xs text-[#163625]/65 break-words">
                                            <span class="font-semibold">Pickup:</span> {{ $d->pickup_address }}
                                            <span class="mx-1.5">&rarr;</span>
                                            <span class="font-semibold">Dropoff:</span> {{ $d->dropoff_address }}
                                        </p>
                                    </div>
                                    <div class="flex flex-col items-end gap-1 shrink-0">
                                        <span class="rounded-md px-2.5 py-1 text-[11px] font-bold border {{ $badgeClass }}">
                                            {{ $d->milestone_label }}
                                        </span>
                                        <span class="font-mono text-[10px] font-semibold text-[#163625]/55">
                                            {{ $statusUpper }}
                                        </span>
                                    </div>
                                </div>
                            </a>
                            <div class="mt-3 pt-2.5 border-t border-[#d9e5d5]/70 flex flex-wrap items-center justify-between gap-2 text-xs text-[#163625]/80">
                                <p class="font-semibold">Fee: BDT {{ number_format((float) ($d->fee ?? 0), 2) }}</p>
                                <div class="flex items-center gap-3">
                                    @if($d->delivery_agent_id && in_array($statusUpper, ['PENDING', 'SCHEDULED', 'DISPATCHED', 'PICKED_UP', 'IN_TRANSIT'], true))
                                        <a href="{{ route('support.rider-chat.show', ['riderId' => $d->delivery_agent_id, 'delivery_job_id' => $d->id]) }}" class="inline-flex items-center gap-1 rounded-md border border-[#163625] bg-[#163625] px-2.5 py-1 text-[11px] font-bold text-[#E4FCD5] hover:opacity-90 transition">
                                            <i class="fa-solid fa-comments"></i>
                                            <span>Chat</span>
                                        </a>
                                    @endif
                                    <a href="/delivery/order/{{ $d->id }}" class="font-bold text-[#163625] hover:underline">View details &rarr;</a>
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
