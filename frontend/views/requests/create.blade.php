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
            <span class="dev-only-badge text-[10px] font-semibold uppercase px-2.5 py-1 rounded bg-[var(--mint-100)] text-[var(--accent-dark)] border border-[var(--border)] inline-block mb-2">
                Feature R7 • Shanid Sajjatuz Islam [23201465]
            </span>
            <h1 class="text-xl sm:text-2xl font-bold tracking-tight text-[var(--foreground)]" data-i18n="post_device_request_heading">
                Post an Electronic Device Repair Request
            </h1>
            <p class="text-xs text-[var(--muted-foreground)] mt-1" data-i18n="post_device_request_sub">
                Submit your device issue to receive repair quotes from verified workshops.
            </p>
        </div>

        <!-- AI Assistant Banner Hook -->
        <div class="mb-6 rounded-lg bg-[var(--mint-100)] border border-[var(--border)] p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3.5">
            <div class="flex items-start sm:items-center gap-3 min-w-0">
                <div class="h-10 w-10 rounded-lg bg-[var(--card)] border border-[var(--border)] flex items-center justify-center text-amber-600 font-bold text-lg shrink-0">
                    <i class="fa-solid fa-wand-magic-sparkles"></i>
                </div>
                <div class="min-w-0">
                    <h4 class="font-semibold text-xs text-[var(--foreground)]" data-i18n="unsure_device">Unsure what is wrong with your device?</h4>
                    <p class="text-[11px] text-[var(--muted-foreground)]" data-i18n="unsure_device_sub">Get a quick fault estimate from the AI assistant.</p>
                </div>
            </div>
            <a href="/ai-consultant/chat" class="w-full sm:w-auto text-center rounded-md bg-[var(--accent-dark)] text-white text-[11px] font-semibold px-4 py-2 hover:opacity-90 transition shrink-0" data-i18n="open_ai_consultant">
                Open AI Consultant
            </a>
        </div>

        @if($errors->any())
            <div class="mb-6 rounded-lg border border-rose-300 bg-rose-50 px-4 py-3 text-xs text-rose-800 space-y-1 shadow-sm">
                @foreach($errors->all() as $err)
                    <div class="font-semibold"><i class="fa-solid fa-circle-exclamation mr-1.5"></i>{{ $err }}</div>
                @endforeach
            </div>
        @endif

        <form method="POST" action="/requests" enctype="multipart/form-data" class="space-y-5 text-xs">
            @csrf

            <!-- Pre-selected Shop alert if came from shop profile -->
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
                    @if(!empty($selectedShop))
                        <a href="{{ route('shops.show', $selectedShop->slug) }}" class="font-bold text-emerald-800 hover:underline shrink-0">View Shop</a>
                    @endif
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
            @endphp

            <!-- AI-Assisted Device & Symptom Intake (Gemini 4 Hydrogen) -->
            <div
                class="space-y-5"
                x-data="{
                    deviceTypes: @js($initialDeviceTypes),
                    issueCategories: @js($initialIssueCategories),
                    deviceType: @js(old('device_type', 'Laptop')),
                    brand: @js(old('brand', '')),
                    modelName: @js(old('model_name', '')),
                    year: @js(old('year', '')),
                    specs: @js(old('specs', '')),
                    issueCategory: @js(old('issue_category', 'Screen or display')),
                    issueDescription: @js(old('issue_description', '')),
                    aiAutoClassify: false,
                    checkingModel: false,
                    classifyingIssue: false,
                    deeperSearch: false,
                    isAppliance: false,
                    isRubbish: false,
                    activeField: null,
                    modelSuggestions: [],
                    suggestTimer: null,
                    classifyTimer: null,
                    suggestAbort: null,
                    skipNextSuggest: false,
                    suggestCache: {},
                    lastSuggestKey: '',
                    lastClassifiedText: '',
                    suggestSource: '',

                    onDeviceFieldInput(field) {
                        this.activeField = field;
                        this.deeperSearch = false;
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
                            this.suggestSource = '';
                            return;
                        }
                        const cacheKey = b.toLowerCase() + '|' + m.toLowerCase();
                        if (cacheKey === this.lastSuggestKey && !this.deeperSearch) {
                            return;
                        }
                        if (this.suggestCache[cacheKey] && !this.deeperSearch) {
                            const cached = this.suggestCache[cacheKey];
                            this.isAppliance = !!cached.isAppliance;
                            this.isRubbish = !!cached.isRubbish;
                            this.modelSuggestions = Array.isArray(cached.suggestions) ? cached.suggestions : [];
                            this.suggestSource = 'Instant Cache';
                            this.lastSuggestKey = cacheKey;
                            return;
                        }
                        this.suggestTimer = setTimeout(() => this.fetchModelSuggestions(), 650);
                    },

                    async fetchModelSuggestions(forceTrigger = false) {
                        const b = (this.brand || '').trim();
                        const m = (this.modelName || '').trim();
                        if ((b + ' ' + m).trim().length < 3) return;

                        const cacheKey = b.toLowerCase() + '|' + m.toLowerCase();
                        if (!forceTrigger && !this.deeperSearch && this.suggestCache[cacheKey]) {
                            const cached = this.suggestCache[cacheKey];
                            this.isAppliance = !!cached.isAppliance;
                            this.isRubbish = !!cached.isRubbish;
                            this.modelSuggestions = Array.isArray(cached.suggestions) ? cached.suggestions : [];
                            this.suggestSource = 'Instant Cache';
                            this.lastSuggestKey = cacheKey;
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
                                body: JSON.stringify({ brand: b, model: m, deeperSearch: this.deeperSearch })
                            });
                            const data = await res.json().catch(() => ({}));
                            if (res.status === 429 || data.quota_exceeded) {
                                window.dispatchEvent(new CustomEvent('meramot-ai-quota-error', {
                                    detail: { force: false, feature: 'AI Device Model Match', message: data.quota_message }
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
                                this.suggestSource = (data.cached || data.provider === 'zero-token-guard') ? 'Instant Cache' : 'Gemini AI';

                                if (this.isAppliance || this.isRubbish) {
                                    this.modelSuggestions = [];
                                    return;
                                }
                                if (list.length === 1 && !this.deeperSearch &&
                                    (list[0].brand || '').toLowerCase() === b.toLowerCase() &&
                                    (list[0].model || '').toLowerCase() === m.toLowerCase()) {
                                    this.modelSuggestions = [];
                                } else {
                                    this.modelSuggestions = list;
                                }
                            } else {
                                this.modelSuggestions = [];
                                this.suggestSource = '';
                            }
                        } catch (err) {
                            if (err && err.name === 'AbortError') return;
                            this.modelSuggestions = [];
                        } finally {
                            this.checkingModel = false;
                        }
                    },

                    pickSuggestion(sug) {
                        this.skipNextSuggest = true;
                        this.brand = sug.brand || this.brand;
                        this.modelName = sug.model || this.modelName;

                        // Extract distinguishing release year & specs neatly if fields are blank
                        if (!this.year && sug.model) {
                            const ym = String(sug.model).match(/\((19\d\d|20\d\d)\)/);
                            if (ym) this.year = ym[1];
                        }
                        if (!this.specs && sug.specs) {
                            this.specs = String(sug.specs);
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
                    },

                    searchDeeper() {
                        this.deeperSearch = true;
                        this.fetchModelSuggestions();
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
                                    detail: { force: false, feature: 'AI Issue Classifier', message: data.quota_message }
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
                                @input="onDeviceFieldInput('brand')"
                                @keydown.escape="modelSuggestions = []"
                                placeholder="e.g. Apple, Dell, Lenovo, Asus, Samsung, HP..."
                                class="w-full rounded-lg border-2 border-[var(--border)] bg-[var(--mint-300)] focus:bg-[var(--mint-100)] text-xs p-3 outline-none"
                                required
                            >
                            <span x-show="checkingModel && activeField === 'brand'" x-cloak class="absolute right-3 top-1/2 -translate-y-1/2 text-[10px] font-bold text-[var(--accent-dark)] animate-pulse">
                                checking...
                            </span>
                        </div>
                    </div>
                </div>

                <!-- 2. Model & Distinguishing Hardware Specs (From commit 695ec21 / 5d858e6) -->
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div class="sm:col-span-1">
                        <div class="flex items-center justify-between gap-2 mb-1">
                            <label class="block font-bold text-[var(--foreground)]" data-i18n="model_name">Model Name / Number *</label>
                            <button
                                type="button"
                                @click="deeperSearch = false; fetchModelSuggestions(true)"
                                :disabled="checkingModel || ((brand + ' ' + modelName).trim().length < 3)"
                                class="text-[10px] font-bold text-[var(--accent-dark)] hover:underline disabled:opacity-40"
                            >
                                Match with AI
                            </button>
                        </div>
                        <div class="relative">
                            <input
                                type="text"
                                name="model_name"
                                x-model="modelName"
                                @input="onDeviceFieldInput('model')"
                                @keydown.escape="modelSuggestions = []"
                                placeholder="e.g. MacBook Pro, ThinkPad T14, Galaxy S23"
                                class="w-full rounded-lg border-2 border-[var(--border)] bg-[var(--mint-300)] focus:bg-[var(--mint-100)] text-xs p-3 outline-none"
                                required
                            >
                            <span x-show="checkingModel && activeField === 'model'" x-cloak class="absolute right-3 top-1/2 -translate-y-1/2 text-[10px] font-bold text-[var(--accent-dark)] animate-pulse">
                                checking...
                            </span>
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

                <!-- Live AI Assistant Match Card (Ported from CSE 471 DeviceAiMatch.tsx) -->
                <div x-show="isAppliance" x-cloak class="rounded-xl border border-rose-300 bg-rose-50 p-3.5 text-xs font-semibold text-rose-800 flex items-center gap-2.5">
                    <span>⚠️</span>
                    <span>Sorry, we do not repair large home appliances like fridges or ovens.</span>
                </div>

                <div x-show="isRubbish && !isAppliance" x-cloak class="rounded-xl border border-amber-300 bg-amber-50 p-3.5 text-xs font-semibold text-amber-900 flex items-center gap-2.5">
                    <span>🤔</span>
                    <span>We couldn't recognize this device. Please enter a valid electronic device brand and model.</span>
                </div>

                <div x-show="modelSuggestions.length > 0 && !isAppliance && !isRubbish" x-cloak class="rounded-xl border border-[var(--border)] bg-[var(--card)] overflow-hidden shadow-sm">
                    <div class="bg-[var(--mint-100)] px-4 py-2 border-b border-[var(--border)] flex items-center justify-between gap-2">
                        <span class="flex items-center gap-1.5 text-[11px] font-bold text-[var(--accent-dark)]">
                            <i class="fa-solid fa-wand-magic-sparkles text-amber-600"></i>
                            <span>AI Assistant Match</span>
                            <span x-show="suggestSource" x-cloak x-text="suggestSource" class="rounded-full bg-[var(--card)] border border-[var(--border)] px-2 py-0.5 text-[10px] font-bold text-[var(--accent-dark)]"></span>
                        </span>
                        <span class="text-[10px] text-[var(--muted-foreground)] font-semibold">Click a match to auto-fill specs</span>
                    </div>
                    <div class="p-3.5 space-y-2.5">
                        <p class="text-xs font-bold text-[var(--foreground)]">Did you mean one of these devices?</p>
                        <div class="grid gap-2 sm:grid-cols-2">
                            <template x-for="(sug, idx) in modelSuggestions" :key="idx">
                                <button
                                    type="button"
                                    @click="pickSuggestion(sug)"
                                    class="flex flex-col items-start rounded-lg border border-[var(--border)] bg-[var(--mint-100)]/60 hover:bg-[var(--mint-200)] hover:border-[var(--accent-dark)] px-3.5 py-2.5 text-left transition"
                                >
                                    <span class="text-xs font-bold text-[var(--foreground)]" x-text="(sug.brand || '') + ' ' + (sug.model || '')"></span>
                                    <span x-show="sug.specs" class="mt-0.5 text-[11px] text-[var(--muted-foreground)]" x-text="sug.specs"></span>
                                </button>
                            </template>
                        </div>
                        <div class="text-center pt-1">
                            <button
                                type="button"
                                @click="searchDeeper()"
                                class="inline-flex items-center gap-1.5 rounded-full border border-[var(--border)] bg-[var(--card)] hover:bg-[var(--mint-100)] px-3.5 py-1.5 text-[11px] font-semibold text-[var(--muted-foreground)] hover:text-[var(--foreground)] transition"
                            >
                                <span x-text="deeperSearch ? 'Still not right? Search again' : 'None of these? Search deeper'"></span>
                            </button>
                        </div>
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
                            <span x-show="classifyingIssue" x-cloak class="absolute right-8 top-1/2 -translate-y-1/2 text-[10px] font-bold text-[var(--accent-dark)] animate-pulse">
                                AI selecting...
                            </span>
                        </div>
                    </div>
                    <div>
                        <label class="block font-bold text-[var(--foreground)] mb-1" data-i18n="issue_headline">Issue Headline *</label>
                        <input type="text" name="issue_title" value="{{ old('issue_title', $prefilledIssue ?? request('issue', '')) }}" placeholder="e.g. Broken display glass, does not turn on" class="w-full rounded-lg border-2 border-[var(--border)] bg-[var(--mint-300)] focus:bg-[var(--mint-100)] text-xs p-3 outline-none" required>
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
                    formatSize(bytes) {
                        const kb = bytes / 1024;
                        return kb >= 1024 ? (kb / 1024).toFixed(2) + ' MB' : Math.round(kb) + ' KB';
                    },
                    syncInputFiles() {
                        const dt = new DataTransfer();
                        this.files.forEach(item => dt.items.add(item.raw));
                        this.$refs.photosInput.files = dt.files;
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
                    x-ref="photosInput"
                    type="file"
                    name="photos[]"
                    multiple
                    accept="image/jpeg,image/jpg,image/png,image/webp"
                    class="hidden"
                    @change="addFiles($event.target.files)"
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
                        @click="$refs.photosInput.click()"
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
                    selectedArea: @js(old('area', auth()->user()->area ?? 'Banani')),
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
                        @click="addressMode = 'PROFILE'; pickupAddress = @js(auth()->user()->address ?? ''); selectedArea = @js(auth()->user()->area ?? 'Banani'); selectedCity = @js(auth()->user()->city ?? 'Dhaka')"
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
                    $defaultReqServiceType = old('preferred_service_type', ($shopCourierOk ? 'pickup_dropoff' : ($shopWalkInOk ? 'walk_in' : 'pickup_dropoff')));
                @endphp
                <div class="space-y-4" x-data="{ serviceType: @js($defaultReqServiceType) }">
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label class="block font-bold text-[var(--foreground)] mb-1" data-i18n="logistics_mode">How will you submit your device? *</label>
                            <select name="preferred_service_type" x-model="serviceType" class="w-full rounded-lg border-2 border-[var(--border)] bg-[var(--mint-300)] focus:bg-[var(--mint-100)] text-xs p-3 font-medium outline-none" required>
                                @if($shopCourierOk)
                                    <option value="pickup_dropoff" data-i18n="opt_pickup_dropoff">Courier Pickup &amp; Return (Rider collects &amp; delivers back)</option>
                                @endif
                                @if($shopWalkInOk)
                                    <option value="walk_in" data-i18n="opt_walk_in">In-Shop Walk-In (Drop off in person &amp; pay on Meramot, ৳0 delivery)</option>
                                @endif
                                @if(!isset($selectedShop) || !$selectedShop)
                                    <option value="technician_home_visit" data-i18n="opt_home_visit">Technician On-Site Diagnostic</option>
                                @endif
                            </select>
                            <p class="mt-1 text-[11px] text-[var(--muted-foreground)]" x-text="serviceType === 'walk_in' ? 'No courier needed — visit the workshop directly and settle payment on Meramot.' : 'A verified rider picks up your device and returns it after completion.'"></p>
                        </div>
                        <div>
                            <label class="block font-bold text-[var(--foreground)] mb-1" data-i18n="area_pickup">Area / Neighborhood *</label>
                            <input
                                type="text"
                                name="area"
                                autocomplete="address-level3"
                                list="meramot-bangladesh-areas"
                                x-model="selectedArea"
                                placeholder="Banani, Hatirpool, Agrabad, Zindabazar..."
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
                    </div>

                    <!-- 6. Contact Phone, Pickup Address & Expected Budget -->
                    @if($errors->has('contact_phone'))
                        <div class="rounded-lg border border-rose-300 bg-rose-50 px-3.5 py-2.5 text-xs font-semibold text-rose-700">
                            {{ $errors->first('contact_phone') }}
                        </div>
                    @endif

                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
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
                        <div x-show="serviceType !== 'walk_in'" x-cloak>
                            <label class="block font-bold text-[var(--foreground)] mb-1" data-i18n="pickup_address">Full Pickup / Delivery Address</label>
                            <input type="text" name="pickup_address" autocomplete="street-address" x-model="pickupAddress" placeholder="House #, Road #, Block/Sector, Landmarks" class="w-full rounded-lg border-2 border-[var(--border)] bg-[var(--mint-300)] focus:bg-[var(--mint-100)] text-xs p-3 outline-none">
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
