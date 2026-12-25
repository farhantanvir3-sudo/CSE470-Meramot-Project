@extends('delivery.layout')

@section('title', 'Delivery Partner Profile | Meramot')

@section('content')
@php
    $deliveryName = $user->name ?? $user->username ?? 'Delivery Partner';
    $avatarUrl = $agent->profile_picture_url ?: $user->avatar_url;
    $companyEmail = $agent->company_email ?: $user->email;
@endphp
<div class="mx-auto flex w-full max-w-3xl flex-col py-2">
    <div class="meramot-panel p-5 sm:p-8">
        <div class="mb-6 flex flex-col items-center gap-4 text-center sm:flex-row sm:items-center sm:text-left">
            <div class="flex h-24 w-24 shrink-0 items-center justify-center overflow-hidden rounded-full border-2 border-[var(--border)] bg-[var(--mint-100)]">
                @if($avatarUrl)
                    <img
                        src="{{ $avatarUrl }}"
                        alt="{{ $deliveryName }}"
                        class="h-full w-full object-cover"
                    />
                @else
                    <span class="text-3xl font-bold text-[var(--accent-dark)]">
                        {{ strtoupper(substr($deliveryName, 0, 1)) }}
                    </span>
                @endif
            </div>
            <div class="min-w-0">
                <h1 class="break-words text-xl sm:text-2xl font-bold tracking-tight text-[var(--foreground)]">{{ $deliveryName }}</h1>
                <p class="mt-1 text-sm font-medium text-[var(--muted-foreground)]">Courier Profile &bull; Official Meramot Fleet</p>
            </div>
        </div>

        <div class="meramot-console-tile space-y-3 p-4 sm:p-5 text-sm text-[var(--foreground)]">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-1 border-b border-[var(--border)] pb-2.5">
                <span class="font-semibold text-[var(--muted-foreground)]">Company Login Email:</span>
                <span class="font-mono font-bold break-all">{{ $companyEmail }}</span>
            </div>

            @if($agent->personal_email)
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-1 border-b border-[var(--border)] pb-2.5">
                    <span class="font-semibold text-[var(--muted-foreground)]">Verified Personal Email:</span>
                    <span class="break-all">{{ $agent->personal_email }}</span>
                </div>
            @endif

            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-1 border-b border-[var(--border)] pb-2.5">
                <span class="font-semibold text-[var(--muted-foreground)]">Phone:</span>
                <span class="tabular-nums">{{ $user->phone ?? $agent->applicant_phone ?? '—' }}</span>
            </div>

            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-1 border-b border-[var(--border)] pb-2.5">
                <span class="font-semibold text-[var(--muted-foreground)]">Vehicle:</span>
                <span class="capitalize font-semibold">{{ $agent->vehicle_type ?? '—' }}</span>
            </div>

            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-1 border-b border-[var(--border)] pb-2.5">
                <span class="font-semibold text-[var(--muted-foreground)]">NID / BRTA License:</span>
                <span class="font-mono text-xs tabular-nums">{{ \App\Support\InputSanitizer::maskNid($agent->nid_number) }} &bull; {{ $agent->license_number ?? '—' }}</span>
            </div>

            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-1">
                <span class="font-semibold text-[var(--muted-foreground)]">Verification Status:</span>
                <span class="inline-flex items-center rounded bg-emerald-100 dark:bg-emerald-950/60 px-3 py-0.5 text-xs font-bold text-emerald-800 dark:text-emerald-200 border border-emerald-300 dark:border-emerald-700/50">
                    {{ $agent->registration_status ?? 'APPROVED' }}
                </span>
            </div>
        </div>

        <div class="mt-4 meramot-inset px-4 py-3 text-xs text-[var(--muted-foreground)] flex items-start gap-2.5">
            <i class="fa-solid fa-lock mt-0.5 text-[var(--accent-dark)]"></i>
            <span>
                Your <code class="font-mono font-semibold text-[var(--foreground)]">@meramotbd.com</code> company email and system-generated password are fixed by Meramot Security Operations and cannot be edited manually.
            </span>
        </div>

        <form action="/delivery/logout" method="POST" class="mt-6">
            @csrf
            <button
                type="submit"
                class="meramot-btn-secondary flex w-full items-center justify-center gap-2 border-rose-200 dark:border-rose-800/60 bg-rose-50 dark:bg-rose-950/40 py-3 text-sm font-bold text-rose-700 dark:text-rose-300 hover:bg-rose-100 dark:hover:bg-rose-950/60 min-h-[44px]"
            >
                <i class="fa-solid fa-right-from-bracket"></i>
                <span>Sign Out</span>
            </button>
        </form>
    </div>
</div>
@endsection
