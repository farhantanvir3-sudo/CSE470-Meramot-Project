@extends('layouts.app')

@section('title', 'AI Device Diagnostic Consultant | Meramot')

{{-- ==========================================================================
     FEATURE R10: AI-Powered Repair Diagnostic Conversational Consultant
     Upgraded to Multi-Turn Gemini 4 Hydrogen + Persistent Session History Sidebar
     ========================================================================== --}}

@section('content')
<div
    class="mx-auto max-w-6xl px-3.5 py-5 sm:px-4 md:px-6"
    x-data="{
        isLoggedIn: @json(auth()->check()),
        storageKey: 'meramot-ai-chat-sessions',
        activeStorageKey: 'meramot-ai-active-chat-id',
        defaultGreeting: 'Hi, I’m Meramot AI powered by Gemini Hydrogen. Describe what’s happening with your device (in English or Banglish), and I’ll help you diagnose likely causes and next steps.',
        sessions: [],
        activeChatId: null,
        userInput: '',
        category: 'Laptop',
        loading: false,
        historyOpen: false,
        historyError: '',

        init() {
            this.loadHistory();
            if (!this.isLoggedIn) {
                window.addEventListener('storage', (ev) => {
                    if (ev.key === this.storageKey && ev.newValue) {
                        try {
                            const parsed = JSON.parse(ev.newValue);
                            if (Array.isArray(parsed) && parsed.length > 0) {
                                this.sessions = parsed;
                            }
                        } catch (e) {}
                    }
                });
            }
        },

        createDefaultSession(id = null, title = 'General Support') {
            return {
                id: id || ('draft-chat-' + Date.now()),
                title: title,
                device_category: this.category || 'Laptop',
                messages: [
                    { role: 'assistant', text: this.defaultGreeting }
                ]
            };
        },

        get activeChat() {
            return this.sessions.find(s => String(s.id) === String(this.activeChatId)) || this.sessions[0] || this.createDefaultSession();
        },

        async loadHistory() {
            this.historyError = '';
            if (this.isLoggedIn) {
                try {
                    const res = await fetch('/ai-consultant/sessions', { headers: { 'Accept': 'application/json' } });
                    if (res.ok) {
                        const rows = await res.json();
                        if (Array.isArray(rows) && rows.length > 0) {
                            this.sessions = rows.map(r => ({
                                id: r.id,
                                title: r.title || 'Repair Chat',
                                device_category: r.device_category || 'Laptop',
                                messages: (Array.isArray(r.messages) && r.messages.length > 0)
                                    ? r.messages
                                    : [{ role: 'assistant', text: this.defaultGreeting }]
                            }));
                            this.activeChatId = this.sessions[0].id;
                            this.category = this.sessions[0].device_category || 'Laptop';
                            return;
                        }
                    }
                } catch (e) {
                    this.historyError = 'Could not sync saved chat sessions.';
                }
                const draft = this.createDefaultSession('draft-chat', 'General Support');
                this.sessions = [draft];
                this.activeChatId = draft.id;
                return;
            }

            try {
                const raw = localStorage.getItem(this.storageKey);
                const savedActive = localStorage.getItem(this.activeStorageKey);
                if (raw) {
                    const parsed = JSON.parse(raw);
                    if (Array.isArray(parsed) && parsed.length > 0) {
                        this.sessions = parsed;
                        this.activeChatId = savedActive || parsed[0].id;
                        return;
                    }
                }
            } catch (e) {}

            const guest = this.createDefaultSession('guest-chat-1', 'General Support');
            this.sessions = [guest];
            this.activeChatId = guest.id;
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
            if (found && found.device_category) {
                this.category = found.device_category;
            }
            this.historyOpen = false;
            this.saveGuestStorage();
            this.scrollToBottom();
        },

        createNewChat() {
            const id = this.isLoggedIn ? ('draft-chat-' + Date.now()) : ('guest-chat-' + Date.now());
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
                const formatted = line.replace(/\*\*([^*]+)\*\*/g, '<strong>\$1</strong>');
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

        async sendMsg() {
            const text = this.userInput.trim();
            if (!text || this.loading) return;

            let chat = this.activeChat;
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
                    window.dispatchEvent(new CustomEvent('meramot-ai-quota-error', {
                        detail: { force: true, feature: 'AI Diagnostic Consultant', message: quotaMsg }
                    }));
                    chat.messages.push({ role: 'assistant', text: quotaMsg });
                } else if (res.ok && data.status === 'success' && data.reply) {
                    if (data.session_id && String(chat.id).startsWith('draft-chat')) {
                        chat.id = data.session_id;
                        this.activeChatId = data.session_id;
                    }
                    if (data.session_title) {
                        chat.title = data.session_title;
                    }
                    chat.messages.push({ role: 'assistant', text: data.reply });
                } else {
                    const lower = text.toLowerCase();
                    let hint = `1. **Likely issue:** Symptom profile for your ${this.category} points to a power, display, or thermal hardware fault.`;
                    if (lower.includes('screen') || lower.includes('display') || lower.includes('touch') || lower.includes('flicker')) {
                        hint = `1. **Likely issue:** Cracked OLED/LCD digitizer assembly or loose display flex cable.\n2. **What you can try now:**\n- Avoid pressing on flickering edges to prevent panel bleed.\n3. **When to seek repair:** Post a Repair Request on Meramot to compare OEM panel quotes.`;
                    } else if (lower.includes('battery') || lower.includes('drain') || lower.includes('charg')) {
                        hint = `1. **Likely issue:** Degraded lithium-polymer cell or charging port / PMIC fault.\n2. **What you can try now:**\n- Inspect port debris gently and avoid forcing loose cables.\n3. **When to seek repair:** Book a Battery Replacement or request itemized bids.`;
                    } else if (lower.includes('heat') || lower.includes('shut') || lower.includes('fan')) {
                        hint = `1. **Likely issue:** Dried thermal paste, clogged heatsink fins, or fan bearing wear.\n2. **What you can try now:**\n- Keep vents unobstructed and avoid heavy gaming until serviced.\n3. **When to seek repair:** Schedule an Ultrasonic Cooling & Thermal Repaste service.`;
                    } else if (lower.includes('water') || lower.includes('liquid') || lower.includes('spill')) {
                        hint = `1. **Likely issue:** Liquid ingress and corrosion risk on motherboard rails.\n2. **What you can try now:**\n- Keep the device powered OFF immediately and do NOT plug in a charger.\n3. **When to seek repair:** Request urgent Ultrasonic Board Cleaning today.`;
                    }
                    chat.messages.push({ role: 'assistant', text: hint });
                }
            } catch (e) {
                chat.messages.push({
                    role: 'assistant',
                    text: `1. **Likely issue:** Your ${this.category} symptoms suggest a component-level display, battery, or board issue.\n2. **What you can try now:**\n- Back up important data and stop using the device if it overheats or smells burnt.\n3. **When to seek repair:** Post a Repair Request on Meramot to get estimates from verified local workshops.`
                });
            } finally {
                this.loading = false;
                this.saveGuestStorage();
                this.scrollToBottom();
            }
        },

        quickPrompt(device, symptom) {
            this.category = device;
            this.userInput = symptom;
            this.sendMsg();
        }
    }"
>
    <!-- Breadcrumb -->
    <div class="mb-4 flex items-center gap-2 text-xs text-[var(--muted-foreground)]">
        <a href="/" class="hover:underline" data-i18n="home_nav">Home</a>
        <span>›</span>
        <span class="text-[var(--foreground)] font-semibold" data-i18n="ai_consultant">AI Diagnostic Consultant</span>
    </div>

    <!-- Header -->
    <div class="mb-5 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl md:text-3xl font-bold text-[var(--foreground)] flex items-center gap-2">
                <i class="fa-solid fa-wand-magic-sparkles text-amber-600"></i>
                <span data-i18n="ai_hw_consultant">AI Hardware Diagnostic Consultant</span>
            </h1>
            <p class="text-xs text-[var(--muted-foreground)] mt-1 flex flex-wrap items-center gap-2">
                <span class="dev-only-badge px-2 py-0.5 rounded bg-emerald-100 text-emerald-900 font-mono text-[10px] border border-emerald-300">
                    Feature R10 • Gemini 4 Hydrogen
                </span>
                <span data-i18n="ai_consultant_sub">Instant multi-turn symptom analysis, safety warnings, and preliminary repair guidance.</span>
            </p>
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
            <span class="rounded-md bg-[var(--mint-100)] border border-[var(--border)] px-3.5 py-1.5 text-xs font-bold text-[var(--accent-dark)] flex items-center gap-2">
                <span class="h-2 w-2 rounded-full bg-emerald-600 animate-pulse"></span>
                <span data-i18n="ai_active">Gemini Hydrogen Active</span>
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

            <div class="space-y-1.5 max-h-[460px] overflow-y-auto pr-0.5">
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

        <!-- Column 2: Interactive Multi-Turn Mint Chat Card -->
        <div class="rounded-lg border border-[var(--border)] bg-[var(--card)] shadow-sm flex flex-col h-[580px] overflow-hidden">

            <!-- Chat Control Bar -->
            <div class="p-3.5 border-b border-[var(--border)] bg-[var(--mint-100)] flex flex-wrap items-center justify-between gap-3 text-xs">
                <div class="flex items-center gap-2">
                    <span class="font-bold text-[var(--foreground)]" data-i18n="device_category_label">Device Category:</span>
                    <select x-model="category" class="rounded-xl border border-[var(--border)] bg-[var(--card)] text-xs py-1.5 px-3 font-semibold text-[var(--foreground)] outline-none">
                        <option value="Laptop">Laptop / MacBook</option>
                        <option value="Phone">Mobile Phone / iPhone</option>
                        <option value="Tablet">Tablet / iPad</option>
                        <option value="Console">Gaming Console</option>
                        <option value="Smartwatch">Smartwatch &amp; Audio</option>
                    </select>
                </div>
                <a href="/requests/create" class="rounded-md bg-[var(--accent-dark)] px-3.5 py-1.5 text-[11px] font-bold text-[var(--accent-foreground)] hover:opacity-90 transition" data-i18n="post_repair_request_arrow">
                    Post Repair Request &rarr;
                </a>
            </div>

            <!-- Messages Stream -->
            <div id="ai-chat-scroll" class="flex-grow p-4 sm:p-5 overflow-y-auto space-y-4 text-xs">
                <template x-for="(m, idx) in activeChat.messages" :key="idx">
                    <div :class="m.role === 'assistant' ? 'flex justify-start' : 'flex justify-end'">
                        <div
                            :class="m.role === 'assistant'
                                ? 'bg-[var(--mint-100)] text-[var(--foreground)] border border-[var(--border)] rounded-lg rounded-tl-none shadow-sm'
                                : 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] rounded-lg rounded-tr-none shadow-sm'"
                            class="max-w-lg px-4 py-3 leading-relaxed"
                        >
                            <div class="text-[10px] font-bold opacity-75 mb-1 flex items-center gap-1.5">
                                <i class="fa-solid" :class="m.role === 'assistant' ? 'fa-wand-magic-sparkles text-amber-600' : 'fa-user'"></i>
                                <span x-text="m.role === 'assistant' ? 'Meramot AI' : 'You'"></span>
                            </div>
                            <div x-html="formatMessageHtml(m.text)" class="space-y-0.5"></div>
                        </div>
                    </div>
                </template>

                <div x-show="loading" x-cloak class="flex justify-start">
                    <div class="bg-[var(--mint-100)] text-[var(--accent-dark)] border border-[var(--border)] rounded-lg rounded-tl-none px-4 py-2.5 text-xs italic flex items-center gap-2">
                        <i class="fa-solid fa-spinner fa-spin"></i>
                        <span data-i18n="analyzing_symptoms">Analyzing reported device symptoms...</span>
                    </div>
                </div>
            </div>

            <!-- Chat Input Bar (Enter sends, Shift+Enter newline) -->
            <form @submit.prevent="sendMsg()" class="p-3.5 border-t border-[var(--border)] bg-[var(--mint-100)] flex items-end gap-2">
                <textarea
                    rows="2"
                    x-model="userInput"
                    @keydown="handleKeydown($event)"
                    placeholder="Describe your device fault in English or Banglish (Enter to send, Shift+Enter for new line)..."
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
                    <i class="fa-solid fa-bolt text-amber-600"></i>
                    <span data-i18n="quick_prompts">Quick Symptom Prompts</span>
                </h3>
                <div class="space-y-2 text-xs">
                    <button type="button" @click="quickPrompt('Phone', 'My iPhone screen is cracked and touch is unresponsive in the top corner')" class="w-full rounded-lg border border-[var(--border)] bg-[var(--mint-100)] hover:bg-[var(--mint-200)] p-3 text-left font-medium text-[var(--foreground)] transition">
                        📱 "My iPhone screen is cracked &amp; unresponsive"
                    </button>
                    <button type="button" @click="quickPrompt('Laptop', 'Laptop overheating above 95°C and shutting down during heavy workloads')" class="w-full rounded-lg border border-[var(--border)] bg-[var(--mint-100)] hover:bg-[var(--mint-200)] p-3 text-left font-medium text-[var(--foreground)] transition">
                        💻 "Laptop overheating and shutting down"
                    </button>
                    <button type="button" @click="quickPrompt('Phone', 'Smartphone battery drains from 100% to 20% in two hours and feels warm')" class="w-full rounded-lg border border-[var(--border)] bg-[var(--mint-100)] hover:bg-[var(--mint-200)] p-3 text-left font-medium text-[var(--foreground)] transition">
                        🔋 "Phone battery drains fast &amp; warms up"
                    </button>
                    <button type="button" @click="quickPrompt('Laptop', 'Pani poreche laptop keyboard e, koyekta key kaj kore na')" class="w-full rounded-lg border border-[var(--border)] bg-[var(--mint-100)] hover:bg-[var(--mint-200)] p-3 text-left font-medium text-[var(--foreground)] transition">
                        ⌨️ "Pani poreche keyboard e (Banglish)"
                    </button>
                </div>
            </div>

            <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-100)] p-4 sm:p-5 shadow-sm text-xs">
                <h4 class="font-bold text-[var(--foreground)] mb-2 flex items-center gap-1.5">
                    <i class="fa-solid fa-lightbulb text-[var(--accent-dark)]"></i>
                    <span data-i18n="diagnostic_tips">Diagnostic Tips</span>
                </h4>
                <ul class="space-y-1.5 text-[var(--muted-foreground)] leading-relaxed">
                    <li>• Mention exact brand &amp; model (e.g., ThinkPad T14, Galaxy S23)</li>
                    <li>• Ask in English, Bengali, or Banglish naturally</li>
                    <li>• Ready for repair? Compare bids via <a href="/requests/create" class="font-bold text-[var(--accent-dark)] underline">Marketplace</a> or book a <a href="/packages/catalog" class="font-bold text-[var(--accent-dark)] underline">Fixed Package</a>.</li>
                </ul>
            </div>
        </div>

    </div>
</div>
@endsection
