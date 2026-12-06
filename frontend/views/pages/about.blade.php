@extends('layouts.app')

@section('title', 'About Meramot | Trusted Electronics Repair & Spare Parts Marketplace')

@section('content')
<div class="mx-auto max-w-5xl px-4 py-8 md:px-6 space-y-8">

    <!-- Hero Banner -->
    <section class="rounded-xl border border-[var(--border)] bg-[var(--card)] p-6 sm:p-8 shadow-sm space-y-5">
        <div class="space-y-2.5 max-w-3xl">
            <span class="inline-flex items-center gap-1.5 rounded-md border border-[var(--border)] bg-[var(--mint-100)] px-3 py-1 text-[11px] font-bold uppercase tracking-wider text-[var(--accent-dark)]">
                <i class="fa-solid fa-shield-halved text-emerald-700"></i>
                <span>About Meramot</span>
            </span>
            <h1 class="text-2xl sm:text-3xl font-bold text-[var(--foreground)] leading-tight">
                A Trusted Intermediary for Electronics Repair &amp; Genuine Spare Parts
            </h1>
            <p class="text-sm text-[var(--muted-foreground)] leading-relaxed">
                Meramot connects device owners across Bangladesh with verified repair workshops and spare parts suppliers — combining transparent itemized pricing, tracked courier logistics, escrow-backed checkout, and accountable post-order buyer protection.
            </p>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 pt-2 border-t border-[var(--border)]/70">
            <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-50)]/75 p-4">
                <div class="text-2xl font-bold text-[var(--accent-dark)] tabular-nums">{{ number_format((int) ($verifiedShopsCount ?? 0)) }}+</div>
                <div class="text-xs font-semibold text-[var(--muted-foreground)] mt-0.5">Verified Partner Workshops</div>
            </div>
            <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-50)]/75 p-4">
                <div class="text-2xl font-bold text-[var(--accent-dark)] tabular-nums">{{ number_format((int) ($sparePartsCount ?? 0)) }}+</div>
                <div class="text-xs font-semibold text-[var(--muted-foreground)] mt-0.5">Cataloged Spare Parts</div>
            </div>
            <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-50)]/75 p-4">
                <div class="text-2xl font-bold text-[var(--accent-dark)] tabular-nums">7-Day</div>
                <div class="text-xs font-semibold text-[var(--muted-foreground)] mt-0.5">Baseline Platform Buyer Protection</div>
            </div>
        </div>
    </section>

    <!-- Mutual Accountability: Customers & Partner Vendors -->
    <section class="grid grid-cols-1 md:grid-cols-2 gap-5">
        <div class="rounded-xl border border-[var(--border)] bg-[var(--card)] p-6 shadow-sm space-y-3">
            <div class="inline-flex h-10 w-10 items-center justify-center rounded-lg bg-[var(--mint-100)] text-[var(--accent-dark)]">
                <i class="fa-solid fa-user-shield text-lg"></i>
            </div>
            <h2 class="text-lg font-bold text-[var(--foreground)]">Protection for Device Owners</h2>
            <p class="text-xs sm:text-sm text-[var(--muted-foreground)] leading-relaxed">
                Electronics repairs and replacement components can be difficult to evaluate up front. Meramot eliminates hidden charges and unverified repairs by requiring upfront itemized quotes, verified workshop identities, and guaranteed post-completion recourse if a part or repair falls short.
            </p>
            <ul class="space-y-1.5 text-xs text-[var(--foreground)] pt-1">
                <li class="flex items-start gap-2">
                    <i class="fa-solid fa-check text-emerald-700 mt-0.5 shrink-0"></i>
                    <span>Itemized service, spare part, and handover logistics breakdowns before payment.</span>
                </li>
                <li class="flex items-start gap-2">
                    <i class="fa-solid fa-check text-emerald-700 mt-0.5 shrink-0"></i>
                    <span>Escrow-held checkout settled only when repair milestones are completed.</span>
                </li>
                <li class="flex items-start gap-2">
                    <i class="fa-solid fa-check text-emerald-700 mt-0.5 shrink-0"></i>
                    <span>Direct warranty claim and complaint filing from Past Orders with photo evidence.</span>
                </li>
            </ul>
        </div>

        <div class="rounded-xl border border-[var(--border)] bg-[var(--card)] p-6 shadow-sm space-y-3">
            <div class="inline-flex h-10 w-10 items-center justify-center rounded-lg bg-[var(--mint-100)] text-[var(--accent-dark)]">
                <i class="fa-solid fa-store text-lg"></i>
            </div>
            <h2 class="text-lg font-bold text-[var(--foreground)]">Fair Growth for Tech Vendors</h2>
            <p class="text-xs sm:text-sm text-[var(--muted-foreground)] leading-relaxed">
                Skilled technicians and parts suppliers thrive when customers trust the platform. Partner shops define their own warranty terms and covered remedies on every listing while benefiting from high-intent local bookings and structured dispute arbitration.
            </p>
            <ul class="space-y-1.5 text-xs text-[var(--foreground)] pt-1">
                <li class="flex items-start gap-2">
                    <i class="fa-solid fa-check text-emerald-700 mt-0.5 shrink-0"></i>
                    <span>Full control over custom warranty windows and eligible remedies per item.</span>
                </li>
                <li class="flex items-start gap-2">
                    <i class="fa-solid fa-check text-emerald-700 mt-0.5 shrink-0"></i>
                    <span>Anti-misuse telemetry and evidence checks protect honest shops from invalid claims.</span>
                </li>
                <li class="flex items-start gap-2">
                    <i class="fa-solid fa-check text-emerald-700 mt-0.5 shrink-0"></i>
                    <span>Transparent multi-branch dashboards, wholesale tiers, and automated settlements.</span>
                </li>
            </ul>
        </div>
    </section>

    <!-- Service Fee & Platform Accountability -->
    <section id="buyer-protection" class="rounded-xl border border-[var(--border)] bg-[var(--card)] p-6 sm:p-8 shadow-sm space-y-5">
        <div class="space-y-2 max-w-3xl">
            <span class="text-[11px] font-bold uppercase tracking-wider text-[var(--accent-dark)]">
                Transparent Platform Fee &amp; Accountability
            </span>
            <h2 class="text-xl font-bold text-[var(--foreground)]">
                Why Meramot Charges a Service Fee
            </h2>
            <p class="text-xs sm:text-sm text-[var(--muted-foreground)] leading-relaxed">
                Every checkout includes a clear Service &amp; Buyer Protection Fee. Unlike an unmoderated classifieds directory, Meramot acts as an accountable intermediary: that fee funds workshop vetting, secure escrow handling, our baseline 7-day Platform Buyer Protection warranty, and impartial Admin settlement whenever a customer reports a defective spare part or incomplete repair.
            </p>
        </div>

        <!-- Two-Tier Warranty Comparison -->
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4 pt-2">
            <!-- Green Vendor Warranty -->
            <div class="rounded-lg border border-emerald-700/30 bg-emerald-50/75 p-5 space-y-3">
                <div class="flex items-center justify-between gap-2">
                    <div class="inline-flex items-center gap-2 text-sm font-bold text-emerald-950">
                        <i class="fa-solid fa-shield-halved text-emerald-700"></i>
                        <span>Vendor-Verified Extended Warranty</span>
                    </div>
                    <span class="rounded bg-emerald-100 border border-emerald-300 px-2 py-0.5 text-[10px] font-bold text-emerald-900">
                        Green Badge
                    </span>
                </div>
                <p class="text-xs text-emerald-950/85 leading-relaxed">
                    Set directly by the workshop or spare parts seller on eligible items and repair quotes. Each listing displays the exact duration (e.g., 90 or 180 days) and only the specific remedies chosen by that vendor.
                </p>
                <div class="flex flex-wrap items-center gap-1.5 text-[10px]">
                    <span class="rounded bg-white border border-emerald-700/25 px-2.5 py-0.5 font-bold text-emerald-900">✓ Replacement</span>
                    <span class="rounded bg-white border border-emerald-700/25 px-2.5 py-0.5 font-bold text-emerald-900">✓ Free Repair</span>
                    <span class="rounded bg-white border border-emerald-700/25 px-2.5 py-0.5 font-bold text-emerald-900">✓ Refund</span>
                    <span class="text-emerald-900/75 font-semibold ml-1">(as configured by vendor)</span>
                </div>
            </div>

            <!-- Yellow 7-Day Platform Buyer Protection -->
            <div class="rounded-lg border border-amber-400/75 bg-amber-50/90 p-5 space-y-3">
                <div class="flex items-center justify-between gap-2">
                    <div class="inline-flex items-center gap-2 text-sm font-bold text-amber-950">
                        <i class="fa-solid fa-shield-halved text-amber-600"></i>
                        <span>7-Day Platform Buyer Protection</span>
                    </div>
                    <span class="rounded bg-amber-100 border border-amber-300 px-2 py-0.5 text-[10px] font-bold text-amber-900">
                        Yellow Badge
                    </span>
                </div>
                <p class="text-xs text-amber-950/90 leading-relaxed">
                    Automatically active for 7 days after completion or delivery whenever a service or spare part carries no extended vendor warranty. If an issue arises, submit a claim with photo evidence from your Past Orders — Meramot Admin reviews the proof and settles fairly via Refund, Replacement, or Free Repair.
                </p>
                <div class="flex flex-wrap items-center gap-1.5 text-[10px]">
                    <span class="rounded bg-white border border-amber-300 px-2.5 py-0.5 font-bold text-amber-900">✓ 7-Day Safety Net</span>
                    <span class="rounded bg-white border border-amber-300 px-2.5 py-0.5 font-bold text-amber-900">✓ Photo Proof Required</span>
                    <span class="rounded bg-white border border-amber-300 px-2.5 py-0.5 font-bold text-amber-900">✓ Admin-Settled Ruling</span>
                </div>
            </div>
        </div>
    </section>

    <!-- Bottom CTA Links -->
    <section class="rounded-xl border border-[var(--border)] bg-[var(--mint-100)]/60 p-6 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
            <h2 class="text-base font-bold text-[var(--foreground)]">Ready to Book a Repair or Partner With Meramot?</h2>
            <p class="text-xs text-[var(--muted-foreground)] mt-0.5">Browse verified workshops, compare spare part sellers, or apply to list your workshop.</p>
        </div>
        <div class="flex flex-wrap items-center gap-2 shrink-0 text-xs font-bold">
            <a href="/shops" class="rounded-md bg-[var(--accent-dark)] px-4 py-2 text-[var(--accent-foreground)] hover:opacity-90 transition">
                Explore Workshops
            </a>
            <a href="/spare-parts" class="rounded-md border border-[var(--border)] bg-white px-4 py-2 text-[var(--foreground)] hover:bg-[var(--mint-50)] transition">
                Spare Parts
            </a>
            <a href="/vendor/apply" class="rounded-md border border-[var(--border)] bg-white px-4 py-2 text-[var(--foreground)] hover:bg-[var(--mint-50)] transition">
                Partner With Us
            </a>
        </div>
    </section>

</div>
@endsection
