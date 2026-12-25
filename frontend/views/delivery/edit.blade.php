@extends('layouts.app')

@section('title', 'Edit Delivery Agent Application | Meramot')

@section('content')
@php
    $applicantName = $agent->applicant_name ?: ($agent->user?->name ?? '');
    $applicantPhone = $agent->applicant_phone ?: ($agent->user?->phone ?? '');
    $isRejected = strtoupper((string) $agent->registration_status) === 'REJECTED';
@endphp

<div class="mx-auto max-w-3xl px-4 py-6 sm:py-8 md:px-6 space-y-6">
    <div class="flex flex-col sm:flex-row sm:items-start justify-between gap-4">
        <div class="min-w-0">
            <span class="inline-flex items-center gap-1.5 rounded-full bg-[var(--mint-100)] border border-[var(--border)] px-3 py-0.5 text-[11px] font-bold text-[var(--accent-dark)] mb-2 shadow-sm">
                <i class="fa-solid fa-pen-to-square"></i> Verified Edit Mode &bull; {{ $agent->personal_email }}
            </span>
            <h1 class="text-xl sm:text-2xl md:text-3xl font-bold tracking-tight text-[var(--foreground)]">Edit Delivery Agent Application</h1>
            <p class="text-xs md:text-sm text-[var(--muted-foreground)] mt-1 leading-relaxed">
                You may update your information and replace any verification documents as many times as needed prior to approval.
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2 shrink-0">
            <a href="/delivery-agent/status" class="meramot-btn-secondary min-h-[40px]">
                <i class="fa-solid fa-arrow-left text-xs"></i>
                <span>Check Status</span>
            </a>
            <a href="/delivery/login" class="meramot-btn-secondary min-h-[40px]">
                <i class="fa-solid fa-right-to-bracket text-xs"></i>
                <span>Partner Login</span>
            </a>
        </div>
    </div>

    @if($isRejected)
        <div class="rounded-lg border-2 border-rose-300 bg-rose-50 p-5 text-xs space-y-1.5">
            <h3 class="font-bold text-sm text-rose-900 flex items-center gap-2">
                <i class="fa-solid fa-circle-exclamation text-rose-700"></i>
                <span>Previous Rejection Reason from Admin</span>
            </h3>
            <p class="font-semibold text-rose-950">{{ $agent->rejection_reason ?: 'Please update your credentials and re-submit.' }}</p>
            <p class="text-rose-800">Saving your updated information will return your application to pending administrative review.</p>
        </div>
    @endif

    @if($errors->any())
        <div class="rounded-lg border border-rose-300 bg-rose-50 px-5 py-4 text-xs text-rose-800 space-y-1">
            @foreach($errors->all() as $err)
                <div class="font-semibold"><i class="fa-solid fa-circle-exclamation mr-1.5"></i>{{ $err }}</div>
            @endforeach
        </div>
    @endif

    <form
        method="POST"
        action="/delivery-agent/edit"
        enctype="multipart/form-data"
        class="space-y-6 text-xs"
        x-data="{
            vehicleType: @js(old('vehicle_type', $agent->vehicle_type ?? 'motorcycle')),
            existingDocs: @js([
                'profile_picture' => (bool) ($agent->profile_picture_url ?: ($agent->user?->avatar_url ?? '')),
                'nid_document' => (bool) ($agent->nid_document_url ?? ''),
                'license_document' => (bool) ($agent->license_document_url ?? ''),
            ]),
            missingDocs: [],
            validateRequiredDocs(e) {
                const form = e.target;
                const missing = [];
                const hasDoc = (name) => Boolean(this.existingDocs[name] || form.querySelector(`input[name=${name}]`)?.files?.length);
                if (!hasDoc('profile_picture')) missing.push('profile_picture');
                if (!hasDoc('nid_document')) missing.push('nid_document');
                if (this.vehicleType !== 'bicycle' && !hasDoc('license_document')) missing.push('license_document');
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

        <section class="meramot-panel p-5 sm:p-6 space-y-4">
            <h2 class="text-sm font-bold text-[var(--foreground)] border-b border-[var(--border)] pb-2.5">
                1. Personal &amp; Contact Information
            </h2>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block font-bold text-[var(--foreground)] mb-1">Full Legal Name *</label>
                    <input type="text" name="name" minlength="3" maxlength="80" value="{{ old('name', $applicantName) }}" required
                           class="meramot-input py-2.5 min-h-[42px]">
                    <p class="mt-1 text-[10px] text-[var(--muted-foreground)]">English or Bangla letters only (no digits, symbols, or repeated characters).</p>
                </div>
                <div>
                    <label class="block font-bold text-[var(--foreground)] mb-1">Mobile Phone *</label>
                    <input type="tel" name="phone" autocomplete="tel" inputmode="tel" maxlength="20" value="{{ old('phone', $applicantPhone) }}" required
                           class="meramot-input py-2.5 min-h-[42px]">
                </div>
                <div class="sm:col-span-2">
                    <label class="block font-bold text-[var(--foreground)] mb-1">Verified Personal Email (Locked)</label>
                    <input type="email" value="{{ $agent->personal_email }}" disabled
                           class="w-full rounded-md border border-[var(--border)] bg-[var(--mint-100)] px-3.5 py-2.5 font-mono text-[var(--muted-foreground)] cursor-not-allowed min-h-[42px]">
                </div>
            </div>
        </section>

        <section class="meramot-panel border-2 border-[var(--accent-dark)] p-5 sm:p-6 space-y-4">
            <h2 class="text-sm font-bold text-[var(--foreground)] border-b border-[var(--border)] pb-2.5">
                2. Identity &amp; Vehicle Credentials
            </h2>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div class="sm:col-span-2">
                    <label class="block font-bold text-[var(--foreground)] mb-1">NID Number *</label>
                    <input type="text" name="nid_number" inputmode="numeric" pattern="[0-9]*" maxlength="17" data-digits-only value="{{ old('nid_number', $agent->nid_number) }}" required
                           class="meramot-input py-3 font-mono min-h-[44px]">
                </div>

                <div>
                    <label class="block font-bold text-[var(--foreground)] mb-1">Vehicle Type *</label>
                    <select name="vehicle_type"
                            x-model="vehicleType"
                            @change="if (vehicleType === 'bicycle') clearMissing('license_document')"
                            class="meramot-input py-3 font-semibold min-h-[44px]" required>
                        @php $selectedVehicle = old('vehicle_type', $agent->vehicle_type ?? 'motorcycle'); @endphp
                        <option value="motorcycle" {{ $selectedVehicle === 'motorcycle' ? 'selected' : '' }}>Motorcycle</option>
                        <option value="bicycle" {{ $selectedVehicle === 'bicycle' ? 'selected' : '' }}>Bicycle</option>
                        <option value="scooter" {{ $selectedVehicle === 'scooter' ? 'selected' : '' }}>Scooter</option>
                        <option value="van" {{ $selectedVehicle === 'van' ? 'selected' : '' }}>Van</option>
                    </select>
                </div>

                <div>
                    <label class="block font-bold text-[var(--foreground)] mb-1">License Number *</label>
                    <input type="text" name="license_number" value="{{ old('license_number', $agent->license_number) }}" required
                           class="meramot-input py-3 font-mono min-h-[44px]">
                </div>
            </div>
        </section>

        <section x-ref="docsSection" class="meramot-panel p-5 sm:p-6 space-y-4">
            <div>
                <h2 class="text-sm font-bold text-[var(--foreground)]">3. Replace or Attach Verification Documents</h2>
                <p class="text-[11px] text-[var(--muted-foreground)] mt-0.5">Profile Picture and NID Scan are required. Driving License Scan is required for motorized vehicles. Leave untouched to keep your previously uploaded document.</p>
            </div>

            <div
                x-show="missingDocs.length > 0"
                x-cloak
                class="rounded-lg border border-rose-300 bg-rose-50 dark:border-rose-700/60 dark:bg-rose-950/40 px-4 py-3 text-xs font-semibold text-rose-900 dark:text-rose-200 flex items-center gap-2"
            >
                <i class="fa-solid fa-circle-exclamation shrink-0"></i>
                <span>Please upload all missing required documents highlighted below before saving.</span>
            </div>

            @php
                $editUploadCards = [
                    [
                        'name' => 'profile_picture',
                        'label' => 'Profile Picture',
                        'icon' => 'fa-camera',
                        'accept' => 'image/*,.jpg,.jpeg,.jfif,.png,.webp',
                        'hint' => 'JPG, JPEG, PNG, WebP • Max 15MB',
                        'span' => '',
                        'existingUrl' => $agent->profile_picture_url ?: ($agent->user?->avatar_url ?? ''),
                    ],
                    [
                        'name' => 'nid_document',
                        'label' => 'NID Document Scan',
                        'icon' => 'fa-id-card',
                        'accept' => 'image/*,.jpg,.jpeg,.jfif,.png,.webp,application/pdf,.pdf',
                        'hint' => 'Image or PDF Scan • Max 15MB',
                        'span' => '',
                        'existingUrl' => $agent->nid_document_url ?? '',
                    ],
                    [
                        'name' => 'license_document',
                        'label' => 'Driving License Scan',
                        'icon' => 'fa-id-badge',
                        'accept' => 'image/*,.jpg,.jpeg,.jfif,.png,.webp,application/pdf,.pdf',
                        'hint' => 'BRTA License Image or PDF • Max 15MB',
                        'span' => '',
                        'existingUrl' => $agent->license_document_url ?? '',
                    ],
                    [
                        'name' => 'education_document',
                        'label' => 'Education Certificate',
                        'icon' => 'fa-graduation-cap',
                        'accept' => 'image/*,.jpg,.jpeg,.jfif,.png,.webp,application/pdf,.pdf',
                        'hint' => 'Certificate Image or PDF • Max 15MB',
                        'span' => '',
                        'existingUrl' => $agent->education_document_url ?? '',
                    ],
                    [
                        'name' => 'cv_document',
                        'label' => 'CV / Resume Document',
                        'icon' => 'fa-file-lines',
                        'accept' => 'image/*,.jpg,.jpeg,.jfif,.png,.webp,application/pdf,.pdf',
                        'hint' => 'PDF or Image • Max 15MB',
                        'span' => 'sm:col-span-2',
                        'existingUrl' => $agent->cv_document_url ?? '',
                    ],
                ];
            @endphp

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                @foreach($editUploadCards as $card)
                    @php
                        $existingRaw = (string) ($card['existingUrl'] ?? '');
                        $hasExisting = $existingRaw !== '';
                        $existingIsPdf = str_starts_with($existingRaw, 'data:application/pdf') || str_ends_with(strtolower($existingRaw), '.pdf');
                    @endphp
                    <div
                        class="{{ $card['span'] }}"
                        x-data="{
                            existingUrl: @js($existingRaw),
                            existingIsPdf: {{ $existingIsPdf ? 'true' : 'false' }},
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
                            clearNewFile() {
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
                        <div class="mb-1.5 flex items-center justify-between">
                            <label class="font-bold text-[var(--foreground)] flex items-center gap-1.5">
                                <i class="fa-solid {{ $card['icon'] }} text-[var(--accent-dark)]"></i>
                                <span>{{ $card['label'] }}</span>
                            </label>
                            <template x-if="previewUrl">
                                <span class="inline-flex items-center gap-1 rounded bg-emerald-100 px-2.5 py-0.5 text-[10px] font-semibold text-emerald-800">
                                    <i class="fa-solid fa-circle-check"></i> New File Selected
                                </span>
                            </template>
                            <template x-if="!previewUrl && existingUrl">
                                <span class="inline-flex items-center gap-1 rounded bg-[var(--mint-100)] border border-[var(--border)] px-2.5 py-0.5 text-[10px] font-semibold text-[var(--foreground)]">
                                    <i class="fa-solid fa-circle-check text-emerald-700 dark:text-emerald-400"></i> Uploaded ✓
                                </span>
                            </template>
                        </div>

                        <div
                            @dragover.prevent="dragging = true"
                            @dragleave.prevent="dragging = false"
                            @drop.prevent="onDrop($event)"
                            :class="missingDocs.includes('{{ $card['name'] }}') ? 'border-rose-500 bg-rose-50/70 dark:bg-rose-950/35' : (dragging ? 'border-[var(--accent-dark)] bg-[var(--mint-200)] scale-[1.01]' : ((previewUrl || existingUrl) ? 'border-emerald-600/60 bg-[var(--mint-100)]' : 'border-[var(--border)] bg-[var(--mint-100)]/60 hover:border-[var(--accent-dark)] hover:bg-[var(--mint-100)]'))"
                            class="relative overflow-hidden rounded-lg border-2 border-dashed p-3.5 transition-all duration-200 shadow-sm"
                        >
                            <input
                                x-ref="fileInput"
                                type="file"
                                name="{{ $card['name'] }}"
                                accept="{{ $card['accept'] }}"
                                class="hidden"
                                @change="onInputChange($event)"
                            >

                            <!-- State 1: New File Selected -->
                            <template x-if="previewUrl">
                                <div class="relative space-y-2.5">
                                    <button
                                        type="button"
                                        @click="clearNewFile()"
                                        title="Revert new file"
                                        class="absolute right-1.5 top-1.5 z-10 inline-flex h-7 w-7 items-center justify-center rounded-full bg-rose-600 text-xs font-bold text-white shadow-md transition hover:scale-105 hover:bg-rose-700"
                                    >
                                        ✕
                                    </button>

                                    <template x-if="!isPdf">
                                        <div class="flex items-center justify-center overflow-hidden rounded-md border border-[var(--border)] bg-[var(--card)] p-2">
                                            <img :src="previewUrl" :alt="fileName" class="max-h-36 w-auto rounded-md object-contain shadow-sm">
                                        </div>
                                    </template>

                                    <template x-if="isPdf">
                                        <div class="flex items-center gap-3 rounded-md border border-[var(--border)] bg-[var(--card)] p-3.5">
                                            <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-lg bg-rose-100 text-rose-700">
                                                <i class="fa-solid fa-file-pdf text-2xl"></i>
                                            </div>
                                            <div class="min-w-0 flex-1">
                                                <p class="truncate text-xs font-semibold text-[var(--foreground)]" x-text="fileName"></p>
                                                <a :href="previewUrl" target="_blank" class="mt-0.5 inline-flex items-center gap-1 text-[11px] font-bold text-emerald-700 dark:text-emerald-400 hover:underline">
                                                    <span>Preview new PDF</span>
                                                    <i class="fa-solid fa-arrow-up-right-from-square text-[9px]"></i>
                                                </a>
                                            </div>
                                        </div>
                                    </template>

                                    <div class="flex items-center justify-between gap-2 pt-0.5 text-[11px]">
                                        <div class="flex items-center gap-1.5 min-w-0">
                                            <span class="shrink-0 rounded bg-emerald-100 px-2 py-0.5 text-[10px] font-semibold text-emerald-900" x-text="fileType"></span>
                                            <span class="truncate font-semibold text-[var(--foreground)]" x-text="fileName"></span>
                                            <span class="shrink-0 text-[10px] text-[var(--muted-foreground)] tabular-nums" x-text="'(' + fileSize + ')'"></span>
                                        </div>
                                        <button
                                            type="button"
                                            @click="$refs.fileInput.click()"
                                            class="meramot-btn-secondary shrink-0 px-2.5 py-1 text-[10px]"
                                        >
                                            Change
                                        </button>
                                    </div>
                                </div>
                            </template>

                            <!-- State 2: Existing Uploaded Document Preview -->
                            <template x-if="!previewUrl && existingUrl">
                                <div class="space-y-2.5">
                                    <template x-if="!existingIsPdf">
                                        <div class="flex items-center justify-center overflow-hidden rounded-md border border-[var(--border)] bg-[var(--card)] p-2">
                                            <img :src="existingUrl" alt="{{ $card['label'] }}" class="max-h-36 w-auto rounded-md object-contain shadow-sm">
                                        </div>
                                    </template>

                                    <template x-if="existingIsPdf">
                                        <div class="flex items-center gap-3 rounded-md border border-[var(--border)] bg-[var(--card)] p-3.5">
                                            <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-lg bg-rose-100 text-rose-700">
                                                <i class="fa-solid fa-file-pdf text-2xl"></i>
                                            </div>
                                            <div class="min-w-0 flex-1">
                                                <p class="text-xs font-semibold text-[var(--foreground)]">Saved PDF Document</p>
                                                <p class="text-[10px] text-[var(--muted-foreground)]">Currently attached to your application</p>
                                            </div>
                                        </div>
                                    </template>

                                    <div class="flex items-center justify-between gap-2 pt-0.5 text-[11px]">
                                        <span class="text-[11px] font-semibold text-emerald-700 dark:text-emerald-400">
                                            <i class="fa-solid fa-check-double mr-1"></i>Saved on file
                                        </span>
                                        <button
                                            type="button"
                                            @click="$refs.fileInput.click()"
                                            class="meramot-btn-secondary px-3 py-1 text-[10px]"
                                        >
                                            <i class="fa-solid fa-upload mr-1"></i>Replace File
                                        </button>
                                    </div>
                                </div>
                            </template>

                            <!-- State 3: Empty Dropzone -->
                            <template x-if="!previewUrl && !existingUrl">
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
                        </div>
                    </div>
                @endforeach
            </div>
        </section>

        <div class="flex flex-col sm:flex-row items-center justify-end gap-3">
            <a href="/delivery-agent/status" class="meramot-btn-secondary w-full sm:w-auto px-6 py-3 min-h-[44px]">
                Cancel
            </a>
            <button type="submit" class="meramot-btn-primary group w-full sm:w-auto px-7 py-3.5 min-h-[44px] shadow-md">
                <span>{{ $isRejected ? 'Save &amp; Re-Submit for Review' : 'Save Updated Application' }}</span>
                <i class="fa-solid fa-arrow-right text-xs transition-transform duration-200 group-hover:translate-x-1"></i>
            </button>
        </div>
    </form>
</div>
@endsection
