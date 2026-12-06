<div
    x-show="signInModalOpen"
    x-cloak
    @click.self="closeSignInPrompt()"
    class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 backdrop-blur-[2px] p-4"
    role="dialog"
    aria-modal="true"
    aria-labelledby="meramot-signin-modal-title"
>
    <div class="w-full max-w-md rounded-xl border border-[var(--border)] bg-[var(--card)] p-6 shadow-2xl space-y-4">
        <div class="flex items-start justify-between gap-3">
            <div class="flex items-center gap-3">
                <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-[var(--mint-100)] border border-[var(--border)] text-[var(--accent-dark)]">
                    <i class="fa-solid fa-user-lock"></i>
                </div>
                <div>
                    <h3 id="meramot-signin-modal-title" class="text-base font-bold text-[var(--foreground)]">
                        Sign in required
                    </h3>
                </div>
            </div>
            <button
                type="button"
                @click="closeSignInPrompt()"
                aria-label="Close dialog"
                class="flex h-8 w-8 items-center justify-center rounded-md text-[var(--muted-foreground)] hover:bg-[var(--mint-100)] hover:text-[var(--foreground)] transition"
            >
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <p class="text-xs sm:text-sm text-[var(--muted-foreground)] leading-relaxed" x-text="signInModalMessage">
            You need to sign in first to continue.
        </p>

        <div class="flex flex-col-reverse sm:flex-row sm:items-center sm:justify-end gap-2 pt-2">
            <button
                type="button"
                @click="closeSignInPrompt()"
                class="rounded-md border border-[var(--border)] bg-transparent px-4 py-2.5 text-xs font-semibold text-[var(--foreground)] hover:bg-[var(--mint-100)] transition"
            >
                Cancel
            </button>
            <a
                :href="registerUrl"
                class="rounded-md border border-[var(--border)] bg-[var(--mint-100)] px-4 py-2.5 text-center text-xs font-bold text-[var(--foreground)] hover:bg-[var(--mint-200)] transition"
            >
                Create Account
            </a>
            <a
                :href="signInUrl"
                class="rounded-md bg-[var(--accent-dark)] px-5 py-2.5 text-center text-xs font-bold text-[var(--accent-foreground)] shadow hover:opacity-90 transition inline-flex items-center justify-center gap-1.5"
            >
                <i class="fa-solid fa-right-to-bracket"></i>
                <span>Sign In</span>
            </a>
        </div>
    </div>
</div>
