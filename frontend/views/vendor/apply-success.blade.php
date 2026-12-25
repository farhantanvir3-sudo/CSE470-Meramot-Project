@extends('layouts.app')

@section('title', 'Vendor Application Submitted | Meramot')

@section('content')
<div class="grid min-h-[75vh] place-items-center px-3 py-8 sm:px-4 sm:py-10">
    <div class="w-full max-w-xl meramot-panel p-6 sm:p-8 text-center shadow-lg">
        <div class="mx-auto mb-4 flex h-16 w-16 items-center justify-center rounded-full bg-[var(--mint-100)] border border-[var(--border)] text-2xl text-[var(--accent-dark)] shadow-sm">
            <i class="fa-solid fa-circle-check"></i>
        </div>

        <h1 class="text-xl sm:text-2xl font-bold tracking-tight text-[var(--foreground)] leading-tight">
            Application submitted
        </h1>

        <p class="mt-3 text-sm text-[var(--muted-foreground)]">
            Your vendor account has been created successfully.
        </p>

        <p class="mt-2 text-sm text-[var(--muted-foreground)] leading-relaxed">
            Your application has been queued for administrative verification. Sign in anytime using your registered account to verify your contact details and track your review status.
        </p>

        @if(!empty($applicationId))
            <p class="mt-5 meramot-inset px-4 py-3 text-xs text-[var(--foreground)]">
                Application ID: <span class="font-bold font-mono tabular-nums">#{{ $applicationId }}</span>
            </p>
        @endif

        <div class="mt-6 flex flex-col gap-3 sm:flex-row sm:justify-center">
            @auth
                <a
                    href="{{ auth()->user()->role === 'vendor' ? '/vendor/status' : '/' }}"
                    class="meramot-btn-primary px-6 py-3 text-sm"
                >
                    {{ auth()->user()->role === 'vendor' ? 'Check Application Status' : 'Go to Workspace' }}
                </a>
                @if(auth()->user()->role === 'vendor')
                    <a
                        href="/vendor/onboarding"
                        class="meramot-btn-secondary px-6 py-3 text-sm"
                    >
                        Onboarding Hub
                    </a>
                @endif
            @else
                <a
                    href="/login"
                    class="meramot-btn-primary px-6 py-3 text-sm"
                >
                    Go to Login
                </a>
            @endauth

            <a
                href="/"
                class="meramot-btn-secondary px-6 py-3 text-sm"
            >
                Back to Home
            </a>
        </div>
    </div>
</div>
@endsection
