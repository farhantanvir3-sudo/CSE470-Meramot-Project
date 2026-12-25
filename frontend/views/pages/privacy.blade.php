@extends('layouts.app')

@section('title', 'Privacy Policy | Meramot')

@section('content')
<div class="mx-auto max-w-5xl px-3.5 py-6 sm:px-6 sm:py-8 space-y-6">
    <nav class="flex items-center gap-1.5 text-xs text-[var(--muted-foreground)]">
        <a href="/" class="hover:underline">Home</a>
        <span>/</span>
        <span class="font-semibold text-[var(--foreground)]">Privacy Policy</span>
    </nav>

    <section class="meramot-panel p-5 sm:p-7 space-y-2">
        <p class="text-[11px] font-bold uppercase tracking-[0.18em] text-[var(--accent-dark)]">Data Protection &amp; Trust</p>
        <h1 class="text-2xl sm:text-3xl font-bold tracking-tight text-[var(--foreground)]">Meramot Privacy Policy</h1>
        <p class="text-xs sm:text-sm text-[var(--muted-foreground)] leading-relaxed">
            How Meramot collects, protects, and limits access to your account profile, delivery location, transactional notifications, and payment records.
        </p>
    </section>

    <div class="grid grid-cols-1 md:grid-cols-2 gap-4 text-xs sm:text-sm">
        <article class="meramot-console-tile p-5 space-y-2">
            <h2 class="text-base font-bold text-[var(--foreground)]">1. Account &amp; Order Data</h2>
            <p class="text-[var(--muted-foreground)] leading-relaxed">
                We store only the contact details (name, email, phone, delivery address) and device diagnostic photos required to match your repair requests, fulfill spare-part orders, and issue invoices.
            </p>
        </article>

        <article class="meramot-console-tile p-5 space-y-2">
            <h2 class="text-base font-bold text-[var(--foreground)]">2. Location &amp; GPS Privacy</h2>
            <p class="text-[var(--muted-foreground)] leading-relaxed">
                Saved pickup coordinates are used strictly for shop distance ranking, delivery fee calculation, and active courier routing. Rider live GPS telemetry is accessible only to authorized order participants.
            </p>
        </article>

        <article class="meramot-console-tile p-5 space-y-2">
            <h2 class="text-base font-bold text-[var(--foreground)]">3. Payment Security</h2>
            <p class="text-[var(--muted-foreground)] leading-relaxed">
                Meramot never stores bKash PINs, OTP codes, or full card numbers. Only masked wallet references, transaction IDs, and settlement amounts are recorded in the financial ledger for auditability.
            </p>
        </article>

        <article class="meramot-console-tile p-5 space-y-2">
            <h2 class="text-base font-bold text-[var(--foreground)]">4. Transactional SMS &amp; Email</h2>
            <p class="text-[var(--muted-foreground)] leading-relaxed">
                SMS and email messages are sent for account verification, order milestones, OTP handovers, and payout alerts. You can mute non-essential notification sources anytime in <a href="/notifications" class="font-semibold text-[var(--accent-dark)] underline">Notification Preferences</a>.
            </p>
        </article>
    </div>

    <section class="meramot-panel p-5 sm:p-7 space-y-2 text-xs sm:text-sm">
        <h2 class="text-base sm:text-lg font-bold text-[var(--foreground)]">5. Account Control &amp; Deletion</h2>
        <p class="text-[var(--muted-foreground)] leading-relaxed">
            You may update your contact details or permanently delete your account from <a href="/profile" class="font-semibold text-[var(--accent-dark)] underline">Account Profile</a>. For privacy requests or data export inquiries, reach our team via the <a href="/support" class="font-semibold text-[var(--accent-dark)] underline">Support Desk</a>.
        </p>
    </section>

    <div class="flex flex-wrap items-center justify-between gap-3 pt-2">
        <a href="/terms" class="meramot-btn-secondary">&larr; Terms &amp; Refund Policy</a>
        <a href="/profile" class="meramot-btn-primary">Manage Account Profile</a>
    </div>
</div>
@endsection
