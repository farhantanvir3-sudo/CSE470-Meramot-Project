@extends('layouts.app')

@section('title', 'Coming Soon — ' . ($meta['title'] ?? 'Upcoming Feature') . ' | Meramot')

@section('content')
<div class="mx-auto max-w-2xl px-4 py-10 md:px-6 md:py-14">
    <div class="meramot-panel p-6 sm:p-8 md:p-10 text-center">
        <div class="flex flex-col items-center">
            <!-- Icon Badge -->
            <div class="meramot-inset mb-5 flex h-16 w-16 items-center justify-center rounded-lg text-[var(--accent-dark)]">
                <i class="fa-solid {{ $meta['icon'] ?? 'fa-hourglass-half' }} text-2xl"></i>
            </div>

            <!-- Status Pill -->
            <div class="mb-3 flex flex-wrap items-center justify-center gap-2">
                <span class="rounded-md bg-[var(--accent-dark)] px-3.5 py-1 text-[11px] font-semibold uppercase tracking-[0.18em] text-[var(--accent-foreground)]">
                    Coming Soon
                </span>
                @if(!empty($meta['sprint']))
                    <span class="dev-only-badge rounded-md border border-[var(--border)] bg-[var(--mint-100)] px-3 py-1 text-[11px] font-bold text-[var(--accent-dark)]">
                        {{ $meta['sprint'] }} Roadmap
                    </span>
                @endif
            </div>

            @if(!empty($meta['code']))
                <span class="dev-only-badge mb-3 inline-block rounded border border-emerald-300 bg-emerald-50 px-3 py-0.5 font-mono text-[10px] font-bold text-emerald-900">
                    {{ $meta['code'] }} ({{ $meta['window'] ?? 'Upcoming' }})
                </span>
            @endif

            <h1 class="text-xl sm:text-2xl md:text-3xl font-bold tracking-tight text-[var(--foreground)] leading-tight max-w-xl">
                {{ $meta['title'] ?? 'Feature Coming Soon' }}
            </h1>

            @if(!empty($wasFormSubmission))
                <div class="mt-4 inline-flex items-center gap-2 rounded-[14px] border border-emerald-300 dark:border-emerald-500/35 bg-emerald-50 dark:bg-emerald-950/35 px-4 py-2 text-xs font-bold text-emerald-900 dark:text-emerald-200">
                    <i class="fa-solid fa-circle-info text-emerald-700 dark:text-emerald-400"></i>
                    <span>Your request has been noted. Full module access is coming soon.</span>
                </div>
            @endif

            <p class="mt-3 max-w-lg text-sm leading-relaxed text-[var(--muted-foreground)]">
                {{ $meta['summary'] ?? 'This feature is currently in development and will be available in an upcoming update.' }}
            </p>

            <!-- Action Buttons -->
            <div class="mt-7 flex flex-wrap items-center justify-center gap-2.5 sm:gap-3">
                <button
                    type="button"
                    onclick="if (window.history.length > 1) { window.history.back(); } else { window.location.href = '/'; }"
                    class="meramot-btn-secondary min-h-[42px] bg-[var(--card)] text-[var(--accent-dark)] px-5 py-2.5 font-bold"
                >
                    <i class="fa-solid fa-arrow-left"></i>
                    <span>Go Back</span>
                </button>

                @if(!empty($relatedRequestId))
                    <a
                        href="{{ route('requests.track', $relatedRequestId) }}"
                        class="meramot-btn-primary min-h-[42px] px-6 py-2.5 font-bold"
                    >
                        <i class="fa-solid fa-clipboard-check"></i>
                        <span>Track Order #{{ $relatedRequestId }}</span>
                    </a>
                @endif

                <a
                    href="/requests"
                    class="meramot-btn-secondary min-h-[42px] px-5 py-2.5 font-bold"
                >
                    <i class="fa-solid fa-list-check"></i>
                    <span>My Orders</span>
                </a>

                <a
                    href="/"
                    class="meramot-btn-primary min-h-[42px] px-6 py-2.5 font-bold"
                >
                    <i class="fa-solid fa-house"></i>
                    <span>Home</span>
                </a>
            </div>
        </div>
    </div>
</div>
@endsection
