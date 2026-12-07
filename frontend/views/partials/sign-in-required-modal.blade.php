<div
    x-show="signInModalOpen"
    x-cloak
    @keydown.escape.window="if (signInModalOpen) closeSignInPrompt()"
    class="fixed inset-0 z-50 flex items-center justify-center p-4"
    role="dialog"
    aria-modal="true"
    aria-labelledby="meramot-signin-modal-title"
    aria-describedby="meramot-signin-modal-desc"
>
    <!-- Backdrop -->
    <div
        x-show="signInModalOpen"
        x-transition:enter="transition ease-out duration-200"
        x-transition:enter-start="opacity-0"
        x-transition:enter-end="opacity-100"
        x-transition:leave="transition ease-in duration-150"
        x-transition:leave-start="opacity-100"
        x-transition:leave-end="opacity-0"
        @click="closeSignInPrompt()"
        class="fixed inset-0 bg-[#0b1f14]/55 backdrop-blur-sm"
    ></div>

    <!-- Elevated Auth-Gate Panel -->
    <div
        x-show="signInModalOpen"
        x-transition:enter="transition ease-out duration-200"
        x-transition:enter-start="opacity-0 scale-95 translate-y-1"
        x-transition:enter-end="opacity-100 scale-100 translate-y-0"
        x-transition:leave="transition ease-in duration-150"
        x-transition:leave-start="opacity-100 scale-100 translate-y-0"
        x-transition:leave-end="opacity-0 scale-95 translate-y-1"
        class="relative z-10 w-full max-w-[400px] overflow-hidden rounded-2xl border border-[var(--border)] bg-white dark:bg-[#131e17] p-6 sm:p-7 shadow-[0_24px_64px_rgba(11,31,20,0.28)]"
    >
        <button
            type="button"
            @click="closeSignInPrompt()"
            aria-label="Close dialog"
            class="absolute right-4 top-4 flex h-8 w-8 items-center justify-center rounded-full text-[var(--muted-foreground)] hover:bg-slate-100 dark:hover:bg-white/10 hover:text-[var(--foreground)] transition cursor-pointer"
        >
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M18 6 6 18"></path>
                <path d="m6 6 12 12"></path>
            </svg>
        </button>

        <div class="mx-auto flex h-12 w-12 items-center justify-center rounded-2xl bg-[var(--mint-100)] dark:bg-[#1c2d22] ring-1 ring-[var(--border)] text-[var(--accent-dark)]">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <rect width="18" height="11" x="3" y="11" rx="2" ry="2"></rect>
                <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                <circle cx="12" cy="16.5" r="1"></circle>
            </svg>
        </div>

        <h3 id="meramot-signin-modal-title" class="mt-4 text-center text-lg font-bold tracking-tight text-[var(--foreground)]">
            Sign in required
        </h3>

        <p id="meramot-signin-modal-desc" class="mt-1.5 text-center text-sm text-[var(--muted-foreground)] leading-relaxed" x-text="signInModalMessage">
            You need to sign in first to continue.
        </p>

        <p class="mt-1.5 text-center text-xs text-[var(--muted-foreground)]/80">
            Your cart items stay saved when you return.
        </p>

        <div class="mt-6 space-y-2.5">
            <a
                :href="signInUrl"
                class="flex w-full items-center justify-center gap-2 rounded-xl bg-[var(--accent-dark)] px-4 py-2.5 text-sm font-semibold text-[var(--accent-foreground)] shadow-sm hover:opacity-95 transition"
            >
                <span>Sign In</span>
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M5 12h14"></path>
                    <path d="m12 5 7 7-7 7"></path>
                </svg>
            </a>
            <a
                :href="registerUrl"
                class="block w-full rounded-xl border border-[var(--border)] bg-transparent hover:bg-[var(--mint-100)]/60 dark:hover:bg-white/5 px-4 py-2.5 text-center text-sm font-semibold text-[var(--foreground)] transition"
            >
                Create Account
            </a>
            <button
                type="button"
                @click="closeSignInPrompt()"
                class="w-full py-1.5 text-center text-xs font-medium text-[var(--muted-foreground)] hover:text-[var(--foreground)] transition cursor-pointer"
            >
                Cancel
            </button>
        </div>
    </div>
</div>
