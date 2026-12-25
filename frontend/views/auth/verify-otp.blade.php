@extends('layouts.app')

@section('title', 'Verify Your Email | OTP Authorization — Meramot')

@section('content')
<div class="min-h-[80vh] flex items-center justify-center px-4 py-8">
    <div class="flex w-full max-w-[460px] flex-col gap-6">
        <!-- Top Logo -->
        <div class="flex w-full items-center justify-center">
            <a href="/" class="inline-block transition-transform hover:scale-105">
                <img src="/images/meramot.svg" alt="Meramot" class="h-16 w-auto object-contain md:h-20" />
            </a>
        </div>

        <div class="meramot-panel rounded-[26px] px-6 sm:px-8 py-7 shadow-2xl">
            <div class="mb-5 text-center">
                <span class="inline-flex h-12 w-12 items-center justify-center rounded-2xl bg-[var(--mint-100)] border border-[var(--border)] text-[#214c34] dark:text-[var(--accent-dark)] mb-3">
                    <i class="fa-solid fa-envelope-circle-check text-xl"></i>
                </span>
                <h1 class="text-2xl font-bold leading-tight text-[#214c34] dark:text-[var(--foreground)]">
                    Verify your email
                </h1>
                <p class="mt-1.5 text-sm text-[#5e6d64] dark:text-[var(--muted-foreground)]">
                    Enter the 6-digit verification code sent to:
                </p>
                <p class="mt-1.5 inline-block rounded-full bg-[var(--mint-100)] border border-[var(--border)] px-3.5 py-1 text-xs font-semibold text-[#214c34] dark:text-[var(--foreground)]">
                    {{ $user->email }}
                </p>
            </div>

            @if(session('success'))
                <div class="mb-4 rounded-xl bg-emerald-50 dark:bg-emerald-950/40 border border-emerald-200 dark:border-emerald-800/60 px-4 py-3 text-xs font-medium text-emerald-800 dark:text-emerald-200">
                    {{ session('success') }}
                </div>
            @endif

            @if($errors->any())
                <div class="mb-4 rounded-xl bg-red-50 dark:bg-red-950/40 border border-red-200 dark:border-red-800/60 px-4 py-3 text-xs text-red-700 dark:text-rose-200">
                    {{ $errors->first() }}
                </div>
            @endif

            <form method="POST" action="{{ route('auth.verify-otp.submit') }}" class="space-y-4">
                @csrf
                <input type="hidden" name="channel" value="email" />

                <div>
                    <label class="mb-1.5 block text-sm font-medium text-[#214c34] dark:text-[var(--foreground)] text-center">
                        Enter 6-Digit Verification OTP
                    </label>
                    <input
                        type="text"
                        name="otp"
                        maxlength="6"
                        inputmode="numeric"
                        pattern="[0-9]{6}"
                        data-digits-only
                        required
                        autofocus
                        class="meramot-input w-full px-4 py-3.5 text-center font-mono text-2xl font-bold tracking-[0.45em]"
                        placeholder="000000"
                    />
                </div>

                <button
                    type="submit"
                    class="meramot-btn-primary w-full py-3.5 text-sm font-semibold"
                >
                    Verify &amp; Continue
                </button>
            </form>

            <div class="mt-5 flex items-center justify-between border-t border-[var(--border)]/40 pt-4 text-xs text-[#5e6d64] dark:text-[var(--muted-foreground)]">
                <form method="POST" action="{{ route('auth.verify-otp.send') }}">
                    @csrf
                    <input type="hidden" name="channel" value="email" />
                    <button type="submit" class="meramot-btn-secondary px-3.5 py-1.5 text-xs">
                        <i class="fa-solid fa-rotate-right"></i> Resend OTP code
                    </button>
                </form>

                <a href="/" class="font-semibold text-[#5e6d64] dark:text-[var(--muted-foreground)] hover:text-[#214c34] dark:hover:text-[var(--foreground)] hover:underline">
                    Verify later &rarr;
                </a>
            </div>
        </div>
    </div>
</div>
@endsection
