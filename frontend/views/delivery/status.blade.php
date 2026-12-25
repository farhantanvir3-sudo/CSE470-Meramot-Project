@extends('layouts.app')

@section('title', 'Check Delivery Application Status | Meramot')

@section('content')
@php
    $isSignedInRider = auth()->check() && in_array(auth()->user()->role, ['delivery_agent', 'delivery'], true);
@endphp
<div class="mx-auto max-w-2xl px-4 py-6 sm:py-8 md:px-6 space-y-6">

    <div class="flex items-start justify-between gap-4">
        <div class="min-w-0">
            <span class="inline-flex items-center gap-1.5 rounded bg-[var(--mint-100)] border border-[var(--border)] px-3 py-0.5 text-[11px] font-bold text-[var(--accent-dark)] mb-2 shadow-sm">
                <i class="fa-solid fa-shield-halved"></i> OTP-Verified Applicant Portal
            </span>
            <h1 class="text-xl sm:text-2xl md:text-3xl font-bold tracking-tight text-[var(--foreground)]">Check Application Status</h1>
            <p class="text-xs md:text-sm text-[var(--muted-foreground)] mt-1 leading-relaxed">
                Verify your personal email via OTP to view status, edit documents, or resend <code class="font-mono font-semibold text-[var(--foreground)]">@meramotbd.com</code> credentials.
            </p>
        </div>
        <a
            href="{{ $isSignedInRider ? '/delivery' : '/delivery/login' }}"
            title="{{ $isSignedInRider ? 'Back to Rider Dashboard' : 'Back to Delivery Partner Login' }}"
            aria-label="{{ $isSignedInRider ? 'Back to Rider Dashboard' : 'Back to Delivery Partner Login' }}"
            class="group mt-1 inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-full border border-[var(--border)] bg-[var(--card)] text-[var(--foreground)] shadow-sm transition-all duration-200 hover:border-[var(--accent-dark)] hover:bg-[var(--accent-dark)] hover:text-[var(--accent-foreground)]"
        >
            <i class="fa-solid fa-arrow-left text-sm transition-transform duration-200 group-hover:-translate-x-0.5"></i>
        </a>
    </div>

    @if($errors->any())
        <div class="rounded-lg border border-rose-300 bg-rose-50 px-5 py-4 text-xs text-rose-800 space-y-1">
            @foreach($errors->all() as $err)
                <div class="font-semibold"><i class="fa-solid fa-circle-exclamation mr-1.5"></i>{{ $err }}</div>
            @endforeach
        </div>
    @endif

    @if(isset($agent) && $agent)
        {{-- STEP 3: OTP-VERIFIED APPLICATION STATUS & CREDENTIAL / EDIT PANEL --}}
        @php
            $status = strtoupper((string) $agent->registration_status);
            $applicantName = $agent->applicant_name ?: ($agent->user?->name ?? 'Delivery Partner Applicant');
        @endphp

        <div class="meramot-panel p-6 md:p-8 shadow-lg space-y-6">
            <div class="flex flex-wrap items-start justify-between gap-3 border-b border-[var(--border)] pb-4">
                <div class="min-w-0">
                    <p class="text-[11px] font-bold uppercase tracking-wider text-[var(--muted-foreground)]">Verified Personal Email</p>
                    <h2 class="text-xl font-bold text-[var(--foreground)]">{{ $applicantName }}</h2>
                    <p class="font-mono text-xs text-[var(--muted-foreground)] break-all">{{ $agent->personal_email }}</p>
                </div>

                <div class="flex items-center gap-2 shrink-0">
                    @if($status === 'APPROVED')
                        <span class="rounded-md bg-emerald-100 border border-emerald-300 px-4 py-1.5 text-xs font-bold text-emerald-900">
                            <i class="fa-solid fa-circle-check mr-1"></i> APPROVED
                        </span>
                    @elseif($status === 'REJECTED')
                        <span class="rounded-md bg-rose-100 border border-rose-300 px-4 py-1.5 text-xs font-bold text-rose-900">
                            <i class="fa-solid fa-circle-xmark mr-1"></i> REJECTED
                        </span>
                    @else
                        <span class="rounded-md bg-amber-100 border border-amber-300 px-4 py-1.5 text-xs font-bold text-amber-900">
                            <i class="fa-solid fa-clock mr-1"></i> PENDING ADMIN APPROVAL
                        </span>
                    @endif
                </div>
            </div>

            {{-- Status-Specific Guidance Box --}}
            @if($status === 'REJECTED')
                <div class="rounded-lg border-2 border-rose-300 bg-rose-50 p-5 space-y-2">
                    <h3 class="text-sm font-bold text-rose-900 flex items-center gap-2">
                        <i class="fa-solid fa-triangle-exclamation text-rose-700"></i>
                        <span>Why Your Application Was Rejected</span>
                    </h3>
                    <p class="text-xs md:text-sm font-semibold text-rose-950 leading-relaxed">
                        {{ $agent->rejection_reason ?: 'Please review and update your submitted identity/license documents.' }}
                    </p>
                    <p class="text-[11px] text-rose-800 pt-1">
                        Click <strong>Edit Application</strong> below to update your information and resubmit for review.
                    </p>
                </div>
            @elseif($status === 'APPROVED')
                <div class="rounded-lg border-2 border-emerald-300 bg-emerald-50/90 p-5 space-y-2">
                    <h3 class="text-sm font-bold text-emerald-950 flex items-center gap-2">
                        <i class="fa-solid fa-id-badge text-emerald-700"></i>
                        <span>Delivery Partner Application Approved</span>
                    </h3>
                    <p class="text-xs text-emerald-900 leading-relaxed">
                        Company login email:
                        <code class="font-mono font-bold bg-[var(--card)] text-[var(--foreground)] px-2 py-0.5 rounded border border-emerald-300">{{ $agent->company_email }}</code>
                    </p>
                    <p class="text-[11px] text-emerald-800">
                        Your credentials were sent to <strong>{{ $agent->personal_email }}</strong>. Click below to resend them.
                    </p>
                </div>
            @else
                <div class="rounded-lg border border-amber-300 bg-amber-50/90 p-5 space-y-1.5">
                    <h3 class="text-sm font-bold text-amber-950 flex items-center gap-2">
                        <i class="fa-solid fa-hourglass-half text-amber-700"></i>
                        <span>Application Under Admin Review</span>
                    </h3>
                    <p class="text-xs text-amber-900 leading-relaxed">
                        Your documents are under review. Credentials will be emailed to <strong>{{ $agent->personal_email }}</strong> upon approval, or you may edit below.
                    </p>
                </div>
            @endif

            {{-- Submitted Details Summary --}}
            <div class="meramot-inset p-4 grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs">
                <div>
                    <span class="text-[var(--muted-foreground)] block">Phone Number</span>
                    <span class="font-bold text-[var(--foreground)] tabular-nums">{{ $agent->applicant_phone ?: ($agent->user?->phone ?? '—') }}</span>
                </div>
                <div>
                    <span class="text-[var(--muted-foreground)] block">Vehicle Type</span>
                    <span class="font-bold capitalize text-[var(--foreground)]">{{ $agent->vehicle_type ?? '—' }}</span>
                </div>
                <div>
                    <span class="text-[var(--muted-foreground)] block">NID Number</span>
                    <span class="font-mono font-bold text-[var(--foreground)] tabular-nums">{{ $agent->nid_number ?? '—' }}</span>
                </div>
                <div>
                    <span class="text-[var(--muted-foreground)] block">Driving License Number</span>
                    <span class="font-mono font-bold text-[var(--foreground)]">{{ $agent->license_number ?? '—' }}</span>
                </div>
            </div>

            {{-- Primary Action Buttons --}}
            <div class="flex flex-col sm:flex-row flex-wrap items-stretch sm:items-center justify-between gap-3 pt-2">
                @if($status !== 'APPROVED')
                    <a
                        href="/delivery-agent/edit"
                        class="meramot-btn-primary group px-6 py-3.5 text-xs md:text-sm min-h-[44px]"
                    >
                        <i class="fa-solid fa-pen-to-square transition-transform duration-200 group-hover:scale-110"></i>
                        <span>Edit Application</span>
                    </a>
                @else
                    <a
                        href="{{ $isSignedInRider ? '/delivery' : '/delivery/login' }}"
                        class="meramot-btn-primary group px-6 py-3.5 text-xs md:text-sm min-h-[44px]"
                    >
                        <i class="fa-solid {{ $isSignedInRider ? 'fa-motorcycle' : 'fa-right-to-bracket' }} transition-transform duration-200 group-hover:translate-x-0.5"></i>
                        <span>{{ $isSignedInRider ? 'Go to Rider Dashboard' : 'Go to Delivery Partner Login' }}</span>
                    </a>
                @endif

                @if($status === 'APPROVED')
                    <form method="POST" action="/delivery-agent/status/resend-credentials" class="inline-flex">
                        @csrf
                        <button
                            type="submit"
                            class="meramot-btn-secondary group w-full px-5 py-3 text-xs min-h-[44px] border-[var(--accent-dark)]/40"
                        >
                            <i class="fa-solid fa-key transition-transform duration-200 group-hover:rotate-12"></i>
                            <span>Forgot Company Credentials? Email Again</span>
                        </button>
                    </form>
                @endif

                <form method="POST" action="/delivery-agent/status/reset" class="inline-flex sm:ml-auto">
                    @csrf
                    <button type="submit" class="meramot-btn-secondary min-h-[40px] px-4">
                        <i class="fa-solid fa-rotate-left text-[11px]"></i>
                        <span>Check another email</span>
                    </button>
                </form>
            </div>
        </div>

    @elseif(!empty($pendingEmail))
        {{-- STEP 2: ENTER 6-DIGIT OTP SENT TO PERSONAL EMAIL --}}
        <div class="meramot-panel p-6 md:p-8 shadow-lg space-y-5">
            <div>
                <span class="text-[11px] font-bold uppercase tracking-wider text-emerald-800 dark:text-emerald-300">Step 2 of 2 &bull; Verify Identity</span>
                <h2 class="text-xl font-bold text-[var(--foreground)] mt-1">Enter 6-Digit Verification OTP</h2>
                <p class="text-xs text-[var(--muted-foreground)] mt-1">
                    Enter the 6-digit verification code sent to <strong class="font-mono text-[var(--foreground)]">{{ $pendingEmail }}</strong>.
                </p>
            </div>

            <form method="POST" action="/delivery-agent/status/verify-otp" class="space-y-4">
                @csrf
                <input type="hidden" name="personal_email" value="{{ $pendingEmail }}">
                <div>
                    <label class="mb-1 block text-xs font-bold uppercase tracking-wider text-[var(--foreground)]">6-Digit OTP Code</label>
                    <input
                        type="text"
                        name="otp"
                        inputmode="numeric"
                        pattern="[0-9]{6}"
                        data-digits-only
                        maxlength="6"
                        required
                        autofocus
                        placeholder="000000"
                        class="meramot-input py-3.5 text-center font-mono text-2xl font-bold tracking-[0.4em] min-h-[52px]"
                    />
                </div>

                <button
                    type="submit"
                    class="meramot-btn-primary group w-full rounded-full py-3.5 text-sm min-h-[44px]"
                >
                    <span>Verify OTP &amp; View Application Status</span>
                    <i class="fa-solid fa-arrow-right text-xs transition-transform duration-200 group-hover:translate-x-1"></i>
                </button>
            </form>

            <div class="flex flex-wrap items-center justify-between gap-2 pt-3 border-t border-[var(--border)] text-xs">
                <form method="POST" action="/delivery-agent/status/send-otp">
                    @csrf
                    <input type="hidden" name="personal_email" value="{{ $pendingEmail }}">
                    <button type="submit" class="meramot-btn-secondary min-h-[38px] px-4">
                        <i class="fa-solid fa-paper-plane text-[11px]"></i>
                        <span>Resend OTP</span>
                    </button>
                </form>

                <form method="POST" action="/delivery-agent/status/reset">
                    @csrf
                    <button type="submit" class="meramot-btn-secondary min-h-[38px] px-4 text-[var(--muted-foreground)] hover:text-[var(--foreground)]">
                        <i class="fa-solid fa-envelope text-[11px]"></i>
                        <span>Use a different personal email</span>
                    </button>
                </form>
            </div>
        </div>

    @else
        {{-- STEP 1: ENTER PERSONAL EMAIL TO RECEIVE OTP --}}
        <div class="meramot-panel p-6 md:p-8 shadow-lg space-y-5">
            <div>
                <span class="text-[11px] font-bold uppercase tracking-wider text-[var(--accent-dark)]">Step 1 of 2 &bull; Applicant Verification</span>
                <h2 class="text-xl font-bold text-[var(--foreground)] mt-1">Verify Your Personal Email</h2>
                <p class="text-xs text-[var(--muted-foreground)] mt-1">
                    Enter your application personal email to receive a 6-digit verification code.
                </p>
            </div>

            <form method="POST" action="/delivery-agent/status/send-otp" class="space-y-4">
                @csrf
                <div>
                    <label class="mb-1 block text-xs font-bold uppercase tracking-wider text-[var(--foreground)]">Personal Email Address</label>
                    <input
                        type="email"
                        name="personal_email"
                        value="{{ old('personal_email') }}"
                        required
                        placeholder="e.g. kamal.hossain@gmail.com"
                        class="meramot-input py-3 min-h-[44px]"
                    />
                </div>

                <button
                    type="submit"
                    class="meramot-btn-primary group w-full rounded-full py-3.5 text-sm min-h-[44px]"
                >
                    <span>Send Verification OTP</span>
                    <i class="fa-solid fa-arrow-right text-xs transition-transform duration-200 group-hover:translate-x-1"></i>
                </button>
            </form>

            <div class="border-t border-[var(--border)] pt-4">
                <a
                    href="/delivery-agent/register"
                    class="meramot-inset group flex items-center justify-between gap-4 p-4 shadow-sm transition-all duration-200 hover:border-[var(--accent-dark)] hover:bg-[var(--mint-200)]/60"
                >
                    <div class="flex items-center gap-3.5 min-w-0">
                        <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg border border-[var(--border)] bg-[var(--card)] text-[var(--accent-dark)] shadow-sm transition-all duration-200 group-hover:bg-[var(--accent-dark)] group-hover:text-[var(--accent-foreground)]">
                            <i class="fa-solid fa-id-card-clip text-sm"></i>
                        </div>
                        <div class="min-w-0">
                            <span class="block text-[10px] font-bold uppercase tracking-wider text-[var(--muted-foreground)]">Haven't applied yet?</span>
                            <span class="block text-xs md:text-sm font-semibold text-[var(--foreground)]">Apply as a delivery agent</span>
                            <span class="block text-[11px] text-[var(--muted-foreground)]">Submit your personal email, NID &amp; license to get verified</span>
                        </div>
                    </div>
                    <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full border border-[var(--border)] bg-[var(--card)] text-[var(--foreground)] transition-all duration-200 group-hover:translate-x-0.5 group-hover:border-[var(--accent-dark)] group-hover:bg-[var(--accent-dark)] group-hover:text-[var(--accent-foreground)]">
                        <i class="fa-solid fa-arrow-right text-xs"></i>
                    </span>
                </a>
            </div>
        </div>
    @endif

</div>

@if(session('credentials_emailed_popup'))
    <div
        x-data="{ emailSentPopupOpen: true }"
        x-show="emailSentPopupOpen"
        x-cloak
        @keydown.escape.window="emailSentPopupOpen = false"
        class="fixed inset-0 z-[110] flex items-center justify-center p-4"
        role="dialog"
        aria-modal="true"
        aria-labelledby="delivery-email-sent-title"
    >
        <div class="absolute inset-0 bg-[#0b1f14]/55 backdrop-blur-sm" @click="emailSentPopupOpen = false"></div>

        <div class="relative z-[111] w-full max-w-md overflow-hidden rounded-lg border border-[var(--border)] bg-[var(--card)] shadow-2xl">
            <div class="h-1.5 w-full bg-gradient-to-r from-emerald-500 via-[#214c34] to-emerald-400"></div>

            <div class="p-6 sm:p-8 text-center">
                <div class="mx-auto mb-5 flex h-16 w-16 items-center justify-center rounded-lg border border-emerald-200 bg-emerald-50 text-emerald-600 shadow-inner">
                    <i class="fa-solid fa-envelope-circle-check text-2xl"></i>
                </div>

                <h2 id="delivery-email-sent-title" class="text-xl sm:text-2xl font-bold tracking-tight text-[var(--foreground)]">
                    Email Sent Successfully
                </h2>

                <div class="mt-3 inline-flex max-w-full items-center gap-2 rounded-md border border-[var(--border)] bg-[var(--background)] px-3.5 py-1.5 text-xs font-bold text-[var(--foreground)] shadow-sm">
                    <span class="h-2 w-2 shrink-0 rounded-full bg-emerald-500"></span>
                    <span class="truncate">{{ session('credentials_emailed_popup') }}</span>
                </div>

                <p class="mt-3.5 text-sm leading-relaxed text-[var(--muted-foreground)]">
                    Your <code class="font-mono font-bold text-[var(--foreground)]">@meramotbd.com</code> company credentials have been sent to your personal inbox.
                </p>

                <div class="mt-6">
                    <button
                        type="button"
                        @click="emailSentPopupOpen = false"
                        class="meramot-btn-primary w-full py-3 text-sm min-h-[44px]"
                    >
                        Okay, Got It
                    </button>
                </div>
            </div>
        </div>
    </div>
@endif
@endsection
