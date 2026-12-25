@extends('layouts.app')

@section('title', 'Delivery Partner Login | Meramot')

@section('content')
@php
    $submittedPopup = session('application_submitted_popup');
    $currentUser = auth()->user();
    $backHref = !$currentUser
        ? '/login'
        : ($currentUser->role === 'admin'
            ? '/admin'
            : ($currentUser->role === 'vendor' ? '/vendor/dashboard' : '/'));
    $backLabel = !$currentUser
        ? 'Back to Customer & Vendor Sign In'
        : ($currentUser->role === 'admin'
            ? 'Back to Admin Console'
            : ($currentUser->role === 'vendor' ? 'Back to Vendor Workspace' : 'Back to Marketplace Home'));
@endphp
<div
    class="min-h-[80vh] flex items-center justify-center px-4 py-8"
    x-data="{
        showSubmittedModal: {{ $submittedPopup ? 'true' : 'false' }},
        recoverModalOpen: {{ (request()->query('recover') || session('delivery_credentials_sent')) ? 'true' : 'false' }},
        recoverStep: '{{ session('delivery_credentials_sent') ? 'sent' : 'form' }}',
        recoverEmail: @js(session('delivery_credentials_sent', old('lookup_email', ''))),
        recoverSending: false,
        recoverError: '',
        openRecoverModal() {
            const typedEmail = document.querySelector('input[name=company_email]')?.value?.trim() || '';
            this.recoverEmail = typedEmail;
            this.recoverError = '';
            this.recoverSending = false;
            this.recoverStep = 'form';
            this.recoverModalOpen = true;
        },
        async submitRecoverCredentials() {
            this.recoverError = '';
            const email = (this.recoverEmail || '').trim();
            if (!email || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
                this.recoverError = 'Please enter your valid personal email or @meramotbd.com company email.';
                return;
            }
            this.recoverSending = true;
            try {
                const res = await fetch('/delivery/forgot-credentials', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content || '{{ csrf_token() }}'
                    },
                    body: JSON.stringify({ lookup_email: email })
                });
                const data = await res.json().catch(() => ({}));
                if (!res.ok) {
                    this.recoverError = data?.errors?.lookup_email?.[0] || data?.message || 'Unable to re-send credentials right now.';
                    return;
                }
                this.recoverEmail = data.destination || email;
                this.recoverStep = 'sent';
            } catch (e) {
                this.recoverError = 'Network error. Please try again.';
            } finally {
                this.recoverSending = false;
            }
        }
    }"
>
    @if($submittedPopup)
        <div
            x-show="showSubmittedModal"
            x-cloak
            class="fixed inset-0 z-[140] flex items-center justify-center p-4"
        >
            <div class="fixed inset-0 bg-black/50 backdrop-blur-sm" @click="showSubmittedModal = false"></div>
            <div class="relative z-[141] w-full max-w-lg rounded-lg border border-[var(--border)] bg-[var(--card)] p-6 sm:p-7 shadow-2xl space-y-4">
                <div class="flex items-center gap-3">
                    <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-lg bg-emerald-100 text-emerald-800 border border-emerald-300">
                        <i class="fa-solid fa-envelope-circle-check text-xl"></i>
                    </div>
                    <div>
                        <span class="text-[10px] font-bold uppercase tracking-wider text-emerald-800 dark:text-emerald-300">Application Submitted &bull; Pending Review</span>
                        <h2 class="text-xl font-bold text-[var(--foreground)]">Check Your Personal Email for Updates</h2>
                    </div>
                </div>

                <div class="meramot-inset p-4 text-xs text-[var(--foreground)] space-y-2 leading-relaxed">
                    <p>
                        Thank you, <strong>{{ $submittedPopup['name'] ?? 'Applicant' }}</strong>. Your delivery partner application is pending review.
                    </p>
                    <p>
                        Status updates will be sent to <strong class="font-mono underline">{{ $submittedPopup['personal_email'] ?? '' }}</strong>.
                    </p>
                    <ul class="list-disc pl-5 space-y-1 text-[var(--muted-foreground)]">
                        <li><strong class="text-[var(--foreground)]">Approved:</strong> Your <code class="font-mono font-bold text-[var(--foreground)]">@meramotbd.com</code> login credentials will be emailed to you.</li>
                        <li><strong class="text-[var(--foreground)]">Rejected:</strong> Feedback is emailed and shown under <strong class="text-[var(--foreground)]">Check Application Status</strong> for updates.</li>
                    </ul>
                </div>

                <div class="flex flex-col sm:flex-row items-center justify-end gap-2.5 pt-2">
                    <a
                        href="/delivery-agent/status"
                        class="meramot-btn-secondary w-full sm:w-auto min-h-[40px] px-5"
                    >
                        Check Application Status
                    </a>
                    <button
                        type="button"
                        @click="showSubmittedModal = false"
                        class="meramot-btn-primary w-full sm:w-auto min-h-[40px] px-6"
                    >
                        Got It
                    </button>
                </div>
            </div>
        </div>
    @endif

    <div class="flex w-full max-w-[460px] flex-col gap-6">

        <!-- Top Logo -->
        <div class="flex w-full items-center justify-center">
            <a href="/" class="inline-block transition-transform hover:scale-105">
                <img
                    src="/images/meramot.svg"
                    alt="Meramot"
                    class="h-16 w-auto object-contain md:h-20"
                />
            </a>
        </div>

        <!-- Dedicated Delivery Partner Company Login Card -->
        <div class="meramot-panel relative px-5 sm:px-8 py-6 sm:py-7 shadow-xl">
            <a
                href="{{ $backHref }}"
                title="{{ $backLabel }}"
                aria-label="{{ $backLabel }}"
                class="group absolute left-4 sm:left-6 top-5 sm:top-6 inline-flex h-10 w-10 items-center justify-center rounded-full border border-[var(--border)] bg-[var(--mint-100)] text-[var(--foreground)] shadow-sm transition-all duration-200 hover:border-[var(--accent-dark)] hover:bg-[var(--accent-dark)] hover:text-[var(--accent-foreground)] hover:shadow-md"
            >
                <i class="fa-solid fa-arrow-left text-xs transition-transform duration-200 group-hover:-translate-x-0.5"></i>
            </a>

            <div class="mb-5 text-center px-10 sm:px-8">
                <span class="inline-flex items-center gap-1.5 rounded-md bg-[var(--mint-100)] border border-[var(--border)] px-3 py-1 text-[11px] font-bold uppercase tracking-wider text-[var(--accent-dark)] mb-2">
                    <i class="fa-solid fa-motorcycle"></i> Meramot Logistics
                </span>
                <h1 class="text-xl sm:text-2xl font-bold tracking-tight leading-tight text-[var(--foreground)]">
                    Delivery Partner Login
                </h1>
                <p class="mt-1.5 text-xs md:text-sm text-[var(--muted-foreground)]">
                    Sign in with your <code class="font-mono font-semibold text-[var(--foreground)]">@meramotbd.com</code> company credentials.
                </p>
            </div>

            @if($currentUser)
                <div class="mb-4 meramot-inset px-4 py-3 text-xs text-[var(--foreground)] flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                    <span>
                        Signed in as <strong>{{ $currentUser->name ?? 'User' }}</strong>. Enter <code class="font-mono font-bold">@meramotbd.com</code> credentials to switch workspaces.
                    </span>
                    <a href="{{ $backHref }}" class="meramot-btn-primary shrink-0 px-3.5 py-1.5 text-[11px]">
                        Return &rarr;
                    </a>
                </div>
            @endif

            @if(session('success'))
                <div class="mb-4 rounded-lg bg-emerald-50 border border-emerald-200 px-4 py-3 text-xs text-emerald-900 font-semibold">
                    <i class="fa-solid fa-circle-check text-emerald-700 mr-1.5"></i>{{ session('success') }}
                </div>
            @endif

            @if(session('warning'))
                <div class="mb-4 rounded-lg bg-amber-50 border border-amber-300 dark:bg-amber-950/40 dark:border-amber-700/60 px-4 py-3 text-xs text-amber-950 dark:text-amber-100 font-semibold">
                    <i class="fa-solid fa-triangle-exclamation text-amber-700 dark:text-amber-400 mr-1.5"></i>{{ session('warning') }}
                </div>
            @endif

            @if(session('error'))
                <div class="mb-4 rounded-lg bg-rose-50 border border-rose-200 dark:bg-rose-950/40 dark:border-rose-700/60 px-4 py-3 text-xs text-rose-800 dark:text-rose-200 font-semibold">
                    <i class="fa-solid fa-circle-exclamation text-rose-700 dark:text-rose-400 mr-1.5"></i>{{ session('error') }}
                </div>
            @endif

            @if($errors->any())
                <div class="mb-4 rounded-lg bg-rose-50 border border-rose-200 px-4 py-3 text-xs text-rose-800 space-y-1">
                    @foreach($errors->all() as $err)
                        <div><i class="fa-solid fa-circle-exclamation mr-1"></i> {{ $err }}</div>
                    @endforeach
                </div>
            @endif

            <!-- Company Email & Immutable Password Form Box -->
            <form method="POST" action="/delivery/login" class="space-y-4 meramot-inset p-4 sm:p-5">
                @csrf

                <div>
                    <label class="mb-1 block text-xs font-bold uppercase tracking-wider text-[var(--foreground)]">
                        Company Email
                    </label>
                    <input
                        type="email"
                        name="company_email"
                        value="{{ old('company_email') }}"
                        required
                        autocomplete="username"
                        placeholder="yourname@meramotbd.com"
                        class="meramot-input py-3 font-mono min-h-[44px]"
                    />
                </div>

                <div x-data="{ show: false }">
                    <label class="mb-1 block text-xs font-bold uppercase tracking-wider text-[var(--foreground)]">
                        Company Password
                    </label>
                    <div class="relative">
                        <input
                            :type="show ? 'text' : 'password'"
                            name="password"
                            required
                            autocomplete="current-password"
                            placeholder="Enter company password"
                            class="meramot-input pl-3.5 pr-16 py-3 min-h-[44px]"
                        />
                        <button
                            type="button"
                            @click="show = !show"
                            class="absolute right-3.5 top-1/2 -translate-y-1/2 text-xs font-semibold text-[var(--muted-foreground)] hover:text-[var(--foreground)]"
                        >
                            <span x-text="show ? 'Hide' : 'Show'">Show</span>
                        </button>
                    </div>
                </div>

                <button
                    type="submit"
                    class="meramot-btn-primary group w-full rounded-full py-3.5 text-sm min-h-[44px] shadow-md"
                >
                    <span>Sign in as Delivery Partner</span>
                    <i class="fa-solid fa-arrow-right text-xs transition-transform duration-200 group-hover:translate-x-1"></i>
                </button>

                <div class="flex justify-end pt-0.5">
                    <button
                        type="button"
                        @click="openRecoverModal()"
                        data-forgot-credentials-trigger="delivery"
                        class="inline-flex items-center gap-1 text-xs font-bold text-[#1b365d] dark:text-sky-300 underline decoration-current/40 underline-offset-4 hover:text-[var(--accent-dark)] transition-colors"
                    >
                        <span>Forgot credentials?</span>
                    </button>
                </div>
            </form>

            <!-- 2 Required Onboarding & Verification Tiles Below Form Box -->
            <div class="mt-5 space-y-3">
                <a
                    href="/delivery-agent/status"
                    class="meramot-console-tile group flex w-full items-center justify-between gap-3.5 px-4 py-3.5 text-left"
                >
                    <div class="flex items-center gap-3 min-w-0">
                        <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-[var(--border)] bg-[var(--mint-100)] text-[var(--accent-dark)] shadow-sm transition-all duration-200 group-hover:bg-[var(--accent-dark)] group-hover:text-[var(--accent-foreground)]">
                            <i class="fa-solid fa-magnifying-glass-chart text-sm"></i>
                        </div>
                        <div class="min-w-0">
                            <span class="block text-xs md:text-sm font-semibold text-[var(--foreground)]">Check Application Status</span>
                            <span class="block text-[11px] text-[var(--muted-foreground)]">View status, edit documents, or resend credentials</span>
                        </div>
                    </div>
                    <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full border border-[var(--border)] bg-[var(--mint-100)] text-[var(--foreground)] transition-all duration-200 group-hover:translate-x-0.5 group-hover:border-[var(--accent-dark)] group-hover:bg-[var(--accent-dark)] group-hover:text-[var(--accent-foreground)]">
                        <i class="fa-solid fa-arrow-right text-xs"></i>
                    </span>
                </a>

                <a
                    href="/delivery-agent/register"
                    class="meramot-console-tile group flex w-full items-center justify-between gap-3.5 px-4 py-3.5 text-left"
                >
                    <div class="flex items-center gap-3 min-w-0">
                        <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-[var(--border)] bg-[var(--mint-100)] text-[var(--accent-dark)] shadow-sm transition-all duration-200 group-hover:bg-[var(--accent-dark)] group-hover:text-[var(--accent-foreground)]">
                            <i class="fa-solid fa-id-card-clip text-sm"></i>
                        </div>
                        <div class="min-w-0">
                            <span class="block text-xs md:text-sm font-semibold text-[var(--foreground)]">Apply as a delivery agent</span>
                            <span class="block text-[11px] text-[var(--muted-foreground)]">New courier partner? Submit your NID &amp; license</span>
                        </div>
                    </div>
                    <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full border border-[var(--border)] bg-[var(--mint-100)] text-[var(--foreground)] transition-all duration-200 group-hover:translate-x-0.5 group-hover:border-[var(--accent-dark)] group-hover:bg-[var(--accent-dark)] group-hover:text-[var(--accent-foreground)]">
                        <i class="fa-solid fa-arrow-right text-xs"></i>
                    </span>
                </a>
            </div>
        </div>

    </div>

    <!-- Recover Delivery Partner Credentials Dialog & Sent Confirmation Modal -->
    <div
        x-show="recoverModalOpen"
        x-cloak
        @keydown.escape.window="if (recoverModalOpen && !recoverSending) recoverModalOpen = false"
        class="fixed inset-0 z-[110] flex items-center justify-center p-4"
        role="dialog"
        aria-modal="true"
        aria-labelledby="delivery-recover-modal-title"
    >
        <div
            x-show="recoverModalOpen"
            x-transition:enter="transition ease-out duration-200"
            x-transition:enter-start="opacity-0"
            x-transition:enter-end="opacity-100"
            x-transition:leave="transition ease-in duration-150"
            x-transition:leave-start="opacity-100"
            x-transition:leave-end="opacity-0"
            class="absolute inset-0 bg-[#0b1f14]/55 backdrop-blur-sm"
            @click="if (!recoverSending) recoverModalOpen = false"
        ></div>

        <div
            x-show="recoverModalOpen"
            x-transition:enter="transition ease-out duration-200"
            x-transition:enter-start="opacity-0 scale-95 translate-y-2"
            x-transition:enter-end="opacity-100 scale-100 translate-y-0"
            x-transition:leave="transition ease-in duration-150"
            x-transition:leave-start="opacity-100 scale-100 translate-y-0"
            x-transition:leave-end="opacity-0 scale-95 translate-y-2"
            class="relative z-[111] w-full max-w-md overflow-hidden rounded-lg border border-[var(--border)] bg-[var(--card)] shadow-2xl"
        >
            <div class="h-1.5 w-full bg-gradient-to-r from-emerald-500 via-[#214c34] to-emerald-400"></div>

            <!-- Step 1: Lookup Personal or Company Email -->
            <div x-show="recoverStep === 'form'" class="p-6 sm:p-8">
                <div class="flex items-start justify-between gap-3">
                    <div class="flex items-center gap-3">
                        <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg border border-emerald-200 bg-emerald-50 text-[var(--accent-dark)]">
                            <i class="fa-solid fa-key text-base"></i>
                        </div>
                        <div>
                            <h2 id="delivery-recover-modal-title" class="text-lg font-bold text-[var(--foreground)]">Recover Company Credentials</h2>
                            <p class="text-xs text-[var(--muted-foreground)]">Re-send your <code class="font-mono font-bold">@meramotbd.com</code> login &amp; password.</p>
                        </div>
                    </div>
                    <button type="button" @click="recoverModalOpen = false" class="flex h-8 w-8 items-center justify-center rounded-full bg-[var(--mint-100)] text-[var(--foreground)] hover:bg-[var(--mint-200)] transition" aria-label="Close">✕</button>
                </div>

                <form @submit.prevent="submitRecoverCredentials()" class="mt-5 space-y-4">
                    <template x-if="recoverError">
                        <div class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-xs font-medium text-rose-800 space-y-1.5">
                            <div class="flex items-start gap-2">
                                <i class="fa-solid fa-circle-exclamation mt-0.5 shrink-0 text-rose-600"></i>
                                <span x-text="recoverError"></span>
                            </div>
                            <a href="/delivery-agent/status" class="inline-block font-bold text-[var(--accent-dark)] underline">Open Check Application Status &rarr;</a>
                        </div>
                    </template>

                    <div>
                        <label class="mb-1.5 block text-xs font-semibold text-[var(--foreground)]">Personal Email or <code class="font-mono">@meramotbd.com</code> Email</label>
                        <input
                            type="email"
                            x-model="recoverEmail"
                            required
                            autocomplete="email"
                            placeholder="rahim@gmail.com or yourname@meramotbd.com"
                            class="meramot-input py-3 min-h-[44px]"
                        />
                    </div>

                    <p class="text-[11px] leading-relaxed text-[var(--muted-foreground)]">
                        Need to review status or update documents?
                        <a href="/delivery-agent/status" class="font-bold text-[var(--accent-dark)] hover:underline">Check Application Status &rarr;</a>
                    </p>

                    <div class="flex items-center justify-end gap-2.5 pt-1">
                        <button
                            type="button"
                            @click="recoverModalOpen = false"
                            :disabled="recoverSending"
                            class="meramot-btn-secondary min-h-[40px] px-5"
                        >
                            Cancel
                        </button>
                        <button
                            type="submit"
                            :disabled="recoverSending"
                            class="meramot-btn-primary min-h-[40px] px-5 disabled:opacity-60"
                        >
                            <i class="fa-solid" :class="recoverSending ? 'fa-spinner fa-spin' : 'fa-paper-plane'"></i>
                            <span x-text="recoverSending ? 'Sending...' : 'Re-send Credentials'"></span>
                        </button>
                    </div>
                </form>
            </div>

            <!-- Step 2: Sent Confirmation -->
            <div x-show="recoverStep === 'sent'" class="p-6 sm:p-8 text-center">
                <div class="mx-auto mb-5 flex h-16 w-16 items-center justify-center rounded-lg border border-emerald-200 bg-emerald-50 text-emerald-600 shadow-inner">
                    <i class="fa-solid fa-envelope-circle-check text-2xl"></i>
                </div>

                <h2 class="text-xl sm:text-2xl font-bold tracking-tight text-[var(--foreground)]">
                    Company Credentials Re-Sent
                </h2>

                <div class="mt-3 inline-flex max-w-full items-center gap-2 rounded-md border border-[var(--border)] bg-[var(--background)] px-3.5 py-1.5 text-xs font-bold text-[var(--foreground)] shadow-sm">
                    <span class="h-2 w-2 shrink-0 rounded-full bg-emerald-500"></span>
                    <span class="truncate" x-text="recoverEmail"></span>
                </div>

                <p class="mt-3.5 text-sm leading-relaxed text-[var(--muted-foreground)]">
                    Matching approved accounts receive <code class="font-mono font-bold text-[var(--foreground)]">@meramotbd.com</code> credentials at their registered personal email.
                </p>

                <div class="mt-6 space-y-2.5">
                    <button
                        type="button"
                        @click="recoverModalOpen = false"
                        class="meramot-btn-primary w-full py-3 text-sm min-h-[44px]"
                    >
                        Back to Delivery Login
                    </button>
                    <a
                        href="/delivery-agent/status"
                        class="meramot-btn-secondary w-full py-2.5 min-h-[40px]"
                    >
                        Check Application Status
                    </a>
                </div>
            </div>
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
