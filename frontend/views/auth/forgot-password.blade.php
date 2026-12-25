@extends('layouts.app')

@section('title', 'Set New Password | Meramot')

@section('content')
<div
    class="min-h-[80vh] flex items-center justify-center px-4 py-8"
    x-data="{
        password: '',
        passwordConfirmation: '',
        pwFocused: false,
        showPass: false,
        showConfirmPass: false
    }"
>
    <div class="flex w-full max-w-[460px] flex-col gap-6">

        <div class="flex w-full items-center justify-center">
            <a href="/" class="inline-block transition-transform hover:scale-105">
                <img
                    src="/images/meramot.svg"
                    alt="Meramot"
                    class="h-16 w-auto object-contain md:h-20"
                />
            </a>
        </div>

        <div class="meramot-panel relative rounded-[26px] px-6 sm:px-8 py-7 shadow-2xl">
            <a
                href="/login"
                title="Back to Sign In"
                aria-label="Back to Sign In"
                data-console-plain
                class="group absolute left-5 top-6 inline-flex h-10 w-10 items-center justify-center rounded-full border border-[var(--tile-border-idle)] bg-[var(--mint-100)] text-[var(--foreground)] shadow-sm transition-all duration-200 hover:border-[var(--tile-border-hover)] hover:bg-[var(--accent-dark)] hover:text-[var(--accent-foreground)]"
            >
                <i class="fa-solid fa-arrow-left text-xs transition-transform duration-200 group-hover:-translate-x-0.5"></i>
            </a>

            <div class="mb-5 text-center px-8">
                <span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 dark:bg-emerald-950/50 border border-emerald-200 dark:border-emerald-800/60 px-3 py-1 text-[11px] font-bold uppercase tracking-wider text-emerald-900 dark:text-emerald-200 mb-2">
                    <i class="fa-solid fa-shield-halved"></i> Identity Verified
                </span>
                <h1 class="text-2xl sm:text-3xl font-bold leading-tight text-[#214c34] dark:text-[var(--foreground)]">
                    Set New Password
                </h1>
                <p class="mt-1.5 text-xs sm:text-sm text-[#5e6d64] dark:text-[var(--muted-foreground)]">
                    Create a strong new password for your account.
                </p>
                @if(!empty($maskedEmail))
                    <p class="mt-2 inline-flex items-center gap-1.5 rounded-full border border-[var(--border)] bg-[var(--mint-100)] px-3 py-1 font-mono text-xs font-bold text-[var(--foreground)]">
                        <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>
                        <span>{{ $maskedEmail }}</span>
                    </p>
                @endif
            </div>

            @if($errors->any())
                <div class="mb-4 rounded-lg bg-red-50/90 dark:bg-red-950/40 border border-red-200 dark:border-red-800/60 px-4 py-3 text-xs font-medium text-red-800 dark:text-red-200 space-y-1">
                    @foreach($errors->all() as $err)
                        <div class="flex items-start gap-2">
                            <i class="fa-solid fa-circle-exclamation mt-0.5 shrink-0 text-red-600 dark:text-red-400"></i>
                            <span>{{ $err }}</span>
                        </div>
                    @endforeach
                </div>
            @endif

            <form method="POST" action="/forgot-password/reset" class="space-y-4">
                @csrf
                <input type="hidden" name="reset_token" value="{{ $token ?? '' }}" />

                <div>
                    <label class="mb-1 block text-xs font-bold uppercase tracking-wider text-[#214c34] dark:text-[var(--foreground)]">
                        New Password
                    </label>
                    <div class="relative">
                        <input
                            :type="showPass ? 'text' : 'password'"
                            name="password"
                            x-model="password"
                            @focus="pwFocused = true"
                            @blur="pwFocused = false"
                            autocomplete="new-password"
                            minlength="8"
                            required
                            autofocus
                            placeholder="Minimum 8 characters"
                            class="meramot-input w-full pl-4 pr-16 py-3 text-sm"
                        />
                        <button
                            type="button"
                            data-console-plain
                            @click="showPass = !showPass"
                            class="absolute right-4 top-1/2 -translate-y-1/2 text-xs font-semibold text-[#5e6d64] dark:text-[var(--muted-foreground)] hover:text-[#214c34] dark:hover:text-[var(--foreground)]"
                        >
                            <span x-text="showPass ? 'Hide' : 'Show'">Show</span>
                        </button>
                    </div>

                    @include('partials.password-strength-meter', [
                        'passwordExpr' => 'password',
                        'confirmExpr' => 'passwordConfirmation',
                        'focusedExpr' => 'pwFocused',
                        'evalVar' => 'resetPwEval',
                    ])
                </div>

                <div>
                    <label class="mb-1 block text-xs font-bold uppercase tracking-wider text-[#214c34] dark:text-[var(--foreground)]">
                        Confirm New Password
                    </label>
                    <div class="relative">
                        <input
                            :type="showConfirmPass ? 'text' : 'password'"
                            name="password_confirmation"
                            x-model="passwordConfirmation"
                            autocomplete="new-password"
                            minlength="8"
                            required
                            placeholder="Re-enter new password"
                            class="meramot-input w-full pl-4 pr-16 py-3 text-sm"
                        />
                        <button
                            type="button"
                            data-console-plain
                            @click="showConfirmPass = !showConfirmPass"
                            class="absolute right-4 top-1/2 -translate-y-1/2 text-xs font-semibold text-[#5e6d64] dark:text-[var(--muted-foreground)] hover:text-[#214c34] dark:hover:text-[var(--foreground)]"
                        >
                            <span x-text="showConfirmPass ? 'Hide' : 'Show'">Show</span>
                        </button>
                    </div>
                </div>

                <button
                    type="submit"
                    class="meramot-btn-primary w-full py-3.5 text-sm font-semibold"
                >
                    Save New Password
                </button>
            </form>

            <div class="mt-5 pt-4 border-t border-[var(--border)]/40 text-center text-xs text-[#5e6d64] dark:text-[var(--muted-foreground)]">
                <a href="/login" class="font-bold text-[#214c34] dark:text-[var(--accent-dark)] hover:underline">Back to Sign In</a>
            </div>
        </div>
    </div>
</div>
@endsection
