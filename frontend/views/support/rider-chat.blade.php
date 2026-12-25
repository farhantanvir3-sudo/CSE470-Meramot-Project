@extends(auth()->user() && in_array(auth()->user()->role, ['delivery', 'delivery_agent'], true) ? 'delivery.layout' : 'layouts.app')

@section('title', 'Rider Chat | Meramot')

@section('content')
@php
    $riderName = $rider->applicant_name ?: ($rider->user?->name ?: ('Rider #' . $riderId));
    $riderVehicle = ucfirst(strtolower((string) ($rider->vehicle_type ?: 'Motorcycle')));
    $riderStatus = strtoupper((string) ($rider->status ?: 'AVAILABLE'));
    $backUrl = match ($callerRole) {
        'delivery' => $selectedJob ? url('/delivery/order/' . $selectedJob->id) : url('/delivery'),
        'admin' => url('/admin/delivery-agents/pending'),
        'vendor' => url('/vendor/dashboard?tab=assigned_jobs'),
        default => $selectedJob && $selectedJob->repair_request_id
            ? route('requests.track', $selectedJob->repair_request_id)
            : url('/support'),
    };
    $backLabel = match ($callerRole) {
        'delivery' => $selectedJob ? 'Back to Trip Details' : 'Delivery Dashboard',
        'admin' => 'Delivery Partners',
        'vendor' => 'Vendor Dashboard',
        default => $selectedJob && $selectedJob->repair_request_id ? 'Back to Order' : 'Support Desk',
    };

    $chatInitConfig = [
        'riderId' => (int) $riderId,
        'currentUserId' => (int) $user->id,
        'callerRole' => (string) $callerRole,
        'selectedJobId' => $selectedJobId ? (int) $selectedJobId : null,
        'activeCounterpart' => $activeCounterpart,
        'chatChannel' => (string) $chatChannel,
        'authorizedChannels' => array_values($authorizedChannels ?? [$chatChannel]),
        'sendUrl' => route('support.rider-chat.send'),
        'messagesUrl' => route('support.rider-chat.messages', ['riderId' => $riderId]),
        'initialMessages' => array_values($messagesPayload ?? []),
    ];
@endphp

<div
    class="mx-auto max-w-6xl px-3 py-4 sm:px-5 sm:py-6 space-y-4"
    x-data="meramotRiderChat(@js($chatInitConfig))"
    x-init="init()"
    @pagehide.window="cleanup()"
>
    <!-- Top Context Header -->
    <div class="meramot-panel p-4 sm:p-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3 min-w-0">
                <a
                    href="{{ $backUrl }}"
                    class="meramot-btn-secondary !h-10 !w-10 !p-0 shrink-0"
                    title="{{ $backLabel }}"
                    aria-label="{{ $backLabel }}"
                >
                    <i class="fa-solid fa-arrow-left text-xs"></i>
                </a>
                <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-2">
                        <h1 class="text-lg sm:text-xl font-bold text-[var(--foreground)] truncate">
                            @if($callerRole === 'delivery')
                                {{ $activeCounterpart['label'] ?? 'Support Desk' }}
                            @else
                                {{ $riderName }}
                            @endif
                        </h1>
                        <span class="rounded border border-[var(--border)] bg-[var(--mint-100)] px-2 py-0.5 text-[10px] font-bold uppercase text-[var(--accent-dark)]">
                            {{ $callerRole === 'delivery' ? 'Courier Dispatch' : 'Assigned Courier' }} &bull; {{ $riderVehicle }} &bull; {{ $riderStatus }}
                        </span>
                    </div>
                    <p class="text-xs text-[var(--muted-foreground)] truncate mt-0.5 tabular-nums">
                        @if($selectedJob)
                            Trip #{{ $selectedJob->tracking_code ?: $selectedJob->id }}
                            @if($selectedJob->repairRequest?->title)
                                &bull; {{ $selectedJob->repairRequest->title }}
                            @endif
                        @else
                            Direct Support Thread &bull; Courier #{{ $riderId }}
                        @endif
                    </p>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-2 shrink-0 w-full sm:w-auto">
                @if($selectedJob)
                    <a
                        href="{{ route('tracking.show', $selectedJob->id) }}"
                        class="meramot-btn-secondary flex-1 sm:flex-none min-h-[40px] font-bold"
                    >
                        <i class="fa-solid fa-location-dot text-[var(--accent-dark)]"></i>
                        <span>Route Map</span>
                    </a>
                @endif
                <a
                    href="{{ $backUrl }}"
                    class="meramot-btn-primary flex-1 sm:flex-none min-h-[40px] font-bold"
                >
                    <span>{{ $backLabel }}</span>
                </a>
            </div>
        </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-12 gap-4 items-start">
        <!-- Context Rail: Counterparts & Eligible Trips -->
        <aside class="lg:col-span-4 space-y-4">
            @if(count($counterparts ?? []) > 1 || $callerRole === 'delivery')
                <div class="meramot-panel p-4 space-y-2.5">
                    <h2 class="text-xs font-bold uppercase tracking-wider text-[var(--muted-foreground)]">
                        Conversation Partner
                    </h2>
                    <div class="flex flex-col gap-1.5">
                        @foreach($counterparts as $cp)
                            @php
                                $isCurrentCp = (int) ($cp['user_id'] ?? 0) === (int) ($activeCounterpart['user_id'] ?? 0)
                                    && ($cp['role'] ?? '') === ($activeCounterpart['role'] ?? '');
                                $cpUrl = route('support.rider-chat.show', array_filter([
                                    'riderId' => $riderId,
                                    'delivery_job_id' => $selectedJobId,
                                    'recipient_role' => $cp['role'],
                                    'partner_user_id' => $cp['user_id'],
                                ], fn ($v) => $v !== null && $v !== ''));
                            @endphp
                            <a
                                href="{{ $cpUrl }}"
                                class="{{ $isCurrentCp ? 'meramot-btn-primary !justify-between !rounded-[16px] px-3.5 py-2 min-h-[40px]' : 'meramot-console-tile flex items-center justify-between gap-2 min-h-[40px] px-3.5 py-2 text-xs font-bold text-[var(--foreground)]' }}"
                            >
                                <span class="truncate">{{ $cp['label'] }}</span>
                                <span class="text-[10px] uppercase opacity-80 shrink-0">{{ $cp['role'] }}</span>
                            </a>
                        @endforeach
                    </div>
                </div>
            @endif

            <div class="meramot-panel p-4 space-y-2.5">
                <div class="flex items-center justify-between gap-2">
                    <h2 class="text-xs font-bold uppercase tracking-wider text-[var(--muted-foreground)]">
                        {{ in_array($callerRole, ['admin', 'delivery'], true) ? 'Trips & General Support' : 'Active Delivery Trips' }}
                    </h2>
                    <span class="rounded bg-[var(--mint-100)] border border-[var(--border)] px-2 py-0.5 text-[10px] font-bold text-[var(--foreground)] tabular-nums">
                        {{ $activeJobsCount ?? $eligibleJobs->count() }} Active
                    </span>
                </div>

                <div class="space-y-1.5 max-h-72 overflow-y-auto -mx-2 px-2 py-2">
                    @if(in_array($callerRole, ['admin', 'delivery'], true))
                        <a
                            href="{{ route('support.rider-chat.show', ['riderId' => $riderId]) }}"
                            class="block text-xs transition {{ $selectedJobId === null ? 'meramot-btn-primary !justify-between !rounded-[16px] px-3.5 py-2.5 font-bold' : 'meramot-console-tile px-3.5 py-2.5 text-[var(--foreground)]' }}"
                        >
                            <div class="flex items-center justify-between gap-2">
                                <span class="truncate">General Support Dispatch</span>
                                <span class="text-[10px] uppercase opacity-80 shrink-0">Direct</span>
                            </div>
                        </a>
                    @endif

                    @forelse($eligibleJobs as $ej)
                        @php
                            $isCurrentJob = (int) $ej->id === (int) ($selectedJobId ?? 0);
                            $jobTitle = $ej->repairRequest?->title ?: ('Trip #' . ($ej->tracking_code ?: $ej->id));
                            $ejUrl = route('support.rider-chat.show', array_filter([
                                'riderId' => $riderId,
                                'delivery_job_id' => $ej->id,
                            ]));
                        @endphp
                        <a
                            href="{{ $ejUrl }}"
                            class="block text-xs transition {{ $isCurrentJob ? 'meramot-btn-primary !block !rounded-[16px] px-3.5 py-2.5 text-left' : 'meramot-console-tile px-3.5 py-2.5 text-[var(--foreground)]' }}"
                        >
                            <div class="flex items-center justify-between gap-2">
                                <span class="font-bold truncate">{{ $jobTitle }}</span>
                                <span class="text-[10px] font-mono uppercase shrink-0 opacity-85">{{ $ej->status }}</span>
                            </div>
                            <p class="mt-0.5 text-[11px] truncate opacity-80 tabular-nums">
                                {{ $ej->tracking_code ?: ('Job #' . $ej->id) }}
                            </p>
                        </a>
                    @empty
                        @if(!in_array($callerRole, ['admin', 'delivery'], true))
                            <p class="text-xs text-[var(--muted-foreground)] py-2">No active assigned deliveries found.</p>
                        @endif
                    @endforelse
                </div>
            </div>
        </aside>

        <!-- Main Conversation Panel -->
        <section class="lg:col-span-8 meramot-panel flex flex-col min-h-[420px] h-[65dvh] lg:h-[calc(100dvh-15rem)] max-h-[680px] overflow-hidden">
            <!-- Thread Bar -->
            <div class="px-4 py-3 border-b border-[var(--border)] bg-[var(--mint-100)] flex items-center justify-between gap-3">
                <div class="min-w-0">
                    <p class="text-xs font-bold text-[var(--foreground)] truncate">
                        Chatting with {{ $activeCounterpart['name'] ?? $riderName }}
                    </p>
                    <p class="text-[11px] text-[var(--muted-foreground)] truncate tabular-nums">
                        {{ $selectedJob ? ('Scoped to Trip #' . ($selectedJob->tracking_code ?: $selectedJob->id)) : 'Direct Support Channel' }}
                    </p>
                </div>
                <span class="rounded border border-[var(--border)] bg-[var(--card)] px-2.5 py-0.5 text-[10px] font-bold uppercase text-[var(--muted-foreground)] shrink-0">
                    {{ strtoupper($callerRole) }}
                </span>
            </div>

            <!-- Message Stream -->
            <div
                x-ref="stream"
                id="chat-messages"
                style="background-color: color-mix(in srgb, var(--background) 55%, transparent);"
                class="flex-1 overflow-y-auto p-4 space-y-3"
            >
                <template x-if="messages.length === 0">
                    <div class="h-full flex flex-col items-center justify-center text-center px-4 py-12 text-[var(--muted-foreground)]">
                        <i class="fa-regular fa-comments text-2xl mb-2 opacity-65"></i>
                        <p class="text-xs font-semibold">No messages in this thread yet.</p>
                        <p class="text-[11px] mt-0.5">Send a message below to start coordinating.</p>
                    </div>
                </template>

                <template x-for="msg in messages" :key="msg.id">
                    <div class="flex" :class="Number(msg.sender_user_id) === currentUserId ? 'justify-end' : 'justify-start'">
                        <div
                            class="max-w-[85%] sm:max-w-[75%] rounded-lg px-3.5 py-2.5 border shadow-sm break-words"
                            :class="Number(msg.sender_user_id) === currentUserId
                                ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] border-[var(--accent-dark)]'
                                : 'bg-[var(--card)] text-[var(--foreground)] border-[var(--border)]'"
                        >
                            <div class="flex items-center justify-between gap-3 mb-1 text-[10px] font-bold opacity-80">
                                <span x-text="msg.sender_name || msg.sender_role"></span>
                                <span class="uppercase" x-text="msg.sender_role"></span>
                            </div>
                            <p class="text-xs sm:text-sm leading-relaxed whitespace-pre-line break-words" x-text="msg.message"></p>
                            <span
                                class="block text-[10px] mt-1 text-right opacity-75 tabular-nums"
                                x-text="formatMessageTime(msg)"
                            ></span>
                        </div>
                    </div>
                </template>
            </div>

            <!-- Inline Error Alert -->
            <div
                x-show="errorMsg"
                x-cloak
                class="mx-4 mt-2 rounded-md border border-rose-300 dark:border-rose-700/60 bg-rose-50 dark:bg-rose-950/40 px-3 py-2 text-xs font-semibold text-rose-900 dark:text-rose-200 flex items-center justify-between gap-2"
            >
                <span x-text="errorMsg"></span>
                <button type="button" @click="errorMsg = ''" class="font-bold text-rose-700 dark:text-rose-300 hover:text-rose-900">&times;</button>
            </div>

            <!-- Composer Form -->
            <form
                method="POST"
                action="{{ route('support.rider-chat.send') }}"
                @submit.prevent="sendMessage()"
                class="p-3 sm:p-4 border-t border-[var(--border)] bg-[var(--mint-100)] flex items-end gap-2"
            >
                @csrf
                <input type="hidden" name="rider_id" :value="riderId">
                <template x-if="selectedJobId">
                    <input type="hidden" name="delivery_job_id" :value="selectedJobId">
                </template>
                <input type="hidden" name="recipient_role" :value="activeCounterpart?.role || ''">
                <input type="hidden" name="recipient_user_id" :value="activeCounterpart?.user_id || ''">

                <input
                    type="text"
                    name="message"
                    x-model="draft"
                    maxlength="2000"
                    autocomplete="off"
                    placeholder="Write a message..."
                    class="flex-1 min-w-0 min-h-[42px] rounded-md border border-[var(--border)] bg-white dark:bg-[var(--background)] px-3.5 py-2.5 text-base sm:text-sm text-[var(--foreground)] placeholder:text-[var(--muted-foreground)] outline-none focus:border-[var(--accent-dark)]"
                >
                <button
                    type="submit"
                    :disabled="sending || !draft.trim()"
                    class="meramot-btn-primary shrink-0 min-h-[42px] px-4 py-2.5 text-xs sm:text-sm font-bold"
                >
                    <i class="fa-solid fa-paper-plane text-xs"></i>
                    <span x-text="sending ? 'Sending...' : 'Send'">Send</span>
                </button>
            </form>
        </section>
    </div>
</div>

<script>
    window.meramotRiderChat = function (cfg) {
        return {
            riderId: Number(cfg.riderId),
            currentUserId: Number(cfg.currentUserId),
            callerRole: String(cfg.callerRole || ''),
            selectedJobId: cfg.selectedJobId ? Number(cfg.selectedJobId) : null,
            activeCounterpart: cfg.activeCounterpart || null,
            chatChannel: String(cfg.chatChannel || ''),
            authorizedChannels: Array.isArray(cfg.authorizedChannels) ? cfg.authorizedChannels : [],
            sendUrl: cfg.sendUrl || '/support/rider-chat/send',
            messagesUrl: cfg.messagesUrl || ('/support/rider-chat/' + cfg.riderId + '/messages'),
            messages: Array.isArray(cfg.initialMessages) ? cfg.initialMessages : [],
            draft: '',
            sending: false,
            errorMsg: '',
            pollTimer: null,
            _boundHandler: null,
            _readyListener: null,
            _windowMsgListener: null,
            _softNavListener: null,

            init() {
                window.__MERAMOT_ACTIVE_RIDER_CHAT__ = {
                    rider_id: this.riderId,
                    delivery_job_id: this.selectedJobId
                };

                this.$nextTick(() => this.scrollToBottom());

                this._boundHandler = (payload) => this.handleIncoming(payload);
                this.bindRealtimeChannels();

                this._readyListener = () => this.bindRealtimeChannels();
                window.addEventListener('meramot-realtime-ready', this._readyListener);

                this._windowMsgListener = (ev) => this.handleIncoming(ev?.detail);
                window.addEventListener('meramot-rider-chat-message', this._windowMsgListener);

                this._softNavListener = () => this.cleanup();
                window.addEventListener('meramot-softnav-start', this._softNavListener);

                const pusherEnabled = Boolean(window.__MERAMOT_PUSHER__ && window.__MERAMOT_PUSHER__.enabled);
                if (!pusherEnabled || (window.MeramotRealtime && typeof window.MeramotRealtime.isEnabled === 'function' && !window.MeramotRealtime.isEnabled())) {
                    this.startPolling();
                }
            },

            startPolling() {
                if (this.pollTimer) return;
                this.pollTimer = setInterval(() => this.pollMessages(), 5000);
            },

            stopPolling() {
                if (this.pollTimer) {
                    clearInterval(this.pollTimer);
                    this.pollTimer = null;
                }
            },

            cleanup() {
                this.stopPolling();
                if (this._readyListener) {
                    window.removeEventListener('meramot-realtime-ready', this._readyListener);
                    this._readyListener = null;
                }
                if (this._windowMsgListener) {
                    window.removeEventListener('meramot-rider-chat-message', this._windowMsgListener);
                    this._windowMsgListener = null;
                }
                if (this._softNavListener) {
                    window.removeEventListener('meramot-softnav-start', this._softNavListener);
                    this._softNavListener = null;
                }
                if (window.__MERAMOT_ACTIVE_RIDER_CHAT__ && Number(window.__MERAMOT_ACTIVE_RIDER_CHAT__.rider_id) === this.riderId) {
                    delete window.__MERAMOT_ACTIVE_RIDER_CHAT__;
                }
            },

            bindRealtimeChannels() {
                if (window.MeramotRealtime && typeof window.MeramotRealtime.isEnabled === 'function') {
                    if (!window.MeramotRealtime.isEnabled()) {
                        this.startPolling();
                        return;
                    }
                    this.stopPolling();
                }

                const channels = Array.from(new Set(
                    [this.chatChannel, ...(this.authorizedChannels || [])].filter(Boolean)
                ));
                if (channels.length === 0) return;

                if (window.MeramotRealtime && typeof window.MeramotRealtime.subscribeChannel === 'function') {
                    channels.forEach((ch) => {
                        window.MeramotRealtime.subscribeChannel(ch, 'rider-chat.message', this._boundHandler);
                    });
                    return;
                }

                window.MeramotRealtime = window.MeramotRealtime || {};
                window.MeramotRealtime._pendingSubscriptions = window.MeramotRealtime._pendingSubscriptions || [];
                channels.forEach((ch) => {
                    const exists = window.MeramotRealtime._pendingSubscriptions.some(
                        (item) => item.channelName === ch && item.eventName === 'rider-chat.message' && item.handler === this._boundHandler
                    );
                    if (!exists) {
                        window.MeramotRealtime._pendingSubscriptions.push({
                            channelName: ch,
                            eventName: 'rider-chat.message',
                            handler: this._boundHandler
                        });
                    }
                });
            },

            matchesCurrentThread(msg) {
                if (!msg || Number(msg.rider_id) !== this.riderId) return false;

                const msgJobId = msg.delivery_job_id !== null && msg.delivery_job_id !== undefined
                    ? Number(msg.delivery_job_id)
                    : null;

                if (this.selectedJobId !== null) {
                    if (msgJobId !== this.selectedJobId) return false;
                } else if (this.callerRole === 'delivery' || this.callerRole === 'admin') {
                    if (msgJobId !== null) return false;
                }

                if (this.callerRole === 'delivery' && this.activeCounterpart && this.activeCounterpart.user_id) {
                    const partnerId = Number(this.activeCounterpart.user_id);
                    const senderId = Number(msg.sender_user_id);
                    const recipientId = Number(msg.recipient_user_id);
                    if (this.activeCounterpart.role === 'ADMIN') {
                        return String(msg.sender_role || '').toUpperCase() === 'ADMIN' || recipientId === partnerId || senderId === partnerId;
                    }
                    return senderId === partnerId || recipientId === partnerId;
                }

                return true;
            },

            appendUnique(msg) {
                if (!msg || msg.id === undefined || msg.id === null) return false;
                const idNum = Number(msg.id);
                if (this.messages.some((m) => Number(m.id) === idNum)) {
                    return false;
                }
                this.messages.push(msg);
                this.$nextTick(() => this.scrollToBottom());
                return true;
            },

            handleIncoming(msg) {
                if (!this.matchesCurrentThread(msg)) return;
                this.appendUnique(msg);
            },

            scrollToBottom() {
                const el = this.$refs.stream;
                if (el) {
                    el.scrollTop = el.scrollHeight;
                }
            },

            formatMessageTime(msg) {
                if (!msg) return '';
                if (msg.formatted_time && String(msg.formatted_time).trim() !== '') {
                    return String(msg.formatted_time);
                }
                if (!msg.created_at) return '';
                try {
                    const dt = new Date(msg.created_at);
                    if (Number.isNaN(dt.getTime())) return '';
                    const datePart = new Intl.DateTimeFormat('en-GB', {
                        timeZone: 'Asia/Dhaka',
                        day: '2-digit',
                        month: 'short',
                        year: 'numeric'
                    }).format(dt);
                    const timePart = new Intl.DateTimeFormat('en-US', {
                        timeZone: 'Asia/Dhaka',
                        hour: 'numeric',
                        minute: '2-digit',
                        hour12: true
                    }).format(dt);
                    return datePart + ', ' + timePart;
                } catch (e) {
                    return '';
                }
            },

            async pollMessages() {
                try {
                    const lastId = this.messages.length > 0
                        ? Math.max(...this.messages.map((m) => Number(m.id) || 0))
                        : 0;
                    const params = new URLSearchParams();
                    if (lastId > 0) params.set('after_id', String(lastId));
                    if (this.selectedJobId) params.set('delivery_job_id', String(this.selectedJobId));
                    if (this.activeCounterpart?.role) params.set('recipient_role', String(this.activeCounterpart.role));
                    if (this.activeCounterpart?.user_id) params.set('partner_user_id', String(this.activeCounterpart.user_id));

                    const resp = await fetch(this.messagesUrl + '?' + params.toString(), {
                        headers: { 'Accept': 'application/json' },
                        credentials: 'same-origin'
                    });
                    if (!resp.ok) return;
                    const json = await resp.json();
                    const list = json?.data?.messages;
                    if (Array.isArray(list)) {
                        list.forEach((m) => this.handleIncoming(m));
                    }
                } catch (e) {
                    // Preserve existing stream silently on transient poll failure
                }
            },

            async sendMessage() {
                const text = String(this.draft || '').trim();
                if (!text || this.sending) return;

                this.sending = true;
                this.errorMsg = '';

                const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
                const payload = {
                    rider_id: this.riderId,
                    message: text
                };
                if (this.selectedJobId) {
                    payload.delivery_job_id = this.selectedJobId;
                }
                if (this.activeCounterpart?.role) {
                    payload.recipient_role = this.activeCounterpart.role;
                }
                if (this.activeCounterpart?.user_id) {
                    payload.recipient_user_id = Number(this.activeCounterpart.user_id);
                }

                try {
                    const resp = await fetch(this.sendUrl, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrf
                        },
                        credentials: 'same-origin',
                        body: JSON.stringify(payload)
                    });

                    const json = await resp.json().catch(() => ({}));
                    if (!resp.ok) {
                        const firstValidationErr = json?.errors
                            ? Object.values(json.errors).flat()[0]
                            : null;
                        this.errorMsg = firstValidationErr || json?.message || 'Unable to send message.';
                        return;
                    }

                    if (json?.data) {
                        this.appendUnique(json.data);
                    }
                    this.draft = '';
                } catch (e) {
                    this.errorMsg = 'Network error while sending message. Please try again.';
                } finally {
                    this.sending = false;
                }
            }
        };
    };
</script>
@endsection
