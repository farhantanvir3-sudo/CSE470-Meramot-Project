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
    class="mx-auto max-w-6xl px-2 py-2 sm:px-4 sm:py-5 md:px-6"
    @keydown.escape.window="if (loading && !lightboxImage && !viewingDraft) { cancelPrompt(); }"
    x-data="{
        isLoggedIn: @json(auth()->check()),
        storageKey: 'meramot-ai-chat-sessions',
        activeStorageKey: 'meramot-ai-active-chat-id',
        defaultGreeting: 'Describe your device and issue, or attach photos of the damage — English, Bengali, or Banglish are supported. I can help identify the fault, assess repairability, match nearby workshops, and prepare a repair request draft.',
        sessions: [],
        activeChatId: null,
        userInput: '',
        category: 'Auto',
        categoryManuallySet: false,
        loading: false,
        abortController: null,
        activeRequestSeq: 0,
        activeRequestContext: null,
        historyOpen: false,
        historyError: '',
        userLat: null,
        userLng: null,
        locationStatus: 'idle',
        locatingMessageIdx: null,
        aiOnline: true,
        aiResetAt: null,
        aiEtaText: '',
        aiLocalResetTime: '',
        aiCountdownTimer: null,
        lastBreakIdx: -1,
        pendingImages: [],
        uploadError: '',
        isDragging: false,
        dragCounter: 0,
        lightboxImage: null,
        maxImages: 3,
        maxFileBytes: 10485760,
        viewingDraft: null,
        extraDraftPhotos: [],
        removedDraftPhotos: [],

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
            window.addEventListener('pagehide', () => {
                if (this.abortController) {
                    this.cancelPrompt({ restoreDraft: false });
                }
            });
            window.addEventListener('meramot-softnav-start', () => {
                if (this.abortController) {
                    this.cancelPrompt({ restoreDraft: false });
                }
            });

            try {
                if (localStorage.getItem('meramot-ai-location-consent') === 'granted' && navigator.permissions && navigator.permissions.query) {
                    navigator.permissions.query({ name: 'geolocation' }).then((perm) => {
                        if (perm && perm.state === 'granted') {
                            this.detectLocation();
                        }
                    }).catch(() => {});
                }
            } catch (e) {}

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
                if (!m || typeof m !== 'object') return m;
                const copy = { ...m };
                if (copy.store_search && typeof copy.store_search === 'object') {
                    copy.store_search = { ...copy.store_search, auto_navigate: false };
                }
                if (
                    copy.role === 'assistant' &&
                    typeof copy.text === 'string' &&
                    (
                        copy.text.includes('powered by Gemini Hydrogen') ||
                        copy.text.includes('Tell me your device model and what\u2019s wrong with it') ||
                        copy.text.includes('Tell me your device model and what\'s wrong with it') ||
                        copy.text.includes('Describe your device and the issue you\'re facing')
                    )
                ) {
                    copy.text = this.defaultGreeting;
                }
                return copy;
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

        detectLocation(targetMsgIdx = null) {
            if (!navigator.geolocation) {
                this.locationStatus = 'unsupported';
                return;
            }
            this.locationStatus = 'locating';
            if (targetMsgIdx !== null) {
                this.locatingMessageIdx = targetMsgIdx;
            }
            navigator.geolocation.getCurrentPosition(
                async (pos) => {
                    this.userLat = Number(pos.coords.latitude.toFixed(6));
                    this.userLng = Number(pos.coords.longitude.toFixed(6));
                    this.locationStatus = 'ready';
                    try { localStorage.setItem('meramot-ai-location-consent', 'granted'); } catch (e) {}
                    await this.refreshShopsWithCoordinates(targetMsgIdx);
                    this.locatingMessageIdx = null;
                },
                () => {
                    this.locationStatus = 'denied';
                    this.locatingMessageIdx = null;
                },
                { enableHighAccuracy: false, timeout: 6000 }
            );
        },

        async refreshShopsWithCoordinates(targetMsgIdx = null) {
            if (this.userLat === null || this.userLng === null) return;
            const msgs = this.activeChat?.messages || [];
            let idx = targetMsgIdx;
            if (idx === null) {
                for (let i = msgs.length - 1; i >= 0; i--) {
                    if (msgs[i] && msgs[i].role === 'assistant' && (msgs[i].needs_location_permission || msgs[i].repair_draft || (msgs[i].recommended_shops && msgs[i].recommended_shops.length > 0))) {
                        idx = i;
                        break;
                    }
                }
            }
            if (idx === null || !msgs[idx]) return;

            const targetMsg = msgs[idx];
            const userQueryText = msgs.filter(m => m && m.role === 'user').map(m => m.text || '').join(' ');
            const csrf = document.querySelector('meta[name=csrf-token]')?.getAttribute('content') || '';

            try {
                const res = await fetch('/ai-consultant/nearby-shops', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrf
                    },
                    body: JSON.stringify({
                        latitude: this.userLat,
                        longitude: this.userLng,
                        device_category: this.category || 'Auto',
                        issue_category: targetMsg?.repair_draft?.issue_category || '',
                        query: userQueryText,
                        session_id: (this.isLoggedIn && Number.isInteger(Number(this.activeChat?.id))) ? Number(this.activeChat.id) : null
                    })
                });
                if (res.ok) {
                    const data = await res.json().catch(() => ({}));
                    if (Array.isArray(data.recommended_shops)) {
                        targetMsg.recommended_shops = data.recommended_shops;
                        targetMsg.needs_location_permission = false;
                        this.saveGuestStorage();
                    }
                }
            } catch (e) {}
        },

        allowLocationForMessage(msgIdx) {
            this.detectLocation(msgIdx);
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
            const hasDraft = draft && typeof draft === 'object';
            const hasUserTurns = (this.activeChat?.messages || []).some(m => m && m.role === 'user');
            if (hasDraft || (this.category && this.category !== 'Auto' && hasUserTurns)) {
                params.set('from', 'mistri_ai');
            }
            if (hasDraft) {
                if (draft.device_type) params.set('device_type', draft.device_type);
                if (draft.brand) params.set('brand', draft.brand);
                if (draft.model_name) params.set('model_name', draft.model_name);
                if (draft.year) params.set('year', draft.year);
                if (draft.specs) params.set('specs', draft.specs);
                if (draft.issue_category) params.set('issue_category', draft.issue_category);
                if (draft.issue_title) params.set('issue', draft.issue_title);
                if (draft.issue_description) params.set('issue_description', draft.issue_description);
            } else if (this.category && this.category !== 'Auto' && hasUserTurns) {
                params.set('device_type', this.category);
            }
            if (this.isLoggedIn && Number.isInteger(Number(this.activeChat?.id))) {
                params.set('chat_session_id', String(Number(this.activeChat.id)));
            }
            if (shopId) {
                params.set('shop_id', String(shopId));
            }
            const qs = params.toString();
            return qs ? ('/requests/create?' + qs) : '/requests/create';
        },

        draftPhotos() {
            const out = [];
            const removed = this.removedDraftPhotos || [];
            const msgs = this.activeChat?.messages || [];
            for (const m of msgs) {
                if (m && m.role === 'user' && Array.isArray(m.attachments)) {
                    for (const src of m.attachments) {
                        if (typeof src === 'string' && src !== '' && !removed.includes(src) && !out.includes(src)) {
                            out.push(src);
                            if (out.length >= 5) return out;
                        }
                    }
                }
            }
            for (const extra of (this.extraDraftPhotos || [])) {
                if (typeof extra === 'string' && extra !== '' && !removed.includes(extra) && !out.includes(extra)) {
                    out.push(extra);
                    if (out.length >= 5) return out;
                }
            }
            return out;
        },

        handleDraftPhotoSelect(event) {
            const files = Array.from(event.target?.files || []);
            if (files.length === 0) return;
            const allowed = ['image/jpeg', 'image/pjpeg', 'image/png', 'image/webp', 'image/gif'];
            let remaining = Math.max(0, 5 - this.draftPhotos().length);
            for (const file of files) {
                if (remaining <= 0) break;
                if (!allowed.includes((file.type || '').toLowerCase()) || file.size > this.maxFileBytes) {
                    continue;
                }
                remaining--;
                const reader = new FileReader();
                reader.onload = () => {
                    if (typeof reader.result === 'string' && reader.result.startsWith('data:image/')) {
                        this.removedDraftPhotos = (this.removedDraftPhotos || []).filter(s => s !== reader.result);
                        if (!this.extraDraftPhotos.includes(reader.result) && this.draftPhotos().length < 5) {
                            this.extraDraftPhotos.push(reader.result);
                        }
                    }
                };
                reader.readAsDataURL(file);
            }
            if (event.target) {
                event.target.value = '';
            }
        },

        removeDraftPhoto(src) {
            this.extraDraftPhotos = (this.extraDraftPhotos || []).filter(s => s !== src);
            if (!(this.removedDraftPhotos || []).includes(src)) {
                this.removedDraftPhotos.push(src);
            }
        },

        openDraftForm(draft, shopId = null) {
            const targetDraft = draft || this.latestDraft();
            if (!targetDraft) {
                const hasUserTurns = (this.activeChat?.messages || []).some(m => m && m.role === 'user');
                if (hasUserTurns) {
                    this.requestDraftNow();
                    return;
                }
                window.location.href = '/requests/create';
                return;
            }
            try {
                const payload = {
                    draft: targetDraft,
                    attachments: this.draftPhotos().filter(s => typeof s === 'string' && s.startsWith('data:image/')),
                    shopId: shopId || null,
                    savedAt: Date.now()
                };
                sessionStorage.setItem('meramot_mistri_draft_v1', JSON.stringify(payload));
            } catch (e) {}
            window.location.href = this.buildDraftUrl(targetDraft, shopId);
        },

        sendQuickReply(promptText) {
            if (this.loading) return;
            this.userInput = promptText;
            this.sendMsg();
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
            } catch (e) {
                try {
                    const slimSessions = this.sessions.map(s => ({
                        ...s,
                        messages: (s.messages || []).map(m => ({
                            ...m,
                            attachments: Array.isArray(m.attachments)
                                ? m.attachments.filter(src => typeof src === 'string' && src.length < 180000)
                                : []
                        }))
                    }));
                    localStorage.setItem(this.storageKey, JSON.stringify(slimSessions));
                    localStorage.setItem(this.activeStorageKey, String(this.activeChatId || ''));
                } catch (err) {}
            }
        },

        addImageFiles(fileList) {
            this.uploadError = '';
            const incoming = Array.from(fileList || []);
            if (incoming.length === 0) return;

            const allowed = ['image/jpeg', 'image/pjpeg', 'image/png', 'image/webp', 'image/gif'];
            for (const file of incoming) {
                if (this.pendingImages.length >= this.maxImages) {
                    this.uploadError = 'You can attach up to 3 photos per message.';
                    break;
                }
                if (!allowed.includes((file.type || '').toLowerCase())) {
                    this.uploadError = 'Only JPG, PNG, WebP, or GIF images are supported.';
                    continue;
                }
                if (file.size > this.maxFileBytes) {
                    this.uploadError = 'Each image must be 10 MB or smaller.';
                    continue;
                }
                const previewUrl = URL.createObjectURL(file);
                const item = {
                    id: Date.now() + '-' + Math.random().toString(36).slice(2, 8),
                    file,
                    previewUrl,
                    dataUrl: null,
                    name: file.name || 'device-photo'
                };
                this.pendingImages.push(item);
                const reader = new FileReader();
                reader.onload = () => {
                    if (typeof reader.result === 'string' && reader.result.startsWith('data:image/')) {
                        item.dataUrl = reader.result;
                    }
                };
                reader.readAsDataURL(file);
            }
        },

        handleImageSelect(event) {
            this.addImageFiles(event.target?.files);
            if (event.target) {
                event.target.value = '';
            }
        },

        handlePaste(event) {
            const items = Array.from(event.clipboardData?.items || []);
            const imgFiles = items
                .filter(it => it.type && it.type.startsWith('image/'))
                .map(it => it.getAsFile())
                .filter(Boolean);
            if (imgFiles.length > 0) {
                event.preventDefault();
                this.addImageFiles(imgFiles);
            }
        },

        handleDragEnter() {
            this.dragCounter++;
            this.isDragging = true;
        },

        handleDragLeave() {
            this.dragCounter = Math.max(0, this.dragCounter - 1);
            if (this.dragCounter === 0) {
                this.isDragging = false;
            }
        },

        handleDrop(event) {
            this.dragCounter = 0;
            this.isDragging = false;
            if (event.dataTransfer?.files?.length) {
                this.addImageFiles(event.dataTransfer.files);
            }
        },

        removePendingImage(idx) {
            const item = this.pendingImages[idx];
            if (item && item.previewUrl && item.previewUrl.startsWith('blob:')) {
                try { URL.revokeObjectURL(item.previewUrl); } catch (e) {}
            }
            this.pendingImages.splice(idx, 1);
            if (this.pendingImages.length < this.maxImages) {
                this.uploadError = '';
            }
        },

        openLightbox(src) {
            const safe = this.safeImgSrc(src);
            if (safe) {
                this.lightboxImage = safe;
            }
        },

        safeUrl(raw, fallback = '#') {
            const val = String(raw || '').trim();
            if (!val) return fallback;
            if (val.startsWith('/') && !val.startsWith('//')) return val;
            if (/^https?:\/\//i.test(val)) return val;
            return fallback;
        },

        safeImgSrc(raw, fallback = '') {
            const val = String(raw || '').trim();
            if (!val) return fallback;
            if (val.startsWith('/') && !val.startsWith('//')) return val;
            if (/^https?:\/\//i.test(val)) return val;
            if (val.startsWith('blob:')) return val;
            if (/^data:image\/(jpeg|jpg|png|webp|gif);base64,[A-Za-z0-9+/=]+$/i.test(val)) return val;
            return fallback;
        },

        selectSession(id) {
            if (this.loading || this.abortController) {
                this.cancelPrompt({ restoreDraft: false });
            }
            this.activeChatId = id;
            const found = this.sessions.find(s => String(s.id) === String(id));
            this.category = (found && found.device_category) ? found.device_category : 'Auto';
            this.categoryManuallySet = (this.category !== 'Auto');
            this.extraDraftPhotos = [];
            this.removedDraftPhotos = [];
            this.historyOpen = false;
            this.saveGuestStorage();
            this.scrollToBottom();
        },

        createNewChat() {
            if (this.loading || this.abortController) {
                this.cancelPrompt({ restoreDraft: false });
            }
            const id = this.isLoggedIn ? ('draft-chat-' + Date.now()) : ('guest-chat-' + Date.now());
            this.category = 'Auto';
            this.categoryManuallySet = false;
            const fresh = this.createDefaultSession(id, 'New Chat');
            this.sessions.unshift(fresh);
            this.activeChatId = id;
            this.userInput = '';
            this.pendingImages = [];
            this.extraDraftPhotos = [];
            this.removedDraftPhotos = [];
            this.uploadError = '';
            this.historyOpen = false;
            this.saveGuestStorage();
            this.scrollToBottom();
        },

        async deleteSession(id) {
            if (String(this.activeChatId) === String(id) && (this.loading || this.abortController)) {
                this.cancelPrompt({ restoreDraft: false });
            }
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
            const firstUserMsg = (messages || []).find(m => m.role === 'user');
            const firstUser = firstUserMsg?.text?.trim();
            if (!firstUser) {
                if (firstUserMsg && Array.isArray(firstUserMsg.attachments) && firstUserMsg.attachments.length > 0) {
                    return 'Device Photo Diagnostic';
                }
                return fallback || 'New Chat';
            }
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

        isBanglaOrBanglish(text) {
            const raw = String(text || '').trim();
            if (!raw) return false;
            if (/[\u0980-\u09F2\u09F4-\u09FF]/.test(raw)) return true;
            const lower = raw.toLowerCase();
            if (/\b(amr|amar|amader|tomar|apnar|hocche|hoche|hosse|hoyeche|hoyese|hoye|gese|geche|gechhe|chalu|cholche|cholse|venge|bhenge|bhanga|vanga|fete|fatchhe|fule|poreche|porese|porse|ekebare|duita|tukra|majhkhan|majhkhane|kothay|koto|dokan|thik|noshto|nosto|kharap|gorom|shobdo|awaj|dhoya|agun|kibhabe|koyekta|ekdom|puro|bhai|vai|bolen|korbo|korche|korse|hoyna|neina|ashe|ashena|bondho|khola|lagale|jole|khule|beshi|kom|lagbe|upar|upore|opore|karone|jonno|hoise|hoisee|hoiche|hoilo|kintu|tahole|taile|kichu|kisu|eita|sheta)\b/.test(lower)) {
                return true;
            }
            return /\b(hoy\s*na|kore\s*na|kaj\s*kore|charge\s*hoy|on\s*hoy|off\s*hoye|hat\s*theke|haat\s*theke|ki\s*holo|ki\s*hoise|ki\s*korbo|dui\s*vag|dui\s*bhag|du\s*vag|pure\s*gese|pore\s*gese|chalu\s*hoy|pani\s*pore|pani\s*porche|fate\s*nai|er\s*upar|er\s*upore|er\s*opore|er\s*karone|er\s*jonno)\b/.test(lower);
        },

        hasBengaliScript(text) {
            // Exclude currency symbol '৳' (U+09F3) so English quotes stay rendered as English
            return /[\u0980-\u09F2\u09F4-\u09FF]/.test(String(text || ''));
        },

        messageFontStyle(m) {
            return this.hasBengaliScript(m?.text)
                ? 'font-family: Hind Siliguri, Noto Sans Bengali, sans-serif; font-size: 13.5px; line-height: 1.65;'
                : '';
        },

        advisoryFontStyle(rep) {
            return (this.hasBengaliScript(rep?.label) || this.hasBengaliScript(rep?.note))
                ? 'font-family: Hind Siliguri, Noto Sans Bengali, sans-serif; line-height: 1.6;'
                : '';
        },

        bengaliCategoryLabel(cat) {
            switch (cat) {
                case 'Laptop': return 'ল্যাপটপ';
                case 'Phone': return 'ফোন';
                case 'Tablet': return 'ট্যাবলেট';
                case 'Console': return 'গেমিং কনসোল';
                case 'Smartwatch': return 'স্মার্টওয়াচ';
                default: return 'ডিভাইস';
            }
        },

        detectSevereFallback(text, isBn = false) {
            const raw = String(text || '').trim();
            if (!raw) return null;
            const useBn = Boolean(isBn || this.isBanglaOrBanglish(raw));
            const lower = raw.toLowerCase();
            const isSplit = /\b(split\s*(in|into)\s*(half|two|2)|broken\s*(in|into)\s*(half|two|2)|snapped\s*(in|into)\s*(half|two|2)|bent\s*in\s*half|broken\s*from\s*(the\s*)?middle|split\s*from\s*(the\s*)?middle|in\s*two\s*(halves|pieces|parts)|two\s*halves|dui\s*(vag|bhag|tukra)|du\s*(vag|bhag|tukra)|2\s*(vag|bhag|tukra)|majhkhan\s*theke|majhkhane\s*(venge|bhenge)|ekebare\s*(dui|du|2)\s*(vag|bhag)|venge\s*dui|bhenge\s*dui)\b/.test(lower)
                || /দুই\s*ভাগ|দুই\s*টুকরা|মাঝখান\s*থেকে\s*ভেঙে|ভেঙে\s*দুই/.test(raw);
            const isSafety = isSplit
                || /\b(swollen\s*battery|bulging\s*battery|puffed\s*battery|punctured\s*battery|caught\s*fire|smoke|smoking|sparks|burnt\s*smell|exploded|battery\s*fule|agun)\b/.test(lower);
            const isSevere = isSplit || isSafety
                || /\b(crushed|ran\s*over|gura\s*hoye|pure\s*gese|motherboard\s*(snapped|cracked|burnt)|beyond\s*repair|unfixable|puro\s*noshto)\b/.test(lower);
            if (!isSevere) return null;

            const note = useBn
                ? (isSplit
                    ? 'ডিভাইস মাঝখান থেকে দুই ভাগ হয়ে গেলে সাধারণত মূল মাদারবোর্ড, ডিসপ্লে ও অভ্যন্তরীণ কেবল বিচ্ছিন্ন হয়ে যায় — শুধু বাইরের কেসিং না খুলে ভেতরের বোর্ড ভেঙে থাকলে মেরামতযোগ্য নাও হতে পারে। ব্যাটারি ঝুঁকির কারণে চার্জ দেবেন না বা চালু করবেন না।'
                    : 'দৃশ্যমান বা বর্ণিত গুরুতর গঠনগত, পোড়া বা ব্যাটারি ক্ষতির কারণে মূল মাদারবোর্ড স্থায়ীভাবে নষ্ট হতে পারে এবং মেরামত নিরাপদ বা লাভজনক নাও হতে পারে।')
                : (isSplit
                    ? 'A device split or snapped into two halves likely has a severed mainboard, display, and internal flex stack, making full repair unfeasible or costlier than replacement unless only the outer shell separated. Keep it powered off and unplugged due to lithium battery risk.'
                    : 'Visible or reported structural, burnt, or battery damage suggests the internal motherboard or lithium cell may make full repair unsafe or uneconomical.');

            const reply = useBn
                ? (isSplit
                    ? 'এটি অত্যন্ত গুরুতর ক্ষতি মনে হচ্ছে — ডিভাইসটি মাঝখান থেকে ভেঙে দুই ভাগ হয়ে গেলে মূল মাদারবোর্ড, ডিসপ্লে ও অভ্যন্তরীণ কেবল বিচ্ছিন্ন হয়ে থাকতে পারে, সে ক্ষেত্রে পুরোপুরি মেরামত করা সম্ভব নাও হতে পারে (যদি না শুধু বাইরের স্ক্রিন বা ব্যাক শেল আলাদা হয়ে থাকে)। ব্যাটারি ছিদ্র বা শর্ট-সার্কিট ঝুঁকির কারণে চার্জ দেবেন না বা চালু করার চেষ্টা করবেন না।\n\nসঠিক পরামর্শ দেওয়ার আগে অনুগ্রহ করে জানান:\n- ডিভাইসটির ব্র্যান্ড ও সঠিক মডেল কী?\n- শুধু বাইরের স্ক্রিন/কেসিং আলাদা হয়েছে, নাকি ভেতরের ফ্রেম ও বোর্ডও ভেঙে গেছে?\n- আপনার কি কেবল ডেটা রিকভারি প্রয়োজন? সম্ভব হলে ভাঙা অংশের একটি ছবি সংযুক্ত করুন।'
                    : 'এটি গুরুতর বা ঝুঁকিপূর্ণ হার্ডওয়্যার ক্ষতি মনে হচ্ছে — অনুগ্রহ করে ডিভাইসটি এখনই বন্ধ রাখুন এবং চার্জারে লাগাবেন না। ভেতরের মাদারবোর্ড বা ব্যাটারির ক্ষতির ওপর নির্ভর করে এটি মেরামতযোগ্য নাও হতে পারে।\n\nপরবর্তী পরামর্শের আগে অনুগ্রহ করে জানান:\n- ডিভাইসটির ব্র্যান্ড ও মডেল কী?\n- ধোঁয়া, ফোলা ভাব, গরম হওয়া বা পোড়া গন্ধ আছে কি?\n- সম্ভব হলে ক্ষতির একটি ছবি আপলোড করুন যাতে মেরামতের সম্ভাবনা বা ডেটা রিকভারি যাচাই করা যায়।')
                : (isSplit
                    ? 'That sounds like severe structural damage — if the device snapped or split through the middle, the motherboard, display, and internal cables may be severed, which can make it beyond repair unless only the outer casing separated. Do not charge or try to power it on because of battery puncture/short risk.\n\nBefore I suggest next steps, could you share:\n- The device brand and exact model?\n- Did only the screen/back glass separate, or did the middle frame/internal board snap as well?\n- Do you mainly need data recovery, and can you attach a photo of the break?'
                    : 'This sounds like severe or potentially hazardous hardware damage — keep the device powered off and unplugged right away. Depending on internal motherboard or battery damage, full repair may not be practical or safe.\n\nBefore I advise on next steps, could you tell me:\n- The device brand and model?\n- Whether there is any smoke, swelling, heat, or burnt smell?\n- Can you attach a photo so we can assess repairability or data recovery options?');

            return {
                reply,
                repairability: {
                    status: 'beyond_repair',
                    label: useBn ? 'সম্ভবত মেরামতযোগ্য নয়' : 'Likely Beyond Repair',
                    note,
                    safety_warning: isSafety
                }
            };
        },

        isAmbiguousIssue(latestText, priorUserText, hasImages) {
            const latest = String(latestText || '').trim();
            if (hasImages && latest.length >= 20) return false;
            if (/\b(prepare\s*(?:a\s*)?(?:repair\s*(?:request\s*)?)?draft|recommend|workshop|shop|repair\s*shop|where\s*can\s*i\s*fix|quote|cost|price|estimate|post\s*repair)\b|(kothay\s*thik|dokan|koto\s*taka|draft\s*banao)/i.test(latest)) {
                return false;
            }

            let scoped = [priorUserText, latest].filter(Boolean).join(' ').trim() || latest;
            const latestCat = this.inferCategoryFromText(latest);
            const priorCat = priorUserText ? this.inferCategoryFromText(priorUserText) : null;
            if (latestCat && priorCat && latestCat !== priorCat) {
                scoped = latest;
            }
            if (!scoped) return !hasImages;

            const hasBrandOrModel = /\b(iphone|samsung|galaxy|redmi|xiaomi|poco|oneplus|oppo|vivo|realme|pixel|nokia|tecno|infinix|motorola|nothing|macbook|thinkpad|ideapad|dell|xps|inspiron|hp|pavilion|elitebook|probook|envy|asus|zenbook|vivobook|rog|tuf|acer|lenovo|msi|ipad|surface|ps4|ps5|playstation|xbox|nintendo|switch|airpods|apple\s*watch|galaxy\s*watch)\b/i.test(scoped);
            const hasSpecificDetail = /\b(touch|black\s*screen|no\s*display|green\s*line|pink\s*line|flicker|outer\s*glass|front\s*glass|back\s*glass|frame\s*bent|warped|charging\s*port|charging\s*light|led|fan|overheat|overheating|shutting\s*down|shuts\s*down|reboot|boot\s*loop|speaker|mic|microphone|camera|hinge|keyboard|keys|trackpad|touchpad|saltwater|salt\s*water|tea|coffee|powers\s*on|turns\s*on|display\s*works|touch\s*works|split\s*(?:in|into)\s*half|broken\s*from\s*(?:the\s*)?middle|dui\s*vag|dui\s*bhag|du\s*tukra|swollen\s*battery|bulging|smoking|sparks|\d+%|9\d\s*°?c|hours?)\b/.test(scoped.toLowerCase())
                || /টাচ|ডিসপ্লে|ব্যাক\s*গ্লাস|চার্জিং\s*লাইট|দুই\s*ভাগ/.test(scoped);

            if (hasBrandOrModel && hasSpecificDetail) return false;
            const words = scoped.split(/\s+/).filter(Boolean).length;
            if (!hasSpecificDetail && words <= 8) return true;
            return !hasBrandOrModel && !hasSpecificDetail && words < 14;
        },

        buildClarifyingResponse(text, catLabel, useBn) {
            const lower = String(text || '').toLowerCase();
            const isBroken = /\b(venge|bhenge|bhanga|vanga|broken|crack|cracked|shatter|shattered|damaged|dent|fete)\b/.test(lower) || /ভেঙে|ফাটা|নষ্ট/.test(String(text || ''));
            const isDead = /\b(chalu|on\s*hoy\s*na|not\s*turning\s*on|dead|won\'t\s*turn\s*on|bondho)\b/.test(lower) || /চালু\s*হয়\s*না|চালু\s*হচ্ছে\s*না/.test(String(text || ''));
            const isLiquid = /\b(pani|water|liquid|spill|wet|rain|tea|coffee)\b/.test(lower) || /পানি|ভিজ/.test(String(text || ''));

            if (isBroken) {
                return useBn
                    ? `আপনার ${catLabel}-এর ক্ষতির ধরন না জেনে সরাসরি কোনো মেরামতের পরামর্শ দেওয়া ঠিক হবে না — কারণ \'ভেঙে যাওয়া\' বলতে শুধু ওপরের গ্লাস থেকে শুরু করে ডিসপ্লে, ব্যাক গ্লাস বা ভেতরের ফ্রেমের ক্ষতিও বোঝাতে পারে।\n\nএখনকার জন্য সতর্কতা:\n- ভাঙা অংশে চাপ দেবেন না এবং ফ্রেম বেঁকে থাকলে বা গরম হলে চার্জ দেবেন না।\n- স্ক্রিন চালু থাকলে জরুরি ডেটা ব্যাকআপ করে নিন।\n\nসঠিক দিকনির্দেশনার জন্য অনুগ্রহ করে জানান:\n- আপনার ${catLabel}-টির ব্র্যান্ড ও সঠিক মডেল কী?\n- ঠিক কোন অংশটা ভেঙেছে — শুধু ওপরের গ্লাস, পুরো ডিসপ্লে, ব্যাক গ্লাস, নাকি বডি/হিংজ?\n- ডিভাইসটি কি এখনো চালু হয়, ডিসপ্লেতে ছবি আসে এবং টাচ কাজ করে?\n- চাইলে ভাঙা অংশের ১–৩টি ছবি যুক্ত করতে পারেন।`
                    : 'Broken can range from a surface glass crack to an internal OLED, back glass, hinge, or board issue, so I shouldn\'t guess a repair yet.\n\nQuick precautions for now:\n- Avoid pressing on cracked glass, and don\'t force-charge the device if the frame looks bent.\n- Back up important data if the screen still responds.\n\nTo narrow this down, could you share:\n- The brand and exact model?\n- Which part is actually damaged (outer glass, screen image, back cover, frame, or hinge)?\n- Does it still power on, show display, and respond to touch?\n- Optional: attach 1–3 clear photos of the damage.';
            }

            if (isDead) {
                return useBn
                    ? `আপনার ${catLabel}-টি চালু না হওয়ার পেছনে চার্জার/পোর্ট, ব্যাটারি কিংবা মাদারবোর্ডের পাওয়ার লাইনের সমস্যা থাকতে পারে।\n\nএখনই যা দেখতে পারেন:\n- পরিচিত ভালো একটি চার্জার ও কেবল দিয়ে ১০–১৫ মিনিট লাগিয়ে দেখুন; তবে গরম বা পোড়া গন্ধ পেলে সাথে সাথে খুলে ফেলুন।\n\nসঠিক কারণ বুঝতে অনুগ্রহ করে জানান:\n- ডিভাইসটির ব্র্যান্ড ও সঠিক মডেল কী?\n- চার্জারে লাগালে কোনো লাইট, ভাইব্রেশন, ফ্যানের শব্দ বা স্ক্রিনে লোগো আসে কি?\n- সমস্যাটি কি হাত থেকে পড়া, পানি লাগা বা হঠাৎ বন্ধ হওয়ার পর শুরু হয়েছে?`
                    : `Failure to power on can come from a faulty cable/adapter, drained or dead battery, port issue, or motherboard power rail fault.\n\nSafe checks for now:\n- Try another known-good charger for 10–15 minutes, but unplug immediately if the device gets hot or smells burnt.\n\nBefore I suggest repairs, please share:\n- What is the brand and exact model?\n- Any charging LED, vibration, fan spin, or brief screen flicker when plugged in?\n- Did it happen after a drop, liquid spill, or suddenly overnight?`;
            }

            if (isLiquid) {
                return useBn
                    ? `পানি বা তরল ঢুকলে অভ্যন্তরীণ সার্কিটে শর্ট ও ক্ষয় (corrosion) দ্রুত বাড়তে পারে — তাই এখনই ডিভাইসটি পুরোপুরি বন্ধ রাখুন, চার্জারে লাগাবেন না এবং হেয়ার ড্রায়ার ব্যবহার বা চালে ডুবিয়ে রাখবেন না।\n\nসঠিক পরামর্শের জন্য জানান:\n- ডিভাইসটির ব্র্যান্ড ও মডেল কী?\n- কী ধরনের তরল লেগেছিল (সাধারণ পানি, চা/কফি, নাকি নোনা পানি) এবং কতক্ষণ আগে?\n- পানি লাগার পর কি এটি চালু করা বা চার্জ দেওয়া হয়েছিল?`
                    : `Liquid exposure can quickly corrode internal traces if powered on — keep the device completely OFF and unplugged immediately, and avoid using a hair dryer or putting it in rice.\n\nTo assess urgency and repairability, could you share:\n- What is the brand and exact model?\n- What kind of liquid spilled (plain water, tea/coffee, saltwater) and roughly how long ago?\n- Was it powered on or plugged into a charger afterward?`;
            }

            return useBn
                ? `সঠিক মেরামত বা ওয়ার্কশপের পরামর্শ দেওয়ার আগে আপনার ${catLabel}-এর সমস্যাটি আরেকটু পরিষ্কারভাবে বুঝতে চাই।\n\nঅনুগ্রহ করে জানান:\n- ডিভাইসটির ব্র্যান্ড ও সঠিক মডেল কী?\n- ঠিক কী ধরনের লক্ষণ দেখা যাচ্ছে এবং সমস্যাটি কীভাবে শুরু হলো?\n- দৃশ্যমান কোনো ক্ষতি থাকলে ১–৩টি ছবি যুক্ত করতে পারেন।`
                : `I want to understand your ${catLabel}'s symptoms clearly before recommending a specific repair or workshop.\n\nCould you tell me:\n- The brand and exact model?\n- Exactly what symptoms you're seeing and how the problem started?\n- Feel free to attach 1–3 photos if there is any visible damage.`;
        },

        buildFallbackResponse(text, hasImages, userTurnsCount, apiData, priorUserText = '') {
            const useBn = this.isBanglaOrBanglish(text) || this.isBanglaOrBanglish(priorUserText);
            const issueHint = apiData && apiData.known_issue_hint ? apiData.known_issue_hint : null;
            if (apiData && apiData.error_code === 'AI_KEY_INVALID') {
                return {
                    text: useBn
                        ? 'এআই কনফিগারেশন সমস্যার কারণে এআই ডায়াগনস্টিক সাময়িকভাবে বন্ধ আছে। তবে আপনি সরাসরি রিপেয়ার রিকোয়েস্ট পোস্ট করে ভেরিফায়েড ওয়ার্কশপগুলো থেকে কোটেশন নিতে পারেন।'
                        : 'AI diagnostics are temporarily offline due to an API configuration issue. You can still submit a Repair Request directly to receive quotes from verified workshops.',
                    repairability: this.detectSevereFallback(text, useBn)?.repairability || null
                };
            }
            const severe = this.detectSevereFallback(text, useBn);
            if (severe) {
                return { text: severe.reply, repairability: severe.repairability };
            }
            const catRaw = (this.category && this.category !== 'Auto') ? this.category : (this.inferCategoryFromText(text) || 'device');
            const catLabel = useBn ? this.bengaliCategoryLabel(catRaw) : catRaw;
            const ambiguous = (userTurnsCount <= 1 && !hasImages) || this.isAmbiguousIssue(text, priorUserText, hasImages);
            if (issueHint && issueHint.summary && (!ambiguous || issueHint.commonality === 'very_common')) {
                const hintReply = useBn
                    ? `১. **সম্ভাব্য সমস্যা (${issueHint.label || 'পরিচিত সমস্যা'}):** ${issueHint.summary}\n২. **এখন করণীয়:**\n- স্ক্রিন বা ফ্রেমে অতিরিক্ত চাপ দেবেন না এবং অক্ষত থাকলে জরুরি ডেটা ব্যাকআপ রাখুন।\n- এটি সফটওয়্যার রিসেট বা সাধারণ রিস্টার্টে ঠিক হওয়ার সম্ভাবনা কম, তাই হার্ডওয়্যার ও অফিসিয়াল সাপোর্ট অপশন যাচাই করুন।\n৩. **পরবর্তী ধাপ:** Meramot-এ রিপেয়ার রিকোয়েস্ট পোস্ট করে ভেরিফায়েড ওয়ার্কশপের কোটেশন নিন।`
                    : `1. **Likely issue (${issueHint.label || 'Known Issue'}):** ${issueHint.summary}\n2. **What you can try now:**\n- Avoid pressing on the screen/frame and back up important data while it still responds.\n- Verify whether official replacement programs apply before paying out of pocket.\n3. **Recommended next step:** Submit a Repair Request on Meramot for verified repair estimates.`;
                return {
                    text: hintReply,
                    repairability: null
                };
            }
            if (ambiguous) {
                return {
                    text: this.buildClarifyingResponse(text, catLabel, useBn),
                    repairability: null
                };
            }
            const combinedLower = String([priorUserText, text].filter(Boolean).join(' ')).toLowerCase();
            const isOledLineOrUpdate = /\b(green\s*line|pink\s*line|purple\s*line|vertical\s*line|software\s*update|oxygenos|one\s*ui|fate\s*nai)\b/.test(combinedLower);
            const lower = String(text || '').toLowerCase();
            if (useBn) {
                let bnHint = `১. **সম্ভাব্য সমস্যা:** আপনার ${catLabel}-এর লক্ষণ অনুযায়ী পাওয়ার সার্কিট, ডিসপ্লে বা অভ্যন্তরীণ হার্ডওয়্যারে ত্রুটি থাকতে পারে, যা বেঞ্চ টেস্টে নিশ্চিত করা প্রয়োজন।\n২. **এখন করণীয়:**\n- পোর্ট বা ভাঙা অংশে জোর করে চাপ দেবেন না এবং ডিভাইস চালু থাকলে গুরুত্বপূর্ণ ডেটা ব্যাকআপ রাখুন।\n৩. **পরবর্তী ধাপ:** Meramot-এ রিপেয়ার রিকোয়েস্ট পোস্ট করে ভেরিফায়েড ওয়ার্কশপের অনুমানিত খরচ তুলনা করুন।`;
                if (hasImages && !text) {
                    bnHint = `১. **সম্ভাব্য সমস্যা:** আপনার ডিভাইসের ছবি পাওয়া গেছে, তবে এই মুহূর্তে ভিজ্যুয়াল বিশ্লেষণ সংযোগ পাচ্ছে না।\n২. **এখন করণীয়:**\n- গভীর ফাটল, ব্যাটারি ফোলা, পানির দাগ বা পোড়া চিহ্ন থাকলে ডিভাইসটি চালু বা চার্জ করবেন না।\n৩. **পরবর্তী ধাপ:** মডেল ও কী হয়েছে তা লিখে জানান, অথবা সরাসরি রিপেয়ার রিকোয়েস্ট পোস্ট করুন।`;
                } else if (isOledLineOrUpdate) {
                    bnHint = `১. **সম্ভাব্য সমস্যা:** ফোনে কোনো ফাটল না থাকলে এটি সাধারণত সফটওয়্যার আপডেটের সময় অতিরিক্ত তাপে AMOLED ডিসপ্লে ফ্লেক্স-বন্ডিং ক্ষতির কারণে সবুজ/গোলাপি দাগ (গ্রিন লাইন) আসার পরিচিত হার্ডওয়্যার সমস্যা — এটি কাঁচ ফাটার সমস্যা নয়।\n২. **এখন করণীয়:**\n- রিসেট বা সফটওয়্যার ডাউনগ্রেডে এটি সারে না; ডিসপ্লে ও ফ্রেমে কোনো দাগ বা ফাটল না থাকলে অফিসিয়াল সার্ভিস সেন্টারে বিনামূল্যে ডিসপ্লে রিপ্লেসমেন্ট পাওয়া যায় কি না খোঁজ নিন।\n৩. **পরবর্তী ধাপ:** অফিসিয়াল কভারেজ না থাকলে AMOLED ডিসপ্লে রিপ্লেসমেন্ট বা লেজার ফ্লেক্স-বন্ডিং রিপেয়ারের জন্য Meramot-এ কোটেশন নিন।`;
                } else if (lower.includes('screen') || lower.includes('display') || lower.includes('touch') || lower.includes('flicker') || lower.includes('venge') || lower.includes('bhenge') || lower.includes('bhanga') || lower.includes('fete') || lower.includes('broken') || lower.includes('crack') || lower.includes('shatter') || String(text || '').includes('ভেঙে')) {
                    bnHint = `১. **সম্ভাব্য সমস্যা:** আঘাতের কারণে আপনার ${catLabel}-এর ডিসপ্লে/গ্লাস অ্যাসেম্বলি ক্ষতিগ্রস্ত হয়েছে বা ডিসপ্লে রিবন সংযোগ আলগা হয়ে গেছে।\n২. **এখন করণীয়:**\n- ফাটা অংশে চাপ দেবেন না এবং স্ক্রিন কাজ করলে জরুরি ডেটা ব্যাকআপ করে রাখুন।\n৩. **পরবর্তী ধাপ:** ডিসপ্লে রিপ্লেসমেন্ট কোটেশনের জন্য একটি রিপেয়ার রিকোয়েস্ট পোস্ট করুন।`;
                } else if (lower.includes('battery') || lower.includes('drain') || lower.includes('charg')) {
                    bnHint = `১. **সম্ভাব্য সমস্যা:** দুর্বল ব্যাটারি সেল বা চার্জিং পোর্ট / পাওয়ার আইসি (PMIC)-এর সমস্যা হতে পারে।\n২. **এখন করণীয়:**\n- পোর্টে ময়লা থাকলে আলতো করে দেখুন এবং ঢিলা বা গরম হওয়া চার্জার ব্যবহার করবেন না।\n৩. **পরবর্তী ধাপ:** ব্যাটারি বা চার্জিং পোর্ট পরীক্ষার জন্য ওয়ার্কশপ কোটেশন নিন।`;
                } else if (lower.includes('heat') || lower.includes('shut') || lower.includes('fan') || lower.includes('gorom')) {
                    bnHint = `১. **সম্ভাব্য সমস্যা:** শুকিয়ে যাওয়া থার্মাল পেস্ট, ধুলোয় আটকে থাকা ফ্যান বা কুলিং সিস্টেমের ত্রুটি।\n২. **এখন করণীয়:**\n- ভেন্ট খোলা রাখুন এবং সার্ভিসিংয়ের আগে ভারী কাজ বন্ধ রাখুন।\n৩. **পরবর্তী ধাপ:** কুলিং ক্লিনিং ও থার্মাল রিপেস্ট সার্ভিসের জন্য রিকোয়েস্ট দিন।`;
                } else if (lower.includes('water') || lower.includes('liquid') || lower.includes('spill') || lower.includes('pani')) {
                    bnHint = `১. **সম্ভাব্য সমস্যা:** ভেতরে পানি ঢুকে মাদারবোর্ড লাইনে শর্ট বা ক্ষয় (corrosion) তৈরি হতে পারে।\n২. **এখন করণীয়:**\n- ডিভাইসটি এখনই পুরোপুরি বন্ধ রাখুন এবং ভুলেও চার্জারে লাগাবেন না।\n৩. **পরবর্তী ধাপ:** দ্রুত আল্ট্রাসনিক বোর্ড ক্লিনিংয়ের জন্য নিকটস্থ ওয়ার্কশপে যোগাযোগ করুন।`;
                }
                return { text: bnHint, repairability: null };
            }

            let hint = `1. **Likely issue:** Your ${catLabel} symptoms point to a hardware fault that needs physical bench testing to confirm.\n2. **What you can try now:**\n- Avoid forcing damaged ports or connectors and keep important data backed up if it powers on.\n3. **Recommended next step:** Submit a Repair Request on Meramot to compare estimates from verified workshops.`;
            if (hasImages && !text) {
                hint = `1. **Likely issue:** Your device photo was received, though visual analysis is temporarily unavailable right now.\n2. **What you can try now:**\n- Avoid powering on or charging the device if you see deep structural cracks, swelling, liquid stains, or burnt areas.\n3. **Recommended next step:** Describe what happened and the device model below, or post a Repair Request with your photo for technician inspection.`;
            } else if (isOledLineOrUpdate) {
                hint = `1. **Likely issue:** Vertical green/pink lines appearing without physical impact (often after a software update) are a known AMOLED display flex-bonding hardware defect — not cracked glass.\n2. **What you can try now:**\n- Factory resetting won't clear an AMOLED hardware line. Check whether the manufacturer offers a free screen replacement program if the frame is undamaged.\n3. **Recommended next step:** Request AMOLED replacement or laser flex-bonding estimates from verified Meramot workshops.`;
            } else if (lower.includes('screen') || lower.includes('display') || lower.includes('touch') || lower.includes('flicker') || lower.includes('broken') || lower.includes('crack') || lower.includes('shatter')) {
                hint = `1. **Likely issue:** Damaged ${catLabel} display/glass assembly or loose display flex cable from impact.\n2. **What you can try now:**\n- Avoid pressing on cracked glass or flickering areas and back up your data if the screen still responds.\n3. **Recommended next step:** Post a Repair Request on Meramot to compare verified display replacement quotes.`;
            } else if (lower.includes('battery') || lower.includes('drain') || lower.includes('charg')) {
                hint = `1. **Likely issue:** Degraded lithium-polymer cell or charging port / PMIC fault.\n2. **What you can try now:**\n- Check for debris gently and avoid forcing loose cables or overheating chargers.\n3. **Recommended next step:** Request battery replacement or charging-port estimates on Meramot.`;
            } else if (lower.includes('heat') || lower.includes('shut') || lower.includes('fan')) {
                hint = `1. **Likely issue:** Dried thermal paste, clogged heatsink fins, or cooling fan wear.\n2. **What you can try now:**\n- Keep vents clear and avoid heavy workloads until serviced.\n3. **Recommended next step:** Book a Cooling & Thermal Repaste inspection.`;
            } else if (lower.includes('water') || lower.includes('liquid') || lower.includes('spill')) {
                hint = `1. **Likely issue:** Liquid ingress and corrosion risk on motherboard rails.\n2. **What you can try now:**\n- Keep the device powered OFF immediately and do NOT plug in a charger.\n3. **Recommended next step:** Request urgent Ultrasonic Board Cleaning today.`;
            }
            return { text: hint, repairability: null };
        },

        requestDraftNow() {
            if (this.loading) return;
            this.userInput = 'Prepare a repair request draft for this issue and recommend the best nearby workshop.';
            this.sendMsg();
        },

        cancelPrompt(options = {}) {
            const { restoreDraft = true } = options;
            if (!this.loading && !this.abortController) return;

            const ctx = this.activeRequestContext;
            this.activeRequestSeq++;
            const controller = this.abortController;
            this.abortController = null;
            this.loading = false;
            this.activeRequestContext = null;

            if (controller) {
                try { controller.abort(); } catch (e) {}
            }

            if (ctx && ctx.chat && Array.isArray(ctx.chat.messages)) {
                const lastIdx = ctx.chat.messages.length - 1;
                if (lastIdx === ctx.userMsgIndex && ctx.chat.messages[lastIdx]?.role === 'user') {
                    ctx.chat.messages.splice(lastIdx, 1);
                }
                const hasUserMsgs = ctx.chat.messages.some(m => m && m.role === 'user');
                if (ctx.titleBefore && !hasUserMsgs) {
                    ctx.chat.title = ctx.titleBefore;
                }
                if (restoreDraft) {
                    if (!this.userInput.trim() && ctx.text) {
                        this.userInput = ctx.text;
                    }
                    if (this.pendingImages.length === 0 && Array.isArray(ctx.pendingImagesSnapshot) && ctx.pendingImagesSnapshot.length > 0) {
                        this.pendingImages = ctx.pendingImagesSnapshot;
                    }
                }
            }

            this.saveGuestStorage();
            if (restoreDraft) {
                this.$nextTick(() => {
                    this.$refs.chatTextarea?.focus();
                });
            }
        },

        async sendMsg() {
            const text = this.userInput.trim();
            const hasImages = this.pendingImages.length > 0;
            if ((!text && !hasImages) || this.loading) return;

            this.uploadError = '';
            const pendingImagesSnapshot = this.pendingImages.slice();
            const filesToSend = pendingImagesSnapshot.map(p => p.file);
            const localPreviews = pendingImagesSnapshot.map(p => p.dataUrl || p.previewUrl);

            let chat = this.activeChat;
            const titleBefore = chat.title;
            if (!this.categoryManuallySet || this.category === 'Auto') {
                const priorUserText = (chat.messages || []).filter(m => m && m.role === 'user').map(m => m.text).join(' ');
                const detected = this.inferCategoryFromText(text) || this.inferCategoryFromText(priorUserText);
                if (detected) {
                    this.category = detected;
                    chat.device_category = detected;
                }
            }
            if (!this.aiOnline) {
                chat.messages.push({ role: 'user', text, attachments: localPreviews });
                if (chat.title === 'New Chat' || chat.title === 'General Support') {
                    chat.title = this.makeTitle(chat.messages, chat.title);
                }
                chat.device_category = this.category;
                this.userInput = '';
                this.pendingImages = [];
                chat.messages.push({ role: 'assistant', text: this.pickOfflineBreakMessage() });
                this.saveGuestStorage();
                this.scrollToBottom();
                return;
            }
            const csrf = document.querySelector('meta[name=csrf-token]')?.getAttribute('content') || '';
            const reqSeq = ++this.activeRequestSeq;
            const controller = new AbortController();
            this.abortController = controller;

            const userMsgIndex = chat.messages.length;
            chat.messages.push({ role: 'user', text, attachments: localPreviews });
            if (chat.title === 'New Chat' || chat.title === 'General Support') {
                chat.title = this.makeTitle(chat.messages, chat.title);
            }
            chat.device_category = this.category;

            const historyPayload = chat.messages.slice(-20).map(m => ({
                role: m.role,
                text: m.text || '',
                has_images: Boolean(Array.isArray(m.attachments) && m.attachments.length > 0),
                has_draft: Boolean(m.repair_draft && m.repair_draft.ready),
                model_gate: m.model_gate || null
            }));
            this.userInput = '';
            this.pendingImages = [];
            this.loading = true;
            this.activeRequestContext = { seq: reqSeq, chat, userMsgIndex, text, pendingImagesSnapshot, titleBefore };
            this.saveGuestStorage();
            this.scrollToBottom();

            try {
                // Materialize persistent session for authenticated users on first message
                if (this.isLoggedIn && String(chat.id).startsWith('draft-chat')) {
                    try {
                        const initialTitle = text ? (text.length > 38 ? text.slice(0, 38) + '...' : text) : 'Device Photo Diagnostic';
                        const createRes = await fetch('/ai-consultant/sessions', {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': csrf
                            },
                            body: JSON.stringify({
                                title: initialTitle,
                                device_category: this.category
                            }),
                            signal: controller.signal
                        });
                        if (reqSeq !== this.activeRequestSeq || controller.signal.aborted) return;
                        if (createRes.ok) {
                            const created = await createRes.json();
                            if (reqSeq !== this.activeRequestSeq || controller.signal.aborted) return;
                            chat.id = created.id;
                            chat.title = created.title;
                            this.activeChatId = created.id;
                        }
                    } catch (e) {
                        if (e?.name === 'AbortError' || reqSeq !== this.activeRequestSeq || controller.signal.aborted) return;
                    }
                }

                let res;
                if (filesToSend.length > 0) {
                    const formData = new FormData();
                    formData.append('device_category', this.category);
                    formData.append('user_message', text);
                    formData.append('history', JSON.stringify(historyPayload));
                    if (this.userLat !== null && this.userLng !== null) {
                        formData.append('latitude', String(this.userLat));
                        formData.append('longitude', String(this.userLng));
                    }
                    if (this.isLoggedIn && Number.isInteger(Number(chat.id))) {
                        formData.append('session_id', String(Number(chat.id)));
                    }
                    filesToSend.forEach((f, idx) => formData.append('images[' + idx + ']', f));

                    res = await fetch('/ai-consultant/message', {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrf
                        },
                        body: formData,
                        signal: controller.signal
                    });
                } else {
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

                    res = await fetch('/ai-consultant/message', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrf
                        },
                        body: JSON.stringify(bodyPayload),
                        signal: controller.signal
                    });
                }
                if (reqSeq !== this.activeRequestSeq || controller.signal.aborted) return;

                const data = await res.json().catch(() => ({}));
                if (reqSeq !== this.activeRequestSeq || controller.signal.aborted) return;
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
                    if (Array.isArray(data.user_attachments) && data.user_attachments.length > 0 && chat.messages[userMsgIndex]) {
                        localPreviews.forEach(u => {
                            if (typeof u === 'string' && u.startsWith('blob:')) {
                                try { URL.revokeObjectURL(u); } catch (e) {}
                            }
                        });
                        chat.messages[userMsgIndex].attachments = data.user_attachments;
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
                    const persistedSearch = (data.store_search && typeof data.store_search === 'object')
                        ? { ...data.store_search, auto_navigate: false }
                        : null;
                    chat.messages.push({
                        role: 'assistant',
                        text: data.reply,
                        repairability: data.repairability || null,
                        repair_draft: data.repair_draft || null,
                        cost_estimate: data.cost_estimate || null,
                        model_gate: data.model_gate || null,
                        needs_location_permission: Boolean(data.needs_location_permission),
                        recommended_shops: Array.isArray(data.recommended_shops) ? data.recommended_shops : [],
                        matched_parts: Array.isArray(data.matched_parts) ? data.matched_parts : [],
                        store_search: persistedSearch,
                        assistant_action: data.assistant_action || null,
                        action_result: null
                    });
                    if (data.store_search && data.store_search.auto_navigate && data.store_search.url) {
                        this.saveGuestStorage();
                        const targetSearchUrl = this.safeUrl(data.store_search.url, '');
                        if (targetSearchUrl) {
                            setTimeout(() => { window.location.href = targetSearchUrl; }, 120);
                        }
                    }
                } else if (data && data.fallback_reply) {
                    chat.messages.push({
                        role: 'assistant',
                        text: data.fallback_reply,
                        repairability: data.repairability || null,
                        repair_draft: data.repair_draft || null,
                        cost_estimate: data.cost_estimate || null,
                        model_gate: data.model_gate || null,
                        needs_location_permission: Boolean(data.needs_location_permission),
                        recommended_shops: Array.isArray(data.recommended_shops) ? data.recommended_shops : [],
                        matched_parts: Array.isArray(data.matched_parts) ? data.matched_parts : [],
                        store_search: (data.store_search && typeof data.store_search === 'object')
                            ? { ...data.store_search, auto_navigate: false }
                            : null,
                        assistant_action: data.assistant_action || null,
                        action_result: null
                    });
                } else {
                    const userMsgs = (chat.messages || []).filter(m => m && m.role === 'user');
                    const priorUserText = userMsgs.slice(0, -1).map(m => m.text || '').join(' ');
                    const fb = this.buildFallbackResponse(text, hasImages, userMsgs.length, data, priorUserText);
                    chat.messages.push({
                        role: 'assistant',
                        text: fb.text,
                        repairability: fb.repairability || null
                    });
                }
            } catch (e) {
                if (e?.name === 'AbortError' || reqSeq !== this.activeRequestSeq || controller.signal.aborted) {
                    return;
                }
                const userMsgs = (chat.messages || []).filter(m => m && m.role === 'user');
                const priorUserText = userMsgs.slice(0, -1).map(m => m.text || '').join(' ');
                const fb = this.buildFallbackResponse(text, hasImages, userMsgs.length, null, priorUserText);
                chat.messages.push({
                    role: 'assistant',
                    text: fb.text,
                    repairability: fb.repairability || null
                });
            } finally {
                if (reqSeq === this.activeRequestSeq) {
                    this.loading = false;
                    this.abortController = null;
                    this.activeRequestContext = null;
                    this.saveGuestStorage();
                    this.scrollToBottom();
                }
            }
        },

        async executeAssistantAction(msgIdx, overrideActionType = null, extraPayload = {}, batchItemIdx = null) {
            const chat = this.activeChat;
            const msg = chat?.messages?.[msgIdx];
            if (!msg || !msg.assistant_action) return;

            const act = msg.assistant_action;
            const batchItem = (batchItemIdx !== null && Array.isArray(act.items)) ? act.items[batchItemIdx] : null;
            if (batchItem && (batchItem._busy || batchItem._result)) return;
            if (!batchItem && (msg._actionBusy || msg.action_result)) return;

            let actionType = overrideActionType || (batchItem ? batchItem.execute_action_type : act.execute_action_type);
            let payload = {};

            if (batchItem) {
                payload = { ...(batchItem.payload || {}), ...(extraPayload || {}) };
                if (batchItem.category === 'customer_inquiry' && batchItem.draft_reply !== undefined && !payload.message) {
                    payload.message = batchItem.draft_reply;
                }
            } else if (act.type === 'prepare_spare_part_order') {
                payload = {
                    spare_part_id: act.listing?.id,
                    spec_code: act.selected_spec_code || act.listing?.spec_code || null,
                    quantity: Number(act.quantity || 1),
                    include_installation: Boolean(act.include_installation),
                    delivery_method: act.delivery_method || 'COURIER',
                    delivery_type: act.delivery_type || 'REGULAR',
                    payment_method: act.payment_method || 'CASH',
                    contact_phone: act.contact_phone || '',
                    delivery_address: act.delivery_address || '',
                    area: act.area || '',
                    voucher_code: act.voucher_code || '',
                    ...extraPayload
                };
            } else if (act.type === 'prepare_repair_request') {
                payload = {
                    ...(act.draft || {}),
                    shop_id: act.target_shop?.id || null,
                    service_mode: act.service_mode || 'walk_in',
                    contact_phone: act.contact_phone || '',
                    pickup_address: act.pickup_address || '',
                    ...extraPayload
                };
            } else if (act.type === 'confirm_cancel_order') {
                payload = {
                    repair_request_id: act.order?.id,
                    reason: act.reason || '',
                    ...extraPayload
                };
            } else if (act.type === 'confirm_update_order') {
                payload = {
                    repair_request_id: act.order?.id,
                    contact_phone: act.updates?.contact_phone || '',
                    pickup_address: act.updates?.pickup_address || '',
                    notes: act.updates?.notes || '',
                    ...extraPayload
                };
            } else if (act.type === 'confirm_accept_bid') {
                payload = {
                    repair_request_id: act.order?.id,
                    bid_id: act.selected_bid?.id,
                    ...extraPayload
                };
            } else if (act.type === 'confirm_quote_response') {
                payload = {
                    repair_request_id: act.order?.id,
                    ...extraPayload
                };
            } else if (act.type === 'confirm_vendor_message') {
                payload = {
                    shop_id: act.shop?.id,
                    repair_request_id: act.repair_request_id || null,
                    subject: act.subject || 'Customer Inquiry',
                    message: act.message || '',
                    ...extraPayload
                };
            } else if (act.type === 'vendor_quote_draft') {
                payload = { ...(act.payload || {}), ...(extraPayload || {}) };
            } else {
                payload = { ...(extraPayload || {}) };
            }

            if (batchItem) {
                batchItem._busy = true;
                batchItem._error = '';
            } else {
                msg._actionBusy = true;
                msg._actionError = '';
            }

            const csrf = document.querySelector('meta[name=csrf-token]')?.getAttribute('content') || '';
            try {
                const res = await fetch('/ai-consultant/actions/execute', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrf
                    },
                    body: JSON.stringify({
                        action_type: actionType,
                        payload,
                        session_id: (this.isLoggedIn && Number.isInteger(Number(chat.id))) ? Number(chat.id) : null
                    })
                });
                const data = await res.json().catch(() => ({}));
                if (res.ok && (data.status === 'success' || data.ok)) {
                    if (batchItem) {
                        batchItem._result = data;
                    } else {
                        msg.action_result = data;
                    }
                    this.saveGuestStorage();
                    if (data.redirect_url) {
                        const safeRedirect = this.safeUrl(data.redirect_url, '');
                        if (safeRedirect) {
                            setTimeout(() => { window.location.href = safeRedirect; }, 180);
                        }
                    }
                } else {
                    const errText = data.message || 'Could not complete action.';
                    if (batchItem) batchItem._error = errText;
                    else msg._actionError = errText;
                }
            } catch (e) {
                if (batchItem) batchItem._error = 'Network error. Please try again.';
                else msg._actionError = 'Network error. Please try again.';
            } finally {
                if (batchItem) batchItem._busy = false;
                else msg._actionBusy = false;
            }
        },

        selectSparePartVariant(act) {
            if (!act || !Array.isArray(act.variant_options)) return;
            const found = act.variant_options.find(v => v.code === act.selected_spec_code);
            if (!found) return;
            act.listing = {
                ...(act.listing || {}),
                spec_code: found.code,
                spec_name: found.name,
                unit_price: Number(found.unit_price || 0),
                stock_quantity: Number(found.stock || 0)
            };
            if (Number(act.quantity || 1) > Number(found.stock || 1) && Number(found.stock || 0) > 0) {
                act.quantity = Number(found.stock);
            }
            this.recalcSparePartOrder(act);
        },

        recalcSparePartOrder(act) {
            if (!act || !act.listing) return;
            const stock = Math.max(1, Number(act.listing.stock_quantity || 100));
            const qty = Math.max(1, Math.min(stock, Number(act.quantity || 1)));
            act.quantity = qty;

            const maxInstallQty = Number(act.listing.max_install_qty || 3);
            if (qty > maxInstallQty && act.include_installation) {
                act.include_installation = false;
            }

            const canStorePickup = Boolean(act.listing.can_store_pickup);
            const canCourier = act.include_installation
                ? (act.listing.shop_supports_courier !== false)
                : (act.listing.can_courier !== false);
            if (!canCourier && act.delivery_method === 'COURIER' && canStorePickup) {
                act.delivery_method = 'IN_SHOP';
            } else if (!canStorePickup && act.delivery_method === 'IN_SHOP' && canCourier) {
                act.delivery_method = 'COURIER';
            }

            const unitPrice = Number(act.listing.unit_price || 0);
            const installPerUnit = (act.include_installation && act.listing.installation_mode === 'FIXED')
                ? Number(act.listing.installation_fee_per_unit || 0)
                : 0;
            const itemsSubtotal = Math.round((unitPrice + installPerUnit) * qty * 100) / 100;

            const isCourier = act.delivery_method === 'COURIER';
            if (!isCourier) {
                act.delivery_type = 'REGULAR';
            }
            const isExpress = isCourier && (act.delivery_type || 'REGULAR') === 'EXPRESS';
            let logisticsTotal = 0;
            if (isCourier) {
                if (act.include_installation) {
                    const legFee = isExpress
                        ? Number(act.listing.express_leg_fee || 75)
                        : Number(act.listing.regular_leg_fee || 40);
                    logisticsTotal = Math.round(legFee * 2 * 100) / 100;
                } else {
                    logisticsTotal = isExpress
                        ? Number(act.listing.express_delivery_fee || 150)
                        : Number(act.listing.regular_delivery_fee || 80);
                }
            }

            const ratePct = Number(act.listing.platform_fee_rate_pct || 0);
            const platformFee = itemsSubtotal > 0 ? Math.round(itemsSubtotal * (ratePct / 100) * 100) / 100 : 0;
            const discountAmount = Number(act.pricing?.discount_amount || 0);
            const totalPayable = Math.max(0, Math.round((itemsSubtotal + logisticsTotal + platformFee - discountAmount) * 100) / 100);

            act.pricing = {
                ...(act.pricing || {}),
                items_subtotal: itemsSubtotal,
                logistics_total: logisticsTotal,
                platform_fee: platformFee,
                total_payable: totalPayable
            };
        },

        quickPrompt(device, symptom) {
            if (this.loading) return;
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
    <div class="mb-4 sm:mb-5 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        <div class="flex items-center gap-3 min-w-0">
            <div class="h-11 w-11 sm:h-12 sm:w-12 rounded-lg bg-[var(--mint-100)] border border-[var(--border)] shadow-sm p-1.5 flex items-center justify-center shrink-0">
                <img src="/images/mistri-ai-avatar.png" alt="Mistri AI" class="h-full w-full object-contain">
            </div>
            <div class="min-w-0">
                <h1 class="text-xl sm:text-2xl md:text-3xl font-bold tracking-tight text-[var(--foreground)] leading-tight" data-i18n="ai_hw_consultant">
                    Mistri AI
                </h1>
                <p class="text-xs text-[var(--muted-foreground)] mt-0.5 line-clamp-2" data-i18n="ai_consultant_sub">
                    Diagnose hardware issues, match nearby verified workshops, and prepare your repair request draft.
                </p>
            </div>
        </div>
        <div class="flex items-center gap-2 self-start sm:self-center shrink-0">
            <button
                type="button"
                @click="historyOpen = !historyOpen"
                class="meramot-btn-secondary lg:hidden !px-3.5 !py-1.5 text-xs font-bold tabular-nums"
            >
                <i class="fa-solid fa-clock-rotate-left"></i>
                <span>History (<span x-text="sessions.length"></span>)</span>
            </button>
            <span
                :class="aiOnline ? 'bg-[var(--mint-100)] border-[var(--border)] text-[var(--accent-dark)]' : 'bg-rose-50 dark:bg-rose-950/50 border-rose-200 dark:border-rose-700/60 text-rose-800 dark:text-rose-200'"
                :title="aiOnline ? 'Mistri AI is ready' : (aiLocalResetTime ? 'Estimated return around ' + aiLocalResetTime : 'Token limit reached')"
                class="rounded-full border px-3 py-1.5 text-xs font-bold flex items-center gap-2 transition-colors whitespace-nowrap"
            >
                <span :class="aiOnline ? 'bg-emerald-600 dark:bg-emerald-400' : 'bg-rose-500'" class="h-2 w-2 rounded-full shrink-0"></span>
                <span x-text="aiOnline ? 'Mistri AI Online' : (aiEtaText ? 'Mistri AI Offline • Back in ' + aiEtaText : 'Mistri AI Offline')">Mistri AI Online</span>
            </span>
        </div>
    </div>

    <div class="grid grid-cols-1 gap-4 sm:gap-5 lg:grid-cols-[240px_minmax(0,1fr)_280px] items-start min-w-0">

        <!-- Mobile Slide-Over Backdrop (< lg) -->
        <div
            x-show="historyOpen"
            x-cloak
            @click="historyOpen = false"
            class="fixed inset-0 z-[135] bg-black/50 backdrop-blur-[1px] lg:hidden"
        ></div>

        <!-- Column 1: Persistent Multi-Session History Sidebar (Slide-over drawer on mobile, sticky column on lg+) -->
        <aside
            :class="historyOpen ? 'translate-x-0' : '-translate-x-full lg:translate-x-0'"
            class="fixed inset-y-0 left-0 z-[140] w-72 max-w-[82vw] overflow-y-auto bg-[var(--card)] border-r border-[var(--border)] p-4 shadow-2xl transition-transform duration-200 ease-out lg:static lg:z-auto lg:w-auto lg:max-w-none lg:rounded-[22px] lg:border lg:p-3.5 lg:shadow-sm lg:sticky lg:top-24 space-y-3"
        >
            <div class="flex items-center justify-between gap-2 lg:hidden pb-2 border-b border-[var(--border)]">
                <span class="text-xs font-bold uppercase tracking-wider text-[var(--muted-foreground)]">Chat Sessions</span>
                <button
                    type="button"
                    @click="historyOpen = false"
                    aria-label="Close session drawer"
                    class="h-7 w-7 rounded-full border border-[var(--border)] bg-[var(--mint-100)] text-xs font-bold text-[var(--foreground)] flex items-center justify-center"
                >✕</button>
            </div>
            <button
                type="button"
                @click="createNewChat()"
                class="meramot-btn-primary w-full !py-2 text-xs font-bold"
            >
                <i class="fa-solid fa-plus text-[10px]"></i>
                <span>New Chat</span>
            </button>

            <p x-show="historyError" x-cloak x-text="historyError" class="text-[11px] text-rose-700 dark:text-rose-400 font-semibold"></p>

            <div class="space-y-1.5 max-h-[65vh] lg:max-h-[480px] overflow-y-auto pr-0.5">
                <template x-for="sess in sessions" :key="sess.id">
                    <div
                        :class="String(sess.id) === String(activeChatId)
                            ? 'bg-[var(--mint-200)] border-[var(--accent-dark)]/40 text-[var(--foreground)]'
                            : 'bg-[var(--mint-100)]/60 border-[var(--border)]/60 text-[var(--muted-foreground)] hover:bg-[var(--mint-100)]'"
                        class="group flex items-center justify-between gap-2 rounded-md border px-2.5 py-2 transition cursor-pointer"
                        @click="selectSession(sess.id)"
                    >
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-xs font-bold text-[var(--foreground)]" x-text="sess.title || 'New Chat'"></p>
                            <p class="text-[10px] text-[var(--muted-foreground)] tabular-nums" x-text="(sess.messages?.length || 1) + ' message(s)'"></p>
                        </div>
                        <button
                            type="button"
                            @click.stop="deleteSession(sess.id)"
                            title="Delete chat"
                            aria-label="Delete chat"
                            class="opacity-70 hover:opacity-100 text-rose-700 dark:text-rose-400 px-1.5 py-0.5 rounded hover:bg-rose-100 transition text-[11px]"
                        >
                            <i class="fa-regular fa-trash-can"></i>
                        </button>
                    </div>
                </template>
            </div>
        </aside>

        <!-- Column 2: Interactive Multi-Turn Mistri AI Chat Card -->
        <div
            @dragenter.prevent="handleDragEnter()"
            @dragover.prevent="isDragging = true"
            @dragleave.prevent="handleDragLeave()"
            @drop.prevent="handleDrop($event)"
            class="meramot-panel relative min-w-0 max-w-full flex flex-col h-[calc(100dvh-10.25rem)] min-h-[430px] md:h-[640px] overflow-hidden"
        >
            <!-- Drag & Drop Overlay -->
            <div
                x-show="isDragging"
                x-cloak
                class="absolute inset-0 z-30 bg-[var(--mint-100)]/90 dark:bg-[#0f1c14]/90 backdrop-blur-[2px] border-2 border-dashed border-[var(--accent-dark)] rounded-lg flex flex-col items-center justify-center gap-2 pointer-events-none"
            >
                <div class="h-12 w-12 rounded-lg bg-[var(--mint-200)] border border-[var(--border)] flex items-center justify-center text-[var(--accent-dark)] text-xl">
                    <i class="fa-regular fa-images"></i>
                </div>
                <p class="text-sm font-bold text-[var(--foreground)]">Drop up to 3 device photos</p>
                <p class="text-xs text-[var(--muted-foreground)]">JPG, PNG, WebP, or GIF (max 10 MB each)</p>
            </div>

            <!-- Chat Control Bar -->
            <div class="p-3 sm:p-3.5 border-b border-[var(--border)] bg-[var(--mint-100)] flex flex-wrap items-center justify-between gap-2 text-xs min-w-0 max-w-full">
                <div class="flex flex-wrap items-center gap-2 min-w-0 max-w-full">
                    <span class="font-bold text-[var(--foreground)] shrink-0" data-i18n="device_category_label">Device Category:</span>
                    <select x-model="category" @change="onCategoryManualChange()" class="min-w-0 max-w-full rounded-md border border-[var(--border)] bg-[var(--card)] text-xs py-1.5 px-3 font-semibold text-[var(--foreground)] outline-none">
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
                        class="meramot-btn-secondary !px-3 !py-1.5 text-[11px] font-semibold"
                        title="Share location to rank nearby workshops accurately"
                    >
                        <i class="fa-solid fa-location-dot text-[var(--accent-dark)]"></i>
                        <span x-text="locationStatus === 'ready' ? 'Location active' : (locationStatus === 'locating' ? 'Locating...' : 'Use my location')"></span>
                    </button>
                </div>
                <div class="flex flex-wrap items-center gap-2 min-w-0 max-w-full">
                    <button
                        type="button"
                        x-show="latestDraft()"
                        x-cloak
                        @click="viewingDraft = latestDraft()"
                        class="meramot-btn-secondary !px-3 !py-1.5 text-[11px] font-bold"
                    >
                        <i class="fa-regular fa-eye text-[var(--accent-dark)]"></i>
                        <span>View Draft</span>
                    </button>
                    <button
                        type="button"
                        x-show="(activeChat.messages || []).some(m => m.role === 'user')"
                        x-cloak
                        @click="requestDraftNow()"
                        :disabled="loading"
                        class="meramot-btn-secondary !px-3 !py-1.5 text-[11px] font-bold text-[var(--accent-dark)]"
                        x-text="latestDraft() ? 'Refresh Draft' : 'Prepare Draft'"
                    >
                        Prepare Draft
                    </button>
                    <a
                        :href="buildDraftUrl(latestDraft(), null)"
                        @click.prevent="openDraftForm(latestDraft(), null)"
                        class="meramot-btn-primary !px-3.5 !py-1.5 text-[11px] font-bold cursor-pointer"
                        data-i18n="post_repair_request_arrow"
                    >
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
                                    ? 'bg-[var(--mint-100)] text-[var(--foreground)] border border-[var(--border)] rounded-2xl rounded-tl-none shadow-sm'
                                    : 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] rounded-2xl rounded-tr-none shadow-sm'"
                                class="max-w-[85%] sm:max-w-lg px-4 py-3 leading-relaxed break-words min-w-0"
                            >
                                <div class="text-[10px] font-bold opacity-75 mb-1 flex items-center gap-1.5">
                                    <template x-if="m.role !== 'assistant'">
                                        <i class="fa-solid fa-user"></i>
                                    </template>
                                    <span x-text="m.role === 'assistant' ? 'Mistri AI' : 'You'"></span>
                                </div>
                                <template x-if="m.attachments && m.attachments.length > 0">
                                    <div class="mb-2 flex flex-wrap gap-2">
                                        <template x-for="(imgSrc, aIdx) in m.attachments" :key="aIdx">
                                            <button
                                                type="button"
                                                @click="openLightbox(imgSrc)"
                                                class="group relative block h-20 w-20 rounded-lg overflow-hidden border border-white/25 dark:border-black/25 bg-black/10 focus:outline-none focus:ring-2 focus:ring-emerald-400"
                                                title="Click to inspect photo"
                                                aria-label="Inspect attached device photo"
                                            >
                                                <img :src="safeImgSrc(imgSrc)" alt="Attached device photo" class="h-full w-full object-cover group-hover:scale-105 transition">
                                            </button>
                                        </template>
                                    </div>
                                </template>
                                <template x-if="m.text && String(m.text).trim() !== ''">
                                    <div
                                        x-html="formatMessageHtml(m.text)"
                                        :style="messageFontStyle(m)"
                                        class="space-y-0.5"
                                    ></div>
                                </template>
                            </div>
                        </div>

                        <!-- Matching Spare Parts & Pre-Filled Store Search Card -->
                        <template x-if="m.role === 'assistant' && ((m.matched_parts && m.matched_parts.length > 0) || m.store_search)">
                            <div class="w-full max-w-full sm:max-w-xl sm:ml-10 meramot-console-tile p-3.5 space-y-2.5">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <span class="text-[11px] font-bold text-[var(--accent-dark)] flex items-center gap-1.5">
                                        <i class="fa-solid fa-microchip"></i>
                                        <span>Meramot Spare Parts Store</span>
                                    </span>
                                    <template x-if="m.store_search && m.store_search.url">
                                        <a
                                            :href="safeUrl(m.store_search.url, '/spare-parts')"
                                            class="meramot-btn-primary !px-3.5 !py-1.5 text-[11px] font-bold"
                                        >
                                            <span>Browse Store Listings</span>
                                            <i class="fa-solid fa-arrow-right text-[10px]"></i>
                                        </a>
                                    </template>
                                </div>
                                <template x-if="m.matched_parts && m.matched_parts.length > 0">
                                    <div class="space-y-1.5">
                                        <template x-for="part in m.matched_parts" :key="part.id">
                                            <div class="meramot-inset px-2.5 py-2 flex flex-wrap sm:flex-nowrap items-center justify-between gap-2 text-[11px]">
                                                <div class="min-w-0">
                                                    <div class="font-bold text-[var(--foreground)] truncate" x-text="part.title"></div>
                                                    <div class="text-[10px] text-[var(--muted-foreground)]">
                                                        <span x-text="part.shop_name"></span>
                                                        <span x-show="part.shop_rating > 0" x-text="' • ' + Number(part.shop_rating).toFixed(1) + '★'"></span>
                                                        <span x-text="' • Stock: ' + (part.stock_quantity || 0)"></span>
                                                    </div>
                                                </div>
                                                <div class="flex items-center gap-2 shrink-0">
                                                    <span class="font-bold text-[var(--accent-dark)] tabular-nums" x-text="'৳' + Number(part.price || part.effective_price || 0).toLocaleString()"></span>
                                                    <a :href="safeUrl(part.url, '/spare-parts')" class="meramot-btn-secondary !px-2.5 !py-1 text-[10px] font-bold">View</a>
                                                </div>
                                            </div>
                                        </template>
                                    </div>
                                </template>
                            </div>
                        </template>

                        <!-- Human-in-the-Loop Interactive System Action Card -->
                        <template x-if="m.role === 'assistant' && m.assistant_action && m.assistant_action.type !== 'notice'">
                            <div class="w-full max-w-full sm:max-w-xl sm:ml-10 meramot-console-tile p-3.5 space-y-3 text-xs">
                                <!-- Guest Auth Required -->
                                <template x-if="m.assistant_action.type === 'auth_required'">
                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                        <span class="font-semibold text-[var(--foreground)]">Sign in required to proceed.</span>
                                        <div class="flex flex-wrap items-center gap-2 min-w-0 max-w-full">
                                            <a :href="safeUrl(m.assistant_action.register_url, '/register')" class="meramot-btn-secondary !px-3 !py-1.5 text-[11px] font-bold">Create Account</a>
                                            <a :href="safeUrl(m.assistant_action.login_url, '/login')" class="meramot-btn-primary !px-3.5 !py-1.5 text-[11px] font-bold">Sign In</a>
                                        </div>
                                    </div>
                                </template>

                                <!-- Orders List -->
                                <template x-if="m.assistant_action.type === 'orders_list'">
                                    <div class="space-y-2">
                                        <div class="font-bold text-[var(--accent-dark)]">Your Orders</div>
                                        <template x-for="ord in (m.assistant_action.orders || [])" :key="ord.id">
                                            <div class="meramot-inset p-2.5 flex items-center justify-between gap-2 text-[11px]">
                                                <div class="min-w-0">
                                                    <div class="font-bold text-[var(--foreground)] truncate" x-text="'#' + ord.id + ' • ' + ord.title"></div>
                                                    <div class="text-[10px] text-[var(--muted-foreground)]">
                                                        <span class="font-semibold" x-text="ord.status"></span>
                                                        <span x-text="' • ' + ord.shop_name"></span>
                                                        <span x-show="ord.total_payable > 0" x-text="' • ৳' + Number(ord.total_payable).toLocaleString()"></span>
                                                        <span x-show="ord.active_bids_count > 0" class="text-emerald-700 dark:text-emerald-400 font-bold" x-text="' • ' + ord.active_bids_count + ' bid(s)'"></span>
                                                    </div>
                                                </div>
                                                <a :href="safeUrl(ord.track_url, '/requests')" class="meramot-btn-secondary shrink-0 !px-2.5 !py-1 text-[10px] font-bold text-[var(--accent-dark)]">Track &rarr;</a>
                                            </div>
                                        </template>
                                    </div>
                                </template>

                                <!-- Prepare Spare Part Direct Order -->
                                <template x-if="m.assistant_action.type === 'prepare_spare_part_order'">
                                    <div class="space-y-2.5">
                                        <div class="flex flex-wrap items-center justify-between gap-2">
                                            <span class="font-bold text-[var(--accent-dark)]">Order Summary</span>
                                            <span class="font-bold text-sm text-[var(--accent-dark)]" x-text="'৳' + Number(m.assistant_action.pricing?.total_payable || 0).toLocaleString()"></span>
                                        </div>
                                        <div class="rounded-lg bg-[var(--mint-100)]/60 border border-[var(--border)] p-2.5 text-[11px] space-y-1">
                                            <div class="font-bold text-[var(--foreground)]" x-text="m.assistant_action.listing?.title"></div>
                                            <div class="text-[var(--muted-foreground)]" x-text="m.assistant_action.listing?.shop_name + ' • ৳' + Number(m.assistant_action.listing?.unit_price || 0).toLocaleString() + '/unit'"></div>
                                            <div x-show="m.assistant_action.voucher_code" class="text-emerald-700 font-semibold" x-text="'Voucher applied: ' + m.assistant_action.voucher_code"></div>
                                        </div>
                                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 text-[11px]">
                                            <template x-if="Array.isArray(m.assistant_action.variant_options) && m.assistant_action.variant_options.length > 1">
                                                <div class="sm:col-span-2">
                                                    <label class="block text-[10px] font-bold text-[var(--muted-foreground)] mb-0.5" x-text="m.assistant_action.listing?.spec_label || 'Variant'"></label>
                                                    <select x-model="m.assistant_action.selected_spec_code" @change="selectSparePartVariant(m.assistant_action)" :disabled="Boolean(m.action_result)" class="w-full rounded-lg border border-[var(--border)] bg-[var(--card)] px-2.5 py-1.5 text-xs outline-none">
                                                        <template x-for="opt in m.assistant_action.variant_options" :key="opt.code">
                                                            <option :value="opt.code" :disabled="Number(opt.stock || 0) <= 0" :selected="opt.code === m.assistant_action.selected_spec_code" x-text="opt.name + ' — ৳' + Number(opt.unit_price).toLocaleString() + (Number(opt.stock || 0) > 0 ? (' (' + opt.stock + ' in stock)') : ' (Out of stock)')"></option>
                                                        </template>
                                                    </select>
                                                </div>
                                            </template>
                                            <div>
                                                <label class="block text-[10px] font-bold text-[var(--muted-foreground)] mb-0.5">Quantity</label>
                                                <input type="number" min="1" :max="m.assistant_action.listing?.stock_quantity || 10" x-model.number="m.assistant_action.quantity" @input="recalcSparePartOrder(m.assistant_action)" @change="recalcSparePartOrder(m.assistant_action)" :disabled="Boolean(m.action_result)" class="w-full rounded-lg border border-[var(--border)] bg-[var(--card)] px-2.5 py-1.5 text-xs outline-none">
                                            </div>
                                            <div>
                                                <label class="block text-[10px] font-bold text-[var(--muted-foreground)] mb-0.5">Delivery Method</label>
                                                <select x-model="m.assistant_action.delivery_method" @change="recalcSparePartOrder(m.assistant_action)" :disabled="Boolean(m.action_result)" class="w-full rounded-lg border border-[var(--border)] bg-[var(--card)] px-2.5 py-1.5 text-xs outline-none">
                                                    <template x-if="m.assistant_action.include_installation ? (m.assistant_action.listing?.shop_supports_courier !== false) : (m.assistant_action.listing?.can_courier !== false)">
                                                        <option value="COURIER" :selected="m.assistant_action.delivery_method === 'COURIER'">Courier Delivery</option>
                                                    </template>
                                                    <template x-if="m.assistant_action.listing?.can_store_pickup">
                                                        <option value="IN_SHOP" :selected="m.assistant_action.delivery_method === 'IN_SHOP'" x-text="m.assistant_action.include_installation ? 'Walk-in at Workshop (৳0)' : 'Pick up at Store (৳0)'"></option>
                                                    </template>
                                                </select>
                                            </div>
                                            <div>
                                                <label class="block text-[10px] font-bold text-[var(--muted-foreground)] mb-0.5">Payment Method</label>
                                                <select x-model="m.assistant_action.payment_method" :disabled="Boolean(m.action_result)" class="w-full rounded-lg border border-[var(--border)] bg-[var(--card)] px-2.5 py-1.5 text-xs outline-none">
                                                    <option value="CASH" :selected="(m.assistant_action.payment_method || 'CASH') === 'CASH'" x-text="m.assistant_action.delivery_method === 'COURIER' ? 'Cash on Delivery' : (m.assistant_action.include_installation ? 'Pay at Workshop' : 'Pay at Store')"></option>
                                                    <option value="BKASH" :selected="m.assistant_action.payment_method === 'BKASH'">bKash</option>
                                                    <option value="CARD" :selected="m.assistant_action.payment_method === 'CARD'">Card</option>
                                                </select>
                                            </div>
                                            <template x-if="m.assistant_action.delivery_method === 'COURIER'">
                                                <div>
                                                    <label class="block text-[10px] font-bold text-[var(--muted-foreground)] mb-0.5">Delivery Speed</label>
                                                    <select x-model="m.assistant_action.delivery_type" @change="recalcSparePartOrder(m.assistant_action)" :disabled="Boolean(m.action_result)" class="w-full rounded-lg border border-[var(--border)] bg-[var(--card)] px-2.5 py-1.5 text-xs outline-none">
                                                        <option value="REGULAR" :selected="(m.assistant_action.delivery_type || 'REGULAR') === 'REGULAR'">Regular</option>
                                                        <option value="EXPRESS" :selected="m.assistant_action.delivery_type === 'EXPRESS'">Express</option>
                                                    </select>
                                                </div>
                                            </template>
                                            <div>
                                                <label class="block text-[10px] font-bold text-[var(--muted-foreground)] mb-0.5">Contact Phone *</label>
                                                <input type="text" x-model="m.assistant_action.contact_phone" placeholder="01XXXXXXXXX" :disabled="Boolean(m.action_result)" class="w-full rounded-lg border border-[var(--border)] bg-[var(--card)] px-2.5 py-1.5 text-xs outline-none">
                                            </div>
                                            <div x-show="m.assistant_action.delivery_method === 'COURIER'">
                                                <label class="block text-[10px] font-bold text-[var(--muted-foreground)] mb-0.5">Delivery Address *</label>
                                                <input type="text" x-model="m.assistant_action.delivery_address" placeholder="House, Road, Area" :disabled="Boolean(m.action_result)" class="w-full rounded-lg border border-[var(--border)] bg-[var(--card)] px-2.5 py-1.5 text-xs outline-none">
                                            </div>
                                        </div>
                                        <template x-if="m.assistant_action.listing?.installation_eligible">
                                            <label class="flex items-center gap-2 text-[11px] font-semibold text-[var(--foreground)] cursor-pointer">
                                                <input type="checkbox" x-model="m.assistant_action.include_installation" @change="recalcSparePartOrder(m.assistant_action)" :disabled="Boolean(m.action_result) || Number(m.assistant_action.quantity || 1) > Number(m.assistant_action.listing?.max_install_qty || 3)" class="rounded border-[var(--border)]">
                                                <span x-text="Number(m.assistant_action.quantity || 1) > Number(m.assistant_action.listing?.max_install_qty || 3) ? ('Installation unavailable above ' + (m.assistant_action.listing?.max_install_qty || 3) + ' units') : (m.assistant_action.listing?.installation_mode === 'FIXED' ? ('Include Workshop Installation (+৳' + m.assistant_action.listing?.installation_fee_per_unit + '/unit)') : 'Request Workshop Installation Quote')"></span>
                                            </label>
                                        </template>
                                        <template x-if="!m.action_result">
                                            <div class="flex flex-wrap gap-2 pt-1">
                                                <button type="button" @click="executeAssistantAction(idx)" :disabled="Boolean(m._actionBusy)" class="meramot-btn-primary !px-3.5 !py-2 text-[11px] font-bold">
                                                    <span x-text="m._actionBusy ? 'Placing...' : (m.assistant_action.confirm_label || 'Confirm & Place Order')"></span>
                                                </button>
                                                <button type="button" @click="executeAssistantAction(idx, m.assistant_action.secondary_action_type || 'customer_add_to_cart')" :disabled="Boolean(m._actionBusy)" class="meramot-btn-secondary !px-3 !py-2 text-[11px] font-bold">
                                                    Add to Cart &amp; Checkout
                                                </button>
                                            </div>
                                        </template>
                                    </div>
                                </template>

                                <!-- Prepare Direct Repair Request -->
                                <template x-if="m.assistant_action.type === 'prepare_repair_request'">
                                    <div class="space-y-2.5">
                                        <div class="font-bold text-[var(--accent-dark)]" x-text="'Repair Request: ' + (m.assistant_action.draft?.brand || '') + ' ' + (m.assistant_action.draft?.model_name || '')"></div>
                                        <div class="text-[11px] text-[var(--muted-foreground)]" x-text="(m.assistant_action.draft?.issue_title || '') + (m.assistant_action.target_shop ? (' • Target: ' + m.assistant_action.target_shop.name) : ' • Open Market Bidding')"></div>
                                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 text-[11px]">
                                            <div>
                                                <label class="block text-[10px] font-bold text-[var(--muted-foreground)] mb-0.5">Service Mode</label>
                                                <select x-model="m.assistant_action.service_mode" :disabled="Boolean(m.action_result)" class="w-full rounded-lg border border-[var(--border)] bg-[var(--card)] px-2.5 py-1.5 text-xs outline-none">
                                                    <option value="walk_in">Walk-in / In-Shop</option>
                                                    <option value="pickup_dropoff">Courier Pickup &amp; Return</option>
                                                </select>
                                            </div>
                                            <div>
                                                <label class="block text-[10px] font-bold text-[var(--muted-foreground)] mb-0.5">Contact Phone *</label>
                                                <input type="text" x-model="m.assistant_action.contact_phone" placeholder="01XXXXXXXXX" :disabled="Boolean(m.action_result)" class="w-full rounded-lg border border-[var(--border)] bg-[var(--card)] px-2.5 py-1.5 text-xs outline-none">
                                            </div>
                                            <div x-show="m.assistant_action.service_mode === 'pickup_dropoff'" class="sm:col-span-2">
                                                <label class="block text-[10px] font-bold text-[var(--muted-foreground)] mb-0.5">Pickup Address *</label>
                                                <input type="text" x-model="m.assistant_action.pickup_address" placeholder="House, Road, Area" :disabled="Boolean(m.action_result)" class="w-full rounded-lg border border-[var(--border)] bg-[var(--card)] px-2.5 py-1.5 text-xs outline-none">
                                            </div>
                                        </div>
                                        <template x-if="!m.action_result">
                                            <button type="button" @click="executeAssistantAction(idx)" :disabled="Boolean(m._actionBusy)" class="meramot-btn-primary !px-3.5 !py-2 text-[11px] font-bold">
                                                <span x-text="m._actionBusy ? 'Submitting...' : (m.assistant_action.confirm_label || 'Confirm & Post Repair Request')"></span>
                                            </button>
                                        </template>
                                    </div>
                                </template>

                                <!-- Confirm Cancel Order -->
                                <template x-if="m.assistant_action.type === 'confirm_cancel_order'">
                                    <div class="space-y-2">
                                        <div class="font-bold text-rose-700 dark:text-rose-400" x-text="'Cancel Order #' + (m.assistant_action.order?.id || '') + ' • ' + (m.assistant_action.order?.title || '')"></div>
                                        <input type="text" x-model="m.assistant_action.reason" placeholder="Cancellation reason (optional)" :disabled="Boolean(m.action_result)" class="meramot-input !py-1.5 !text-xs">
                                        <template x-if="!m.action_result">
                                            <button type="button" @click="executeAssistantAction(idx)" :disabled="Boolean(m._actionBusy)" class="meramot-btn-primary !bg-rose-600 hover:!bg-rose-700 !text-white !px-3.5 !py-2 text-[11px] font-bold">
                                                <span x-text="m._actionBusy ? 'Cancelling...' : (m.assistant_action.confirm_label || 'Confirm Cancellation')"></span>
                                            </button>
                                        </template>
                                    </div>
                                </template>

                                <!-- Confirm Update Order -->
                                <template x-if="m.assistant_action.type === 'confirm_update_order'">
                                    <div class="space-y-2">
                                        <div class="font-bold text-[var(--accent-dark)]" x-text="'Update Order #' + (m.assistant_action.order?.id || '')"></div>
                                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 text-[11px]">
                                            <input type="text" x-model="m.assistant_action.updates.contact_phone" placeholder="Contact Phone" :disabled="Boolean(m.action_result)" class="meramot-input !py-1.5 !text-xs">
                                            <input type="text" x-model="m.assistant_action.updates.pickup_address" placeholder="Pickup / Delivery Address" :disabled="Boolean(m.action_result)" class="meramot-input !py-1.5 !text-xs">
                                            <input type="text" x-model="m.assistant_action.updates.notes" placeholder="Order Note / Instructions" :disabled="Boolean(m.action_result)" class="sm:col-span-2 meramot-input !py-1.5 !text-xs">
                                        </div>
                                        <template x-if="!m.action_result">
                                            <button type="button" @click="executeAssistantAction(idx)" :disabled="Boolean(m._actionBusy)" class="meramot-btn-primary !px-3.5 !py-2 text-[11px] font-bold">Save Order Update</button>
                                        </template>
                                    </div>
                                </template>

                                <!-- Confirm Accept Bid -->
                                <template x-if="m.assistant_action.type === 'confirm_accept_bid'">
                                    <div class="space-y-2">
                                        <div class="font-bold text-[var(--accent-dark)]" x-text="'Accept Bid for #' + (m.assistant_action.order?.id || '')"></div>
                                        <div class="meramot-inset p-2.5 text-[11px]">
                                            <div class="font-bold" x-text="m.assistant_action.selected_bid?.shop_name + ' • ৳' + Number(m.assistant_action.selected_bid?.proposed_cost || 0).toLocaleString()"></div>
                                            <div class="text-[var(--muted-foreground)]" x-text="(m.assistant_action.selected_bid?.warranty_summary || '') + ' • ' + (m.assistant_action.selected_bid?.estimated_days || 2) + 'd'"></div>
                                        </div>
                                        <template x-if="!m.action_result">
                                            <button type="button" @click="executeAssistantAction(idx)" :disabled="Boolean(m._actionBusy)" class="meramot-btn-primary !px-3.5 !py-2 text-[11px] font-bold">Confirm &amp; Accept Bid</button>
                                        </template>
                                    </div>
                                </template>

                                <!-- Confirm Quote Response -->
                                <template x-if="m.assistant_action.type === 'confirm_quote_response'">
                                    <div class="space-y-2">
                                        <div class="font-bold text-[var(--accent-dark)]" x-text="'Order #' + (m.assistant_action.order?.id || '') + ' • ' + (m.assistant_action.order?.shop_name || '')"></div>
                                        <template x-if="!m.action_result">
                                            <div class="flex flex-wrap gap-2">
                                                <button x-show="m.assistant_action.primary_label" type="button" @click="executeAssistantAction(idx, null, { decision: m.assistant_action.primary_decision })" :disabled="Boolean(m._actionBusy)" class="meramot-btn-primary !px-3.5 !py-2 text-[11px] font-bold" x-text="m.assistant_action.primary_label"></button>
                                                <button type="button" @click="executeAssistantAction(idx, null, { decision: m.assistant_action.secondary_decision })" :disabled="Boolean(m._actionBusy)" class="meramot-btn-secondary !px-3 !py-2 text-[11px] font-bold" x-text="m.assistant_action.secondary_label"></button>
                                            </div>
                                        </template>
                                    </div>
                                </template>

                                <!-- Confirm Vendor Message -->
                                <template x-if="m.assistant_action.type === 'confirm_vendor_message'">
                                    <div class="space-y-2">
                                        <div class="font-bold text-[var(--accent-dark)]" x-text="'Message ' + (m.assistant_action.shop?.name || 'Workshop')"></div>
                                        <input type="text" x-model="m.assistant_action.subject" placeholder="Subject" :disabled="Boolean(m.action_result)" class="meramot-input !py-1.5 !text-xs">
                                        <textarea rows="2" x-model="m.assistant_action.message" :disabled="Boolean(m.action_result)" class="meramot-input !py-1.5 !text-xs"></textarea>
                                        <div x-show="m.assistant_action.offline_catalog_brief" class="meramot-inset px-2.5 py-1.5 text-[10px] text-[var(--muted-foreground)]" x-text="m.assistant_action.offline_catalog_brief"></div>
                                        <template x-if="!m.action_result">
                                            <button type="button" @click="executeAssistantAction(idx)" :disabled="Boolean(m._actionBusy)" class="meramot-btn-primary !px-3.5 !py-2 text-[11px] font-bold">Send Message to Vendor</button>
                                        </template>
                                    </div>
                                </template>

                                <!-- Vendor Replies -->
                                <template x-if="m.assistant_action.type === 'vendor_replies'">
                                    <div class="space-y-2">
                                        <div class="flex items-center justify-between">
                                            <span class="font-bold text-[var(--accent-dark)]">Vendor Messages</span>
                                            <a href="/support" class="text-[11px] font-bold text-[var(--accent-dark)] hover:underline">Open Support &rarr;</a>
                                        </div>
                                        <template x-for="tk in (m.assistant_action.tickets || [])" :key="tk.id">
                                            <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-100)]/50 p-2.5 text-[11px] space-y-1">
                                                <div class="font-bold text-[var(--foreground)]" x-text="tk.shop_name + ' • ' + tk.subject"></div>
                                                <div class="text-[var(--muted-foreground)]" x-text="tk.vendor_replied ? ('Reply: ' + tk.latest_reply) : 'Awaiting vendor reply...'"></div>
                                            </div>
                                        </template>
                                    </div>
                                </template>

                                <!-- Vendor Single Quote Draft -->
                                <template x-if="m.assistant_action.type === 'vendor_quote_draft'">
                                    <div class="space-y-2">
                                        <div class="flex items-center justify-between">
                                            <span class="font-bold text-[var(--accent-dark)]">AI Drafted Vendor Quote</span>
                                            <span class="font-bold text-sm text-[var(--accent-dark)]" x-text="'৳' + Number(m.assistant_action.quote?.total_amount || 0).toLocaleString()"></span>
                                        </div>
                                        <div class="text-[11px] text-[var(--muted-foreground)]" x-text="m.assistant_action.quote?.clean_customer_summary"></div>
                                        <template x-if="!m.action_result && m.assistant_action.requires_manual_click">
                                            <button type="button" @click="executeAssistantAction(idx)" :disabled="Boolean(m._actionBusy)" class="meramot-btn-primary !px-3.5 !py-2 text-[11px] font-bold" x-text="m.assistant_action.confirm_label || 'Send Quote to Customer'"></button>
                                        </template>
                                    </div>
                                </template>

                                <!-- Vendor Multi-Order Simultaneous Queue -->
                                <template x-if="m.assistant_action.type === 'vendor_batch_queue'">
                                    <div class="space-y-2.5">
                                        <div class="flex items-center justify-between">
                                            <span class="font-bold text-[var(--accent-dark)]" x-text="'Pending Queue (' + (m.assistant_action.total_prepared || 0) + ')'"></span>
                                            <a href="/vendor/dashboard" class="text-[11px] font-bold text-[var(--accent-dark)] hover:underline">Open Dashboard &rarr;</a>
                                        </div>
                                        <template x-for="(bItem, bIdx) in (m.assistant_action.items || [])" :key="bItem.id">
                                            <div class="meramot-inset p-2.5 space-y-1.5 text-[11px]">
                                                <div class="flex flex-wrap items-center justify-between gap-2">
                                                    <span class="rounded bg-emerald-800 text-white px-2 py-0.5 text-[10px] font-bold uppercase" x-text="bItem.category_label"></span>
                                                    <span class="text-[10px] text-[var(--muted-foreground)]" x-text="bItem.shop_name + ' • ' + bItem.customer_name"></span>
                                                </div>
                                                <div class="font-bold text-[var(--foreground)]" x-text="bItem.title"></div>
                                                <div class="text-[var(--muted-foreground)]" x-text="bItem.summary"></div>
                                                <template x-if="bItem.category === 'customer_inquiry'">
                                                    <textarea rows="2" x-model="bItem.draft_reply" :disabled="Boolean(bItem._result)" class="meramot-input !p-1.5 !text-[11px]"></textarea>
                                                </template>
                                                <div x-show="bItem._error" class="text-rose-700 dark:text-rose-400 font-semibold" x-text="bItem._error"></div>
                                                <div x-show="bItem._result" class="text-emerald-800 dark:text-emerald-300 font-bold" x-text="bItem._result?.message"></div>
                                                <template x-if="!bItem._result">
                                                    <div class="flex flex-wrap gap-2">
                                                        <button type="button" @click="executeAssistantAction(idx, bItem.execute_action_type, {}, bIdx)" :disabled="Boolean(bItem._busy)" class="meramot-btn-primary !px-3 !py-1.5 text-[10px] font-bold" x-text="bItem._busy ? 'Sending...' : bItem.confirm_label"></button>
                                                        <button x-show="bItem.secondary_label" type="button" @click="executeAssistantAction(idx, bItem.secondary_action_type, bItem.secondary_payload || {}, bIdx)" :disabled="Boolean(bItem._busy)" class="meramot-btn-secondary !px-2.5 !py-1.5 text-[10px] font-bold" x-text="bItem.secondary_label"></button>
                                                    </div>
                                                </template>
                                            </div>
                                        </template>
                                    </div>
                                </template>

                                <!-- Shared Card Error / Execution Receipt -->
                                <div x-show="m._actionError" class="rounded-lg border border-rose-300 dark:border-rose-700/60 bg-rose-50 dark:bg-rose-950/40 px-2.5 py-1.5 text-[11px] font-semibold text-rose-800 dark:text-rose-200" x-text="m._actionError"></div>
                                <template x-if="m.action_result">
                                    <div class="rounded-lg border border-emerald-400 dark:border-emerald-700/60 bg-emerald-50 dark:bg-emerald-950/40 px-3 py-2 text-[11px] text-emerald-900 dark:text-emerald-200 flex flex-wrap items-center justify-between gap-2">
                                        <span class="font-bold" x-text="m.action_result.message"></span>
                                        <div class="flex flex-wrap items-center gap-2 min-w-0 max-w-full">
                                            <a x-show="m.action_result.track_url" :href="safeUrl(m.action_result.track_url, '/requests')" class="font-bold text-[var(--accent-dark)] hover:underline">Track Order &rarr;</a>
                                            <a x-show="m.action_result.support_url" :href="safeUrl(m.action_result.support_url, '/support')" class="font-bold text-[var(--accent-dark)] hover:underline">View Messages &rarr;</a>
                                        </div>
                                    </div>
                                </template>
                            </div>
                        </template>

                        <!-- Repairability / Unfixable Advisory Banner -->
                        <template x-if="m.role === 'assistant' && m.repairability && (m.repairability.status === 'possibly_unfixable' || m.repairability.status === 'beyond_repair' || m.repairability.safety_warning)">
                            <div
                                :class="m.repairability?.status === 'beyond_repair'
                                    ? 'border-rose-300 dark:border-rose-700/70 bg-rose-50 dark:bg-rose-950/50 text-rose-950 dark:text-rose-100'
                                    : 'border-amber-300 dark:border-amber-700/70 bg-amber-50 dark:bg-amber-950/45 text-amber-950 dark:text-amber-100'"
                                :style="advisoryFontStyle(m.repairability)"
                                class="max-w-xl sm:ml-10 rounded-xl border px-3.5 py-3 shadow-sm space-y-1.5"
                            >
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <span class="text-[11px] font-bold flex items-center gap-1.5">
                                        <i
                                            class="fa-solid"
                                            :class="m.repairability?.status === 'beyond_repair' ? 'fa-triangle-exclamation text-rose-600 dark:text-rose-400' : 'fa-circle-exclamation text-amber-600 dark:text-amber-400'"
                                        ></i>
                                        <span x-text="m.repairability?.label || 'Repairability Notice'"></span>
                                    </span>
                                    <span
                                        x-show="m.repairability?.safety_warning"
                                        x-text="(hasBengaliScript(m.repairability?.label) || hasBengaliScript(m.text)) ? 'নিরাপত্তা সতর্কতা — চার্জ দেবেন না বা চালু করবেন না' : 'Safety Hazard — Do Not Power On or Charge'"
                                        class="rounded-full border border-rose-300 dark:border-rose-700 bg-rose-100 dark:bg-rose-900/70 px-2 py-0.5 text-[10px] font-bold text-rose-800 dark:text-rose-200"
                                    ></span>
                                </div>
                                <p
                                    x-show="m.repairability?.note"
                                    x-text="m.repairability?.note"
                                    class="text-[11px] leading-relaxed opacity-90"
                                ></p>
                            </div>
                        </template>

                        <!-- Model-Number Gate Action Pills -->
                        <template x-if="m.role === 'assistant' && m.model_gate === 'ask_model'">
                            <div class="w-full max-w-full sm:max-w-xl sm:ml-10 flex flex-wrap items-center gap-2">
                                <button
                                    type="button"
                                    @click="sendQuickReply(hasBengaliScript(m.text) ? 'মডেল নম্বর জানি না।' : 'I don\'t know the exact model number.')"
                                    :disabled="loading"
                                    class="meramot-btn-secondary !px-3.5 !py-1.5 text-[11px] font-bold"
                                >
                                    <span x-text="hasBengaliScript(m.text) ? 'মডেল নম্বর জানি না' : 'I don\'t know the model number'"></span>
                                </button>
                                <button
                                    type="button"
                                    @click="$refs.imageInput.click()"
                                    :disabled="loading"
                                    class="meramot-btn-secondary !px-3.5 !py-1.5 text-[11px] font-bold text-[var(--accent-dark)]"
                                >
                                    <i class="fa-regular fa-image"></i>
                                    <span x-text="hasBengaliScript(m.text) ? 'ডিভাইসের ছবি আপলোড করুন' : 'Attach Device Photo'"></span>
                                </button>
                            </div>
                        </template>

                        <template x-if="m.role === 'assistant' && m.model_gate === 'ask_photo_for_model'">
                            <div class="w-full max-w-full sm:max-w-xl sm:ml-10 flex flex-wrap items-center gap-2">
                                <button
                                    type="button"
                                    @click="$refs.imageInput.click()"
                                    :disabled="loading"
                                    class="meramot-btn-primary !px-3.5 !py-1.5 text-[11px] font-bold"
                                >
                                    <i class="fa-solid fa-camera"></i>
                                    <span x-text="hasBengaliScript(m.text) ? 'ডিভাইসের ছবি আপলোড করুন' : 'Upload Device Photo'"></span>
                                </button>
                                <button
                                    type="button"
                                    @click="sendQuickReply(hasBengaliScript(m.text) ? 'ছবি ছাড়া নিকটবর্তী মডেল ম্যাচ করুন।' : 'I cannot upload a photo right now, please match it with a close sibling device.')"
                                    :disabled="loading"
                                    class="meramot-btn-secondary !px-3.5 !py-1.5 text-[11px] font-bold"
                                >
                                    <span x-text="hasBengaliScript(m.text) ? 'ছবি ছাড়া নিকটবর্তী মডেল ম্যাচ করুন' : 'Continue without photo (match sibling model)'"></span>
                                </button>
                            </div>
                        </template>

                        <!-- Pre-Filled Repair Request Draft & Workshop Recommendations -->
                        <div
                            x-show="m.role === 'assistant' && (m.repair_draft || (m.needs_location_permission && locationStatus !== 'ready') || (m.recommended_shops && m.recommended_shops.length > 0))"
                            x-cloak
                            class="w-full max-w-full sm:max-w-xl sm:ml-10 meramot-panel p-3.5 space-y-3"
                        >
                            <template x-if="m.repair_draft">
                                <div class="space-y-2.5">
                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                        <span class="text-[11px] font-bold text-[var(--accent-dark)] flex items-center gap-1.5">
                                            <i class="fa-solid fa-file-pen"></i>
                                            <span>Prepared Repair Request Draft</span>
                                        </span>
                                    </div>
                                    <div class="rounded-lg bg-[var(--mint-100)]/60 border border-[var(--border)] p-3 text-[11px] space-y-1.5">
                                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-x-4 gap-y-1">
                                            <div><strong>Category:</strong> <span x-text="m.repair_draft.device_type"></span></div>
                                            <div><strong>Brand:</strong> <span x-text="m.repair_draft.brand || '—'"></span></div>
                                            <div><strong>Model:</strong> <span x-text="m.repair_draft.model_name || '—'"></span></div>
                                            <div><strong>Issue:</strong> <span x-text="m.repair_draft.issue_category"></span></div>
                                            <template x-if="m.repair_draft.year">
                                                <div><strong>Release Year:</strong> <span x-text="m.repair_draft.year"></span></div>
                                            </template>
                                            <template x-if="m.repair_draft.specs">
                                                <div class="sm:col-span-2"><strong>Specs:</strong> <span x-text="m.repair_draft.specs"></span></div>
                                            </template>
                                        </div>
                                        <template x-if="m.repair_draft.issue_title">
                                            <div><strong>Headline:</strong> <span x-text="m.repair_draft.issue_title"></span></div>
                                        </template>
                                        <template x-if="m.repair_draft.issue_description">
                                            <div class="text-[var(--muted-foreground)] line-clamp-3 whitespace-pre-line" x-text="m.repair_draft.issue_description"></div>
                                        </template>
                                    </div>
                                    <div class="space-y-1.5">
                                        <div class="text-[10px] font-bold text-[var(--muted-foreground)] uppercase" x-text="'Photos (' + draftPhotos().length + ' / 5)'"></div>
                                        <div class="flex flex-wrap items-center gap-2">
                                            <template x-for="(pSrc, pIdx) in draftPhotos()" :key="pIdx">
                                                <div class="relative h-14 w-14 rounded-lg border border-[var(--border)] bg-[var(--mint-100)] overflow-visible shrink-0">
                                                    <img
                                                        :src="safeImgSrc(pSrc)"
                                                        alt="Draft device photo"
                                                        @click="openLightbox(pSrc)"
                                                        class="h-full w-full object-cover rounded-lg cursor-zoom-in"
                                                    >
                                                    <button
                                                        type="button"
                                                        @click.stop="removeDraftPhoto(pSrc)"
                                                        title="Remove photo"
                                                        class="absolute -top-1.5 -right-1.5 h-5 w-5 rounded-full bg-rose-600 text-white text-[10px] font-bold flex items-center justify-center shadow hover:bg-rose-700 transition"
                                                    >&times;</button>
                                                </div>
                                            </template>
                                            <template x-if="draftPhotos().length < 5">
                                                <button
                                                    type="button"
                                                    @click="$refs.draftPhotoInput.click()"
                                                    class="h-14 px-3 rounded-lg border border-dashed border-[var(--border)] bg-[var(--mint-100)]/60 hover:bg-[var(--mint-200)] text-[11px] font-semibold text-[var(--foreground)] inline-flex items-center gap-1.5 transition"
                                                >
                                                    <i class="fa-solid fa-plus text-[10px] text-[var(--accent-dark)]"></i>
                                                    <span>Add photo</span>
                                                </button>
                                            </template>
                                        </div>
                                    </div>
                                    <div class="flex flex-wrap gap-2">
                                        <button
                                            type="button"
                                            @click="viewingDraft = m.repair_draft"
                                            class="meramot-btn-secondary !px-3.5 !py-2 text-[11px] font-bold"
                                        >
                                            <i class="fa-regular fa-eye text-[var(--accent-dark)]"></i>
                                            <span>View Draft Details</span>
                                        </button>
                                        <a
                                            :href="buildDraftUrl(m.repair_draft, null)"
                                            @click.prevent="openDraftForm(m.repair_draft, null)"
                                            class="meramot-btn-primary !px-3.5 !py-2 text-[11px] font-bold cursor-pointer"
                                        >
                                            <span>Open Pre-Filled Request Form</span>
                                            <i class="fa-solid fa-arrow-right text-[10px]"></i>
                                        </a>
                                    </div>
                                </div>
                            </template>

                            <template x-if="m.needs_location_permission && locationStatus !== 'ready'">
                                <div :class="m.repair_draft ? 'pt-2.5 border-t border-[var(--border)]/70' : ''" class="flex flex-wrap items-center justify-between gap-2.5">
                                    <div class="text-[11px] font-medium text-[var(--foreground)] flex items-center gap-2 min-w-0">
                                        <i class="fa-solid fa-location-crosshairs text-[var(--accent-dark)] shrink-0"></i>
                                        <span x-text="locationStatus === 'denied' ? (hasBengaliScript(m.text) ? 'লোকেশন অনুমতি বন্ধ আছে — অনুগ্রহ করে ব্রাউজার সেটিংস থেকে চালু করুন বা চ্যাটে আপনার এলাকার নাম লিখুন।' : 'Location permission denied — enable it in browser settings or type your area in chat.') : (hasBengaliScript(m.text) ? 'সঠিক নিকটবর্তী ওয়ার্কশপ সাজেশন পেতে লোকেশন অনুমতি দিন' : 'Allow location access for accurate nearby workshop recommendations')"></span>
                                    </div>
                                    <button
                                        type="button"
                                        @click="allowLocationForMessage(idx)"
                                        :disabled="locationStatus === 'locating'"
                                        class="meramot-btn-primary shrink-0 !px-3.5 !py-1.5 text-[11px] font-bold cursor-pointer"
                                    >
                                        <i class="fa-solid" :class="locationStatus === 'locating' && locatingMessageIdx === idx ? 'fa-spinner fa-spin' : 'fa-location-dot'"></i>
                                        <span x-text="locationStatus === 'locating' && locatingMessageIdx === idx ? (hasBengaliScript(m.text) ? 'খোঁজা হচ্ছে...' : 'Locating...') : (hasBengaliScript(m.text) ? 'লোকেশন অনুমতি দিন' : 'Allow Location')"></span>
                                    </button>
                                </div>
                            </template>

                            <template x-if="m.recommended_shops && m.recommended_shops.length > 0">
                                <div class="space-y-2 pt-2 border-t border-[var(--border)]/70">
                                    <div class="text-[11px] font-bold text-[var(--foreground)] flex items-center gap-1.5">
                                        <i class="fa-solid fa-store text-[var(--accent-dark)]"></i>
                                        <span x-text="m.recommended_shops.some(s => s.distance_km !== null && s.distance_km !== undefined) ? 'Recommended Nearby Workshops' : 'Top Specialist Workshops'"></span>
                                    </div>
                                    <div class="grid gap-2.5 sm:grid-cols-1">
                                        <template x-for="shop in m.recommended_shops" :key="shop.id">
                                            <div class="meramot-shop-tile p-3.5 flex flex-col sm:flex-row sm:items-center justify-between gap-2.5">
                                                <div class="min-w-0 space-y-0.5">
                                                    <div class="flex flex-wrap items-center gap-1.5">
                                                        <span class="text-xs font-bold text-[var(--foreground)]" x-text="shop.name"></span>
                                                        <span x-show="shop.rating > 0" class="text-[10px] font-bold text-amber-700 dark:text-amber-300" x-text="Number(shop.rating).toFixed(1) + '★'"></span>
                                                        <span x-show="shop.distance_km !== null && shop.distance_km !== undefined" class="rounded-full bg-[var(--mint-100)] border border-[var(--border)] px-2 py-0.5 text-[10px] font-semibold text-[var(--accent-dark)]" x-text="(shop.distance_estimated ? '~' : '') + shop.distance_km + ' km'"></span>
                                                    </div>
                                                    <div class="text-[11px] text-[var(--muted-foreground)]">
                                                        <span x-text="shop.area || shop.city || 'Dhaka'"></span>
                                                        <span x-show="shop.matched_service"> • <span x-text="shop.matched_service"></span><span x-show="shop.matched_price" x-text="' (৳' + Math.round(shop.matched_price) + ')'"></span></span>
                                                    </div>
                                                    <div x-show="shop.reason" class="text-[10px] text-[var(--muted-foreground)]" x-text="shop.reason"></div>
                                                </div>
                                                <a
                                                    :href="buildDraftUrl(m.repair_draft || latestDraft(), shop.id)"
                                                    @click.prevent="openDraftForm(m.repair_draft || latestDraft(), shop.id)"
                                                    class="meramot-btn-secondary shrink-0 px-3.5 py-2 text-[11px] font-bold text-[var(--accent-dark)] text-center cursor-pointer"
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
                    <div class="bg-[var(--mint-100)] text-[var(--accent-dark)] border border-[var(--border)] rounded-lg rounded-tl-none px-4 py-2.5 text-xs flex flex-wrap items-center gap-2">
                        <i class="fa-solid fa-spinner fa-spin"></i>
                        <span data-i18n="analyzing_symptoms" class="italic">Analyzing device symptoms &amp; matching workshops...</span>
                        <button
                            type="button"
                            @click="cancelPrompt()"
                            data-ai-cancel-inline
                            class="ml-1 text-[11px] font-bold text-rose-600 dark:text-rose-400 hover:underline shrink-0 cursor-pointer"
                        >
                            Cancel
                        </button>
                    </div>
                </div>
            </div>

            <!-- Inline Offline Notice Bar -->
            <div
                x-show="!aiOnline"
                x-cloak
                class="px-3.5 py-2 border-t border-rose-200 dark:border-rose-900 bg-rose-50/90 dark:bg-rose-950/50 text-[11px] text-rose-900 dark:text-rose-200 flex flex-wrap items-center justify-between gap-2"
            >
                <div class="flex flex-wrap items-center gap-2 min-w-0 max-w-full">
                    <i class="fa-solid fa-mug-hot text-rose-600 dark:text-rose-400 shrink-0"></i>
                    <span>
                        Mistri AI is taking a quick break — back online in <strong x-text="aiEtaText || 'a little while'"></strong><span x-show="aiLocalResetTime" x-text="' (~' + aiLocalResetTime + ')'"></span>
                    </span>
                </div>
                <a :href="buildDraftUrl(latestDraft(), null)" class="font-bold text-[var(--accent-dark)] hover:underline whitespace-nowrap">
                    Post Repair Request &rarr;
                </a>
            </div>

            <!-- Industrial Multimodal Chat Composer -->
            <form @submit.prevent="sendMsg()" class="p-3 border-t border-[var(--border)] bg-[var(--mint-100)]">
                <input
                    type="file"
                    x-ref="imageInput"
                    accept="image/jpeg,image/png,image/webp,image/gif"
                    multiple
                    class="hidden"
                    @change="handleImageSelect($event)"
                >
                <input
                    type="file"
                    x-ref="draftPhotoInput"
                    accept="image/jpeg,image/png,image/webp"
                    multiple
                    class="hidden"
                    @change="handleDraftPhotoSelect($event)"
                >
                <div class="rounded-lg border border-[var(--border)] bg-[var(--card)] focus-within:border-[var(--accent-dark)] shadow-sm transition overflow-hidden">
                    <!-- Upload Validation Feedback -->
                    <div
                        x-show="uploadError"
                        x-cloak
                        class="px-3.5 pt-2 text-[11px] font-semibold text-rose-700 dark:text-rose-300 flex items-center justify-between gap-2"
                    >
                        <span x-text="uploadError"></span>
                        <button type="button" @click="uploadError = ''" class="opacity-70 hover:opacity-100">&times;</button>
                    </div>

                    <!-- Staged Image Thumbnails Strip -->
                    <div
                        x-show="pendingImages.length > 0"
                        x-cloak
                        class="px-3 pt-3 pb-1 flex flex-wrap items-center gap-2.5"
                    >
                        <template x-for="(img, iIdx) in pendingImages" :key="img.id">
                            <div class="relative group h-14 w-14 rounded-md border border-[var(--border)] bg-[var(--mint-100)] overflow-visible shrink-0">
                                <img
                                    :src="safeImgSrc(img.previewUrl)"
                                    :alt="img.name"
                                    @click="openLightbox(img.previewUrl)"
                                    class="h-full w-full object-cover rounded-md cursor-zoom-in"
                                >
                                <button
                                    type="button"
                                    @click.stop="removePendingImage(iIdx)"
                                    title="Remove photo"
                                    class="absolute -top-1.5 -right-1.5 h-5 w-5 rounded-full bg-slate-900/90 dark:bg-slate-800 text-white border border-white/30 text-[10px] flex items-center justify-center shadow hover:bg-rose-600 transition"
                                >
                                    &times;
                                </button>
                            </div>
                        </template>
                    </div>

                    <!-- Textarea -->
                    <textarea
                        rows="2"
                        x-ref="chatTextarea"
                        x-model="userInput"
                        @keydown="handleKeydown($event)"
                        @paste="handlePaste($event)"
                        placeholder="Describe your device issue or attach photos (click, drop, or paste)..."
                        data-i18n-placeholder="ai_input_placeholder"
                        class="w-full resize-none bg-transparent text-xs px-3.5 pt-2.5 pb-1.5 outline-none placeholder:text-[var(--muted-foreground)] text-[var(--foreground)]"
                    ></textarea>

                    <!-- Composer Bottom Action Toolbar -->
                    <div class="px-2.5 pb-2 pt-1 flex items-center justify-between gap-2">
                        <div class="flex items-center gap-1.5">
                            <button
                                type="button"
                                @click="$refs.imageInput.click()"
                                :disabled="loading || pendingImages.length >= maxImages"
                                title="Attach device photos (up to 3)"
                                class="meramot-btn-secondary !px-3 !py-1.5 text-[11px] font-semibold"
                            >
                                <i class="fa-regular fa-image text-[var(--accent-dark)]"></i>
                                <span>Attach Photo</span>
                                <span x-show="pendingImages.length > 0" x-text="pendingImages.length + '/' + maxImages" class="text-[10px] font-bold text-[var(--accent-dark)] tabular-nums"></span>
                            </button>
                        </div>
                        <button
                            type="submit"
                            x-show="!loading"
                            :disabled="!userInput.trim() && pendingImages.length === 0"
                            class="meramot-btn-primary !px-4 !py-1.5 text-xs font-bold shrink-0"
                        >
                            <span>Diagnose</span>
                            <i class="fa-solid fa-paper-plane text-[10px]"></i>
                        </button>
                        <button
                            type="button"
                            x-show="loading"
                            x-cloak
                            @click="cancelPrompt()"
                            data-ai-cancel-prompt
                            aria-label="Cancel prompt"
                            class="inline-flex items-center justify-center gap-1.5 rounded-full border border-rose-300 dark:border-rose-800 bg-rose-50 dark:bg-rose-950 hover:bg-rose-100 dark:hover:bg-rose-900 text-rose-700 dark:text-rose-300 px-4 py-1.5 text-xs font-bold shrink-0 transition cursor-pointer"
                        >
                            <i class="fa-solid fa-stop text-[10px]"></i>
                            <span>Cancel</span>
                        </button>
                    </div>
                </div>
            </form>
        </div>

        <!-- Column 3: Quick Examples & Tips -->
        <div class="space-y-4">
            <div class="meramot-panel p-4 sm:p-5">
                <h3 class="text-sm font-bold text-[var(--foreground)] mb-3 flex items-center gap-2">
                    <i class="fa-solid fa-stethoscope text-[var(--accent-dark)]"></i>
                    <span data-i18n="quick_prompts">Common Symptom Prompts</span>
                </h3>
                <div class="space-y-2 text-xs">
                    <button type="button" :disabled="loading" @click="quickPrompt('Phone', 'My iPhone screen is cracked and touch is unresponsive in the top corner')" class="meramot-btn-secondary w-full !justify-start !text-left !px-4 !py-2.5 font-medium">
                        "My iPhone screen is cracked &amp; unresponsive"
                    </button>
                    <button type="button" :disabled="loading" @click="quickPrompt('Laptop', 'My MacBook Pro is overheating above 95°C and shutting down during heavy workloads')" class="meramot-btn-secondary w-full !justify-start !text-left !px-4 !py-2.5 font-medium">
                        "MacBook Pro overheating and shutting down"
                    </button>
                    <button type="button" :disabled="loading" @click="quickPrompt('Phone', 'My Galaxy S23 battery drains from 100% to 20% in two hours and feels warm')" class="meramot-btn-secondary w-full !justify-start !text-left !px-4 !py-2.5 font-medium">
                        "Phone battery drains fast &amp; warms up"
                    </button>
                    <button type="button" :disabled="loading" @click="quickPrompt('Laptop', 'Pani poreche laptop keyboard e, koyekta key kaj kore na')" class="meramot-btn-secondary w-full !justify-start !text-left !px-4 !py-2.5 font-medium">
                        "Pani poreche keyboard e (Banglish)"
                    </button>
                </div>
            </div>

            <div class="meramot-panel p-4 sm:p-5 text-xs">
                <h4 class="font-bold text-[var(--foreground)] mb-2 flex items-center gap-1.5">
                    <i class="fa-solid fa-lightbulb text-[var(--accent-dark)]"></i>
                    <span data-i18n="diagnostic_tips">How Mistri AI Works</span>
                </h4>
                <ul class="space-y-1.5 text-[var(--muted-foreground)] leading-relaxed">
                    <li>• Mention your brand, model &amp; symptoms naturally</li>
                    <li>• Attach up to 3 device photos (click, drop, or paste) for visual damage &amp; repairability assessment</li>
                    <li>• Tap <strong>Use my location</strong> to rank closest workshops</li>
                    <li>• Review your pre-filled draft and submit to Open Market Bid or directly to any recommended shop</li>
                </ul>
            </div>
        </div>

    </div>

    <!-- Full Repair Request Draft Preview Modal -->
    <template x-if="viewingDraft">
        <div
            @keydown.escape.window="viewingDraft = null"
            @click="viewingDraft = null"
            class="fixed inset-0 z-[130] bg-black/75 backdrop-blur-sm flex items-center justify-center p-4"
        >
            <div
                @click.stop
                class="w-full max-w-2xl rounded-lg border border-[var(--border)] bg-[var(--card)] text-[var(--foreground)] shadow-2xl overflow-hidden text-xs"
            >
                <div class="px-5 py-3.5 border-b border-[var(--border)] bg-[var(--mint-100)] flex items-center justify-between gap-3">
                    <div class="flex items-center gap-2 font-bold text-sm">
                        <i class="fa-solid fa-file-lines text-[var(--accent-dark)]"></i>
                        <span>Repair Request Draft Preview</span>
                    </div>
                    <button
                        type="button"
                        @click="viewingDraft = null"
                        class="h-7 w-7 rounded-lg hover:bg-[var(--mint-200)] flex items-center justify-center text-base font-bold transition"
                        title="Close"
                        aria-label="Close draft preview"
                    >&times;</button>
                </div>

                <div class="p-5 space-y-4 max-h-[75vh] overflow-y-auto">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-100)]/50 p-3">
                            <div class="text-[10px] font-bold uppercase text-[var(--muted-foreground)]">Device Category</div>
                            <div class="mt-0.5 font-bold" x-text="viewingDraft.device_type || '—'"></div>
                        </div>
                        <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-100)]/50 p-3">
                            <div class="text-[10px] font-bold uppercase text-[var(--muted-foreground)]">Brand Name</div>
                            <div class="mt-0.5 font-bold" x-text="viewingDraft.brand || '—'"></div>
                        </div>
                        <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-100)]/50 p-3">
                            <div class="text-[10px] font-bold uppercase text-[var(--muted-foreground)]">Model Name / Number</div>
                            <div class="mt-0.5 font-bold" x-text="viewingDraft.model_name || '—'"></div>
                        </div>
                        <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-100)]/50 p-3">
                            <div class="text-[10px] font-bold uppercase text-[var(--muted-foreground)]">Primary Problem Category</div>
                            <div class="mt-0.5 font-bold" x-text="viewingDraft.issue_category || '—'"></div>
                        </div>
                        <template x-if="viewingDraft.year || viewingDraft.specs">
                            <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-100)]/50 p-3 sm:col-span-2">
                                <div class="text-[10px] font-bold uppercase text-[var(--muted-foreground)]">Year / Hardware Specs</div>
                                <div class="mt-0.5 font-medium" x-text="[viewingDraft.year, viewingDraft.specs].filter(Boolean).join(' • ')"></div>
                            </div>
                        </template>
                    </div>

                    <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-100)]/40 p-3 space-y-1">
                        <div class="text-[10px] font-bold uppercase text-[var(--muted-foreground)]">Issue Headline</div>
                        <div class="font-bold text-sm" x-text="viewingDraft.issue_title || '—'"></div>
                    </div>

                    <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-100)]/40 p-3 space-y-1">
                        <div class="text-[10px] font-bold uppercase text-[var(--muted-foreground)]">Detailed Symptoms &amp; Device History</div>
                        <div class="whitespace-pre-line leading-relaxed text-[var(--muted-foreground)]" x-text="viewingDraft.issue_description || '—'"></div>
                    </div>

                    <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-100)]/40 p-3 space-y-2">
                        <div class="text-[10px] font-bold uppercase text-[var(--muted-foreground)]" x-text="'Device Photos (' + draftPhotos().length + ' / 5)'"></div>
                        <div class="flex flex-wrap items-center gap-2.5">
                            <template x-for="(pSrc, pIdx) in draftPhotos()" :key="pIdx">
                                <div class="relative h-16 w-16 rounded-lg border border-[var(--border)] bg-[var(--mint-100)] overflow-visible shrink-0">
                                    <img
                                        :src="safeImgSrc(pSrc)"
                                        alt="Device photo"
                                        @click="openLightbox(pSrc)"
                                        class="h-full w-full object-cover rounded-lg cursor-zoom-in"
                                    >
                                    <button
                                        type="button"
                                        @click.stop="removeDraftPhoto(pSrc)"
                                        title="Remove photo"
                                        class="absolute -top-1.5 -right-1.5 h-5 w-5 rounded-full bg-rose-600 text-white text-[10px] font-bold flex items-center justify-center shadow hover:bg-rose-700 transition"
                                    >&times;</button>
                                </div>
                            </template>
                            <template x-if="draftPhotos().length < 5">
                                <button
                                    type="button"
                                    @click="$refs.draftPhotoInput.click()"
                                    class="h-16 px-3.5 rounded-lg border border-dashed border-[var(--border)] bg-[var(--card)] hover:bg-[var(--mint-100)] text-[11px] font-semibold text-[var(--foreground)] inline-flex items-center gap-1.5 transition"
                                >
                                    <i class="fa-solid fa-plus text-[10px] text-[var(--accent-dark)]"></i>
                                    <span>Add photo</span>
                                </button>
                            </template>
                        </div>
                    </div>
                </div>

                <div class="px-5 py-3.5 border-t border-[var(--border)] bg-[var(--mint-100)]/50 flex flex-wrap items-center justify-end gap-2">
                    <button
                        type="button"
                        @click="viewingDraft = null"
                        class="meramot-btn-secondary px-4 py-2 font-bold"
                    >
                        Close
                    </button>
                    <button
                        type="button"
                        @click="openDraftForm(viewingDraft, null)"
                        class="meramot-btn-primary px-4 py-2 font-bold"
                    >
                        <span>Continue to Pre-Filled Request Form</span>
                        <i class="fa-solid fa-arrow-right text-[10px]"></i>
                    </button>
                </div>
            </div>
        </div>
    </template>

    <!-- Full-Screen Photo Inspection Lightbox -->
    <div
        x-show="lightboxImage"
        x-cloak
        @keydown.escape.window="lightboxImage = null"
        @click="lightboxImage = null"
        class="fixed inset-0 z-[140] bg-black/85 backdrop-blur-sm flex items-center justify-center p-4"
    >
        <button
            type="button"
            @click="lightboxImage = null"
            title="Close preview"
            aria-label="Close photo preview"
            class="absolute top-4 right-4 h-9 w-9 rounded-full bg-white/15 hover:bg-white/25 text-white text-lg flex items-center justify-center transition"
        >
            &times;
        </button>
        <img
            :src="safeImgSrc(lightboxImage)"
            alt="Device photo preview"
            @click.stop
            class="max-h-[88vh] max-w-[92vw] rounded-xl border border-white/20 object-contain shadow-2xl"
        >
    </div>
</div>
@endsection
