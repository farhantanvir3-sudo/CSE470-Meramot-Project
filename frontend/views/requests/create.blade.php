@extends('layouts.app')

@section('title', 'Post Device Repair Request | Meramot')

@section('content')
<div class="mx-auto max-w-3xl px-4 py-6 md:px-6">

    <!-- Breadcrumb -->
    <div class="mb-4 flex items-center gap-2 text-xs text-[var(--muted-foreground)]">
        <a href="/" class="hover:underline" data-i18n="home_nav">Home</a>
        <span>/</span>
        <a href="/requests" class="hover:underline" data-i18n="my_repair_requests">My Repair Requests</a>
        <span>/</span>
        <span class="text-[var(--foreground)] font-semibold" data-i18n="post_repair_request">Post Repair Request</span>
    </div>

    <div class="meramot-card p-4 sm:p-6 md:p-8 shadow-sm">
        
        <div class="mb-6 border-b border-[var(--border)] pb-4">
            <h1 class="text-xl sm:text-2xl font-bold tracking-tight text-[var(--foreground)]" data-i18n="post_device_request_heading">
                Post an Electronic Device Repair Request
            </h1>
        </div>

        <!-- Mistri AI Banner Hook -->
        <div class="mb-6 rounded-lg bg-[var(--mint-100)] border border-[var(--border)] p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3.5">
            <div class="flex items-start sm:items-center gap-3 min-w-0">
                <div class="h-11 w-11 rounded-xl bg-white border border-[var(--border)] flex items-center justify-center p-1 shadow-sm shrink-0">
                    <img src="/images/mistri-ai-avatar.png" alt="Mistri AI" class="h-full w-full object-contain">
                </div>
                <div class="min-w-0">
                    <h4 class="font-semibold text-xs text-[var(--foreground)]" data-i18n="unsure_device">Unsure what is wrong with your device?</h4>
                    <p class="text-[11px] text-[var(--muted-foreground)]" data-i18n="unsure_device_sub">Describe your issue to Mistri AI to get a fault estimate and pre-fill this form.</p>
                </div>
            </div>
            <a href="/ai-consultant/chat" class="w-full sm:w-auto text-center rounded-md bg-[var(--accent-dark)] text-white text-[11px] font-semibold px-4 py-2 hover:opacity-90 transition shrink-0" data-i18n="open_ai_consultant">
                Ask Mistri AI
            </a>
        </div>

        @php
            $mistriHasValues = !empty($mistriPrefill['brand'])
                || !empty($mistriPrefill['model_name'])
                || !empty($mistriPrefill['issue'])
                || !empty($mistriPrefill['issue_description']);
        @endphp
        @if(($mistriPrefill['from'] ?? request('from')) === 'mistri_ai' && $mistriHasValues)
            <div class="mb-5 rounded-lg border border-emerald-300 bg-emerald-50 dark:bg-emerald-950/35 dark:border-emerald-700/50 px-4 py-3 text-xs text-emerald-900 dark:text-emerald-100 flex items-center gap-2.5 shadow-sm">
                <i class="fa-solid fa-circle-check text-emerald-700 dark:text-emerald-400 shrink-0"></i>
                <span>Draft prepared by <strong>Mistri AI</strong> — review or adjust any field below before submitting.</span>
            </div>
        @endif

        @if($errors->any())
            <div class="mb-6 rounded-lg border border-rose-300 bg-rose-50 px-4 py-3 text-xs text-rose-800 space-y-1 shadow-sm">
                @foreach($errors->all() as $err)
                    <div class="font-semibold"><i class="fa-solid fa-circle-exclamation mr-1.5"></i>{{ $err }}</div>
                @endforeach
            </div>
        @endif

        <form method="POST" action="/requests" enctype="multipart/form-data" class="space-y-5 text-xs">
            @csrf

            <!-- Pre-selected Shop alert if came from shop profile or Mistri AI shop match -->
            @if(request('shop_id'))
                <input type="hidden" name="preferred_shop_id" value="{{ request('shop_id') }}">
                <div class="p-3.5 rounded-lg bg-emerald-50 border border-emerald-300 text-emerald-900 text-xs flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
                    <div class="flex items-center gap-2">
                        <i class="fa-solid fa-circle-check text-emerald-700"></i>
                        <span>
                            Direct quote requested from
                            <strong>{{ $selectedShop->name ?? ('Shop Partner #' . request('shop_id')) }}</strong>
                            @if(!empty($selectedShop?->display_branch_tag))
                                <span class="ml-1 rounded bg-emerald-800 px-2 py-0.5 text-[10px] font-bold text-white">{{ $selectedShop->display_branch_tag }}</span>
                            @endif
                        </span>
                    </div>
                    <div class="flex items-center gap-3 shrink-0">
                        <a href="{{ url('/requests/create') . '?' . http_build_query(request()->except('shop_id')) }}" class="font-semibold text-emerald-800 hover:underline">
                            Switch to Open Market Bid
                        </a>
                        @if(!empty($selectedShop))
                            <a href="{{ route('shops.show', $selectedShop->slug) }}" class="font-bold text-emerald-800 hover:underline">View Shop</a>
                        @endif
                    </div>
                </div>
            @endif

            @php
                $initialDeviceTypes = [
                    'Laptop', 'Desktop', 'Mobile Phone', 'Tablet', 'Smartwatch', 'Fitness Tracker',
                    'Headphones/Earbuds', 'Smart TV', 'Monitor', 'Speaker', 'Printer', 'Scanner',
                    'Camera', 'Action Camera', 'Game Console', 'VR Headset', 'Router/Modem',
                    'Drone', 'Projector', 'Power Bank', 'UPS', 'E-Reader', 'External Storage',
                    'Keyboard', 'Streaming Device', 'Dash Cam', 'GPS Device', 'Smart Home Device', 'Other'
                ];
                $initialIssueCategories = [
                    'Screen or display', 'Battery or charging', 'Keyboard or touchpad',
                    'Performance or overheating', 'Water damage', 'Speaker or microphone',
                    'Camera issue', 'Software or OS', 'Network or connectivity',
                    'Data recovery', 'Parts replacement', 'Other'
                ];
                $prefillDeviceType = old('device_type', ($mistriPrefill['device_type'] ?? '') ?: 'Laptop');
                if ($prefillDeviceType !== '' && !in_array($prefillDeviceType, $initialDeviceTypes, true)) {
                    array_splice($initialDeviceTypes, max(0, count($initialDeviceTypes) - 1), 0, [$prefillDeviceType]);
                }
                $prefillIssueCategory = old('issue_category', ($mistriPrefill['issue_category'] ?? '') ?: 'Screen or display');
                if ($prefillIssueCategory !== '' && !in_array($prefillIssueCategory, $initialIssueCategories, true)) {
                    array_splice($initialIssueCategories, max(0, count($initialIssueCategories) - 1), 0, [$prefillIssueCategory]);
                }
            @endphp

            <!-- Mistri AI Tech Device & Symptom Intake -->
            <div
                class="space-y-5"
                x-data="{
                    deviceTypes: @js($initialDeviceTypes),
                    issueCategories: @js($initialIssueCategories),
                    deviceType: @js($prefillDeviceType),
                    brand: @js(old('brand', $mistriPrefill['brand'] ?? '')),
                    modelName: @js(old('model_name', $mistriPrefill['model_name'] ?? '')),
                    year: @js(old('year', $mistriPrefill['year'] ?? '')),
                    specs: @js(old('specs', $mistriPrefill['specs'] ?? '')),
                    issueCategory: @js($prefillIssueCategory),
                    issueTitle: @js(old('issue_title', ($mistriPrefill['issue'] ?? '') ?: ($prefilledIssue ?? request('issue', '')))),
                    issueDescription: @js(old('issue_description', $mistriPrefill['issue_description'] ?? '')),
                    aiAutoClassify: false,
                    checkingModel: false,
                    classifyingIssue: false,
                    deeperSearch: false,
                    isAppliance: false,
                    isRubbish: false,
                    activeField: null,
                    dropdownOpen: false,
                    highlightedIndex: -1,
                    modelSuggestions: [],
                    suggestTimer: null,
                    classifyTimer: null,
                    blurResolveTimer: null,
                    suggestAbort: null,
                    resolvingSpecs: false,
                    skipNextSuggest: false,
                    suggestCache: {},
                    lastSuggestKey: '',
                    lastClassifiedText: '',

                    init() {
                        const params = new URLSearchParams(window.location.search);
                        if (params.get('from') !== 'mistri_ai') return;
                        try {
                            const raw = sessionStorage.getItem('meramot_mistri_draft_v1');
                            if (raw) {
                                const stored = JSON.parse(raw);
                                if (stored && stored.draft && (Date.now() - Number(stored.savedAt || 0)) <= 1800000) {
                                    const d = stored.draft;
                                    if (d.device_type) {
                                        const dt = String(d.device_type).trim();
                                        if (dt && !this.deviceTypes.includes(dt)) {
                                            const idx = this.deviceTypes.indexOf('Other');
                                            if (idx >= 0) this.deviceTypes.splice(idx, 0, dt);
                                            else this.deviceTypes.push(dt);
                                        }
                                        if (dt && !params.get('device_type')) this.deviceType = dt;
                                    }
                                    if (!this.brand && d.brand) this.brand = String(d.brand).toUpperCase();
                                    if (!this.modelName && d.model_name) this.modelName = String(d.model_name).toUpperCase();
                                    if (!this.year && d.year) this.year = String(d.year);
                                    if (!this.specs && d.specs) this.specs = String(d.specs);
                                    if (d.issue_category) {
                                        const ic = String(d.issue_category).trim();
                                        if (ic && !this.issueCategories.includes(ic)) {
                                            const idx = this.issueCategories.indexOf('Other');
                                            if (idx >= 0) this.issueCategories.splice(idx, 0, ic);
                                            else this.issueCategories.push(ic);
                                        }
                                        if (ic && !params.get('issue_category')) this.issueCategory = ic;
                                    }
                                    if (!this.issueTitle && d.issue_title) this.issueTitle = String(d.issue_title);
                                    if (!this.issueDescription && d.issue_description) this.issueDescription = String(d.issue_description);
                                }
                            }
                        } catch (e) {}
                        if (this.brand) this.brand = String(this.brand).trim().toUpperCase();
                        if (this.modelName) this.modelName = String(this.modelName).trim().toUpperCase();
                        if (this.modelName && (!this.year || !this.specs)) {
                            this.$nextTick(() => this.resolveSpecsFromAi());
                        }
                    },

                    closeDropdown() {
                        this.dropdownOpen = false;
                        this.highlightedIndex = -1;
                    },

                    onDeviceFieldFocus(field) {
                        this.activeField = field;
                        if (this.modelSuggestions.length > 0 || this.isAppliance || this.isRubbish) {
                            this.dropdownOpen = true;
                        }
                    },

                    onDeviceKeydown(event, field) {
                        this.activeField = field;
                        if (!this.dropdownOpen || this.modelSuggestions.length === 0) {
                            if (event.key === 'Escape') this.closeDropdown();
                            return;
                        }
                        if (event.key === 'ArrowDown') {
                            event.preventDefault();
                            this.highlightedIndex = (this.highlightedIndex + 1) % this.modelSuggestions.length;
                        } else if (event.key === 'ArrowUp') {
                            event.preventDefault();
                            this.highlightedIndex = (this.highlightedIndex - 1 + this.modelSuggestions.length) % this.modelSuggestions.length;
                        } else if (event.key === 'Enter' && this.highlightedIndex >= 0) {
                            event.preventDefault();
                            const item = this.modelSuggestions[this.highlightedIndex];
                            if (item) this.pickSuggestion(item);
                        } else if (event.key === 'Escape') {
                            event.preventDefault();
                            this.closeDropdown();
                        }
                    },

                    onDeviceFieldInput(field) {
                        this.activeField = field;
                        this.deeperSearch = false;
                        this.highlightedIndex = -1;
                        this.scheduleSuggest();
                    },

                    scheduleSuggest() {
                        clearTimeout(this.suggestTimer);
                        if (this.skipNextSuggest) {
                            this.skipNextSuggest = false;
                            return;
                        }
                        const b = (this.brand || '').trim();
                        const m = (this.modelName || '').trim();
                        if ((b + ' ' + m).trim().length < 3) {
                            this.modelSuggestions = [];
                            this.isAppliance = false;
                            this.isRubbish = false;
                            this.checkingModel = false;
                            this.closeDropdown();
                            return;
                        }
                        const cacheKey = [b.toLowerCase(), m.toLowerCase(), (this.deviceType || '').toLowerCase()].join('|');
                        if (cacheKey === this.lastSuggestKey && !this.deeperSearch) {
                            return;
                        }
                        if (this.suggestCache[cacheKey] && !this.deeperSearch) {
                            const cached = this.suggestCache[cacheKey];
                            this.isAppliance = !!cached.isAppliance;
                            this.isRubbish = !!cached.isRubbish;
                            this.modelSuggestions = Array.isArray(cached.suggestions) ? cached.suggestions : [];
                            this.lastSuggestKey = cacheKey;
                            this.dropdownOpen = this.modelSuggestions.length > 0 || this.isAppliance || this.isRubbish;
                            return;
                        }
                        this.suggestTimer = setTimeout(() => this.fetchModelSuggestions(), 650);
                    },

                    async fetchModelSuggestions(forceTrigger = false) {
                        const b = (this.brand || '').trim();
                        const m = (this.modelName || '').trim();
                        if ((b + ' ' + m).trim().length < 3) return;

                        const cacheKey = [b.toLowerCase(), m.toLowerCase(), (this.deviceType || '').toLowerCase()].join('|');
                        if (!forceTrigger && !this.deeperSearch && this.suggestCache[cacheKey]) {
                            const cached = this.suggestCache[cacheKey];
                            this.isAppliance = !!cached.isAppliance;
                            this.isRubbish = !!cached.isRubbish;
                            this.modelSuggestions = Array.isArray(cached.suggestions) ? cached.suggestions : [];
                            this.lastSuggestKey = cacheKey;
                            this.dropdownOpen = this.modelSuggestions.length > 0 || this.isAppliance || this.isRubbish;
                            return;
                        }

                        if (this.suggestAbort) {
                            try { this.suggestAbort.abort(); } catch (e) {}
                        }
                        this.suggestAbort = new AbortController();
                        this.checkingModel = true;
                        this.isAppliance = false;
                        this.isRubbish = false;

                        try {
                            const res = await fetch('/api/ai/suggest-model', {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                                signal: this.suggestAbort.signal,
                                body: JSON.stringify({
                                    brand: b,
                                    model: m,
                                    deeperSearch: this.deeperSearch,
                                    deviceType: this.deviceType
                                })
                            });
                            const data = await res.json().catch(() => ({}));
                            if (res.status === 429 || data.quota_exceeded) {
                                window.dispatchEvent(new CustomEvent('meramot-ai-quota-error', {
                                    detail: {
                                        force: false,
                                        feature: 'Mistri AI',
                                        message: data.quota_message,
                                        reset_at: data.reset_at || null,
                                        retry_after_seconds: data.retry_after_seconds || null,
                                        eta_text: data.eta_text || ''
                                    }
                                }));
                            }
                            if (data.ok) {
                                this.isAppliance = !!data.isAppliance;
                                this.isRubbish = !!data.isRubbish;
                                const list = (!this.isAppliance && !this.isRubbish && Array.isArray(data.suggestions)) ? data.suggestions : [];
                                this.suggestCache[cacheKey] = {
                                    isAppliance: this.isAppliance,
                                    isRubbish: this.isRubbish,
                                    suggestions: list
                                };
                                this.lastSuggestKey = cacheKey;
                                this.highlightedIndex = -1;

                                if (this.isAppliance || this.isRubbish) {
                                    this.modelSuggestions = [];
                                    this.dropdownOpen = true;
                                    return;
                                }
                                if (list.length === 1 && !this.deeperSearch &&
                                    (list[0].brand || '') === b &&
                                    (list[0].model || '') === m &&
                                    (this.year || !list[0].year)) {
                                    this.modelSuggestions = [];
                                    this.dropdownOpen = false;
                                } else {
                                    this.modelSuggestions = list;
                                    this.dropdownOpen = list.length > 0;
                                }
                            } else {
                                this.modelSuggestions = [];
                                this.dropdownOpen = false;
                            }
                        } catch (err) {
                            if (err && err.name === 'AbortError') return;
                            this.modelSuggestions = [];
                            this.dropdownOpen = false;
                        } finally {
                            this.checkingModel = false;
                        }
                    },

                    pickSuggestion(sug) {
                        clearTimeout(this.blurResolveTimer);
                        this.skipNextSuggest = true;
                        this.brand = String(sug.brand || this.brand || '').trim().toUpperCase();
                        this.modelName = String(sug.model || this.modelName || '').trim().toUpperCase();

                        if (sug.year) {
                            this.year = String(sug.year).replace(/\D/g, '').slice(0, 4);
                        } else if (sug.model) {
                            const ym = String(sug.model).match(/\((19\d\d|20\d\d)\)/);
                            if (ym) this.year = ym[1];
                        }
                        if (sug.hardwareSpecs) {
                            this.specs = String(sug.hardwareSpecs);
                        } else if (sug.specs) {
                            this.specs = String(sug.specs).replace(/^[^•]+•\s*(?:(?:19|20)\d{2}\s*•\s*)?/, '').trim();
                        }

                        if (sug.deviceType) {
                            const dt = String(sug.deviceType).trim();
                            if (dt && !this.deviceTypes.includes(dt)) {
                                const idx = this.deviceTypes.indexOf('Other');
                                if (idx >= 0) this.deviceTypes.splice(idx, 0, dt);
                                else this.deviceTypes.push(dt);
                            }
                            if (dt) this.deviceType = dt;
                        }

                        this.modelSuggestions = [];
                        this.checkingModel = false;
                        this.closeDropdown();
                        if (this.modelName && (!this.year || !this.specs)) {
                            this.resolveSpecsFromAi();
                        }
                    },

                    onDeviceFieldBlur() {
                        clearTimeout(this.blurResolveTimer);
                        this.blurResolveTimer = setTimeout(() => {
                            if (this.brand) this.brand = String(this.brand).trim().toUpperCase();
                            if (this.modelName) this.modelName = String(this.modelName).trim().toUpperCase();
                            if ((this.modelName || '').trim().length >= 2 && (!this.year || !this.specs || !this.brand)) {
                                this.resolveSpecsFromAi();
                            }
                        }, 180);
                    },

                    async resolveSpecsFromAi() {
                        const b = (this.brand || '').trim();
                        const m = (this.modelName || '').trim();
                        if (b.length < 2 && m.length < 2) return;
                        this.resolvingSpecs = true;
                        try {
                            const res = await fetch('/api/ai/resolve-device-specs', {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                                body: JSON.stringify({
                                    brand: b,
                                    model: m,
                                    deviceType: this.deviceType
                                })
                            });
                            const data = await res.json().catch(() => ({}));
                            if (data && data.ok) {
                                this.skipNextSuggest = true;
                                if (data.brand) this.brand = String(data.brand).toUpperCase();
                                if (data.model_name) this.modelName = String(data.model_name).toUpperCase();
                                if (!this.year && data.year) this.year = String(data.year);
                                if (!this.specs && data.specs) this.specs = String(data.specs);
                            }
                        } catch (e) {
                        } finally {
                            this.resolvingSpecs = false;
                        }
                    },

                    searchDeeper() {
                        this.deeperSearch = true;
                        this.fetchModelSuggestions(true);
                    },

                    onProblemInput() {
                        clearTimeout(this.classifyTimer);
                        const txt = (this.issueDescription || '').trim();
                        if (txt.length < 10 || txt === this.lastClassifiedText) return;
                        this.aiAutoClassify = true;
                        this.classifyTimer = setTimeout(() => this.runAutoClassify(), 2200);
                    },

                    async runAutoClassify() {
                        const txt = (this.issueDescription || '').trim();
                        if (txt.length < 10 || txt === this.lastClassifiedText) return;
                        this.classifyingIssue = true;
                        try {
                            const res = await fetch('/api/ai/classify-issue', {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                                body: JSON.stringify({ problem: txt })
                            });
                            const data = await res.json().catch(() => ({}));
                            if (res.status === 429 || data.quota_exceeded) {
                                window.dispatchEvent(new CustomEvent('meramot-ai-quota-error', {
                                    detail: {
                                        force: false,
                                        feature: 'Mistri AI Issue Classifier',
                                        message: data.quota_message,
                                        reset_at: data.reset_at || null,
                                        retry_after_seconds: data.retry_after_seconds || null,
                                        eta_text: data.eta_text || ''
                                    }
                                }));
                            }
                            if (data.ok && data.issueCategory) {
                                this.lastClassifiedText = txt;
                                const cat = String(data.issueCategory).trim();
                                if (cat && !this.issueCategories.includes(cat)) {
                                    const idx = this.issueCategories.indexOf('Other');
                                    if (idx >= 0) this.issueCategories.splice(idx, 0, cat);
                                    else this.issueCategories.push(cat);
                                }
                                if (cat) {
                                    this.issueCategory = cat;
                                    this.aiAutoClassify = false;
                                }
                            }
                        } catch (e) {
                        } finally {
                            this.classifyingIssue = false;
                        }
                    }
                }"
            >
                <input type="hidden" name="ai_auto_classify" :value="aiAutoClassify ? '1' : '0'">

                <!-- 1. Device Type & Brand -->
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label class="block font-bold text-[var(--foreground)] mb-1" data-i18n="device_category">Device Category *</label>
                        <select name="device_type" x-model="deviceType" class="w-full rounded-lg border-2 border-[var(--border)] bg-[var(--mint-300)] focus:bg-[var(--mint-100)] text-xs p-3 font-medium outline-none" required>
                            <template x-for="dtype in deviceTypes" :key="dtype">
                                <option :value="dtype" x-text="dtype" :selected="deviceType === dtype"></option>
                            </template>
                        </select>
                    </div>
                    <div>
                        <label class="block font-bold text-[var(--foreground)] mb-1" data-i18n="brand_name">Brand Name *</label>
                        <div class="relative">
                            <input
                                type="text"
                                name="brand"
                                x-model="brand"
                                @focus="onDeviceFieldFocus('brand')"
                                @input="onDeviceFieldInput('brand')"
                                @blur="onDeviceFieldBlur()"
                                @keydown="onDeviceKeydown($event, 'brand')"
                                placeholder="e.g. APPLE, DELL, LENOVO, ASUS, SAMSUNG, HP..."
                                autocomplete="off"
                                class="w-full rounded-lg border-2 border-[var(--border)] bg-[var(--mint-300)] focus:bg-[var(--mint-100)] text-xs p-3 uppercase outline-none"
                                required
                            >
                            @include('partials.device-autocomplete-dropdown', ['field' => 'brand'])
                        </div>
                    </div>
                </div>

                <!-- 2. Model & Distinguishing Hardware Specs (From commit 695ec21 / 5d858e6) -->
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div class="sm:col-span-1">
                        <label class="block font-bold text-[var(--foreground)] mb-1" data-i18n="model_name">Model Name / Number *</label>
                        <div class="relative">
                            <input
                                type="text"
                                name="model_name"
                                x-model="modelName"
                                @focus="onDeviceFieldFocus('model')"
                                @input="onDeviceFieldInput('model')"
                                @blur="onDeviceFieldBlur()"
                                @keydown="onDeviceKeydown($event, 'model')"
                                placeholder="e.g. MACBOOK PRO, THINKPAD T14, GALAXY S23"
                                autocomplete="off"
                                class="w-full rounded-lg border-2 border-[var(--border)] bg-[var(--mint-300)] focus:bg-[var(--mint-100)] text-xs p-3 uppercase outline-none"
                                required
                            >
                            @include('partials.device-autocomplete-dropdown', ['field' => 'model'])
                        </div>
                    </div>
                    <div>
                        <label class="block font-bold text-[var(--foreground)] mb-1" data-i18n="release_year">Release / Purchase Year</label>
                        <input type="text" name="year" x-model="year" inputmode="numeric" pattern="[0-9]{4}" maxlength="4" data-digits-only placeholder="e.g. 2023" class="w-full rounded-lg border-2 border-[var(--border)] bg-[var(--mint-300)] focus:bg-[var(--mint-100)] text-xs p-3 outline-none">
                    </div>
                    <div>
                        <label class="block font-bold text-[var(--foreground)] mb-1" data-i18n="screen_chipset">Screen Size / Chipset</label>
                        <input type="text" name="specs" x-model="specs" placeholder="e.g. 14-inch OLED, M1 Pro, Core i7" class="w-full rounded-lg border-2 border-[var(--border)] bg-[var(--mint-300)] focus:bg-[var(--mint-100)] text-xs p-3 outline-none">
                    </div>
                </div>

                <!-- 3. Issue Category & Issue Title -->
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label class="block font-bold text-[var(--foreground)] mb-1" data-i18n="problem_category">Primary Problem Category *</label>
                        <div class="relative">
                            <select name="issue_category" x-model="issueCategory" @change="aiAutoClassify = false" class="w-full rounded-lg border-2 border-[var(--border)] bg-[var(--mint-300)] focus:bg-[var(--mint-100)] text-xs p-3 font-medium outline-none" required>
                                <template x-for="icat in issueCategories" :key="icat">
                                    <option :value="icat" x-text="icat" :selected="issueCategory === icat"></option>
                                </template>
                            </select>
                        </div>
                    </div>
                    <div>
                        <label class="block font-bold text-[var(--foreground)] mb-1" data-i18n="issue_headline">Issue Headline *</label>
                        <input type="text" name="issue_title" x-model="issueTitle" placeholder="e.g. Broken display glass, does not turn on" class="w-full rounded-lg border-2 border-[var(--border)] bg-[var(--mint-300)] focus:bg-[var(--mint-100)] text-xs p-3 outline-none" required>
                    </div>
                </div>

                <!-- 4. Detailed Description -->
                <div>
                    <label class="block font-bold text-[var(--foreground)] mb-1" data-i18n="detailed_symptoms">Detailed Symptoms &amp; Device History *</label>
                    <textarea
                        name="issue_description"
                        x-model="issueDescription"
                        @input="onProblemInput()"
                        rows="4"
                        placeholder="Describe symptoms in English, Bengali, or Banglish (e.g. screen ta bhengeche, charge hoy na, water spill)..."
                        class="w-full rounded-lg border-2 border-[var(--border)] bg-[var(--mint-300)] focus:bg-[var(--mint-100)] text-xs p-3 leading-relaxed outline-none"
                        required
                    ></textarea>
                </div>
            </div>

            <!-- 4.5. Interactive Dashed Dropzone Photo Upload -->
            <div
                x-data="{
                    files: [],
                    dragging: false,
                    serverPhotos: @js($mistriDraftPhotos ?? []),
                    init() {
                        const params = new URLSearchParams(window.location.search);
                        let rawAttachments = [];
                        let hasSessionPayload = false;
                        if (params.get('from') === 'mistri_ai') {
                            try {
                                const raw = sessionStorage.getItem('meramot_mistri_draft_v1');
                                if (raw) {
                                    const stored = JSON.parse(raw);
                                    if (stored && Array.isArray(stored.attachments) && (Date.now() - Number(stored.savedAt || 0)) <= 1800000) {
                                        hasSessionPayload = true;
                                        rawAttachments = stored.attachments;
                                    }
                                }
                            } catch (e) {}
                        }
                        if (!hasSessionPayload && rawAttachments.length === 0 && Array.isArray(this.serverPhotos) && this.serverPhotos.length > 0) {
                            rawAttachments = this.serverPhotos;
                        }
                        if (rawAttachments.length === 0) return;

                        const converted = [];
                        rawAttachments.slice(0, 5).forEach((dataUri, idx) => {
                            const m = String(dataUri).match(/^data:([^;]+);base64,(.+)$/);
                            if (!m) return;
                            const mime = m[1];
                            const bin = atob(m[2]);
                            const bytes = new Uint8Array(bin.length);
                            for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
                            const ext = (mime.split('/')[1] || 'jpg').replace('jpeg', 'jpg');
                            const file = new File([bytes], 'device-photo-' + (idx + 1) + '.' + ext, { type: mime });
                            converted.push(file);
                        });
                        if (converted.length > 0) {
                            this.$nextTick(() => this.addFiles(converted));
                        }
                    },
                    formatSize(bytes) {
                        const kb = bytes / 1024;
                        return kb >= 1024 ? (kb / 1024).toFixed(2) + ' MB' : Math.round(kb) + ' KB';
                    },
                    syncInputFiles() {
                        const dt = new DataTransfer();
                        this.files.forEach(item => dt.items.add(item.raw));
                        this.$refs.photosInput.files = dt.files;
                    },
                    handlePickerSelect(event) {
                        this.addFiles(event.target?.files);
                        if (event.target) {
                            event.target.value = '';
                        }
                    },
                    addFiles(fileList) {
                        if (!fileList || !fileList.length) return;
                        Array.from(fileList).forEach(file => {
                            if (this.files.length >= 5) return;
                            if (!file.type.startsWith('image/')) return;
                            const ext = (file.type.split('/')[1] || 'IMG').toUpperCase();
                            this.files.push({
                                id: Math.random().toString(36).slice(2),
                                raw: file,
                                name: file.name,
                                size: this.formatSize(file.size),
                                type: ext,
                                url: URL.createObjectURL(file)
                            });
                        });
                        this.syncInputFiles();
                    },
                    removePhoto(idx) {
                        const removed = this.files[idx];
                        if (removed && removed.url) URL.revokeObjectURL(removed.url);
                        this.files.splice(idx, 1);
                        this.syncInputFiles();
                    },
                    clearAll() {
                        this.files.forEach(f => f.url && URL.revokeObjectURL(f.url));
                        this.files = [];
                        this.$refs.photosInput.value = '';
                        if (this.$refs.photoPickerInput) this.$refs.photoPickerInput.value = '';
                    }
                }"
            >
                <div class="mb-1.5 flex items-center justify-between">
                    <div>
                        <label class="block font-bold text-[var(--foreground)]">
                            <i class="fa-solid fa-images mr-1.5 text-[var(--accent-dark)]"></i><span data-i18n="upload_device_photos">Upload Device Photos (Optional)</span>
                        </label>
                        <p class="text-[11px] text-[var(--muted-foreground)] mt-0.5">
                            Attach up to 5 photos showing hardware symptoms, cracks, liquid indicators, or error screens (Max 5MB each)
                        </p>
                    </div>
                    <template x-if="files.length > 0">
                        <div class="flex items-center gap-2">
                            <span class="rounded bg-emerald-100 px-2.5 py-0.5 text-[10px] font-semibold text-emerald-800" x-text="files.length + ' / 5 selected'"></span>
                            <button type="button" @click="clearAll()" class="text-[11px] font-bold text-rose-700 hover:underline">Clear all</button>
                        </div>
                    </template>
                </div>

                <input
                    x-ref="photoPickerInput"
                    type="file"
                    multiple
                    accept="image/jpeg,image/jpg,image/png,image/webp"
                    class="hidden"
                    @change="handlePickerSelect($event)"
                >
                <input
                    x-ref="photosInput"
                    type="file"
                    name="photos[]"
                    multiple
                    accept="image/jpeg,image/jpg,image/png,image/webp"
                    class="hidden"
                >

                <!-- Interactive Dashed Dropzone Card -->
                <div
                    @dragover.prevent="dragging = true"
                    @dragleave.prevent="dragging = false"
                    @drop.prevent="dragging = false; addFiles($event.dataTransfer.files)"
                    :class="dragging ? 'border-[var(--accent-dark)] bg-[var(--mint-200)] scale-[1.005]' : (files.length > 0 ? 'border-emerald-600/60 bg-[var(--card)]' : 'border-[var(--border)] bg-[var(--mint-100)]/60 hover:border-[var(--accent-dark)] hover:bg-[var(--card)]')"
                    class="rounded-lg border-2 border-dashed p-4 transition-all duration-200 shadow-sm space-y-3.5"
                >
                    <div
                        @click="$refs.photoPickerInput.click()"
                        class="group flex cursor-pointer flex-col items-center justify-center py-3 text-center"
                    >
                        <div class="mb-2 flex h-11 w-11 items-center justify-center rounded-lg border border-[#c8dac2] bg-white text-[#163625] shadow-sm transition-all duration-200 group-hover:scale-105 group-hover:bg-[#163625] group-hover:text-[#E4FCD5]">
                            <i class="fa-solid fa-cloud-arrow-up text-base"></i>
                        </div>
                        <p class="text-xs font-semibold text-[var(--foreground)]">
                            Click to choose device photos <span class="font-normal text-[var(--muted-foreground)]">or drag &amp; drop here</span>
                        </p>
                        <p class="mt-0.5 text-[10px] text-[var(--muted-foreground)]">
                            Supported: JPG, PNG, WebP &bull; Up to 5 photos &bull; Max 5MB per photo
                        </p>
                    </div>

                    <!-- Live Image Thumbnail Preview Grid -->
                    <template x-if="files.length > 0">
                        <div class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-5 gap-3 pt-2 border-t border-[#e2ece0]">
                            <template x-for="(item, idx) in files" :key="item.id">
                                <div class="group relative overflow-hidden rounded-xl border border-[#c8dac2] bg-[#f8fbf6] p-1.5 shadow-sm">
                                    <!-- Top-right ✕ Remove Button -->
                                    <button
                                        type="button"
                                        @click.stop="removePhoto(idx)"
                                        title="Remove photo"
                                        class="absolute right-2 top-2 z-10 inline-flex h-6 w-6 items-center justify-center rounded-full bg-rose-600 text-[11px] font-bold text-white shadow transition hover:scale-105 hover:bg-rose-700"
                                    >
                                        ✕
                                    </button>
                                    <div class="h-24 w-full overflow-hidden rounded-lg bg-white flex items-center justify-center">
                                        <img :src="item.url" :alt="item.name" class="h-full w-full object-cover">
                                    </div>
                                    <div class="mt-1.5 flex items-center justify-between gap-1 px-0.5">
                                        <span class="shrink-0 rounded bg-[#eef5ea] border border-[#c8dac2] px-1.5 py-0.5 text-[9px] font-semibold text-[#163625]" x-text="item.type"></span>
                                        <span class="truncate text-[10px] font-semibold text-[#163625]" x-text="item.name"></span>
                                    </div>
                                    <div class="px-0.5 text-[9px] text-[#5e6d64]" x-text="item.size"></div>
                                </div>
                            </template>
                            <template x-if="files.length < 5">
                                <button
                                    type="button"
                                    @click.stop="$refs.photoPickerInput.click()"
                                    class="min-h-[136px] rounded-xl border-2 border-dashed border-[#c8dac2] bg-[#f8fbf6] hover:bg-[#eef5ea] flex flex-col items-center justify-center gap-1.5 text-[11px] font-semibold text-[#163625] transition"
                                >
                                    <i class="fa-solid fa-plus text-sm text-[var(--accent-dark)]"></i>
                                    <span>Add more</span>
                                </button>
                            </template>
                        </div>
                    </template>
                </div>
            </div>

            <!-- 5. Logistics & OpenStreetMap Pickup Location Picker -->
            <div
                x-data="{
                    addressMode: 'MAP',
                    pinnedLocation: null,
                    pickupAddress: @js(old('pickup_address', auth()->user()->address ?? '')),
                    selectedArea: @js(old('area', auth()->user()->area ?? '')),
                    selectedCity: @js(old('city', 'Dhaka')),
                    applyMapLocation(loc) {
                        if (!loc) return;
                        this.pinnedLocation = loc;
                        this.addressMode = 'MAP';
                        this.pickupAddress = loc.address || '';
                        if (loc.area) this.selectedArea = loc.area;
                        if (loc.city) this.selectedCity = loc.city;
                    },
                    useSavedOrOpenMap() {
                        const stored = window.MeramotLocationPicker ? window.MeramotLocationPicker.parseStoredLocation() : null;
                        if (stored) {
                            this.applyMapLocation(stored);
                            window.MeramotToast?.show('Map location attached to this request.', 'success');
                        } else {
                            this.$dispatch('meramot-open-location-modal');
                        }
                    },
                    init() {
                        setTimeout(() => {
                            const stored = window.MeramotLocationPicker ? window.MeramotLocationPicker.parseStoredLocation() : null;
                            if (stored) {
                                this.applyMapLocation(stored);
                            } else {
                                this.addressMode = 'MANUAL';
                            }
                        }, 60);
                    }
                }"
                @meramot-location-changed.window="applyMapLocation($event.detail)"
                class="space-y-4 rounded-lg border border-[var(--border)] bg-[var(--mint-100)]/60 p-4 md:p-5"
            >
                <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <p class="text-[10px] font-bold uppercase tracking-[0.18em] text-[var(--muted-foreground)]" data-i18n="pickup_logistics_kicker">
                            Pickup location & logistics
                        </p>
                        <h3 class="text-sm font-bold text-[var(--foreground)]" data-i18n="rider_pickup">Where should our rider pick up the device?</h3>
                    </div>
                    <button
                        type="button"
                        @click="$dispatch('meramot-open-location-modal')"
                        class="inline-flex items-center gap-1.5 rounded-md bg-[var(--accent-dark)] px-4 py-2 text-[11px] font-bold text-[var(--accent-foreground)] shadow-sm transition hover:opacity-90"
                    >
                        <i class="fa-solid fa-map-location-dot"></i>
                        <span data-i18n="pin_interactive_map">Pin on Interactive Map</span>
                    </button>
                </div>

                <!-- 3-Mode Selector Cards -->
                <div class="grid grid-cols-1 gap-2 sm:grid-cols-3">
                    <button
                        type="button"
                        @click="useSavedOrOpenMap()"
                        class="rounded-lg border p-3 text-left transition"
                        :class="addressMode === 'MAP' ? 'border-[var(--accent-dark)] bg-[var(--card)] shadow-sm' : 'border-[var(--border)] bg-[var(--mint-100)]/50 hover:border-[var(--accent-dark)]/50'"
                    >
                        <div class="font-bold text-xs text-[var(--foreground)] flex items-center gap-1.5">
                            <i class="fa-solid fa-location-dot text-[var(--accent-dark)]"></i>
                            <span data-i18n="use_map_location">Use map location</span>
                        </div>
                        <div class="mt-0.5 text-[11px] text-[var(--muted-foreground)]">Pinned map coordinates</div>
                    </button>

                    <button
                        type="button"
                        @click="addressMode = 'MANUAL'"
                        class="rounded-lg border p-3 text-left transition"
                        :class="addressMode === 'MANUAL' ? 'border-[var(--accent-dark)] bg-[var(--card)] shadow-sm' : 'border-[var(--border)] bg-[var(--mint-100)]/50 hover:border-[var(--accent-dark)]/50'"
                    >
                        <div class="font-bold text-xs text-[var(--foreground)] flex items-center gap-1.5">
                            <i class="fa-solid fa-keyboard text-[var(--accent-dark)]"></i>
                            <span data-i18n="manual_entry">Manual address</span>
                        </div>
                        <div class="mt-0.5 text-[11px] text-[var(--muted-foreground)]">Type custom pickup street</div>
                    </button>

                    <button
                        type="button"
                        @click="addressMode = 'PROFILE'; pickupAddress = @js(auth()->user()->address ?? ''); selectedArea = @js(auth()->user()->area ?? ''); selectedCity = @js(auth()->user()->city ?? 'Dhaka')"
                        class="rounded-lg border p-3 text-left transition"
                        :class="addressMode === 'PROFILE' ? 'border-[var(--accent-dark)] bg-[var(--card)] shadow-sm' : 'border-[var(--border)] bg-[var(--mint-100)]/50 hover:border-[var(--accent-dark)]/50'"
                    >
                        <div class="font-bold text-xs text-[var(--foreground)] flex items-center gap-1.5">
                            <i class="fa-solid fa-user-check text-[var(--accent-dark)]"></i>
                            <span data-i18n="saved_profile">Profile address</span>
                        </div>
                        <div class="mt-0.5 text-[11px] text-[var(--muted-foreground)]">
                            {{ !empty(auth()->user()?->address) ? Str::limit(auth()->user()->address, 26) : 'Saved account delivery address' }}
                        </div>
                    </button>
                </div>

                <!-- Selected from Map Preview Banner -->
                <template x-if="pinnedLocation">
                    <div class="rounded-lg border border-[var(--border)] bg-[var(--card)] p-3.5 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                        <div>
                            <p class="text-[10px] font-bold uppercase tracking-[0.18em] text-[var(--muted-foreground)]">
                                Selected Map Location
                            </p>
                            <p class="mt-1 text-xs font-bold text-[var(--foreground)]" x-text="pinnedLocation.address"></p>
                            <p class="mt-0.5 text-[11px] text-[var(--muted-foreground)]">
                                <span x-text="[pinnedLocation.area, pinnedLocation.city].filter(Boolean).join(', ')"></span>
                                <template x-if="typeof pinnedLocation.lat === 'number' && typeof pinnedLocation.lng === 'number'">
                                    <span class="ml-1 font-mono text-[10px]" x-text="'(' + pinnedLocation.lat.toFixed(4) + ', ' + pinnedLocation.lng.toFixed(4) + ')'"></span>
                                </template>
                            </p>
                        </div>
                        <button
                            type="button"
                            @click="$dispatch('meramot-open-location-modal')"
                            class="shrink-0 rounded-md border border-[var(--border)] bg-[var(--mint-100)] px-3 py-1.5 text-[11px] font-bold text-[var(--accent-dark)] hover:bg-[var(--mint-200)] transition"
                        >
                            Change Pin
                        </button>
                    </div>
                </template>

                @php
                    $shopCourierOk = !isset($selectedShop) || !$selectedShop || $selectedShop->supportsCourierPickup();
                    $shopWalkInOk = !isset($selectedShop) || !$selectedShop || $selectedShop->supportsInShopRepair();
                    $defaultPickupMethod = old('pickup_method', $shopCourierOk ? 'COURIER' : ($shopWalkInOk ? 'IN_SHOP' : 'COURIER'));
                    $defaultReturnMethod = old('return_method', $shopCourierOk ? 'COURIER' : ($shopWalkInOk ? 'IN_SHOP' : 'COURIER'));
                    $hasLockedShop = isset($selectedShop) && $selectedShop;
                @endphp
                <div class="space-y-4" x-data="{
                    pickupMethod: @js($defaultPickupMethod),
                    returnMethod: @js($defaultReturnMethod),
                    onSiteMode: @js(old('preferred_service_type') === 'technician_home_visit'),
                    get needsCourier() {
                        return !this.onSiteMode && (this.pickupMethod === 'COURIER' || this.returnMethod === 'COURIER');
                    },
                    get computedServiceType() {
                        if (this.onSiteMode) return 'technician_home_visit';
                        return (this.pickupMethod === 'COURIER' || this.returnMethod === 'COURIER') ? 'pickup_dropoff' : 'walk_in';
                    },
                    get addressFieldLabel() {
                        if (this.onSiteMode) return 'Visit Address *';
                        if (this.pickupMethod === 'COURIER' && this.returnMethod === 'COURIER') return 'Pickup & Delivery Address *';
                        if (this.pickupMethod === 'COURIER') return 'Pickup Address *';
                        return 'Delivery Address *';
                    }
                }">
                    <input type="hidden" name="preferred_service_type" :value="computedServiceType">
                    <input type="hidden" name="on_site_visit" :value="onSiteMode ? 1 : 0">

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label class="block font-bold text-[var(--foreground)] mb-1.5">Device Drop-Off *</label>
                            <div class="grid grid-cols-2 gap-2">
                                <label class="rounded-lg border-2 p-2.5 text-xs transition flex items-center justify-between gap-2 {{ !$shopWalkInOk ? 'opacity-50 cursor-not-allowed' : 'cursor-pointer' }}"
                                       :class="onSiteMode ? 'opacity-45 cursor-not-allowed border-[var(--border)] bg-[var(--mint-100)]/30' : (pickupMethod === 'IN_SHOP' ? 'border-[var(--accent-dark)] bg-[var(--card)] font-bold' : 'border-[var(--border)] bg-[var(--mint-100)]/40')">
                                    <span class="flex items-center gap-1.5 min-w-0">
                                        <input type="radio" name="pickup_method" value="IN_SHOP" x-model="pickupMethod" @change="onSiteMode = false" :disabled="onSiteMode || {{ !$shopWalkInOk ? 'true' : 'false' }}" class="accent-[#244229]">
                                        <span class="truncate">Drop off at shop</span>
                                    </span>
                                    <span class="text-emerald-700 font-bold shrink-0">৳0</span>
                                </label>
                                <label class="rounded-lg border-2 p-2.5 text-xs transition flex items-center justify-between gap-2 {{ !$shopCourierOk ? 'opacity-50 cursor-not-allowed' : 'cursor-pointer' }}"
                                       :class="onSiteMode ? 'opacity-45 cursor-not-allowed border-[var(--border)] bg-[var(--mint-100)]/30' : (pickupMethod === 'COURIER' ? 'border-[var(--accent-dark)] bg-[var(--card)] font-bold' : 'border-[var(--border)] bg-[var(--mint-100)]/40')">
                                    <span class="flex items-center gap-1.5 min-w-0">
                                        <input type="radio" name="pickup_method" value="COURIER" x-model="pickupMethod" @change="onSiteMode = false" :disabled="onSiteMode || {{ !$shopCourierOk ? 'true' : 'false' }}" class="accent-[#244229]">
                                        <span class="truncate">Courier pickup</span>
                                    </span>
                                    <span class="text-[var(--accent-dark)] font-bold shrink-0">+৳40</span>
                                </label>
                            </div>
                        </div>

                        <div>
                            <label class="block font-bold text-[var(--foreground)] mb-1.5">Device Return *</label>
                            <div class="grid grid-cols-2 gap-2">
                                <label class="rounded-lg border-2 p-2.5 text-xs transition flex items-center justify-between gap-2 {{ !$shopWalkInOk ? 'opacity-50 cursor-not-allowed' : 'cursor-pointer' }}"
                                       :class="onSiteMode ? 'opacity-45 cursor-not-allowed border-[var(--border)] bg-[var(--mint-100)]/30' : (returnMethod === 'IN_SHOP' ? 'border-[var(--accent-dark)] bg-[var(--card)] font-bold' : 'border-[var(--border)] bg-[var(--mint-100)]/40')">
                                    <span class="flex items-center gap-1.5 min-w-0">
                                        <input type="radio" name="return_method" value="IN_SHOP" x-model="returnMethod" @change="onSiteMode = false" :disabled="onSiteMode || {{ !$shopWalkInOk ? 'true' : 'false' }}" class="accent-[#244229]">
                                        <span class="truncate">Pick up at shop</span>
                                    </span>
                                    <span class="text-emerald-700 font-bold shrink-0">৳0</span>
                                </label>
                                <label class="rounded-lg border-2 p-2.5 text-xs transition flex items-center justify-between gap-2 {{ !$shopCourierOk ? 'opacity-50 cursor-not-allowed' : 'cursor-pointer' }}"
                                       :class="onSiteMode ? 'opacity-45 cursor-not-allowed border-[var(--border)] bg-[var(--mint-100)]/30' : (returnMethod === 'COURIER' ? 'border-[var(--accent-dark)] bg-[var(--card)] font-bold' : 'border-[var(--border)] bg-[var(--mint-100)]/40')">
                                    <span class="flex items-center gap-1.5 min-w-0">
                                        <input type="radio" name="return_method" value="COURIER" x-model="returnMethod" @change="onSiteMode = false" :disabled="onSiteMode || {{ !$shopCourierOk ? 'true' : 'false' }}" class="accent-[#244229]">
                                        <span class="truncate">Courier delivery</span>
                                    </span>
                                    <span class="text-[var(--accent-dark)] font-bold shrink-0">+৳40</span>
                                </label>
                            </div>
                        </div>
                    </div>

                    @if(!$hasLockedShop)
                        <div class="space-y-2">
                            <div class="flex items-center gap-2">
                                <label class="inline-flex items-center gap-2 text-xs font-medium text-[var(--foreground)] cursor-pointer">
                                    <input type="checkbox" x-model="onSiteMode" class="rounded border-[var(--border)] accent-[#244229]">
                                    <span>Request technician on-site visit instead</span>
                                </label>
                            </div>
                            <div x-show="onSiteMode" x-cloak class="rounded-lg border border-emerald-300 bg-emerald-50 dark:bg-emerald-950/35 dark:border-emerald-700/60 px-3 py-2 text-xs font-semibold text-emerald-900 dark:text-emerald-100 flex items-center gap-2">
                                <i class="fa-solid fa-house-laptop text-emerald-700 dark:text-emerald-400"></i>
                                <span>৳0 Courier Fee (On-Site Technician Visit)</span>
                            </div>
                        </div>
                    @endif

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label class="block font-bold text-[var(--foreground)] mb-1" data-i18n="area_pickup">Area / Neighborhood *</label>
                            <input
                                type="text"
                                name="area"
                                autocomplete="address-level3"
                                list="meramot-bangladesh-areas"
                                x-model="selectedArea"
                                placeholder="Enter neighborhood or area (e.g. Hatirpool, Agrabad, Zindabazar)"
                                class="w-full rounded-lg border-2 border-[var(--border)] bg-[var(--mint-300)] focus:bg-[var(--mint-100)] text-xs p-3 font-medium outline-none"
                                required
                            >
                            <input type="hidden" name="city" :value="selectedCity">
                            <datalist id="meramot-bangladesh-areas">
                                @foreach([
                                    'Banani', 'Gulshan', 'Dhanmondi', 'Hatirpool', 'Mirpur', 'Uttara', 'Bashundhara',
                                    'Mohammadpur', 'Farmgate', 'Tejgaon', 'Mohakhali', 'Badda', 'Rampura', 'New Market', 'Wari',
                                    'Agrabad, Chattogram', 'GEC Circle, Chattogram', 'Zindabazar, Sylhet', 'Joydebpur, Gazipur',
                                    'Shaheb Bazar, Rajshahi', 'Shib Bari, Khulna', 'Satmatha, Bogura', 'Ganginarpar, Mymensingh'
                                ] as $a)
                                    <option value="{{ $a }}"></option>
                                @endforeach
                            </datalist>
                        </div>
                        <div x-show="needsCourier || onSiteMode" x-cloak>
                            <label class="block font-bold text-[var(--foreground)] mb-1" x-text="addressFieldLabel">Pickup &amp; Delivery Address *</label>
                            <input type="text" name="pickup_address" autocomplete="street-address" x-model="pickupAddress" :required="needsCourier || onSiteMode" placeholder="House #, Road #, Block/Sector, Landmarks" class="w-full rounded-lg border-2 border-[var(--border)] bg-[var(--mint-300)] focus:bg-[var(--mint-100)] text-xs p-3 outline-none">
                        </div>
                    </div>

                    <!-- 6. Contact Phone & Expected Budget -->
                    @if($errors->has('contact_phone'))
                        <div class="rounded-lg border border-rose-300 bg-rose-50 px-3.5 py-2.5 text-xs font-semibold text-rose-700">
                            {{ $errors->first('contact_phone') }}
                        </div>
                    @endif

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <div class="flex items-center justify-between mb-1">
                                <label class="block font-bold text-[var(--foreground)]" data-i18n="contact_phone">Contact Phone *</label>
                                @auth
                                    @if(empty(auth()->user()->phone))
                                        <a href="/profile?edit=1" class="text-[10px] font-bold text-[var(--accent-dark)] hover:underline">Save in Profile</a>
                                    @endif
                                @endauth
                            </div>
                            <input
                                type="tel"
                                name="contact_phone"
                                autocomplete="tel"
                                inputmode="tel"
                                maxlength="14"
                                value="{{ old('contact_phone', auth()->user()->phone ?? '') }}"
                                placeholder="01XXXXXXXXX"
                                @auth required @endauth
                                class="w-full rounded-lg border-2 border-[var(--border)] bg-[var(--mint-300)] focus:bg-[var(--mint-100)] text-xs p-3 outline-none"
                            >
                        </div>
                        <div>
                            <label class="block font-bold text-[var(--foreground)] mb-1" data-i18n="estimated_budget">Estimated Budget (৳)</label>
                            <input type="number" min="0" max="1000000" step="1" data-numeric-mode="integer" onwheel="this.blur()" name="estimated_budget" value="{{ old('estimated_budget') }}" placeholder="e.g. 2500" class="w-full rounded-lg border-2 border-[var(--border)] bg-[var(--mint-300)] focus:bg-[var(--mint-100)] text-xs p-3 outline-none">
                        </div>
                    </div>
                </div>
            </div>

            <!-- Submit Button -->
            <div class="pt-4 border-t border-[var(--border)] flex flex-col-reverse sm:flex-row sm:items-center justify-between gap-3">
                <a href="/shops" class="w-full sm:w-auto text-center text-xs font-semibold text-[var(--muted-foreground)] hover:underline py-2" data-i18n="cancel_return">
                    Cancel & Return
                </a>
                <button type="submit" class="w-full sm:w-auto text-center rounded-md bg-[var(--accent-dark)] px-8 py-3 text-xs font-bold text-white shadow-lg hover:opacity-90 transition" data-i18n="publish_request_btn">
                    Publish Request to Bidding Marketplace &rarr;
                </button>
            </div>

        </form>

    </div>
</div>
@endsection
