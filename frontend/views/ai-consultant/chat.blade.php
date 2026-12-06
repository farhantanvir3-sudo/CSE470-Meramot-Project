@extends('layouts.app')

@section('title', 'Mistri AI | Meramot')

@section('content')
@php
    $chatInitialAiStatus = app(\App\Services\GeminiHydrogenService::class)->getAiStatus();
@endphp
<script>
    window.__MISTRI_AI_CHAT_STATUS__ = @json($chatInitialAiStatus);
</script>
<div
    class="mx-auto max-w-6xl px-3.5 py-5 sm:px-4 md:px-6"
    x-data="{
        isLoggedIn: @json(auth()->check()),
        storageKey: 'meramot-ai-chat-sessions',
        activeStorageKey: 'meramot-ai-active-chat-id',
        defaultGreeting: "Describe your device and the issue you're facing — English, Bengali, or Banglish are all supported. I can help identify the likely fault, suggest verified workshops nearby, and draft a repair request when you're ready.",
        sessions: [],
        activeChatId: null,
        userInput: '',
        category: 'Auto',
        categoryManuallySet: false,
        loading: false,
        historyOpen: false,
        historyError: '',
        userLat: null,
        userLng: null,
        locationStatus: 'idle',
        aiOnline: true,
        aiResetAt: null,
        aiEtaText: '',
        aiLocalResetTime: '',
        aiCountdownTimer: null,
        lastBreakIdx: -1,

        init() {
            const st = window.__MISTRI_AI_CHAT_STATUS__ || { online: true };
            if (st.online === false) {
                this.applyOfflineStatus(st.reset_at || null, st.retry_after_seconds || null, st.eta_text || '');
            } else {
                this.aiOnline = true;
            }

            window.addEventListener('meramot-ai-online', () => {
                this.setOnlineStatus();
            });

            this.loadHistory();
            if (!this.isLoggedIn) {
                window.addEventListener('storage', (ev) => {
                    if (ev.key === this.storageKey && ev.newValue) {
                        try {
                            const parsed = JSON.parse(ev.newValue);
                            if (Array.isArray(parsed) && parsed.length > 0) {
                                this.sessions = parsed.map(s => ({
                                    ...s,
                                    messages: this.sanitizeMessages(s.messages)
                                }));
                            }
                        } catch (e) {}
                    }
                });
            }
        },

        sanitizeMessages(msgs) {
            if (!Array.isArray(msgs) || msgs.length === 0) {
                return [{ role: 'assistant', text: this.defaultGreeting }];
            }
            return msgs.map(m => {
                if (
                    m &&
                    m.role === 'assistant' &&
                    typeof m.text === 'string' &&
                    (
                        m.text.includes('powered by Gemini Hydrogen') ||
                        m.text.includes('Tell me your device model and what’s wrong with it') ||
                        m.text.includes("Tell me your device model and what's wrong with it")
                    )
                ) {
                    return { ...m, text: this.defaultGreeting };
                }
                return m;
            });
        },

        formatEta(resetAtIso) {
            if (window.meramotFormatAiEta) {
                return window.meramotFormatAiEta(resetAtIso);
            }
            if (!resetAtIso) return { remainingSeconds: 0, etaText: '', localTime: '' };
            const targetMs = Date.parse(resetAtIso);
            if (!Number.isFinite(targetMs)) return { remainingSeconds: 0, etaText: '', localTime: '' };
            const remaining = Math.max(0, Math.ceil((targetMs - Date.now()) / 1000));
            const localTime = new Date(targetMs).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
            if (remaining <= 0) return { remainingSeconds: 0, etaText: '', localTime };
            let etaText = remaining + 's';
            if (remaining >= 60) {
                const m = Math.floor(remaining / 60);
                const s = remaining % 60;
                if (m < 10 && s > 0) etaText = m + 'm ' + s + 's';
                else if (m < 60) etaText = m + ' min';
                else etaText = Math.floor(m / 60) + 'h ' + (m % 60 > 0 ? (m % 60) + 'm' : '');
            }
            return { remainingSeconds: remaining, etaText: etaText.trim(), localTime };
        },

        setOnlineStatus() {
            this.aiOnline = true;
            this.aiResetAt = null;
            this.aiEtaText = '';
            this.aiLocalResetTime = '';
            if (this.aiCountdownTimer) {
                clearInterval(this.aiCountdownTimer);
                this.aiCountdownTimer = null;
            }
        },

        applyOfflineStatus(resetAt = null, retryAfterSeconds = null, etaFallback = '') {
            this.aiOnline = false;
            if (!resetAt && retryAfterSeconds && Number(retryAfterSeconds) > 0) {
                resetAt = new Date(Date.now() + Number(retryAfterSeconds) * 1000).toISOString();
            }
            this.aiResetAt = resetAt || null;

            if (this.aiCountdownTimer) {
                clearInterval(this.aiCountdownTimer);
                this.aiCountdownTimer = null;
            }

            if (this.aiResetAt) {
                const fmt = this.formatEta(this.aiResetAt);
                this.aiEtaText = fmt.etaText || etaFallback || 'a little while';
                this.aiLocalResetTime = fmt.localTime || '';
                this.aiCountdownTimer = setInterval(async () => {
                    if (!this.aiResetAt) return;
                    const cur = this.formatEta(this.aiResetAt);
                    if (cur.remainingSeconds > 0) {
                        this.aiEtaText = cur.etaText;
                        this.aiLocalResetTime = cur.localTime;
                        return;
                    }
                    clearInterval(this.aiCountdownTimer);
                    this.aiCountdownTimer = null;
                    try {
                        const res = await fetch('/api/ai/status', { headers: { 'Accept': 'application/json' } });
                        const st = await res.json().catch(() => ({ online: true }));
                        if (st.online !== false) {
                            this.setOnlineStatus();
                            window.dispatchEvent(new CustomEvent('meramot-ai-online'));
                        } else {
                            this.applyOfflineStatus(st.reset_at || null, st.retry_after_seconds || null, st.eta_text || '');
                        }
                    } catch (e) {
                        this.setOnlineStatus();
                        window.dispatchEvent(new CustomEvent('meramot-ai-online'));
                    }
                }, 1000);
            } else {
                this.aiEtaText = etaFallback || '';
            }
        },

        pickOfflineBreakMessage() {
            const eta = this.aiEtaText || 'a little while';
            const atTime = this.aiLocalResetTime ? ` (around **${this.aiLocalResetTime}**)` : '';
            const pool = [
                `Mistri AI just stepped out for a quick **cha & singara tea break**! Today's tokens are empty, so Mistri AI will be back online in **${eta}**${atTime}.`,
                `Mistri AI is grabbing a strong **coffee recharge** right now! We'll be back at the workbench in **${eta}**${atTime}.`,
                `Mistri AI is on a well-deserved **lunch break** while our token meter refills. Expect Mistri AI back in **${eta}**${atTime}!`,
                `Whoa, Mistri AI's **soldering iron overheated** and is cooling down! Token capacity restores in **${eta}**${atTime}.`,
                `Mistri AI is taking a quick **screwdriver & multimeter tune-up break**. Full AI diagnostics resume in **${eta}**${atTime}.`,
                `Mistri AI slipped away for a **short power nap & circuit stretch**. Expect Mistri AI back online in **${eta}**${atTime}!`,
                `Refilling thermal paste and brewing fresh **elaichi tea**! Mistri AI will be back online in **${eta}**${atTime}.`,
                `Bench closed briefly for a **tea break** — Mistri AI's token limit is exhausted and will automatically return in **${eta}**${atTime}.`
            ];
            let idx = Math.floor(Math.random() * pool.length);
            if (pool.length > 1 && idx === this.lastBreakIdx) {
                idx = (idx + 1) % pool.length;
            }
            this.lastBreakIdx = idx;
            return pool[idx] + '\n\nNeed repairs right away? You can still post a Repair Request directly to compare bids from verified workshops.';
        },

        detectLocation() {
            if (!navigator.geolocation) {
                this.locationStatus = 'unsupported';
                return;
            }
            this.locationStatus = 'locating';
            navigator.geolocation.getCurrentPosition(
                (pos) => {
                    this.userLat = Number(pos.coords.latitude.toFixed(6));
                    this.userLng = Number(pos.coords.longitude.toFixed(6));
                    this.locationStatus = 'ready';
                },
                () => {
                    this.locationStatus = 'denied';
                },
                { enableHighAccuracy: false, timeout: 6000 }
            );
        },

        inferCategoryFromText(text) {
            const lower = String(text || '').toLowerCase();
            if (/\b(phone|smartphone|mobile|iphone|samsung|galaxy\s*[samz]\d*|pixel|redmi|xiaomi|poco|oneplus|oppo|vivo|realme|nokia|tecno|infinix|motorola|nothing\s*phone)\b|ফোন|মোবাইল|স্মার্টফোন/.test(lower)) {
                return 'Phone';
            }
            if (/\b(laptop|macbook|notebook|thinkpad|ideapad|zenbook|vivobook|xps|inspiron|pavilion|elitebook|probook|victus|omen|rog|tuf|legion|chromebook|desktop|pc|ultrabook)\b|ল্যাপটপ|কম্পিউটার/.test(lower)) {
                return 'Laptop';
            }
            if (/\b(tablet|ipad|galaxy\s*tab|surface\s*pro|kindle)\b|ট্যাবলেট|আইপ্যাড/.test(lower)) {
                return 'Tablet';
            }
            if (/\b(ps5|ps4|playstation|xbox|nintendo|switch\s*oled|steam\s*deck|console|joystick|controller)\b|কনসোল|প্লেস্টেশন/.test(lower)) {
                return 'Console';
            }
            if (/\b(smartwatch|apple\s*watch|galaxy\s*watch|airpods|earbuds|earphone|headphone|headset|speaker|jbl|tws)\b|স্মার্টওয়াচ|ঘড়ি|হেডফোন|ইয়ারবাড/.test(lower)) {
                return 'Smartwatch';
            }
            return null;
        },

        onCategoryManualChange() {
            this.categoryManuallySet = (this.category !== 'Auto');
            if (this.activeChat) {
                this.activeChat.device_category = this.category;
                this.saveGuestStorage();
            }
        },

        createDefaultSession(id = null, title = 'General Support') {
            return {
                id: id || ('draft-chat-' + Date.now()),
                title: title,
                device_category: 'Auto',
                messages: [
                    { role: 'assistant', text: this.defaultGreeting }
                ]
            };
        },

        get activeChat() {
            return this.sessions.find(s => String(s.id) === String(this.activeChatId)) || this.sessions[0] || this.createDefaultSession();
        },

        latestDraft() {
            const msgs = this.activeChat?.messages || [];
            for (let i = msgs.length - 1; i >= 0; i--) {
                if (msgs[i] && msgs[i].repair_draft) {
                    return msgs[i].repair_draft;
                }
            }
            return null;
        },

        buildDraftUrl(draft, shopId = null) {
            const params = new URLSearchParams();
            params.set('from', 'mistri_ai');
            if (draft && typeof draft === 'object') {
                if (draft.device_type) params.set('device_type', draft.device_type);
                if (draft.brand) params.set('brand', draft.brand);
                if (draft.model_name) params.set('model_name', draft.model_name);
                if (draft.year) params.set('year', draft.year);
                if (draft.specs) params.set('specs', draft.specs);
                if (draft.issue_category) params.set('issue_category', draft.issue_category);
                if (draft.issue_title) params.set('issue', draft.issue_title);
                if (draft.issue_description) params.set('issue_description', draft.issue_description);
            } else if (this.category && this.category !== 'Auto') {
                params.set('device_type', this.category);
            }
            if (shopId) {
                params.set('shop_id', String(shopId));
            }
            return '/requests/create?' + params.toString();
        },

        async loadHistory() {
            this.historyError = '';
            if (this.isLoggedIn) {
                try {
                    const res = await fetch('/ai-consultant/sessions', { headers: { 'Accept': 'application/json' } });
                    if (res.ok) {
                        const rows = await res.json();
                        if (Array.isArray(rows) && rows.length > 0) {
                            this.sessions = rows.map(r => {
                                const msgs = this.sanitizeMessages(r.messages);
                                const hasUserTurn = msgs.some(m => m && m.role === 'user');
                                const cat = (!hasUserTurn && r.device_category === 'Laptop') ? 'Auto' : (r.device_category || 'Auto');
                                return {
                                    id: r.id,
                                    title: r.title || 'Repair Chat',
                                    device_category: cat,
                                    messages: msgs
                                };
                            });
                            this.activeChatId = this.sessions[0].id;
                            this.category = this.sessions[0].device_category || 'Auto';
                            this.categoryManuallySet = (this.category !== 'Auto');
                            return;
                        }
                    }
                } catch (e) {
                    this.historyError = 'Could not sync saved chat sessions.';
                }
                const draft = this.createDefaultSession('draft-chat', 'General Support');
                this.sessions = [draft];
                this.activeChatId = draft.id;
                this.category = 'Auto';
                this.categoryManuallySet = false;
                return;
            }

            try {
                const raw = localStorage.getItem(this.storageKey);
                const savedActive = localStorage.getItem(this.activeStorageKey);
                if (raw) {
                    const parsed = JSON.parse(raw);
                    if (Array.isArray(parsed) && parsed.length > 0) {
                        this.sessions = parsed.map(s => {
                            const msgs = this.sanitizeMessages(Array.isArray(s.messages) && s.messages.length > 0 ? s.messages : [{ role: 'assistant', text: this.defaultGreeting }]);
                            const hasUserTurn = msgs.some(m => m && m.role === 'user');
                            const cat = (!hasUserTurn && s.device_category === 'Laptop') ? 'Auto' : (s.device_category || 'Auto');
                            return { ...s, device_category: cat, messages: msgs };
                        });
                        this.activeChatId = savedActive || this.sessions[0].id;
                        const activeSess = this.sessions.find(s => String(s.id) === String(this.activeChatId)) || this.sessions[0];
                        this.category = activeSess?.device_category || 'Auto';
                        this.categoryManuallySet = (this.category !== 'Auto');
                        this.saveGuestStorage();
                        return;
                    }
                }
            } catch (e) {}

            const guest = this.createDefaultSession('guest-chat-1', 'General Support');
            this.sessions = [guest];
            this.activeChatId = guest.id;
            this.category = 'Auto';
            this.categoryManuallySet = false;
            this.saveGuestStorage();
        },

        saveGuestStorage() {
            if (this.isLoggedIn) return;
            try {
                localStorage.setItem(this.storageKey, JSON.stringify(this.sessions));
                localStorage.setItem(this.activeStorageKey, String(this.activeChatId || ''));
            } catch (e) {}
        },

        selectSession(id) {
            this.activeChatId = id;
            const found = this.sessions.find(s => String(s.id) === String(id));
            this.category = (found && found.device_category) ? found.device_category : 'Auto';
            this.categoryManuallySet = (this.category !== 'Auto');
            this.historyOpen = false;
            this.saveGuestStorage();
            this.scrollToBottom();
        },

        createNewChat() {
            const id = this.isLoggedIn ? ('draft-chat-' + Date.now()) : ('guest-chat-' + Date.now());
            this.category = 'Auto';
            this.categoryManuallySet = false;
            const fresh = this.createDefaultSession(id, 'New Chat');
            this.sessions.unshift(fresh);
            this.activeChatId = id;
            this.userInput = '';
            this.historyOpen = false;
            this.saveGuestStorage();
            this.scrollToBottom();
        },

        async deleteSession(id) {
            if (this.isLoggedIn && !String(id).startsWith('draft-chat')) {
                try {
                    const csrf = document.querySelector('meta[name=csrf-token]')?.getAttribute('content') || '';
                    await fetch('/ai-consultant/sessions/' + encodeURIComponent(id), {
                        method: 'DELETE',
                        headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf }
                    });
                } catch (e) {}
            }
            this.sessions = this.sessions.filter(s => String(s.id) !== String(id));
            if (this.sessions.length === 0) {
                const fresh = this.createDefaultSession();
                this.sessions = [fresh];
            }
            if (String(this.activeChatId) === String(id)) {
                this.activeChatId = this.sessions[0].id;
                this.category = this.sessions[0].device_category || 'Auto';
                this.categoryManuallySet = (this.category !== 'Auto');
            }
            this.saveGuestStorage();
        },

        makeTitle(messages, fallback) {
            const firstUser = (messages || []).find(m => m.role === 'user')?.text?.trim();
            if (!firstUser) return fallback || 'New Chat';
            return firstUser.length > 38 ? firstUser.slice(0, 38) + '...' : firstUser;
        },

        formatMessageHtml(text) {
            const esc = String(text || '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;');
            return esc.split('\n').map(line => {
                const trimmed = line.trim();
                const isBullet = trimmed.startsWith('- ');
                const formatted = line.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
                if (isBullet) {
                    return '<div class=\'ml-4 list-item\'>' + formatted.replace(/^\s*-\s*/, '') + '</div>';
                }
                if (trimmed === '') {
                    return '<div class=\'h-2\'></div>';
                }
                return '<div>' + formatted + '</div>';
            }).join('');
        },

        scrollToBottom() {
            this.$nextTick(() => {
                const box = document.getElementById('ai-chat-scroll');
                if (box) box.scrollTop = box.scrollHeight;
            });
        },

        handleKeydown(event) {
            if (event.key === 'Enter' && !event.shiftKey) {
                event.preventDefault();
                this.sendMsg();
            }
        },

        requestDraftNow() {
            if (this.loading) return;
            this.userInput = 'Prepare a repair request draft for this issue and recommend the best nearby workshop.';
            this.sendMsg();
        },

        async sendMsg() {
            const text = this.userInput.trim();
            if (!text || this.loading) return;

            let chat = this.activeChat;
            if (!this.categoryManuallySet || this.category === 'Auto') {
                const priorUserText = (chat.messages || []).filter(m => m && m.role === 'user').map(m => m.text).join(' ');
                const detected = this.inferCategoryFromText(text) || this.inferCategoryFromText(priorUserText);
                if (detected) {
                    this.category = detected;
                    chat.device_category = detected;
                }
            }
            if (!this.aiOnline) {
                chat.messages.push({ role: 'user', text });
                if (chat.title === 'New Chat' || chat.title === 'General Support') {
                    chat.title = this.makeTitle(chat.messages, chat.title);
                }
                chat.device_category = this.category;
                this.userInput = '';
                chat.messages.push({ role: 'assistant', text: this.pickOfflineBreakMessage() });
                this.saveGuestStorage();
                this.scrollToBottom();
                return;
            }
            const csrf = document.querySelector('meta[name=csrf-token]')?.getAttribute('content') || '';

            // Materialize persistent session for authenticated users on first message
            if (this.isLoggedIn && String(chat.id).startsWith('draft-chat')) {
                try {
                    const createRes = await fetch('/ai-consultant/sessions', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrf
                        },
                        body: JSON.stringify({
                            title: text.length > 38 ? text.slice(0, 38) + '...' : text,
                            device_category: this.category
                        })
                    });
                    if (createRes.ok) {
                        const created = await createRes.json();
                        chat.id = created.id;
                        chat.title = created.title;
                        this.activeChatId = created.id;
                    }
                } catch (e) {}
            }

            chat.messages.push({ role: 'user', text });
            if (chat.title === 'New Chat' || chat.title === 'General Support') {
                chat.title = this.makeTitle(chat.messages, chat.title);
            }
            chat.device_category = this.category;

            const historyPayload = chat.messages.slice(-20).map(m => ({ role: m.role, text: m.text }));
            this.userInput = '';
            this.loading = true;
            this.saveGuestStorage();
            this.scrollToBottom();

            try {
                const bodyPayload = {
                    device_category: this.category,
                    user_message: text,
                    history: historyPayload
                };
                if (this.userLat !== null && this.userLng !== null) {
                    bodyPayload.latitude = this.userLat;
                    bodyPayload.longitude = this.userLng;
                }
                if (this.isLoggedIn && Number.isInteger(Number(chat.id))) {
                    bodyPayload.session_id = Number(chat.id);
                }

                const res = await fetch('/api/ai-consultant/message', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrf
                    },
                    body: JSON.stringify(bodyPayload)
                });
                const data = await res.json().catch(() => ({}));
                if (res.status === 429 || data.quota_exceeded) {
                    const quotaMsg = data.quota_message || data.reply || 'Daily AI quota limit reached (HTTP 429) on Google Gemini Free Tier.';
                    this.applyOfflineStatus(data.reset_at || null, data.retry_after_seconds || null, data.eta_text || '');
                    window.dispatchEvent(new CustomEvent('meramot-ai-quota-error', {
                        detail: {
                            force: true,
                            feature: 'Mistri AI',
                            message: quotaMsg,
                            reset_at: data.reset_at || null,
                            retry_after_seconds: data.retry_after_seconds || null,
                            eta_text: data.eta_text || ''
                        }
                    }));
                    chat.messages.push({ role: 'assistant', text: data.reply || this.pickOfflineBreakMessage() });
                } else if (res.ok && data.status === 'success' && data.reply) {
                    if (!this.aiOnline) {
                        this.setOnlineStatus();
                        window.dispatchEvent(new CustomEvent('meramot-ai-online'));
                    }
                    if (data.session_id && String(chat.id).startsWith('draft-chat')) {
                        chat.id = data.session_id;
                        this.activeChatId = data.session_id;
                    }
                    if (data.session_title) {
                        chat.title = data.session_title;
                    }
                    if (!this.categoryManuallySet && data.detected_device_category && data.detected_device_category !== 'Auto') {
                        this.category = data.detected_device_category;
                        chat.device_category = data.detected_device_category;
                    }
                    chat.messages.push({
                        role: 'assistant',
                        text: data.reply,
                        repair_draft: data.repair_draft || null,
                        recommended_shops: Array.isArray(data.recommended_shops) ? data.recommended_shops : []
                    });
                } else {
                    const lower = text.toLowerCase();
                    const catLabel = (this.category && this.category !== 'Auto') ? this.category : (this.inferCategoryFromText(text) || 'device');
                    let hint = `1. **Likely issue:** Symptom profile for your ${catLabel} points to a power, display, or thermal hardware fault.\n2. **What you can try now:**\n- Check for visible physical or port damage and back up important data if the device powers on.\n3. **Recommended next step:** Submit a Repair Request on Meramot to get estimates from verified local workshops.`;
                    if (lower.includes('screen') || lower.includes('display') || lower.includes('touch') || lower.includes('flicker') || lower.includes('venge') || lower.includes('bhenge') || lower.includes('bhanga') || lower.includes('fete') || lower.includes('broken') || lower.includes('crack') || lower.includes('shatter') || text.includes('ভেঙে')) {
                        hint = `1. **Likely issue:** Cracked ${catLabel} display/glass assembly or loose display flex cable from physical impact.\n2. **What you can try now:**\n- Avoid pressing on cracked or flickering edges and back up your data if the screen still responds.\n3. **Recommended next step:** Review your pre-filled draft or post to Open Market Bid to compare display replacement quotes.`;
                    } else if (lower.includes('battery') || lower.includes('drain') || lower.includes('charg')) {
                        hint = `1. **Likely issue:** Degraded lithium-polymer cell or charging port / PMIC fault.\n2. **What you can try now:**\n- Inspect port debris gently and avoid forcing loose cables.\n3. **Recommended next step:** Book a Battery Replacement or request itemized bids.`;
                    } else if (lower.includes('heat') || lower.includes('shut') || lower.includes('fan')) {
                        hint = `1. **Likely issue:** Dried thermal paste, clogged heatsink fins, or fan bearing wear.\n2. **What you can try now:**\n- Keep vents unobstructed and avoid heavy workloads until serviced.\n3. **Recommended next step:** Schedule a Cooling & Thermal Repaste service.`;
                    } else if (lower.includes('water') || lower.includes('liquid') || lower.includes('spill') || lower.includes('pani')) {
                        hint = `1. **Likely issue:** Liquid ingress and corrosion risk on motherboard rails.\n2. **What you can try now:**\n- Keep the device powered OFF immediately and do NOT plug in a charger.\n3. **Recommended next step:** Request urgent Ultrasonic Board Cleaning today.`;
                    }
                    chat.messages.push({ role: 'assistant', text: hint });
                }
            } catch (e) {
                const errCatLabel = (this.category && this.category !== 'Auto') ? this.category : (this.inferCategoryFromText(text) || 'device');
                chat.messages.push({
                    role: 'assistant',
                    text: `1. **Likely issue:** Your ${errCatLabel} symptoms suggest a component-level display, battery, or board issue.\n2. **What you can try now:**\n- Back up important data and stop using the device if it overheats or smells burnt.\n3. **Recommended next step:** Post a Repair Request on Meramot to get estimates from verified local workshops.`
                });
            } finally {
                this.loading = false;
                this.saveGuestStorage();
                this.scrollToBottom();
            }
        },

        quickPrompt(device, symptom) {
            this.category = device;
            this.categoryManuallySet = (device !== 'Auto');
            this.userInput = symptom;
            this.sendMsg();
        }
    }"
>
    <!-- Breadcrumb -->
    <div class="mb-4 flex items-center gap-2 text-xs text-[var(--muted-foreground)]">
        <a href="/" class="hover:underline" data-i18n="home_nav">Home</a>
        <span>›</span>
        <span class="text-[var(--foreground)] font-semibold" data-i18n="ai_consultant">Mistri AI</span>
    </div>

    <!-- Header -->
    <div class="mb-5 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        <div class="flex items-center gap-3">
            <div class="h-12 w-12 rounded-2xl bg-[var(--mint-100)] border border-[var(--border)] shadow-sm p-1.5 flex items-center justify-center shrink-0">
                <img src="/images/mistri-ai-avatar.png" alt="Mistri AI" class="h-full w-full object-contain">
            </div>
            <div>
                <h1 class="text-2xl md:text-3xl font-bold text-[var(--foreground)] leading-tight" data-i18n="ai_hw_consultant">
                    Mistri AI
                </h1>
                <p class="text-xs text-[var(--muted-foreground)] mt-0.5" data-i18n="ai_consultant_sub">
                    Diagnose hardware issues, match nearby verified workshops, and prepare your repair request draft.
                </p>
            </div>
        </div>
        <div class="flex items-center gap-2 self-start">
            <button
                type="button"
                @click="historyOpen = !historyOpen"
                class="lg:hidden rounded-md border border-[var(--border)] bg-[var(--card)] px-3 py-1.5 text-xs font-bold text-[var(--foreground)] hover:bg-[var(--mint-100)] transition"
            >
                <i class="fa-solid fa-clock-rotate-left mr-1"></i>
                History (<span x-text="sessions.length"></span>)
            </button>
            <span
                :class="aiOnline ? 'bg-[var(--mint-100)] border-[var(--border)] text-[var(--accent-dark)]' : 'bg-rose-50 border-rose-200 text-rose-800'"
                :title="aiOnline ? 'Mistri AI is ready' : (aiLocalResetTime ? 'Estimated return around ' + aiLocalResetTime : 'Token limit reached')"
                class="rounded-md border px-3.5 py-1.5 text-xs font-bold flex items-center gap-2 transition-colors"
            >
                <span :class="aiOnline ? 'bg-emerald-600 animate-pulse' : 'bg-rose-500'" class="h-2 w-2 rounded-full"></span>
                <span x-text="aiOnline ? 'Mistri AI Online' : (aiEtaText ? 'Mistri AI Offline • Back in ' + aiEtaText : 'Mistri AI Offline')">Mistri AI Online</span>
            </span>
        </div>
    </div>

    <div class="grid gap-5 lg:grid-cols-[240px_minmax(0,1fr)_280px] items-start">

        <!-- Column 1: Persistent Multi-Session History Sidebar -->
        <aside
            :class="historyOpen ? 'block' : 'hidden lg:block'"
            class="rounded-lg border border-[var(--border)] bg-[var(--card)] p-3.5 shadow-sm space-y-3"
        >
            <button
                type="button"
                @click="createNewChat()"
                class="w-full rounded-md bg-[var(--accent-dark)] hover:opacity-90 text-[var(--accent-foreground)] px-3.5 py-2 text-xs font-bold flex items-center justify-center gap-1.5 transition shadow-sm"
            >
                <i class="fa-solid fa-plus text-[10px]"></i>
                <span>New Chat</span>
            </button>

            <p x-show="historyError" x-cloak x-text="historyError" class="text-[11px] text-rose-700 font-semibold"></p>

            <div class="space-y-1.5 max-h-[480px] overflow-y-auto pr-0.5">
                <template x-for="sess in sessions" :key="sess.id">
                    <div
                        :class="String(sess.id) === String(activeChatId)
                            ? 'bg-[var(--mint-200)] border-[var(--accent-dark)]/40 text-[var(--foreground)]'
                            : 'bg-[var(--mint-100)]/60 border-[var(--border)]/60 text-[var(--muted-foreground)] hover:bg-[var(--mint-100)]'"
                        class="group flex items-center justify-between gap-2 rounded-lg border px-2.5 py-2 transition cursor-pointer"
                        @click="selectSession(sess.id)"
                    >
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-xs font-bold text-[var(--foreground)]" x-text="sess.title || 'New Chat'"></p>
                            <p class="text-[10px] text-[var(--muted-foreground)]" x-text="(sess.messages?.length || 1) + ' message(s)'"></p>
                        </div>
                        <button
                            type="button"
                            @click.stop="deleteSession(sess.id)"
                            title="Delete chat"
                            class="opacity-70 hover:opacity-100 text-rose-700 px-1.5 py-0.5 rounded hover:bg-rose-100 transition text-[11px]"
                        >
                            <i class="fa-regular fa-trash-can"></i>
                        </button>
                    </div>
                </template>
            </div>
        </aside>

        <!-- Column 2: Interactive Multi-Turn Mistri AI Chat Card -->
        <div class="rounded-lg border border-[var(--border)] bg-[var(--card)] shadow-sm flex flex-col h-[620px] overflow-hidden">

            <!-- Chat Control Bar -->
            <div class="p-3.5 border-b border-[var(--border)] bg-[var(--mint-100)] flex flex-wrap items-center justify-between gap-2.5 text-xs">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="font-bold text-[var(--foreground)]" data-i18n="device_category_label">Device Category:</span>
                    <select x-model="category" @change="onCategoryManualChange()" class="rounded-xl border border-[var(--border)] bg-[var(--card)] text-xs py-1.5 px-3 font-semibold text-[var(--foreground)] outline-none">
                        <option value="Auto">Auto-detect</option>
                        <option value="Laptop">Laptop / MacBook</option>
                        <option value="Phone">Mobile Phone / iPhone</option>
                        <option value="Tablet">Tablet / iPad</option>
                        <option value="Console">Gaming Console</option>
                        <option value="Smartwatch">Smartwatch &amp; Audio</option>
                    </select>
                    <button
                        type="button"
                        @click="detectLocation()"
                        class="rounded-xl border border-[var(--border)] bg-[var(--card)] hover:bg-[var(--mint-200)] px-2.5 py-1.5 text-[11px] font-semibold text-[var(--foreground)] inline-flex items-center gap-1.5 transition"
                        title="Share location to rank nearby workshops accurately"
                    >
                        <i class="fa-solid fa-location-dot text-[var(--accent-dark)]"></i>
                        <span x-text="locationStatus === 'ready' ? 'Location active' : (locationStatus === 'locating' ? 'Locating...' : 'Use my location')"></span>
                    </button>
                </div>
                <div class="flex items-center gap-2">
                    <button
                        type="button"
                        x-show="(activeChat.messages || []).some(m => m.role === 'user')"
                        x-cloak
                        @click="requestDraftNow()"
                        :disabled="loading"
                        class="rounded-md border border-[var(--border)] bg-[var(--card)] hover:bg-[var(--mint-200)] px-3 py-1.5 text-[11px] font-bold text-[var(--accent-dark)] transition disabled:opacity-50"
                    >
                        Prepare Draft
                    </button>
                    <a :href="buildDraftUrl(latestDraft(), null)" class="rounded-md bg-[var(--accent-dark)] px-3.5 py-1.5 text-[11px] font-bold text-[var(--accent-foreground)] hover:opacity-90 transition" data-i18n="post_repair_request_arrow">
                        Post Repair Request &rarr;
                    </a>
                </div>
            </div>

            <!-- Messages Stream -->
            <div id="ai-chat-scroll" class="flex-grow p-4 sm:p-5 overflow-y-auto space-y-4 text-xs">
                <template x-for="(m, idx) in activeChat.messages" :key="idx">
                    <div class="space-y-2.5">
                        <div :class="m.role === 'assistant' ? 'flex justify-start items-start gap-2.5' : 'flex justify-end'">
                            <template x-if="m.role === 'assistant'">
                                <div class="h-8 w-8 rounded-full bg-white dark:bg-[#19281e] border border-[var(--border)] shadow-sm p-1 shrink-0 mt-0.5 flex items-center justify-center">
                                    <img src="/images/mistri-ai-avatar.png" alt="Mistri AI" class="h-full w-full object-contain">
                                </div>
                            </template>
                            <div
                                :class="m.role === 'assistant'
                                    ? 'bg-[var(--mint-100)] text-[var(--foreground)] border border-[var(--border)] rounded-lg rounded-tl-none shadow-sm'
                                    : 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] rounded-lg rounded-tr-none shadow-sm'"
                                class="max-w-lg px-4 py-3 leading-relaxed"
                            >
                                <div class="text-[10px] font-bold opacity-75 mb-1 flex items-center gap-1.5">
                                    <template x-if="m.role !== 'assistant'">
                                        <i class="fa-solid fa-user"></i>
                                    </template>
                                    <span x-text="m.role === 'assistant' ? 'Mistri AI' : 'You'"></span>
                                </div>
                                <div x-html="formatMessageHtml(m.text)" class="space-y-0.5"></div>
                            </div>
                        </div>

                        <!-- Pre-Filled Repair Request Draft & Workshop Recommendations -->
                        <div
                            x-show="m.role === 'assistant' && (m.repair_draft || (m.recommended_shops && m.recommended_shops.length > 0))"
                            x-cloak
                            class="max-w-xl sm:ml-10 rounded-xl border border-[var(--border)] bg-white dark:bg-[var(--mint-100)] p-3.5 shadow-sm space-y-3"
                        >
                            <template x-if="m.repair_draft">
                                <div class="space-y-2">
                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                        <span class="text-[11px] font-bold text-[var(--accent-dark)] flex items-center gap-1.5">
                                            <i class="fa-solid fa-file-pen"></i>
                                            <span>Prepared Repair Request Draft</span>
                                        </span>
                                        <span class="text-[10px] text-[var(--muted-foreground)] font-medium">Review &amp; edit before submitting</span>
                                    </div>
                                    <div class="rounded-lg bg-[var(--mint-100)]/60 border border-[var(--border)] p-2.5 text-[11px] space-y-1">
                                        <div class="flex flex-wrap gap-x-4 gap-y-1">
                                            <span><strong>Device:</strong> <span x-text="[m.repair_draft.brand, m.repair_draft.model_name].filter(Boolean).join(' ') || m.repair_draft.device_type"></span></span>
                                            <span><strong>Issue:</strong> <span x-text="m.repair_draft.issue_category"></span></span>
                                        </div>
                                        <div x-show="m.repair_draft.issue_title"><strong>Title:</strong> <span x-text="m.repair_draft.issue_title"></span></div>
                                        <div x-show="m.repair_draft.issue_description" class="text-[var(--muted-foreground)] line-clamp-2" x-text="m.repair_draft.issue_description"></div>
                                    </div>
                                    <div class="flex flex-wrap gap-2">
                                        <a
                                            :href="buildDraftUrl(m.repair_draft, null)"
                                            class="inline-flex items-center gap-1.5 rounded-md bg-[var(--accent-dark)] hover:opacity-90 px-3.5 py-2 text-[11px] font-bold text-white transition"
                                        >
                                            <span>Review &amp; Post to Open Market Bid</span>
                                            <i class="fa-solid fa-arrow-right text-[10px]"></i>
                                        </a>
                                    </div>
                                </div>
                            </template>

                            <template x-if="m.recommended_shops && m.recommended_shops.length > 0">
                                <div class="space-y-2 pt-2 border-t border-[var(--border)]/70">
                                    <div class="text-[11px] font-bold text-[var(--foreground)] flex items-center gap-1.5">
                                        <i class="fa-solid fa-store text-[var(--accent-dark)]"></i>
                                        <span>Recommended Workshops by Distance &amp; Issue</span>
                                    </div>
                                    <div class="grid gap-2 sm:grid-cols-1">
                                        <template x-for="shop in m.recommended_shops" :key="shop.id">
                                            <div class="rounded-lg border border-[var(--border)] bg-slate-50/70 dark:bg-[var(--card)] p-2.5 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                                                <div class="min-w-0 space-y-0.5">
                                                    <div class="flex flex-wrap items-center gap-1.5">
                                                        <span class="text-xs font-bold text-[var(--foreground)]" x-text="shop.name"></span>
                                                        <span x-show="shop.rating > 0" class="text-[10px] font-bold text-amber-700" x-text="Number(shop.rating).toFixed(1) + '★'"></span>
                                                        <span x-show="shop.distance_km !== null && shop.distance_km !== undefined" class="rounded bg-[var(--mint-100)] border border-[var(--border)] px-1.5 py-0.5 text-[10px] font-semibold text-[var(--accent-dark)]" x-text="(shop.distance_estimated ? '~' : '') + shop.distance_km + ' km'"></span>
                                                    </div>
                                                    <div class="text-[11px] text-[var(--muted-foreground)]">
                                                        <span x-text="shop.area || shop.city || 'Dhaka'"></span>
                                                        <span x-show="shop.matched_service"> • <span x-text="shop.matched_service"></span><span x-show="shop.matched_price" x-text="' (৳' + Math.round(shop.matched_price) + ')'"></span></span>
                                                    </div>
                                                    <div x-show="shop.reason" class="text-[10px] text-slate-600" x-text="shop.reason"></div>
                                                </div>
                                                <a
                                                    :href="buildDraftUrl(m.repair_draft, shop.id)"
                                                    class="shrink-0 rounded-md border border-[var(--accent-dark)] bg-white dark:bg-[var(--mint-200)] hover:bg-[var(--mint-100)] dark:hover:bg-[var(--mint-300)] px-3 py-1.5 text-[11px] font-bold text-[var(--accent-dark)] text-center transition"
                                                >
                                                    Review &amp; Send to Shop &rarr;
                                                </a>
                                            </div>
                                        </template>
                                    </div>
                                </div>
                            </template>
                        </div>
                    </div>
                </template>

                <div x-show="loading" x-cloak class="flex justify-start items-start gap-2.5">
                    <div class="h-8 w-8 rounded-full bg-white dark:bg-[#19281e] border border-[var(--border)] shadow-sm p-1 shrink-0 mt-0.5 flex items-center justify-center">
                        <img src="/images/mistri-ai-avatar.png" alt="Mistri AI" class="h-full w-full object-contain">
                    </div>
                    <div class="bg-[var(--mint-100)] text-[var(--accent-dark)] border border-[var(--border)] rounded-lg rounded-tl-none px-4 py-2.5 text-xs italic flex items-center gap-2">
                        <i class="fa-solid fa-spinner fa-spin"></i>
                        <span data-i18n="analyzing_symptoms">Analyzing device symptoms &amp; matching workshops...</span>
                    </div>
                </div>
            </div>

            <!-- Inline Offline Notice Bar -->
            <div
                x-show="!aiOnline"
                x-cloak
                class="px-3.5 py-2 border-t border-rose-200 bg-rose-50/90 text-[11px] text-rose-900 flex flex-wrap items-center justify-between gap-2"
            >
                <div class="flex items-center gap-2">
                    <i class="fa-solid fa-mug-hot text-rose-600 shrink-0"></i>
                    <span>
                        Mistri AI is taking a quick break — back online in <strong x-text="aiEtaText || 'a little while'"></strong><span x-show="aiLocalResetTime" x-text="' (~' + aiLocalResetTime + ')'"></span>
                    </span>
                </div>
                <a :href="buildDraftUrl(latestDraft(), null)" class="font-bold text-[var(--accent-dark)] hover:underline whitespace-nowrap">
                    Post Repair Request &rarr;
                </a>
            </div>

            <!-- Chat Input Bar (Enter sends, Shift+Enter newline) -->
            <form @submit.prevent="sendMsg()" class="p-3.5 border-t border-[var(--border)] bg-[var(--mint-100)] flex items-end gap-2">
                <textarea
                    rows="2"
                    x-model="userInput"
                    @keydown="handleKeydown($event)"
                    placeholder="Describe your device model & fault in English, Bengali, or Banglish..."
                    data-i18n-placeholder="ai_input_placeholder"
                    class="flex-grow resize-none rounded-lg border-2 border-[var(--border)] bg-[var(--mint-300)] focus:bg-[var(--card)] text-xs px-3.5 py-2 outline-none placeholder:text-[var(--muted-foreground)] text-[var(--foreground)] transition"
                ></textarea>
                <button
                    type="submit"
                    :disabled="loading"
                    class="rounded-lg bg-[var(--accent-dark)] hover:opacity-90 disabled:opacity-60 text-[var(--accent-foreground)] px-4 py-2.5 text-xs font-bold transition shadow flex items-center gap-1.5 shrink-0"
                >
                    <span x-text="loading ? 'Thinking...' : 'Diagnose'">Diagnose</span>
                    <i class="fa-solid fa-paper-plane text-[10px]"></i>
                </button>
            </form>
        </div>

        <!-- Column 3: Quick Examples & Tips -->
        <div class="space-y-4">
            <div class="rounded-lg border border-[var(--border)] bg-[var(--card)] p-4 sm:p-5 shadow-sm">
                <h3 class="text-sm font-bold text-[var(--foreground)] mb-3 flex items-center gap-2">
                    <i class="fa-solid fa-stethoscope text-[var(--accent-dark)]"></i>
                    <span data-i18n="quick_prompts">Common Symptom Prompts</span>
                </h3>
                <div class="space-y-2 text-xs">
                    <button type="button" @click="quickPrompt('Phone', 'My iPhone screen is cracked and touch is unresponsive in the top corner')" class="w-full rounded-lg border border-[var(--border)] bg-[var(--mint-100)] hover:bg-[var(--mint-200)] p-3 text-left font-medium text-[var(--foreground)] transition">
                        "My iPhone screen is cracked &amp; unresponsive"
                    </button>
                    <button type="button" @click="quickPrompt('Laptop', 'My MacBook Pro is overheating above 95°C and shutting down during heavy workloads')" class="w-full rounded-lg border border-[var(--border)] bg-[var(--mint-100)] hover:bg-[var(--mint-200)] p-3 text-left font-medium text-[var(--foreground)] transition">
                        "MacBook Pro overheating and shutting down"
                    </button>
                    <button type="button" @click="quickPrompt('Phone', 'My Galaxy S23 battery drains from 100% to 20% in two hours and feels warm')" class="w-full rounded-lg border border-[var(--border)] bg-[var(--mint-100)] hover:bg-[var(--mint-200)] p-3 text-left font-medium text-[var(--foreground)] transition">
                        "Phone battery drains fast &amp; warms up"
                    </button>
                    <button type="button" @click="quickPrompt('Laptop', 'Pani poreche laptop keyboard e, koyekta key kaj kore na')" class="w-full rounded-lg border border-[var(--border)] bg-[var(--mint-100)] hover:bg-[var(--mint-200)] p-3 text-left font-medium text-[var(--foreground)] transition">
                        "Pani poreche keyboard e (Banglish)"
                    </button>
                </div>
            </div>

            <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-100)] p-4 sm:p-5 shadow-sm text-xs">
                <h4 class="font-bold text-[var(--foreground)] mb-2 flex items-center gap-1.5">
                    <i class="fa-solid fa-lightbulb text-[var(--accent-dark)]"></i>
                    <span data-i18n="diagnostic_tips">How Mistri AI Works</span>
                </h4>
                <ul class="space-y-1.5 text-[var(--muted-foreground)] leading-relaxed">
                    <li>• Mention your brand, model &amp; symptoms naturally</li>
                    <li>• Tap <strong>Use my location</strong> to rank closest workshops</li>
                    <li>• Review your pre-filled draft and submit to Open Market Bid or directly to any recommended shop</li>
                </ul>
            </div>
        </div>

    </div>
</div>
@endsection
