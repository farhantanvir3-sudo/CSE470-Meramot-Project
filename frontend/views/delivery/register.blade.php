@extends('layouts.app')

@section('title', 'Apply as a Delivery Agent | Meramot')

{{-- ==========================================================================
     FEATURE R1: Delivery Agent Onboarding & Credential Verification
     Original Author: Md. Nafiul Islam [Student ID: 22299035] (Commit c6c0781)
     Renewed Onboarding Workflow & Personal-Email Credential Delivery:
       - Farhan Tanvir [Student ID: 22299179]
     ========================================================================== --}}

@section('content')
@php
    $submittedPopup = session('application_submitted_popup');
    $isSignedInRider = auth()->check() && in_array(auth()->user()->role, ['delivery_agent', 'delivery'], true);
@endphp

<div
    class="mx-auto max-w-3xl px-4 py-6 sm:py-8 md:px-6 space-y-6"
    x-data="{ showSubmittedModal: {{ $submittedPopup ? 'true' : 'false' }} }"
>
    @if($isSignedInRider)
        <div class="rounded-lg border border-emerald-300 bg-emerald-50/95 dark:bg-emerald-950/40 dark:border-emerald-700/60 px-5 py-3.5 text-xs text-emerald-950 dark:text-emerald-100 flex flex-col sm:flex-row sm:items-center justify-between gap-3 shadow-sm">
            <span class="font-semibold">
                <i class="fa-solid fa-motorcycle mr-1.5 text-emerald-700"></i>
                You already have an active Delivery Partner session. Open your Rider Dashboard directly anytime.
            </span>
            <a href="/delivery" class="meramot-btn-primary shrink-0 min-h-[38px]">
                Go to Rider Dashboard &rarr;
            </a>
        </div>
    @endif

    <!-- Top Header & Quick Links -->
    <div class="flex flex-col sm:flex-row sm:items-start justify-between gap-4">
        <div class="min-w-0">
            <span class="inline-flex items-center gap-1.5 rounded-full bg-[var(--mint-100)] border border-[var(--border)] px-3 py-0.5 text-[11px] font-bold text-[var(--accent-dark)] mb-2 shadow-sm">
                <i class="fa-solid fa-motorcycle"></i> Meramot Courier Onboarding
            </span>
            <h1 class="text-xl sm:text-2xl md:text-3xl font-bold tracking-tight text-[var(--foreground)]">Apply as a Delivery Agent</h1>
            <p class="text-xs md:text-sm text-[var(--muted-foreground)] mt-1 leading-relaxed">
                Submit your personal email, identity details, and verification documents for Admin review. Upon approval, your unique <code class="font-mono font-bold text-[var(--accent-dark)]">@meramotbd.com</code> company email and password will be emailed directly to your personal inbox.
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2 shrink-0">
            <a
                href="/delivery-agent/status"
                class="meramot-btn-secondary group min-h-[40px]"
            >
                <i class="fa-solid fa-magnifying-glass-chart text-[var(--accent-dark)] transition-transform duration-200 group-hover:scale-110"></i>
                <span>Check Status</span>
            </a>
            <a
                href="{{ $isSignedInRider ? '/delivery' : '/delivery/login' }}"
                class="meramot-btn-secondary min-h-[40px]"
            >
                <i class="fa-solid {{ $isSignedInRider ? 'fa-motorcycle' : 'fa-right-to-bracket' }} text-[var(--accent-dark)]"></i>
                <span>{{ $isSignedInRider ? 'Rider Dashboard' : 'Partner Login' }}</span>
            </a>
        </div>
    </div>

    @if($errors->any())
        <div class="rounded-lg border border-rose-300 bg-rose-50 px-5 py-4 text-xs text-rose-800 space-y-1">
            @foreach($errors->all() as $err)
                <div class="font-semibold"><i class="fa-solid fa-circle-exclamation mr-1.5"></i>{{ $err }}</div>
            @endforeach
        </div>
    @endif

    <!-- Immediate Post-Submission Popup Modal -->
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
                        Thank you, <strong>{{ $submittedPopup['name'] ?? 'Applicant' }}</strong>. Your delivery partner application has been queued for administrative verification.
                    </p>
                    <p>
                        All official updates from <strong>meramotbd.official@gmail.com</strong> will be sent to your personal email:
                        <strong class="font-mono underline">{{ $submittedPopup['personal_email'] ?? '' }}</strong>
                    </p>
                    <ul class="list-disc pl-5 space-y-1 text-[var(--muted-foreground)]">
                        <li><strong class="text-[var(--foreground)]">If Accepted:</strong> Your auto-generated unique <code class="font-mono font-bold text-[var(--foreground)]">@meramotbd.com</code> company email and secure system password will be emailed to your personal email.</li>
                        <li><strong class="text-[var(--foreground)]">If Rejected:</strong> The rejection notice along with the Admin's reason will be emailed to you and displayed on the <strong class="text-[var(--foreground)]">Check Application Status</strong> page so you can edit and re-submit anytime.</li>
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

    <form
        method="POST"
        action="/delivery-agent/register"
        enctype="multipart/form-data"
        class="space-y-6 text-xs"
        x-data="{
            vehicleType: @js(old('vehicle_type', 'motorcycle')),
            missingDocs: [],
            validateRequiredDocs(e) {
                const form = e.target;
                const missing = [];
                const profileInput = form.querySelector('input[name=profile_picture]');
                const nidInput = form.querySelector('input[name=nid_document]');
                const licenseInput = form.querySelector('input[name=license_document]');
                if (!profileInput?.files?.length) missing.push('profile_picture');
                if (!nidInput?.files?.length) missing.push('nid_document');
                if (this.vehicleType !== 'bicycle' && !licenseInput?.files?.length) missing.push('license_document');
                this.missingDocs = missing;
                if (missing.length > 0) {
                    e.preventDefault();
                    this.$refs.docsSection?.scrollIntoView({ behavior: 'smooth', block: 'center' });
                }
            },
            clearMissing(name) {
                this.missingDocs = this.missingDocs.filter((item) => item !== name);
            }
        }"
        @submit="validateRequiredDocs($event)"
    >
        @csrf

        <!-- Step 1: Personal & Email Details -->
        <section class="meramot-panel p-5 sm:p-6 space-y-4">
            <div class="flex items-center gap-3 border-b border-[var(--border)] pb-3">
                <div class="w-8 h-8 shrink-0 rounded-full bg-[var(--accent-dark)] text-[var(--accent-foreground)] flex items-center justify-center font-bold tabular-nums">
                    1
                </div>
                <div>
                    <h2 class="text-sm font-bold text-[var(--foreground)]">Personal Contact &amp; Email (Required)</h2>
                    <p class="text-[11px] text-[var(--muted-foreground)]">Your approved <code class="font-mono font-semibold text-[var(--foreground)]">@meramotbd.com</code> login credentials, OTPs, or rejection notices are delivered to this personal email.</p>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block font-bold text-[var(--foreground)] mb-1">Full Legal Name *</label>
                    <input type="text" name="name" minlength="3" maxlength="80" value="{{ old('name') }}" placeholder="e.g. Kamal Hossain" required
                           class="meramot-input py-2.5 min-h-[42px]">
                    <p class="mt-1 text-[10px] text-[var(--muted-foreground)]">English or Bangla letters only (no digits, symbols, or repeated characters).</p>
                </div>
                <div>
                    <label class="block font-bold text-[var(--foreground)] mb-1">Mobile Phone *</label>
                    <input type="tel" name="phone" autocomplete="tel" inputmode="tel" maxlength="20" value="{{ old('phone') }}" placeholder="e.g. +880 1711-223344" required
                           class="meramot-input py-2.5 min-h-[42px]">
                </div>
                <div class="sm:col-span-2">
                    <label class="block font-bold text-[var(--foreground)] mb-1">Personal Email Address *</label>
                    <input type="email" name="personal_email" value="{{ old('personal_email') }}" placeholder="e.g. kamal.hossain@gmail.com" required
                           class="meramot-input py-2.5 min-h-[42px]">
                </div>
            </div>
        </section>

        <!-- Step 2: Core Identity & Vehicle Credentials -->
        <section class="meramot-panel border-2 border-[var(--accent-dark)] p-5 sm:p-6 space-y-4">
            <div class="flex items-center gap-3 border-b border-[var(--border)] pb-3">
                <div class="w-8 h-8 shrink-0 rounded-full bg-[var(--accent-dark)] text-[var(--accent-foreground)] flex items-center justify-center font-bold tabular-nums">
                    2
                </div>
                <div>
                    <h2 class="text-sm font-bold text-[var(--foreground)]">Identity &amp; Vehicle Credentials (Required)</h2>
                    <p class="text-[11px] text-[var(--muted-foreground)]">Verified by Delivery Operations Admin prior to company credential generation.</p>
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div class="sm:col-span-2">
                    <label class="block font-bold text-[var(--foreground)] mb-1">NID Number *</label>
                    <input type="text" name="nid_number" inputmode="numeric" pattern="[0-9]*" maxlength="17" data-digits-only value="{{ old('nid_number') }}" placeholder="Enter 10, 13, or 17 digit National ID number"
                           class="meramot-input py-3 font-mono min-h-[44px]" required>
                </div>

                <div>
                    <label class="block font-bold text-[var(--foreground)] mb-1">Vehicle Type *</label>
                    <select name="vehicle_type"
                            x-model="vehicleType"
                            @change="if (vehicleType === 'bicycle') clearMissing('license_document')"
                            class="meramot-input py-3 font-semibold min-h-[44px]" required>
                        @php $selectedVehicle = old('vehicle_type', 'motorcycle'); @endphp
                        <option value="motorcycle" {{ $selectedVehicle === 'motorcycle' ? 'selected' : '' }}>Motorcycle</option>
                        <option value="bicycle" {{ $selectedVehicle === 'bicycle' ? 'selected' : '' }}>Bicycle</option>
                        <option value="scooter" {{ $selectedVehicle === 'scooter' ? 'selected' : '' }}>Scooter</option>
                        <option value="van" {{ $selectedVehicle === 'van' ? 'selected' : '' }}>Van</option>
                    </select>
                </div>

                <div>
                    <label class="block font-bold text-[var(--foreground)] mb-1">License Number *</label>
                    <input type="text" name="license_number" value="{{ old('license_number') }}" placeholder="e.g. DK-0492817-C (or N/A for Bicycle)"
                           class="meramot-input py-3 font-mono min-h-[44px]" required>
                </div>
            </div>
        </section>

        <!-- Step 3: Verification Documents Upload -->
        <section x-ref="docsSection" class="meramot-panel p-5 sm:p-6 space-y-4">
            <div class="flex items-center gap-3 border-b border-[var(--border)] pb-3">
                <div class="w-8 h-8 shrink-0 rounded-full bg-[var(--mint-100)] border border-[var(--border)] flex items-center justify-center font-bold text-[var(--accent-dark)] tabular-nums">
                    3
                </div>
                <div>
                    <h2 class="text-sm font-bold text-[var(--foreground)]">Verification Documents (Required)</h2>
                    <p class="text-[11px] text-[var(--muted-foreground)]">Profile Picture and NID Scan are mandatory. Driving License Scan is required for Motorcycle, Scooter, and Van applicants (optional for Bicycle).</p>
                </div>
            </div>

            <div
                x-show="missingDocs.length > 0"
                x-cloak
                class="rounded-lg border border-rose-300 bg-rose-50 dark:border-rose-700/60 dark:bg-rose-950/40 px-4 py-3 text-xs font-semibold text-rose-900 dark:text-rose-200 flex items-center gap-2"
            >
                <i class="fa-solid fa-circle-exclamation shrink-0"></i>
                <span>Please upload all required verification documents highlighted below before submitting your application.</span>
            </div>

            @php
                $uploadCards = [
                    [
                        'name' => 'profile_picture',
                        'label' => 'Profile Picture',
                        'icon' => 'fa-camera',
                        'accept' => 'image/*,.jpg,.jpeg,.jfif,.png,.webp',
                        'hint' => 'JPG, JPEG, PNG, WebP • Max 15MB',
                        'span' => '',
                        'reqMode' => 'always',
                    ],
                    [
                        'name' => 'nid_document',
                        'label' => 'NID Document Scan',
                        'icon' => 'fa-id-card',
                        'accept' => 'image/*,.jpg,.jpeg,.jfif,.png,.webp,application/pdf,.pdf',
                        'hint' => 'Image or PDF Scan • Max 15MB',
                        'span' => '',
                        'reqMode' => 'always',
                    ],
                    [
                        'name' => 'license_document',
                        'label' => 'Driving License Scan',
                        'icon' => 'fa-id-badge',
                        'accept' => 'image/*,.jpg,.jpeg,.jfif,.png,.webp,application/pdf,.pdf',
                        'hint' => 'BRTA License Image or PDF • Max 15MB',
                        'span' => '',
                        'reqMode' => 'motorized',
                    ],
                    [
                        'name' => 'education_document',
                        'label' => 'Education Certificate',
                        'icon' => 'fa-graduation-cap',
                        'accept' => 'image/*,.jpg,.jpeg,.jfif,.png,.webp,application/pdf,.pdf',
                        'hint' => 'SSC/HSC Certificate Image or PDF • Max 15MB',
                        'span' => '',
                        'reqMode' => 'optional',
                    ],
                    [
                        'name' => 'cv_document',
                        'label' => 'CV / Resume Document',
                        'icon' => 'fa-file-lines',
                        'accept' => 'image/*,.jpg,.jpeg,.jfif,.png,.webp,application/pdf,.pdf',
                        'hint' => 'PDF or Image • Max 15MB',
                        'span' => 'sm:col-span-2',
                        'reqMode' => 'optional',
                    ],
                ];
            @endphp

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                @foreach($uploadCards as $card)
                    <div
                        class="{{ $card['span'] }}"
                        x-data="{
                            fileName: '',
                            fileSize: '',
                            fileType: '',
                            previewUrl: '',
                            isPdf: false,
                            dragging: false,
                            handleFile(file) {
                                if (!file) return;
                                if (this.previewUrl) URL.revokeObjectURL(this.previewUrl);
                                this.fileName = file.name;
                                const kb = file.size / 1024;
                                this.fileSize = kb >= 1024 ? (kb / 1024).toFixed(2) + ' MB' : Math.round(kb) + ' KB';
                                this.isPdf = file.type === 'application/pdf' || file.name.toLowerCase().endsWith('.pdf');
                                this.fileType = this.isPdf ? 'PDF' : ((file.type.split('/')[1] || 'IMAGE').toUpperCase());
                                this.previewUrl = URL.createObjectURL(file);
                                clearMissing('{{ $card['name'] }}');
                            },
                            onInputChange(e) {
                                const file = e.target.files?.[0];
                                if (file) this.handleFile(file);
                            },
                            onDrop(e) {
                                this.dragging = false;
                                const file = e.dataTransfer?.files?.[0];
                                if (!file) return;
                                const dt = new DataTransfer();
                                dt.items.add(file);
                                this.$refs.fileInput.files = dt.files;
                                this.handleFile(file);
                            },
                            clearFile() {
                                if (this.previewUrl) URL.revokeObjectURL(this.previewUrl);
                                this.fileName = '';
                                this.fileSize = '';
                                this.fileType = '';
                                this.previewUrl = '';
                                this.isPdf = false;
                                this.$refs.fileInput.value = '';
                            }
                        }"
                    >
                        <div class="mb-1.5 flex items-center justify-between gap-2">
                            <label class="font-bold text-[var(--foreground)] flex items-center gap-1.5">
                                <i class="fa-solid {{ $card['icon'] }} text-[var(--accent-dark)]"></i>
                                <span>{{ $card['label'] }}</span>
                                @if($card['reqMode'] === 'always')
                                    <span class="text-rose-600 dark:text-rose-400" aria-hidden="true">*</span>
                                @elseif($card['reqMode'] === 'motorized')
                                    <span x-show="vehicleType !== 'bicycle'" class="text-rose-600 dark:text-rose-400" aria-hidden="true">*</span>
                                @endif
                            </label>
                            <div class="flex items-center gap-1.5 shrink-0">
                                <template x-if="!fileName && {{ $card['reqMode'] === 'always' ? 'true' : ($card['reqMode'] === 'motorized' ? "vehicleType !== 'bicycle'" : 'false') }}">
                                    <span class="inline-flex items-center rounded bg-rose-50 dark:bg-rose-950/50 border border-rose-200 dark:border-rose-700/60 px-2 py-0.5 text-[10px] font-bold text-rose-700 dark:text-rose-300">Required</span>
                                </template>
                                @if($card['reqMode'] === 'motorized')
                                    <template x-if="!fileName && vehicleType === 'bicycle'">
                                        <span class="inline-flex items-center rounded bg-[var(--mint-100)] border border-[var(--border)] px-2 py-0.5 text-[10px] font-semibold text-[var(--muted-foreground)]">Optional for Bicycle</span>
                                    </template>
                                @endif
                                <template x-if="fileName">
                                    <span class="inline-flex items-center gap-1 rounded bg-emerald-100 px-2.5 py-0.5 text-[10px] font-semibold text-emerald-800">
                                        <i class="fa-solid fa-circle-check"></i> Ready
                                    </span>
                                </template>
                            </div>
                        </div>

                        <div
                            @dragover.prevent="dragging = true"
                            @dragleave.prevent="dragging = false"
                            @drop.prevent="onDrop($event)"
                            :class="missingDocs.includes('{{ $card['name'] }}') ? 'border-rose-500 bg-rose-50/70 dark:bg-rose-950/35' : (dragging ? 'border-[var(--accent-dark)] bg-[var(--mint-200)] scale-[1.01]' : (previewUrl ? 'border-emerald-600/60 bg-[var(--mint-100)]' : 'border-[var(--border)] bg-[var(--mint-100)]/60 hover:border-[var(--accent-dark)] hover:bg-[var(--mint-100)]'))"
                            class="relative overflow-hidden rounded-lg border-2 border-dashed p-3.5 transition-all duration-200 shadow-sm"
                        >
                            <input
                                x-ref="fileInput"
                                type="file"
                                name="{{ $card['name'] }}"
                                accept="{{ $card['accept'] }}"
                                :aria-required="{{ $card['reqMode'] === 'always' ? "'true'" : ($card['reqMode'] === 'motorized' ? "vehicleType !== 'bicycle' ? 'true' : 'false'" : "'false'") }}"
                                class="hidden"
                                @change="onInputChange($event)"
                            >

                            <!-- Empty Dropzone State -->
                            <template x-if="!previewUrl">
                                <div
                                    @click="$refs.fileInput.click()"
                                    class="group flex cursor-pointer flex-col items-center justify-center py-4 text-center"
                                >
                                    <div class="mb-2 flex h-11 w-11 items-center justify-center rounded-lg border border-[var(--border)] bg-[var(--card)] text-[var(--accent-dark)] shadow-sm transition-all duration-200 group-hover:scale-105 group-hover:bg-[var(--accent-dark)] group-hover:text-[var(--accent-foreground)]">
                                        <i class="fa-solid fa-cloud-arrow-up text-base"></i>
                                    </div>
                                    <p class="text-xs font-semibold text-[var(--foreground)]">
                                        Click to upload <span class="font-normal text-[var(--muted-foreground)]">or drag &amp; drop</span>
                                    </p>
                                    <p class="mt-0.5 text-[10px] text-[var(--muted-foreground)]">{{ $card['hint'] }}</p>
                                </div>
                            </template>

                            <!-- Active Preview State -->
                            <template x-if="previewUrl">
                                <div class="relative space-y-2.5">
                                    <!-- Top-right Remove Button -->
                                    <button
                                        type="button"
                                        @click="clearFile()"
                                        title="Remove file"
                                        class="absolute right-1.5 top-1.5 z-10 inline-flex h-7 w-7 items-center justify-center rounded-full bg-rose-600 text-xs font-bold text-white shadow-md transition hover:scale-105 hover:bg-rose-700"
                                    >
                                        ✕
                                    </button>

                                    <!-- Image Thumbnail Preview -->
                                    <template x-if="!isPdf">
                                        <div class="flex items-center justify-center overflow-hidden rounded-md border border-[var(--border)] bg-[var(--card)] p-2">
                                            <img :src="previewUrl" :alt="fileName" class="max-h-36 w-auto rounded-md object-contain shadow-sm">
                                        </div>
                                    </template>

                                    <!-- PDF Document Card Preview -->
                                    <template x-if="isPdf">
                                        <div class="flex items-center gap-3 rounded-md border border-[var(--border)] bg-[var(--card)] p-3.5">
                                            <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-lg bg-rose-100 text-rose-700">
                                                <i class="fa-solid fa-file-pdf text-2xl"></i>
                                            </div>
                                            <div class="min-w-0 flex-1">
                                                <p class="truncate text-xs font-semibold text-[var(--foreground)]" x-text="fileName"></p>
                                                <a :href="previewUrl" target="_blank" class="mt-0.5 inline-flex items-center gap-1 text-[11px] font-bold text-emerald-700 dark:text-emerald-400 hover:underline">
                                                    <span>Preview PDF in new tab</span>
                                                    <i class="fa-solid fa-arrow-up-right-from-square text-[9px]"></i>
                                                </a>
                                            </div>
                                        </div>
                                    </template>

                                    <!-- File Info Footer + Replace Action -->
                                    <div class="flex items-center justify-between gap-2 pt-0.5 text-[11px]">
                                        <div class="flex items-center gap-1.5 min-w-0">
                                            <span class="shrink-0 rounded bg-[var(--card)] border border-[var(--border)] px-2 py-0.5 text-[10px] font-semibold text-[var(--foreground)]" x-text="fileType"></span>
                                            <span class="truncate font-semibold text-[var(--foreground)]" x-text="fileName"></span>
                                            <span class="shrink-0 text-[10px] text-[var(--muted-foreground)] tabular-nums" x-text="'(' + fileSize + ')'"></span>
                                        </div>
                                        <button
                                            type="button"
                                            @click="$refs.fileInput.click()"
                                            class="meramot-btn-secondary shrink-0 px-2.5 py-1 text-[10px]"
                                        >
                                            Replace
                                        </button>
                                    </div>
                                </div>
                            </template>
                        </div>
                    </div>
                @endforeach
            </div>
        </section>

        <div class="meramot-panel p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
            <div class="flex flex-wrap items-center gap-2.5">
                <a
                    href="/delivery-agent/status"
                    class="meramot-console-tile group flex items-center gap-3 px-3.5 py-2.5"
                >
                    <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-md bg-[var(--mint-100)] border border-[var(--border)] text-[var(--accent-dark)] group-hover:bg-[var(--accent-dark)] group-hover:text-[var(--accent-foreground)] transition-colors">
                        <i class="fa-solid fa-shield-halved text-sm"></i>
                    </span>
                    <span class="text-[11px] text-[var(--muted-foreground)]">
                        Already applied? <strong class="text-[var(--accent-dark)] group-hover:underline">Check Status &rarr;</strong>
                    </span>
                </a>
                <a href="{{ $isSignedInRider ? '/delivery' : '/delivery/login' }}" class="meramot-btn-secondary min-h-[40px]">
                    <i class="fa-solid {{ $isSignedInRider ? 'fa-motorcycle' : 'fa-right-to-bracket' }}"></i>
                    <span>{{ $isSignedInRider ? 'Rider Dashboard' : 'Partner Login' }}</span>
                </a>
            </div>
            <button type="submit"
                    class="meramot-btn-primary group shrink-0 px-8 py-3.5 text-xs md:text-sm min-h-[44px] shadow-md">
                <span>Submit Application</span>
                <i class="fa-solid fa-arrow-right text-xs transition-transform duration-200 group-hover:translate-x-1"></i>
            </button>
        </div>
    </form>
</div>
@endsection
