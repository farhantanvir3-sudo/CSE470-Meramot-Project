@extends('layouts.app')

@section('title', 'Create your account | Sign Up — Meramot')

@section('content')
<div class="min-h-[85vh] flex items-center justify-center px-4 py-8">
    <div class="flex w-full max-w-[460px] flex-col gap-4">
        
        <!-- Top Logo -->
        <div class="flex w-full items-center justify-center mb-2">
            <a href="/" class="inline-block transition-transform hover:scale-105">
                <img
                    src="/images/meramot.svg"
                    alt="Meramot"
                    class="h-16 w-auto object-contain md:h-20"
                />
            </a>
        </div>

        <!-- ── Meramot Sign-Up Card ── -->
        <div class="rounded-lg border border-white/60 dark:border-[var(--border)] bg-white/90 dark:bg-[var(--card)] px-6 sm:px-8 py-6 shadow-2xl backdrop-blur">
            
            <div class="mb-4 text-center">
                <h1 class="text-2xl sm:text-3xl font-bold leading-tight text-[#214c34] dark:text-[var(--foreground)]">
                    Create your account
                </h1>
                <p class="mt-1 text-sm text-[#5e6d64] dark:text-[var(--muted-foreground)]">
                    Sign up to book repairs, compare workshops, and track orders.
                </p>
            </div>

            @if($errors->any())
                <div class="mb-4 rounded-lg bg-red-50/90 dark:bg-red-950/40 border border-red-200 dark:border-red-800/60 px-4 py-3 text-xs font-medium text-red-800 dark:text-red-200 space-y-1.5 shadow-sm">
                    @foreach($errors->all() as $err)
                        <div class="flex items-start gap-2 leading-relaxed">
                            <i class="fa-solid fa-circle-exclamation mt-0.5 shrink-0 text-red-600 dark:text-red-400"></i>
                            <span>{{ $err }}</span>
                        </div>
                    @endforeach
                </div>
            @endif

            <!-- ── Distinct "Sign up with Google" Button (Passwordless Customer Registration) ── -->
            <a
                href="/auth/google?intent=signup"
                class="group relative mb-4 flex w-full items-center justify-center gap-3 overflow-hidden rounded-md border border-[var(--border)] bg-white dark:bg-[var(--mint-100)] px-4 py-3 text-sm font-semibold text-[#203126] dark:text-[var(--foreground)] transition-all duration-300 hover:border-[#214c34]/40 dark:hover:border-[var(--accent-dark)]/50 hover:shadow-[0_0_20px_-5px_rgba(33,76,52,0.3)]"
            >
                <span class="absolute inset-0 -translate-x-full bg-gradient-to-r from-transparent via-[#214c34]/[0.07] to-transparent transition-transform duration-500 group-hover:translate-x-full"></span>
                <svg class="relative h-4 w-4 shrink-0" viewBox="0 0 24 24" aria-hidden="true">
                    <path fill="#4285F4" d="M23.49 12.27c0-.79-.07-1.54-.19-2.27H12v4.51h6.47c-.29 1.48-1.14 2.73-2.4 3.58v2.98h3.86c2.26-2.09 3.56-5.17 3.56-8.8z"/>
                    <path fill="#34A853" d="M12 24c3.24 0 5.95-1.08 7.93-2.91l-3.86-2.98c-1.08.72-2.45 1.16-4.07 1.16-3.12 0-5.77-2.11-6.72-4.96H1.29v3.09C3.26 21.3 7.31 24 12 24z"/>
                    <path fill="#FBBC05" d="M5.28 14.31c-.24-.72-.38-1.49-.38-2.31s.14-1.59.38-2.31V6.6H1.29C.47 8.24 0 10.06 0 12s.47 3.76 1.29 5.4l3.99-3.09z"/>
                    <path fill="#EA4335" d="M12 4.75c1.77 0 3.35.61 4.6 1.8l3.42-3.42C17.95 1.19 15.24 0 12 0 7.31 0 3.26 2.7 1.29 6.6l3.99 3.09c.95-2.85 3.6-4.94 6.72-4.94z"/>
                </svg>
                <span class="relative">Sign up with Google</span>
            </a>

            <div class="mb-4 flex items-center gap-3">
                <div class="h-px flex-1 bg-[var(--border)] opacity-40"></div>
                <span class="text-xs uppercase tracking-[0.2em] text-[#5e6d64] dark:text-[var(--muted-foreground)]">
                    or
                </span>
                <div class="h-px flex-1 bg-[var(--border)] opacity-40"></div>
            </div>

            <form method="POST" action="/register" class="space-y-4" x-data="{
                password: '',
                confirm: '',
                focused: false,
                get hasLength() { return this.password.length >= 8; },
                get hasUpper() { return /[A-Z]/.test(this.password); },
                get hasLower() { return /[a-z]/.test(this.password); },
                get hasNumber() { return /[0-9]/.test(this.password); },
                get hasSpecial() { return /[^A-Za-z0-9]/.test(this.password); }
            }">
                @csrf
                <div>
                    <label class="mb-1 block text-sm font-medium text-[#214c34] dark:text-[var(--foreground)]">
                        Full name
                    </label>
                    <input
                        type="text"
                        name="name"
                        value="{{ old('name') }}"
                        required
                        class="w-full rounded-md border border-[var(--border)] bg-white dark:bg-[var(--mint-100)] px-4 py-3 text-sm text-[var(--foreground)] placeholder:text-[var(--muted-foreground)] outline-none transition focus:border-[#214c34] dark:focus:border-[var(--accent-dark)] focus:ring-2 focus:ring-[#214c34]/20"
                        placeholder="Your full name"
                    />
                </div>

                <div>
                    <label class="mb-1 block text-sm font-medium text-[#214c34] dark:text-[var(--foreground)]">
                        Username
                    </label>
                    <input
                        type="text"
                        name="username"
                        value="{{ old('username') }}"
                        class="w-full rounded-md border border-[var(--border)] bg-white dark:bg-[var(--mint-100)] px-4 py-3 text-sm text-[var(--foreground)] placeholder:text-[var(--muted-foreground)] outline-none transition focus:border-[#214c34] dark:focus:border-[var(--accent-dark)] focus:ring-2 focus:ring-[#214c34]/20"
                        placeholder="Choose a username"
                    />
                </div>

                <div>
                    <label class="mb-1 block text-sm font-medium text-[#214c34] dark:text-[var(--foreground)]">
                        Email
                    </label>
                    <input
                        type="email"
                        name="email"
                        value="{{ old('email') }}"
                        required
                        class="w-full rounded-md border border-[var(--border)] bg-white dark:bg-[var(--mint-100)] px-4 py-3 text-sm text-[var(--foreground)] placeholder:text-[var(--muted-foreground)] outline-none transition focus:border-[#214c34] dark:focus:border-[var(--accent-dark)] focus:ring-2 focus:ring-[#214c34]/20"
                        placeholder="you@example.com"
                    />
                </div>

                <div>
                    <label class="mb-1 block text-sm font-medium text-[#214c34] dark:text-[var(--foreground)]">
                        Phone number
                    </label>
                    <input
                        type="tel"
                        name="phone"
                        autocomplete="tel"
                        inputmode="tel"
                        maxlength="14"
                        value="{{ old('phone') }}"
                        class="w-full rounded-md border border-[var(--border)] bg-white dark:bg-[var(--mint-100)] px-4 py-3 text-sm text-[var(--foreground)] placeholder:text-[var(--muted-foreground)] outline-none transition focus:border-[#214c34] dark:focus:border-[var(--accent-dark)] focus:ring-2 focus:ring-[#214c34]/20"
                        placeholder="01XXXXXXXXX"
                    />
                </div>

                <div>
                    <label class="mb-1 block text-sm font-medium text-[#214c34] dark:text-[var(--foreground)]">
                        Password
                    </label>
                    <input
                        type="password"
                        name="password"
                        x-model="password"
                        @focus="focused = true"
                        @blur="focused = false"
                        autocomplete="new-password"
                        minlength="8"
                        required
                        class="w-full rounded-md border border-[var(--border)] bg-white dark:bg-[var(--mint-100)] px-4 py-3 text-sm text-[var(--foreground)] placeholder:text-[var(--muted-foreground)] outline-none transition focus:border-[#214c34] dark:focus:border-[var(--accent-dark)] focus:ring-2 focus:ring-[#214c34]/20"
                        placeholder="Enter your password"
                    />
                </div>

                <div>
                    <label class="mb-1 block text-sm font-medium text-[#214c34] dark:text-[var(--foreground)]">
                        Confirm password
                    </label>
                    <input
                        type="password"
                        name="password_confirmation"
                        x-model="confirm"
                        autocomplete="new-password"
                        required
                        class="w-full rounded-md border border-[var(--border)] bg-white dark:bg-[var(--mint-100)] px-4 py-3 text-sm text-[var(--foreground)] placeholder:text-[var(--muted-foreground)] outline-none transition focus:border-[#214c34] dark:focus:border-[var(--accent-dark)] focus:ring-2 focus:ring-[#214c34]/20"
                        placeholder="Re-enter your password"
                    />
                    <p x-show="confirm.length > 0 && password !== confirm" class="mt-1 text-xs font-medium text-red-500 dark:text-rose-400 pl-1">
                        Passwords do not match.
                    </p>
                </div>

                @include('partials.password-strength-meter', [
                    'passwordExpr' => 'password',
                    'confirmExpr' => 'confirm',
                    'focusedExpr' => 'focused',
                    'evalVar' => 'regPwEval',
                ])

                <button
                    type="submit"
                    class="w-full rounded-full bg-[#163625] hover:bg-[#1d4630] dark:bg-[var(--accent-dark)] dark:text-[var(--accent-foreground)] dark:hover:opacity-90 py-3.5 text-sm font-semibold text-white shadow-md transition-all duration-200 hover:shadow-[0_12px_24px_-6px_rgba(22,54,37,0.4)]"
                >
                    Create Account
                </button>
            </form>

            <div class="mt-5 text-center text-xs text-[#5e6d64] dark:text-[var(--muted-foreground)] space-y-3 border-t border-[var(--border)]/40 pt-4">
                <p>
                    Already have an account?
                    <a href="/login" class="font-bold text-[#214c34] dark:text-[var(--accent-dark)] hover:underline">
                        Sign in
                    </a>
                </p>

                <a
                    href="/delivery-agent/register"
                    class="group flex items-center justify-between gap-3 rounded-lg border border-[#c8dac2] dark:border-[var(--border)] bg-gradient-to-r from-[#f8fbf6] via-white to-[#eef5ea] dark:from-[var(--mint-100)] dark:via-[var(--card)] dark:to-[var(--mint-200)] px-4 py-2.5 text-left shadow-sm transition-all duration-200 hover:border-[#214c34] dark:hover:border-[var(--accent-dark)] hover:shadow-md"
                >
                    <span class="flex items-center gap-2.5 font-bold text-[#1b365d] dark:text-[var(--foreground)]">
                        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-[#eef5ea] dark:bg-[var(--mint-200)] text-[#163625] dark:text-[var(--accent-dark)] transition-colors group-hover:bg-[#163625] dark:group-hover:bg-[var(--accent-dark)] group-hover:text-[#E4FCD5] dark:group-hover:text-[var(--accent-foreground)]">
                            <i class="fa-solid fa-motorcycle text-xs"></i>
                        </span>
                        <span>Apply as a doorstep delivery courier</span>
                    </span>
                    <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full border border-[#c8dac2] dark:border-[var(--border)] bg-white dark:bg-[var(--mint-100)] text-[#163625] dark:text-[var(--accent-dark)] transition-all duration-200 group-hover:translate-x-0.5 group-hover:bg-[#163625] dark:group-hover:bg-[var(--accent-dark)] group-hover:text-[#E4FCD5] dark:group-hover:text-[var(--accent-foreground)]">
                        <i class="fa-solid fa-arrow-right text-[10px]"></i>
                    </span>
                </a>
            </div>
        </div>

        <!-- ── Golden "Register as a vendor" CTA Tile Below Sign-Up Card ── -->
        <div>
            <a
                href="/vendor/apply"
                class="group flex w-full items-center justify-between gap-3 rounded-lg bg-gradient-to-r from-[#D4AF37] via-[#dfb93f] to-[#c9a32c] px-5 py-3.5 text-sm font-bold text-white shadow-md transition-all duration-200 hover:brightness-105 hover:shadow-[0_12px_26px_-6px_rgba(212,175,55,0.55)]"
            >
                <span class="flex items-center gap-2.5">
                    <i class="fa-solid fa-store"></i>
                    <span>Register as a vendor</span>
                </span>
                <i class="fa-solid fa-arrow-right text-xs transition-transform duration-200 group-hover:translate-x-1"></i>
            </a>
        </div>
    </div>
</div>
<script>
    window.addEventListener('pageshow', function (event) {
        if (event.persisted) {
            window.location.reload();
        }
    });
</script>
@endsection
