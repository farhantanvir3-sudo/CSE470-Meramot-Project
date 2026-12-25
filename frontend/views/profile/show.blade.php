@extends('layouts.app')

@section('title', 'My Profile | Meramot')

@section('content')
<div
    class="mx-auto max-w-4xl px-4 py-8 md:px-6"
    x-data="{
        editing: {{ $errors->any() || request()->boolean('edit') ? 'true' : 'false' }},
        showDeleteConfirm: false,
        deleting: false,
        addressInputMode: @js(($user->latitude && $user->longitude) ? 'MAP' : 'MANUAL'),
        addressConfirmed: {{ !empty($user->address) ? 'true' : 'false' }},
        manualConfirmError: '',
        avatarPreview: @js($user->avatar_url ?? ''),
        draft: {
            name: @js(old('name', $user->name ?? '')),
            phone: @js(old('phone', $user->phone ?? '')),
            address: @js(old('address', $user->address ?? '')),
            city: @js(old('city', $user->city ?? 'Dhaka')),
            area: @js(old('area', $user->area ?? '')),
            latitude: @js(old('latitude', $user->latitude ?? '')),
            longitude: @js(old('longitude', $user->longitude ?? ''))
        },
        otpModalOpen: false,
        otpChannel: 'email',
        otpCode: '',
        otpSending: false,
        otpVerifying: false,
        otpStepSent: false,
        otpFeedback: '',
        otpError: '',
        handleAvatarFile(event) {
            const file = event.target.files?.[0];
            if (!file) return;
            this.avatarPreview = URL.createObjectURL(file);
        },
        applyMapLocation(loc) {
            if (!loc) return;
            this.editing = true;
            this.addressInputMode = 'MAP';
            this.draft.address = loc.address || this.draft.address;
            this.draft.city = loc.city || this.draft.city || 'Dhaka';
            this.draft.area = loc.area || this.draft.area || '';
            this.draft.latitude = typeof loc.lat === 'number' ? loc.lat.toFixed(6) : '';
            this.draft.longitude = typeof loc.lng === 'number' ? loc.lng.toFixed(6) : '';
            this.addressConfirmed = Boolean(this.draft.address);
            this.manualConfirmError = '';
        },
        confirmManualAddress() {
            this.manualConfirmError = '';
            if (!this.draft.address || !this.draft.address.trim()) {
                this.manualConfirmError = 'Please enter your full street, house, and road delivery address first.';
                return;
            }
            if (!this.draft.city || !this.draft.city.trim()) {
                this.draft.city = 'Dhaka';
            }
            this.addressInputMode = 'MANUAL';
            this.draft.latitude = '';
            this.draft.longitude = '';
            this.addressConfirmed = true;
            window.dispatchEvent(new CustomEvent('meramot-toast', {
                detail: { message: 'Manual delivery address confirmed. Click Save Changes to update your profile.', type: 'success' }
            }));
        },
        openOtpModal(channel) {
            this.otpChannel = channel;
            this.otpCode = '';
            this.otpStepSent = false;
            this.otpFeedback = '';
            this.otpError = '';
            this.otpModalOpen = true;
        },
        async sendOtpNow() {
            this.otpSending = true;
            this.otpError = '';
            this.otpFeedback = '';
            try {
                const resp = await fetch('/api/verification/send-otp', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content
                    },
                    body: JSON.stringify({ channel: this.otpChannel })
                });
                const data = await resp.json();
                if (!resp.ok) throw new Error(data.message || 'Could not send OTP.');
                this.otpFeedback = data.message || 'Verification code sent!';
                this.otpStepSent = true;
            } catch (err) {
                this.otpError = err.message || 'Failed to send verification code.';
            } finally {
                this.otpSending = false;
            }
        },
        async verifyOtpNow() {
            if (!this.otpCode.trim()) {
                this.otpError = 'Please enter the 6-digit OTP code.';
                return;
            }
            this.otpVerifying = true;
            this.otpError = '';
            this.otpFeedback = '';
            try {
                const resp = await fetch('/api/verification/verify-otp', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content
                    },
                    body: JSON.stringify({ channel: this.otpChannel, otp: this.otpCode.trim() })
                });
                const data = await resp.json();
                if (!resp.ok) throw new Error(data.message || 'Invalid OTP code.');
                this.otpFeedback = data.message || 'Verified!';
                setTimeout(() => window.location.reload(), 700);
            } catch (err) {
                this.otpError = err.message || 'OTP verification failed.';
            } finally {
                this.otpVerifying = false;
            }
        }
    }"
    @meramot-location-changed.window="applyMapLocation($event.detail)"
>
    <!-- Top Header Row -->
    <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
        <div class="flex items-center gap-2 text-xs text-[var(--muted-foreground)]">
            <a href="/" class="hover:underline">Home</a>
            <span>/</span>
            <span class="font-semibold text-[var(--foreground)]">Account Profile</span>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <a
                href="/notifications"
                class="meramot-btn-secondary min-h-[40px] px-4 text-xs md:text-sm"
            >
                <i class="fa-regular fa-bell"></i> Notifications
            </a>
            @if(($user->role ?? '') === 'admin')
                <a
                    href="/admin"
                    class="meramot-btn-primary min-h-[40px] px-5 text-xs md:text-sm"
                >
                    <i class="fa-solid fa-shield-halved mr-1"></i>Admin Console
                </a>
            @elseif(($user->role ?? '') === 'vendor')
                <a
                    href="/vendor/dashboard"
                    class="meramot-btn-primary min-h-[40px] px-5 text-xs md:text-sm"
                >
                    <i class="fa-solid fa-store mr-1"></i>Vendor Dashboard
                </a>
            @endif
            <a
                href="/"
                class="meramot-btn-secondary min-h-[40px] border-[var(--accent-dark)] px-5 text-xs md:text-sm text-[var(--accent-dark)]"
            >
                Back to home
            </a>
        </div>
    </div>

    @if(session('success'))
        <div class="mb-5 rounded-lg border border-emerald-300 dark:border-emerald-700/60 bg-emerald-50 dark:bg-emerald-950/40 px-5 py-3.5 text-sm font-medium text-emerald-900 dark:text-emerald-200 flex items-center gap-2.5 shadow-sm">
            <i class="fa-solid fa-circle-check text-emerald-700 dark:text-emerald-400"></i>
            <span>{{ session('success') }}</span>
        </div>
    @endif

    @if($errors->any())
        <div class="mb-5 rounded-lg border border-rose-300 dark:border-rose-700/60 bg-rose-50 dark:bg-rose-950/40 px-5 py-3.5 text-xs text-rose-800 dark:text-rose-200 space-y-1">
            @foreach($errors->all() as $error)
                <div class="font-semibold"><i class="fa-solid fa-circle-exclamation mr-1"></i>{{ $error }}</div>
            @endforeach
        </div>
    @endif

    {{-- Prompt Banner if Phone or Delivery Address Not Yet Set (e.g., Fresh Google Sign-Up) --}}
    @if($user->role === 'customer' && !$user->isBanned() && (empty($user->phone) || empty($user->address)))
        <div class="mb-6 meramot-panel !border-amber-300 dark:!border-amber-700/60 bg-amber-50/95 dark:bg-amber-950/35 p-5 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
            <div class="space-y-1">
                <span class="inline-flex items-center gap-1.5 rounded-full bg-amber-600 px-3 py-0.5 text-[10px] font-semibold uppercase text-white">
                    <i class="fa-solid fa-truck-fast"></i> Ready for Doorstep Delivery
                </span>
                <h2 class="text-sm md:text-base font-bold text-amber-950 dark:text-amber-100">
                    Add your {{ empty($user->phone) && empty($user->address) ? 'phone number & delivery address' : (empty($user->phone) ? 'phone number' : 'delivery address') }}
                </h2>
                <p class="text-xs text-amber-900/80 dark:text-amber-200/85">
                    Save your mobile number and default address for faster checkout across repairs, service packages, and spare parts.
                </p>
            </div>
            <button
                type="button"
                @click="editing = true"
                x-show="!editing"
                class="meramot-btn-primary min-h-[40px] shrink-0"
            >
                Complete Details Now
            </button>
        </div>
    @endif

    @if($user->role === 'customer' && is_array($customerStats ?? null))
        <!-- Customer Account Console Shortcuts -->
        <section class="mb-6 grid grid-cols-2 sm:grid-cols-4 gap-3 tabular-nums">
            <a href="/requests" class="meramot-console-tile group block p-4">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-[10px] font-bold uppercase text-[var(--muted-foreground)]">My Orders</span>
                    <span class="flex h-7 w-7 items-center justify-center rounded-[10px] bg-[var(--mint-100)] text-[var(--accent-dark)]"><i class="fa-solid fa-box text-xs"></i></span>
                </div>
                <div class="mt-2 text-2xl font-bold text-[var(--foreground)]">{{ (int) ($customerStats['orders'] ?? 0) }}</div>
                <span class="text-[11px] font-semibold text-[var(--accent-dark)] group-hover:underline">Track orders &rarr;</span>
            </a>
            <a href="/requests?filter=WARRANTY" class="meramot-console-tile group block p-4">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-[10px] font-bold uppercase text-[var(--muted-foreground)]">Warranties</span>
                    <span class="flex h-7 w-7 items-center justify-center rounded-[10px] bg-emerald-100 text-emerald-800"><i class="fa-solid fa-shield-halved text-xs"></i></span>
                </div>
                <div class="mt-2 text-2xl font-bold text-[var(--accent-dark)]">{{ (int) ($customerStats['active_warranties'] ?? 0) }}</div>
                <span class="text-[11px] font-semibold text-[var(--accent-dark)] group-hover:underline">Active coverage &rarr;</span>
            </a>
            <a href="#my-reviews" class="meramot-console-tile group block p-4">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-[10px] font-bold uppercase text-[var(--muted-foreground)]">My Reviews</span>
                    <span class="flex h-7 w-7 items-center justify-center rounded-[10px] bg-amber-100 text-amber-700"><i class="fa-solid fa-star text-xs"></i></span>
                </div>
                <div class="mt-2 text-2xl font-bold text-amber-500">{{ (int) ($customerStats['reviews'] ?? 0) }}</div>
                <span class="text-[11px] font-semibold text-[var(--accent-dark)] group-hover:underline">View ratings &rarr;</span>
            </a>
            <a href="/support" class="meramot-console-tile group block p-4">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-[10px] font-bold uppercase text-[var(--muted-foreground)]">Support</span>
                    <span class="flex h-7 w-7 items-center justify-center rounded-[10px] bg-sky-100 text-sky-800"><i class="fa-solid fa-headset text-xs"></i></span>
                </div>
                <div class="mt-2 text-2xl font-bold text-[var(--foreground)]">{{ (int) ($customerStats['open_tickets'] ?? 0) }}</div>
                <span class="text-[11px] font-semibold text-[var(--accent-dark)] group-hover:underline">Open help desk &rarr;</span>
            </a>
        </section>
    @endif

    <!-- Main Profile Card (Matches Reference Profile Dashboard + Dual Address Picker) -->
    <form method="POST" action="{{ route('profile.update') }}" enctype="multipart/form-data" class="meramot-panel p-4 sm:p-6 md:p-8">
        @csrf

        <div class="flex flex-col gap-6 md:flex-row md:items-center md:justify-between">
            <div>
                <div class="flex flex-wrap items-center gap-2">
                    <p class="text-xs md:text-sm font-semibold uppercase tracking-[0.2em] text-[var(--muted-foreground)]">
                        Profile
                    </p>
                    @if(!empty($user->google_id))
                        <span class="inline-flex items-center gap-1.5 rounded bg-white/90 dark:bg-[var(--mint-100)] border border-[var(--border)] px-3 py-0.5 text-[11px] font-semibold text-[var(--foreground)]">
                            <i class="fa-brands fa-google text-[#4285F4]"></i> Connected with Google
                        </span>
                    @endif
                </div>
                <h1 class="mt-2 text-2xl sm:text-3xl font-bold text-[var(--foreground)]">
                    Hi, {{ $firstName }}
                </h1>
                <p class="mt-1.5 text-xs sm:text-sm text-[var(--muted-foreground)]">
                    Manage your account details, contact phone, and delivery address anytime.
                </p>
            </div>

            <!-- Avatar Preview & Upload -->
            <div class="flex flex-col items-center gap-2.5">
                <template x-if="avatarPreview">
                    <div class="relative h-20 w-20 overflow-hidden rounded-lg border border-[var(--border)] bg-[var(--card)] shadow-sm">
                        <img :src="avatarPreview" alt="Profile Avatar" class="h-full w-full object-cover">
                    </div>
                </template>
                <template x-if="!avatarPreview">
                    <div class="grid h-20 w-20 place-items-center rounded-lg bg-[var(--mint-100)] border border-[var(--border)] text-3xl font-bold text-[var(--accent-dark)]">
                        {{ strtoupper(substr($firstName, 0, 1)) }}
                    </div>
                </template>

                <div x-show="editing" x-cloak class="flex justify-center">
                    <label class="cursor-pointer rounded-md bg-[var(--mint-100)] border border-[var(--border)] px-4 py-1.5 text-xs font-semibold text-[var(--accent-dark)] transition hover:bg-[var(--mint-200)]">
                        <span x-text="avatarPreview ? 'Change picture' : 'Upload picture'">Upload picture</span>
                        <input
                            type="file"
                            name="avatar"
                            accept="image/png,image/jpeg,image/webp"
                            class="hidden"
                            @change="handleAvatarFile($event)"
                        >
                    </label>
                </div>
            </div>
        </div>

        <!-- Core Profile Fields Grid -->
        <div class="mt-8 grid gap-4 md:grid-cols-2">
            <!-- 1. Full Name -->
            <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-100)] p-4 sm:p-5 min-w-0">
                <p class="text-[11px] font-bold uppercase tracking-[0.16em] text-[var(--muted-foreground)]">
                    Full name
                </p>
                <template x-if="editing">
                    <input
                        type="text"
                        name="name"
                        x-model="draft.name"
                        required
                        class="meramot-input mt-2 py-2.5 text-sm md:text-base font-medium"
                        placeholder="Your full name"
                    >
                </template>
                <template x-if="!editing">
                    <p class="mt-2 break-words text-base font-medium text-[var(--foreground)]">
                        {{ $user->name ?: 'Not provided' }}
                    </p>
                </template>
            </div>

            <!-- 2. Username (Read-Only) -->
            <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-100)] p-4 sm:p-5 min-w-0">
                <p class="text-[11px] font-bold uppercase tracking-[0.16em] text-[var(--muted-foreground)]">
                    Username
                </p>
                <p class="mt-2 break-words text-base font-medium text-[var(--foreground)]">
                    {{ $user->username ?: 'Not provided' }}
                </p>
            </div>

            <!-- 3. Email (Read-Only + Verification Status) -->
            <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-100)] p-4 sm:p-5 min-w-0">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <p class="text-[11px] font-bold uppercase tracking-[0.16em] text-[var(--muted-foreground)]">
                        Email
                    </p>
                    @if($user->is_email_verified)
                        <span class="rounded bg-emerald-100 px-2.5 py-0.5 text-[11px] font-bold text-emerald-800">
                            <i class="fa-solid fa-circle-check mr-1"></i>Verified
                        </span>
                    @else
                        <button
                            type="button"
                            @click="openOtpModal('email')"
                            class="meramot-btn-primary min-h-[36px] !px-3 !py-1 text-[11px] font-bold"
                        >
                            Verify Email
                        </button>
                    @endif
                </div>
                <p class="mt-2 text-base font-medium text-[var(--foreground)] break-all sm:break-words">
                    {{ $user->email }}
                </p>
            </div>

            <!-- 4. Phone Number (Editable Anytime — Required When Ordering) -->
            <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-100)] p-4 sm:p-5 min-w-0">
                <div class="flex items-center justify-between gap-2">
                    <p class="text-[11px] font-bold uppercase tracking-[0.16em] text-[var(--muted-foreground)]">
                        Phone
                    </p>
                    @if(!empty($user->phone))
                        @if($user->is_phone_verified)
                            <span class="rounded bg-emerald-100 px-2.5 py-0.5 text-[11px] font-bold text-emerald-800">
                                <i class="fa-solid fa-circle-check mr-1"></i>Verified
                            </span>
                        @else
                            <button
                                type="button"
                                x-show="!editing"
                                @click="openOtpModal('phone')"
                                class="meramot-btn-primary min-h-[36px] !px-3 !py-1 text-[11px] font-bold"
                            >
                                Verify Phone
                            </button>
                        @endif
                    @else
                        <span class="rounded bg-amber-100 px-2.5 py-0.5 text-[10px] font-bold text-amber-800">
                            Needed for orders
                        </span>
                    @endif
                </div>

                <template x-if="editing">
                    <div>
                        <input
                            type="tel"
                            name="phone"
                            x-model="draft.phone"
                            autocomplete="tel"
                            inputmode="tel"
                            maxlength="14"
                            placeholder="01XXXXXXXXX"
                            class="meramot-input mt-2 py-2.5 text-sm md:text-base font-medium tabular-nums"
                        >
                        <p class="mt-1 text-[11px] text-[var(--muted-foreground)]">
                            Used by riders &amp; workshops when you order repairs or spare parts.
                        </p>
                    </div>
                </template>
                <template x-if="!editing">
                    <p class="mt-2 text-base font-medium text-[var(--foreground)] tabular-nums">
                        {{ $user->phone ?: 'Not provided' }}
                    </p>
                </template>
            </div>
        </div>

        <!-- ── Delivery Address Section (Location Picker OR Manual Input & Confirm) ── -->
        <div class="mt-6 rounded-lg border border-[var(--border)] bg-[var(--mint-100)] p-5 md:p-6 space-y-4">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <p class="text-[11px] font-bold uppercase tracking-[0.16em] text-[var(--muted-foreground)]">
                            Delivery &amp; Pickup Address
                        </p>
                        <template x-if="addressConfirmed && draft.address">
                            <span class="inline-flex items-center gap-1 rounded bg-emerald-100 px-2.5 py-0.5 text-[11px] font-bold text-emerald-800">
                                <i class="fa-solid fa-check"></i>
                                <span x-text="draft.latitude && draft.longitude ? 'Map Pinned' : 'Confirmed'"></span>
                            </span>
                        </template>
                    </div>
                    <p class="mt-1 text-xs text-[var(--muted-foreground)]">
                        Pre-filled automatically during service package checkout and device pickup requests.
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        @click="editing = true; addressInputMode = 'MAP'; $dispatch('meramot-open-location-modal')"
                        class="meramot-btn-primary min-h-[40px]"
                    >
                        <i class="fa-solid fa-location-dot"></i>
                        <span>Use Location Picker</span>
                    </button>
                    <button
                        type="button"
                        @click="editing = true; addressInputMode = 'MANUAL'"
                        class="meramot-btn-secondary min-h-[40px] border-[var(--accent-dark)] text-[var(--accent-dark)]"
                    >
                        <i class="fa-solid fa-keyboard"></i>
                        <span>Manual Input</span>
                    </button>
                </div>
            </div>

            <!-- View Mode Display -->
            <div x-show="!editing" class="grid gap-4 md:grid-cols-3 pt-1">
                <div class="md:col-span-3 rounded-lg border border-[var(--border)] bg-[var(--card)] p-4 min-w-0">
                    <p class="text-[11px] font-semibold uppercase tracking-wider text-[var(--muted-foreground)]">Street Address</p>
                    <p class="mt-1 break-words text-base font-medium text-[var(--foreground)]">
                        {{ $user->address ?: 'Not provided' }}
                    </p>
                    @if($user->latitude && $user->longitude)
                        <p class="mt-1 text-[11px] font-mono text-[var(--accent-dark)] tabular-nums">
                            <i class="fa-solid fa-map-pin mr-1"></i>Map Coordinates: {{ number_format((float) $user->latitude, 4) }}, {{ number_format((float) $user->longitude, 4) }}
                        </p>
                    @endif
                </div>
                <div class="rounded-lg border border-[var(--border)] bg-[var(--card)] p-4 min-w-0">
                    <p class="text-[11px] font-semibold uppercase tracking-wider text-[var(--muted-foreground)]">City</p>
                    <p class="mt-1 break-words text-base font-medium text-[var(--foreground)]">{{ $user->city ?: 'Not provided' }}</p>
                </div>
                <div class="md:col-span-2 rounded-lg border border-[var(--border)] bg-[var(--card)] p-4 min-w-0">
                    <p class="text-[11px] font-semibold uppercase tracking-wider text-[var(--muted-foreground)]">Area / Neighborhood</p>
                    <p class="mt-1 break-words text-base font-medium text-[var(--foreground)]">{{ $user->area ?: 'Not provided' }}</p>
                </div>
            </div>

            <!-- Edit Mode Inputs (Supports Both Location Picker & Manual Input + Confirm) -->
            <div x-show="editing" x-cloak class="space-y-4 pt-1">
                <input type="hidden" name="latitude" :value="draft.latitude">
                <input type="hidden" name="longitude" :value="draft.longitude">

                <template x-if="addressInputMode === 'MAP' && draft.latitude && draft.longitude">
                    <div class="rounded-lg border border-emerald-300 bg-emerald-50/90 px-4 py-3 text-xs text-emerald-900 flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <span class="font-bold"><i class="fa-solid fa-map-location-dot mr-1"></i>Selected via Location Picker:</span>
                            <span x-text="draft.address"></span>
                            <span class="font-mono text-[11px] opacity-80 tabular-nums" x-text="'(' + draft.latitude + ', ' + draft.longitude + ')'"></span>
                        </div>
                        <button
                            type="button"
                            @click="$dispatch('meramot-open-location-modal')"
                            class="meramot-btn-primary min-h-[36px] !px-3 !py-1.5 text-[11px] font-bold"
                        >
                            Change Pin
                        </button>
                    </div>
                </template>

                <div class="grid gap-4 md:grid-cols-2">
                    <div class="md:col-span-2">
                        <label class="block text-[11px] font-bold uppercase tracking-[0.14em] text-[var(--muted-foreground)] mb-1.5">
                            Street / House / Road Delivery Address
                        </label>
                        <input
                            type="text"
                            name="address"
                            x-model="draft.address"
                            @input="if (addressInputMode === 'MANUAL') addressConfirmed = false"
                            placeholder="e.g. House 14, Road 11, Block E, Banani, Dhaka"
                            class="meramot-input py-2.5 text-sm md:text-base font-medium"
                        >
                    </div>

                    <div>
                        <label class="block text-[11px] font-bold uppercase tracking-[0.14em] text-[var(--muted-foreground)] mb-1.5">
                            City
                        </label>
                        <input
                            type="text"
                            name="city"
                            x-model="draft.city"
                            autocomplete="address-level2"
                            placeholder="Dhaka"
                            class="meramot-input py-2.5 text-sm md:text-base font-medium"
                        >
                    </div>

                    <div>
                        <label class="block text-[11px] font-bold uppercase tracking-[0.14em] text-[var(--muted-foreground)] mb-1.5">
                            Area / Neighborhood
                        </label>
                        <input
                            type="text"
                            name="area"
                            x-model="draft.area"
                            autocomplete="address-level3"
                            placeholder="Banani, Dhanmondi, Mirpur, Uttara..."
                            class="meramot-input py-2.5 text-sm md:text-base font-medium"
                        >
                    </div>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-3">
                    <p x-show="manualConfirmError" x-text="manualConfirmError" class="text-xs font-semibold text-rose-600"></p>
                    <div class="flex items-center gap-2 ml-auto">
                        <button
                            type="button"
                            @click="confirmManualAddress()"
                            class="meramot-btn-secondary min-h-[40px] border-[var(--accent-dark)] font-bold text-[var(--accent-dark)]"
                        >
                            <i class="fa-solid fa-circle-check"></i>
                            <span x-text="addressConfirmed && addressInputMode === 'MANUAL' ? 'Manual Address Confirmed' : 'Confirm Manual Address'"></span>
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Action Buttons Row (Matches Reference Profile Actions) -->
        <div class="mt-8 flex flex-wrap items-center gap-3">
            <button
                type="button"
                x-show="!editing"
                @click="editing = true"
                class="meramot-btn-primary min-h-[42px] px-6 py-2.5 text-sm"
            >
                Edit profile
            </button>

            <button
                type="submit"
                x-show="editing"
                x-cloak
                class="meramot-btn-primary min-h-[42px] px-6 py-2.5 text-sm"
            >
                Save changes
            </button>

            <button
                type="button"
                x-show="editing"
                x-cloak
                @click="window.location.href = '{{ route('profile.show') }}'"
                class="meramot-btn-secondary min-h-[42px] border-[var(--accent-dark)] px-6 py-2.5 text-sm text-[var(--accent-dark)]"
            >
                Cancel
            </button>

            @if(($user->role ?? '') === 'vendor')
                <a
                    href="/vendor/dashboard"
                    class="meramot-btn-secondary min-h-[42px] border-[var(--accent-dark)] px-6 py-2.5 text-sm text-[var(--accent-dark)]"
                >
                    Vendor dashboard
                </a>
            @elseif(($user->role ?? '') === 'admin')
                <a
                    href="/admin"
                    class="meramot-btn-secondary min-h-[42px] border-[var(--accent-dark)] px-6 py-2.5 text-sm text-[var(--accent-dark)]"
                >
                    Admin console
                </a>
            @else
                <a
                    href="/orders"
                    class="meramot-btn-secondary min-h-[42px] border-[var(--accent-dark)] px-6 py-2.5 text-sm text-[var(--accent-dark)]"
                >
                    My orders
                </a>
            @endif

            @if(($user->role ?? '') !== 'admin')
                <button
                    type="button"
                    @click="showDeleteConfirm = true"
                    class="meramot-btn-secondary min-h-[40px] !border-red-500 !text-red-600 dark:!text-red-400 hover:!bg-red-50 dark:hover:!bg-rose-950/40 px-6 py-2.5 text-sm font-semibold"
                >
                    Delete profile
                </button>
            @endif
        </div>
    </form>

    @php
        $hasPassword = !empty($user->password);
    @endphp
    <section
        data-profile-password-card
        class="mt-6 meramot-panel p-6 md:p-8"
    >
        <div class="flex flex-wrap items-start justify-between gap-3 mb-5">
            <div>
                <h2 class="text-lg font-semibold text-[var(--foreground)] flex items-center gap-2">
                    <i class="fa-solid fa-shield-halved text-[var(--accent-dark)]"></i>
                    <span>Password &amp; Security</span>
                </h2>
                <p class="mt-1 text-xs text-[var(--muted-foreground)]">
                    {{ $hasPassword ? 'Update your password anytime using a strong mix of characters.' : 'Signed up with Google. Set a password if you also want email login.' }}
                </p>
            </div>
            <span class="rounded-md border border-[var(--border)] bg-[var(--mint-100)] px-3 py-1 text-[11px] font-bold text-[var(--accent-dark)]">
                {{ $hasPassword ? 'Password Active' : 'Google OAuth Only' }}
            </span>
        </div>

        @if($errors->has('current_password') || $errors->has('password'))
            <div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-xs font-semibold text-red-700 space-y-1">
                @foreach(['current_password', 'password'] as $pwField)
                    @if($errors->has($pwField))
                        <p>{{ $errors->first($pwField) }}</p>
                    @endif
                @endforeach
            </div>
        @endif

        <form
            method="POST"
            action="{{ route('profile.password.update') }}"
            class="space-y-4"
            x-data="{
                currentPassword: '',
                newPassword: '',
                newPasswordConfirm: '',
                newPassFocused: false,
                showCurrent: false,
                showNew: false,
                showConfirm: false
            }"
        >
            @csrf

            @if($hasPassword)
                <div>
                    <label class="block text-[11px] font-bold uppercase tracking-[0.14em] text-[var(--muted-foreground)] mb-1.5">
                        Current Password *
                    </label>
                    <div class="relative">
                        <input
                            :type="showCurrent ? 'text' : 'password'"
                            name="current_password"
                            x-model="currentPassword"
                            autocomplete="current-password"
                            required
                            placeholder="Enter current password"
                            class="meramot-input pl-4 pr-16 py-2.5 text-sm font-medium"
                        >
                        <button type="button" @click="showCurrent = !showCurrent" class="absolute right-4 top-1/2 -translate-y-1/2 text-xs font-semibold text-[var(--muted-foreground)] hover:text-[var(--foreground)]">
                            <span x-text="showCurrent ? 'Hide' : 'Show'">Show</span>
                        </button>
                    </div>
                    <a href="/login?forgot=1&identifier={{ urlencode($user->email) }}" class="mt-1.5 inline-block text-[11px] font-semibold text-[var(--accent-dark)] hover:underline">
                        Forgot current password? Reset via email OTP &rarr;
                    </a>
                </div>
            @endif

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <label class="block text-[11px] font-bold uppercase tracking-[0.14em] text-[var(--muted-foreground)] mb-1.5">
                        {{ $hasPassword ? 'New Password *' : 'Create Password *' }}
                    </label>
                    <div class="relative">
                        <input
                            :type="showNew ? 'text' : 'password'"
                            name="password"
                            x-model="newPassword"
                            @focus="newPassFocused = true"
                            @blur="newPassFocused = false"
                            autocomplete="new-password"
                            minlength="8"
                            required
                            placeholder="Min. 8 characters"
                            class="meramot-input pl-4 pr-16 py-2.5 text-sm font-medium"
                        >
                        <button type="button" @click="showNew = !showNew" class="absolute right-4 top-1/2 -translate-y-1/2 text-xs font-semibold text-[var(--muted-foreground)] hover:text-[var(--foreground)]">
                            <span x-text="showNew ? 'Hide' : 'Show'">Show</span>
                        </button>
                    </div>
                </div>

                <div>
                    <label class="block text-[11px] font-bold uppercase tracking-[0.14em] text-[var(--muted-foreground)] mb-1.5">
                        {{ $hasPassword ? 'Confirm New Password *' : 'Confirm Password *' }}
                    </label>
                    <div class="relative">
                        <input
                            :type="showConfirm ? 'text' : 'password'"
                            name="password_confirmation"
                            x-model="newPasswordConfirm"
                            autocomplete="new-password"
                            minlength="8"
                            required
                            placeholder="Re-enter new password"
                            class="meramot-input pl-4 pr-16 py-2.5 text-sm font-medium"
                        >
                        <button type="button" @click="showConfirm = !showConfirm" class="absolute right-4 top-1/2 -translate-y-1/2 text-xs font-semibold text-[var(--muted-foreground)] hover:text-[var(--foreground)]">
                            <span x-text="showConfirm ? 'Hide' : 'Show'">Show</span>
                        </button>
                    </div>
                </div>
            </div>

            @include('partials.password-strength-meter', [
                'passwordExpr' => 'newPassword',
                'confirmExpr' => 'newPasswordConfirm',
                'focusedExpr' => 'newPassFocused',
                'evalVar' => 'profilePwEval',
            ])

            <div class="pt-1 flex flex-wrap items-center justify-end gap-3">
                <button
                    type="submit"
                    class="meramot-btn-primary min-h-[42px] px-6 py-2.5 text-sm"
                >
                    {{ $hasPassword ? 'Update Password' : 'Set Account Password' }}
                </button>
            </div>
        </form>
    </section>

    <!-- Delete Profile Confirmation Modal -->
    <div x-show="showDeleteConfirm" x-cloak class="fixed inset-0 z-[120] flex items-center justify-center px-4">
        <div class="absolute inset-0 bg-black/45 backdrop-blur-sm" @click="showDeleteConfirm = false"></div>
        <div class="relative z-[121] w-full max-w-md rounded-lg border border-[var(--border)] bg-[var(--card)] p-6 sm:p-8 shadow-2xl">
            <h2 class="text-center text-2xl font-bold text-red-600 dark:text-red-400">
                Delete profile?
            </h2>
            <p class="mt-3 text-center text-sm leading-6 text-[var(--muted-foreground)]">
                This will permanently delete your account and profile data. This action cannot be undone.
            </p>
            <div class="mt-6 flex flex-wrap items-center justify-center gap-3">
                <button
                    type="button"
                    @click="showDeleteConfirm = false"
                    class="meramot-btn-secondary min-h-[40px] border-[var(--accent-dark)] px-6 py-2.5 text-sm text-[var(--accent-dark)]"
                >
                    Cancel
                </button>
                <form method="POST" action="{{ route('profile.destroy') }}" @submit="deleting = true">
                    @csrf
                    @method('DELETE')
                    <button
                        type="submit"
                        :disabled="deleting"
                        class="meramot-btn-primary min-h-[40px] !bg-red-600 hover:!bg-red-700 !text-white px-6 py-2.5 text-sm font-semibold"
                    >
                        <span x-text="deleting ? 'Deleting...' : 'Yes, delete'">Yes, delete</span>
                    </button>
                </form>
            </div>
        </div>
    </div>

    @if($user->role === 'customer')
        <section id="my-reviews" class="mt-6 meramot-panel p-5 sm:p-6 space-y-4 scroll-mt-24">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-[var(--border)] pb-3">
                <div>
                    <h2 class="text-base sm:text-lg font-bold text-[var(--foreground)]">My Workshop Reviews</h2>
                    <p class="text-xs text-[var(--muted-foreground)]">Ratings and verified feedback you have submitted on Meramot.</p>
                </div>
                <a href="/requests?filter=COMPLETED" class="meramot-btn-secondary px-3.5 py-1.5 text-xs">
                    Review Completed Orders &rarr;
                </a>
            </div>

            @if(($myReviews ?? collect())->isNotEmpty())
                <div class="space-y-3">
                    @foreach($myReviews as $mr)
                        <article class="meramot-console-tile p-4 space-y-2 text-xs">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div class="flex flex-wrap items-center gap-2">
                                    @if($mr->shop)
                                        <a href="{{ route('shops.show', $mr->shop->slug) }}" class="font-bold text-sm text-[var(--foreground)] hover:text-[var(--accent-dark)] hover:underline">
                                            {{ $mr->shop->name }}
                                        </a>
                                    @else
                                        <span class="font-bold text-sm text-[var(--foreground)]">Workshop</span>
                                    @endif
                                    <span class="inline-flex items-center gap-0.5 rounded-full bg-amber-100 dark:bg-amber-950/60 px-2.5 py-0.5 text-[11px] font-bold text-amber-800 dark:text-amber-300 tabular-nums">
                                        {{ str_repeat('★', (int) $mr->rating) }} {{ (int) $mr->rating }}.0
                                    </span>
                                    @if($mr->is_verified_purchase)
                                        <span class="rounded-full bg-emerald-100 dark:bg-emerald-950/60 px-2 py-0.5 text-[10px] font-bold text-emerald-900 dark:text-emerald-300">Verified</span>
                                    @endif
                                </div>
                                <div class="flex items-center gap-2 shrink-0">
                                    <span class="text-[11px] text-[var(--muted-foreground)]">{{ $mr->created_at?->format('M d, Y') }}</span>
                                    @if($mr->shop)
                                        <a href="{{ route('shops.show', $mr->shop->slug) }}?edit_review={{ $mr->id }}#review-{{ $mr->id }}" class="meramot-btn-secondary px-3 py-1 text-[11px]">
                                            Edit
                                        </a>
                                    @endif
                                </div>
                            </div>
                            <p class="text-[var(--foreground)] leading-relaxed">{{ $mr->review_comment }}</p>
                        </article>
                    @endforeach
                </div>
            @else
                <div class="rounded-lg border border-dashed border-[var(--border)] bg-[var(--mint-100)]/50 p-6 text-center text-xs text-[var(--muted-foreground)]">
                    You haven't submitted any workshop reviews yet. Once an order is completed, you can leave a verified review from <a href="/requests?filter=COMPLETED" class="font-semibold text-[var(--accent-dark)] underline">Past Orders</a>.
                </div>
            @endif
        </section>
    @endif

    <!-- OTP Verification Modal (Email or Phone) -->
    <div x-show="otpModalOpen" x-cloak class="fixed inset-0 z-[120] flex items-center justify-center bg-black/50 backdrop-blur-sm p-4">
        <div class="relative w-full max-w-md overflow-hidden rounded-lg border border-[var(--border)] bg-[var(--card)] shadow-2xl">
            <button
                type="button"
                @click="otpModalOpen = false"
                aria-label="Close OTP dialog"
                class="absolute right-4 top-4 h-8 w-8 rounded-full inline-flex items-center justify-center text-[var(--muted-foreground)] hover:bg-[var(--mint-200)] hover:text-[var(--foreground)] text-base font-bold transition"
            >
                ✕
            </button>
            <div class="border-b border-[var(--border)] bg-[var(--mint-100)] p-6 text-center">
                <div class="mx-auto mb-3 flex h-14 w-14 items-center justify-center rounded-full border border-[var(--border)] bg-[var(--card)] text-[var(--accent-dark)] shadow-sm text-xl">
                    <i class="fa-solid fa-shield-halved"></i>
                </div>
                <h3 class="text-xl font-bold text-[var(--foreground)]">
                    Verify your <span x-text="otpChannel"></span>
                </h3>
                <p class="mt-1 text-xs text-[var(--muted-foreground)]">
                    Code destination:
                    <span class="font-bold text-[var(--foreground)]" x-text="otpChannel === 'email' ? @js($user->email) : @js($user->phone ?? '')"></span>
                </p>
            </div>
            <div class="p-6">
                <template x-if="!otpStepSent">
                    <div class="text-center">
                        <p class="mb-5 text-sm text-[var(--muted-foreground)]">Send a 6-digit verification code to continue.</p>
                        <button
                            type="button"
                            @click="sendOtpNow()"
                            :disabled="otpSending"
                            class="meramot-btn-primary w-full min-h-[44px] py-3 text-sm"
                        >
                            <span x-text="otpSending ? 'Sending...' : 'Send Verification Code'"></span>
                        </button>
                    </div>
                </template>
                <template x-if="otpStepSent">
                    <div>
                        <p class="mb-3 text-center text-sm text-[var(--muted-foreground)]">Enter the 6-digit OTP code</p>
                        <input
                            type="text"
                            name="otp"
                            inputmode="numeric"
                            pattern="[0-9]*"
                            data-digits-only
                            x-model="otpCode"
                            maxlength="6"
                            placeholder="123456"
                            class="meramot-input mb-4 py-3 text-center text-lg font-mono tracking-[0.25em] tabular-nums"
                        >
                        <button
                            type="button"
                            @click="verifyOtpNow()"
                            :disabled="otpVerifying"
                            class="meramot-btn-primary w-full min-h-[44px] py-3 text-sm font-semibold"
                        >
                            <span x-text="otpVerifying ? 'Verifying...' : 'Verify Code'"></span>
                        </button>
                        <button
                            type="button"
                            @click="sendOtpNow()"
                            :disabled="otpSending"
                            class="mt-3 w-full text-center text-xs font-medium text-[var(--muted-foreground)] hover:text-[var(--foreground)]"
                        >
                            Didn't receive the code? Resend
                        </button>
                    </div>
                </template>

                <p x-show="otpFeedback" x-text="otpFeedback" class="mt-4 rounded-lg border border-emerald-300 bg-emerald-50 p-3 text-center text-xs font-semibold text-emerald-700"></p>
                <p x-show="otpError" x-text="otpError" class="mt-4 rounded-lg border border-rose-300 bg-rose-50 p-3 text-center text-xs font-semibold text-rose-600"></p>
            </div>
        </div>
    </div>
</div>
@endsection
