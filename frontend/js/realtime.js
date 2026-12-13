(function () {
    'use strict';

    if (window.MeramotRealtime) return;

    const cfg = window.__MERAMOT_PUSHER__;
    if (!cfg || !cfg.enabled || !cfg.key || typeof window.Pusher !== 'function') {
        window.MeramotRealtime = { enabled: false };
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
    (Array.isArray(cfg.channels) ? cfg.channels : []).forEach((channelName) => {
        if (!channelName || subscribed[channelName]) return;
        const channel = pusher.subscribe(channelName);
        subscribed[channelName] = channel;

        if (channelName.startsWith('private-user.')) {
            channel.bind('notification.created', (data) => {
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
        }

        if (channelName === 'private-role.vendors') {
            channel.bind('lead.created', (data) => {
                window.dispatchEvent(new CustomEvent('meramot-realtime-lead', { detail: data || {} }));
                refreshActiveRegions(['vendor-bidding-board']);
            });
        }
    });

    window.MeramotRealtime = {
        enabled: true,
        pusher,
        channels: subscribed,
        refreshActiveRegions
    };
})();
