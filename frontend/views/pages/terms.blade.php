@extends('layouts.app')

@section('title', 'Terms & Conditions & Refund Policy | Meramot')

@section('content')
<div class="mx-auto max-w-5xl px-3.5 py-6 sm:px-6 sm:py-8 space-y-6">
    <nav class="flex items-center gap-1.5 text-xs text-[var(--muted-foreground)]">
        <a href="/" class="hover:underline">Home</a>
        <span>/</span>
        <span class="font-semibold text-[var(--foreground)]">Terms &amp; Conditions</span>
    </nav>

    <section class="meramot-panel p-5 sm:p-7 space-y-2">
        <p class="text-[11px] font-bold uppercase tracking-[0.18em] text-[var(--accent-dark)]">Meramot Legal &amp; Protection</p>
        <h1 class="text-2xl sm:text-3xl font-bold tracking-tight text-[var(--foreground)]">Terms &amp; Conditions and Refund Policy</h1>
        <p class="text-xs sm:text-sm text-[var(--muted-foreground)] leading-relaxed">
            Effective 2026 &bull; Applies to all customers, verified partner workshops, spare-part sellers, and delivery riders operating on Meramot (মেরামত).
        </p>
    </section>

    <div class="grid grid-cols-1 md:grid-cols-2 gap-4 text-xs sm:text-sm">
        <article class="meramot-console-tile p-5 space-y-2">
            <h2 class="text-base font-bold text-[var(--foreground)]">1. Marketplace Intermediation</h2>
            <p class="text-[var(--muted-foreground)] leading-relaxed">
                Meramot operates as an accountable intermediary connecting device owners with vetted electronics repair workshops, genuine spare-part suppliers, and tracked doorstep couriers across Bangladesh.
            </p>
        </article>

        <article class="meramot-console-tile p-5 space-y-2">
            <h2 class="text-base font-bold text-[var(--foreground)]">2. Dual-Quote Bench Approval</h2>
            <p class="text-[var(--muted-foreground)] leading-relaxed">
                Initial estimates are non-binding until bench inspection. Workshops must submit an itemized final quote before performing chargeable repairs. Customers may approve or decline revised quotes directly from their order tracking screen.
            </p>
        </article>

        <article class="meramot-console-tile p-5 space-y-2">
            <h2 class="text-base font-bold text-[var(--foreground)]">3. OTP Handover Custody</h2>
            <p class="text-[var(--muted-foreground)] leading-relaxed">
                Doorstep courier pickups and dropoffs are verified through 4-digit handover OTPs logged against the order ID, establishing an auditable chain of custody between customer, courier, and workshop.
            </p>
        </article>

        <article class="meramot-console-tile p-5 space-y-2">
            <h2 class="text-base font-bold text-[var(--foreground)]">4. Platform Fees &amp; Settlements</h2>
            <p class="text-[var(--muted-foreground)] leading-relaxed">
                Online escrow payments (bKash / SSLCommerz) are held until job completion or delivery confirmation. Workshop payouts settle net of the agreed platform service fee, recorded in the double-entry ledger.
            </p>
        </article>
    </div>

    <section id="refund" class="meramot-panel p-5 sm:p-7 space-y-3 scroll-mt-24">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="text-lg sm:text-xl font-bold text-[var(--foreground)]">
                <i class="fa-solid fa-shield-halved text-[var(--accent-dark)] mr-1.5"></i>
                5. Refund, Cancellation &amp; 7-Day Warranty Protection Policy
            </h2>
            <span class="rounded-full bg-[var(--mint-100)] border border-[var(--border)] px-3 py-1 text-[11px] font-bold text-[var(--accent-dark)]">Buyer Protection</span>
        </div>
        <ul class="space-y-2 text-xs sm:text-sm text-[var(--muted-foreground)] list-disc pl-5 leading-relaxed">
            <li><strong class="text-[var(--foreground)]">Pre-Bench Cancellations:</strong> Orders cancelled before workshop bench work begins or before courier dispatch are eligible for full escrow refund.</li>
            <li><strong class="text-[var(--foreground)]">Spare Parts Returns:</strong> Unused, unopened spare parts or defective components reported within the warranty window may be returned for replacement or refund after verification.</li>
            <li><strong class="text-[var(--foreground)]">7-Day Minimum Protection Floor:</strong> Completed repairs carry a minimum 7-day platform buyer protection floor (or longer workshop warranty where stated on the invoice).</li>
            <li><strong class="text-[var(--foreground)]">Dispute Arbitration:</strong> If a delivered repair differs from the approved itemized quote, customers may open a dispute via the <a href="/support" class="font-semibold text-[var(--accent-dark)] underline">Support &amp; Dispute Desk</a> to freeze workshop settlement pending admin review.</li>
        </ul>
    </section>

    <div class="flex flex-wrap items-center justify-between gap-3 pt-2">
        <a href="/privacy" class="meramot-btn-secondary">Read Privacy Policy &rarr;</a>
        <a href="/support" class="meramot-btn-primary">Contact Support &amp; Disputes</a>
    </div>
</div>
@endsection
