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

        <div class="rounded-lg border border-white/60 dark:border-[var(--border)] bg-white/95 dark:bg-[var(--card)] px-6 sm:px-8 py-7 shadow-2xl backdrop-blur">
            <div class="mb-5 text-center">
                <span class="inline-flex h-12 w-12 items-center justify-center rounded-lg bg-[#eef5ea] dark:bg-[var(--mint-100)] text-[#214c34] dark:text-[var(--accent-dark)] mb-3">
                    <i class="fa-solid fa-envelope-circle-check text-xl"></i>
                </span>
                <h1 class="text-2xl font-bold leading-tight text-[#214c34] dark:text-[var(--foreground)]">
                    Verify your email
                </h1>
                <p class="mt-1.5 text-sm text-[#5e6d64] dark:text-[var(--muted-foreground)]">
                    Enter the 6-digit verification code sent to:
                </p>
                <p class="mt-1 inline-block rounded-md bg-[#eef5ea] dark:bg-[var(--mint-100)] border border-transparent dark:border-[var(--border)] px-3.5 py-1 text-xs font-semibold text-[#214c34] dark:text-[var(--foreground)]">
                    {{ $user->email }}
                </p>
            </div>

            @if(session('success'))
                <div class="mb-4 rounded-lg bg-emerald-50 border border-emerald-200 px-4 py-3 text-xs font-medium text-emerald-800">
                    {{ session('success') }}
                </div>
            @endif

            @if($errors->any())
                <div class="mb-4 rounded-lg bg-red-50 border border-red-200 px-4 py-3 text-xs text-red-600 dark:text-rose-200">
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
                        class="w-full rounded-md border border-[var(--border)] bg-white dark:bg-[var(--mint-100)] px-4 py-3.5 text-center font-mono text-2xl font-bold tracking-[0.45em] text-[#214c34] dark:text-[var(--foreground)] placeholder:text-[var(--muted-foreground)] outline-none transition focus:border-[#214c34] dark:focus:border-[var(--accent-dark)] focus:ring-2 focus:ring-[#214c34]/20"
                        placeholder="000000"
                    />
                </div>

                <button
                    type="submit"
                    class="w-full rounded-full bg-[var(--accent-dark)] py-3 text-sm font-semibold text-[var(--accent-foreground)] shadow transition hover:opacity-95"
                >
                    Verify &amp; Continue
                </button>
            </form>

            <div class="mt-5 flex items-center justify-between border-t border-[var(--border)]/40 pt-4 text-xs text-[#5e6d64] dark:text-[var(--muted-foreground)]">
                <form method="POST" action="{{ route('auth.verify-otp.send') }}">
                    @csrf
                    <input type="hidden" name="channel" value="email" />
                    <button type="submit" class="font-semibold text-[#214c34] dark:text-[var(--accent-dark)] hover:underline">
                        <i class="fa-solid fa-rotate-right mr-1"></i> Resend OTP code
                    </button>
                </form>

                <a href="/" class="text-[#5e6d64] dark:text-[var(--muted-foreground)] hover:text-[#214c34] dark:hover:text-[var(--foreground)] hover:underline">
                    Verify later &rarr;
                </a>
            </div>
        </div>
    </div>
</div>
@endsection
