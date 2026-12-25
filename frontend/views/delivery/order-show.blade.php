@extends('delivery.layout')

@section('title', 'Delivery Order #' . $delivery->id . ' | Meramot')

@section('content')
@php
    $req = $delivery->repairRequest ?? $delivery->repairJob?->repairRequest;
    $shop = $delivery->repairJob?->shop ?? $req?->requestedShop;
    $cust = $req?->customer;
    $isPartsDelivery = strtoupper((string) ($delivery->shipment_purpose ?? '')) === 'PARTS_DELIVERY';
    $title = $req?->title ?? ('Delivery Order #' . $delivery->id);
    $deviceType = trim(($req?->brand ? $req->brand . ' ' : '') . ($req?->model_name ?: ($req?->device_type ?? ($isPartsDelivery ? 'Spare Parts Package' : 'Electronic Device'))));
    $shopName = $shop?->name ?? ($isPartsDelivery ? 'Meramot Partner Store' : 'Meramot Partner Service Center');
    $shopPhone = $shop?->phone ?: 'Not provided';
    $customerName = $cust?->name ?: 'Customer';
    $customerPhone = $req?->contact_phone ?: ($cust?->phone ?: 'Not provided');
    $requiresCodConfirm = $delivery->is_cod && !$delivery->cod_collected_at && strtoupper((string) ($nextStatus ?? '')) === 'DELIVERED';
@endphp

<div class="flex flex-col bg-white rounded-lg overflow-hidden shadow-sm border border-[#d9e5d5] relative">

    <!-- Top Action Bar -->
    <div class="p-4 sm:p-6 border-b border-[#e7efe2]">
        <div class="flex justify-between items-center gap-3">
            <a
                href="/delivery"
                class="group w-11 h-11 rounded-full bg-white flex items-center justify-center text-[#163625] border border-[#c8dac2] shadow-sm transition-all duration-200 hover:border-[#163625] hover:bg-[#163625] hover:text-[#E4FCD5] hover:shadow-md"
                title="Back to Delivery Dashboard"
                aria-label="Back to Delivery Dashboard"
            >
                <i class="fa-solid fa-arrow-left text-sm transition-transform duration-200 group-hover:-translate-x-0.5"></i>
            </a>
            <div class="bg-[#163625] text-[#E4FCD5] px-3.5 py-1.5 rounded-md text-xs font-bold font-mono">
                Delivery #{{ $delivery->tracking_code ?: $delivery->id }}
            </div>
        </div>

        <div class="mt-4 flex flex-wrap items-center gap-2.5">
            @if($delivery->delivery_agent_id && (int) $delivery->delivery_agent_id === (int) ($agent->id ?? 0))
                <a
                    href="{{ route('support.rider-chat.show', ['riderId' => $delivery->delivery_agent_id, 'delivery_job_id' => $delivery->id]) }}"
                    class="inline-flex items-center gap-2 rounded-xl border border-[#163625] bg-[#163625] px-3.5 py-2 text-xs font-bold text-[#E4FCD5] hover:opacity-90 transition"
                >
                    <i class="fa-solid fa-comments"></i>
                    <span>Trip Chat</span>
                </a>
            @elseif(!empty($agent?->id))
                <a
                    href="{{ route('support.rider-chat.show', ['riderId' => $agent->id]) }}"
                    class="inline-flex items-center gap-2 rounded-xl border border-[#d9e5d5] bg-[#eef4ea] px-3.5 py-2 text-xs font-bold text-[#163625] hover:bg-[#e3f2dd] transition"
                >
                    <i class="fa-solid fa-comments"></i>
                    <span>Support Chat</span>
                </a>
            @endif

            <a
                href="/support{{ $req?->id ? '?order_id=' . $req->id : '' }}"
                class="inline-flex items-center gap-2 rounded-xl border border-[#d9e5d5] bg-white px-3.5 py-2 text-xs font-bold text-[#163625] hover:bg-[#f8fbf6] transition"
            >
                <i class="fa-regular fa-comment-dots"></i>
                <span>Contact Support</span>
            </a>

            <a
                href="/tracking/{{ $delivery->id }}"
                class="inline-flex items-center gap-2 rounded-xl border border-[#d9e5d5] bg-[#f3faf0] px-3.5 py-2 text-xs font-bold text-[#163625] hover:bg-[#e3f2dd] transition"
            >
                <i class="fa-solid fa-location-crosshairs"></i>
                <span>Courier Tracking</span>
            </a>

            @if($delivery->delivery_agent_id && strtoupper((string) $delivery->status) !== 'DELIVERED')
                <form method="POST" action="/delivery/location/simulate" class="inline">
                    @csrf
                    <input type="hidden" name="delivery_job_id" value="{{ $delivery->id }}">
                    <button type="submit" class="inline-flex items-center gap-1.5 rounded-xl border border-emerald-300 bg-emerald-50 px-3.5 py-2 text-xs font-bold text-emerald-900 hover:bg-emerald-100 transition">
                        <i class="fa-solid fa-route"></i>
                        <span>Simulate Next GPS Waypoint</span>
                    </button>
                </form>
            @endif
        </div>
    </div>

    <!-- Main Body -->
    <div class="p-4 sm:p-6">
        <div class="mb-6 flex flex-col sm:flex-row sm:items-start justify-between gap-3">
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-2 mb-1">
                    @if($isPartsDelivery)
                        <span class="rounded border border-sky-200 bg-sky-50 px-2.5 py-0.5 text-[10px] font-bold text-sky-900">Parts Delivery</span>
                    @endif
                    @if($delivery->is_cod && !$delivery->cod_collected_at)
                        <span class="rounded border border-amber-300 bg-amber-100 px-2.5 py-0.5 text-[10px] font-bold text-amber-950">COLLECT COD: ৳{{ number_format((float) ($delivery->cod_amount ?? 0), 2) }}</span>
                    @elseif(!$delivery->is_cod)
                        <span class="rounded border border-emerald-300 bg-emerald-100 px-2.5 py-0.5 text-[10px] font-bold text-emerald-900">PREPAID ONLINE</span>
                    @else
                        <span class="rounded border border-emerald-300 bg-emerald-50 px-2.5 py-0.5 text-[10px] font-bold text-emerald-900">COD COLLECTED: ৳{{ number_format((float) ($delivery->cod_amount ?? 0), 2) }}</span>
                    @endif
                </div>
                <h1 class="text-xl md:text-2xl font-semibold text-[#163625] mb-1 break-words">{{ $title }}</h1>
                <p class="text-sm text-[#163625]/70">
                    {{ strtoupper((string) $delivery->direction) === 'TO_SHOP' ? 'Customer to ' . ($isPartsDelivery ? 'store' : 'service center') : ($isPartsDelivery ? 'Store to customer' : 'Service center to customer') }}
                </p>
            </div>
            <div class="sm:text-right shrink-0">
                <h3 class="text-2xl font-semibold text-emerald-700 whitespace-nowrap">BDT {{ number_format((float) ($delivery->fee ?? 0), 2) }}</h3>
                <span class="inline-block mt-1 text-[10px] uppercase font-bold tracking-wider text-[#163625] bg-[#eef4ea] border border-[#d9e5d5] px-2.5 py-0.5 rounded whitespace-nowrap">
                    {{ $canonicalLabel ?? $delivery->milestone_label }}
                </span>
            </div>
        </div>

        <!-- Device, Shop & Customer Card -->
        <div class="mb-6 rounded-lg border border-[#d9e5d5] bg-[#eef4ea] p-4">
            <div class="flex items-start gap-3.5">
                <div class="w-11 h-11 bg-white rounded-xl flex items-center justify-center shrink-0 border border-[#d9e5d5] text-[#163625]">
                    <i class="fa-solid fa-box-open text-lg"></i>
                </div>
                <div class="min-w-0 space-y-0.5 break-words">
                    <h4 class="font-bold text-[#163625]">{{ $deviceType }}</h4>
                    <p class="text-xs text-[#163625]/75"><strong>{{ $isPartsDelivery ? 'Store' : 'Shop' }}:</strong> {{ $shopName }}</p>
                    <p class="text-xs text-[#163625]/75"><strong>{{ $isPartsDelivery ? 'Store' : 'Shop' }} phone:</strong> {{ $shopPhone }}</p>
                    <p class="text-xs text-[#163625]/75"><strong>Customer:</strong> {{ $customerName }}</p>
                    <p class="text-xs text-[#163625]/75"><strong>Customer phone:</strong> {{ $customerPhone }}</p>
                </div>
            </div>
        </div>

        <!-- Pickup & Dropoff Cards -->
        <div class="grid gap-4 grid-cols-1 lg:grid-cols-2 mb-8">
            <div class="rounded-lg border border-[#d9e5d5] p-4 bg-white min-w-0">
                <div class="flex flex-wrap items-center justify-between gap-2 mb-1">
                    <p class="text-[10px] font-bold text-[#163625]/60 uppercase tracking-wider">Pickup</p>
                    @if($delivery->pickup_otp && (session('dev_mode', false) || config('app.debug')))
                        <details class="text-[11px]">
                            <summary class="cursor-pointer font-bold text-[#163625]/65 hover:text-[#163625]">Demo OTP</summary>
                            <span class="font-mono font-bold bg-[#eef4ea] text-[#163625] px-2 py-0.5 rounded border border-[#d9e5d5]">{{ $delivery->pickup_otp }}</span>
                        </details>
                    @endif
                </div>
                <p class="break-words text-sm font-semibold text-[#163625]">{{ $delivery->pickup_address }}</p>
            </div>

            <div class="rounded-lg border border-[#d9e5d5] p-4 bg-white min-w-0">
                <div class="flex flex-wrap items-center justify-between gap-2 mb-1">
                    <p class="text-[10px] font-bold text-[#163625]/60 uppercase tracking-wider">Dropoff</p>
                    @if($delivery->dropoff_otp && (session('dev_mode', false) || config('app.debug')))
                        <details class="text-[11px]">
                            <summary class="cursor-pointer font-bold text-[#163625]/65 hover:text-[#163625]">Demo OTP</summary>
                            <span class="font-mono font-bold bg-[#eef4ea] text-[#163625] px-2 py-0.5 rounded border border-[#d9e5d5]">{{ $delivery->dropoff_otp }}</span>
                        </details>
                    @endif
                </div>
                <p class="break-words text-sm font-semibold text-[#163625]">{{ $delivery->dropoff_address }}</p>
            </div>
        </div>

        <!-- 6-Step Milestone Flow -->
        <div class="mb-8 rounded-lg border border-[#d9e5d5] bg-[#f8fbf6] p-4 sm:p-5">
            <p class="mb-3 text-xs font-bold uppercase tracking-wider text-[#163625]/70">
                {{ strtoupper((string) $delivery->direction) === 'TO_SHOP' ? 'Inbound Pickup Milestones' : 'Return Delivery Milestones' }}
            </p>
            <div class="space-y-2">
                @foreach($flowSteps as $idx => $step)
                    @php
                        $isDoneOrCurrent = $currentStepIndex >= $idx;
                        $isCurrent = $currentStepIndex === $idx;
                        $stepTimestamp = $delivery->milestone_timestamps[$step['code']] ?? null;
                    @endphp
                    <div class="flex items-center gap-3 rounded-xl border {{ $isCurrent ? 'border-[#163625] bg-white shadow-sm' : 'border-[#d9e5d5] bg-white/85' }} px-3.5 py-2.5">
                        <span class="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-xs font-bold {{ $isDoneOrCurrent ? 'bg-[#163625] text-[#E4FCD5]' : 'bg-[#eef4ea] text-[#163625]/60' }}">
                            {{ $idx + 1 }}
                        </span>
                        <div class="flex-1 flex flex-wrap items-center justify-between gap-2 min-w-0">
                            <div class="min-w-0">
                                <p class="text-sm font-semibold {{ $isCurrent ? 'text-[#163625]' : 'text-[#163625]/75' }}">{{ $step['title'] }}</p>
                                <p class="text-[10px] font-bold font-mono text-[#163625]/50">
                                    {{ $step['code'] }}
                                    @if($stepTimestamp)
                                        &bull; {{ \Carbon\Carbon::parse($stepTimestamp)->format('M d, h:i A') }}
                                    @endif
                                </p>
                            </div>
                            @if($isCurrent)
                                <span class="rounded bg-emerald-100 px-2.5 py-0.5 text-[10px] font-bold text-emerald-800 border border-emerald-200 shrink-0">Current</span>
                            @elseif($currentStepIndex > $idx)
                                <i class="fa-solid fa-check text-emerald-700 text-xs shrink-0"></i>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        </div>

        <!-- Action Buttons -->
        <div class="flex flex-col sm:flex-row gap-3 items-stretch">
            <a
                href="/delivery/jobs-queue"
                class="sm:flex-1 text-center rounded-xl border border-[#d9e5d5] bg-white py-3 px-4 text-sm font-bold text-[#163625] hover:bg-[#f8fbf6] transition flex items-center justify-center"
            >
                Job Queue
            </a>

            @if(!$delivery->delivery_agent_id)
                <form method="POST" action="/delivery/jobs/{{ $delivery->id }}/claim" class="sm:flex-[2]">
                    @csrf
                    <input type="hidden" name="redirect_to" value="/delivery/order/{{ $delivery->id }}">
                    <button type="submit" class="w-full rounded-xl bg-[#163625] py-3 px-4 text-sm font-bold text-[#E4FCD5] hover:opacity-95 transition">
                        Accept Job
                    </button>
                </form>
            @elseif($nextStatus)
                @php
                    $queueNextAction = \App\Services\DeliveryLifecycleService::nextQueueAction($delivery);
                    $nextActionLabel = $queueNextAction['label'] ?? ('Advance to ' . $nextStatus);
                    $otpPromptLabel = $queueNextAction['otp_prompt'] ?? 'Enter 4-digit handover OTP';
                @endphp
                <form method="POST" action="/delivery/order/{{ $delivery->id }}/status" class="sm:flex-[2] space-y-2.5">
                    @csrf
                    @if($requiresCodConfirm)
                        <input type="hidden" name="enforce_cod_gate" value="1">
                        <label class="flex items-start gap-2 rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-xs font-semibold text-amber-950 cursor-pointer">
                            <input type="checkbox" name="cod_collected" value="1" required class="mt-0.5 h-4 w-4 rounded accent-amber-700 shrink-0">
                            <span>I collected ৳{{ number_format((float) ($delivery->cod_amount ?? 0), 2) }} cash from customer</span>
                        </label>
                    @endif
                    @if(!empty($requiresOtp))
                        <input type="hidden" name="require_otp" value="1">
                        <div class="space-y-1.5">
                            <div class="flex flex-wrap items-center justify-between gap-2 text-[11px] text-[#163625]/75">
                                <span class="font-semibold">{{ $otpPromptLabel }}</span>
                                @if(!empty($queueNextAction['demo_otp']) && (session('dev_mode', false) || config('app.debug')))
                                    <details class="text-[11px]">
                                        <summary class="cursor-pointer font-bold text-[#163625]/70 hover:text-[#163625]">Demo OTP Helper</summary>
                                        <span class="ml-1 rounded bg-[#eef4ea] px-2 py-0.5 font-mono font-bold text-[#163625] border border-[#d9e5d5]">{{ $queueNextAction['demo_otp'] }}</span>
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
                                    class="w-full sm:w-36 rounded-xl border border-[#c8dac2] bg-[#f8fbf6] px-3 py-3 text-center font-mono text-sm font-bold tracking-widest text-[#163625] outline-none focus:border-[#163625]"
                                >
                                <button type="submit" class="flex-1 rounded-xl bg-[#163625] py-3 px-4 text-sm font-bold text-[#E4FCD5] hover:opacity-95 transition">
                                    {{ $nextActionLabel }}
                                </button>
                            </div>
                        </div>
                    @else
                        <button type="submit" class="w-full rounded-xl bg-[#163625] py-3 px-4 text-sm font-bold text-[#E4FCD5] hover:opacity-95 transition">
                            {{ $nextActionLabel }} &rarr;
                        </button>
                    @endif
                </form>
            @else
                <button type="button" disabled class="sm:flex-[2] rounded-xl bg-[#163625]/50 py-3 px-4 text-sm font-bold text-[#E4FCD5] cursor-not-allowed">
                    Completed ({{ $canonicalLabel ?? $delivery->milestone_label }})
                </button>
            @endif
        </div>
    </div>
</div>
@endsection
