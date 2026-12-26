<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" id="meramot-theme-color" content="#e4f3df">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <title>@yield('title', 'Delivery Workspace | Meramot')</title>

    <!-- Zero-Flicker Dark Mode & Low-End Hardware Initializer -->
    <script>
        try {
            if (localStorage.getItem('meramot_theme') === 'dark') {
                document.documentElement.classList.add('dark');
                document.getElementById('meramot-theme-color')?.setAttribute('content', '#0f1512');
            }
            var _nav = navigator || {};
            var _conn = _nav.connection || _nav.mozConnection || _nav.webkitConnection;
            var _lowCores = typeof _nav.hardwareConcurrency === 'number' && _nav.hardwareConcurrency > 0 && _nav.hardwareConcurrency <= 4;
            var _lowMem = typeof _nav.deviceMemory === 'number' && _nav.deviceMemory > 0 && _nav.deviceMemory <= 4;
            var _saveData = Boolean(_conn && (_conn.saveData || /(^|-)2g$/i.test(_conn.effectiveType || '')));
            var _reduced = typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            if (_lowCores || _lowMem || _saveData || _reduced) {
                document.documentElement.classList.add('meramot-low-end');
            }
            window.__MERAMOT_LOW_END__ = document.documentElement.classList.contains('meramot-low-end');
        } catch (e) {}
    </script>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Hind+Siliguri:wght@400;500;600;700&family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" media="print" onload="this.media='all'">
    @php
        $cssAssetVer = @filemtime(base_path('../frontend/src/styles/compiled.css')) ?: 1;
        $liveNavJsVer = @filemtime(base_path('../frontend/js/live-nav.js')) ?: 1;
        $consoleJsVer = @filemtime(base_path('../frontend/js/console-motion.js')) ?: 1;
        $realtimeJsVer = @filemtime(base_path('../frontend/js/realtime.js')) ?: 1;
        $meramotPusherCfg = auth()->check()
            ? app(\App\Services\RealtimeBroadcastService::class)->publicClientConfig(auth()->user())
            : ['enabled' => false];
    @endphp
    <link rel="stylesheet" href="/styles/compiled.css?v={{ $cssAssetVer }}">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    @if(request()->is('delivery/map*'))
        <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.css">
        <script src="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.js"></script>
    @endif
    <script defer src="/js/live-nav.js?v={{ $liveNavJsVer }}"></script>
    <script defer src="/js/console-motion.js?v={{ $consoleJsVer }}"></script>
    @if(!empty($meramotPusherCfg['enabled']))
        <script>
            window.__MERAMOT_PUSHER__ = @json($meramotPusherCfg);
        </script>
        <script defer src="https://js.pusher.com/8.4.0/pusher.min.js"></script>
        <script defer src="/js/realtime.js?v={{ $realtimeJsVer }}"></script>
    @endif
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.x.x/dist/cdn.min.js"></script>

    <style>
        :root {
            --background: #E4FCD5;
            --foreground: #203126;
            --card: rgba(247, 254, 244, 0.95);
            --card-foreground: #203126;
            --border: #556c527a;
            --mint-50: #f3fbf0;
            --mint-100: #e4f3df;
            --mint-200: #cbe5c4;
            --muted-foreground: #5e6d64;
            --accent-dark: #163625;
            --accent-foreground: #ffffff;
            --tile-border-idle: #7fd49e;
            --tile-border-hover: #14532d;
            --tile-ring-hover: rgba(20, 83, 45, 0.20);
            --tile-shadow-idle: 0 4px 16px -4px rgba(18, 52, 31, 0.10), 0 1px 3px rgba(18, 52, 31, 0.06);
            --tile-shadow-hover: 0 0 0 2px #14532d, 0 0 0 6px rgba(20, 83, 45, 0.15), 0 24px 44px -14px rgba(15, 42, 26, 0.28), 0 10px 20px -8px rgba(20, 83, 45, 0.18);
            --console-highlight: #14532d;
            --console-glow: rgba(20, 83, 45, 0.22);
            --console-sheen: rgba(255, 255, 255, 0.55);
            --console-ease: cubic-bezier(0.22, 1, 0.36, 1);
        }
        .dark {
            --background: #0f1512;
            --foreground: #f0fde8;
            --card: rgba(20, 30, 24, 0.94);
            --card-foreground: #c8e0c2;
            --border: rgba(74, 222, 128, 0.20);
            --mint-50: #111814;
            --mint-100: #1a241e;
            --mint-200: #263830;
            --muted-foreground: #b4c9b0;
            --accent-dark: #39ff7a;
            --accent-foreground: #07190d;
            --tile-border-idle: rgba(74, 222, 128, 0.28);
            --tile-border-hover: #39ff7a;
            --tile-ring-hover: rgba(57, 255, 122, 0.30);
            --tile-shadow-idle: 0 8px 24px -8px rgba(0, 0, 0, 0.50), inset 0 1px 0 rgba(255, 255, 255, 0.04);
            --tile-shadow-hover: 0 0 0 2px #39ff7a, 0 0 26px -2px rgba(57, 255, 122, 0.48), 0 26px 50px -14px rgba(0, 0, 0, 0.78), inset 0 1px 0 rgba(57, 255, 122, 0.35);
            --console-highlight: #39ff7a;
            --console-glow: rgba(57, 255, 122, 0.40);
            --console-sheen: rgba(57, 255, 122, 0.14);
        }
        html, body {
            overflow-x: clip;
            max-width: 100vw;
            width: 100%;
            background-color: var(--background);
            color: var(--foreground);
            font-family: Inter, "Hind Siliguri", -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            letter-spacing: -0.01em;
            min-height: 100dvh;
        }
        body {
            background-image:
                radial-gradient(920px 460px at 50% -110px, rgba(255, 255, 255, 0.52), transparent 72%),
                radial-gradient(640px 360px at 100% 0%, rgba(127, 212, 158, 0.20), transparent 70%);
            background-attachment: scroll;
        }
        .dark body {
            background-image:
                radial-gradient(960px 520px at 50% -140px, rgba(57, 255, 122, 0.09), transparent 68%),
                radial-gradient(680px 420px at 100% 0%, rgba(16, 185, 129, 0.07), transparent 66%);
            background-attachment: scroll;
        }
        @media (max-width: 1024px) {
            body, .dark body { background-attachment: scroll; }
        }
        a, button, input, select, textarea, summary, label {
            touch-action: manipulation;
        }
        h1, h2, h3, h4 {
            letter-spacing: -0.02em;
        }
        [x-cloak] { display: none !important; }
        input:not([type="checkbox"]):not([type="radio"]):not([type="range"]):focus-visible,
        select:focus-visible,
        textarea:focus-visible {
            box-shadow: 0 0 0 3px rgba(36, 66, 41, 0.14);
        }
        .dark input:not([type="checkbox"]):not([type="radio"]):not([type="range"]):focus-visible,
        .dark select:focus-visible,
        .dark textarea:focus-visible {
            box-shadow: 0 0 0 3px rgba(181, 228, 168, 0.22);
        }
        .leaflet-container img,
        .leaflet-tile,
        .leaflet-marker-icon,
        .leaflet-marker-shadow {
            max-width: none !important;
            max-height: none !important;
        }
        /* Prevent hover-raised PlayStation/console tiles from clipping at side edges */
        [data-live-region]:has(.meramot-shop-tile, .meramot-console-tile) {
            overflow-x: visible !important;
            overflow-y: visible !important;
        }
        .meramot-perf-card:hover,
        .meramot-perf-card:focus-within {
            content-visibility: visible;
        }
        .overflow-y-auto .meramot-console-tile:hover,
        .overflow-y-auto .meramot-console-tile:focus-visible,
        .overflow-y-auto .meramot-shop-tile:hover,
        .overflow-y-auto .meramot-shop-tile:focus-visible,
        .overflow-hidden .meramot-console-tile:hover,
        .overflow-hidden .meramot-console-tile:focus-visible,
        .overflow-hidden .meramot-shop-tile:hover,
        .overflow-hidden .meramot-shop-tile:focus-visible {
            transform: translateY(-3px) scale(1.005);
        }
        @media (max-width: 639px) and (hover: hover) {
            .meramot-shop-tile:hover,
            .meramot-shop-tile:focus-visible,
            .meramot-console-tile:hover,
            .meramot-console-tile:focus-visible {
                transform: translateY(-4px) scale(1.006);
            }
        }
        /* Compositor-friendly cards: drop per-card backdrop blur & idle GPU layer promotion */
        .meramot-panel,
        .meramot-shop-tile,
        .meramot-console-tile {
            backdrop-filter: none;
            -webkit-backdrop-filter: none;
            will-change: auto;
        }
        .meramot-shop-tile,
        .meramot-console-tile {
            transition: transform 210ms var(--console-ease), border-color 150ms ease, box-shadow 210ms var(--console-ease), background-color 150ms ease;
        }
        .meramot-shop-tile:hover,
        .meramot-shop-tile:focus-visible,
        .meramot-console-tile:hover,
        .meramot-console-tile:focus-visible,
        .meramot-console-enter {
            will-change: transform;
        }
        html.meramot-low-end header,
        html.meramot-low-end #meramot-mobile-bottom-nav,
        html.meramot-low-end .backdrop-blur-md,
        html.meramot-low-end .backdrop-blur-xl,
        html.meramot-low-end .backdrop-blur-sm {
            backdrop-filter: none !important;
            -webkit-backdrop-filter: none !important;
        }
        html.meramot-low-end header,
        html.meramot-low-end #meramot-mobile-bottom-nav {
            background-color: rgba(247, 254, 244, 0.97);
        }
        html.dark.meramot-low-end header,
        html.dark.meramot-low-end #meramot-mobile-bottom-nav {
            background-color: rgba(15, 21, 18, 0.97);
        }
        html.meramot-low-end .meramot-shop-tile::before,
        html.meramot-low-end .meramot-console-tile::before {
            display: none !important;
        }
        html.meramot-low-end .meramot-shop-tile,
        html.meramot-low-end .meramot-console-tile {
            transition: transform 140ms var(--console-ease), border-color 120ms ease;
        }
        html.meramot-low-end .meramot-shop-tile:hover,
        html.meramot-low-end .meramot-shop-tile:focus-visible,
        html.meramot-low-end .meramot-console-tile:hover,
        html.meramot-low-end .meramot-console-tile:focus-visible {
            box-shadow: 0 0 0 2px var(--tile-border-hover), 0 8px 18px -6px rgba(15, 42, 26, 0.22);
        }
        html.dark.meramot-low-end .meramot-shop-tile:hover,
        html.dark.meramot-low-end .meramot-shop-tile:focus-visible,
        html.dark.meramot-low-end .meramot-console-tile:hover,
        html.dark.meramot-low-end .meramot-console-tile:focus-visible {
            box-shadow: 0 0 0 2px #39ff7a, 0 8px 20px -6px rgba(57, 255, 122, 0.32);
        }
        html.meramot-low-end .meramot-console-enter {
            animation: none !important;
            opacity: 1 !important;
            transform: none !important;
        }
        #meramot-sandbox-otp-hud {
            z-index: 70;
        }
        @media (max-width: 767px) {
            .delivery-mobile-drawer-closed {
                visibility: hidden;
                pointer-events: none;
            }
        }
    </style>
</head>
<body class="min-h-[100dvh] flex flex-col md:flex-row bg-[var(--background)] text-[var(--foreground)] antialiased" x-data="{
    sidebarOpen: false,
    darkMode: localStorage.getItem('meramot_theme') === 'dark',
    deleteConfirmOpen: false,
    deleteConfirmTitle: 'Confirm action?',
    deleteConfirmItem: '',
    deleteConfirmMessage: 'This action cannot be undone.',
    deleteConfirmCta: 'Confirm',
    deleteConfirmForm: null,
    deleteConfirmSubmitting: false,
    openDeleteConfirm(form) {
        this.deleteConfirmForm = form;
        this.deleteConfirmTitle = form.dataset.confirmTitle || 'Delete permanently?';
        this.deleteConfirmItem = form.dataset.confirmItem || '';
        this.deleteConfirmMessage = form.dataset.confirmMessage || 'This action is permanent and cannot be undone.';
        this.deleteConfirmCta = form.dataset.confirmCta || 'Delete Permanently';
        this.deleteConfirmSubmitting = false;
        this.deleteConfirmOpen = true;
    },
    cancelDeleteConfirm() {
        if (this.deleteConfirmSubmitting) return;
        this.deleteConfirmOpen = false;
        this.deleteConfirmForm = null;
    },
    proceedDeleteConfirm() {
        if (!this.deleteConfirmForm || this.deleteConfirmSubmitting) return;
        this.deleteConfirmSubmitting = true;
        this.deleteConfirmForm.dataset.confirmed = 'true';
        HTMLFormElement.prototype.submit.call(this.deleteConfirmForm);
    },
    toastVisible: false,
    toastMessage: '',
    toastType: 'success',
    toastTimer: null,
    showToast(detail) {
        this.toastMessage = (detail && detail.message) ? detail.message : 'Action completed';
        this.toastType = (detail && detail.type) ? detail.type : 'success';
        this.toastVisible = true;
        clearTimeout(this.toastTimer);
        this.toastTimer = setTimeout(() => { this.toastVisible = false; }, 3200);
    },
    toggleDark() {
        this.darkMode = !this.darkMode;
        if (this.darkMode) {
            document.documentElement.classList.add('dark');
            localStorage.setItem('meramot_theme', 'dark');
            document.getElementById('meramot-theme-color')?.setAttribute('content', '#0f1512');
        } else {
            document.documentElement.classList.remove('dark');
            localStorage.setItem('meramot_theme', 'light');
            document.getElementById('meramot-theme-color')?.setAttribute('content', '#e4f3df');
        }
    }
}"
@meramot-toast.window="showToast($event.detail)">

    <!-- Non-Blocking Meramot Mint Toast Notification -->
    <div class="pointer-events-none fixed inset-x-0 bottom-[calc(4.75rem+env(safe-area-inset-bottom))] md:bottom-5 z-[150] flex justify-center px-3">
        <div
            x-show="toastVisible"
            x-cloak
            x-transition:enter="transition ease-out duration-200"
            x-transition:enter-start="opacity-0 translate-y-2"
            x-transition:enter-end="opacity-100 translate-y-0"
            x-transition:leave="transition ease-in duration-150"
            x-transition:leave-start="opacity-100 translate-y-0"
            x-transition:leave-end="opacity-0 translate-y-2"
            class="pointer-events-auto w-full sm:w-auto sm:min-w-[260px] max-w-md rounded-2xl border border-[var(--border)] bg-[var(--accent-dark)] px-4 py-3 text-xs font-medium text-[var(--accent-foreground)] shadow-xl backdrop-blur-md flex items-center gap-3"
        >
            <i class="fa-solid shrink-0 text-sm" :class="toastType === 'error' ? 'fa-circle-exclamation text-rose-300' : (toastType === 'warning' ? 'fa-triangle-exclamation text-amber-300' : 'fa-circle-check text-emerald-300')"></i>
            <span x-text="toastMessage" class="flex-1 leading-snug"></span>
        </div>
    </div>

    <!-- Delivery Workspace Sidebar -->
    @php
        $currentPath = '/' . trim(request()->path(), '/');
        $authRider = auth()->user()?->deliveryAgent;
        $isApprovedPartner = ($authRider?->registration_status ?? 'APPROVED') === 'APPROVED';
        $openPoolCountBadge = \App\Models\DeliveryJob::whereNull('delivery_agent_id')
            ->whereIn('status', ['PENDING', 'unassigned', 'UNASSIGNED'])
            ->where(function ($query) {
                $query->whereDoesntHave('repairRequest')
                    ->orWhereHas('repairRequest', fn ($rq) => $rq->whereNotIn('status', ['CANCELLED', 'REJECTED']));
            })
            ->count();
        $navItems = [
            ['name' => 'Dashboard', 'icon' => 'fa-house', 'path' => '/delivery', 'active' => $currentPath === '/delivery' || str_starts_with($currentPath, '/delivery/order'), 'badge' => 0],
            ['name' => 'Job Queue', 'icon' => 'fa-boxes-packing', 'path' => '/delivery/jobs-queue', 'active' => $currentPath === '/delivery/jobs-queue', 'badge' => $openPoolCountBadge],
            ['name' => 'Delivery Map', 'icon' => 'fa-map-location-dot', 'path' => '/delivery/map', 'active' => $currentPath === '/delivery/map', 'badge' => 0],
            ['name' => 'Earnings', 'icon' => 'fa-wallet', 'path' => '/delivery/earnings', 'active' => $currentPath === '/delivery/earnings', 'badge' => 0],
            ['name' => 'Profile', 'icon' => 'fa-user-shield', 'path' => '/delivery/profile', 'active' => $currentPath === '/delivery/profile', 'badge' => 0],
        ];
    @endphp

    <!-- Sticky Mobile Header Bar -->
    <header class="sticky top-0 z-30 flex items-center justify-between gap-2 border-b border-[var(--border)] bg-[var(--card)]/85 px-3 py-2.5 shadow-sm backdrop-blur-xl md:hidden pt-safe">
        <div class="flex items-center gap-2.5 min-w-0">
            <button
                type="button"
                @click="sidebarOpen = !sidebarOpen"
                aria-label="Toggle Delivery Workspace Menu"
                class="flex h-9 w-9 shrink-0 items-center justify-center rounded-md border border-[var(--tile-border-idle)] bg-[var(--mint-100)] dark:bg-[var(--mint-200)] text-[var(--foreground)] shadow-sm transition hover:border-[var(--accent-dark)] hover:bg-[var(--mint-200)]"
            >
                <i class="fa-solid" :class="sidebarOpen ? 'fa-xmark' : 'fa-bars'"></i>
            </button>
            <a href="/delivery" class="flex items-center gap-2 min-w-0">
                <img src="/images/meramot.svg" alt="Meramot" width="120" height="65" decoding="async" fetchpriority="high" class="h-7 w-auto object-contain shrink-0">
                <span class="text-xs font-semibold text-[var(--foreground)] truncate">Delivery Workspace</span>
            </a>
        </div>
        <div class="flex items-center gap-1.5 shrink-0">
            <button
                type="button"
                @click="toggleDark()"
                class="flex h-8 w-8 items-center justify-center rounded-full border border-[var(--border)] bg-[var(--mint-100)] text-[var(--foreground)] transition hover:bg-[var(--mint-200)]"
                title="Toggle Light / Dark mode"
                aria-label="Toggle Light / Dark mode"
            >
                <i :class="darkMode ? 'fa-solid fa-sun text-amber-400 text-xs' : 'fa-solid fa-moon text-xs'"></i>
            </button>
            @auth
                <span class="inline-flex items-center gap-1 rounded border border-emerald-200 dark:border-emerald-700/40 bg-emerald-100 dark:bg-emerald-950/60 px-2 py-1 text-[10px] font-bold text-emerald-800 dark:text-emerald-200">
                    <span class="h-1.5 w-1.5 rounded-full bg-emerald-600 dark:bg-emerald-400"></span>
                    {{ $authRider?->status ?? 'AVAILABLE' }}
                </span>
            @endauth
        </div>
    </header>

    <aside
        class="fixed left-0 top-0 z-[110] flex h-screen w-[85vw] max-w-[290px] flex-col border-r border-[var(--border)] bg-[var(--card)] transition-transform duration-300 md:sticky md:top-0 md:w-[216px] lg:w-[256px] shrink-0 md:max-w-none md:translate-x-0"
        :class="sidebarOpen ? 'translate-x-0' : '-translate-x-full delivery-mobile-drawer-closed md:translate-x-0'"
    >
        <div class="border-b border-[var(--border)] px-5 py-5 flex items-center justify-between gap-3">
            <a href="/delivery" class="block min-w-0">
                <img src="/images/meramot.svg" alt="Meramot" class="h-10 lg:h-11 w-auto object-contain">
                <p class="mt-1 text-xs font-semibold text-[var(--muted-foreground)]">Delivery Workspace</p>
            </a>
            <button
                type="button"
                @click="sidebarOpen = false"
                aria-label="Close navigation menu"
                class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full border border-[var(--border)] bg-[var(--mint-100)] text-xs font-bold text-[var(--foreground)] md:hidden"
            >
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        @auth
            <div class="mx-4 mt-4 rounded-lg border border-[var(--border)] bg-[var(--mint-100)] px-3.5 py-3">
                <p class="truncate text-xs font-bold text-[var(--foreground)]">{{ auth()->user()->name }}</p>
                <p class="truncate font-mono text-[11px] text-[var(--muted-foreground)]">{{ $authRider?->company_email ?: auth()->user()->email }}</p>
                <span class="mt-1.5 inline-flex items-center gap-1 rounded border border-emerald-200 dark:border-emerald-700/40 bg-emerald-100 dark:bg-emerald-950/60 px-2 py-0.5 text-[10px] font-bold text-emerald-800 dark:text-emerald-200">
                    <span class="h-1.5 w-1.5 rounded-full bg-emerald-600 dark:bg-emerald-400"></span>
                    {{ $authRider?->status ?? 'AVAILABLE' }}
                </span>
            </div>
        @endauth

        <nav class="flex-1 space-y-1 overflow-y-auto px-3 lg:px-4 py-4">
            @foreach($navItems as $item)
                <a
                    href="{{ $item['path'] }}"
                    @click="sidebarOpen = false"
                    class="flex items-center justify-between gap-2 rounded-lg px-3 py-2.5 text-sm font-semibold transition {{ $item['active'] ? 'border border-[var(--border)] bg-[var(--mint-100)] text-[var(--foreground)] shadow-sm' : 'text-[var(--muted-foreground)] hover:bg-[var(--mint-100)]/60 hover:text-[var(--foreground)]' }}"
                >
                    <span class="flex items-center gap-2.5 min-w-0">
                        <i class="fa-solid {{ $item['icon'] }} w-5 shrink-0 text-center {{ $item['active'] ? 'text-[var(--accent-dark)]' : 'text-[var(--muted-foreground)]' }}"></i>
                        <span class="truncate">{{ $item['name'] }}</span>
                    </span>
                    @if(!empty($item['badge']))
                        <span class="shrink-0 rounded bg-[var(--accent-dark)] px-2 py-0.5 text-[10px] font-bold text-[var(--accent-foreground)] tabular-nums">
                            {{ $item['badge'] }}
                        </span>
                    @endif
                </a>
            @endforeach
            @if($authRider?->id && $isApprovedPartner)
                @php
                    $riderChatActive = str_starts_with($currentPath, '/support/rider-chat');
                @endphp
                <a
                    href="{{ route('support.rider-chat.show', ['riderId' => $authRider->id]) }}"
                    @click="sidebarOpen = false"
                    class="flex items-center justify-between gap-2 rounded-lg px-3 py-2.5 text-sm font-semibold transition {{ $riderChatActive ? 'border border-[var(--border)] bg-[var(--mint-100)] text-[var(--foreground)] shadow-sm' : 'text-[var(--muted-foreground)] hover:bg-[var(--mint-100)]/60 hover:text-[var(--foreground)]' }}"
                >
                    <span class="flex items-center gap-2.5 min-w-0">
                        <i class="fa-solid fa-comments w-5 shrink-0 text-center {{ $riderChatActive ? 'text-[var(--accent-dark)]' : 'text-[var(--muted-foreground)]' }}"></i>
                        <span class="truncate">Support Chat</span>
                    </span>
                </a>
            @endif
        </nav>

        <div class="border-t border-[var(--border)] p-4 pb-[calc(1rem+env(safe-area-inset-bottom))] space-y-2">
            <button
                type="button"
                @click="toggleDark()"
                class="flex w-full items-center justify-between rounded-lg px-3.5 py-2.5 text-xs font-semibold text-[var(--foreground)] bg-[var(--mint-100)]/80 border border-[var(--border)] transition hover:bg-[var(--mint-200)]"
            >
                <span class="flex items-center gap-2.5">
                    <i :class="darkMode ? 'fa-solid fa-sun text-amber-400' : 'fa-solid fa-moon text-[var(--accent-dark)]'" class="w-4 text-center"></i>
                    <span x-text="darkMode ? 'Light Mode' : 'Dark Mode'">Dark Mode</span>
                </span>
                <span class="text-[10px] text-[var(--muted-foreground)] uppercase tracking-wider" x-text="darkMode ? 'ON' : 'OFF'">OFF</span>
            </button>
            <a
                href="/"
                class="flex items-center gap-3 rounded-lg px-3.5 py-2.5 text-xs font-semibold text-[var(--muted-foreground)] transition hover:bg-[var(--mint-100)]/60 hover:text-[var(--foreground)]"
            >
                <i class="fa-solid fa-store w-5 text-center"></i>
                <span>Marketplace Home</span>
            </a>

            <form action="/delivery/logout" method="POST">
                @csrf
                <button
                    type="submit"
                    class="flex w-full items-center gap-3 rounded-lg px-3.5 py-2.5 text-sm font-semibold text-rose-700 dark:text-rose-400 transition hover:bg-rose-50 dark:hover:bg-rose-950/40 hover:text-rose-800 dark:hover:text-rose-300"
                >
                    <i class="fa-solid fa-right-from-bracket w-5 text-center"></i>
                    <span>Sign Out</span>
                </button>
            </form>
        </div>
    </aside>

    <!-- Mobile Backdrop -->
    <div
        x-show="sidebarOpen"
        x-cloak
        @click="sidebarOpen = false"
        class="fixed inset-0 z-[105] bg-black/30 md:hidden"
    ></div>

    <!-- Non-Blocking Confirmation Pop-Up Modal -->
    <div
        x-show="deleteConfirmOpen"
        x-cloak
        @keydown.escape.window="if (deleteConfirmOpen) cancelDeleteConfirm()"
        @meramot-confirm-delete.window="openDeleteConfirm($event.detail.form)"
        class="fixed inset-0 z-[120] flex items-center justify-center p-4"
        role="dialog"
        aria-modal="true"
        aria-labelledby="meramot-delivery-confirm-title"
    >
        <div
            x-show="deleteConfirmOpen"
            x-transition:enter="transition ease-out duration-200"
            x-transition:enter-start="opacity-0"
            x-transition:enter-end="opacity-100"
            x-transition:leave="transition ease-in duration-150"
            x-transition:leave-start="opacity-100"
            x-transition:leave-end="opacity-0"
            class="absolute inset-0 bg-[#0b1f14]/55 backdrop-blur-sm"
            @click="cancelDeleteConfirm()"
        ></div>

        <div
            x-show="deleteConfirmOpen"
            x-transition:enter="transition ease-out duration-200"
            x-transition:enter-start="opacity-0 scale-95 translate-y-2"
            x-transition:enter-end="opacity-100 scale-100 translate-y-0"
            x-transition:leave="transition ease-in duration-150"
            x-transition:leave-start="opacity-100 scale-100 translate-y-0"
            x-transition:leave-end="opacity-0 scale-95 translate-y-2"
            class="relative z-[121] w-full max-w-md overflow-hidden rounded-[22px] border border-[var(--border)] bg-[var(--card)] shadow-[0_24px_64px_rgba(11,31,20,0.28)]"
        >
            <div class="h-1.5 w-full bg-gradient-to-r from-rose-500 via-rose-600 to-amber-500"></div>

            <div class="p-6 sm:p-7 text-center">
                <div class="mx-auto mb-4 flex h-14 w-14 items-center justify-center rounded-lg border border-rose-200 bg-rose-50 dark:border-rose-800/60 dark:bg-rose-950/50 text-rose-600 dark:text-rose-300 shadow-inner">
                    <i class="fa-solid fa-triangle-exclamation text-xl"></i>
                </div>

                <h2 id="meramot-delivery-confirm-title" class="text-lg sm:text-xl font-bold tracking-tight text-[var(--foreground)]" x-text="deleteConfirmTitle"></h2>

                <template x-if="deleteConfirmItem">
                    <div class="mt-3 inline-flex max-w-full items-center gap-2 rounded-md border border-[var(--border)] bg-[var(--background)] px-3 py-1 text-xs font-semibold text-[var(--foreground)] shadow-sm">
                        <span class="h-2 w-2 shrink-0 rounded-full bg-rose-500"></span>
                        <span class="truncate" x-text="deleteConfirmItem"></span>
                    </div>
                </template>

                <p class="mt-3 text-sm leading-relaxed text-[var(--muted-foreground)]" x-text="deleteConfirmMessage"></p>

                <div class="mt-6 grid grid-cols-2 gap-3">
                    <button
                        type="button"
                        @click="cancelDeleteConfirm()"
                        :disabled="deleteConfirmSubmitting"
                        class="meramot-btn-secondary w-full min-h-[42px] disabled:opacity-50"
                    >
                        Cancel
                    </button>
                    <button
                        type="button"
                        @click="proceedDeleteConfirm()"
                        :disabled="deleteConfirmSubmitting"
                        class="inline-flex items-center justify-center gap-2 rounded-full bg-rose-600 px-4 py-2.5 text-xs font-semibold text-white shadow-md shadow-rose-600/20 transition hover:bg-rose-700 min-h-[42px] disabled:opacity-60"
                    >
                        <i class="fa-solid" :class="deleteConfirmSubmitting ? 'fa-spinner fa-spin' : 'fa-check'"></i>
                        <span x-text="deleteConfirmSubmitting ? 'Processing...' : deleteConfirmCta"></span>
                    </button>
                </div>
            </div>
        </div>
    </div>

    <script>
        document.addEventListener('submit', function (event) {
            const form = event.target;
            if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-confirm-delete')) {
                return;
            }
            if (form.dataset.confirmed === 'true') {
                return;
            }
            event.preventDefault();
            window.dispatchEvent(new CustomEvent('meramot-confirm-delete', { detail: { form: form } }));
        });
    </script>

    <!-- Main Workspace Content -->
    <main class="min-h-[100dvh] flex-1 min-w-0">
        <div class="mx-auto w-full max-w-6xl px-3 py-4 pb-[calc(5rem+env(safe-area-inset-bottom))] sm:px-5 md:px-5 md:pb-10 lg:px-8 lg:py-8 space-y-4 sm:space-y-5">
            @if(session('success'))
                <div class="rounded-lg border border-emerald-300 bg-emerald-50 px-4 py-3 text-xs font-bold text-emerald-900 flex items-center gap-2 shadow-sm">
                    <i class="fa-solid fa-circle-check text-emerald-700"></i>
                    <span>{{ session('success') }}</span>
                </div>
            @endif

            @if(session('warning'))
                <div class="rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-xs font-bold text-amber-950 flex items-center gap-2 shadow-sm">
                    <i class="fa-solid fa-triangle-exclamation text-amber-700"></i>
                    <span>{{ session('warning') }}</span>
                </div>
            @endif

            @if(session('error'))
                <div class="rounded-lg border border-rose-300 bg-rose-50 px-4 py-3 text-xs font-bold text-rose-900 flex items-center gap-2 shadow-sm">
                    <i class="fa-solid fa-circle-exclamation text-rose-700"></i>
                    <span>{{ session('error') }}</span>
                </div>
            @endif

            @if($errors->any())
                <div class="rounded-lg border border-rose-300 bg-rose-50 px-4 py-3 text-xs text-rose-900 space-y-1 shadow-sm">
                    @foreach($errors->all() as $err)
                        <div class="flex items-center gap-2 font-bold">
                            <i class="fa-solid fa-circle-exclamation text-rose-700"></i>
                            <span>{{ $err }}</span>
                        </div>
                    @endforeach
                </div>
            @endif

            @yield('content')
        </div>
    </main>

    <!-- Sticky Mobile Bottom Tab Bar (Delivery Workspace) -->
    <nav id="meramot-mobile-bottom-nav"
         aria-label="Delivery mobile navigation"
         class="fixed bottom-0 inset-x-0 z-[95] md:hidden border-t border-[var(--border)] bg-[var(--card)]/85 backdrop-blur-xl shadow-[0_-6px_24px_-8px_rgba(15,32,20,0.22)] meramot-bottom-nav">
        <div class="grid grid-cols-5 items-stretch">
            @foreach($navItems as $item)
                <a href="{{ $item['path'] }}"
                   class="relative flex min-h-[54px] flex-col items-center justify-center gap-0.5 px-1 py-1.5 text-[10px] leading-tight transition {{ $item['active'] ? 'font-bold text-[var(--accent-dark)]' : 'font-medium text-[var(--muted-foreground)] hover:text-[var(--foreground)]' }}">
                    @if($item['active'])
                        <span class="absolute top-0 left-1/2 -translate-x-1/2 h-[3px] w-9 rounded-full bg-[var(--accent-dark)] shadow-[0_0_10px_var(--console-glow)] dark:shadow-[0_0_12px_rgba(57,255,122,0.75)]"></span>
                    @endif
                    <span class="relative inline-flex items-center justify-center">
                        <i class="fa-solid {{ $item['icon'] }} text-[15px]"></i>
                        @if(!empty($item['badge']))
                            <span class="absolute -top-1.5 -right-2.5 flex h-3.5 min-w-[14px] items-center justify-center rounded-full bg-[var(--accent-dark)] px-1 text-[8px] font-bold text-[var(--accent-foreground)]">
                                {{ $item['badge'] }}
                            </span>
                        @endif
                    </span>
                    <span class="truncate max-w-full">{{ $item['name'] === 'Job Queue' ? 'Queue' : ($item['name'] === 'Delivery Map' ? 'Map' : $item['name']) }}</span>
                </a>
            @endforeach
        </div>
    </nav>

    @include('partials.sandbox-demo-hud')
    @if(\App\Services\SandboxDemoService::canSeeDevControls(request()))
    <script>
        document.addEventListener('keydown', function (e) {
            if ((e.ctrlKey || e.metaKey) && e.shiftKey && (e.key === 'O' || e.key === 'o')) {
                e.preventDefault();
                fetch('/dev/sandbox-demo/toggle', {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content || ''
                    },
                    credentials: 'same-origin'
                }).then(() => window.location.reload()).catch(() => {});
            }
        });
    </script>
    @endif
</body>
</html>
