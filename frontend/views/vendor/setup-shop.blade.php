@extends('layouts.app')

@section('title', 'Set Up Your Shop | Meramot Vendor')

@section('content')
@php
    $branches = collect($branches ?? ($primaryShop ? [$primaryShop] : []));
    $isEditMode = (bool) optional($primaryShop)->setup_complete;
    $onboardingTags = $onboardingTags ?? [];
    $serviceSuggestions = $serviceSuggestions ?? [];

    $formatRateInput = static function ($val): string {
        if ($val === null || $val === '') {
            return '';
        }
        if (!is_numeric($val)) {
            return (string) $val;
        }
        $num = round((float) $val, 2);
        return fmod($num, 1.0) == 0.0
            ? (string) (int) $num
            : number_format($num, 2, '.', '');
    };

    // Fixed-price services & packages start EMPTY for a new vendor. They are only
    // pre-filled from items the vendor has already published (or a failed submit).
    $initialServices = [];
    if (is_array(old('skill_tags'))) {
        foreach ((array) old('skill_tags') as $item) {
            $trimmed = trim((string) $item);
            if ($trimmed === '') continue;
            $parts = explode('|', $trimmed, 3);
            $initialServices[] = [
                'name' => trim($parts[0]),
                'price' => trim($parts[1] ?? ''),
                'description' => trim($parts[2] ?? ''),
            ];
        }
    } elseif ($primaryShop && $primaryShop->relationLoaded('services')) {
        foreach ($primaryShop->services->sortBy('sort_order') as $svc) {
            $initialServices[] = [
                'name' => $svc->name,
                'price' => $svc->base_price !== null ? (string) (float) $svc->base_price : '',
                'description' => (string) ($svc->short_description ?? ''),
            ];
        }
    }
@endphp

<div
    class="mx-auto max-w-5xl px-4 py-8 md:px-6"
    x-data="{
        logoPreview: @js($primaryShop->logo_url ?? $profile->logo_url ?? ''),
        bannerPreview: @js($primaryShop->banner_url ?? ''),
        shopName: @js(old('shop_name', $primaryShop->name ?? $profile->shop_name ?? '')),
        phone: @js(old('phone', $primaryShop->phone ?? $profile->phone ?? $user->phone ?? '')),
        description: @js(old('description', $primaryShop->description ?? $profile->notes ?? '')),
        address: @js(old('address', $primaryShop->address ?? $profile->shop_address ?? '')),
        gpsAddress: @js(old('gps_address', $primaryShop->gps_address ?? $profile->gps_address ?? '')),
        sameAsGps: {{ old('same_as_gps_location', $primaryShop->same_as_gps_location ?? $profile->same_as_gps_location ?? false) ? 'true' : 'false' }},
        city: @js(old('city', $primaryShop->city ?? $profile->city ?? 'Dhaka') ?: 'Dhaka'),
        area: @js(old('area', $primaryShop->area ?? $profile->area ?? '')),
        lat: @js(old('latitude', $primaryShop->latitude ?? $profile->shop_latitude ?? '')),
        lng: @js(old('longitude', $primaryShop->longitude ?? $profile->shop_longitude ?? '')),
        services: @js($initialServices),
        serviceName: '',
        servicePrice: '',
        serviceDescription: '',
        priceHint: '',
        serviceError: '',
        editingIndex: null,
        suggestions: @js($serviceSuggestions),
        showSuggestions: false,
        capCourier: {{ old('courier_pickup', $profile->courier_pickup ?? ($primaryShop?->supportsCourierPickup() ?? false)) ? 'true' : 'false' }},
        capInShop: {{ old('in_shop_repair', $profile->in_shop_repair ?? ($primaryShop?->supportsInShopRepair() ?? true)) ? 'true' : 'false' }},
        capSpareParts: {{ old('spare_parts', $profile->spare_parts ?? ($primaryShop?->supportsSpareParts() ?? false)) ? 'true' : 'false' }},
        capFixedPackages: {{ old('provides_fixed_packages', $profile->provides_fixed_packages ?? ($primaryShop?->supportsFixedPackages() ?? false)) ? 'true' : 'false' }},
        capError: '',
        get isPureSparePartsWholesaler() {
            return this.capSpareParts && !this.capCourier && !this.capInShop && !this.capFixedPackages;
        },
        get hasAnyCapability() {
            return this.capCourier || this.capInShop || this.capSpareParts || this.capFixedPackages || this.services.length > 0;
        },
        syncFixedPkgFromDom(formEl) {
            const radio = formEl?.querySelector('input[name=provides_fixed_packages]:checked');
            if (radio) {
                this.capFixedPackages = radio.value === '1';
            }
        },
        handleLogoFile(event) {
            const file = event.target.files?.[0];
            if (!file) return;
            this.logoPreview = URL.createObjectURL(file);
        },
        handleBannerFile(event) {
            const file = event.target.files?.[0];
            if (!file) return;
            this.bannerPreview = URL.createObjectURL(file);
        },
        applyMapLocation(loc) {
            if (!loc) return;
            this.gpsAddress = loc.address || this.gpsAddress;
            this.lat = typeof loc.lat === 'number' ? loc.lat.toFixed(6) : this.lat;
            this.lng = typeof loc.lng === 'number' ? loc.lng.toFixed(6) : this.lng;
            if (loc.city) {
                this.city = window.MeramotLocationCatalog
                    ? window.MeramotLocationCatalog.findDistrict(loc.city)
                    : loc.city;
            }
            if (loc.area) this.area = loc.area;
            if (!this.address || this.sameAsGps) {
                this.address = loc.address || this.address;
            }
        },
        addService() {
            const name = this.serviceName.trim().replace(/\|/g, '/');
            const price = this.servicePrice.toString().trim();
            const description = this.serviceDescription.trim().replace(/\|/g, '/');
            this.serviceError = '';
            if (!name) { this.serviceError = 'Enter a service or package name.'; return; }
            if (price === '' || isNaN(Number(price)) || Number(price) <= 0) {
                this.serviceError = 'Set a fixed price (৳) greater than 0.';
                return;
            }
            const duplicateIdx = this.services.findIndex(s => s.name.toLowerCase() === name.toLowerCase());
            if (this.editingIndex !== null) {
                if (duplicateIdx !== -1 && duplicateIdx !== this.editingIndex) {
                    this.serviceError = 'This service is already in your list.';
                    return;
                }
                this.services.splice(this.editingIndex, 1, { name, price, description });
            } else {
                if (duplicateIdx !== -1) { this.serviceError = 'This service is already in your list.'; return; }
                this.services.push({ name, price, description });
            }
            this.resetServiceForm();
        },
        resetServiceForm() {
            this.serviceName = '';
            this.servicePrice = '';
            this.serviceDescription = '';
            this.priceHint = '';
            this.serviceError = '';
            this.editingIndex = null;
            this.showSuggestions = false;
        },
        useSuggestion(sug) {
            this.editingIndex = null;
            this.serviceName = sug.name;
            this.priceHint = sug.hint ? Number(sug.hint).toLocaleString() : '';
            this.serviceError = '';
            this.showSuggestions = false;
            this.$nextTick(() => this.$refs.servicePriceInput?.focus());
        },
        editService(index) {
            const svc = this.services[index];
            if (!svc) return;
            this.editingIndex = index;
            this.serviceName = svc.name;
            this.servicePrice = svc.price;
            this.serviceDescription = svc.description || '';
            this.serviceError = '';
            this.$nextTick(() => this.$refs.serviceNameInput?.focus());
        },
        removeService(index) {
            this.services.splice(index, 1);
            if (this.editingIndex === index) this.resetServiceForm();
        },
        isAdded(name) {
            return this.services.some(s => s.name.toLowerCase() === name.toLowerCase());
        },
        filteredSuggestions() {
            const q = this.serviceName.toLowerCase().trim();
            return this.suggestions.filter(s =>
                (!q || s.name.toLowerCase().includes(q)) && !this.isAdded(s.name)
            );
        }
    }"
    @meramot-location-changed.window="applyMapLocation($event.detail)"
>
    <div class="meramot-panel p-4 sm:p-6 md:p-8 shadow-lg">
        <div class="flex flex-col sm:flex-row sm:items-start justify-between gap-3">
            <div class="min-w-0">
                <p class="text-[10px] sm:text-[11px] font-bold uppercase tracking-[0.14em] text-[var(--muted-foreground)]">
                    Vendor
                </p>
                <h1 class="mt-2 text-xl sm:text-2xl font-bold tracking-tight text-[var(--foreground)] leading-tight">
                    {{ $isEditMode ? 'Edit vendor details' : 'Set up your shop' }}
                </h1>
                <p class="mt-2 max-w-3xl text-sm text-[var(--muted-foreground)]">
                    {{ $isEditMode
                        ? 'Update your workshop details, offered services, standard rates, and skill specializations.'
                        : 'Complete your workshop profile before accepting marketplace orders. Your listing becomes publicly visible once pricing, services, and business details are confirmed.' }}
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-2 shrink-0">
                <a href="{{ route('vendor.onboarding') }}" class="meramot-btn-secondary min-h-[40px] sm:min-h-0">
                    &larr; Onboarding
                </a>
                @if($isEditMode)
                    <a href="{{ route('vendor.dashboard') }}" class="meramot-btn-primary min-h-[40px] sm:min-h-0">
                        Vendor Dashboard &rarr;
                    </a>
                @endif
            </div>
        </div>

        @if($branches->count() > 1)
            <div class="mt-5 flex flex-col gap-2 meramot-inset p-4 sm:flex-row sm:items-center sm:justify-between">
                <div class="min-w-0">
                    <span class="block text-xs font-bold uppercase tracking-wider text-[var(--accent-dark)]">
                        <i class="fa-solid fa-code-branch mr-1"></i> Active Branch Configuration
                    </span>
                    <span class="block text-xs text-[var(--muted-foreground)]">
                        Select which workshop branch's pricing &amp; details to configure
                    </span>
                </div>
                <select
                    aria-label="Select workshop branch"
                    onchange="window.location.href='{{ route('vendor.setup-shop') }}?shop_id=' + encodeURIComponent(this.value)"
                    class="meramot-input w-full sm:w-auto font-semibold tabular-nums"
                >
                    @foreach($branches as $b)
                        <option value="{{ $b->id }}" {{ (int) ($primaryShop->id ?? 0) === (int) $b->id ? 'selected' : '' }}>
                            {{ $b->name }}{{ $b->display_branch_tag ? ' [' . $b->display_branch_tag . ']' : ($b->area ? ' (' . $b->area . ')' : '') }} — Inspection ৳{{ $formatRateInput($b->inspection_fee ?? 0) }}
                        </option>
                    @endforeach
                </select>
            </div>
        @endif

        @if($errors->any())
            <div class="mt-5 rounded-xl border border-rose-200 dark:border-rose-800/60 bg-rose-50 dark:bg-rose-950/40 px-4 py-3 text-xs md:text-sm text-rose-700 dark:text-rose-200 space-y-1">
                @foreach($errors->all() as $error)
                    <div>• {{ $error }}</div>
                @endforeach
            </div>
        @endif

        <form
            method="POST"
            action="{{ route('vendor.setup-shop.store') }}"
            enctype="multipart/form-data"
            class="mt-8 space-y-7"
            @change="syncFixedPkgFromDom($event.currentTarget); if (hasAnyCapability) capError = ''"
            @submit="syncFixedPkgFromDom($event.currentTarget); if (!hasAnyCapability) { $event.preventDefault(); capError = 'Enable at least one capability (Courier Pickup, In-Shop Repair, Spare Parts Store, or Fixed-Price Packages).'; }"
        >
            @csrf
            <input type="hidden" name="shop_id" value="{{ $primaryShop->id ?? '' }}">

            <!-- 1. Shop Identity -->
            <section class="meramot-inset p-4 sm:p-5 md:p-6">
                <h2 class="text-base sm:text-lg font-bold tracking-tight text-[var(--foreground)]">Shop identity</h2>

                <div class="mt-4 grid gap-4 md:grid-cols-[auto_1fr] items-center">
                    <div class="flex flex-col sm:flex-row items-center gap-4">
                        <div class="relative h-24 w-24 md:h-28 md:w-28 shrink-0 overflow-hidden rounded-lg border-2 border-dashed border-[var(--border)] bg-[var(--card)]">
                            <template x-if="logoPreview">
                                <div class="h-full w-full relative">
                                    <img :src="logoPreview" alt="Shop Logo" class="h-full w-full object-cover">
                                    <button type="button" @click="logoPreview = ''; if ($refs.setupLogo) $refs.setupLogo.value = ''" class="absolute right-1 top-1 rounded bg-black/60 px-2 py-0.5 text-xs text-white hover:bg-rose-600">✕</button>
                                </div>
                            </template>
                            <template x-if="!logoPreview">
                                <label class="flex h-full w-full cursor-pointer flex-col items-center justify-center text-[var(--muted-foreground)] hover:text-[var(--accent-dark)]">
                                    <i class="fa-solid fa-image text-xl mb-1"></i>
                                    <span class="text-[10px] font-bold uppercase tracking-wider">Logo</span>
                                    <input x-ref="setupLogo" type="file" name="logo" accept="image/png,image/jpeg,image/webp" class="hidden" @change="handleLogoFile($event)">
                                </label>
                            </template>
                        </div>
                        <div class="text-center sm:text-left">
                            <p class="text-sm font-semibold text-[var(--foreground)]">Shop Logo (Optional)</p>
                            <p class="mt-0.5 max-w-[200px] text-xs text-[var(--muted-foreground)]">Square workshop badge shown on search tiles.</p>
                        </div>
                    </div>

                    <div class="relative h-24 md:h-28 w-full overflow-hidden rounded-lg border-2 border-dashed border-[var(--border)] bg-[var(--card)]/90">
                        <template x-if="bannerPreview">
                            <div class="h-full w-full relative">
                                <img :src="bannerPreview" alt="Storefront Cover Banner" class="h-full w-full object-cover">
                                <button type="button" @click="bannerPreview = ''; if ($refs.setupBanner) $refs.setupBanner.value = ''" class="absolute right-2 top-2 rounded bg-black/65 px-2.5 py-0.5 text-xs font-bold text-white hover:bg-rose-600">✕ Remove Cover</button>
                            </div>
                        </template>
                        <template x-if="!bannerPreview">
                            <label class="flex h-full w-full cursor-pointer flex-col items-center justify-center px-4 text-center text-[var(--muted-foreground)] hover:text-[var(--accent-dark)]">
                                <i class="fa-solid fa-panorama text-lg mb-1"></i>
                                <span class="text-xs font-semibold text-[var(--foreground)]">Storefront Cover Banner (Optional)</span>
                                <span class="text-[11px] text-[var(--muted-foreground)]">Wide workshop photo displayed at the top of your public shop page</span>
                                <input x-ref="setupBanner" type="file" name="banner" accept="image/png,image/jpeg,image/webp" class="hidden" @change="handleBannerFile($event)">
                            </label>
                        </template>
                    </div>
                </div>

                <div class="mt-5 grid gap-4 md:grid-cols-2">
                    <label class="block">
                        <span class="mb-1.5 block text-sm font-medium text-[var(--foreground)]">Shop name *</span>
                        <input
                            type="text"
                            name="shop_name"
                            x-model="shopName"
                            required
                            placeholder="Enter your shop name"
                            class="meramot-input py-3"
                        >
                    </label>

                    <label class="block">
                        <span class="mb-1.5 block text-sm font-medium text-[var(--foreground)]">Contact phone *</span>
                        <input
                            type="tel"
                            name="phone"
                            x-model="phone"
                            autocomplete="tel"
                            inputmode="tel"
                            maxlength="14"
                            required
                            placeholder="01XXXXXXXXX"
                            class="meramot-input py-3 font-mono tabular-nums"
                        >
                    </label>

                    <label class="block md:col-span-2">
                        <span class="mb-1.5 block text-sm font-medium text-[var(--foreground)]">Shop description</span>
                        <textarea
                            name="description"
                            x-model="description"
                            rows="3"
                            placeholder="Tell customers what your workshop specializes in"
                            class="meramot-input py-3"
                        ></textarea>
                    </label>
                </div>
            </section>

            <!-- 2. Shop Location -->
            <section class="meramot-inset p-4 sm:p-5 md:p-6">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 class="text-base sm:text-lg font-bold tracking-tight text-[var(--foreground)]">Shop location</h2>
                    <button
                        type="button"
                        @click="$dispatch('meramot-open-location-modal')"
                        class="meramot-btn-secondary"
                    >
                        <i class="fa-solid fa-location-dot text-[var(--accent-dark)]"></i>
                        <span x-text="lat && lng ? 'Update location on map' : 'Pin exact location on map'"></span>
                    </button>
                </div>

                <input type="hidden" name="latitude" :value="lat">
                <input type="hidden" name="longitude" :value="lng">
                <input type="hidden" name="gps_address" :value="gpsAddress">

                <div class="mt-4 grid gap-4 md:grid-cols-2">
                    <div class="md:col-span-2">
                        <div class="flex flex-wrap items-center justify-between gap-2 mb-1.5">
                            <span class="text-sm font-medium text-[var(--foreground)]">Public Shop Address *</span>
                            <label class="inline-flex items-center gap-2 text-xs font-medium text-[var(--accent-dark)] cursor-pointer">
                                <input type="checkbox" name="same_as_gps_location" value="1" x-model="sameAsGps" @change="if(sameAsGps && gpsAddress) address = gpsAddress" class="accent-[var(--accent-dark)]">
                                <span>Same as pinned map location</span>
                            </label>
                        </div>
                        <input
                            type="text"
                            name="address"
                            x-model="address"
                            required
                            placeholder="Full public storefront address"
                            class="meramot-input py-3"
                        >
                    </div>

                    <div class="md:col-span-2">
                        @include('vendor.partials.branch-location-picker-fields', [
                            'cityExpr' => 'city',
                            'areaExpr' => 'area',
                            'latExpr' => 'lat',
                            'lngExpr' => 'lng',
                            'gpsAddressExpr' => 'gpsAddress',
                            'addressExpr' => 'address',
                            'sameAsGpsExpr' => 'sameAsGps',
                            'contextKey' => 'setup-shop',
                        ])
                    </div>
                </div>
            </section>

            <!-- 3. Store Capabilities & Fulfillment Modes -->
            <section class="meramot-inset p-4 sm:p-5 md:p-6">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <div>
                        <h2 class="text-base sm:text-lg font-bold tracking-tight text-[var(--foreground)]">Store capabilities &amp; fulfillment modes</h2>
                        <p class="mt-1 text-xs md:text-sm text-[var(--muted-foreground)]">
                            Offer Courier Pickup, In-Shop Walk-In Repair, both, or run strictly as a Spare Parts Store/Wholesaler. At least one capability (or Fixed-Price Packages below) must remain active.
                        </p>
                    </div>
                </div>
                <div class="mt-4 grid gap-3 md:grid-cols-3">
                    <label
                        :class="capCourier ? 'border-[var(--accent-dark)] bg-[var(--card)] ring-1 ring-[var(--accent-dark)]/25' : 'border-[var(--border)] bg-[var(--card)]/70'"
                        class="flex items-start gap-3 rounded-lg border p-4 text-sm text-[var(--foreground)] cursor-pointer transition"
                    >
                        <input type="checkbox" name="courier_pickup" value="1" x-model="capCourier" {{ old('courier_pickup', $profile->courier_pickup ?? ($primaryShop?->supportsCourierPickup() ?? false)) ? 'checked' : '' }} class="mt-0.5 h-4 w-4 accent-[var(--accent-dark)] shrink-0">
                        <div>
                            <span class="block font-bold text-[var(--foreground)]">Courier pickup</span>
                            <span class="mt-0.5 block text-xs text-[var(--muted-foreground)] leading-snug">Platform rider picks up the customer's device, delivers it to your workshop, and returns it once fixed.</span>
                        </div>
                    </label>
                    <label
                        :class="capInShop ? 'border-[var(--accent-dark)] bg-[var(--card)] ring-1 ring-[var(--accent-dark)]/25' : 'border-[var(--border)] bg-[var(--card)]/70'"
                        class="flex items-start gap-3 rounded-lg border p-4 text-sm text-[var(--foreground)] cursor-pointer transition"
                    >
                        <input type="checkbox" name="in_shop_repair" value="1" x-model="capInShop" {{ old('in_shop_repair', $profile->in_shop_repair ?? ($primaryShop?->supportsInShopRepair() ?? true)) ? 'checked' : '' }} class="mt-0.5 h-4 w-4 accent-[var(--accent-dark)] shrink-0">
                        <div>
                            <span class="block font-bold text-[var(--foreground)]">In-shop repair</span>
                            <span class="mt-0.5 block text-xs text-[var(--muted-foreground)] leading-snug">Customer walks into your shop, receives on-site service, and pays via Meramot — zero delivery required.</span>
                        </div>
                    </label>
                    <label
                        :class="capSpareParts ? 'border-[var(--accent-dark)] bg-[var(--card)] ring-1 ring-[var(--accent-dark)]/25' : 'border-[var(--border)] bg-[var(--card)]/70'"
                        class="flex items-start gap-3 rounded-lg border p-4 text-sm text-[var(--foreground)] cursor-pointer transition"
                    >
                        <input type="checkbox" name="spare_parts" value="1" x-model="capSpareParts" {{ old('spare_parts', $profile->spare_parts ?? ($primaryShop?->supportsSpareParts() ?? false)) ? 'checked' : '' }} class="mt-0.5 h-4 w-4 accent-[var(--accent-dark)] shrink-0">
                        <div>
                            <span class="block font-bold text-[var(--foreground)]">Spare parts store</span>
                            <span class="mt-0.5 block text-xs text-[var(--muted-foreground)] leading-snug">Sell OEM &amp; replacement components online. Uncheck repair modes to operate purely as a wholesaler.</span>
                        </div>
                    </label>
                </div>

                <div x-show="capError" x-cloak class="mt-3 rounded-xl border border-rose-200 dark:border-rose-800/60 bg-rose-50 dark:bg-rose-950/40 px-4 py-2.5 text-xs font-semibold text-rose-800 dark:text-rose-200" x-text="capError"></div>
            </section>

            <!-- 4. Your Pricing -->
            <section class="meramot-inset p-4 sm:p-5 md:p-6">
                <h2 class="text-base sm:text-lg font-bold tracking-tight text-[var(--foreground)]">Your pricing</h2>
                <p class="mt-1 text-xs md:text-sm text-[var(--muted-foreground)]">
                    Configure your standard rates below. Workshops are published only with merchant-confirmed pricing.
                </p>

                <div x-show="isPureSparePartsWholesaler" x-cloak class="mt-3 rounded-xl border border-emerald-200 dark:border-emerald-800/60 bg-emerald-50/80 dark:bg-emerald-950/35 px-4 py-3 text-xs text-emerald-950 dark:text-emerald-200">
                    <i class="fa-solid fa-boxes-stacked mr-1.5 text-emerald-700 dark:text-emerald-400"></i>
                    <strong>Spare Parts Wholesaler / Store Mode active:</strong> inspection and base labor fees are optional and default to ৳0 for pure parts storefronts.
                </div>

                <div class="mt-4 grid gap-4 md:grid-cols-2">
                    <label class="block">
                        <span class="mb-1.5 block text-sm font-medium text-[var(--foreground)]">
                            Inspection / diagnosis fee (৳) <span x-text="isPureSparePartsWholesaler ? '(optional for parts store)' : '*'">*</span>
                        </span>
                        <input
                            type="number"
                            min="0"
                            step="0.01"
                            name="inspection_fee"
                            value="{{ $formatRateInput(old('inspection_fee', $primaryShop->inspection_fee ?? '')) }}"
                            onwheel="this.blur()"
                            :required="!isPureSparePartsWholesaler"
                            placeholder="e.g. 300"
                            class="meramot-input py-3 tabular-nums"
                        >
                    </label>

                    <label class="block">
                        <span class="mb-1.5 block text-sm font-medium text-[var(--foreground)]">
                            Base labor fee (৳) <span x-text="isPureSparePartsWholesaler ? '(optional for parts store)' : '*'">*</span>
                        </span>
                        <input
                            type="number"
                            min="0"
                            step="0.01"
                            name="base_labor_fee"
                            value="{{ $formatRateInput(old('base_labor_fee', $primaryShop->base_labor_fee ?? '')) }}"
                            onwheel="this.blur()"
                            :required="!isPureSparePartsWholesaler"
                            placeholder="e.g. 500"
                            class="meramot-input py-3 tabular-nums"
                        >
                    </label>

                    <label class="block">
                        <span class="mb-1.5 block text-sm font-medium text-[var(--foreground)]">
                            Pickup fee (৳) <span class="text-xs font-normal text-[var(--muted-foreground)]" x-show="!capCourier" x-cloak>(applies when Courier Pickup is active)</span>
                        </span>
                        <input
                            type="number"
                            min="0"
                            step="0.01"
                            name="pickup_fee"
                            value="{{ $formatRateInput(old('pickup_fee', $primaryShop->pickup_fee ?? '')) }}"
                            onwheel="this.blur()"
                            placeholder="e.g. 120"
                            class="meramot-input py-3 tabular-nums"
                        >
                    </label>

                    <label class="block">
                        <span class="mb-1.5 block text-sm font-medium text-[var(--foreground)]">Express service fee (৳)</span>
                        <input
                            type="number"
                            min="0"
                            step="0.01"
                            name="express_fee"
                            value="{{ $formatRateInput(old('express_fee', $primaryShop->express_fee ?? '')) }}"
                            onwheel="this.blur()"
                            placeholder="e.g. 250"
                            class="meramot-input py-3 tabular-nums"
                        >
                    </label>
                </div>

                @if($branches->count() > 1)
                    <label class="mt-4 flex items-center gap-3 rounded-md border border-[var(--border)] bg-[var(--card)] px-4 py-3 text-xs sm:text-sm font-medium text-[var(--foreground)] cursor-pointer">
                        <input
                            type="checkbox"
                            name="sync_pricing_all_branches"
                            value="1"
                            {{ old('sync_pricing_all_branches') ? 'checked' : '' }}
                            class="h-4 w-4 accent-[var(--accent-dark)] shrink-0"
                        >
                        <span>Apply these standard rates (inspection, labor, pickup &amp; express fees) across all {{ $branches->count() }} branches</span>
                    </label>
                @endif
            </section>

            <!-- 5. Fixed-Price Services & Packages -->
            <section class="meramot-inset p-4 sm:p-5 md:p-6">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div class="min-w-0">
                        <h2 class="text-base sm:text-lg font-bold tracking-tight text-[var(--foreground)]">Fixed-price services &amp; packages</h2>
                        <p class="mt-1 text-xs md:text-sm text-[var(--muted-foreground)]">
                            Publish services customers can book instantly at a set price. This is optional — without fixed-price items, customers can still request custom quotes.
                        </p>
                    </div>
                    <span class="shrink-0 rounded-md border border-[var(--border)] bg-[var(--card)] px-3 py-1 text-xs font-bold text-[var(--accent-dark)] tabular-nums" x-text="services.length + (services.length === 1 ? ' item' : ' items')"></span>
                </div>

                <!-- Meramot Platform Fixed-Price Packages Opt-In -->
                <div class="mt-4">
                    @include('vendor.partials.fixed-packages-opt-in', [
                        'availablePackages' => $availablePackages ?? collect(),
                        'profile' => $profile ?? null,
                        'targetShop' => $primaryShop ?? null,
                    ])
                </div>

                <!-- Suggestions derived from onboarding specialty tags -->
                <div class="mt-4 rounded-lg border border-dashed border-[var(--border)] bg-[var(--card)]/85 p-4" x-show="suggestions.length > 0">
                    <p class="text-xs font-semibold uppercase tracking-wide text-[var(--muted-foreground)]">
                        <i class="fa-solid fa-list-check mr-1"></i>
                        Suggested for your specialties
                    </p>
                    @if(!empty($onboardingTags))
                        <p class="mt-1 text-xs text-[var(--muted-foreground)] break-words">
                            Based on the tags you selected during onboarding: {{ implode(', ', array_slice($onboardingTags, 0, 6)) }}{{ count($onboardingTags) > 6 ? '…' : '' }}
                        </p>
                    @else
                        <p class="mt-1 text-xs text-[var(--muted-foreground)]">Common services to get you started.</p>
                    @endif
                    <div class="mt-3 flex flex-wrap gap-2">
                        <template x-for="sug in suggestions" :key="sug.name">
                            <button
                                type="button"
                                x-show="!isAdded(sug.name)"
                                @click="useSuggestion(sug)"
                                class="inline-flex max-w-full items-center gap-1.5 rounded-md border border-[var(--border)] bg-[var(--mint-100)] px-3 py-1.5 text-left text-xs font-medium text-[var(--foreground)] transition hover:border-[var(--accent-dark)] hover:bg-[var(--mint-200)]"
                                :title="'Typical market price around ৳' + Number(sug.hint).toLocaleString()"
                            >
                                <i class="fa-solid fa-plus text-[10px] text-[var(--accent-dark)]"></i>
                                <span class="break-words" x-text="sug.name"></span>
                            </button>
                        </template>
                        <span x-show="suggestions.every(s => isAdded(s.name))" class="text-xs italic text-[var(--muted-foreground)]">All suggestions have been added.</span>
                    </div>
                </div>

                <!-- Add / edit form -->
                <div class="mt-4 rounded-lg border border-[var(--border)] bg-[var(--card)] p-4">
                    <p class="text-sm font-semibold text-[var(--foreground)]" x-text="editingIndex !== null ? 'Edit service' : 'Add a service or package'"></p>
                    <div class="mt-3 grid gap-3 md:grid-cols-[minmax(0,1fr)_10rem]">
                        <div class="relative min-w-0">
                            <label class="mb-1 block text-xs font-medium text-[var(--muted-foreground)]">Name *</label>
                            <input
                                type="text"
                                x-ref="serviceNameInput"
                                x-model="serviceName"
                                maxlength="150"
                                @focus="showSuggestions = true"
                                @blur="setTimeout(() => showSuggestions = false, 180)"
                                @keydown.enter.prevent="addService()"
                                placeholder="e.g. iPhone 13 Screen Replacement"
                                class="meramot-input py-3"
                            >
                            <div x-show="showSuggestions && serviceName.trim() !== '' && filteredSuggestions().length > 0" x-cloak class="absolute left-0 right-0 top-full z-40 mt-1 max-h-48 overflow-y-auto rounded-lg border border-[var(--border)] bg-[#f7fef4] dark:bg-[#141e18] p-1 shadow-lg">
                                <template x-for="sug in filteredSuggestions()" :key="'dd-' + sug.name">
                                    <button
                                        type="button"
                                        @mousedown.prevent="useSuggestion(sug)"
                                        class="w-full rounded-md px-3 py-2 text-left text-sm text-[var(--foreground)] hover:bg-[var(--mint-100)]"
                                        x-text="sug.name"
                                    ></button>
                                </template>
                            </div>
                        </div>

                        <div class="min-w-0">
                            <label class="mb-1 block text-xs font-medium text-[var(--muted-foreground)]">Fixed price (৳) *</label>
                            <div class="relative">
                                <span class="absolute left-3.5 top-1/2 -translate-y-1/2 text-[var(--muted-foreground)]">৳</span>
                                <input
                                    type="number"
                                    min="1"
                                    step="1"
                                    x-ref="servicePriceInput"
                                    x-model="servicePrice"
                                    onwheel="this.blur()"
                                    @keydown.enter.prevent="addService()"
                                    :placeholder="priceHint ? ('e.g. ' + priceHint) : 'Price'"
                                    class="meramot-input py-3 pl-8 pr-3 tabular-nums"
                                >
                            </div>
                        </div>
                    </div>

                    <label class="mt-3 block">
                        <span class="mb-1 block text-xs font-medium text-[var(--muted-foreground)]">What's included (optional)</span>
                        <input
                            type="text"
                            x-model="serviceDescription"
                            maxlength="400"
                            @keydown.enter.prevent="addService()"
                            placeholder="e.g. Genuine part, 90-day warranty, same-day service"
                            class="meramot-input py-3"
                        >
                    </label>

                    <p x-show="serviceError" x-cloak class="mt-2 text-xs font-medium text-rose-600" x-text="serviceError"></p>
                    <p x-show="priceHint && !serviceError" x-cloak class="mt-2 text-xs text-[var(--muted-foreground)] tabular-nums">
                        Typical market price is around ৳<span x-text="priceHint"></span>. Set the price you actually charge.
                    </p>

                    <div class="mt-3 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <button
                            type="button"
                            x-show="editingIndex !== null || serviceName || servicePrice || serviceDescription"
                            @click="resetServiceForm()"
                            class="meramot-btn-secondary h-11 px-5 text-sm"
                        >
                            Cancel
                        </button>
                        <button
                            type="button"
                            @click="addService()"
                            class="meramot-btn-primary h-11 px-5 text-sm"
                            x-text="editingIndex !== null ? 'Save changes' : '+ Add to list'"
                        ></button>
                    </div>
                </div>

                <!-- Published list -->
                <div x-show="services.length === 0" class="mt-4 rounded-lg border border-dashed border-[var(--border)] bg-[var(--card)]/70 px-4 py-6 text-center">
                    <i class="fa-solid fa-box-open text-xl text-[var(--muted-foreground)]"></i>
                    <p class="mt-2 text-sm font-medium text-[var(--foreground)]">No fixed-price services yet</p>
                    <p class="mt-1 text-xs text-[var(--muted-foreground)]">Pick a suggestion above or add your own to start receiving direct orders.</p>
                </div>

                <div x-show="services.length > 0" class="mt-4 space-y-2">
                    <template x-for="(svc, index) in services" :key="svc.name">
                        <div class="meramot-console-tile flex flex-col gap-2 px-4 py-3 sm:flex-row sm:items-center sm:justify-between"
                             :class="editingIndex === index ? 'border-[var(--accent-dark)] ring-1 ring-[var(--accent-dark)]' : ''">
                            <input type="hidden" name="skill_tags[]" :value="svc.name + '|' + (svc.price || '') + (svc.description ? ('|' + svc.description) : '')">
                            <div class="min-w-0 flex-1">
                                <p class="break-words text-sm font-semibold text-[var(--foreground)]" x-text="svc.name"></p>
                                <p x-show="svc.description" class="mt-0.5 break-words text-xs text-[var(--muted-foreground)]" x-text="svc.description"></p>
                            </div>
                            <div class="flex shrink-0 items-center justify-between gap-3 sm:justify-end sm:gap-4">
                                <span x-show="svc.price" class="text-sm font-bold text-[var(--accent-dark)] tabular-nums" x-text="'৳' + Number(svc.price).toLocaleString()"></span>
                                <span x-show="!svc.price" class="text-xs font-medium text-amber-700 dark:text-amber-300">Price required — edit to set</span>
                                <div class="flex items-center gap-1.5">
                                    <button type="button" @click="editService(index)" class="meramot-btn-secondary px-3 py-1 text-xs" aria-label="Edit service">
                                        <i class="fa-solid fa-pen text-[11px]"></i> Edit
                                    </button>
                                    <button type="button" @click="removeService(index)" class="rounded-full border border-rose-200 dark:border-rose-800/60 bg-rose-50 dark:bg-rose-950/40 px-3 py-1 text-xs font-semibold text-rose-700 dark:text-rose-200 hover:bg-rose-100 dark:hover:bg-rose-900/50 transition" aria-label="Remove service">
                                        <i class="fa-solid fa-trash text-[11px]"></i> Remove
                                    </button>
                                </div>
                            </div>
                        </div>
                    </template>
                </div>
            </section>

            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-end">
                <a
                    href="{{ route('vendor.onboarding') }}"
                    class="meramot-btn-secondary px-6 py-3 text-sm"
                >
                    Back to onboarding
                </a>
                <button
                    type="submit"
                    class="meramot-btn-primary px-6 py-3 text-sm"
                >
                    {{ $isEditMode ? 'Save vendor details' : 'Save & Publish Shop' }}
                </button>
            </div>
        </form>
    </div>
</div>
@endsection
