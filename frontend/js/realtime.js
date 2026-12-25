(function () {
    'use strict';

    if (window.MeramotRealtime && window.MeramotRealtime.__initialized) return;

    const preQueued = Array.isArray(window.MeramotRealtime?._pendingSubscriptions)
        ? window.MeramotRealtime._pendingSubscriptions.slice()
        : [];

    const cfg = window.__MERAMOT_PUSHER__;
    if (!cfg || !cfg.enabled || !cfg.key || typeof window.Pusher !== 'function') {
        window.MeramotRealtime = {
            __initialized: true,
            enabled: false,
            isEnabled: () => false,
            subscribeChannel: () => false,
            refreshActiveRegions: () => {}
        };
        window.dispatchEvent(new CustomEvent('meramot-realtime-ready', { detail: window.MeramotRealtime }));
        return;
    }

    const SAFE_REFRESH_REGIONS = [
        'notifications-center',
        'customer-requests-list',
        'delivery-jobs-queue',
        'vendor-bidding-board',
        'admin-sms-pro',
        'admin-vendors-directory',
        'admin-payouts-table',
        'admin-ledger-journal',
        'admin-warranties-claims',
        'admin-moderation-audit'
    ];

    let lastRefreshAt = 0;
    let pendingTimer = null;

    function getCsrfToken() {
        return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    }

    function isUserBusy() {
        const active = document.activeElement;
        if (active) {
            if (['INPUT', 'TEXTAREA', 'SELECT'].includes(active.tagName) || active.isContentEditable) {
                return true;
            }
        }
        return Boolean(document.querySelector('[role="dialog"]:not(.hidden)'));
    }

    function isViewingRiderChat(data) {
        const path = String(window.location.pathname || '');
        if (!path.startsWith('/support/rider-chat/')) return false;
        const activeMeta = window.__MERAMOT_ACTIVE_RIDER_CHAT__;
        if (activeMeta && data && data.rider_id != null) {
            return Number(activeMeta.rider_id) === Number(data.rider_id);
        }
        if (data && data.rider_id != null) {
            return path === '/support/rider-chat/' + String(data.rider_id);
        }
        return true;
    }

    function refreshActiveRegions(candidateIds) {
        if (!window.MeramotLiveNav || typeof window.MeramotLiveNav.visit !== 'function') return;

        const present = (Array.isArray(candidateIds) ? candidateIds : []).filter((id) => {
            return Boolean(document.querySelector('[data-live-region="' + CSS.escape(id) + '"]'));
        });
        if (present.length === 0) return;

        const run = () => {
            if (isUserBusy()) return;
            lastRefreshAt = Date.now();
            window.MeramotLiveNav.visit(window.location.href, {
                regionId: present[0],
                syncRegions: present.join(','),
                pushState: false,
                silent: true
            });
        };

        const elapsed = Date.now() - lastRefreshAt;
        if (elapsed >= 1500) {
            run();
            return;
        }

        if (pendingTimer) clearTimeout(pendingTimer);
        pendingTimer = setTimeout(run, 1500 - elapsed);
    }

    const pusher = new window.Pusher(cfg.key, {
        cluster: cfg.cluster || 'ap2',
        forceTLS: true,
        channelAuthorization: {
            endpoint: cfg.auth_endpoint || '/realtime/auth',
            transport: 'ajax',
            headers: {
                'X-CSRF-TOKEN': getCsrfToken()
            }
        }
    });

    const subscribed = {};
    const boundHandlers = {};
    const seenRiderChatMessageIds = new Set();

    function trackSeenRiderChatMessage(id) {
        if (id === null || id === undefined || id === '') return false;
        const key = String(id);
        if (seenRiderChatMessageIds.has(key)) {
            return true;
        }
        seenRiderChatMessageIds.add(key);
        if (seenRiderChatMessageIds.size > 250) {
            const oldestKey = seenRiderChatMessageIds.values().next().value;
            if (oldestKey !== undefined) {
                seenRiderChatMessageIds.delete(oldestKey);
            }
        }
        return false;
    }

    function handleRiderChatMessage(data) {
        if (!data) return;
        if (data.id !== undefined && data.id !== null && trackSeenRiderChatMessage(data.id)) {
            return;
        }

        window.dispatchEvent(new CustomEvent('meramot-rider-chat-message', { detail: data || {} }));

        if (Number(data.sender_user_id) === Number(cfg.user_id)) {
            return;
        }
        if (isViewingRiderChat(data)) {
            return;
        }

        const sender = String(data.sender_name || 'Courier Chat');
        const snippet = String(data.message || '').slice(0, 90);
        window.dispatchEvent(new CustomEvent('meramot-toast', {
            detail: {
                message: sender + ': ' + snippet,
                type: 'success'
            }
        }));
    }

    function ensureChannel(channelName) {
        const clean = String(channelName || '').trim();
        if (!clean) return null;
        if (!subscribed[clean]) {
            subscribed[clean] = pusher.subscribe(clean);
        }
        return subscribed[clean];
    }

    function bindOnce(channelName, eventName, handler) {
        const cleanChannel = String(channelName || '').trim();
        const cleanEvent = String(eventName || '').trim();
        if (!cleanChannel || !cleanEvent || typeof handler !== 'function') return false;

        const channel = ensureChannel(cleanChannel);
        if (!channel) return false;

        if (!boundHandlers[cleanChannel]) {
            boundHandlers[cleanChannel] = {};
        }
        if (!boundHandlers[cleanChannel][cleanEvent]) {
            boundHandlers[cleanChannel][cleanEvent] = new Set();
        }

        if (boundHandlers[cleanChannel][cleanEvent].has(handler)) {
            return true;
        }

        boundHandlers[cleanChannel][cleanEvent].add(handler);
        channel.bind(cleanEvent, handler);
        return true;
    }

    (Array.isArray(cfg.channels) ? cfg.channels : []).forEach((channelName) => {
        if (!channelName) return;
        ensureChannel(channelName);

        if (channelName.startsWith('private-user.')) {
            bindOnce(channelName, 'notification.created', (data) => {
                window.dispatchEvent(new CustomEvent('meramot-realtime-notification', { detail: data || {} }));

                if (data && !data.is_muted) {
                    const summary = data.message ? ' — ' + String(data.message).slice(0, 110) : '';
                    const msg = String(data.title || 'New notification') + summary;
                    window.dispatchEvent(new CustomEvent('meramot-toast', {
                        detail: {
                            message: msg,
                            type: data.severity === 'danger' ? 'error' : 'success'
                        }
                    }));
                }

                refreshActiveRegions(SAFE_REFRESH_REGIONS);
            });

            bindOnce(channelName, 'rider-chat.message', handleRiderChatMessage);
        }

        if (channelName === 'private-role.admins') {
            bindOnce(channelName, 'rider-chat.message', handleRiderChatMessage);
        }

        if (channelName === 'private-role.vendors') {
            bindOnce(channelName, 'lead.created', (data) => {
                window.dispatchEvent(new CustomEvent('meramot-realtime-lead', { detail: data || {} }));
                refreshActiveRegions(['vendor-bidding-board']);
            });
        }
    });

    preQueued.forEach((entry) => {
        if (entry && entry.channelName && entry.eventName && typeof entry.handler === 'function') {
            bindOnce(entry.channelName, entry.eventName, entry.handler);
        }
    });

    window.MeramotRealtime = {
        __initialized: true,
        enabled: true,
        isEnabled: () => true,
        pusher,
        channels: subscribed,
        subscribeChannel: bindOnce,
        refreshActiveRegions
    };

    window.dispatchEvent(new CustomEvent('meramot-realtime-ready', { detail: window.MeramotRealtime }));
})();
