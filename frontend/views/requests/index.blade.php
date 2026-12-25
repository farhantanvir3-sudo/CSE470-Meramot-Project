{{--
=============================================================================
FEATURE R7: Customer "My Repair Requests & Direct Orders" Hub
=============================================================================
Assigned Member: Shanid Sajjatuz Islam [23201465]
Merged Dual-Path History View: Farhan Tanvir [22299179]
Controller: RepairRequestController@index
=============================================================================
--}}
@extends('layouts.app')

@section('title', 'My Repair Requests & Orders | Meramot')

@section('content')
@php
    $allCustWarranties = $customerWarranties ?? collect();
    $activeCustWarranties = $allCustWarranties->filter(fn ($w) => $w->isCurrentlyActive())->values();
    $expiredCustWarranties = $allCustWarranties->reject(fn ($w) => $w->isCurrentlyActive())->values();
@endphp
<div class="mx-auto max-w-6xl px-3 py-3 sm:px-4 sm:py-5 md:px-6 space-y-4 sm:space-y-6" x-data="{ lightboxPhoto: null }">

    <!-- Breadcrumb -->
    <div class="flex items-center gap-2 text-xs text-[var(--muted-foreground)]">
        <a href="/" class="hover:underline">Home</a>
        <span>/</span>
        <span class="font-semibold text-[var(--foreground)]">My Repair Requests &amp; Orders</span>
    </div>

    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 border-b border-[var(--border)] pb-4">
        <div>
            <h1 class="text-xl sm:text-2xl font-bold tracking-tight text-[var(--foreground)]">Track Your Repair Requests &amp; Orders</h1>
        </div>
        @php
            $isBannedViewer = auth()->check() && auth()->user()->isBanned();
        @endphp
        <div class="flex flex-wrap items-center gap-2 shrink-0">
            <a href="/packages/catalog" class="meramot-btn-secondary min-h-[40px] font-bold text-[var(--accent-dark)]">
                Fixed Packages
            </a>
            @if($isBannedViewer)
                <span class="inline-flex items-center gap-1.5 min-h-[40px] rounded-md border border-rose-300 bg-rose-50 px-4 py-2 text-xs font-bold text-rose-700">
                    <i class="fa-solid fa-ban text-[11px]"></i>
                    <span>New Requests Restricted</span>
                </span>
            @else
                <a href="/requests/create" class="meramot-btn-primary min-h-[40px] px-5 font-bold">
                    + Post New Repair Request
                </a>
            @endif
        </div>
    </div>

    <div data-live-region="customer-requests-list" class="space-y-4">
    <!-- Filter Pills -->
    <div class="flex items-center gap-2 overflow-x-auto no-scrollbar pb-1 sm:pb-0 sm:flex-wrap text-xs">
        @foreach([
            'ALL' => 'All Tickets',
            'BIDDING' => 'Open for Estimates',
            'DIRECT' => 'Direct Orders',
            'ACTIVE' => 'In Progress / Bench',
            'COMPLETED' => 'Past Orders (Completed)',
            'WARRANTY' => 'Active Warranties (' . $activeCustWarranties->count() . ')',
        ] as $filterKey => $filterLabel)
            <a
                href="/requests?filter={{ $filterKey }}"
                class="shrink-0 whitespace-nowrap min-h-[40px] tabular-nums {{ $statusFilter === $filterKey ? 'meramot-btn-primary' : 'meramot-btn-secondary' }}"
            >
                {{ $filterLabel }}
            </a>
        @endforeach
    </div>

    @if(session('success'))
        <div class="rounded-lg border border-emerald-400 dark:border-emerald-700/60 bg-emerald-50 dark:bg-emerald-950/40 px-4 py-3 text-xs font-bold text-emerald-900 dark:text-emerald-200 flex items-center gap-2 shadow-sm">
            <i class="fa-solid fa-circle-check text-emerald-700 dark:text-emerald-400"></i>
            <span>{{ session('success') }}</span>
        </div>
    @endif
    @if($errors->any())
        <div class="rounded-lg border border-rose-300 dark:border-rose-700/60 bg-rose-50 dark:bg-rose-950/40 px-4 py-3 text-xs text-rose-800 dark:text-rose-200 space-y-1 shadow-sm">
            @foreach($errors->all() as $err)
                <div class="font-semibold"><i class="fa-solid fa-circle-exclamation mr-1"></i>{{ $err }}</div>
            @endforeach
        </div>
    @endif

    @if(in_array($statusFilter, ['COMPLETED', 'WARRANTY'], true))
        <section id="warranty-period-section" class="meramot-panel p-4 sm:p-5 space-y-4">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2 border-b border-[var(--border)] pb-3">
                <div>
                    <span class="text-[10px] font-bold uppercase tracking-wider text-[var(--accent-dark)]">
                        <i class="fa-solid fa-shield-halved mr-1"></i>Active Warranty Period
                    </span>
                    <h2 class="text-base sm:text-lg font-bold text-[var(--foreground)]">
                        Warrantied Items from Your Completed Orders
                    </h2>
                    <p class="text-[11px] text-[var(--muted-foreground)] mt-0.5">
                        Claim warranty directly during an item's bounded coverage window. You can submit repeat claims with fault details &amp; photos; Meramot Admin assesses Refund, Replacement, or Free Repair.
                    </p>
                </div>
                <span class="rounded-full bg-emerald-100 dark:bg-emerald-950/60 border border-emerald-300 dark:border-emerald-700/50 px-3 py-1 text-[11px] font-bold text-emerald-900 dark:text-emerald-200 shrink-0 tabular-nums">
                    {{ $activeCustWarranties->count() }} Active Coverage
                </span>
            </div>

            @if($activeCustWarranties->isNotEmpty())
                <div class="space-y-3.5">
                    @foreach($activeCustWarranties as $aw)
                        @include('requests.partials.warranty-card', [
                            'w' => $aw,
                            'canActAsCustomer' => true,
                            'showOrderLink' => true,
                        ])
                    @endforeach
                </div>
            @else
                <div class="rounded-lg border border-dashed border-[var(--border)] bg-[var(--mint-100)]/60 p-5 text-center text-xs text-[var(--muted-foreground)]">
                    No active warranty periods on your completed orders right now. Completed orders carrying warranty coverage will appear here automatically.
                </div>
            @endif

            @if($statusFilter === 'WARRANTY' && $expiredCustWarranties->isNotEmpty())
                <div class="pt-3 border-t border-[var(--border)] space-y-3">
                    <div class="text-[11px] font-bold uppercase tracking-wider text-[var(--muted-foreground)]">
                        Past / Closed Warranties ({{ $expiredCustWarranties->count() }})
                    </div>
                    @foreach($expiredCustWarranties as $ew)
                        @include('requests.partials.warranty-card', [
                            'w' => $ew,
                            'canActAsCustomer' => false,
                            'showOrderLink' => true,
                        ])
                    @endforeach
                </div>
            @endif
        </section>
    @endif

    <!-- Requests List -->
    <div class="space-y-4">
        @forelse($requests as $req)
            @php
                $st = strtoupper($req->status ?? 'PENDING');
                $assignedShop = $req->repairJob?->shop ?? $req->requestedShop;
                $activeBidsCount = $req->bids->where('status', '!=', 'WITHDRAWN')->count();
                $lowestBid = $req->bids->where('status', '!=', 'WITHDRAWN')->min('proposed_cost');
                $reqPricing = ($req->quoted_final_amount || $req->repairJob?->final_quoted_amount)
                    ? \App\Services\OrderPricingEngine::forRepairRequest($req)
                    : null;
                $wfMeta = $req->workflowMeta($reqPricing);
                $payCtx = $req->paymentContext($reqPricing);
                $isPurePartReq = $req->isPureSparePartOrder();
                $installQuoteStatus = $reqPricing['installation_quote_status'] ?? null;
                $hasInstallQuoteAction = $st === 'PENDING' && in_array($installQuoteStatus, ['QUOTED', 'UNAVAILABLE'], true);
                $cleanTitle = preg_replace('/\s+Direct Service Booking\s*[—–-]\s*/i', ' — ', (string) ($req->title ?? ''));
                $cleanTitle = trim($cleanTitle !== '' ? $cleanTitle : (string) ($req->title ?? $wfMeta['entity_label']));
                $displayHeading = ($isPurePartReq || ($req->source ?? '') === 'DIRECT_SERVICE')
                    ? $cleanTitle
                    : trim(($req->brand ? $req->brand . ' ' : '') . ($req->model_name ? $req->model_name . ' — ' : '') . $cleanTitle);
                $payToneClasses = match ($payCtx['payment_badge_tone'] ?? 'slate') {
                    'emerald' => 'bg-emerald-100 dark:bg-emerald-950/60 text-emerald-900 dark:text-emerald-200 border-emerald-300 dark:border-emerald-700/50',
                    'amber' => 'bg-amber-100 dark:bg-amber-950/60 text-amber-950 dark:text-amber-200 border-amber-300 dark:border-amber-700/50',
                    default => 'bg-[var(--card)] text-[var(--muted-foreground)] border-[var(--border)]',
                };
                $isCancelledOrRejected = in_array($st, ['CANCELLED', 'REJECTED'], true);
                $hasInvoiceShortcut = !$isCancelledOrRejected && (
                    !empty($payCtx['is_paid'])
                    || ($req->relationLoaded('invoices') && $req->invoices->isNotEmpty())
                    || !empty($req->quoted_final_amount)
                    || !empty($req->repairJob?->final_quoted_amount)
                );
            @endphp
            <div class="meramot-console-tile p-4 sm:p-5 md:p-6 transition">
                <div class="flex flex-col md:flex-row md:items-center justify-between gap-4">
                    <div class="space-y-1.5 flex-1 min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-mono text-xs font-bold text-[var(--muted-foreground)] tabular-nums">#{{ $req->id }}</span>
                            <span class="rounded px-3 py-0.5 text-[10px] font-semibold uppercase {{ $st === 'COMPLETED' ? 'bg-emerald-100 dark:bg-emerald-950/60 text-emerald-900 dark:text-emerald-200' : ($st === 'WAITING_APPROVAL' ? 'bg-amber-200 dark:bg-amber-900/60 text-amber-950 dark:text-amber-200' : ($st === 'BIDDING' ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)]' : 'bg-[var(--mint-100)] text-[var(--accent-dark)] border border-[var(--border)]')) }}">
                                {{ str_replace('_', ' ', $st) }}
                            </span>
                            <span class="rounded border border-[var(--border)] bg-[var(--mint-100)]/70 px-2.5 py-0.5 text-[10px] font-bold text-[var(--foreground)]">
                                {{ $wfMeta['type_badge'] }}
                            </span>
                            <span class="rounded border border-[var(--border)] bg-[var(--card)] px-2.5 py-0.5 text-[10px] font-semibold text-[var(--muted-foreground)]">
                                {{ $wfMeta['service_mode_label'] }}
                            </span>
                            <span class="rounded border px-2.5 py-0.5 text-[10px] font-bold {{ $payToneClasses }}">
                                {{ $payCtx['payment_badge_text'] }}
                            </span>
                            @if($hasInstallQuoteAction)
                                <span class="rounded border border-amber-400 dark:border-amber-600/60 bg-amber-100 dark:bg-amber-950/60 px-2.5 py-0.5 text-[10px] font-bold text-amber-950 dark:text-amber-200">
                                    {{ $installQuoteStatus === 'QUOTED' ? 'Action Needed: Install Quote Ready' : 'Action Needed: Install Unavailable' }}
                                </span>
                            @endif
                            @if($assignedShop)
                                <span class="text-xs font-bold text-[var(--accent-dark)] break-words">
                                    <i class="fa-solid fa-store mr-1"></i>{{ $assignedShop->name }}{{ $assignedShop->display_branch_tag ? ' [' . $assignedShop->display_branch_tag . ']' : '' }}
                                </span>
                            @endif
                        </div>

                        <h2 class="break-words text-base md:text-lg font-bold text-[var(--foreground)]">
                            {{ $displayHeading }}
                        </h2>

                        <p class="text-xs text-[var(--muted-foreground)] line-clamp-2 break-words">
                            {{ $req->description }}
                        </p>

                        <div class="flex flex-wrap items-center gap-x-4 gap-y-1 pt-1 text-[11px] text-[var(--muted-foreground)]">
                            @if(!$isPurePartReq && $req->device_type)
                                <span><i class="fa-solid fa-laptop-medical mr-1 text-[var(--accent-dark)]"></i>{{ $req->device_type }}</span>
                            @endif
                            @if($req->pickup_address && $req->requiresCourierLogistics())
                                <span class="break-words"><i class="fa-solid fa-location-dot mr-1 text-[var(--accent-dark)]"></i>{{ $req->pickup_address }}</span>
                            @elseif(!$req->requiresCourierLogistics() && $assignedShop)
                                <span class="break-words"><i class="fa-solid fa-location-dot mr-1 text-[var(--accent-dark)]"></i>{{ $assignedShop->public_address ?: ($assignedShop->area ? $assignedShop->area . ', ' . ($assignedShop->city ?? 'Dhaka') : $assignedShop->name) }}</span>
                            @endif
                            <span><i class="fa-regular fa-clock mr-1"></i>{{ $req->created_at?->diffForHumans() }}</span>
                        </div>
                    </div>

                    <div class="flex flex-col sm:flex-row md:flex-col items-stretch sm:items-center md:items-end justify-between gap-3 shrink-0 w-full md:w-auto border-t md:border-t-0 pt-3 md:pt-0 border-[var(--border)]">
                        <div class="text-left md:text-right">
                            @if($reqPricing)
                                <span class="text-[10px] uppercase font-bold text-[var(--muted-foreground)] block">Total Payable</span>
                                <span class="text-xl font-bold text-[var(--accent-dark)] tabular-nums">৳{{ number_format($reqPricing['total_payable'], 2) }}</span>
                                <span class="text-[10px] text-[var(--muted-foreground)] block tabular-nums">Items: ৳{{ number_format($reqPricing['items_subtotal'], 0) }}</span>
                            @elseif($activeBidsCount > 0)
                                <span class="text-[10px] uppercase font-bold text-emerald-700 block">{{ $activeBidsCount }} Workshop {{ Str::plural('Bid', $activeBidsCount) }}</span>
                                <span class="text-lg font-bold text-[var(--accent-dark)] tabular-nums">From ৳{{ number_format($lowestBid, 0) }}</span>
                            @else
                                <span class="text-xs font-bold text-[var(--muted-foreground)]">Awaiting Workshop Quotes</span>
                            @endif
                        </div>

                        <div class="flex flex-col sm:flex-row flex-wrap items-stretch sm:items-center gap-2 w-full sm:w-auto">
                            @if(in_array($st, ['COMPLETED', 'RETURNED_TO_CUSTOMER'], true) && $assignedShop)
                                @if($req->review)
                                    <a
                                        href="{{ route('shops.show', $assignedShop->slug) }}?edit_review={{ $req->review->id }}#review-{{ $req->review->id }}"
                                        class="meramot-btn-secondary w-full sm:w-auto min-h-[40px] whitespace-nowrap !border-emerald-300 dark:!border-emerald-700/60 !bg-emerald-100 dark:!bg-emerald-950/50 !text-emerald-900 dark:!text-emerald-200 hover:!bg-emerald-200 dark:hover:!bg-emerald-900/50 tabular-nums"
                                    >
                                        <i class="fa-solid fa-pen-to-square text-emerald-700 dark:text-emerald-400 text-[11px]"></i>
                                        <span>Edit Review ({{ $req->review->rating }}★)</span>
                                    </a>
                                    <form
                                        method="POST"
                                        action="{{ route('reviews.destroy', $req->review->id) }}"
                                        data-confirm-delete
                                        data-confirm-title="Delete Verified Review?"
                                        data-confirm-item="Order #{{ $req->id }}"
                                        data-confirm-message="Your verified review will be deleted and you can write a new one anytime."
                                        data-confirm-cta="Delete Review"
                                        class="w-full sm:w-auto inline-flex"
                                    >
                                        @csrf
                                        @method('DELETE')
                                        <input type="hidden" name="redirect_back" value="1">
                                        <button
                                            type="submit"
                                            class="meramot-btn-secondary w-full sm:w-auto min-h-[40px] whitespace-nowrap !border-rose-500 !bg-rose-600 hover:!bg-rose-700 !text-white"
                                        >
                                            <i class="fa-solid fa-trash-can text-[11px]"></i>
                                            <span>Delete Review</span>
                                        </button>
                                    </form>
                                @else
                                    @if($isBannedViewer)
                                        <span class="w-full sm:w-auto min-h-[40px] inline-flex items-center justify-center whitespace-nowrap gap-1.5 rounded-full border border-rose-300 dark:border-rose-700/60 bg-rose-50 dark:bg-rose-950/40 px-4 py-2 text-xs font-bold text-rose-700 dark:text-rose-200">
                                            <i class="fa-solid fa-ban text-[11px]"></i>
                                            <span>Reviews Restricted (Banned)</span>
                                        </span>
                                    @else
                                        <a
                                            href="{{ route('reviews.create', ['shopId' => $assignedShop->id, 'order_id' => $req->id]) }}"
                                            class="meramot-btn-primary w-full sm:w-auto min-h-[40px] whitespace-nowrap !bg-emerald-600 hover:!bg-emerald-700 !text-white"
                                        >
                                            <i class="fa-solid fa-certificate text-[11px]"></i>
                                            <span>{{ $wfMeta['review_cta_label'] }}</span>
                                        </a>
                                    @endif
                                @endif
                            @endif

                            @if(in_array($st, ['COMPLETED', 'RETURNED_TO_CUSTOMER'], true) && $req->issuedWarranties->isNotEmpty())
                                @php
                                    $activeWarranties = $req->issuedWarranties->filter(fn ($iw) => $iw->isCurrentlyActive());
                                    $orderHasActiveW = $activeWarranties->isNotEmpty();
                                    $onlyPlatformActiveW = $orderHasActiveW && $activeWarranties->every(fn ($iw) => $iw->isPlatformProtection());
                                @endphp
                                <a
                                    href="{{ route('requests.track', $req->id) }}#warranty-section"
                                    class="meramot-btn-secondary w-full sm:w-auto min-h-[40px] whitespace-nowrap {{ $onlyPlatformActiveW ? '!border-amber-400 dark:!border-amber-600/60 !bg-amber-50 dark:!bg-amber-950/40 !text-amber-950 dark:!text-amber-200 hover:!bg-amber-100' : ($orderHasActiveW ? '!text-[var(--accent-dark)]' : '!text-[var(--muted-foreground)]') }}"
                                >
                                    <i class="fa-solid fa-shield-halved text-[11px] {{ $onlyPlatformActiveW ? 'text-amber-600 dark:text-amber-400' : '' }}"></i>
                                    <span>{{ $onlyPlatformActiveW ? '7-Day Platform Claim' : ($orderHasActiveW ? 'Claim Warranty' : 'Warranty History') }}</span>
                                </a>
                            @endif

                            @if($hasInvoiceShortcut)
                                <a
                                    href="{{ route('requests.invoice', $req->id) }}"
                                    class="meramot-btn-secondary w-full sm:w-auto min-h-[40px] whitespace-nowrap font-bold"
                                >
                                    <i class="fa-solid fa-file-invoice text-[11px] text-[var(--accent-dark)]"></i>
                                    <span>Invoice</span>
                                </a>
                            @endif

                            @if(!$isCancelledOrRejected)
                                <a
                                    href="/support?order_id={{ $req->id }}"
                                    class="meramot-btn-secondary w-full sm:w-auto min-h-[40px] whitespace-nowrap font-bold"
                                >
                                    <i class="fa-solid fa-scale-balanced text-[11px] text-amber-700 dark:text-amber-400"></i>
                                    <span>Dispute / Help</span>
                                </a>
                            @endif

                            <a
                                href="{{ route('requests.track', $req->id) }}"
                                class="meramot-btn-primary w-full sm:w-auto min-h-[40px] whitespace-nowrap px-5 font-bold"
                            >
                                <span>{{ $hasInstallQuoteAction ? 'Review Install Quote' : ($st === 'WAITING_APPROVAL' ? 'Review Quote 2' : ($st === 'BIDDING' && $activeBidsCount > 0 ? 'Compare Bids' : ($isPurePartReq ? 'Track Order' : 'Track Lifecycle'))) }}</span>
                                <i class="fa-solid fa-arrow-right text-[10px]"></i>
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        @empty
            <div class="meramot-panel p-10 text-center">
                <div class="mx-auto mb-3 flex h-14 w-14 items-center justify-center rounded-lg bg-[var(--mint-100)] border border-[var(--border)] text-[var(--accent-dark)]">
                    <i class="fa-solid fa-box-open text-xl"></i>
                </div>
                <h3 class="text-lg font-bold text-[var(--foreground)]">No orders or requests match this filter yet</h3>
                <p class="mt-1 text-xs text-[var(--muted-foreground)]">Order spare parts, book a workshop service, or post a repair request to receive quotes.</p>
                @if(!$isBannedViewer)
                    <div class="mt-5 flex flex-wrap justify-center gap-2.5">
                        <a href="/requests/create" class="meramot-btn-primary min-h-[40px] px-6 font-bold">
                            Post a Repair Request &rarr;
                        </a>
                        <a href="/spare-parts" class="meramot-btn-secondary min-h-[40px] px-5 font-bold text-[var(--accent-dark)]">
                            Browse Spare Parts
                        </a>
                    </div>
                @endif
            </div>
        @endforelse
    </div>

    @if($requests->hasPages())
        <div class="pt-2">
            {{ $requests->links() }}
        </div>
    @endif
    </div>

    {{-- Evidence Photo Zoom Lightbox --}}
    <div x-show="lightboxPhoto" x-cloak @keydown.escape.window="lightboxPhoto = null" class="fixed inset-0 z-[150] flex items-center justify-center p-4">
        <div class="fixed inset-0 bg-black/80 backdrop-blur-sm" @click="lightboxPhoto = null"></div>
        <div class="relative z-[151] w-full max-w-3xl rounded-lg border border-[var(--border)] bg-[var(--card)] p-4 shadow-2xl space-y-3">
            <div class="flex items-center justify-between border-b border-[var(--border)] pb-2">
                <span class="text-xs font-bold uppercase text-[var(--accent-dark)]">Warranty Evidence Photo</span>
                <button type="button" @click="lightboxPhoto = null" class="h-8 w-8 rounded-full bg-[var(--accent-dark)] text-white font-bold">✕</button>
            </div>
            <div class="flex max-h-[75vh] items-center justify-center overflow-auto rounded bg-black/90 p-2">
                <img :src="lightboxPhoto" alt="Zoomed warranty photo" class="max-h-[70vh] max-w-full object-contain">
            </div>
        </div>
    </div>

</div>
@endsection
