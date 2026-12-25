@extends('layouts.app')

@section('title', 'Vendor Application Status | Meramot')

@section('content')
@php
    $statusUpper = strtoupper($profile->verification_status ?? 'pending');
    $statusDisplay = str_replace('_', ' ', $statusUpper);
    $setupComplete = (bool) (optional($primaryShop)->setup_complete || optional($primaryShop)->inspection_fee !== null);
    $isPublic = (bool) optional($primaryShop)->is_public;
@endphp

<div class="grid min-h-[75vh] place-items-center px-3 py-8 sm:px-4 sm:py-10">
    <div class="w-full max-w-3xl meramot-panel p-5 sm:p-6 md:p-8 shadow-lg">
        <div class="flex items-center justify-between gap-3">
            <h1 class="text-xl sm:text-2xl font-bold tracking-tight text-[var(--foreground)] leading-tight">
                Vendor application status
            </h1>
            <a
                href="{{ route('vendor.onboarding') }}"
                title="Back to Onboarding Hub"
                aria-label="Back to Onboarding Hub"
                class="group inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-full border border-[var(--border)] bg-[var(--mint-100)] text-[var(--foreground)] shadow-sm transition-all duration-200 hover:border-[var(--accent-dark)] hover:bg-[var(--accent-dark)] hover:text-[var(--accent-foreground)] hover:shadow-md"
            >
                <i class="fa-solid fa-arrow-left text-xs transition-transform duration-200 group-hover:-translate-x-0.5"></i>
            </a>
        </div>

        @if(session('success'))
            <div class="mt-4 rounded-xl border border-emerald-200 dark:border-emerald-800/60 bg-emerald-50 dark:bg-emerald-950/40 px-4 py-3 text-xs font-semibold text-emerald-800 dark:text-emerald-200">
                {{ session('success') }}
            </div>
        @endif

        <div class="mt-6 grid gap-3 sm:grid-cols-2 meramot-inset p-4 sm:p-5 text-sm text-[var(--muted-foreground)] tabular-nums">
            <p><span class="font-semibold text-[var(--foreground)]">Application ID:</span> <span class="font-mono">#{{ $profile->id }}</span></p>
            <p><span class="font-semibold text-[var(--foreground)]">Owner:</span> {{ $profile->owner_name ?: $user->name }}</p>
            <p class="min-w-0 truncate"><span class="font-semibold text-[var(--foreground)]">Business email:</span> {{ $profile->business_email ?: $user->email }}</p>
            <p><span class="font-semibold text-[var(--foreground)]">Shop name:</span> {{ $profile->shop_name }}</p>
            <p><span class="font-semibold text-[var(--foreground)]">Status:</span> {{ $statusDisplay }}</p>
            <p><span class="font-semibold text-[var(--foreground)]">Shop setup:</span> {{ $setupComplete ? 'Completed' : 'Pending' }}</p>
            <p><span class="font-semibold text-[var(--foreground)]">Visibility:</span> {{ $isPublic ? 'Public' : 'Hidden' }}</p>
            @if($profile->reviewed_at)
                <p><span class="font-semibold text-[var(--foreground)]">Last reviewed:</span> {{ \App\Support\BdTime::format($profile->reviewed_at) }}</p>
            @endif
        </div>

        @if(in_array($statusUpper, ['PENDING', 'UNDER_REVIEW'], true))
            <div class="mt-6 rounded-xl bg-amber-50 dark:bg-amber-950/35 border border-amber-200 dark:border-amber-800/60 px-4 py-4 text-sm text-amber-900 dark:text-amber-200">
                <p class="font-semibold">
                    {{ $statusUpper === 'UNDER_REVIEW' ? 'Your application is actively being audited by our verification desk.' : 'Your application is under review.' }}
                </p>
                <p class="mt-1 text-xs md:text-sm">
                    Please check back later. You can also update your submitted information if needed.
                </p>
            </div>
        @elseif($statusUpper === 'REJECTED')
            <div class="mt-6 rounded-xl border border-red-200 dark:border-rose-800/60 bg-red-50 dark:bg-rose-950/35 px-4 py-4 text-sm text-red-900 dark:text-rose-200">
                <p class="font-semibold text-base">Your application was rejected.</p>
                <div class="mt-3 rounded-xl border border-red-200 dark:border-rose-800/50 bg-white/90 dark:bg-[var(--card)]/90 px-4 py-3">
                    <p class="text-[10px] font-bold uppercase tracking-[0.14em] text-red-700 dark:text-rose-300">Rejection reason</p>
                    <p class="mt-1.5">{{ $profile->rejection_reason ?: 'No rejection reason was provided.' }}</p>
                </div>
                @if($profile->rejection_visible_until)
                    <p class="mt-3 text-xs tabular-nums">
                        Visible until: <span class="font-semibold">{{ \App\Support\BdTime::format($profile->rejection_visible_until, 'M d, Y') }}</span>
                    </p>
                @endif
            </div>
        @elseif($statusUpper === 'APPROVED')
            <div class="mt-6 rounded-xl bg-emerald-50 dark:bg-emerald-950/35 border border-emerald-200 dark:border-emerald-800/60 px-4 py-4 text-sm text-emerald-900 dark:text-emerald-200">
                <p class="font-semibold">Your application has been approved.</p>
                <p class="mt-1 text-xs md:text-sm">
                    {{ $setupComplete
                        ? 'Your shop is ready. You can now use the vendor dashboard for bidding, direct orders, and final quote handling.'
                        : 'Complete your shop profile, pricing, and available services before publishing your shop.' }}
                </p>
            </div>
        @endif

        <div class="mt-8 flex flex-wrap gap-3">
            @if(in_array($statusUpper, ['PENDING', 'UNDER_REVIEW', 'REJECTED'], true))
                <a
                    href="{{ route('vendor.apply') }}"
                    class="meramot-btn-secondary px-5 py-3 text-sm"
                >
                    Edit submitted information
                </a>
            @endif

            @if($statusUpper === 'APPROVED' && !$setupComplete)
                <a
                    href="{{ route('vendor.setup-shop') }}"
                    class="meramot-btn-primary px-5 py-3 text-sm"
                >
                    Complete shop setup
                </a>
            @endif

            @if($statusUpper === 'APPROVED' && $setupComplete)
                <a
                    href="{{ route('vendor.dashboard') }}"
                    class="meramot-btn-primary px-5 py-3 text-sm"
                >
                    Open vendor dashboard
                </a>
            @endif

            <a
                href="{{ route('vendor.onboarding') }}"
                class="meramot-btn-secondary px-5 py-3 text-sm"
            >
                Back to onboarding
            </a>
        </div>
    </div>
</div>
@endsection
