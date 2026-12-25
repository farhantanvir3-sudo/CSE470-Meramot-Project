<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" id="meramot-theme-color" content="#e4f3df">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <title>@yield('title', 'Meramot (মেরামত) — Digital Electronic Repair Marketplace')</title>
    <link rel="icon" type="image/svg+xml" href="/favicon.svg?v=2">
    <link rel="shortcut icon" type="image/svg+xml" href="/favicon.svg?v=2">
    <link rel="apple-touch-icon" href="/favicon.svg?v=2">

    <!-- Zero-Flicker Theme & Language Initializer (Applies at Frame 0) -->
    <script>
        try {
            if (localStorage.getItem('meramot_theme') === 'dark') {
                document.documentElement.classList.add('dark');
                document.getElementById('meramot-theme-color')?.setAttribute('content', '#0f1512');
            }
            if (localStorage.getItem('meramot_lang') === 'bn') {
                document.documentElement.lang = 'bn';
            }
        } catch (e) {}
    </script>
    
    <!-- Non-blocking Crisp E-Commerce Typography (Inter + Hind Siliguri) -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Hind+Siliguri:wght@400;500;600;700&family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" media="print" onload="this.media='all'">
    <noscript><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Hind+Siliguri:wght@400;500;600;700&family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap"></noscript>

    <!-- Local Compiled Tailwind Styles & FontAwesome Icons (No Runtime Tailwind JIT) -->
    @php
        $cssAssetVer = @filemtime(base_path('../frontend/src/styles/compiled.css')) ?: 1;
        $geoJsVer = @filemtime(base_path('../frontend/js/geolocation-helper.js')) ?: 1;
        $mpJsVer = @filemtime(base_path('../frontend/js/marketplace-client.js')) ?: 1;
        $liveNavJsVer = @filemtime(base_path('../frontend/js/live-nav.js')) ?: 1;
        $consoleJsVer = @filemtime(base_path('../frontend/js/console-motion.js')) ?: 1;
        $realtimeJsVer = @filemtime(base_path('../frontend/js/realtime.js')) ?: 1;
        $meramotPusherCfg = auth()->check()
            ? app(\App\Services\RealtimeBroadcastService::class)->publicClientConfig(auth()->user())
            : ['enabled' => false];
    @endphp
    <link rel="stylesheet" href="/styles/compiled.css?v={{ $cssAssetVer }}">
    <link rel="preconnect" href="https://cdnjs.cloudflare.com" crossorigin>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" media="print" onload="this.media='all'">
    <noscript><link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css"></noscript>

    <!-- Shared UI Helpers (Must load BEFORE Alpine initializes x-data components) -->
    <script>
        window.meramotEvaluatePassword = function (password) {
            const p = String(password || '');
            const checks = {
                length: p.length >= 8,
                upper: /[A-Z]/.test(p),
                lower: /[a-z]/.test(p),
                number: /[0-9]/.test(p),
                special: /[^A-Za-z0-9]/.test(p)
            };
            const passed = Object.values(checks).filter(Boolean).length;
            let score = 0;
            let label = 'Weak';
            let color = 'text-red-600 dark:text-rose-400';
            let barColor = 'bg-red-500';
            if (p.length > 0) {
                if (!checks.length || passed <= 2) {
                    score = 1;
                    label = 'Weak';
                    color = 'text-red-600 dark:text-rose-400';
                    barColor = 'bg-red-500';
                } else if (passed === 3) {
                    score = 2;
                    label = 'Fair';
                    color = 'text-amber-600 dark:text-amber-400';
                    barColor = 'bg-amber-500';
                } else if (passed === 4) {
                    score = 3;
                    label = 'Good';
                    color = 'text-emerald-600 dark:text-emerald-400';
                    barColor = 'bg-emerald-500';
                } else {
                    score = 4;
                    label = 'Strong';
                    color = 'text-[#1b5e36] dark:text-[#39ff7a]';
                    barColor = 'bg-[#214c34] dark:bg-[#39ff7a]';
                }
            }
            return { checks, passed, score, label, color, barColor };
        };
    </script>
    <!-- Standalone Client Modules (Served with immutable cache headers & per-file versions) -->
    <script defer src="/js/geolocation-helper.js?v={{ $geoJsVer }}"></script>
    <script defer src="/js/marketplace-client.js?v={{ $mpJsVer }}"></script>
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
        /* Exact CSS variables from commit 8e44218 (globals.css & mobile.css) */
        :root {
            --background: #E4FCD5;
            --foreground: #203126;
            --card: rgba(247, 254, 244, 0.90);
            --card-foreground: #203126;
            --muted: #b1c9aa;
            --muted-foreground: #5e6d64;
            --border: #556c527a;
            --mint-50: #f3fbf0;
            --mint-100: #e4f3df;
            --mint-200: #cbe5c4;
            --mint-300: #b8d9b5;
            --mint-500: #7eae77;
            --mint-700: #436440;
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

        html.dark {
            color-scheme: dark;
        }

        .dark {
            --background: #0f1512;
            --foreground: #f0fde8;
            --card: rgba(20, 30, 24, 0.88);
            --card-foreground: #c8e0c2;
            --muted: #2b342f;
            --muted-foreground: #b4c9b0;
            --border: rgba(74, 222, 128, 0.20);
            --mint-50: #111814;
            --mint-100: #1a241e;
            --mint-200: #263830;
            --mint-300: #2f4e3a;
            --mint-500: #8ebe86;
            --mint-700: #c4dabb;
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
        }

        body {
            background-image:
                radial-gradient(920px 460px at 50% -110px, rgba(255, 255, 255, 0.52), transparent 72%),
                radial-gradient(640px 360px at 100% 0%, rgba(127, 212, 158, 0.20), transparent 70%);
            background-attachment: fixed;
        }

        .dark body {
            background-image:
                radial-gradient(960px 520px at 50% -140px, rgba(57, 255, 122, 0.09), transparent 68%),
                radial-gradient(680px 420px at 100% 0%, rgba(16, 185, 129, 0.07), transparent 66%);
            background-attachment: fixed;
        }

        h1, h2, h3, h4 {
            letter-spacing: -0.02em;
        }

        html[lang="bn"] body {
            font-family: 'Inter', 'Hind Siliguri', ui-sans-serif, system-ui, sans-serif;
            letter-spacing: normal;
        }
        html[lang="bn"] [data-i18n] {
            letter-spacing: normal !important;
        }

        [x-cloak] { display: none !important; }

        /* Custom scrollbar utilities */
        .no-scrollbar::-webkit-scrollbar {
            display: none;
        }
        .no-scrollbar {
            -ms-overflow-style: none;
            scrollbar-width: none;
        }
        .scrollbar-thin::-webkit-scrollbar {
            height: 4px;
            width: 4px;
        }
        .scrollbar-thin::-webkit-scrollbar-track {
            background: transparent;
        }
        .scrollbar-thin::-webkit-scrollbar-thumb {
            background: var(--border);
            border-radius: 9999px;
        }

        /* Core Meramot component utilities (crisp e-commerce squarish edges) */
        .meramot-card {
            border-radius: 0.5rem;
            border: 1px solid var(--border);
            background-color: var(--card);
        }
        .meramot-pill {
            background-color: var(--mint-100);
            border: 1px solid var(--border);
            color: var(--foreground);
        }

        /* Dark Mode high-contrast safeguards for primary buttons & light-surface inputs */
        .dark [class*="bg-[var(--accent-dark)]"].text-white {
            color: var(--accent-foreground) !important;
        }
        .dark input.bg-white:not([data-keep-light]),
        .dark select.bg-white:not([data-keep-light]),
        .dark textarea.bg-white:not([data-keep-light]) {
            color: var(--foreground);
        }
        .dark input.bg-white:not([data-keep-light])::placeholder,
        .dark textarea.bg-white:not([data-keep-light])::placeholder {
            color: var(--muted-foreground);
        }
        .dark input[class*="bg-[#f"]:where(:not([data-keep-light], [data-keep-light] *)),
        .dark select[class*="bg-[#f"]:where(:not([data-keep-light], [data-keep-light] *)),
        .dark textarea[class*="bg-[#f"]:where(:not([data-keep-light], [data-keep-light] *)) {
            color: var(--foreground);
        }
        .dark input[class*="bg-[#f"]:where(:not([data-keep-light], [data-keep-light] *))::placeholder,
        .dark textarea[class*="bg-[#f"]:where(:not([data-keep-light], [data-keep-light] *))::placeholder {
            color: var(--muted-foreground);
        }

        /* Tactile focus ring across all interactive form controls */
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

        /* Compact, touch-friendly filled track styling for shop distance sliders */
        .meramot-range-slider {
            -webkit-appearance: none;
            appearance: none;
            height: 6px;
            border-radius: 9999px;
            background: linear-gradient(
                to right,
                var(--accent-dark) 0%,
                var(--accent-dark) var(--range-progress, 45.83%),
                var(--border) var(--range-progress, 45.83%),
                var(--border) 100%
            );
            outline: none;
            touch-action: manipulation;
        }
        .meramot-range-slider::-webkit-slider-thumb {
            -webkit-appearance: none;
            appearance: none;
            width: 18px;
            height: 18px;
            border-radius: 9999px;
            background: #ffffff;
            border: 2.5px solid var(--accent-dark);
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.22);
            cursor: pointer;
            transition: transform 120ms ease, box-shadow 120ms ease;
        }
        .meramot-range-slider::-webkit-slider-thumb:hover,
        .meramot-range-slider:active::-webkit-slider-thumb {
            transform: scale(1.1);
            box-shadow: 0 0 0 4px rgba(36, 66, 41, 0.14);
        }
        .meramot-range-slider::-moz-range-thumb {
            width: 18px;
            height: 18px;
            border-radius: 9999px;
            background: #ffffff;
            border: 2.5px solid var(--accent-dark);
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.22);
            cursor: pointer;
        }
        .dark .meramot-range-slider::-webkit-slider-thumb {
            background: #0f291e;
            border-color: var(--accent-dark);
        }
        .dark .meramot-range-slider::-moz-range-thumb {
            background: #0f291e;
            border-color: var(--accent-dark);
        }

        /* Cohesive Meramot styling for Laravel Tailwind pagination */
        nav[role="navigation"] span[aria-current="page"] > span {
            background-color: var(--accent-dark) !important;
            border-color: var(--accent-dark) !important;
            color: var(--accent-foreground) !important;
            font-weight: 600;
            border-radius: 0.375rem !important;
        }
        nav[role="navigation"] a,
        nav[role="navigation"] span[aria-disabled="true"] > span {
            background-color: var(--card) !important;
            border-color: var(--border) !important;
            color: var(--foreground) !important;
            border-radius: 0.375rem !important;
        }
        nav[role="navigation"] p {
            color: var(--muted-foreground) !important;
        }

        /* Mobile drawer overlay from mobile.css */
        .mobile-sidebar-backdrop {
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, 0.35);
            backdrop-filter: blur(3px);
            z-index: 110;
        }

        .mobile-sidebar-panel {
            position: fixed;
            left: 0;
            top: 0;
            height: 100%;
            width: 86vw;
            max-width: 340px;
            overflow-y: auto;
            overscroll-behavior-y: contain;
            border-right: 1px solid var(--border);
            background: var(--background);
            padding: max(1rem, env(safe-area-inset-top)) 1rem max(1.25rem, env(safe-area-inset-bottom));
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.35);
            z-index: 111;
            animation: drawerSlideIn 0.2s ease-out;
        }

        @keyframes drawerSlideIn {
            from { transform: translateX(-100%); }
            to { transform: translateX(0); }
        }

        /* Protect OpenStreetMap + Leaflet tiles from Tailwind Play CDN img reset */
        .leaflet-container {
            width: 100%;
            height: 400px;
            min-height: 360px;
            z-index: 10;
            font-family: inherit;
        }
        .leaflet-container img,
        .leaflet-tile,
        .leaflet-marker-icon,
        .leaflet-marker-shadow {
            max-width: none !important;
            max-height: none !important;
        }

        /* Scoped styling for global Location Picker interactive map shell */
        .meramot-map-shell #meramot-leaflet-map {
            height: 100%;
            min-height: 260px;
        }
        @media (min-width: 1024px) {
            .meramot-map-shell #meramot-leaflet-map {
                min-height: 440px;
            }
        }
        .meramot-map-shell .meramot-map-search-input,
        .meramot-map-shell .meramot-map-search-input:focus,
        .meramot-map-shell .meramot-map-search-input:focus-visible {
            border: 0 !important;
            box-shadow: none !important;
            outline: none !important;
            background: transparent !important;
        }
        .meramot-map-shell .leaflet-control-zoom {
            border: 1px solid rgba(36, 66, 41, 0.14) !important;
            box-shadow: 0 8px 24px -6px rgba(16, 34, 22, 0.22) !important;
            border-radius: 0.75rem !important;
            overflow: hidden !important;
            margin: 0 12px 12px 0 !important;
        }
        .dark .meramot-map-shell .leaflet-control-zoom {
            border-color: rgba(255, 255, 255, 0.14) !important;
        }
        .meramot-map-shell .leaflet-control-zoom a {
            width: 32px !important;
            height: 32px !important;
            line-height: 32px !important;
            background: rgba(255, 255, 255, 0.94) !important;
            color: #203126 !important;
            border-bottom: 1px solid rgba(36, 66, 41, 0.1) !important;
            font-size: 14px !important;
            font-weight: 600 !important;
            backdrop-filter: blur(8px);
            transition: background-color 150ms ease, color 150ms ease;
        }
        .meramot-map-shell .leaflet-control-zoom a:last-child {
            border-bottom: 0 !important;
        }
        .meramot-map-shell .leaflet-control-zoom a:hover {
            background: #eef7eb !important;
            color: #163625 !important;
        }
        .dark .meramot-map-shell .leaflet-control-zoom a {
            background: rgba(21, 31, 24, 0.94) !important;
            color: #f0fde8 !important;
            border-bottom-color: rgba(255, 255, 255, 0.1) !important;
        }
        .dark .meramot-map-shell .leaflet-control-zoom a:hover {
            background: rgba(38, 56, 48, 0.96) !important;
        }
        .meramot-map-shell .leaflet-control-attribution {
            font-size: 9px !important;
            line-height: 1.3 !important;
            padding: 2px 6px !important;
            background: rgba(255, 255, 255, 0.78) !important;
            color: #5e6d64 !important;
            border-top-left-radius: 0.5rem !important;
            backdrop-filter: blur(4px);
        }
        .dark .meramot-map-shell .leaflet-control-attribution {
            background: rgba(15, 21, 18, 0.78) !important;
            color: #b4c9b0 !important;
        }
        .meramot-map-shell .leaflet-control-attribution a {
            color: inherit !important;
        }
        .meramot-map-shell .meramot-map-pin-pill {
            background: rgba(255, 255, 255, 0.92);
            color: #203126;
            border: 1px solid rgba(36, 66, 41, 0.14);
        }
        .dark .meramot-map-shell .meramot-map-pin-pill {
            background: rgba(21, 31, 24, 0.92);
            color: #f0fde8;
            border-color: rgba(255, 255, 255, 0.14);
        }
        .meramot-map-select {
            color-scheme: light;
            background-color: #ffffff !important;
            color: #203126 !important;
            border-color: rgba(36, 66, 41, 0.16) !important;
        }
        .dark .meramot-map-select {
            color-scheme: dark;
            background-color: #162019 !important;
            color: #f0fde8 !important;
            border-color: rgba(255, 255, 255, 0.16) !important;
        }

        /* Radial subtle darker-green outline disk + outward spread on hover & mobile press */
        .meramot-cart-btn {
            position: relative;
            isolation: isolate;
            -webkit-tap-highlight-color: transparent;
            touch-action: manipulation;
            box-shadow: 0 0 0 3px rgba(27, 67, 50, 0.22);
        }
        .dark .meramot-cart-btn {
            box-shadow: 0 0 0 3px rgba(181, 228, 168, 0.26);
        }
        .meramot-cart-btn::before {
            content: "";
            position: absolute;
            inset: -10px;
            z-index: -1;
            border-radius: 9999px;
            pointer-events: none;
            background: radial-gradient(circle, rgba(22, 54, 37, 0.24) 0%, rgba(16, 185, 129, 0.16) 52%, rgba(16, 185, 129, 0) 74%);
            opacity: 0;
            transform: scale(0.62);
            transition: transform 280ms cubic-bezier(0.22, 1, 0.36, 1), opacity 220ms ease;
        }
        .dark .meramot-cart-btn::before {
            background: radial-gradient(circle, rgba(181, 228, 168, 0.34) 0%, rgba(110, 231, 183, 0.18) 52%, rgba(110, 231, 183, 0) 74%);
        }
        .meramot-cart-btn:hover::before,
        .meramot-cart-btn:focus-visible::before {
            opacity: 1;
            transform: scale(1.16);
        }
        .meramot-cart-btn:active::before {
            opacity: 1;
            transform: scale(1.28);
        }
        .meramot-cart-btn:active {
            transform: scale(0.96);
        }

        /* Academic defense mode toggle (Strictly Admin or valid DEV_MODE_ACCESS_KEY) */
        @php
            $isDevMode = \App\Services\SandboxDemoService::isDevModeEnabled();
            $canSeeDevControls = \App\Services\SandboxDemoService::canSeeDevControls(request());
            $navCartCount = count(session('cart', []));
        @endphp
        @if(!$isDevMode)
            .dev-only-badge, .cse470-dev-badge {
                display: none !important;
            }
        @endif
    </style>
</head>
<body class="min-h-[100dvh] flex flex-col antialiased" x-data="{ 
    mobileMenuOpen: false, 
    miniCartOpen: false,
    locationModalOpen: false, 
    showLogoutConfirm: false,
    notifModalOpen: false,
    deleteConfirmOpen: false,
    deleteConfirmTitle: 'Delete permanently?',
    deleteConfirmItem: '',
    deleteConfirmMessage: 'This action cannot be undone.',
    deleteConfirmCta: 'Delete Permanently',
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
    selectedLocation: null,
    draftLocation: null,
    locationLabel: 'Choose your location',
    locationLoading: false,
    locationSaving: false,
    locationError: '',
    gpsAccuracy: null,
    get gpsAccuracyLabel() {
        if (!Number.isFinite(this.gpsAccuracy) || !window.MeramotGeolocation) return '';
        const base = window.MeramotGeolocation.describeAccuracy(this.gpsAccuracy);
        if (this.locationLoading) return base + ' · refining…';
        return this.gpsAccuracy > 60 ? base + ' · drag the pin to fine-tune' : base;
    },
    mapSearchQuery: '',
    mapDistrictFilter: 'Dhaka',
    mapAreaSelect: '',
    mapSuggestions: [],
    mapSuggestionsOpen: false,
    mapHighlightIdx: -1,
    mapDebounceTimer: null,
    toastVisible: false,
    toastMessage: '',
    toastType: 'success',
    toastTimer: null,
    showToast(detail) {
        this.toastMessage = detail.message || 'Action completed';
        this.toastType = detail.type || 'success';
        this.toastVisible = true;
        clearTimeout(this.toastTimer);
        this.toastTimer = setTimeout(() => { this.toastVisible = false; }, 3200);
    },
    darkMode: localStorage.getItem('meramot_theme') === 'dark',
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
    },
    syncStoredLocation() {
        if (!window.MeramotLocationPicker) return;
        const stored = window.MeramotLocationPicker.parseStoredLocation();
        if (stored) {
            this.selectedLocation = stored;
            this.draftLocation = stored;
            this.locationLabel = window.MeramotLocationPicker.buildLocationLabel(stored);
        }
    },
    openLocationModal() {
        this.locationError = '';
        this.gpsAccuracy = null;
        this.draftLocation = this.selectedLocation || (window.MeramotLocationPicker ? window.MeramotLocationPicker.parseStoredLocation() : null) || {
            address: 'Road 11, Banani, Dhaka 1213',
            city: 'Dhaka',
            area: 'Banani',
            lat: 23.7937,
            lng: 90.4066,
            source: 'map'
        };
        if (window.MeramotLocationPicker) {
            window.MeramotLocationPicker.draftLocation = this.draftLocation;
        }
        this.mapDistrictFilter = (window.MeramotLocationCatalog && this.draftLocation?.city)
            ? window.MeramotLocationCatalog.findDistrict(this.draftLocation.city)
            : (this.draftLocation?.city || 'Dhaka');
        this.mapAreaSelect = this.draftLocation?.area || '';
        this.mapSuggestionsOpen = false;
        this.locationModalOpen = true;
        setTimeout(() => {
            if (window.MeramotLocationPicker) {
                window.MeramotLocationPicker.initOrRefreshMap('meramot-leaflet-map', {
                    onDraftChange: (loc) => {
                        this.locationError = '';
                        this.gpsAccuracy = null;
                        this.draftLocation = loc;
                    },
                    onLoading: (loading) => {
                        this.locationLoading = loading;
                    },
                    onError: (msg) => {
                        this.locationError = msg;
                    }
                });
            }
        }, 40);
    },
    async useGpsLocation() {
        if (!window.MeramotGeolocation || !window.MeramotLocationPicker) return;
        this.locationLoading = true;
        this.locationError = '';
        try {
            const geo = window.MeramotGeolocation;
            // Move the pin live as the device's fix tightens (Wi-Fi estimate -> satellite GPS)
            const pos = await geo.getCurrentPosition({
                desiredAccuracy: 15,
                maxWaitMs: 6500,
                onProgress: (fix) => {
                    this.gpsAccuracy = fix.accuracy;
                    window.MeramotLocationPicker.flyToLocation(fix.lat, fix.lng, geo.zoomForAccuracy(fix.accuracy), fix.accuracy);
                }
            });
            this.gpsAccuracy = pos.accuracy;
            window.MeramotLocationPicker.flyToLocation(pos.lat, pos.lng, geo.zoomForAccuracy(pos.accuracy), pos.accuracy);
            const resolved = await window.MeramotLocationPicker.reverseGeocode(pos.lat, pos.lng, 'gps');
            this.draftLocation = resolved;
            this.mapDistrictFilter = window.MeramotLocationCatalog
                ? window.MeramotLocationCatalog.findDistrict(resolved.city)
                : (resolved.city || 'Dhaka');
            this.mapAreaSelect = resolved.area || '';
            window.MeramotLocationPicker.draftLocation = resolved;
        } catch (err) {
            this.locationError = err.message || 'Location access was declined. Please click directly on the map to pin your address.';
        } finally {
            this.locationLoading = false;
        }
    },
    get mapDistrictOptions() {
        return window.MeramotLocationCatalog ? window.MeramotLocationCatalog.getDistricts() : ['Dhaka', 'Chattogram', 'Sylhet'];
    },
    get mapAreaOptions() {
        if (!window.MeramotLocationCatalog) return [];
        return window.MeramotLocationCatalog.getPlacesByCity(this.mapDistrictFilter || 'Dhaka', this.draftLocation?.area || '');
    },
    onMapQueryInput() {
        const q = String(this.mapSearchQuery || '').trim();
        if (!window.MeramotLocationCatalog) return;
        this.mapSuggestions = window.MeramotLocationCatalog.search(q, this.mapDistrictFilter, 10);
        this.mapSuggestionsOpen = this.mapSuggestions.length > 0;
        this.mapHighlightIdx = this.mapSuggestions.length > 0 ? 0 : -1;
        clearTimeout(this.mapDebounceTimer);
        if (q.length >= 2 && window.MeramotLocationPicker?.searchPlaces) {
            this.mapDebounceTimer = setTimeout(async () => {
                const enriched = await window.MeramotLocationPicker.searchPlaces(q, this.mapDistrictFilter);
                if (Array.isArray(enriched) && enriched.length > 0 && this.mapSearchQuery.trim() === q) {
                    this.mapSuggestions = enriched;
                    this.mapSuggestionsOpen = true;
                }
            }, 260);
        }
    },
    pickMapSuggestion(item) {
        if (!item) return;
        this.mapSearchQuery = [item.area, item.city].filter(Boolean).join(', ');
        this.mapDistrictFilter = window.MeramotLocationCatalog ? window.MeramotLocationCatalog.findDistrict(item.city) : (item.city || 'Dhaka');
        this.mapAreaSelect = item.area || '';
        this.mapSuggestionsOpen = false;
        this.selectQuickHub(item);
    },
    onMapDistrictChange() {
        const places = this.mapAreaOptions;
        if (places.length > 0) {
            this.mapAreaSelect = places[0].area;
            this.selectQuickHub(places[0]);
        } else if (window.MeramotLocationCatalog) {
            const center = window.MeramotLocationCatalog.getDistrictCoords(this.mapDistrictFilter);
            this.selectQuickHub({
                area: center.city + ' Sadar',
                city: center.city,
                lat: center.lat,
                lng: center.lng,
                address: center.city + ' Sadar, Bangladesh'
            });
        }
    },
    onMapAreaChange() {
        const match = this.mapAreaOptions.find((p) => p.area === this.mapAreaSelect);
        if (match) {
            this.selectQuickHub(match);
        }
    },
    async searchMapAddress() {
        if (!this.mapSearchQuery.trim() || !window.MeramotLocationPicker) return;
        if (this.mapSuggestionsOpen && this.mapHighlightIdx >= 0 && this.mapSuggestions[this.mapHighlightIdx]) {
            this.pickMapSuggestion(this.mapSuggestions[this.mapHighlightIdx]);
            return;
        }
        const instant = window.MeramotLocationCatalog ? window.MeramotLocationCatalog.search(this.mapSearchQuery, this.mapDistrictFilter, 1) : [];
        if (instant.length > 0) {
            this.pickMapSuggestion(instant[0]);
            return;
        }
        this.locationLoading = true;
        this.locationError = '';
        try {
            const found = await window.MeramotLocationPicker.forwardGeocode(this.mapSearchQuery);
            if (!found) {
                this.locationError = 'Unable to locate that address automatically. Please pin your location on the map or select a service hub.';
            } else {
                this.gpsAccuracy = null;
                this.draftLocation = found;
                this.mapDistrictFilter = window.MeramotLocationCatalog ? window.MeramotLocationCatalog.findDistrict(found.city) : (found.city || 'Dhaka');
                this.mapAreaSelect = found.area || '';
                window.MeramotLocationPicker.draftLocation = found;
                window.MeramotLocationPicker.flyToLocation(found.lat, found.lng, 15);
            }
        } catch (err) {
            this.locationError = 'Search failed. Please click directly on the map.';
        } finally {
            this.locationLoading = false;
        }
    },
    selectQuickHub(hub) {
        this.locationError = '';
        this.gpsAccuracy = null;
        const canonicalCity = (window.MeramotLocationCatalog && hub.city)
            ? window.MeramotLocationCatalog.findDistrict(hub.city)
            : (hub.city || 'Dhaka');
        const next = {
            address: hub.address,
            city: canonicalCity,
            area: hub.area,
            lat: Number(hub.lat),
            lng: Number(hub.lng),
            source: 'map'
        };
        this.mapDistrictFilter = canonicalCity;
        this.mapAreaSelect = hub.area || '';
        this.draftLocation = next;
        if (window.MeramotLocationPicker) {
            window.MeramotLocationPicker.draftLocation = next;
            window.MeramotLocationPicker.flyToLocation(next.lat, next.lng, 14);
        }
    },
    confirmMapLocation() {
        if (!this.draftLocation) {
            this.locationError = 'Please select a location on the map before confirming.';
            return;
        }
        this.locationSaving = true;
        this.locationError = '';
        try {
            const saved = window.MeramotLocationPicker.saveLocation(this.draftLocation);
            this.selectedLocation = saved;
            this.locationLabel = window.MeramotLocationPicker.buildLocationLabel(saved);
            this.locationModalOpen = false;
            this.showToast({ message: 'Pinned location saved: ' + this.locationLabel, type: 'success' });
        } catch (err) {
            this.locationError = 'Could not save location.';
        } finally {
            this.locationSaving = false;
        }
    },
    init() {
        if (this.darkMode) {
            document.documentElement.classList.add('dark');
        }
        setTimeout(() => this.syncStoredLocation(), 50);
    }
}"
@meramot-toast.window="showToast($event.detail)"
@meramot-open-location-modal.window="openLocationModal()"
@meramot-open-notif-modal.window="if (window.innerWidth < 768) notifModalOpen = true"
@meramot-location-changed.window="selectedLocation = $event.detail; locationLabel = window.MeramotLocationPicker ? window.MeramotLocationPicker.buildLocationLabel($event.detail) : locationLabel"
@meramot-softnav-complete.window="mobileMenuOpen = false">

    <!-- Soft-Navigation Instant Progress Indicator -->
    <div id="meramot-softnav-bar" class="pointer-events-none fixed top-0 left-0 z-[200] h-[2px] w-0 bg-[var(--accent-dark)] opacity-0 transition-all duration-200"></div>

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
            <a href="/cart" x-show="toastType === 'success' && toastMessage.toLowerCase().includes('cart')" class="shrink-0 rounded-md bg-[var(--mint-100)] px-2.5 py-1 text-[11px] font-semibold text-[var(--foreground)] hover:opacity-90 transition">
                View Cart
            </a>
        </div>
    </div>

    @php
        $navAuthUser = auth()->user();
        $navUserRole = $navAuthUser?->role ?? 'guest';
        $isRiderAuth = $navAuthUser && in_array($navUserRole, ['delivery_agent', 'delivery'], true);
        $isVendorAuth = $navAuthUser && $navUserRole === 'vendor';
        $isAdminAuth = $navAuthUser && $navUserRole === 'admin';
        $isCustomerAuth = $navAuthUser && $navUserRole === 'customer';
        $isBannedCustomer = $isCustomerAuth && method_exists($navAuthUser, 'isBanned') && $navAuthUser->isBanned();

        $initialNotifFeed = app(\App\Services\NotificationHubService::class)->buildFeedPayload($navAuthUser);
        $unreadNotifCount = (int) ($initialNotifFeed['unread_count'] ?? 0);
        $unseenPopupNotif = !empty($initialNotifFeed['has_unseen_popup']);

        $navVendorProfile = $isVendorAuth
            ? \App\Models\VendorProfile::with('shops')->where('user_id', $navAuthUser->id)->first()
            : null;
        $navPrimaryShop = $navVendorProfile?->shops?->sortBy('id')->first();
        $navVendorApproved = ($navVendorProfile?->verification_status ?? '') === 'approved';
        $navVendorReady = $navVendorApproved && (!$navPrimaryShop || $navPrimaryShop->setup_complete || $navPrimaryShop->inspection_fee !== null);

        $vendorWorkspaceUrl = !$isVendorAuth
            ? '/vendor/apply'
            : (!$navVendorProfile
                ? '/vendor/apply'
                : (!$navVendorApproved
                    ? '/vendor/onboarding'
                    : ($navVendorReady ? '/vendor/dashboard' : '/vendor/setup-shop')));

        $vendorWorkspaceLabel = !$isVendorAuth
            ? 'Apply as Partner Shop'
            : (!$navVendorProfile
                ? 'Complete Vendor Form'
                : (!$navVendorApproved
                    ? 'Application Status'
                    : ($navVendorReady ? 'Vendor Dashboard' : 'Complete Shop Setup')));
    @endphp
    <script>
        window.__MERAMOT_NOTIF_STATE__ = @json($initialNotifFeed);
        window.meramotNotificationPanel = function (mode) {
            const seed = window.__MERAMOT_NOTIF_STATE__ || {
                authenticated: false,
                role: 'guest',
                unread_count: 0,
                total_count: 0,
                has_unseen_popup: false,
                items: [],
                sources: [],
                entity_mutes: []
            };
            return {
                mode: mode || 'dropdown',
                notifOpen: Boolean(mode === 'dropdown' && seed.has_unseen_popup),
                view: 'feed',
                tab: 'all',
                openMenuId: null,
                busy: false,
                authenticated: Boolean(seed.authenticated),
                role: seed.role || 'guest',
                unreadCount: Number(seed.unread_count || 0),
                items: Array.isArray(seed.items) ? seed.items : [],
                sources: Array.isArray(seed.sources) ? seed.sources : [],
                entityMutes: Array.isArray(seed.entity_mutes) ? seed.entity_mutes : [],

                init() {
                    if (this.mode === 'dropdown' && seed.has_unseen_popup) {
                        this.$dispatch('meramot-open-notif-modal');
                        this.postJson('/notifications/mark-read', { popup_only: true }, false);
                    }
                    window.addEventListener('meramot-notifs-synced', (ev) => {
                        if (ev && ev.detail) {
                            this.applyFeed(ev.detail);
                        }
                    });
                    window.addEventListener('meramot-realtime-notification', () => {
                        this.refreshFeed();
                    });
                },

                csrfToken() {
                    return document.querySelector('meta[name=csrf-token]')?.getAttribute('content') || '';
                },

                applyFeed(feed) {
                    if (!feed || typeof feed !== 'object') return;
                    if (typeof feed.authenticated === 'boolean') this.authenticated = feed.authenticated;
                    if (typeof feed.unread_count === 'number') this.unreadCount = feed.unread_count;
                    if (Array.isArray(feed.items)) this.items = feed.items;
                    if (Array.isArray(feed.sources)) this.sources = feed.sources;
                    if (Array.isArray(feed.entity_mutes)) this.entityMutes = feed.entity_mutes;
                },

                emitSync(feed) {
                    this.applyFeed(feed);
                    window.__MERAMOT_NOTIF_STATE__ = feed;
                    window.dispatchEvent(new CustomEvent('meramot-notifs-synced', { detail: feed }));
                },

                async postJson(url, body = {}, sync = true) {
                    if (!this.authenticated) return null;
                    this.busy = true;
                    try {
                        const res = await fetch(url, {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': this.csrfToken()
                            },
                            body: JSON.stringify(body)
                        });
                        const data = await res.json().catch(() => null);
                        if (sync && data && data.feed) {
                            this.emitSync(data.feed);
                        }
                        return data;
                    } catch (e) {
                        return null;
                    } finally {
                        this.busy = false;
                    }
                },

                async refreshFeed() {
                    if (!this.authenticated) return;
                    try {
                        const res = await fetch('/notifications/feed', { headers: { 'Accept': 'application/json' } });
                        const feed = await res.json().catch(() => null);
                        if (feed && feed.authenticated) {
                            this.emitSync(feed);
                        }
                    } catch (e) {}
                },

                toggleDropdown() {
                    this.notifOpen = !this.notifOpen;
                    this.openMenuId = null;
                    if (this.notifOpen) {
                        this.view = 'feed';
                        this.refreshFeed();
                    }
                },

                closeContainer() {
                    this.openMenuId = null;
                    if (this.mode === 'modal') {
                        this.notifModalOpen = false;
                    } else {
                        this.notifOpen = false;
                    }
                },

                setTab(nextTab) {
                    this.tab = nextTab;
                    this.openMenuId = null;
                },

                filteredItems() {
                    if (this.tab === 'unread') {
                        return this.items.filter((i) => !i.is_read);
                    }
                    return this.items;
                },

                mutedCount() {
                    const catMuted = this.sources.filter((s) => s.muted).length;
                    return catMuted + this.entityMutes.length;
                },

                toggleItemMenu(id) {
                    this.openMenuId = this.openMenuId === id ? null : id;
                },

                openItem(item) {
                    this.openMenuId = null;
                    if (!item) return;
                    if (!item.is_read && this.authenticated) {
                        this.postJson('/notifications/mark-read', { notification_id: item.id });
                    }
                    if (item.action_url) {
                        this.closeContainer();
                        window.location.href = item.action_url;
                    }
                },

                toggleRead(item) {
                    this.openMenuId = null;
                    this.postJson('/notifications/' + item.id + '/toggle-read', {});
                },

                dismissItem(id) {
                    this.openMenuId = null;
                    this.postJson('/notifications/' + id + '/dismiss', {});
                },

                markAllRead() {
                    this.openMenuId = null;
                    this.postJson('/notifications/mark-read', {});
                },

                clearAll() {
                    this.openMenuId = null;
                    this.postJson('/notifications/clear', {});
                },

                muteSource(sourceKey, sourceLabel) {
                    this.openMenuId = null;
                    this.postJson('/notifications/mute', { source_key: sourceKey, source_label: sourceLabel });
                },

                unmuteSource(sourceKey) {
                    this.openMenuId = null;
                    this.postJson('/notifications/unmute', { source_key: sourceKey });
                },

                toggleSourceMute(src) {
                    if (!src || !src.can_mute) return;
                    if (src.muted) {
                        this.unmuteSource(src.key);
                    } else {
                        this.muteSource(src.key, src.label);
                    }
                }
            };
        };
    </script>

    <!-- Top Academic Defense / Role Switcher Ribbon (Dev Mode Only) -->
    @if($isDevMode)
    <div class="bg-[#163625] text-white text-[11px] py-1.5 px-4 shadow-sm border-b border-emerald-950">
        <div class="max-w-7xl mx-auto flex flex-wrap items-center justify-between gap-2">
            <div class="flex items-center gap-2">
                <span class="bg-emerald-500/30 text-emerald-200 border border-emerald-400/40 px-2 py-0.5 rounded font-bold uppercase tracking-wider text-[10px]">CSE 470 Group 6 • Dev Mode</span>
                <span class="opacity-80">Faculty: Nazmul Islam [NZU]</span>
            </div>
            <div class="flex flex-wrap items-center gap-3">
                <span class="opacity-70">Switch Portal:</span>
                <a href="/shops/explore" class="hover:underline flex items-center gap-1"><i class="fa-solid fa-store text-emerald-400"></i> Shops</a>
                <span class="opacity-40">|</span>
                @if($isAdminAuth)
                    <a href="/admin/moderation" class="hover:underline flex items-center gap-1"><i class="fa-solid fa-gavel text-amber-300"></i> Moderation</a>
                @else
                    <a href="/requests" class="hover:underline flex items-center gap-1"><i class="fa-solid fa-list-check text-teal-300"></i> Requests</a>
                @endif
                <span class="opacity-40">|</span>
                <a href="{{ $isVendorAuth ? $vendorWorkspaceUrl : '/vendor/dashboard' }}" class="hover:underline flex items-center gap-1"><i class="fa-solid fa-gavel text-amber-300"></i> Vendor Portal</a>
                <span class="opacity-40">|</span>
                <a href="{{ $isRiderAuth ? '/delivery' : '/delivery/login' }}" class="hover:underline flex items-center gap-1"><i class="fa-solid fa-motorcycle text-sky-300"></i> {{ $isRiderAuth ? 'Rider Dashboard' : 'Rider R1' }}</a>
                <span class="opacity-40">|</span>
                <a href="/admin" class="hover:underline flex items-center gap-1"><i class="fa-solid fa-shield-halved text-rose-300"></i> Admin Console</a>
                <span class="opacity-40">|</span>
                @php $isSandboxDemoOn = \App\Services\SandboxDemoService::isEnabled(); @endphp
                <form method="POST" action="{{ route('dev.sandbox-demo.toggle') }}" class="inline">
                    @csrf
                    <input type="hidden" name="enabled" value="{{ $isSandboxDemoOn ? '0' : '1' }}">
                    <button type="submit"
                            title="Toggle Sandbox Sprint Demo OTP visibility (Ctrl+Shift+O)"
                            class="px-2 py-0.5 rounded text-[10px] font-bold transition cursor-pointer {{ $isSandboxDemoOn ? 'bg-[#39ff7a] text-[#07190d] hover:opacity-90' : 'bg-white/15 text-emerald-100 hover:bg-white/25' }}"
                            data-console-plain>
                        <i class="fa-solid fa-key mr-1"></i>Sandbox OTPs: {{ $isSandboxDemoOn ? 'ON' : 'OFF' }}
                    </button>
                </form>
                @if($isSandboxDemoOn)
                    <a href="/dev/sandbox-demo/inbox" target="_blank" rel="noopener" class="bg-emerald-500/30 hover:bg-emerald-500/45 text-emerald-100 border border-emerald-400/40 px-2 py-0.5 rounded text-[10px] font-semibold transition">
                        <i class="fa-solid fa-inbox mr-1"></i>OTP Inbox
                    </a>
                @endif
                <span class="opacity-40">|</span>
                <a href="{{ request()->fullUrlWithQuery(['dev' => 0]) }}" class="bg-rose-600/80 hover:bg-rose-600 text-white px-2 py-0.5 rounded text-[10px] font-semibold transition"><i class="fa-solid fa-xmark mr-1"></i> Exit Dev Mode</a>
            </div>
        </div>
    </div>
    @endif

    <!-- ── Authentic Meramot Header (Compact Native Mobile Shell + Full Desktop Toolbar) ── -->
    @php
        $hideMobileBottomNav = request()->is(
            'ai-consultant*',
            'cart',
            'checkout*',
            'payment*',
            'login',
            'register',
            'forgot-password',
            'verify-otp'
        );
    @endphp
    <header class="relative z-[80] w-full border-b border-[var(--border)] bg-[var(--mint-100)]/85 dark:bg-[#0f1512]/85 backdrop-blur-xl pt-safe">
        <div class="mx-auto flex max-w-7xl flex-col gap-3 px-4 py-3.5 md:gap-4 md:px-6 md:py-5">
            
            <!-- ── Row 1: Logo + hamburger (mobile) / Logo + location + actions (desktop) ── -->
            <div class="meramot-header-top-row relative z-30 flex items-center justify-between gap-3 md:grid md:grid-cols-[auto_minmax(0,1fr)_auto] md:items-center md:gap-3 lg:gap-4">
                
                <!-- Hamburger — mobile only -->
                <button
                    type="button"
                    @click="mobileMenuOpen = !mobileMenuOpen"
                    class="flex h-[43px] w-[43px] shrink-0 items-center justify-center rounded-[10px] bg-[var(--card)] text-lg text-[var(--foreground)] shadow-sm md:hidden"
                    aria-label="Toggle navigation menu"
                >
                    <span x-text="mobileMenuOpen ? '✕' : '☰'">☰</span>
                </button>

                <!-- Brand Logo (Centered on mobile, left-aligned on desktop) -->
                <div class="flex flex-1 justify-center md:justify-start">
                    <a href="/" class="inline-flex items-center">
                        <img
                            src="/images/meramot.svg"
                            alt="Meramot Logo"
                            class="h-[4.62rem] w-auto object-contain md:h-[5.1975rem] lg:h-[6.3525rem]"
                        />
                    </a>
                </div>

                <!-- Desktop-only: Location Button (Matches NavbarLocationButton.tsx) -->
                <div class="hidden md:flex md:justify-center">
                    <button
                        type="button"
                        @click="openLocationModal()"
                        :title="locationLabel"
                        aria-label="Choose your location"
                        class="group inline-flex max-w-full items-center gap-2 rounded-full border border-[var(--border)] bg-[var(--card)] px-3 lg:px-4 py-2.5 text-sm font-semibold text-[var(--foreground)] shadow-sm transition hover:border-[var(--accent-dark)] hover:bg-[var(--mint-50)]"
                    >
                        <i class="fa-solid fa-location-dot shrink-0 text-[var(--accent-dark)] text-base"></i>
                        <span class="hidden lg:inline max-w-[160px] xl:max-w-[220px] truncate" x-text="locationLabel">Choose your location</span>
                    </button>
                </div>

                <!-- Right side icons — always visible -->
                <div class="flex shrink-0 items-center gap-2 md:gap-3">
                    
                    <!-- Notification Bell Dropdown (Desktop Only; Mobile uses Drawer Notification Tile) -->
                    <div
                        class="relative hidden md:block"
                        x-data="meramotNotificationPanel('dropdown')"
                    >
                        <button
                            type="button"
                            @click="toggleDropdown()"
                            class="relative flex h-10 w-10 items-center justify-center rounded-full bg-[var(--mint-200)] text-[var(--foreground)] transition hover:bg-[var(--mint-300)]"
                            title="Notifications"
                            aria-label="Notifications"
                        >
                            <i class="fa-regular fa-bell text-sm"></i>
                            <span
                                x-show="unreadCount > 0"
                                x-cloak
                                x-text="unreadCount"
                                class="absolute -top-1 -right-1 flex h-4 min-w-[16px] items-center justify-center rounded-full bg-rose-600 px-1 text-[9px] font-semibold text-white shadow"
                            >{{ $unreadNotifCount }}</span>
                        </button>

                        <div
                            x-show="notifOpen"
                            @click.away="notifOpen = false; openMenuId = null"
                            @keydown.escape.window="if (notifOpen) { notifOpen = false; openMenuId = null; }"
                            x-cloak
                            class="absolute right-0 z-[90] mt-2 w-96 overflow-hidden rounded-[20px] border border-[var(--tile-border-idle)] dark:border-[var(--border)] bg-[#f7fef4] dark:bg-[#141e18] shadow-2xl text-xs"
                        >
                            @include('partials.notification-panel', ['mode' => 'dropdown'])
                        </div>
                    </div>

                    <!-- Financial Ledger -->
                    @if($isDevMode)
                    <a href="/admin/financial-overview" class="flex h-10 w-10 items-center justify-center rounded-full bg-[var(--mint-200)] text-[var(--foreground)] transition hover:bg-[var(--mint-300)] hover:scale-105" title="Financial Ledger & Overview">
                        <i class="fa-solid fa-scale-balanced text-sm text-emerald-800 dark:text-emerald-300"></i>
                    </a>
                    @endif

                    <!-- Mobile Quick Cart Icon (Visible on Mobile Header for Active Customers, Vendors & Guests) -->
                    @if(!$isAdminAuth && !$isRiderAuth && !$isBannedCustomer)
                    <a
                        href="/cart"
                        class="meramot-cart-btn relative flex h-10 w-10 items-center justify-center rounded-full bg-[var(--mint-200)] text-[var(--foreground)] transition duration-200 hover:bg-[var(--mint-300)] md:hidden"
                        title="Service Cart"
                        aria-label="Service Cart"
                    >
                        <i class="fa-solid fa-cart-shopping text-sm"></i>
                        <span
                            data-cart-badge
                            class="{{ $navCartCount > 0 ? '' : 'hidden' }} absolute -top-1 -right-1 flex h-4 min-w-[16px] items-center justify-center rounded-full bg-[var(--accent-dark)] px-1 text-[9px] font-bold text-[var(--accent-foreground)] shadow"
                        >{{ $navCartCount }}</span>
                    </a>
                    @else
                    <div class="h-[43px] w-[43px] shrink-0 md:hidden" aria-hidden="true"></div>
                    @endif

                    <!-- Desktop: Full Action Bar -->
                    <div class="hidden md:flex md:items-center md:gap-2 lg:gap-3">
                        
                        <!-- Theme Toggle Button -->
                        <button
                            type="button"
                            @click="toggleDark()"
                            class="flex h-10 w-10 items-center justify-center rounded-full bg-[var(--mint-200)] text-[var(--foreground)] transition hover:bg-[var(--mint-300)]"
                            title="Toggle Light / Dark mode"
                            aria-label="Toggle color theme"
                        >
                            <i :class="darkMode ? 'fa-solid fa-sun text-amber-400' : 'fa-solid fa-moon text-[var(--foreground)]'"></i>
                        </button>

                        <!-- Workspace Pill for Active Rider / Vendor / Admin Sessions -->
                        @if($isRiderAuth && !request()->is('delivery*'))
                            <a
                                href="/delivery"
                                class="inline-flex h-10 items-center gap-2 whitespace-nowrap rounded-full border border-[var(--border)] bg-[var(--card)] px-3 lg:px-4 py-2 text-xs font-bold text-[var(--accent-dark)] shadow-sm transition hover:border-[var(--accent-dark)] hover:bg-[var(--mint-50)]"
                            >
                                <i class="fa-solid fa-motorcycle text-[var(--accent-dark)]"></i>
                                <span class="sr-only lg:not-sr-only">Rider Dashboard</span>
                            </a>
                        @elseif($isVendorAuth && !request()->is('vendor/dashboard*'))
                            <a
                                href="{{ $vendorWorkspaceUrl }}"
                                class="inline-flex h-10 items-center gap-2 whitespace-nowrap rounded-full border border-[var(--border)] bg-[var(--card)] px-3 lg:px-4 py-2 text-xs font-bold text-[var(--accent-dark)] shadow-sm transition hover:border-[var(--accent-dark)] hover:bg-[var(--mint-50)]"
                            >
                                <i class="fa-solid fa-store text-[var(--accent-dark)]"></i>
                                <span class="sr-only lg:not-sr-only">{{ $vendorWorkspaceLabel }}</span>
                            </a>
                        @elseif($isAdminAuth && !request()->is('admin*'))
                            <a
                                href="/admin"
                                class="inline-flex h-10 items-center gap-2 whitespace-nowrap rounded-full border border-[var(--border)] bg-[var(--card)] px-3 lg:px-4 py-2 text-xs font-bold text-[var(--accent-dark)] shadow-sm transition hover:border-[var(--accent-dark)] hover:bg-[var(--mint-50)]"
                            >
                                <i class="fa-solid fa-shield-halved text-[var(--accent-dark)]"></i>
                                <span class="sr-only lg:not-sr-only">Admin Console</span>
                            </a>
                        @endif

                        <!-- Sign In / Sign Up or User Dropdown -->
                        @auth
                            <div class="relative" x-data="{ userMenuOpen: false }">
                                <button
                                    @click="userMenuOpen = !userMenuOpen"
                                    type="button"
                                    class="inline-flex max-w-full items-center justify-center gap-2 whitespace-nowrap text-center rounded-full bg-[var(--accent-dark)] px-3.5 lg:px-5 py-2 text-sm font-semibold text-[var(--accent-foreground)] shadow-sm hover:opacity-90 transition"
                                >
                                    @if(!empty(auth()->user()->avatar_url))
                                        <img src="{{ auth()->user()->avatar_url }}" alt="" class="h-6 w-6 rounded-full object-cover border border-white/40 shrink-0">
                                    @endif
                                    <span class="max-w-[96px] lg:max-w-[150px] xl:max-w-[210px] truncate">{{ auth()->user()->name ?? 'User' }}</span>
                                    <span class="ml-0.5 text-xs shrink-0">▼</span>
                                </button>

                                <div
                                    x-show="userMenuOpen"
                                    @click.away="userMenuOpen = false"
                                    x-cloak
                                    class="absolute right-0 z-[90] mt-2 w-64 rounded-[20px] border border-[var(--tile-border-idle)] dark:border-[var(--border)] bg-[#f7fef4] dark:bg-[#141e18] p-2 shadow-2xl text-sm"
                                >
                                    @if($isAdminAuth)
                                        <a href="/admin" class="block rounded-lg bg-[var(--mint-100)] px-4 py-2.5 font-bold text-[var(--accent-dark)] transition hover:bg-[var(--mint-200)]">
                                            <i class="fa-solid fa-shield-halved mr-1.5"></i> Admin Console
                                        </a>
                                        <a href="/admin/vendors/pending" class="mt-1 block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                            Verify Vendors
                                        </a>
                                        <a href="/admin/delivery-agents/pending" class="block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                            Verify Riders
                                        </a>
                                        <a href="/admin/financial-overview" class="block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                            Financial Ledger
                                        </a>
                                        <a href="/admin/payouts/manage" class="block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                            Payout Settlements
                                        </a>
                                        <a href="/admin/moderation" class="block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                            Moderation &amp; Disputes
                                        </a>
                                        <a href="/admin/warranties" class="block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                            Warranties
                                        </a>
                                        <a href="/admin/vouchers" class="block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                            Featured Vouchers
                                        </a>
                                        <a href="/admin/audit-logs" class="block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                            Audit Logs
                                        </a>
                                        <div class="my-1.5 border-t border-[var(--border)]"></div>
                                        <a href="/spare-parts" class="block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                            Spare Parts Marketplace
                                        </a>
                                        <a href="/shops" class="block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                            Explore shops
                                        </a>
                                        <a href="/profile" class="block rounded-lg px-4 py-2.5 font-semibold text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                            <i class="fa-regular fa-user mr-1.5 text-[var(--accent-dark)]"></i> Account Profile
                                        </a>
                                    @elseif($isVendorAuth)
                                        <a href="{{ $vendorWorkspaceUrl }}" class="block rounded-lg bg-[var(--mint-100)] px-4 py-2.5 font-bold text-[var(--accent-dark)] transition hover:bg-[var(--mint-200)]">
                                            <i class="fa-solid fa-store mr-1.5"></i> {{ $vendorWorkspaceLabel }}
                                        </a>
                                        @if($navVendorReady)
                                            <a href="/vendor/bidding-board" class="mt-1 block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                                Bidding Board
                                            </a>
                                            <a href="/vendor/dashboard?tab=services_deals" class="block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                                Services &amp; Deals
                                            </a>
                                            <a href="/vendor/dashboard?tab=spare_parts" class="block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                                Spare Parts
                                            </a>
                                            <a href="/vendor/dashboard?tab=vouchers" class="block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                                Vouchers
                                            </a>
                                            <a href="/vendor/dashboard?tab=payouts" class="block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                                Earnings &amp; Payouts
                                            </a>
                                            <a href="/vendor/reviews" class="block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                                Customer Reviews
                                            </a>
                                            <a href="/vendor/alert-settings" class="block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                                Alert &amp; SMS Settings
                                            </a>
                                        @endif
                                        @if($navVendorApproved)
                                            <a href="/vendor/setup-shop" class="block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                                Shop Pricing &amp; Services
                                            </a>
                                        @endif
                                        <a href="/vendor/onboarding" class="block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                            Verification &amp; Onboarding
                                        </a>
                                        <div class="my-1.5 border-t border-[var(--border)]"></div>
                                        <a href="/spare-parts" class="block rounded-lg px-4 py-2.5 font-semibold text-[var(--accent-dark)] transition hover:bg-[var(--mint-50)]">
                                            🔩 Spare Parts Marketplace
                                        </a>
                                        <a href="/orders" class="block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                            My Spare Part Orders
                                        </a>
                                        <a href="/cart" class="block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                            Spare Parts Cart
                                        </a>
                                        <a href="/shops" class="block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                            Explore shops
                                        </a>
                                        <a href="/profile" class="block rounded-lg px-4 py-2.5 font-semibold text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                            <i class="fa-regular fa-user mr-1.5 text-[var(--accent-dark)]"></i> Account Profile
                                        </a>
                                    @elseif($isRiderAuth)
                                        <a href="/delivery" class="block rounded-lg bg-[var(--mint-100)] px-4 py-2.5 font-bold text-[var(--accent-dark)] transition hover:bg-[var(--mint-200)]">
                                            <i class="fa-solid fa-motorcycle mr-1.5"></i> Rider Dashboard
                                        </a>
                                        <a href="/delivery/jobs-queue" class="mt-1 block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                            Job Queue
                                        </a>
                                        <a href="/delivery/map" class="block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                            Delivery Map
                                        </a>
                                        <a href="/delivery/earnings" class="block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                            Rider Earnings
                                        </a>
                                        <a href="/delivery/profile" class="block rounded-lg px-4 py-2.5 font-semibold text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                            <i class="fa-regular fa-id-badge mr-1.5 text-[var(--accent-dark)]"></i> Rider Profile
                                        </a>
                                        <div class="my-1.5 border-t border-[var(--border)]"></div>
                                        <a href="/spare-parts" class="block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                            Spare Parts Marketplace
                                        </a>
                                        <a href="/shops" class="block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                            Explore shops
                                        </a>
                                    @else
                                        <a href="/requests" class="block rounded-lg px-4 py-2.5 font-semibold text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                            {{ $isBannedCustomer ? 'Ongoing & Past Orders' : 'My Repair Requests' }}
                                        </a>
                                        <a href="/requests?filter=WARRANTY" class="block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                            Active Warranties
                                        </a>
                                        <a href="/support" class="block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                            Support &amp; Disputes
                                        </a>
                                        @if(!$isBannedCustomer)
                                            <a href="/requests/create" class="block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]" data-i18n="post_repair_request">
                                                Make Repair Request
                                            </a>
                                            <a href="/cart" class="block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]" data-i18n="view_cart">
                                                View cart
                                            </a>
                                        @endif
                                        <a href="/shops" class="block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]" data-i18n="explore_shops_short">
                                            Explore shops
                                        </a>
                                        <a href="/spare-parts" class="block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]" data-i18n="spare_parts_market">
                                            Spare Parts Marketplace
                                        </a>
                                        <a href="/packages/catalog" class="block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]" data-i18n="service_packages">
                                            Service Packages
                                        </a>
                                        <a href="/ai-consultant/chat" class="flex items-center gap-2 rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                            <img src="/images/mistri-ai-avatar.png" alt="Mistri AI" class="h-5 w-5 rounded-full bg-[var(--mint-100)] p-0.5 object-contain shrink-0">
                                            <span data-i18n="ai_help_chat">Mistri AI</span>
                                        </a>
                                        <a href="/profile" class="block rounded-lg px-4 py-2.5 font-semibold text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                            <i class="fa-regular fa-user mr-1.5 text-[var(--accent-dark)]"></i> <span data-i18n="account_profile">Account Profile</span>
                                        </a>
                                    @endif
                                    <div class="my-1 border-t border-[var(--border)]"></div>
                                    <button
                                        type="button"
                                        @click="userMenuOpen = false; showLogoutConfirm = true"
                                        class="block w-full rounded-md px-4 py-2.5 text-left font-medium text-rose-700 dark:text-rose-400 transition hover:bg-rose-50 dark:hover:bg-rose-950/40"
                                        data-i18n="log_out"
                                    >
                                        Log out
                                    </button>
                                </div>
                            </div>
                        @else
                            <a
                                href="/login"
                                class="inline-flex items-center justify-center whitespace-nowrap text-center rounded-full bg-[var(--accent-dark)] px-4 lg:px-6 py-2.5 text-sm font-semibold text-[var(--accent-foreground)] shadow-sm transition hover:opacity-90"
                                data-i18n="sign_in_up"
                            >
                                Sign in/Sign up
                            </a>
                        @endauth

                        <!-- Language Switcher Pill -->
                        <div class="relative" x-data="{ langMenuOpen: false, currentLang: localStorage.getItem('meramot_lang') || 'en' }">
                            <button
                                type="button"
                                @click="langMenuOpen = !langMenuOpen"
                                class="whitespace-nowrap rounded-full bg-[var(--mint-200)] px-3 lg:px-5 py-2.5 text-sm font-medium text-[var(--foreground)] transition hover:bg-[var(--mint-300)]"
                            >
                                <span class="hidden lg:inline" x-text="currentLang === 'bn' ? 'বাংলা' : 'English'">English</span><span class="lg:hidden" x-text="currentLang === 'bn' ? 'বাং' : 'EN'">EN</span> ▼
                            </button>

                            <div
                                x-show="langMenuOpen"
                                @click.away="langMenuOpen = false"
                                x-cloak
                                class="absolute right-0 z-[90] mt-2 w-44 rounded-[18px] border border-[var(--tile-border-idle)] dark:border-[var(--border)] bg-[#f7fef4] dark:bg-[#141e18] p-1.5 shadow-2xl text-sm"
                            >
                                <button
                                    type="button"
                                    @click="currentLang = 'en'; localStorage.setItem('meramot_lang', 'en'); langMenuOpen = false; window.MeramotI18n && window.MeramotI18n.apply('en'); showToast({ message: 'Language set to English.', type: 'success' })"
                                    class="block w-full rounded-md px-3 py-2 text-left text-[var(--foreground)] hover:bg-[var(--mint-50)]"
                                >
                                    English
                                </button>
                                <button
                                    type="button"
                                    @click="currentLang = 'bn'; localStorage.setItem('meramot_lang', 'bn'); langMenuOpen = false; window.MeramotI18n && window.MeramotI18n.apply('bn'); showToast({ message: 'বাংলা ইন্টারফেস চালু করা হয়েছে।', type: 'success' })"
                                    class="block w-full rounded-md px-3 py-2 text-left text-[var(--foreground)] hover:bg-[var(--mint-50)]"
                                >
                                    বাংলা
                                </button>
                            </div>
                        </div>

                        <!-- Cart Button (Opens Slide-Over Mini-Cart when populated or navigates to `/cart`) -->
                        @if(!$isAdminAuth && !$isRiderAuth && !$isBannedCustomer)
                        <a
                            href="/cart"
                            @click="if ({{ $navCartCount }} > 0 && !window.location.pathname.startsWith('/cart')) { $event.preventDefault(); miniCartOpen = true; }"
                            class="meramot-cart-btn relative flex h-10 w-10 items-center justify-center rounded-full bg-[var(--mint-200)] text-[var(--foreground)] transition duration-200 hover:scale-105 hover:bg-[var(--mint-300)]"
                            title="Service Cart"
                            aria-label="Service Cart"
                        >
                            <i class="fa-solid fa-cart-shopping text-sm"></i>
                            <span
                                data-cart-badge
                                class="{{ $navCartCount > 0 ? '' : 'hidden' }} absolute -top-1 -right-1 flex h-4 min-w-[16px] items-center justify-center rounded-full bg-[var(--accent-dark)] px-1 text-[9px] font-bold text-[var(--accent-foreground)] shadow"
                            >{{ $navCartCount }}</span>
                        </a>
                        @endif
                    </div>
                </div>
            </div>

            <!-- ── Row 2: Mobile Location Button & Compact Search (Mobile Only) ── -->
            <div class="relative z-20 mt-1 md:mt-0 md:hidden">
                <div class="flex items-center gap-2">
                    <button
                        type="button"
                        @click="openLocationModal()"
                        class="shrink-0 p-1.5 text-[var(--accent-dark)]"
                        aria-label="Change location"
                    >
                        <i class="fa-solid fa-location-dot text-2xl"></i>
                    </button>
                    @php
                        $headerSearchAction = '/search';
                        $headerScope = 'all';
                    @endphp
                    <form action="{{ $headerSearchAction }}"
                          method="GET"
                          x-data="meramotTypeahead(@js(request('q', '')), @js($headerScope))"
                          @click.outside="close()"
                          @submit="close()"
                          class="relative flex-1">
                        @if(request('lat') && request('lng'))
                            <input type="hidden" name="lat" value="{{ request('lat') }}">
                            <input type="hidden" name="lng" value="{{ request('lng') }}">
                        @endif
                        <input
                            type="text"
                            name="q"
                            data-header-search-input
                            value="{{ request('q') }}"
                            x-model="query"
                            autocomplete="off"
                            @input.debounce.180ms="fetchSuggestions()"
                            @focus="onFocus()"
                            @keydown.down.prevent="moveSelection(1)"
                            @keydown.up.prevent="moveSelection(-1)"
                            @keydown.enter="onEnter($event)"
                            @keydown.escape="close()"
                            placeholder="Search spare parts, workshops, or fixed packages..."
                            data-i18n-placeholder="search_header_placeholder"
                            class="w-full rounded-full border border-[var(--border)] bg-white/90 dark:bg-[var(--mint-100)] py-2 pl-4 pr-16 text-[0.875rem] text-[var(--foreground)] shadow-sm outline-none placeholder:text-[var(--muted-foreground)] focus:border-[var(--tile-border-hover)]"
                        />
                        <div class="absolute right-1.5 top-1/2 -translate-y-1/2 flex items-center gap-1">
                            <button type="button"
                                    x-show="query.trim().length > 0"
                                    x-cloak
                                    @click="clearQuery($event)"
                                    aria-label="Clear search"
                                    class="flex h-7 w-7 items-center justify-center rounded-full text-xs text-[var(--muted-foreground)] hover:text-[var(--foreground)] cursor-pointer"
                                    title="Clear search">✕</button>
                            <button type="submit" aria-label="Search" class="flex h-7 px-3 items-center justify-center rounded-full bg-[var(--accent-dark)] text-xs text-[var(--accent-foreground)] shadow-sm hover:opacity-90 transition">
                                <i class="fa-solid fa-magnifying-glass"></i>
                            </button>
                        </div>
                        @include('partials.search-suggest-dropdown')
                    </form>
                </div>
            </div>

            <!-- ── Row 3: Category Tabs + Search (Desktop) ── -->
            <div class="relative z-20 mt-1 flex flex-col gap-2 md:mt-0 md:flex-row md:items-center md:justify-between md:gap-4">
                @php
                    $activeCategory = request('category', '');
                    $isSparePartsNav = request()->is('spare-parts*') || $activeCategory === 'SPARE_PARTS';
                @endphp
                <div class="flex items-center justify-between sm:justify-start gap-1.5 sm:gap-2 overflow-x-auto no-scrollbar whitespace-nowrap text-[12px] sm:text-[13px] font-medium text-[var(--foreground)] md:flex-nowrap md:shrink-0 md:items-center md:gap-2 md:text-[13.5px]">
                    <a
                        href="/shops?category=COURIER_PICKUP"
                        class="inline-flex items-center rounded-full px-3.5 py-1.5 transition {{ $activeCategory === 'COURIER_PICKUP' ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] font-semibold shadow-sm' : 'text-[var(--foreground)] hover:bg-[var(--card)] hover:text-[var(--tile-border-hover)]' }}"
                        data-i18n="nav_courier_pickup"
                    >
                        Courier Pickup
                    </a>
                    <a
                        href="/shops?category=IN_SHOP_REPAIR"
                        class="inline-flex items-center rounded-full px-3.5 py-1.5 transition {{ $activeCategory === 'IN_SHOP_REPAIR' ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] font-semibold shadow-sm' : 'text-[var(--foreground)] hover:bg-[var(--card)] hover:text-[var(--tile-border-hover)]' }}"
                        data-i18n="nav_inshop_repair"
                    >
                        In-shop Repair
                    </a>
                    <a
                        href="/spare-parts"
                        class="inline-flex items-center rounded-full px-3.5 py-1.5 transition {{ $isSparePartsNav ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] font-semibold shadow-sm' : 'text-[var(--foreground)] hover:bg-[var(--card)] hover:text-[var(--tile-border-hover)]' }}"
                        data-i18n="nav_spare_parts"
                    >
                        Spare Parts
                    </a>
                    <a
                        href="/packages/catalog"
                        class="inline-flex items-center rounded-full px-3.5 py-1.5 transition {{ request()->is('packages*') ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] font-semibold shadow-sm' : 'text-[var(--foreground)] hover:bg-[var(--card)] hover:text-[var(--tile-border-hover)]' }}"
                        data-i18n="nav_fixed_packages"
                    >
                        Fixed Packages
                    </a>
                    <a
                        href="{{ route('about') }}"
                        class="inline-flex items-center rounded-full px-3.5 py-1.5 transition {{ request()->routeIs('about') ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] font-semibold shadow-sm' : 'text-[var(--foreground)] hover:bg-[var(--card)] hover:text-[var(--tile-border-hover)]' }}"
                    >
                        About Us
                    </a>
                </div>

                <form action="{{ $headerSearchAction }}"
                      method="GET"
                      x-data="meramotTypeahead(@js(request('q', '')), @js($headerScope))"
                      @click.outside="close()"
                      @submit="close()"
                      class="relative hidden w-full min-w-0 md:block md:flex-1 md:max-w-[640px]">
                    @if(request('lat') && request('lng'))
                        <input type="hidden" name="lat" value="{{ request('lat') }}">
                        <input type="hidden" name="lng" value="{{ request('lng') }}">
                    @endif
                    <input
                        type="text"
                        name="q"
                        data-header-search-input
                        value="{{ request('q') }}"
                        x-model="query"
                        autocomplete="off"
                        @input.debounce.180ms="fetchSuggestions()"
                        @focus="onFocus()"
                        @keydown.down.prevent="moveSelection(1)"
                        @keydown.up.prevent="moveSelection(-1)"
                        @keydown.enter="onEnter($event)"
                        @keydown.escape="close()"
                        placeholder="Search spare parts, workshops, or fixed packages..."
                        data-i18n-placeholder="search_header_placeholder"
                        class="w-full rounded-full border border-[var(--border)] bg-white/90 dark:bg-[var(--mint-100)] py-2.5 pl-4 pr-20 text-[13.5px] text-[var(--foreground)] shadow-sm outline-none placeholder:text-[var(--muted-foreground)] focus:border-[var(--tile-border-hover)] transition"
                    />
                    <div class="absolute right-1.5 top-1/2 -translate-y-1/2 flex items-center gap-1">
                        <kbd x-show="query.trim().length === 0"
                             aria-hidden="true"
                             title="Press / to focus search"
                             class="hidden lg:inline-flex h-6 min-w-[22px] items-center justify-center rounded-full border border-[var(--border)] bg-[var(--mint-100)] px-1.5 font-mono text-[10px] font-semibold text-[var(--muted-foreground)] pointer-events-none select-none">/</kbd>
                        <button type="button"
                                x-show="query.trim().length > 0"
                                x-cloak
                                @click="clearQuery($event)"
                                aria-label="Clear search"
                                class="flex h-7 w-7 items-center justify-center rounded-full text-xs font-semibold text-[var(--muted-foreground)] hover:bg-[var(--mint-100)] hover:text-[var(--foreground)] transition cursor-pointer"
                                title="Clear search">✕</button>
                        <button type="submit" aria-label="Search" class="flex h-7 px-3.5 items-center justify-center rounded-full bg-[var(--accent-dark)] text-xs text-[var(--accent-foreground)] shadow-sm hover:opacity-90 transition">
                            <i class="fa-solid fa-magnifying-glass"></i>
                        </button>
                    </div>
                    @include('partials.search-suggest-dropdown')
                </form>
            </div>
        </div>
    </header>

    <!-- ── Mobile Drawer Panel (Exact match to Navbar.tsx mobile menu) ── -->
    <div x-show="mobileMenuOpen" x-cloak class="fixed inset-0 z-[110] md:hidden">
        <div @click="mobileMenuOpen = false" class="mobile-sidebar-backdrop"></div>
        <aside class="mobile-sidebar-panel">
            <div class="mb-4 flex items-center justify-between">
                <a href="/" @click="mobileMenuOpen = false">
                    <img src="/images/meramot.svg" alt="Meramot" class="h-14 w-auto object-contain">
                </a>
                <button
                    type="button"
                    @click="mobileMenuOpen = false"
                    class="flex h-8 w-8 items-center justify-center rounded-full bg-[var(--mint-100)] text-sm font-bold text-[var(--accent-dark)]"
                >
                    ✕
                </button>
            </div>

            <div class="mb-4 flex items-center gap-4">
                <button
                    type="button"
                    x-data="{ unread: {{ $unreadNotifCount }} }"
                    @meramot-notifs-synced.window="unread = Number($event.detail?.unread_count || 0)"
                    @click="mobileMenuOpen = false; notifModalOpen = true"
                    class="relative flex h-9 w-9 items-center justify-center rounded-full bg-[var(--mint-200)] text-[var(--foreground)] transition hover:bg-[var(--mint-300)]"
                    title="Notifications"
                    aria-label="Notifications"
                >
                    <i class="fa-regular fa-bell text-sm"></i>
                    <span
                        x-show="unread > 0"
                        x-cloak
                        x-text="unread"
                        class="absolute -top-1 -right-1 flex h-4 min-w-[16px] items-center justify-center rounded-full bg-rose-600 px-1 text-[9px] font-semibold text-white shadow"
                    >{{ $unreadNotifCount }}</span>
                </button>
                <button
                    type="button"
                    @click="toggleDark()"
                    class="flex h-9 w-9 items-center justify-center rounded-full bg-[var(--mint-200)] text-[var(--foreground)] transition hover:bg-[var(--mint-300)]"
                    title="Toggle theme"
                    aria-label="Toggle theme"
                >
                    <i :class="darkMode ? 'fa-solid fa-sun text-amber-400' : 'fa-solid fa-moon'"></i>
                </button>
            </div>

            <nav class="space-y-1">
                @if($isRiderAuth)
                    <a href="/delivery" @click="mobileMenuOpen = false" class="block rounded-xl bg-[var(--mint-100)] px-4 py-3 text-sm font-bold text-[var(--accent-dark)] hover:bg-[var(--mint-200)]">
                        <i class="fa-solid fa-motorcycle mr-2"></i> Rider Dashboard
                    </a>
                    <a href="/delivery/map" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm font-semibold text-[var(--foreground)] hover:bg-[var(--mint-50)]">
                        Delivery Map
                    </a>
                    <a href="/delivery/earnings" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]">
                        Rider Earnings
                    </a>
                    <a href="/delivery/profile" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]">
                        Rider Profile
                    </a>
                    <div class="my-2 border-t border-[var(--border)]"></div>
                    <a href="/shops" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]">
                        Explore all shops
                    </a>
                @elseif($isVendorAuth)
                    <a href="{{ $vendorWorkspaceUrl }}" @click="mobileMenuOpen = false" class="block rounded-xl bg-[var(--mint-100)] px-4 py-3 text-sm font-bold text-[var(--accent-dark)] hover:bg-[var(--mint-200)]">
                        <i class="fa-solid fa-store mr-2"></i> {{ $vendorWorkspaceLabel }}
                    </a>
                    @if($navVendorReady)
                        <a href="/vendor/bidding-board" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm font-semibold text-[var(--foreground)] hover:bg-[var(--mint-50)]">
                            Bidding Board
                        </a>
                        <a href="/vendor/dashboard?tab=services_deals" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]">
                            Services &amp; Deals
                        </a>
                        <a href="/vendor/dashboard?tab=spare_parts" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]">
                            Spare Parts
                        </a>
                        <a href="/vendor/dashboard?tab=vouchers" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]">
                            Vouchers
                        </a>
                        <a href="/vendor/dashboard?tab=payouts" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]">
                            Earnings &amp; Payouts
                        </a>
                        <a href="/vendor/reviews" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]">
                            Customer Reviews
                        </a>
                        <a href="/vendor/alert-settings" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]">
                            Alert &amp; SMS Settings
                        </a>
                    @endif
                    @if($navVendorApproved)
                        <a href="/vendor/setup-shop" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]">
                            Shop Pricing &amp; Services
                        </a>
                    @endif
                    <a href="/vendor/onboarding" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]">
                        Verification &amp; Onboarding
                    </a>
                    <div class="my-2 border-t border-[var(--border)]"></div>
                    <a href="/spare-parts" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm font-bold text-[var(--accent-dark)] hover:bg-[var(--mint-50)]">
                        Spare Parts Marketplace
                    </a>
                    <a href="/orders" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]">
                        My Spare Part Orders
                    </a>
                    <a href="/cart" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]">
                        Spare Parts Cart
                    </a>
                    <a href="/shops" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]">
                        Explore all shops
                    </a>
                @elseif($isAdminAuth)
                    <a href="/admin" @click="mobileMenuOpen = false" class="block rounded-xl bg-[var(--mint-100)] px-4 py-3 text-sm font-bold text-[var(--accent-dark)] hover:bg-[var(--mint-200)]">
                        <i class="fa-solid fa-shield-halved mr-2"></i> Admin Console
                    </a>
                    <a href="/admin/vendors/pending" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm font-semibold text-[var(--foreground)] hover:bg-[var(--mint-50)]">
                        Verify Vendors
                    </a>
                    <a href="/admin/delivery-agents/pending" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]">
                        Verify Riders
                    </a>
                    <a href="/admin/financial-overview" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]">
                        Financial Ledger
                    </a>
                    <a href="/admin/payouts/manage" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]">
                        Payout Settlements
                    </a>
                    <a href="/admin/moderation" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]">
                        Moderation &amp; Disputes
                    </a>
                    <a href="/admin/warranties" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]">
                        Warranties
                    </a>
                    <a href="/admin/vouchers" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]">
                        Featured Vouchers
                    </a>
                    <a href="/admin/audit-logs" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]">
                        Audit Logs
                    </a>
                    <div class="my-2 border-t border-[var(--border)]"></div>
                    <a href="/spare-parts" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]">
                        Spare Parts Marketplace
                    </a>
                    <a href="/shops" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]">
                        Explore all shops
                    </a>
                @else
                    <a href="/shops" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]" data-i18n="explore_all_shops">
                        Explore all shops
                    </a>
                    <a href="/spare-parts" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm font-semibold text-[var(--foreground)] hover:bg-[var(--mint-50)]" data-i18n="spare_parts_market">
                        Spare Parts Marketplace
                    </a>
                    <a href="/requests" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm font-semibold text-[var(--foreground)] hover:bg-[var(--mint-50)]">
                        {{ $isBannedCustomer ? 'Ongoing & Past Orders' : 'My Repair Requests' }}
                    </a>
                    <a href="/requests?filter=WARRANTY" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]">
                        Active Warranties
                    </a>
                    <a href="/support" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]" data-i18n="support_disputes">
                        Support &amp; Disputes
                    </a>
                    @auth
                        <a href="/notifications" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]">
                            Notifications
                        </a>
                    @endauth
                    @if(!$isBannedCustomer)
                        <a href="/requests/create" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]" data-i18n="post_repair_request">
                            Make Repair Request
                        </a>
                        <a href="/cart" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]" data-i18n="service_cart">
                            Service Cart
                        </a>
                    @endif
                    <a href="/packages/catalog" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]" data-i18n="service_packages">
                        Service Packages
                    </a>
                    <a href="/ai-consultant/chat" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]" data-i18n="ai_diagnostics">
                        AI Diagnostic Help
                    </a>
                    <div class="my-1.5 border-t border-[var(--border)]"></div>
                    <a href="/vendor/apply" @click="mobileMenuOpen = false" class="block rounded-lg px-4 py-2.5 text-sm font-bold text-emerald-800 dark:text-emerald-300 hover:bg-[var(--mint-50)]">
                        {{ $isCustomerAuth ? 'Become a Partner Shop' : 'Apply as Partner Shop' }}
                    </a>
                    <a href="{{ $isCustomerAuth ? '/delivery-agent/register' : '/delivery/login' }}" @click="mobileMenuOpen = false" class="block rounded-lg px-4 py-2.5 text-sm font-bold text-sky-900 dark:text-sky-300 hover:bg-[var(--mint-50)]">
                        {{ $isCustomerAuth ? 'Become a Delivery Partner' : 'Delivery Partner Login' }}
                    </a>
                    @if($isDevMode)
                        <a href="/admin" @click="mobileMenuOpen = false" class="block rounded-lg px-4 py-2.5 text-sm font-bold text-teal-800 dark:text-teal-300 hover:bg-[var(--mint-50)]">
                            <i class="fa-solid fa-shield-halved mr-2"></i> Admin Console
                        </a>
                    @endif
                @endif
                <a href="{{ route('about') }}" @click="mobileMenuOpen = false" class="block rounded-lg px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]">
                    About Us
                </a>
                <div class="my-2 border-t border-[var(--border)]"></div>
                @auth
                    @if(!$isRiderAuth)
                        <a href="/profile" @click="mobileMenuOpen = false" class="block rounded-lg px-4 py-3 text-sm font-semibold text-[var(--foreground)] hover:bg-[var(--mint-50)]">
                            <i class="fa-regular fa-user mr-2 text-[var(--accent-dark)]"></i> <span data-i18n="account_profile">Account Profile</span>
                        </a>
                    @endif
                    <button
                        type="button"
                        @click="mobileMenuOpen = false; showLogoutConfirm = true"
                        class="block w-full rounded-lg px-4 py-3 text-left text-sm font-medium text-rose-700 dark:text-rose-400 hover:bg-rose-50 dark:hover:bg-rose-950/40"
                        data-i18n="log_out"
                    >
                        Log out
                    </button>
                @else
                    <a href="/login" @click="mobileMenuOpen = false" class="meramot-btn-primary w-full py-3 text-sm" data-i18n="sign_in_up">
                        Sign In / Sign Up
                    </a>
                @endauth
            </nav>
        </aside>
    </div>

    <!-- ── OpenStreetMap + Leaflet Location Picker Modal (Minimalist Map-First Redesign) ── -->
    <div
        x-show="locationModalOpen"
        x-cloak
        @keydown.escape.window="if (locationModalOpen) locationModalOpen = false"
        class="fixed inset-0 z-[120] flex items-end sm:items-center justify-center px-0 pt-4 pb-0 sm:px-4 sm:py-6"
        role="dialog"
        aria-modal="true"
        aria-labelledby="meramot-location-modal-title"
    >
        <div
            x-show="locationModalOpen"
            x-transition:enter="transition ease-out duration-200"
            x-transition:enter-start="opacity-0"
            x-transition:enter-end="opacity-100"
            x-transition:leave="transition ease-in duration-150"
            x-transition:leave-start="opacity-100"
            x-transition:leave-end="opacity-0"
            class="absolute inset-0 bg-[#0d1c13]/45 backdrop-blur-sm"
            @click="locationModalOpen = false"
        ></div>

        <div
            x-show="locationModalOpen"
            x-transition:enter="transition ease-out duration-200"
            x-transition:enter-start="opacity-0 scale-[0.98] translate-y-1.5"
            x-transition:enter-end="opacity-100 scale-100 translate-y-0"
            x-transition:leave="transition ease-in duration-150"
            x-transition:leave-start="opacity-100 scale-100 translate-y-0"
            x-transition:leave-end="opacity-0 scale-[0.98] translate-y-1.5"
            class="meramot-sheet relative z-[121] flex max-h-[92dvh] w-full max-w-[56rem] flex-col overflow-hidden rounded-t-[24px] sm:rounded-[24px] border border-[#244229]/15 dark:border-white/15 bg-[#f6fbf4] dark:bg-[#111914] shadow-[0_28px_70px_-16px_rgba(15,32,20,0.32)] pb-safe"
        >
            <!-- Compact Minimalist Header -->
            <div class="flex items-center justify-between gap-4 border-b border-[#244229]/10 dark:border-white/10 px-5 py-3.5">
                <div class="flex items-center gap-3 min-w-0">
                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-[#244229]/10 dark:bg-white/10 text-[var(--accent-dark)]">
                        <i class="fa-solid fa-location-dot text-sm"></i>
                    </span>
                    <div class="min-w-0">
                        <div class="flex items-center gap-2">
                            <h2 id="meramot-location-modal-title" class="text-base sm:text-lg font-semibold tracking-tight text-[var(--foreground)]">Choose your location</h2>
                            <span class="hidden sm:inline-block rounded border border-[#244229]/15 dark:border-white/15 px-2 py-0.5 text-[10px] font-medium uppercase tracking-[0.12em] text-[var(--muted-foreground)]">Delivery location</span>
                        </div>
                        <p class="truncate text-xs text-[var(--muted-foreground)]">
                            Search your area, click or drag the pin, or detect automatically with GPS.
                        </p>
                    </div>
                </div>

                <button
                    type="button"
                    @click="locationModalOpen = false"
                    class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full border border-[#244229]/15 dark:border-white/15 bg-transparent text-[var(--muted-foreground)] transition hover:border-[#244229]/30 hover:bg-[#244229]/5 dark:hover:bg-white/10 hover:text-[var(--foreground)]"
                    aria-label="Close location picker"
                >
                    <i class="fa-solid fa-xmark text-sm"></i>
                </button>
            </div>

            <!-- Modal Body: Map Viewport + Minimalist Controls Column -->
            <div class="grid min-h-0 flex-1 overflow-y-auto lg:overflow-hidden lg:grid-cols-[1fr_320px]">
                <!-- Left Column: Full-Bleed Map Frame with Floating Frosted Search Bar -->
                <div class="meramot-map-shell flex flex-col p-3.5 sm:p-4">
                    <div class="relative flex-1 min-h-[260px] sm:min-h-[340px] lg:min-h-[440px] overflow-hidden rounded-lg border border-[#244229]/15 dark:border-white/15 bg-[#e5efe3] dark:bg-[#0d1410]">
                        <!-- Floating Frosted Address Search Bar -->
                        <form @submit.prevent="searchMapAddress()" class="absolute left-3 right-3 top-3 z-[500]">
                            <div class="relative flex items-center gap-1.5 rounded-xl border border-[#244229]/15 dark:border-white/15 bg-white/95 dark:bg-[#151f18]/95 p-1.5 pl-3 shadow-[0_10px_28px_-8px_rgba(16,34,22,0.22)] backdrop-blur-md">
                                <i class="fa-solid fa-magnifying-glass shrink-0 text-[11px] text-[var(--muted-foreground)]"></i>
                                <input
                                    type="text"
                                    x-model="mapSearchQuery"
                                    @input="onMapQueryInput()"
                                    @focus="if (mapSearchQuery.trim().length > 0 || mapSuggestions.length > 0) onMapQueryInput()"
                                    @keydown.arrow-down.prevent="if (mapSuggestions.length) mapHighlightIdx = (mapHighlightIdx + 1) % mapSuggestions.length"
                                    @keydown.arrow-up.prevent="if (mapSuggestions.length) mapHighlightIdx = (mapHighlightIdx - 1 + mapSuggestions.length) % mapSuggestions.length"
                                    @keydown.escape="mapSuggestionsOpen = false"
                                    @blur="setTimeout(() => { mapSuggestionsOpen = false; }, 180)"
                                    autocomplete="off"
                                    data-map-search-input
                                    placeholder="Search area, sector, plaza, or city (e.g. Uttara, Multiplan)..."
                                    class="meramot-map-search-input w-full border-0 bg-transparent p-0 py-1 text-xs font-medium text-[var(--foreground)] placeholder:text-[var(--muted-foreground)] outline-none focus:ring-0"
                                />
                                <button
                                    type="button"
                                    x-show="mapSearchQuery && mapSearchQuery.trim().length > 0"
                                    x-cloak
                                    @click="mapSearchQuery = ''; mapSuggestions = []; mapSuggestionsOpen = false"
                                    class="flex h-6 w-6 shrink-0 items-center justify-center rounded-md text-[var(--muted-foreground)] transition hover:bg-[#244229]/5 dark:hover:bg-white/10 hover:text-[var(--foreground)]"
                                    aria-label="Clear address search"
                                >
                                    <i class="fa-solid fa-xmark text-[11px]"></i>
                                </button>
                                <button
                                    type="submit"
                                    :disabled="locationLoading"
                                    class="inline-flex h-7 shrink-0 items-center justify-center rounded-lg bg-[var(--accent-dark)] px-3 text-[11px] font-semibold text-[var(--accent-foreground)] transition hover:opacity-90 disabled:opacity-50"
                                >
                                    Find
                                </button>
                            </div>

                            <!-- Suggestions Dropdown -->
                            <div
                                x-show="mapSuggestionsOpen && mapSuggestions.length > 0"
                                x-cloak
                                data-map-search-suggestions
                                class="absolute left-0 right-0 top-full mt-1.5 max-h-56 overflow-y-auto rounded-xl border border-[#244229]/15 dark:border-white/15 bg-[#ffffff] dark:bg-[#151f18] p-1 shadow-[0_18px_40px_-10px_rgba(15,32,20,0.28)] z-[900]"
                            >
                                <template x-for="(item, idx) in mapSuggestions" :key="item.city + '-' + item.area + '-' + idx">
                                    <button
                                        type="button"
                                        @mousedown.prevent="pickMapSuggestion(item)"
                                        :class="mapHighlightIdx === idx ? 'bg-[#eef7eb] dark:bg-white/10 text-[var(--accent-dark)]' : 'hover:bg-[#f6fbf4] dark:hover:bg-white/5 text-[var(--foreground)]'"
                                        class="flex w-full items-center justify-between gap-2 rounded-lg px-2.5 py-2 text-left transition"
                                    >
                                        <div class="min-w-0">
                                            <p class="truncate text-xs font-semibold" x-text="item.area"></p>
                                            <p class="truncate text-[11px] text-[var(--muted-foreground)]" x-text="item.address"></p>
                                        </div>
                                        <span class="shrink-0 rounded border border-[#244229]/15 dark:border-white/15 bg-[#eef7eb]/80 dark:bg-white/5 px-2 py-0.5 text-[10px] font-medium text-[var(--accent-dark)]" x-text="item.city"></span>
                                    </button>
                                </template>
                            </div>
                        </form>

                        <!-- Interactive OpenStreetMap + Leaflet Canvas -->
                        <div id="meramot-leaflet-map" class="h-full w-full z-10"></div>

                        <!-- Bottom-Left Coordinate & Interaction Micro-Pill -->
                        <div class="meramot-map-pin-pill pointer-events-none absolute bottom-3 left-3 z-[400] inline-flex max-w-[calc(100%-6.5rem)] items-center gap-2 rounded-md px-3 py-1.5 text-[11px] font-medium shadow-sm backdrop-blur-md">
                            <span class="h-1.5 w-1.5 shrink-0 rounded-full bg-emerald-600 dark:bg-emerald-400"></span>
                            <span class="truncate">Click map or drag pin</span>
                            <template x-if="draftLocation && typeof draftLocation.lat === 'number' && typeof draftLocation.lng === 'number'">
                                <span class="hidden sm:inline shrink-0 border-l border-[#244229]/15 dark:border-white/15 pl-2 font-mono text-[10px] opacity-75" x-text="draftLocation.lat.toFixed(5) + ', ' + draftLocation.lng.toFixed(5)"></span>
                            </template>
                        </div>
                    </div>
                </div>

                <!-- Right Column: Selected Pin + Minimalist GPS/Confirm/Nearby Trio + Compact Selectors -->
                <div
                    x-data="{ hubTab: 'dhaka' }"
                    data-map-inspector
                    class="flex flex-col gap-3 border-t lg:border-t-0 lg:border-l border-[#244229]/10 dark:border-white/10 bg-[#ffffff]/65 dark:bg-white/[0.02] p-4 sm:p-5 lg:overflow-y-auto"
                >
                    <!-- Selected Pin Summary Card -->
                    <div class="rounded-xl border border-[#244229]/10 dark:border-white/10 bg-[#eef7eb]/65 dark:bg-white/5 px-3.5 py-2.5">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-[10px] font-semibold uppercase tracking-[0.14em] text-[var(--muted-foreground)]">
                                Selected pin
                            </span>
                            <template x-if="draftLocation && (draftLocation.area || draftLocation.city)">
                                <span class="truncate text-[11px] font-semibold text-[var(--accent-dark)]" x-text="[draftLocation.area, draftLocation.city].filter(Boolean).join(', ')"></span>
                            </template>
                        </div>
                        <p class="mt-1 line-clamp-2 text-xs font-medium leading-relaxed text-[var(--foreground)]" x-text="draftLocation?.address || 'No address selected yet. Click on the map to place your pin.'"></p>
                    </div>

                    <!-- Unified Minimalist Action Trio (GPS + Confirm + Find Nearby Shops right together at top) -->
                    <div class="flex flex-col gap-1.5">
                        <button
                            type="button"
                            @click="useGpsLocation()"
                            :disabled="locationLoading || locationSaving"
                            class="inline-flex h-9 w-full items-center justify-between rounded-xl border border-[#244229]/15 dark:border-white/15 bg-[#ffffff] dark:bg-white/5 px-3.5 text-xs font-medium text-[var(--foreground)] shadow-[0_1px_2px_rgba(16,34,22,0.04)] transition-all hover:border-[var(--accent-dark)]/50 hover:bg-[#eef7eb]/70 dark:hover:bg-white/10 disabled:opacity-50"
                        >
                            <span class="inline-flex items-center gap-2">
                                <i class="fa-solid fa-location-crosshairs text-[11px] text-[var(--accent-dark)]" :class="locationLoading ? 'fa-spin' : ''"></i>
                                <span x-text="locationLoading ? 'Detecting...' : 'Use GPS location'">Use GPS location</span>
                            </span>
                            <span class="rounded-md border border-[#244229]/15 dark:border-white/15 px-1.5 py-0.5 text-[9px] font-semibold uppercase tracking-wider text-[var(--muted-foreground)]">GPS</span>
                        </button>
                        <p x-show="gpsAccuracyLabel" x-cloak class="-mt-0.5 px-1 text-[10.5px] font-medium text-[var(--muted-foreground)]">
                            <i class="fa-solid fa-bullseye mr-1 text-[9px] text-[var(--accent-dark)] opacity-80"></i><span x-text="gpsAccuracyLabel"></span>
                        </p>

                        <button
                            type="button"
                            @click="confirmMapLocation()"
                            :disabled="locationSaving || !draftLocation"
                            class="inline-flex h-9 w-full items-center justify-center gap-2 rounded-xl bg-[var(--accent-dark)] px-4 text-xs font-semibold tracking-[0.01em] text-[var(--accent-foreground)] shadow-[0_2px_8px_-2px_rgba(36,66,41,0.32)] transition-all hover:opacity-90 active:scale-[0.99] disabled:opacity-50"
                        >
                            <i class="fa-solid fa-check text-[11px]"></i>
                            <span x-text="locationSaving ? 'Saving...' : 'Confirm location'">Confirm location</span>
                        </button>

                        <template x-if="draftLocation && typeof draftLocation.lat === 'number' && typeof draftLocation.lng === 'number'">
                            <button
                                type="button"
                                @click="confirmMapLocation(); window.MeramotGeolocation.updateUrlWithLocation(draftLocation.lat, draftLocation.lng, 12)"
                                class="inline-flex h-[34px] w-full items-center justify-center gap-1.5 rounded-xl border border-[#244229]/15 dark:border-white/15 bg-transparent px-3.5 text-xs font-medium text-[var(--accent-dark)] transition-all hover:border-[#244229]/30 hover:bg-[#244229]/5 dark:hover:bg-white/10"
                            >
                                <i class="fa-regular fa-compass text-[11px] opacity-85"></i>
                                <span>Find Nearby Shops from Pin</span>
                            </button>
                        </template>
                    </div>

                    <div x-show="locationError" x-cloak class="rounded-xl border border-red-200 dark:border-red-900/50 bg-red-50 dark:bg-red-950/40 px-3 py-2 text-[11px] font-medium text-red-700 dark:text-red-300" x-text="locationError"></div>

                    <!-- Narrowed-Down District & Neighborhood Selector -->
                    <div class="border-t border-[#244229]/10 dark:border-white/10 pt-3 space-y-2">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-[10px] font-semibold uppercase tracking-[0.14em] text-[var(--muted-foreground)]">
                                Browse by area
                            </span>
                            <span class="text-[10px] font-medium text-[var(--accent-dark)]" x-text="mapAreaOptions.length + ' hubs'"></span>
                        </div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                            <div>
                                <label class="block text-[10px] font-medium text-[var(--muted-foreground)] mb-1">District (64)</label>
                                <select
                                    x-model="mapDistrictFilter"
                                    @change="onMapDistrictChange()"
                                    x-effect="$nextTick(() => { $el.value = mapDistrictFilter; })"
                                    data-map-district-select
                                    class="meramot-map-select w-full rounded-lg border px-2.5 py-1.5 text-xs font-medium outline-none focus:border-[var(--accent-dark)]"
                                >
                                    @foreach(array_column(\App\Services\BangladeshLocationResolver::DISTRICTS, 'city') as $distOption)
                                        <option value="{{ $distOption }}">{{ $distOption }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="block text-[10px] font-medium text-[var(--muted-foreground)] mb-1">Area / Hub</label>
                                <select
                                    x-model="mapAreaSelect"
                                    @change="onMapAreaChange()"
                                    x-effect="const _opts = mapAreaOptions; $nextTick(() => { if (_opts.length) $el.value = mapAreaSelect; })"
                                    data-map-area-select
                                    class="meramot-map-select w-full rounded-lg border px-2.5 py-1.5 text-xs font-medium outline-none focus:border-[var(--accent-dark)]"
                                >
                                    <template x-for="place in mapAreaOptions" :key="'map-place-' + place.city + '-' + place.area">
                                        <option :value="place.area" x-text="place.area"></option>
                                    </template>
                                </select>
                            </div>
                        </div>
                    </div>

                    <!-- Compact Tabbed Quick Select Hubs (Dhaka | Cities) -->
                    <div class="border-t border-[#244229]/10 dark:border-white/10 pt-3 space-y-2">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-[10px] font-semibold uppercase tracking-[0.14em] text-[var(--muted-foreground)]">
                                Quick select
                            </span>
                            <div class="inline-flex items-center rounded-lg border border-[#244229]/15 dark:border-white/15 bg-[#eef7eb]/70 dark:bg-white/5 p-0.5 text-[10px] font-semibold">
                                <button
                                    type="button"
                                    @click="hubTab = 'dhaka'"
                                    :class="hubTab === 'dhaka' ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] shadow-sm' : 'text-[var(--muted-foreground)] hover:text-[var(--foreground)]'"
                                    class="rounded-md px-2 py-0.5 transition"
                                >
                                    Dhaka
                                </button>
                                <button
                                    type="button"
                                    @click="hubTab = 'cities'"
                                    :class="hubTab === 'cities' ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] shadow-sm' : 'text-[var(--muted-foreground)] hover:text-[var(--foreground)]'"
                                    class="rounded-md px-2 py-0.5 transition"
                                >
                                    Cities
                                </button>
                            </div>
                        </div>

                        <div x-show="hubTab === 'dhaka'" class="flex flex-wrap gap-1.5">
                            @foreach([
                                ['area' => 'Banani', 'city' => 'Dhaka', 'lat' => 23.7937, 'lng' => 90.4066, 'address' => 'Road 11, Banani, Dhaka 1213'],
                                ['area' => 'Gulshan', 'city' => 'Dhaka', 'lat' => 23.7925, 'lng' => 90.4158, 'address' => 'Gulshan 2 Circle, Gulshan, Dhaka 1212'],
                                ['area' => 'Dhanmondi', 'city' => 'Dhaka', 'lat' => 23.7461, 'lng' => 90.3742, 'address' => 'Satmasjid Road, Dhanmondi, Dhaka 1209'],
                                ['area' => 'Hatirpool', 'city' => 'Dhaka', 'lat' => 23.7422, 'lng' => 90.3918, 'address' => 'Hatirpool Eastern Plaza Rd, Dhaka 1205'],
                                ['area' => 'Mirpur', 'city' => 'Dhaka', 'lat' => 23.8071, 'lng' => 90.3686, 'address' => 'Mirpur 10 Roundabout, Mirpur, Dhaka 1216'],
                                ['area' => 'Uttara', 'city' => 'Dhaka', 'lat' => 23.8759, 'lng' => 90.3795, 'address' => 'Sector 7, Uttara, Dhaka 1230'],
                                ['area' => 'Bashundhara', 'city' => 'Dhaka', 'lat' => 23.8191, 'lng' => 90.4526, 'address' => 'Block C, Bashundhara R/A, Dhaka 1229'],
                            ] as $hub)
                                <button
                                    type="button"
                                    @click="selectQuickHub(@js($hub))"
                                    :class="draftLocation?.area === @js($hub['area']) ? 'border-[var(--accent-dark)] bg-[#244229]/10 dark:bg-white/10 text-[var(--accent-dark)]' : 'border-[#244229]/15 dark:border-white/15 bg-transparent text-[var(--foreground)] hover:border-[var(--accent-dark)]/40 hover:bg-[#eef7eb]/60 dark:hover:bg-white/5'"
                                    class="rounded-md border px-2.5 py-1 text-[11px] font-medium transition"
                                >
                                    {{ $hub['area'] }}
                                </button>
                            @endforeach
                        </div>

                        <div x-show="hubTab === 'cities'" x-cloak class="flex flex-wrap gap-1.5">
                            @foreach([
                                ['area' => 'Agrabad', 'city' => 'Chattogram', 'lat' => 22.3264, 'lng' => 91.8155, 'address' => 'Agrabad Commercial Area, Chattogram 4100'],
                                ['area' => 'Zindabazar', 'city' => 'Sylhet', 'lat' => 24.8949, 'lng' => 91.8687, 'address' => 'Zindabazar Main Road, Sylhet 3100'],
                                ['area' => 'Joydebpur', 'city' => 'Gazipur', 'lat' => 23.9999, 'lng' => 90.4203, 'address' => 'Joydebpur Chowrasta, Gazipur'],
                                ['area' => 'Shaheb Bazar', 'city' => 'Rajshahi', 'lat' => 24.3653, 'lng' => 88.6003, 'address' => 'Shaheb Bazar Zero Point, Rajshahi'],
                                ['area' => 'Shib Bari', 'city' => 'Khulna', 'lat' => 22.8206, 'lng' => 89.5535, 'address' => 'Shib Bari More, Khulna'],
                                ['area' => 'Satmatha', 'city' => 'Bogura', 'lat' => 24.8481, 'lng' => 89.3730, 'address' => 'Satmatha Zero Point, Bogura'],
                                ['area' => 'Ganginarpar', 'city' => 'Mymensingh', 'lat' => 24.7564, 'lng' => 90.4065, 'address' => 'Ganginarpar, Mymensingh'],
                            ] as $cityHub)
                                <button
                                    type="button"
                                    @click="selectQuickHub(@js($cityHub))"
                                    :class="draftLocation?.city === @js($cityHub['city']) ? 'border-[var(--accent-dark)] bg-[#244229]/10 dark:bg-white/10 text-[var(--accent-dark)]' : 'border-[#244229]/15 dark:border-white/15 bg-transparent text-[var(--foreground)] hover:border-[var(--accent-dark)]/40 hover:bg-[#eef7eb]/60 dark:hover:bg-white/5'"
                                    class="rounded-md border px-2.5 py-1 text-[11px] font-medium transition"
                                >
                                    {{ $cityHub['city'] }}
                                </button>
                            @endforeach
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- ── Logout Confirmation Modal (Exact match to Navbar.tsx) ── -->
    <div x-show="showLogoutConfirm" x-cloak class="fixed inset-0 z-[110] flex items-center justify-center p-4">
        <div class="absolute inset-0 bg-black/35 backdrop-blur-sm" @click="showLogoutConfirm = false"></div>
        <div class="relative z-[111] w-[90%] max-w-md rounded-[22px] border border-[var(--tile-border-idle)] dark:border-[var(--border)] bg-[var(--card)] p-6 shadow-2xl text-center">
            <h2 class="text-xl font-bold text-[var(--accent-dark)]">
                Are you sure?
            </h2>
            <p class="mt-2.5 text-sm text-[var(--muted-foreground)]">
                You will be logged out of your Meramot account.
            </p>
            <div class="mt-6 flex items-center justify-center gap-3">
                <button
                    type="button"
                    @click="showLogoutConfirm = false"
                    class="meramot-btn-secondary px-5 py-2 text-sm"
                >
                    No
                </button>
                <form action="/logout" method="POST" class="inline">
                    @csrf
                    <button
                        type="submit"
                        class="meramot-btn-primary px-5 py-2 text-sm"
                    >
                        Yes
                    </button>
                </form>
            </div>
        </div>
    </div>

    <!-- ── Mobile Notifications Pop-Up Tile ── -->
    <div
        x-show="notifModalOpen"
        x-cloak
        @keydown.escape.window="if (notifModalOpen) notifModalOpen = false"
        class="fixed inset-0 z-[110] flex items-center justify-center p-4"
        role="dialog"
        aria-modal="true"
        aria-labelledby="meramot-notif-modal-title"
    >
        <div
            x-show="notifModalOpen"
            x-transition:enter="transition ease-out duration-200"
            x-transition:enter-start="opacity-0"
            x-transition:enter-end="opacity-100"
            x-transition:leave="transition ease-in duration-150"
            x-transition:leave-start="opacity-100"
            x-transition:leave-end="opacity-0"
            class="absolute inset-0 bg-[#0b1f14]/50 backdrop-blur-sm"
            @click="notifModalOpen = false"
        ></div>

        <div
            x-show="notifModalOpen"
            x-data="meramotNotificationPanel('modal')"
            x-transition:enter="transition ease-out duration-200"
            x-transition:enter-start="opacity-0 scale-95 translate-y-2"
            x-transition:enter-end="opacity-100 scale-100 translate-y-0"
            x-transition:leave="transition ease-in duration-150"
            x-transition:leave-start="opacity-100 scale-100 translate-y-0"
            x-transition:leave-end="opacity-0 scale-95 translate-y-2"
            class="relative z-[111] w-full max-w-md overflow-hidden rounded-[22px] border border-[var(--tile-border-idle)] dark:border-[var(--border)] bg-[var(--card)] shadow-2xl text-xs"
        >
            @include('partials.notification-panel', ['mode' => 'modal'])
        </div>
    </div>

    <!-- ── Classy Polished Delete Confirmation Pop-Up Tile ── -->
    <div
        x-show="deleteConfirmOpen"
        x-cloak
        @keydown.escape.window="if (deleteConfirmOpen) cancelDeleteConfirm()"
        @meramot-confirm-delete.window="openDeleteConfirm($event.detail.form)"
        class="fixed inset-0 z-[110] flex items-center justify-center p-4"
        role="dialog"
        aria-modal="true"
        aria-labelledby="meramot-delete-modal-title"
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
            class="relative z-[111] w-full max-w-md overflow-hidden rounded-[22px] border border-[var(--tile-border-idle)] dark:border-[var(--border)] bg-[var(--card)] shadow-[0_24px_64px_rgba(11,31,20,0.28)]"
        >
            <div class="h-1.5 w-full bg-gradient-to-r from-rose-500 via-rose-600 to-amber-500"></div>

            <div class="p-6 sm:p-7 text-center">
                <div class="mx-auto mb-4 flex h-14 w-14 items-center justify-center rounded-2xl border border-rose-200 dark:border-rose-800/60 bg-rose-50 dark:bg-rose-950/40 text-rose-600 dark:text-rose-400 shadow-inner">
                    <i class="fa-solid fa-trash-can text-xl"></i>
                </div>

                <h2 id="meramot-delete-modal-title" class="text-lg sm:text-xl font-bold tracking-tight text-[var(--foreground)]" x-text="deleteConfirmTitle"></h2>

                <template x-if="deleteConfirmItem">
                    <div class="mt-3 inline-flex max-w-full items-center gap-2 rounded-full border border-[var(--border)] bg-[var(--background)] px-3 py-1 text-xs font-semibold text-[var(--foreground)] shadow-sm">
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
                        class="meramot-btn-secondary w-full py-2.5 text-sm"
                    >
                        Cancel
                    </button>
                    <button
                        type="button"
                        @click="proceedDeleteConfirm()"
                        :disabled="deleteConfirmSubmitting"
                        class="inline-flex w-full items-center justify-center gap-2 rounded-full bg-rose-600 px-4 py-2.5 text-sm font-semibold text-white shadow-md shadow-rose-600/20 transition hover:bg-rose-700 disabled:opacity-60"
                    >
                        <i class="fa-solid" :class="deleteConfirmSubmitting ? 'fa-spinner fa-spin' : 'fa-trash-can'"></i>
                        <span x-text="deleteConfirmSubmitting ? 'Deleting...' : deleteConfirmCta"></span>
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

    <!-- Banned Customer Read-Only Account Restriction Banner -->
    @if($isBannedCustomer)
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 mt-4 w-full">
            <div class="p-4 text-xs font-semibold text-rose-950 rounded-lg bg-rose-50 border border-rose-300 flex flex-col sm:flex-row sm:items-center justify-between gap-3 shadow-sm">
                <div class="space-y-0.5">
                    <div class="font-semibold flex items-center gap-2 text-rose-900">
                        <i class="fa-solid fa-ban text-rose-600"></i>
                        <span>Account Restricted from New Orders &amp; Requests</span>
                    </div>
                    <p class="text-[11px] text-rose-800 leading-relaxed">
                        Reason: {{ $navAuthUser->ban_reason ?: 'Community guidelines violation in a submitted review' }}.
                        You can still view and track your <strong>ongoing and past orders</strong>, while new service bookings, cart orders, repair requests, and review submissions remain disabled.
                    </p>
                </div>
                <a href="/requests" class="shrink-0 inline-flex items-center gap-1.5 rounded-md bg-rose-700 px-4 py-2 text-[11px] font-bold text-white hover:bg-rose-800 transition">
                    <i class="fa-solid fa-list-check"></i>
                    <span>View Ongoing &amp; Past Orders</span>
                </a>
            </div>
        </div>
    @endif

    <!-- Flash Alert System -->
    @if(session('success'))
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 mt-4 w-full">
            <div class="p-3.5 text-xs font-semibold text-[var(--foreground)] rounded-lg bg-[var(--mint-200)] border border-[var(--border)] flex items-center justify-between shadow-sm">
                <span><i class="fa-solid fa-circle-check mr-2 text-emerald-700"></i> {{ session('success') }}</span>
            </div>
        </div>
    @endif
    @if(session('warning'))
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 mt-4 w-full">
            <div class="p-3.5 text-xs font-semibold text-amber-950 rounded-lg bg-amber-100 border border-amber-300 flex items-center justify-between shadow-sm">
                <span><i class="fa-solid fa-triangle-exclamation mr-2 text-amber-700"></i> {{ session('warning') }}</span>
            </div>
        </div>
    @endif
    @if(session('error'))
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 mt-4 w-full">
            <div class="p-3.5 text-xs font-semibold text-rose-900 rounded-lg bg-rose-100 border border-rose-300 flex items-center justify-between shadow-sm">
                <span><i class="fa-solid fa-circle-exclamation mr-2 text-rose-700"></i> {{ session('error') }}</span>
            </div>
        </div>
    @endif

    <!-- Main Dynamic Content Slot -->
    <main id="meramot-main-content"
          data-recent-searches='@json($recentlyViewed ?? \App\Services\RecentSearchService::getRecent(request()))'
          class="relative flex-grow w-full min-w-0">
        @yield('content')
    </main>

    <!-- Meramot Marketplace Footer -->
    <footer class="mt-10 sm:mt-14 border-t border-[var(--border)] bg-[var(--mint-100)] pt-8 sm:py-10 {{ $hideMobileBottomNav ? 'pb-8' : 'pb-[calc(4.75rem+env(safe-area-inset-bottom))]' }} md:pb-10 text-xs text-[var(--muted-foreground)]">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-12 gap-x-6 gap-y-7 mb-8">
                <div class="col-span-2 sm:col-span-3 lg:col-span-4 pb-5 border-b border-[var(--border)]/60 lg:border-b-0 lg:pb-0 lg:pr-6">
                    <img src="/images/meramot.svg" alt="Meramot" loading="lazy" decoding="async" class="h-9 sm:h-10 w-auto mb-2.5">
                    <p class="leading-relaxed max-w-md text-[var(--muted-foreground)]" data-i18n="footer_tagline">
                        Bangladesh's premier digital electronics repair marketplace connecting device owners with vetted local workshops and tracked doorstep couriers.
                    </p>
                </div>
                <div class="col-span-1 lg:col-span-2">
                    <h5 class="font-bold text-[var(--foreground)] mb-2.5 uppercase tracking-wider text-[11px]" data-i18n="popular_services">Popular Services</h5>
                    <ul class="space-y-1.5">
                        <li><a href="/shops?q=screen" class="hover:text-[var(--foreground)] hover:underline transition" data-i18n="srv_screen">Screen Replacement</a></li>
                        <li><a href="/shops?q=battery" class="hover:text-[var(--foreground)] hover:underline transition" data-i18n="srv_battery">Battery Replacement</a></li>
                        <li><a href="/shops?q=motherboard" class="hover:text-[var(--foreground)] hover:underline transition" data-i18n="srv_logic_board">Logic Board Diagnostics</a></li>
                        <li><a href="/shops?q=keyboard" class="hover:text-[var(--foreground)] hover:underline transition" data-i18n="srv_keyboard_port">Keyboard &amp; Port Repair</a></li>
                    </ul>
                </div>
                <div class="col-span-1 lg:col-span-3">
                    <h5 class="font-bold text-[var(--foreground)] mb-2.5 uppercase tracking-wider text-[11px]" data-i18n="service_hubs">Service Hubs</h5>
                    <ul class="space-y-1.5">
                        <li><a href="/shops?area=Banani" class="hover:text-[var(--foreground)] hover:underline transition">Banani DOHS &amp; Road 11</a></li>
                        <li><a href="/shops?area=Gulshan" class="hover:text-[var(--foreground)] hover:underline transition">Gulshan 1 &amp; 2 Circle</a></li>
                        <li><a href="/shops?area=Dhanmondi" class="hover:text-[var(--foreground)] hover:underline transition">Dhanmondi &amp; Panthapath</a></li>
                        <li><a href="/shops?area=Uttara" class="hover:text-[var(--foreground)] hover:underline transition">Uttara Sector 3 &amp; 7</a></li>
                    </ul>
                </div>
                <div class="col-span-2 sm:col-span-1 lg:col-span-3">
                    @if($isDevMode)
                        <h5 class="font-bold text-[var(--foreground)] mb-2.5 uppercase tracking-wider text-[11px]">Academic Course Work</h5>
                        <p class="mb-1.5">CSE 470: Software Engineering (Section 06)</p>
                        <p>Faculty: <strong>Nazmul Islam [NZU]</strong></p>
                        <p class="mt-2 text-[10px] text-emerald-800 font-bold">Strict MVC Architecture • Laravel 10 • FastAPI Microservice • PostgreSQL</p>
                    @else
                        <h5 class="font-bold text-[var(--foreground)] mb-2.5 uppercase tracking-wider text-[11px]" data-i18n="customer_partner_hub">Customer &amp; Partner Hub</h5>
                        <ul class="grid grid-cols-2 sm:grid-cols-1 gap-x-4 gap-y-1.5">
                            @if(!$isAdminAuth && !$isVendorAuth && !$isRiderAuth && !$isBannedCustomer)
                                <li><a href="/requests/create" class="hover:text-[var(--foreground)] hover:underline transition" data-i18n="post_repair_request">Post Repair Request</a></li>
                            @endif
                            <li><a href="/ai-consultant/chat" class="hover:text-[var(--foreground)] hover:underline transition" data-i18n="ai_fault_diagnostics">AI Fault Diagnostics</a></li>
                            <li><a href="/packages/catalog" class="hover:text-[var(--foreground)] hover:underline transition" data-i18n="fixed_price_packages">Fixed-Price Packages</a></li>
                            <li><a href="{{ route('about') }}" class="hover:text-[var(--foreground)] hover:underline transition">About Us</a></li>
                            @if($isVendorAuth)
                                <li><a href="{{ $vendorWorkspaceUrl }}" class="font-semibold text-[var(--accent-dark)] hover:underline">{{ $vendorWorkspaceLabel }}</a></li>
                            @elseif($isRiderAuth)
                                <li><a href="/delivery" class="font-semibold text-[var(--accent-dark)] hover:underline">Rider Dashboard</a></li>
                            @elseif($isAdminAuth)
                                <li><a href="/admin" class="font-semibold text-[var(--accent-dark)] hover:underline">Admin Console</a></li>
                            @else
                                <li><a href="/vendor/apply" class="hover:text-[var(--foreground)] hover:underline transition" data-i18n="register_partner_shop">Register as Partner Shop</a></li>
                                <li><a href="{{ $isCustomerAuth ? '/delivery-agent/register' : '/delivery/login' }}" class="hover:text-[var(--foreground)] hover:underline transition">{{ $isCustomerAuth ? 'Become a Delivery Partner' : 'Delivery Partner Portal' }}</a></li>
                            @endif
                        </ul>
                    @endif
                </div>
            </div>
            <div class="border-t border-[var(--border)] pt-5 flex flex-col sm:flex-row items-center justify-between gap-3 text-[11px] text-center sm:text-left">
                <p>&copy; 2026 Meramot (মেরামত) Digital Marketplace. All rights reserved.</p>
                <div class="flex flex-wrap items-center justify-center sm:justify-end gap-x-4 gap-y-2">
                    <a href="/shops" class="hover:text-[var(--foreground)] hover:underline transition" data-i18n="explore_all_shops">Explore All Shops</a>
                    <a href="/spare-parts" class="hover:text-[var(--foreground)] hover:underline transition" data-i18n="spare_parts_market">Spare Parts Marketplace</a>
                    <a href="/packages/catalog" class="hover:text-[var(--foreground)] hover:underline transition" data-i18n="service_packages">Service Packages</a>
                    @if(!$isAdminAuth && !$isVendorAuth && !$isRiderAuth && !$isBannedCustomer)
                        <a href="/requests/create" class="hover:text-[var(--foreground)] hover:underline transition" data-i18n="request_repair_short">Request Repair</a>
                    @endif
                    <a href="/ai-consultant/chat" class="hover:text-[var(--foreground)] hover:underline transition" data-i18n="ai_diagnostics">AI Diagnostics</a>
                    <a href="{{ route('about') }}" class="hover:text-[var(--foreground)] hover:underline transition">About Us</a>
                    <a href="/support" class="hover:text-[var(--foreground)] hover:underline transition" data-i18n="support_disputes">Support &amp; Disputes</a>
                    <a href="/terms" class="hover:text-[var(--foreground)] hover:underline transition">Terms</a>
                    <a href="/privacy" class="hover:text-[var(--foreground)] hover:underline transition">Privacy</a>
                    @if($canSeeDevControls)
                        <a href="{{ request()->fullUrlWithQuery(['dev' => $isDevMode ? '0' : '1']) }}" class="text-[10px] text-[var(--muted-foreground)] opacity-40 hover:opacity-100 transition" title="Toggle developer presentation mode (Ctrl+Shift+D)">
                            <i class="fa-solid fa-code"></i> {{ $isDevMode ? 'Dev Mode (ON)' : 'Dev' }}
                        </a>
                    @endif
                </div>
            </div>
        </div>
    </footer>

    <!-- Slide-Over Mini-Cart Drawer -->
    @if(!$isAdminAuth && !$isRiderAuth && !$isBannedCustomer)
        @php
            $miniCartItems = session('cart', []);
            $miniCartSubtotal = array_reduce($miniCartItems, fn ($s, $it) => $s + ((float) ($it['price'] ?? 0) * (int) ($it['quantity'] ?? 1)), 0.0);
        @endphp
        <div x-show="miniCartOpen" x-cloak class="fixed inset-0 z-[120]" @keydown.escape.window="miniCartOpen = false">
            <div class="fixed inset-0 bg-black/45 backdrop-blur-sm" @click="miniCartOpen = false"></div>
            <aside class="meramot-sheet fixed right-0 top-0 z-[121] flex h-full w-full max-w-md flex-col border-l border-[var(--border)] bg-[var(--background)] shadow-2xl">
                <div class="flex items-center justify-between border-b border-[var(--border)] bg-[var(--card)] px-5 py-4">
                    <div class="flex items-center gap-2.5">
                        <span class="flex h-9 w-9 items-center justify-center rounded-lg bg-[var(--accent-dark)] text-[var(--accent-foreground)]">
                            <i class="fa-solid fa-bag-shopping text-sm"></i>
                        </span>
                        <div>
                            <h3 class="text-sm font-bold text-[var(--foreground)]" data-i18n="service_cart">Service Cart</h3>
                            <p class="text-[11px] text-[var(--muted-foreground)]">{{ count($miniCartItems) }} {{ count($miniCartItems) === 1 ? 'item' : 'items' }} in cart</p>
                        </div>
                    </div>
                    <button type="button" @click="miniCartOpen = false" class="meramot-btn-secondary px-3.5 py-1.5" data-i18n="close_btn">
                        Close
                    </button>
                </div>

                <div class="flex-1 overflow-y-auto p-4 space-y-2.5">
                    @forelse($miniCartItems as $mKey => $mItem)
                        <div class="meramot-console-tile p-3 flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <span class="rounded-full bg-[var(--mint-100)] border border-[var(--border)] px-2.5 py-0.5 text-[10px] font-semibold text-[var(--accent-dark)]">
                                    {{ $mItem['category'] ?? 'Repair Service' }}
                                </span>
                                <p class="mt-1 text-xs font-semibold text-[var(--foreground)] break-words">{{ $mItem['title'] ?? 'Service' }}</p>
                                <p class="mt-0.5 text-xs font-semibold text-[var(--accent-dark)] tabular-nums">
                                    ৳{{ number_format((float) ($mItem['price'] ?? 0)) }} &times; {{ (int) ($mItem['quantity'] ?? 1) }}
                                </p>
                            </div>
                            <span class="font-bold text-xs text-[var(--foreground)] shrink-0 tabular-nums">
                                ৳{{ number_format((float) ($mItem['price'] ?? 0) * (int) ($mItem['quantity'] ?? 1)) }}
                            </span>
                        </div>
                    @empty
                        <div class="rounded-[22px] border border-dashed border-[var(--border)] bg-[var(--card)] p-8 text-center">
                            <p class="text-xs font-medium text-[var(--muted-foreground)]" data-i18n="cart_currently_empty">Your cart is currently empty.</p>
                        </div>
                    @endforelse
                </div>

                <div class="border-t border-[var(--border)] bg-[var(--card)] p-4 pb-[calc(1rem+env(safe-area-inset-bottom))] space-y-2.5">
                    <div class="flex items-center justify-between text-xs">
                        <span class="font-medium text-[var(--muted-foreground)]" data-i18n="order_subtotal">Order Subtotal</span>
                        <span class="text-base font-bold text-[var(--accent-dark)] tabular-nums">৳{{ number_format($miniCartSubtotal) }}</span>
                    </div>
                    <p class="text-[11px] text-[var(--muted-foreground)]" data-i18n="mini_cart_promo_note">Promo codes and delivery options can be applied in your cart.</p>
                    <div class="grid grid-cols-2 gap-2">
                        <a href="{{ $isVendorAuth ? '/spare-parts' : '/packages/catalog' }}" class="meramot-btn-secondary w-full text-center">
                            {{ $isVendorAuth ? '+ Add Spare Parts' : '+ Add Services' }}
                        </a>
                        <a href="/cart" class="meramot-btn-primary w-full text-center" data-i18n="open_cart_checkout">
                            Open Cart &amp; Checkout &rarr;
                        </a>
                    </div>
                </div>
            </aside>
        </div>
    @endif

    @if(!$hideMobileBottomNav)
        @php
            $curPath = '/' . ltrim(request()->path(), '/');
            if ($isAdminAuth) {
                $mobileBottomTabs = [
                    ['label' => 'Hub', 'icon' => 'fa-gauge-high', 'href' => '/admin', 'active' => $curPath === '/admin'],
                    ['label' => 'Vendors', 'icon' => 'fa-store', 'href' => '/admin/vendors/pending', 'active' => str_starts_with($curPath, '/admin/vendors')],
                    ['label' => 'Ledger', 'icon' => 'fa-scale-balanced', 'href' => '/admin/financial-overview', 'active' => str_starts_with($curPath, '/admin/financial-overview')],
                    ['label' => 'Payouts', 'icon' => 'fa-money-bill-transfer', 'href' => '/admin/payouts/manage', 'active' => str_starts_with($curPath, '/admin/payouts')],
                    ['label' => 'Menu', 'icon' => 'fa-bars', 'href' => null, 'active' => false, 'action' => 'mobileMenuOpen = true'],
                ];
            } elseif ($isVendorAuth) {
                $mobileBottomTabs = [
                    ['label' => 'Dashboard', 'icon' => 'fa-store', 'href' => $vendorWorkspaceUrl, 'active' => request()->is('vendor/dashboard*') || request()->is('vendor/setup-shop*') || request()->is('vendor/status*')],
                    ['label' => 'Bids', 'icon' => 'fa-gavel', 'href' => '/vendor/bidding-board', 'active' => request()->is('vendor/bidding-board*')],
                    ['label' => 'Parts', 'icon' => 'fa-microchip', 'href' => '/vendor/dashboard?tab=spare_parts', 'active' => request()->query('tab') === 'spare_parts'],
                    ['label' => 'Alerts', 'icon' => 'fa-bell', 'href' => '/vendor/alert-settings', 'active' => request()->is('vendor/alert-settings*')],
                    ['label' => 'Menu', 'icon' => 'fa-bars', 'href' => null, 'active' => false, 'action' => 'mobileMenuOpen = true'],
                ];
            } elseif ($isRiderAuth) {
                $mobileBottomTabs = [
                    ['label' => 'Home', 'icon' => 'fa-house', 'href' => '/delivery', 'active' => $curPath === '/delivery'],
                    ['label' => 'Queue', 'icon' => 'fa-boxes-packing', 'href' => '/delivery/jobs-queue', 'active' => str_starts_with($curPath, '/delivery/jobs-queue')],
                    ['label' => 'Map', 'icon' => 'fa-map-location-dot', 'href' => '/delivery/map', 'active' => str_starts_with($curPath, '/delivery/map')],
                    ['label' => 'Earnings', 'icon' => 'fa-wallet', 'href' => '/delivery/earnings', 'active' => str_starts_with($curPath, '/delivery/earnings')],
                    ['label' => 'Profile', 'icon' => 'fa-user', 'href' => '/delivery/profile', 'active' => str_starts_with($curPath, '/delivery/profile')],
                ];
            } else {
                $mobileBottomTabs = [
                    ['label' => 'Home', 'icon' => 'fa-house', 'href' => '/', 'active' => request()->is('/')],
                    ['label' => 'Shops', 'icon' => 'fa-store', 'href' => '/shops', 'active' => request()->is('shops*')],
                    ['label' => 'Parts', 'icon' => 'fa-microchip', 'href' => '/spare-parts', 'active' => request()->is('spare-parts*')],
                    ['label' => auth()->check() ? 'Requests' : 'Mistri AI', 'icon' => auth()->check() ? 'fa-list-check' : 'fa-robot', 'href' => auth()->check() ? '/requests' : '/ai-consultant/chat', 'active' => auth()->check() ? (request()->is('requests*') || request()->is('orders*')) : false],
                    ['label' => auth()->check() ? 'Account' : 'Sign In', 'icon' => 'fa-user', 'href' => auth()->check() ? '/profile' : '/login', 'active' => auth()->check() ? request()->is('profile*') : false],
                ];
            }
        @endphp
        <nav id="meramot-mobile-bottom-nav"
             aria-label="Mobile quick navigation"
             class="fixed bottom-0 inset-x-0 z-[95] md:hidden border-t border-[var(--border)] bg-[var(--card)]/85 backdrop-blur-xl shadow-[0_-6px_24px_-8px_rgba(15,32,20,0.22)] meramot-bottom-nav">
            <div class="grid grid-cols-5 items-stretch">
                @foreach($mobileBottomTabs as $mTab)
                    @if(!empty($mTab['href']))
                        <a href="{{ $mTab['href'] }}"
                           data-bottom-tab="true"
                           class="relative flex min-h-[54px] flex-col items-center justify-center gap-0.5 px-1 py-1.5 text-[10px] leading-tight transition {{ $mTab['active'] ? 'font-bold text-[var(--accent-dark)]' : 'font-medium text-[var(--muted-foreground)] hover:text-[var(--foreground)]' }}">
                            <span data-bottom-tab-bar class="{{ $mTab['active'] ? '' : 'hidden ' }}absolute top-0 left-1/2 -translate-x-1/2 h-[3px] w-9 rounded-full bg-[var(--accent-dark)] shadow-[0_0_10px_var(--console-glow)] dark:shadow-[0_0_12px_rgba(57,255,122,0.75)]"></span>
                            <i class="fa-solid {{ $mTab['icon'] }} text-[15px]"></i>
                            <span class="truncate max-w-full">{{ $mTab['label'] }}</span>
                        </a>
                    @else
                        <button type="button"
                                @click="{{ $mTab['action'] }}"
                                class="relative flex min-h-[54px] flex-col items-center justify-center gap-0.5 px-1 py-1.5 text-[10px] font-medium leading-tight text-[var(--muted-foreground)] hover:text-[var(--foreground)] transition">
                            <i class="fa-solid {{ $mTab['icon'] }} text-[15px]"></i>
                            <span class="truncate max-w-full">{{ $mTab['label'] }}</span>
                        </button>
                    @endif
                @endforeach
            </div>
        </nav>
        <script>
            (function () {
                function syncBottomNavActive() {
                    const nav = document.getElementById('meramot-mobile-bottom-nav');
                    if (!nav) return;
                    const curPath = window.location.pathname || '/';
                    const curSearch = window.location.search || '';
                    const tabs = Array.from(nav.querySelectorAll('a[data-bottom-tab="true"]'));
                    let matchedTab = null;

                    tabs.forEach((a) => {
                        const u = new URL(a.getAttribute('href') || '/', window.location.origin);
                        const p = u.pathname;
                        let isMatch = false;
                        if (u.search && curPath === p && curSearch.includes(u.search.replace(/^\?/, ''))) {
                            isMatch = true;
                        } else if (!u.search) {
                            if (p === '/') {
                                isMatch = curPath === '/';
                            } else if (curPath === p || curPath.startsWith(p + '/')) {
                                isMatch = true;
                            }
                        }
                        if (isMatch && (!matchedTab || p.length > new URL(matchedTab.getAttribute('href'), window.location.origin).pathname.length)) {
                            matchedTab = a;
                        }
                    });

                    tabs.forEach((a) => {
                        const active = a === matchedTab;
                        a.classList.toggle('font-bold', active);
                        a.classList.toggle('text-[var(--accent-dark)]', active);
                        a.classList.toggle('font-medium', !active);
                        a.classList.toggle('text-[var(--muted-foreground)]', !active);
                        const bar = a.querySelector('[data-bottom-tab-bar]');
                        if (bar) bar.classList.toggle('hidden', !active);
                    });
                }

                window.addEventListener('meramot-softnav-complete', syncBottomNavActive);
                window.addEventListener('popstate', syncBottomNavActive);
            })();
        </script>
    @endif

    <script>
        @if($canSeeDevControls)
        document.addEventListener('keydown', function(e) {
            if (e.ctrlKey && e.shiftKey && (e.key === 'D' || e.key === 'd')) {
                e.preventDefault();
                const targetUrl = new URL(window.location.href);
                targetUrl.searchParams.set('dev', '{{ $isDevMode ? "0" : "1" }}');
                window.location.href = targetUrl.toString();
            } else if ((e.ctrlKey || e.metaKey) && e.shiftKey && (e.key === 'O' || e.key === 'o')) {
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
        @endif

        // Automatic client-side image compression for multipart uploads (> 800 KB -> crisp <= 1600px JPEG)
        (function () {
            const MAX_DIMENSION = 1600;
            const JPEG_QUALITY = 0.84;
            const COMPRESS_THRESHOLD_BYTES = 800 * 1024;
            const IMAGE_MIME_RE = /^image\/(jpeg|jpg|pjpeg|png|webp|bmp)$/i;

            function shouldCompress(file) {
                return file && !file._meramotOptimized && IMAGE_MIME_RE.test(file.type) && file.size > COMPRESS_THRESHOLD_BYTES;
            }

            function compressImageFile(file) {
                return new Promise(function (resolve) {
                    const objectUrl = URL.createObjectURL(file);
                    const img = new Image();
                    img.onload = function () {
                        URL.revokeObjectURL(objectUrl);
                        let targetW = img.naturalWidth || img.width;
                        let targetH = img.naturalHeight || img.height;
                        if (!targetW || !targetH) {
                            file._meramotOptimized = true;
                            return resolve(file);
                        }
                        if (targetW > MAX_DIMENSION || targetH > MAX_DIMENSION) {
                            const ratio = Math.min(MAX_DIMENSION / targetW, MAX_DIMENSION / targetH);
                            targetW = Math.max(1, Math.round(targetW * ratio));
                            targetH = Math.max(1, Math.round(targetH * ratio));
                        }
                        const canvas = document.createElement('canvas');
                        canvas.width = targetW;
                        canvas.height = targetH;
                        const ctx = canvas.getContext('2d');
                        if (!ctx) {
                            file._meramotOptimized = true;
                            return resolve(file);
                        }
                        ctx.fillStyle = '#ffffff';
                        ctx.fillRect(0, 0, targetW, targetH);
                        ctx.drawImage(img, 0, 0, targetW, targetH);
                        canvas.toBlob(function (blob) {
                            if (!blob || blob.size >= file.size) {
                                file._meramotOptimized = true;
                                return resolve(file);
                            }
                            const baseName = file.name.replace(/\.[^.]+$/, '') || 'photo';
                            const optimized = new File([blob], baseName + '.jpg', {
                                type: 'image/jpeg',
                                lastModified: Date.now()
                            });
                            optimized._meramotOptimized = true;
                            resolve(optimized);
                        }, 'image/jpeg', JPEG_QUALITY);
                    };
                    img.onerror = function () {
                        URL.revokeObjectURL(objectUrl);
                        file._meramotOptimized = true;
                        resolve(file);
                    };
                    img.src = objectUrl;
                });
            }

            async function optimizeInputFiles(input) {
                if (!input || !input.files || !input.files.length || typeof DataTransfer === 'undefined') {
                    return;
                }
                const files = Array.from(input.files);
                if (!files.some(shouldCompress)) {
                    return;
                }
                const dt = new DataTransfer();
                for (const f of files) {
                    const nextFile = shouldCompress(f) ? await compressImageFile(f) : f;
                    dt.items.add(nextFile);
                }
                input.files = dt.files;
            }

            document.addEventListener('change', function (e) {
                if (e.target && e.target.matches && e.target.matches('input[type="file"]')) {
                    optimizeInputFiles(e.target);
                }
            });

            document.addEventListener('submit', function (e) {
                const form = e.target;
                if (!form || form._meramotSubmitting || String(form.enctype || '').toLowerCase() !== 'multipart/form-data') {
                    return;
                }
                const fileInputs = Array.from(form.querySelectorAll('input[type="file"]'));
                const needsOptimization = fileInputs.some(function (inp) {
                    return inp.files && Array.from(inp.files).some(shouldCompress);
                });
                if (!needsOptimization) {
                    return;
                }
                e.preventDefault();
                const submitBtn = e.submitter || form.querySelector('button[type="submit"], input[type="submit"]');
                const originalHtml = submitBtn && submitBtn.tagName === 'BUTTON' ? submitBtn.innerHTML : null;
                if (submitBtn) {
                    submitBtn.disabled = true;
                    if (originalHtml !== null) {
                        submitBtn.innerHTML = '<i class="fa-solid fa-circle-notch fa-spin mr-1.5"></i> Optimizing & Uploading...';
                    }
                }
                Promise.all(fileInputs.map(optimizeInputFiles)).finally(function () {
                    form._meramotSubmitting = true;
                    if (submitBtn) {
                        submitBtn.disabled = false;
                    }
                    if (typeof form.requestSubmit === 'function') {
                        form.requestSubmit(submitBtn || undefined);
                    } else {
                        HTMLFormElement.prototype.submit.call(form);
                    }
                });
            });
            document.addEventListener('wheel', function (e) {
                const active = document.activeElement;
                if (
                    active &&
                    active.tagName === 'INPUT' &&
                    active.type === 'number' &&
                    (e.target === active || active.contains(e.target))
                ) {
                    active.blur();
                }
            }, { capture: true, passive: true });
        })();

        // Strict Input Sanitizer & Phone-Paste Isolation Guard
        (function () {
            if (window.MeramotInputGuard) return;

            const INVISIBLE_RE = /[\u200B-\u200F\u202A-\u202E\u2066-\u2069\uFEFF]/g;
            const BN_MAP = { '০': '0', '১': '1', '২': '2', '৩': '3', '৪': '4', '৫': '5', '৬': '6', '৭': '7', '৮': '8', '৯': '9' };
            const PURE_PHONE_FRAGMENT_RE = /^\s*(?:\+?880?1?|01\d{2,}|\+?\d{4,})[\d\s\-()]*$/;

            let lastPhonePasteTs = 0;

            function cleanUnicodeDigits(str) {
                return String(str || '')
                    .replace(INVISIBLE_RE, '')
                    .replace(/[০-৯]/g, (d) => BN_MAP[d] || d);
            }

            function syncInputValue(el, nextValue) {
                if (!el || el.value === nextValue) return;
                el._meramotSanitizing = true;
                el.value = nextValue;
                el.dispatchEvent(new Event('input', { bubbles: true }));
                el._meramotSanitizing = false;
            }

            function isPhoneInput(el) {
                if (!el || el.tagName !== 'INPUT') return false;
                const name = (el.getAttribute('name') || '').toLowerCase();
                return el.type === 'tel' || name === 'phone' || name === 'contact_phone' || name === 'owner_phone';
            }

            function isStrictDigitsInput(el) {
                if (!el || el.tagName !== 'INPUT') return false;
                const name = (el.getAttribute('name') || '').toLowerCase();
                return el.hasAttribute('data-digits-only') || name === 'nid_number' || name === 'otp' || name === 'year';
            }

            function isStrictNumberInput(el) {
                return Boolean(el && el.tagName === 'INPUT' && (el.type === 'number' || el.hasAttribute('data-strict-numeric')));
            }

            function isIntegerOnlyNumber(el) {
                const mode = el.dataset.numericMode || '';
                const step = el.getAttribute('step');
                const name = (el.getAttribute('name') || '').toLowerCase();
                return mode === 'integer'
                    || step === '1'
                    || name === 'estimated_days'
                    || name === 'warranty_days'
                    || name.endsWith('[warranty_days]')
                    || name === 'limit'
                    || name === 'estimated_budget';
            }

            function allowsNegativeNumber(el) {
                const minAttr = el.getAttribute('min');
                const name = (el.getAttribute('name') || '').toLowerCase();
                return (minAttr !== null && parseFloat(minAttr) < 0) || name === 'latitude' || name === 'longitude';
            }

            function sanitizePhoneString(raw) {
                let text = cleanUnicodeDigits(raw).trim();
                if (!text) return '';

                // Extract a Bangladeshi mobile token if the user pasted text with labels or an address.
                const bdToken = text.match(/(?:\+?880|00880)?[\s.\-()]*0?(1[3-9](?:[\s.\-()]*\d){8})/);
                if (bdToken && bdToken[1]) {
                    const subscriber = bdToken[1].replace(/\D/g, '');
                    const hasCountry = /^(?:\+?880|00880)/.test(bdToken[0].replace(/[\s.\-()]/g, ''));
                    return hasCountry ? ('+880' + subscriber) : ('0' + subscriber);
                }

                // Fallback for partial typing/pasting
                if (text.startsWith('00880')) {
                    text = '+' + text.slice(2);
                }
                const hasLeadingPlus = text.startsWith('+');
                const digitsOnly = text.replace(/\D/g, '');
                if (!digitsOnly) return hasLeadingPlus ? '+' : '';
                const combined = (hasLeadingPlus ? '+' : '') + digitsOnly;
                return combined.slice(0, hasLeadingPlus ? 14 : 13);
            }

            function sanitizeNumericString(raw, allowNeg, intOnly) {
                const cleaned = cleanUnicodeDigits(raw)
                    .replace(/[,৳$€£]/g, '')
                    .replace(/\b(?:bdt|tk)\b/gi, '')
                    .trim();
                const match = cleaned.match(allowNeg ? /-?\d+(?:\.\d+)?/ : /\d+(?:\.\d+)?/);
                if (!match) return '';
                let token = match[0];
                if (!allowNeg && token.startsWith('-')) {
                    token = token.replace(/^-+/, '');
                }
                if (intOnly && token.includes('.')) {
                    token = token.split('.')[0];
                }
                return token;
            }

            function applyFieldAttributes(root = document) {
                root.querySelectorAll('input[type="tel"], input[name="phone"], input[name="contact_phone"], input[name="owner_phone"]').forEach((el) => {
                    if (!el.getAttribute('autocomplete')) el.setAttribute('autocomplete', 'tel');
                    if (!el.getAttribute('inputmode')) el.setAttribute('inputmode', 'tel');
                    if (!el.getAttribute('maxlength')) el.setAttribute('maxlength', '14');
                });
                root.querySelectorAll('input[name="area"]').forEach((el) => {
                    if (!el.getAttribute('autocomplete')) el.setAttribute('autocomplete', 'address-level3');
                    if (el.dataset.lastValidArea === undefined) el.dataset.lastValidArea = el.value || '';
                });
                root.querySelectorAll('input[name="city"], select[name="city"]').forEach((el) => {
                    if (!el.getAttribute('autocomplete')) el.setAttribute('autocomplete', 'address-level2');
                });
                root.querySelectorAll('input[name="address"], input[name="pickup_address"], input[name="gps_address"], input[name="shop_address"]').forEach((el) => {
                    if (!el.getAttribute('autocomplete')) el.setAttribute('autocomplete', 'street-address');
                });
                root.querySelectorAll('input[name="nid_number"], input[name="otp"], input[name="year"], input[data-digits-only]').forEach((el) => {
                    if (!el.getAttribute('inputmode')) el.setAttribute('inputmode', 'numeric');
                    if (!el.getAttribute('pattern')) el.setAttribute('pattern', '[0-9]*');
                    const name = (el.getAttribute('name') || '').toLowerCase();
                    if (!el.getAttribute('maxlength')) {
                        if (name === 'nid_number') el.setAttribute('maxlength', '17');
                        else if (name === 'otp') el.setAttribute('maxlength', '6');
                        else if (name === 'year') el.setAttribute('maxlength', '4');
                    }
                });
            }

            document.addEventListener('keydown', function (e) {
                const el = e.target;
                if (!el || el.tagName !== 'INPUT') return;
                if (e.ctrlKey || e.metaKey || e.altKey) return;
                const navKeys = ['Backspace', 'Delete', 'Tab', 'Escape', 'Enter', 'ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End'];
                if (navKeys.includes(e.key)) return;

                if (isPhoneInput(el)) {
                    const isDigit = /^[0-9০-৯]$/.test(e.key);
                    if (isDigit) return;
                    if (e.key === '+') {
                        const selStart = el.selectionStart ?? 0;
                        const alreadyHasPlus = el.value.includes('+') && !(selStart === 0 && (el.selectionEnd ?? 0) > 0);
                        if (selStart === 0 && !alreadyHasPlus) return;
                    }
                    e.preventDefault();
                    return;
                }

                if (isStrictDigitsInput(el)) {
                    if (!/^[0-9০-৯]$/.test(e.key)) {
                        e.preventDefault();
                    }
                    return;
                }

                if (isStrictNumberInput(el)) {
                    if (['e', 'E', '+', ','].includes(e.key)) {
                        e.preventDefault();
                        return;
                    }
                    if (e.key === '-') {
                        if (!allowsNegativeNumber(el)) e.preventDefault();
                        return;
                    }
                    if (e.key === '.') {
                        if (isIntegerOnlyNumber(el) || String(el.value || '').includes('.')) {
                            e.preventDefault();
                        }
                        return;
                    }
                    if (e.key.length === 1 && !/^[0-9০-৯]$/.test(e.key)) {
                        e.preventDefault();
                    }
                }
            }, { capture: true });

            document.addEventListener('paste', function (e) {
                const el = e.target;
                if (!el || el.tagName !== 'INPUT') return;
                const rawClip = e.clipboardData ? e.clipboardData.getData('text/plain') : '';

                if (isPhoneInput(el)) {
                    e.preventDefault();
                    e.stopPropagation();
                    lastPhonePasteTs = Date.now();
                    const cleaned = sanitizePhoneString(rawClip);
                    syncInputValue(el, cleaned);
                    return;
                }

                if (isStrictDigitsInput(el)) {
                    e.preventDefault();
                    e.stopPropagation();
                    const maxLen = parseInt(el.getAttribute('maxlength') || '32', 10);
                    let digits = cleanUnicodeDigits(rawClip).replace(/\D/g, '');
                    if (!Number.isNaN(maxLen) && maxLen > 0) digits = digits.slice(0, maxLen);
                    syncInputValue(el, digits);
                    return;
                }

                if (isStrictNumberInput(el)) {
                    e.preventDefault();
                    e.stopPropagation();
                    const cleanedNum = sanitizeNumericString(rawClip, allowsNegativeNumber(el), isIntegerOnlyNumber(el));
                    if (cleanedNum !== '') {
                        syncInputValue(el, cleanedNum);
                    }
                }
            }, { capture: true });

            document.addEventListener('input', function (e) {
                const el = e.target;
                if (!el || el.tagName !== 'INPUT' || el._meramotSanitizing) return;

                if (isPhoneInput(el)) {
                    const cleaned = sanitizePhoneString(el.value);
                    if (cleaned !== el.value) {
                        syncInputValue(el, cleaned);
                    }
                    return;
                }

                if (isStrictDigitsInput(el)) {
                    const maxLen = parseInt(el.getAttribute('maxlength') || '32', 10);
                    let digits = cleanUnicodeDigits(el.value).replace(/\D/g, '');
                    if (!Number.isNaN(maxLen) && maxLen > 0) digits = digits.slice(0, maxLen);
                    if (digits !== el.value) {
                        syncInputValue(el, digits);
                    }
                    return;
                }

                if (el.getAttribute('name') === 'area') {
                    const isAutomatedSplit = e.inputType === 'insertReplacementText'
                        || e.inputType === 'insertFromPaste'
                        || (Date.now() - lastPhonePasteTs) < 120;
                    if (isAutomatedSplit && PURE_PHONE_FRAGMENT_RE.test(el.value)) {
                        syncInputValue(el, el.dataset.lastValidArea || '');
                        return;
                    }
                    el.dataset.lastValidArea = el.value;
                    return;
                }

                if (isStrictNumberInput(el)) {
                    if (!allowsNegativeNumber(el) && String(el.value).includes('-')) {
                        syncInputValue(el, String(el.value).replace(/-/g, ''));
                    }
                }
            }, { capture: true });

            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', () => applyFieldAttributes(document));
            } else {
                applyFieldAttributes(document);
            }

            if (typeof MutationObserver !== 'undefined') {
                new MutationObserver((mutations) => {
                    for (const m of mutations) {
                        if (m.addedNodes && m.addedNodes.length > 0) {
                            applyFieldAttributes(document);
                            break;
                        }
                    }
                }).observe(document.documentElement, { childList: true, subtree: true });
            }

            window.MeramotInputGuard = {
                sanitizePhoneString,
                sanitizeNumericString,
                cleanUnicodeDigits,
                applyFieldAttributes
            };
        })();

        /**
         * In-place Soft Navigation Engine (No Forced Full-Page Reload / Scroll-to-Top Jumps)
         * Keeps page filters, branch scopes, sorting, pagination, and cart actions responsive in place.
         */
        (function () {
            if (window.MeramotSoftNav) return;

            const MAIN_SELECTOR = '#meramot-main-content';
            const SCROLL_RESTORE_KEY = 'meramot.scrollRestore';
            const PROGRESS_BAR_ID = 'meramot-softnav-bar';
            const PREFETCH_TTL_MS = 25000;
            const PREFETCH_MAX_ENTRIES = 12;
            const prefetchCache = new Map();
            const inflightPrefetches = new Map();
            let prefetchDebounceTimer = null;
            let activeController = null;
            let navSequence = 0;
            let lastSoftPathAndQuery = window.location.pathname + window.location.search;

            function setProgress(state) {
                const bar = document.getElementById(PROGRESS_BAR_ID);
                if (!bar) return;
                if (state === 'start') {
                    bar.style.transition = 'width 240ms ease, opacity 120ms ease';
                    bar.style.opacity = '1';
                    bar.style.width = '68%';
                } else if (state === 'done') {
                    bar.style.width = '100%';
                    setTimeout(() => {
                        bar.style.opacity = '0';
                        setTimeout(() => { bar.style.width = '0%'; }, 160);
                    }, 120);
                } else {
                    bar.style.opacity = '0';
                    bar.style.width = '0%';
                }
            }

            function isSoftNavExcludedPath(pathname) {
                return /^\/(auth|login|register|logout|delivery\/login|vendor\/apply)/i.test(pathname)
                    || /\/(receipt|invoice|export|download|pdf)(\/|$)/i.test(pathname);
            }

            function isSoftNavCapablePath(pathname) {
                return pathname === '/'
                    || pathname === '/shops'
                    || pathname === '/shops/explore'
                    || /^\/shops\/[^/]+$/.test(pathname)
                    || pathname === '/spare-parts'
                    || pathname === '/packages/catalog'
                    || pathname === '/search';
            }

            function canSoftHandleUrl(rawHref) {
                if (!rawHref) return null;
                let targetUrl;
                try {
                    targetUrl = new URL(rawHref, window.location.href);
                } catch (e) {
                    return null;
                }
                if (targetUrl.origin !== window.location.origin) return null;
                if (isSoftNavExcludedPath(targetUrl.pathname)) return null;

                const currentUrl = new URL(window.location.href);
                // Only skip if purely an in-page hash jump with identical path & query
                if (targetUrl.pathname === currentUrl.pathname
                    && targetUrl.search === currentUrl.search
                    && targetUrl.hash) {
                    return null;
                }

                // Swap in place on same-route updates AND across script-free catalog/discovery routes
                if (targetUrl.pathname === currentUrl.pathname) {
                    return targetUrl;
                }
                if (isSoftNavCapablePath(currentUrl.pathname) && isSoftNavCapablePath(targetUrl.pathname)) {
                    return targetUrl;
                }

                return null;
            }

            function cachePrefetch(urlKey, entry) {
                if (prefetchCache.has(urlKey)) prefetchCache.delete(urlKey);
                prefetchCache.set(urlKey, entry);
                while (prefetchCache.size > PREFETCH_MAX_ENTRIES) {
                    const oldestKey = prefetchCache.keys().next().value;
                    prefetchCache.delete(oldestKey);
                }
            }

            function prefetchUrl(rawHref) {
                const targetUrl = canSoftHandleUrl(rawHref);
                if (!targetUrl) return;
                if (targetUrl.pathname === '/search') return;
                const urlKey = targetUrl.toString();
                const cached = prefetchCache.get(urlKey);
                if (cached && (Date.now() - cached.ts) < PREFETCH_TTL_MS) return;
                if (inflightPrefetches.has(urlKey)) return;

                const p = fetch(urlKey, {
                    method: 'GET',
                    headers: {
                        'Accept': 'text/html,application/xhtml+xml',
                        'X-Meramot-SoftNav': '1',
                        'X-Meramot-Prefetch': '1'
                    },
                    credentials: 'same-origin',
                    priority: 'low'
                }).then(async (res) => {
                    const ct = res.headers.get('content-type') || '';
                    if (!res.ok || !ct.includes('text/html')) return null;
                    const html = await res.text();
                    const entry = { html, resolvedUrl: res.url || urlKey, ts: Date.now() };
                    cachePrefetch(urlKey, entry);
                    return entry;
                }).catch(() => null).finally(() => {
                    inflightPrefetches.delete(urlKey);
                });

                inflightPrefetches.set(urlKey, p);
            }

            function syncHeaderState(doc, resolvedUrl) {
                try {
                    const catSelector = 'header a[href^="/shops?category="], header a[href="/spare-parts"], header a[href="/packages/catalog"]';
                    const currentCatLinks = document.querySelectorAll(catSelector);
                    const nextCatLinks = doc.querySelectorAll(catSelector);
                    const nextByHref = new Map();
                    nextCatLinks.forEach((link) => {
                        nextByHref.set(link.getAttribute('href'), link.className);
                    });
                    currentCatLinks.forEach((link) => {
                        const cls = nextByHref.get(link.getAttribute('href'));
                        if (typeof cls === 'string') {
                            link.className = cls;
                        }
                    });

                    const parsed = new URL(resolvedUrl, window.location.href);
                    const nextQuery = parsed.searchParams.get('q') || '';
                    document.querySelectorAll('header form[action="/search"], header form[action="/shops"], header form[action="/spare-parts"]').forEach((form) => {
                        ['category', 'sort', 'lat', 'lng'].forEach((param) => {
                            const val = parsed.searchParams.get(param);
                            let input = form.querySelector(`input[name="${param}"]`);
                            if (val) {
                                if (!input) {
                                    input = document.createElement('input');
                                    input.type = 'hidden';
                                    input.name = param;
                                    form.prepend(input);
                                }
                                input.value = val;
                            } else if (input && input.type === 'hidden') {
                                input.remove();
                            }
                        });
                        const qInput = form.querySelector('input[name="q"]');
                        if (qInput) {
                            qInput.value = nextQuery;
                        }
                    });
                    window.dispatchEvent(new CustomEvent('meramot-set-search-query', { detail: { query: nextQuery } }));

                    const nextMain = doc.querySelector('#meramot-main-content');
                    const rawRecent = nextMain ? nextMain.getAttribute('data-recent-searches') : null;
                    if (rawRecent) {
                        try {
                            const parsedRecent = JSON.parse(rawRecent);
                            if (Array.isArray(parsedRecent)) {
                                window.dispatchEvent(new CustomEvent('meramot-recent-searches-updated', { detail: { items: parsedRecent } }));
                            }
                        } catch (e) {}
                    }
                } catch (e) {}
            }

            function captureAlpineTabs(mainEl) {
                const tabs = [];
                if (!window.Alpine || typeof window.Alpine.$data !== 'function') return tabs;
                mainEl.querySelectorAll('[x-data]').forEach((el, index) => {
                    try {
                        const data = window.Alpine.$data(el);
                        if (data && typeof data === 'object' && 'activeTab' in data) {
                            tabs.push({ index, activeTab: data.activeTab });
                        }
                    } catch (e) {}
                });
                return tabs;
            }

            function restoreAlpineTabs(mainEl, savedTabs) {
                if (!savedTabs.length || !window.Alpine || typeof window.Alpine.$data !== 'function') return;
                const nodes = mainEl.querySelectorAll('[x-data]');
                savedTabs.forEach((entry) => {
                    const el = nodes[entry.index];
                    if (!el) return;
                    try {
                        const data = window.Alpine.$data(el);
                        if (data && typeof data === 'object' && 'activeTab' in data && data.activeTab !== entry.activeTab) {
                            data.activeTab = entry.activeTab;
                        }
                    } catch (e) {}
                });
            }

            function setScrollYInstant(y) {
                const maxScroll = Math.max(0, document.documentElement.scrollHeight - window.innerHeight);
                const targetY = Math.min(Math.max(0, y), maxScroll);
                window.scrollTo({ top: targetY, left: 0, behavior: 'instant' });
            }

            async function visit(targetHref, options = {}) {
                const mainEl = document.querySelector(MAIN_SELECTOR);
                if (!mainEl) {
                    window.location.href = targetHref;
                    return false;
                }

                let targetUrl;
                try {
                    targetUrl = new URL(targetHref, window.location.href);
                } catch (e) {
                    window.location.href = targetHref;
                    return false;
                }

                if (targetUrl.origin !== window.location.origin || isSoftNavExcludedPath(targetUrl.pathname)) {
                    window.location.href = targetUrl.toString();
                    return false;
                }

                if (activeController) {
                    activeController.abort();
                }
                activeController = new AbortController();
                const seq = ++navSequence;

                const currentUrl = new URL(window.location.href);
                const samePath = targetUrl.pathname === currentUrl.pathname;
                const preserveScroll = options.preserveScroll !== undefined ? options.preserveScroll : samePath;

                const prevScrollY = typeof options.scrollY === 'number' ? options.scrollY : window.scrollY;
                const prevHScrolls = Array.from(mainEl.querySelectorAll('.overflow-x-auto')).map((el) => el.scrollLeft);
                const shouldKeepTab = samePath && !targetUrl.searchParams.has('tab') && !targetUrl.hash;
                const savedTabs = shouldKeepTab ? captureAlpineTabs(mainEl) : [];

                mainEl.style.transition = 'opacity 100ms ease';
                mainEl.style.opacity = '0.78';
                setProgress('start');

                try {
                    const urlKey = targetUrl.toString();
                    let html = null;
                    let resolvedUrl = urlKey;

                    const cached = prefetchCache.get(urlKey);
                    if (cached && (Date.now() - cached.ts) < PREFETCH_TTL_MS) {
                        prefetchCache.delete(urlKey);
                        html = cached.html;
                        resolvedUrl = cached.resolvedUrl;
                    } else if (inflightPrefetches.has(urlKey)) {
                        const awaited = await inflightPrefetches.get(urlKey);
                        if (seq !== navSequence) return false;
                        if (awaited) {
                            prefetchCache.delete(urlKey);
                            html = awaited.html;
                            resolvedUrl = awaited.resolvedUrl;
                        }
                    }

                    if (html === null) {
                        const response = await fetch(urlKey, {
                            method: 'GET',
                            headers: {
                                'Accept': 'text/html,application/xhtml+xml',
                                'X-Meramot-SoftNav': '1'
                            },
                            credentials: 'same-origin',
                            signal: activeController.signal
                        });

                        if (seq !== navSequence) return false;

                        const contentType = response.headers.get('content-type') || '';
                        if (!response.ok || !contentType.includes('text/html')) {
                            setProgress('reset');
                            window.location.href = urlKey;
                            return false;
                        }

                        resolvedUrl = response.url || urlKey;
                        const resolvedParsedCheck = new URL(resolvedUrl, window.location.href);
                        if (isSoftNavExcludedPath(resolvedParsedCheck.pathname)) {
                            setProgress('reset');
                            window.location.href = resolvedUrl;
                            return false;
                        }

                        html = await response.text();
                    }

                    const resolvedParsed = new URL(resolvedUrl, window.location.href);
                    if (isSoftNavExcludedPath(resolvedParsed.pathname)) {
                        setProgress('reset');
                        window.location.href = resolvedUrl;
                        return false;
                    }

                    const doc = new DOMParser().parseFromString(html, 'text/html');
                    const incomingMain = doc.querySelector(MAIN_SELECTOR);
                    if (!incomingMain) {
                        setProgress('reset');
                        window.location.href = resolvedUrl;
                        return false;
                    }

                    mainEl.style.minHeight = mainEl.offsetHeight + 'px';
                    mainEl.innerHTML = incomingMain.innerHTML;
                    if (preserveScroll) {
                        setScrollYInstant(prevScrollY);
                    }
                    if (doc.title) {
                        document.title = doc.title;
                    }

                    if (!options.skipHistory) {
                        if (options.replace) {
                            window.history.replaceState({ meramotSoftNav: true, url: resolvedUrl }, '', resolvedUrl);
                        } else if (resolvedUrl !== window.location.href) {
                            window.history.pushState({ meramotSoftNav: true, url: resolvedUrl }, '', resolvedUrl);
                        }
                    }
                    lastSoftPathAndQuery = resolvedParsed.pathname + resolvedParsed.search;

                    syncHeaderState(doc, resolvedUrl);

                    if (window.MeramotGeolocation && typeof window.MeramotGeolocation.refreshPageBindings === 'function') {
                        window.MeramotGeolocation.refreshPageBindings();
                    }
                    if (window.MeramotInputGuard && typeof window.MeramotInputGuard.applyFieldAttributes === 'function') {
                        window.MeramotInputGuard.applyFieldAttributes(mainEl);
                    }

                    requestAnimationFrame(() => {
                        requestAnimationFrame(() => {
                            if (seq !== navSequence) return;
                            if (shouldKeepTab && savedTabs.length) {
                                restoreAlpineTabs(mainEl, savedTabs);
                            }
                            mainEl.style.minHeight = '';
                            if (preserveScroll) {
                                setScrollYInstant(prevScrollY);
                                const nextHScrolls = mainEl.querySelectorAll('.overflow-x-auto');
                                prevHScrolls.forEach((left, i) => {
                                    const container = nextHScrolls[i];
                                    if (container && left > 0) {
                                        container.scrollLeft = Math.min(left, Math.max(0, container.scrollWidth - container.clientWidth));
                                    }
                                });
                            } else {
                                setScrollYInstant(0);
                            }
                            mainEl.style.opacity = '1';
                        });
                    });

                    setProgress('done');
                    window.dispatchEvent(new CustomEvent('meramot-softnav-complete', { detail: { url: resolvedUrl } }));
                    return true;
                } catch (err) {
                    setProgress('reset');
                    if (err && err.name === 'AbortError') {
                        return false;
                    }
                    mainEl.style.minHeight = '';
                    mainEl.style.opacity = '1';
                    window.location.href = targetUrl.toString();
                    return false;
                }
            }

            function buildGetFormUrl(form, submitter = null) {
                const actionAttr = form.getAttribute('action') || window.location.href;
                const url = new URL(actionAttr, window.location.href);
                const formData = new FormData(form);
                if (submitter && submitter.name) {
                    formData.append(submitter.name, submitter.value || '');
                }
                const params = new URLSearchParams();
                for (const [k, v] of formData.entries()) {
                    if (typeof v === 'string') {
                        params.append(k, v);
                    }
                }
                url.search = params.toString();
                return url;
            }

            function saveScrollRestore() {
                try {
                    sessionStorage.setItem(SCROLL_RESTORE_KEY, JSON.stringify({
                        path: window.location.pathname,
                        y: window.scrollY,
                        ts: Date.now()
                    }));
                } catch (e) {}
            }

            // Intercept same-page links (filters, sort tabs, areas, branches, pagination, resets)
            document.addEventListener('click', function (e) {
                if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) {
                    return;
                }
                const anchor = e.target.closest('a[href]');
                if (!anchor) return;
                if (anchor.hasAttribute('download') || anchor.hasAttribute('data-no-softnav') || anchor.hasAttribute('data-no-soft-nav') || anchor.hasAttribute('data-hard-reload')) {
                    return;
                }
                if (anchor.target && anchor.target !== '_self') return;

                const href = anchor.getAttribute('href');
                if (!href || href.startsWith('#') || href.startsWith('javascript:') || href.startsWith('mailto:') || href.startsWith('tel:')) {
                    return;
                }

                const recentChip = anchor.closest('[data-recent-search-query]');
                if (recentChip) {
                    const clickedQuery = recentChip.getAttribute('data-recent-search-query') || '';
                    if (clickedQuery !== '') {
                        document.querySelectorAll('header form input[name="q"]').forEach((inp) => {
                            inp.value = clickedQuery;
                        });
                        window.dispatchEvent(new CustomEvent('meramot-set-search-query', { detail: { query: clickedQuery } }));
                    }
                    prefetchCache.clear();
                }

                const targetUrl = canSoftHandleUrl(anchor.href);
                if (!targetUrl) return;

                const capturedScrollY = window.scrollY;
                e.preventDefault();
                visit(targetUrl.toString(), { scrollY: capturedScrollY });
            });

            // Hover / touch prefetching so Explore Shops and catalog filters load instantly on click
            document.addEventListener('mouseover', function (e) {
                const anchor = e.target && e.target.closest ? e.target.closest('a[href]') : null;
                if (!anchor || anchor.hasAttribute('download') || anchor.hasAttribute('data-no-prefetch') || anchor.hasAttribute('data-no-softnav') || anchor.hasAttribute('data-no-soft-nav') || anchor.hasAttribute('data-hard-reload')) return;
                if (anchor.target && anchor.target !== '_self') return;
                clearTimeout(prefetchDebounceTimer);
                prefetchDebounceTimer = setTimeout(() => prefetchUrl(anchor.href), 60);
            }, { passive: true });

            document.addEventListener('touchstart', function (e) {
                const anchor = e.target && e.target.closest ? e.target.closest('a[href]') : null;
                if (!anchor || anchor.hasAttribute('download') || anchor.hasAttribute('data-no-prefetch') || anchor.hasAttribute('data-no-softnav') || anchor.hasAttribute('data-no-soft-nav') || anchor.hasAttribute('data-hard-reload')) return;
                if (anchor.target && anchor.target !== '_self') return;
                prefetchUrl(anchor.href);
            }, { passive: true });

            // Intercept same-page GET forms & preserve scroll across POST/PATCH/DELETE redirects
            document.addEventListener('submit', function (e) {
                if (e.defaultPrevented) return;
                const form = e.target;
                if (!form || form.tagName !== 'FORM' || form.hasAttribute('data-no-softnav')) return;

                const method = (form.getAttribute('method') || 'GET').toUpperCase();
                if (method === 'GET') {
                    const targetUrl = buildGetFormUrl(form, e.submitter || null);
                    const submittedQ = (targetUrl.searchParams.get('q') || '').trim();
                    if (submittedQ !== '') {
                        prefetchCache.clear();
                        window.dispatchEvent(new CustomEvent('meramot-set-search-query', { detail: { query: submittedQ } }));
                    }
                    const softTarget = canSoftHandleUrl(targetUrl.toString());
                    if (softTarget) {
                        const capturedScrollY = window.scrollY;
                        e.preventDefault();
                        visit(softTarget.toString(), { scrollY: capturedScrollY });
                    }
                } else {
                    saveScrollRestore();
                }
            });

            // Also catch inline onchange="this.form.submit()" calls used on filter checkboxes/selects
            const nativeFormSubmit = HTMLFormElement.prototype.submit;
            HTMLFormElement.prototype.submit = function () {
                const method = (this.getAttribute('method') || 'GET').toUpperCase();
                if (!this.hasAttribute('data-no-softnav')) {
                    if (method === 'GET') {
                        const targetUrl = buildGetFormUrl(this);
                        const softTarget = canSoftHandleUrl(targetUrl.toString());
                        if (softTarget) {
                            visit(softTarget.toString(), { scrollY: window.scrollY });
                            return;
                        }
                    } else {
                        saveScrollRestore();
                    }
                }
                return nativeFormSubmit.apply(this, arguments);
            };

            window.addEventListener('popstate', function () {
                const currentPathAndQuery = window.location.pathname + window.location.search;
                if (currentPathAndQuery === lastSoftPathAndQuery) {
                    return;
                }
                lastSoftPathAndQuery = currentPathAndQuery;
                visit(window.location.href, { skipHistory: true, preserveScroll: true });
            });

            document.addEventListener('DOMContentLoaded', function () {
                try {
                    const raw = sessionStorage.getItem(SCROLL_RESTORE_KEY);
                    if (!raw) return;
                    sessionStorage.removeItem(SCROLL_RESTORE_KEY);
                    const saved = JSON.parse(raw);
                    if (saved && saved.path === window.location.pathname && (Date.now() - saved.ts) < 15000 && saved.y > 0) {
                        requestAnimationFrame(() => {
                            setScrollYInstant(saved.y);
                        });
                    }
                } catch (e) {}
            });

            window.MeramotSoftNav = {
                visit,
                clearPrefetch: function () {
                    prefetchCache.clear();
                }
            };

            window.openMeramotLocationModal = function () {
                window.dispatchEvent(new CustomEvent('meramot-open-location-modal'));
            };

            window.spNavigateFilterUrl = function (targetUrl) {
                if (!targetUrl) return;
                if (window.MeramotSoftNav && typeof window.MeramotSoftNav.visit === 'function') {
                    window.MeramotSoftNav.visit(targetUrl, { push: true });
                } else {
                    window.location.href = targetUrl;
                }
            };

            window.addEventListener('meramot-location-changed', function (ev) {
                prefetchCache.clear();
                if (!window.location.pathname.startsWith('/spare-parts')) return;
                const loc = ev && ev.detail ? ev.detail : null;
                if (!loc) return;
                const nextUrl = new URL(window.location.href);
                if (loc.city) nextUrl.searchParams.set('city', loc.city);
                if (loc.area) nextUrl.searchParams.set('area', loc.area);
                if (typeof loc.lat === 'number') nextUrl.searchParams.set('lat', loc.lat.toFixed(6));
                if (typeof loc.lng === 'number') nextUrl.searchParams.set('lng', loc.lng.toFixed(6));
                nextUrl.searchParams.delete('page');
                visit(nextUrl.toString(), { scrollY: window.scrollY });
            });
        })();

        (function () {
            const suggestCache = new Map();

            function readInitialRecentSearches() {
                try {
                    const raw = document.getElementById('meramot-main-content')?.getAttribute('data-recent-searches');
                    if (!raw) return [];
                    const parsed = JSON.parse(raw);
                    return Array.isArray(parsed) ? parsed : [];
                } catch (e) {
                    return [];
                }
            }

            window.MeramotRecentSearchesApi = {
                csrfToken() {
                    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
                },
                async remove(query) {
                    const res = await fetch('/recent-searches/item', {
                        method: 'DELETE',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': this.csrfToken(),
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        body: JSON.stringify({ q: query }),
                    });
                    if (!res.ok) return null;
                    const data = await res.json();
                    const items = Array.isArray(data.recent_searches) ? data.recent_searches : [];
                    window.dispatchEvent(new CustomEvent('meramot-recent-searches-updated', { detail: { items } }));
                    if (window.MeramotSoftNav && typeof window.MeramotSoftNav.clearPrefetch === 'function') {
                        window.MeramotSoftNav.clearPrefetch();
                    }
                    return items;
                },
                async clear() {
                    const res = await fetch('/recent-searches', {
                        method: 'DELETE',
                        headers: {
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': this.csrfToken(),
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                    });
                    if (!res.ok) return false;
                    window.dispatchEvent(new CustomEvent('meramot-recent-searches-updated', { detail: { items: [] } }));
                    if (window.MeramotSoftNav && typeof window.MeramotSoftNav.clearPrefetch === 'function') {
                        window.MeramotSoftNav.clearPrefetch();
                    }
                    return true;
                },
            };

            window.meramotDistanceFilter = function (initialDist, initiallyActive) {
                const parsed = Number.parseInt(initialDist, 10);
                const safeDist = Number.isFinite(parsed) ? Math.min(25, Math.max(1, parsed)) : 12;
                return {
                    dist: safeDist,
                    active: Boolean(initiallyActive),
                    dragging: false,
                    get progressPct() {
                        const clamped = Math.min(25, Math.max(1, Number(this.dist) || 12));
                        return (((clamped - 1) / 24) * 100).toFixed(2) + '%';
                    },
                    applyDistanceFilter() {
                        this.dragging = false;
                        this.active = true;
                        const clamped = Math.min(25, Math.max(1, Number(this.dist) || 12));
                        this.dist = clamped;
                        const params = new URLSearchParams(window.location.search);
                        params.set('maxDistanceKm', String(clamped));
                        params.delete('max_distance_km');
                        params.set('page', '1');
                        if (!params.get('lat') || !params.get('lng')) {
                            const stored = window.MeramotLocationPicker
                                ? window.MeramotLocationPicker.parseStoredLocation()
                                : null;
                            if (stored && typeof stored.lat === 'number' && typeof stored.lng === 'number') {
                                params.set('lat', stored.lat.toFixed(6));
                                params.set('lng', stored.lng.toFixed(6));
                            }
                        }
                        const basePath = window.location.pathname.startsWith('/shops')
                            ? window.location.pathname
                            : '/shops';
                        const nextUrl = basePath + '?' + params.toString();
                        if (window.MeramotSoftNav) {
                            window.MeramotSoftNav.visit(nextUrl);
                        } else {
                            window.location.href = nextUrl;
                        }
                    },
                    clearDistanceFilter() {
                        this.dragging = false;
                        this.active = false;
                        const params = new URLSearchParams(window.location.search);
                        params.delete('maxDistanceKm');
                        params.delete('max_distance_km');
                        params.set('page', '1');
                        const basePath = window.location.pathname.startsWith('/shops')
                            ? window.location.pathname
                            : '/shops';
                        const qs = params.toString();
                        const nextUrl = basePath + (qs ? '?' + qs : '');
                        if (window.MeramotSoftNav) {
                            window.MeramotSoftNav.visit(nextUrl);
                        } else {
                            window.location.href = nextUrl;
                        }
                    },
                };
            };

            window.meramotHomeRecentSearches = function (initialItems) {
                return {
                    items: Array.isArray(initialItems) ? initialItems : [],
                    _onUpdated: null,
                    init() {
                        this._onUpdated = (e) => {
                            if (e.detail && Array.isArray(e.detail.items)) {
                                this.items = e.detail.items;
                            }
                        };
                        window.addEventListener('meramot-recent-searches-updated', this._onUpdated);
                    },
                    destroy() {
                        if (this._onUpdated) {
                            window.removeEventListener('meramot-recent-searches-updated', this._onUpdated);
                        }
                    },
                    async removeItem(query) {
                        const updated = await window.MeramotRecentSearchesApi.remove(query);
                        if (Array.isArray(updated)) {
                            this.items = updated;
                        }
                    },
                    async clearAll() {
                        const ok = await window.MeramotRecentSearchesApi.clear();
                        if (ok) {
                            this.items = [];
                        }
                    },
                };
            };

            window.meramotTypeahead = function (initialQuery, scope) {
                return {
                    query: typeof initialQuery === 'string' ? initialQuery : '',
                    scope: scope || 'all',
                    open: false,
                    loading: false,
                    fetchedOnce: false,
                    primarySection: 'spare-parts',
                    packages: [],
                    categories: [],
                    parts: [],
                    shops: [],
                    recentSearches: readInitialRecentSearches(),
                    trendingChips: ['iPhone Battery', 'OLED Display', 'MacBook Keyboard', 'Charging Port'],
                    activeIndex: -1,
                    abortController: null,
                    _onSetQuery: null,
                    _onRecentUpdated: null,

                    init() {
                        this._onSetQuery = (e) => {
                            if (e.detail && typeof e.detail.query === 'string') {
                                this.query = e.detail.query;
                            }
                        };
                        this._onRecentUpdated = (e) => {
                            if (e.detail && Array.isArray(e.detail.items)) {
                                this.recentSearches = e.detail.items;
                            }
                        };
                        window.addEventListener('meramot-set-search-query', this._onSetQuery);
                        window.addEventListener('meramot-recent-searches-updated', this._onRecentUpdated);
                    },

                    destroy() {
                        if (this._onSetQuery) window.removeEventListener('meramot-set-search-query', this._onSetQuery);
                        if (this._onRecentUpdated) window.removeEventListener('meramot-recent-searches-updated', this._onRecentUpdated);
                    },

                    get hasResults() {
                        return this.packages.length > 0 || this.categories.length > 0 || this.parts.length > 0 || this.shops.length > 0;
                    },

                    trendingUrl(term) {
                        const base = this.scope === 'spare-parts' ? '/spare-parts?src=search&q=' : '/search?q=';
                        return base + encodeURIComponent(term);
                    },

                    get flatItems() {
                        const list = [];
                        if ((this.query || '').trim().length < 2) {
                            this.recentSearches.forEach((item, idx) => list.push({
                                type: 'recent',
                                idx,
                                url: item.href,
                                label: item.label,
                            }));
                            this.trendingChips.forEach((chip, idx) => list.push({
                                type: 'trending',
                                idx,
                                url: this.trendingUrl(chip),
                                label: chip,
                            }));
                            return list;
                        }
                        if (this.primarySection === 'packages') {
                            this.packages.forEach((item, idx) => list.push({ type: 'pkg', idx, url: item.url }));
                            this.categories.forEach((item, idx) => list.push({ type: 'cat', idx, url: item.url }));
                            this.parts.forEach((item, idx) => list.push({ type: 'part', idx, url: item.url }));
                            this.shops.forEach((item, idx) => list.push({ type: 'shop', idx, url: item.url }));
                        } else if (this.primarySection === 'shops') {
                            this.shops.forEach((item, idx) => list.push({ type: 'shop', idx, url: item.url }));
                            this.categories.forEach((item, idx) => list.push({ type: 'cat', idx, url: item.url }));
                            this.parts.forEach((item, idx) => list.push({ type: 'part', idx, url: item.url }));
                            this.packages.forEach((item, idx) => list.push({ type: 'pkg', idx, url: item.url }));
                        } else {
                            this.categories.forEach((item, idx) => list.push({ type: 'cat', idx, url: item.url }));
                            this.parts.forEach((item, idx) => list.push({ type: 'part', idx, url: item.url }));
                            this.shops.forEach((item, idx) => list.push({ type: 'shop', idx, url: item.url }));
                            this.packages.forEach((item, idx) => list.push({ type: 'pkg', idx, url: item.url }));
                        }
                        return list;
                    },

                    isItemActive(type, idx) {
                        const active = this.flatItems[this.activeIndex];
                        return Boolean(active && active.type === type && active.idx === idx);
                    },

                    onFocus() {
                        const trimmed = (this.query || '').trim();
                        if (trimmed.length >= 2) {
                            if (this.hasResults || this.fetchedOnce) {
                                this.open = true;
                            } else {
                                this.fetchSuggestions();
                            }
                            return;
                        }
                        this.open = this.recentSearches.length > 0 || this.trendingChips.length > 0;
                    },

                    clearQuery(event) {
                        if (event) event.preventDefault();
                        this.query = '';
                        this.loading = false;
                        this.fetchedOnce = false;
                        this.packages = [];
                        this.categories = [];
                        this.parts = [];
                        this.shops = [];
                        this.activeIndex = -1;
                        this.open = this.recentSearches.length > 0 || this.trendingChips.length > 0;
                        window.dispatchEvent(new CustomEvent('meramot-set-search-query', { detail: { query: '' } }));
                        const input = this.$el.closest('form')?.querySelector('input[name="q"]');
                        if (input) {
                            input.value = '';
                            input.focus();
                        }
                    },

                    selectRecentItem(item) {
                        if (!item || !item.label) {
                            this.close();
                            return;
                        }
                        this.query = item.label;
                        this.close();
                        window.dispatchEvent(new CustomEvent('meramot-set-search-query', { detail: { query: item.label } }));
                        if (window.MeramotSoftNav && typeof window.MeramotSoftNav.clearPrefetch === 'function') {
                            window.MeramotSoftNav.clearPrefetch();
                        }
                    },

                    async removeRecent(query) {
                        const updated = await window.MeramotRecentSearchesApi.remove(query);
                        if (Array.isArray(updated)) {
                            this.recentSearches = updated;
                        }
                    },

                    async clearAllRecent() {
                        const ok = await window.MeramotRecentSearchesApi.clear();
                        if (ok) {
                            this.recentSearches = [];
                        }
                    },

                    close() {
                        this.open = false;
                        this.activeIndex = -1;
                    },

                    moveSelection(delta) {
                        const total = this.flatItems.length;
                        if (total === 0) {
                            this.activeIndex = -1;
                            return;
                        }
                        if (!this.open) {
                            this.open = true;
                        }
                        if (this.activeIndex < 0) {
                            this.activeIndex = delta > 0 ? 0 : total - 1;
                        } else {
                            this.activeIndex = (this.activeIndex + delta + total) % total;
                        }
                    },

                    onEnter(event) {
                        const active = this.flatItems[this.activeIndex];
                        if (this.open && active && active.url) {
                            event.preventDefault();
                            this.close();
                            if (active.label) {
                                this.query = active.label;
                                window.dispatchEvent(new CustomEvent('meramot-set-search-query', { detail: { query: active.label } }));
                            }
                            if (window.MeramotSoftNav && typeof window.MeramotSoftNav.clearPrefetch === 'function') {
                                window.MeramotSoftNav.clearPrefetch();
                            }
                            if (window.MeramotSoftNav && typeof window.MeramotSoftNav.visit === 'function') {
                                window.MeramotSoftNav.visit(active.url, { scrollY: 0 });
                            } else {
                                window.location.assign(active.url);
                            }
                            return;
                        }
                        this.close();
                    },

                    submitParentForm(el) {
                        this.close();
                        const form = el ? el.closest('form') : null;
                        if (form) {
                            if (typeof form.requestSubmit === 'function') {
                                form.requestSubmit();
                            } else {
                                form.submit();
                            }
                        }
                    },

                    async fetchSuggestions() {
                        const trimmed = (this.query || '').trim();
                        if (trimmed.length < 2) {
                            const input = this.$el ? this.$el.querySelector('input[name="q"]') : null;
                            const isFocused = Boolean(input && document.activeElement === input);
                            this.open = isFocused && (this.recentSearches.length > 0 || this.trendingChips.length > 0);
                            this.loading = false;
                            this.fetchedOnce = false;
                            this.primarySection = 'spare-parts';
                            this.packages = [];
                            this.categories = [];
                            this.parts = [];
                            this.shops = [];
                            this.activeIndex = -1;
                            return;
                        }

                        const cacheKey = this.scope + '::' + trimmed.toLowerCase();
                        if (suggestCache.has(cacheKey)) {
                            const cached = suggestCache.get(cacheKey);
                            this.primarySection = cached.primary_section || 'spare-parts';
                            this.packages = cached.packages || [];
                            this.categories = cached.categories || [];
                            this.parts = cached.parts || [];
                            this.shops = cached.shops || [];
                            this.fetchedOnce = true;
                            this.loading = false;
                            this.activeIndex = -1;
                            this.open = true;
                            return;
                        }

                        if (this.abortController) {
                            this.abortController.abort();
                        }
                        this.abortController = new AbortController();
                        this.loading = true;
                        this.open = true;

                        try {
                            const res = await fetch('/api/search/suggest?q=' + encodeURIComponent(trimmed), {
                                headers: { 'Accept': 'application/json' },
                                signal: this.abortController.signal,
                            });
                            if (!res.ok) {
                                this.loading = false;
                                return;
                            }
                            const data = await res.json();
                            if ((this.query || '').trim() !== trimmed) {
                                return;
                            }
                            const normalized = {
                                primary_section: typeof data.primary_section === 'string' ? data.primary_section : 'spare-parts',
                                packages: Array.isArray(data.packages) ? data.packages : [],
                                categories: Array.isArray(data.categories) ? data.categories : [],
                                parts: Array.isArray(data.parts) ? data.parts : [],
                                shops: Array.isArray(data.shops) ? data.shops : [],
                            };
                            if (suggestCache.size > 60) {
                                suggestCache.clear();
                            }
                            suggestCache.set(cacheKey, normalized);
                            this.primarySection = normalized.primary_section;
                            this.packages = normalized.packages;
                            this.categories = normalized.categories;
                            this.parts = normalized.parts;
                            this.shops = normalized.shops;
                            this.fetchedOnce = true;
                            this.activeIndex = -1;
                        } catch (err) {
                            if (err && err.name !== 'AbortError') {
                                this.fetchedOnce = true;
                            }
                        } finally {
                            this.loading = false;
                        }
                    },
                };
            };

            if (!window.__meramotSearchSlashShortcut) {
                window.__meramotSearchSlashShortcut = true;
                document.addEventListener('keydown', function (e) {
                    if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey || e.shiftKey) return;
                    const active = document.activeElement;
                    if (active && (
                        active.tagName === 'INPUT'
                        || active.tagName === 'TEXTAREA'
                        || active.tagName === 'SELECT'
                        || active.isContentEditable
                    )) {
                        return;
                    }
                    const dialogs = Array.from(document.querySelectorAll('[role="dialog"]'));
                    if (dialogs.some((d) => d.offsetParent !== null)) return;
                    const candidates = Array.from(document.querySelectorAll('input[data-header-search-input], input[name="q"]'));
                    const visibleInput = candidates.find((el) => el.offsetParent !== null && !el.disabled);
                    if (!visibleInput) return;
                    e.preventDefault();
                    visibleInput.focus();
                    if (typeof visibleInput.select === 'function' && visibleInput.value) {
                        visibleInput.select();
                    }
                });
            }
        })();
    </script>
    <script>
        window.MeramotI18n = (function () {
            var bn = {
                // header
                'nav_courier_pickup': 'কুরিয়ার পিকআপ',
                'nav_inshop_repair': 'শপে মেরামত',
                'nav_spare_parts': 'স্পেয়ার পার্টস',
                'nav_fixed_packages': 'নির্ধারিত প্যাকেজ',
                'sign_in_up': 'সাইন ইন / সাইন আপ',
                'explore_shops_short': 'শপ খুঁজুন',
                'explore_all_shops': 'সব শপ দেখুন',
                'spare_parts_market': 'স্পেয়ার পার্টস মার্কেটপ্লেস',
                'service_packages': 'সার্ভিস প্যাকেজ',
                'post_repair_request': 'মেরামত অর্ডার দিন',
                'request_repair_short': 'মেরামত অর্ডার',
                'view_cart': 'কার্ট দেখুন',
                'service_cart': 'সার্ভিস কার্ট',
                'ai_help_chat': 'এআই সাহায্য চ্যাট',
                'account_profile': 'অ্যাকাউন্ট প্রোফাইল',
                'log_out': 'লগ আউট',
                'home_nav': 'হোম',
                // footer & mini-cart
                'footer_tagline': 'বাংলাদেশের ডিজিটাল ইলেকট্রনিক্স মেরামত মার্কেটপ্লেস—যাচাইকৃত স্থানীয় ওয়ার্কশপ এবং ট্র্যাকযোগ্য ডোরস্টেপ কুরিয়ারের সমন্বয়ে।',
                'popular_services': 'জনপ্রিয় সার্ভিস',
                'srv_screen': 'স্ক্রিন প্রতিস্থাপন',
                'srv_battery': 'ব্যাটারি প্রতিস্থাপন',
                'srv_logic_board': 'লজিক বোর্ড ডায়াগনস্টিকস',
                'srv_keyboard_port': 'কিবোর্ড ও পোর্ট মেরামত',
                'service_hubs': 'সার্ভিস হাব',
                'customer_partner_hub': 'গ্রাহক ও পার্টনার হাব',
                'ai_fault_diagnostics': 'এআই ফল্ট ডায়াগনস্টিকস',
                'fixed_price_packages': 'নির্ধারিত মূল্যের প্যাকেজ',
                'register_partner_shop': 'পার্টনার শপ হিসেবে নিবন্ধন',
                'ai_diagnostics': 'এআই ডায়াগনস্টিকস',
                'support_disputes': 'সাপোর্ট ও অভিযোগ',
                'close_btn': 'বন্ধ করুন',
                'cart_currently_empty': 'আপনার কার্ট এখন খালি।',
                'order_subtotal': 'অর্ডার সাবটোটাল',
                'mini_cart_promo_note': 'প্রোমো কোড এবং ডেলিভারি অপশন কার্ট থেকে প্রয়োগ করা যাবে।',
                'open_cart_checkout': 'কার্ট ও চেকআউটে যান →',
                // home
                'offer_available': 'বিশেষ অফার',
                'featured_voucher_badge': 'বিশেষ ভাউচার',
                'apply_a_voucher': 'ভাউচার যোগ করুন',
                'offer_pickup_title': 'প্রথম মেরামতে ফ্রি কুরিয়ার',
                'offer_pickup_sub': 'প্রথম যোগ্য বুকিংয়ে বিনামূল্যে ডোরস্টেপ কুরিয়ার ও ফিরত সুবিধা।',
                'offer_battery_title': 'ল্যাপটপ ব্যাটারি সপ্তাহ',
                'offer_battery_sub': 'নির্ধারিত শপে ব্যাটারি পরিবর্তনে সর্বোচ্চ ১৫% পর্যন্ত ছাড়।',
                'explore_btn': 'বিস্তারিত',
                'explore_shops_suffix': ' দেখুন',
                'featured_shops': 'সেরা শপসমূহ',
                'view_all_arrow': 'সব দেখুন →',
                'starting_from': 'শুরু',
                'voucher': 'ভাউচার',
                'free_courier_pickup': 'ফ্রি কুরিয়ার পিকআপ',
                'in_shop_walk_in': 'সরাসরি শপে মেরামত',
                'deal': 'ডিল',
                'free_short': 'ফ্রি',
                'explore_more_featured': 'আরও সেরা শপ দেখুন',
                'popular_categories': 'জনপ্রিয় ক্যাটাগরি',
                'recently_viewed': 'সাম্প্রতিক সার্চ',
                'clear_recent_searches': 'সব মুছুন',
                // explore
                'nav_repair_shops': 'মেরামত শপ',
                'explore_verified_shops': 'যাচাইকৃত মেরামত শপ খুঁজুন',
                'sort_shops': 'শপ সাজান',
                'distance_label': 'দূরত্ব',
                'distance_row_label': 'দূরত্ব:',
                'any_distance': 'যেকোনো',
                'offers_savings': 'অফার ও ছাড়',
                'pin_location_map': 'ম্যাপে লোকেশন পিন করুন',
                'sort_label': 'সাজান:',
                'pin_on_map': 'ম্যাপে পিন',
                'near_me': 'কাছাকাছি',
                'multi_branch': 'বহু-শাখা',
                'vouchers': 'ভাউচার',
                'free_delivery_filter': 'ফ্রি ডেলিভারি',
                'deals_filter': 'ডিল',
                'sale_filter': 'সেল অফার',
                'reset_short': 'রিসেট',
                'free_courier': 'ফ্রি কুরিয়ার',
                'new_no_reviews': 'নতুন · কোনো রিভিউ নেই',
                'inspection_label': 'ইনসপেকশন',
                'labor_label': 'সার্ভিস চার্জ',
                'eta_label': 'সম্ভাব্য সময়',
                'no_workshops_found': 'কোনো উপযুক্ত ওয়ার্কশপ পাওয়া যায়নি',
                'clear_all_filters': 'সব ফিল্টার মুছুন',
                'use_current_location': 'বর্তমান লোকেশন ব্যবহার করুন',
                'nearby_active': 'কাছাকাছি চালু',
                'clear_short': 'মুছুন',
                'near_me_sub_idle': 'আপনার অবস্থান থেকে দূরত্ব অনুযায়ী শপ সাজায়।',
                'near_me_sub_active': 'আপনার নিকটবর্তী শপগুলো ক্রমানুসারে দেখানো হচ্ছে।',
                // spare-parts
                'spare_parts_subtitle': 'যাচাইকৃত ওয়ার্কশপ থেকে আসল স্পেয়ার পার্টস ও নির্ভুল মেরামত সরঞ্জাম।',
                'search_parts_btn': 'পার্টস খুঁজুন',
                'deliver_to': 'ডেলিভারি ঠিকানা:',
                'change_dropdown': 'পরিবর্তন ▾',
                'catalog_label': 'ক্যাটালগ:',
                // requests
                'my_repair_requests': 'আমার মেরামত অর্ডার',
                'post_device_request_heading': 'ইলেকট্রনিক ডিভাইস মেরামতের অর্ডার দিন',
                'post_device_request_sub': 'যাচাইকৃত ওয়ার্কশপ থেকে মেরামতের কোটেশন পেতে আপনার ডিভাইসের সমস্যা জমা দিন।',
                'unsure_device': 'আপনার ডিভাইসের সমস্যা সম্পর্কে নিশ্চিত নন?',
                'unsure_device_sub': 'আমাদের এআই অ্যাসিস্ট্যান্ট থেকে দ্রুত সমস্যার আনুমানিক ধারণা নিন।',
                'open_ai_consultant': 'এআই পরামর্শদাতা খুলুন',
                'device_category': 'ডিভাইস ক্যাটাগরি *',
                'brand_name': 'ব্র্যান্ড নাম *',
                'model_name': 'মডেল নাম / নম্বর *',
                'release_year': 'মুক্তির / কেনার বছর',
                'screen_chipset': 'স্ক্রিন সাইজ / চিপসেট',
                'problem_category': 'প্রধান সমস্যা ক্যাটাগরি *',
                'issue_headline': 'সমস্যার শিরোনাম *',
                'detailed_symptoms': 'বিস্তারিত লক্ষণ ও ডিভাইসের ইতিহাস *',
                'upload_device_photos': 'ডিভাইসের ছবি আপলোড করুন (ঐচ্ছিক)',
                'pickup_logistics_kicker': 'পিকআপ লোকেশন ও লজিস্টিক্স',
                'rider_pickup': 'রাইডার কোথা থেকে ডিভাইস নেবে?',
                'pin_interactive_map': 'ইন্টার্যাক্টিভ ম্যাপে পিন',
                'use_map_location': 'ম্যাপ লোকেশন ব্যবহার',
                'manual_entry': 'সরাসরি লিখুন',
                'saved_profile': 'প্রোফাইল ঠিকানা',
                'logistics_mode': 'আপনি কীভাবে ডিভাইস জমা দেবেন? *',
                'opt_pickup_dropoff': 'রাইডার ডোরস্টেপ পিকআপ ও ফিরত (OTP যাচাইকৃত)',
                'opt_walk_in': 'সরাসরি শপে গিয়ে জমা দিন (মেরামত-এ পেমেন্ট, ৳০ ডেলিভারি)',
                'opt_home_visit': 'টেকনিশিয়ান অন-সাইট ডায়াগনস্টিক',
                'area_pickup': 'এলাকা / পাড়া *',
                'contact_phone': 'যোগাযোগ নম্বর *',
                'pickup_address': 'পূর্ণ পিকআপ / ডেলিভারি ঠিকানা',
                'estimated_budget': 'আনুমানিক বাজেট (৳)',
                'cancel_return': 'বাতিল ও ফিরে যান',
                'publish_request_btn': 'বিডিং মার্কেটপ্লেসে অর্ডার প্রকাশ করুন →',
                // catalog
                'fixed_price_packages_heading': 'নির্ধারিত মূল্যের মেরামত প্যাকেজ',
                'warranty_protected': 'ওয়ারেন্টি সুরক্ষিত',
                'all_categories': 'সব ক্যাটাগরি',
                'any_budget': 'যেকোনো বাজেট',
                'most_popular': 'সর্বাধিক জনপ্রিয়',
                'price_low_high': 'দাম: কম থেকে বেশি',
                'price_high_low': 'দাম: বেশি থেকে কম',
                'apply_filters': 'ফিল্টার প্রয়োগ',
                'fixed_price': 'নির্ধারিত দাম',
                'included_in_package': 'প্যাকেজে অন্তর্ভুক্ত:',
                'select_workshop': 'ওয়ার্কশপ নির্বাচন',
                'add_to_cart': 'কার্টে যোগ করুন',
                'no_packages_found': 'আপনার ফিল্টারে কোনো প্যাকেজ পাওয়া যায়নি।',
                'view_all_packages': 'সব প্যাকেজ দেখুন',
                // cart & checkout
                'cart_label': 'কার্ট',
                'your_service_cart': 'আপনার সার্ভিস কার্ট',
                'add_spare_parts_btn': '+ স্পেয়ার পার্টস যোগ',
                'add_packages_btn': '+ প্যাকেজ যোগ',
                'cart_empty': 'আপনার কার্ট খালি',
                'selected_workshop': 'নির্বাচিত ওয়ার্কশপ',
                'nearest_verified_workshop': 'নিকটস্থ যাচাইকৃত ওয়ার্কশপ',
                'verified_partner': 'যাচাইকৃত পার্টনার',
                'featured_badge': 'ফিচার্ড',
                'how_serviced_label': '১. কীভাবে ডিভাইসটি মেরামত করাতে চান? *',
                'courier_pickup_return': 'কুরিয়ার পিকআপ ও ফিরত',
                'inshop_walkin_repair': 'সরাসরি শপে মেরামত (Walk-In)',
                'schedule_later': 'পরে সময় নির্ধারণ করুন',
                'select_datetime': 'পছন্দের তারিখ ও সময় বেছে নিন',
                'regular_courier': 'সাধারণ কুরিয়ার',
                'express_courier': 'এক্সপ্রেস কুরিয়ার',
                'priority_dispatch': 'অগ্রাধিকারভিত্তিক দ্রুত ডিসপ্যাচ',
                'pickup_area': 'পিকআপ এলাকা',
                'pickup_address_req': 'পিকআপ ঠিকানা *',
                'pickup_street_address_req': 'পিকআপ রাস্তার ঠিকানা *',
                'map_pin': 'ম্যাপ পিন',
                'device_notes_optional': 'ডিভাইস মডেল ও নোট (ঐচ্ছিক)',
                'order_summary': 'অর্ডার সারসংক্ষেপ',
                'checkout_payment': 'চেকআউট ও পেমেন্ট',
                'promo_code': 'প্রোমো / ভাউচার কোড',
                'apply_btn': 'প্রয়োগ',
                'buyer_protection_fee': 'সার্ভিস ও ক্রেতা সুরক্ষা ফি',
                'total_payable': 'মোট প্রদেয়',
                'total_label': 'মোট',
                'payment_method': 'পেমেন্ট পদ্ধতি',
                'ssl_online_payment': 'SSLCommerz অনলাইন পেমেন্ট (সব মাধ্যম)',
                'bkash_online_payment': 'বিকাশ অনলাইন পেমেন্ট',
                'nagad_online_payment': 'নগদ অনলাইন পেমেন্ট',
                'confirm_booking': 'নিশ্চিত করুন',
                'back_to_cart': '← কার্টে ফিরে যান',
                'booking_checkout': 'বুকিং চেকআউট',
                'booking_checkout_sub': 'ডেলিভারি ধরন, সময়সূচি ও পেমেন্ট নিশ্চিত করুন।',
                'workshop_pickup_details': 'ওয়ার্কশপ ও পিকআপ বিবরণ',
                'fulfillment_option_req': 'সার্ভিস গ্রহণের ধরন *',
                'courier_tier_label': 'কুরিয়ার ধরন *',
                'preferred_datetime_req': 'পছন্দের তারিখ ও সময় *',
                // ai-consultant
                'ai_consultant': 'মিস্ত্রি এআই',
                'ai_hw_consultant': 'মিস্ত্রি এআই ডায়াগনস্টিক পরামর্শদাতা',
                'ai_consultant_sub': 'ওয়ার্কশপ বুক করার আগেই তাৎক্ষণিক লক্ষণ বিশ্লেষণ, সমস্যা নির্ণয় এবং প্রাথমিক মেরামত নির্দেশনা।',
                'ai_active': 'মিস্ত্রি এআই সক্রিয়',
                'device_category_label': 'ডিভাইস ক্যাটাগরি:',
                'post_repair_request_arrow': 'মেরামত অর্ডার দিন →',
                'analyzing_symptoms': 'ডিভাইসের লক্ষণ বিশ্লেষণ করা হচ্ছে...',
                'quick_prompts': 'দ্রুত সমস্যা প্রম্পট',
                'diagnostic_tips': 'ডায়াগনস্টিক টিপস'
            };
            var ph = {
                'search_header_placeholder': 'স্পেয়ার পার্টস, ওয়ার্কশপ বা নির্ধারিত প্যাকেজ খুঁজুন...',
                'search_parts_placeholder': 'ডিসপ্লে, ব্যাটারি, ল্যাপটপ কিবোর্ড, এসএসডি, মডেল খুঁজুন...',
                'search_packages_placeholder': 'ওএস সেটআপ, ক্লিনিং, টিউন-আপ খুঁজুন...',
                'ai_input_placeholder': 'আপনার ডিভাইসের সমস্যা লিখুন (যেমন: ম্যাকবুক চালু হয় কিন্তু স্ক্রিন কালো)...'
            };

            function apply(lang) {
                try {
                    lang = lang || localStorage.getItem('meramot_lang') || 'en';
                } catch (e) {
                    lang = lang || 'en';
                }
                document.querySelectorAll('[data-i18n]').forEach(function (el) {
                    if (el.dataset.i18nOriginal === undefined) {
                        el.dataset.i18nOriginal = el.textContent;
                    }
                    var key = el.getAttribute('data-i18n');
                    el.textContent = (lang === 'bn' && bn[key]) ? bn[key] : el.dataset.i18nOriginal;
                });
                document.querySelectorAll('[data-i18n-placeholder]').forEach(function (el) {
                    if (el.dataset.i18nPlaceholderOriginal === undefined) {
                        el.dataset.i18nPlaceholderOriginal = el.getAttribute('placeholder') || '';
                    }
                    var pKey = el.getAttribute('data-i18n-placeholder');
                    el.setAttribute('placeholder', (lang === 'bn' && ph[pKey]) ? ph[pKey] : el.dataset.i18nPlaceholderOriginal);
                });
                document.documentElement.lang = (lang === 'bn') ? 'bn' : 'en';
            }

            function t(key, fallback) {
                var lang = 'en';
                try {
                    lang = localStorage.getItem('meramot_lang') || 'en';
                } catch (e) {}
                return (lang === 'bn' && bn[key]) ? bn[key] : (fallback || key);
            }

            return { apply: apply, t: t };
        })();

        window.MeramotI18n.apply();
        document.addEventListener('DOMContentLoaded', function () { window.MeramotI18n.apply(); });
        window.addEventListener('meramot-softnav-complete', function () { window.MeramotI18n.apply(); });
        window.addEventListener('meramot:region-updated', function () { window.MeramotI18n.apply(); });
    </script>

    @php
        $initialMistriStatus = app(\App\Services\GeminiHydrogenService::class)->getAiStatus();
        $currentFloatingPath = '/' . ltrim((string) request()->path(), '/');
        $floatingAllowed = request()->is('/')
            || request()->routeIs('about')
            || str_starts_with($currentFloatingPath, '/about')
            || str_starts_with($currentFloatingPath, '/shops')
            || str_starts_with($currentFloatingPath, '/spare-parts')
            || str_starts_with($currentFloatingPath, '/packages')
            || str_starts_with($currentFloatingPath, '/cart')
            || str_starts_with($currentFloatingPath, '/orders')
            || str_starts_with($currentFloatingPath, '/requests')
            || str_starts_with($currentFloatingPath, '/profile')
            || str_starts_with($currentFloatingPath, '/checkout');
        $floatingBlocked = str_starts_with($currentFloatingPath, '/ai-consultant')
            || str_starts_with($currentFloatingPath, '/login')
            || str_starts_with($currentFloatingPath, '/register')
            || str_starts_with($currentFloatingPath, '/admin')
            || str_starts_with($currentFloatingPath, '/vendor')
            || str_starts_with($currentFloatingPath, '/delivery');
    @endphp
    <script>
        window.__MISTRI_AI_INITIAL_STATUS__ = @json($initialMistriStatus);
        window.meramotFormatAiEta = function (resetAtIso) {
            if (!resetAtIso) {
                return { remainingSeconds: 0, etaText: '', localTime: '' };
            }
            const targetMs = Date.parse(resetAtIso);
            if (!Number.isFinite(targetMs)) {
                return { remainingSeconds: 0, etaText: '', localTime: '' };
            }
            const remaining = Math.max(0, Math.ceil((targetMs - Date.now()) / 1000));
            const localTime = new Date(targetMs).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
            if (remaining <= 0) {
                return { remainingSeconds: 0, etaText: '', localTime };
            }
            let etaText = remaining + 's';
            if (remaining >= 60) {
                const totalMins = Math.floor(remaining / 60);
                const remSecs = remaining % 60;
                if (totalMins < 10 && remSecs > 0) {
                    etaText = totalMins + 'm ' + remSecs + 's';
                } else if (totalMins < 60) {
                    etaText = totalMins + ' min';
                } else {
                    const hrs = Math.floor(totalMins / 60);
                    const mins = totalMins % 60;
                    etaText = mins > 0 ? (hrs + 'h ' + mins + 'm') : (hrs + 'h');
                }
            }
            return { remainingSeconds: remaining, etaText, localTime };
        };
    </script>
    @if($floatingAllowed && !$floatingBlocked)
        <script>
            window.meramotFloatingLauncher = function () {
                const initSt = window.__MISTRI_AI_INITIAL_STATUS__ || { online: true };
                return {
                    x: 0,
                    y: 0,
                    mounted: false,
                    dragging: false,
                    moved: false,
                    startX: 0,
                    startY: 0,
                    origX: 0,
                    origY: 0,
                    margin: 16,
                    aiOnline: initSt.online !== false,
                    aiResetAt: initSt.reset_at || null,
                    aiEta: initSt.eta_text || '',
                    statusTimer: null,
                    btnSize() {
                        return window.innerWidth < 640 ? { w: 58, h: 58 } : { w: 204, h: 60 };
                    },
                    clamp(val, min, max) {
                        return Math.min(Math.max(val, min), Math.max(min, max));
                    },
                    syncStatus(online, resetAt = null, etaFallback = '') {
                        this.aiOnline = Boolean(online);
                        this.aiResetAt = this.aiOnline ? null : (resetAt || null);
                        if (!this.aiOnline && this.aiResetAt) {
                            const fmt = window.meramotFormatAiEta(this.aiResetAt);
                            this.aiEta = fmt.etaText || etaFallback || 'soon';
                            this.startStatusTicker();
                        } else if (!this.aiOnline) {
                            this.aiEta = etaFallback || '';
                        } else {
                            this.aiEta = '';
                            this.stopStatusTicker();
                        }
                    },
                    startStatusTicker() {
                        this.stopStatusTicker();
                        this.statusTimer = setInterval(async () => {
                            if (!this.aiResetAt) {
                                this.stopStatusTicker();
                                return;
                            }
                            const fmt = window.meramotFormatAiEta(this.aiResetAt);
                            if (fmt.remainingSeconds > 0) {
                                this.aiEta = fmt.etaText;
                                return;
                            }
                            this.stopStatusTicker();
                            try {
                                const res = await fetch('/api/ai/status', { headers: { 'Accept': 'application/json' } });
                                const st = await res.json().catch(() => ({ online: true }));
                                if (st.online !== false) {
                                    this.syncStatus(true);
                                    window.dispatchEvent(new CustomEvent('meramot-ai-online'));
                                } else {
                                    this.syncStatus(false, st.reset_at || null, st.eta_text || '');
                                }
                            } catch (e) {
                                this.syncStatus(true);
                            }
                        }, 1000);
                    },
                    stopStatusTicker() {
                        if (this.statusTimer) {
                            clearInterval(this.statusTimer);
                            this.statusTimer = null;
                        }
                    },
                    bottomMargin() {
                        const hasBottomNav = document.getElementById('meramot-mobile-bottom-nav') && window.innerWidth < 768;
                        return hasBottomNav ? 72 : this.margin;
                    },
                    init() {
                        if (!this.aiOnline && this.aiResetAt) {
                            this.startStatusTicker();
                        }
                        const size = this.btnSize();
                        const bMargin = this.bottomMargin();
                        try {
                            const saved = localStorage.getItem('meramot-ai-chat-position');
                            if (saved) {
                                const p = JSON.parse(saved);
                                if (typeof p.x === 'number' && typeof p.y === 'number') {
                                    this.x = this.clamp(p.x, this.margin, window.innerWidth - size.w - this.margin);
                                    this.y = this.clamp(p.y, this.margin, window.innerHeight - size.h - bMargin);
                                    this.mounted = true;
                                }
                            }
                        } catch (e) {}
                        if (!this.mounted) {
                            this.x = Math.max(this.margin, window.innerWidth - size.w - this.margin);
                            this.y = Math.max(this.margin, window.innerHeight - size.h - bMargin);
                            this.mounted = true;
                        }
                        window.addEventListener('resize', () => {
                            const s = this.btnSize();
                            const bm = this.bottomMargin();
                            this.x = this.clamp(this.x, this.margin, window.innerWidth - s.w - this.margin);
                            this.y = this.clamp(this.y, this.margin, window.innerHeight - s.h - bm);
                        });
                        window.addEventListener('mousemove', (e) => {
                            if (!this.dragging) return;
                            this.moveTo(e.clientX, e.clientY);
                        });
                        window.addEventListener('mouseup', () => this.stopDrag());
                        window.addEventListener('touchmove', (e) => {
                            if (!this.dragging || !e.touches.length) return;
                            this.moveTo(e.touches[0].clientX, e.touches[0].clientY);
                        }, { passive: true });
                        window.addEventListener('touchend', () => this.stopDrag());
                    },
                    startDrag(cx, cy) {
                        this.dragging = true;
                        this.moved = false;
                        this.startX = cx;
                        this.startY = cy;
                        this.origX = this.x;
                        this.origY = this.y;
                    },
                    moveTo(cx, cy) {
                        if (Math.abs(cx - this.startX) > 4 || Math.abs(cy - this.startY) > 4) {
                            this.moved = true;
                        }
                        const s = this.btnSize();
                        this.x = this.clamp(this.origX + (cx - this.startX), this.margin, window.innerWidth - s.w - this.margin);
                        this.y = this.clamp(this.origY + (cy - this.startY), this.margin, window.innerHeight - s.h - this.margin);
                    },
                    stopDrag() {
                        if (!this.dragging) return;
                        this.dragging = false;
                        try {
                            localStorage.setItem('meramot-ai-chat-position', JSON.stringify({ x: this.x, y: this.y }));
                        } catch (e) {}
                    }
                };
            };
        </script>
        <div
            x-data="meramotFloatingLauncher()"
            @meramot-ai-quota-error.window="syncStatus(false, $event.detail?.reset_at || null, $event.detail?.eta_text || '')"
            @meramot-ai-online.window="syncStatus(true)"
            x-show="mounted"
            x-cloak
            class="fixed z-[90]"
            :style="`left: ${x}px; top: ${y}px;`"
        >
            <a
                href="/ai-consultant/chat"
                aria-label="Open Mistri AI"
                draggable="false"
                @click="if (moved) { $event.preventDefault(); moved = false; }"
                @mousedown="if ($event.button === 0) startDrag($event.clientX, $event.clientY)"
                @touchstart="if ($event.touches.length) startDrag($event.touches[0].clientX, $event.touches[0].clientY)"
                :class="dragging ? 'cursor-grabbing select-none scale-[0.98]' : 'cursor-grab hover:-translate-y-1'"
                class="group flex items-center gap-2.5 sm:gap-3 rounded-full bg-white/95 dark:bg-gradient-to-r dark:from-[#4ade80] dark:via-[#6ee787] dark:to-[#9ef09a] backdrop-blur-md text-[var(--foreground)] dark:text-[#071a0e] p-1.5 sm:pl-2 sm:pr-4 sm:py-1.5 border border-[var(--accent-dark)]/25 dark:border-[#86efac]/45 shadow-[0_8px_20px_-8px_rgba(18,52,35,0.28)] dark:shadow-[0_6px_14px_-6px_rgba(74,222,128,0.22),0_4px_12px_rgba(0,0,0,0.45)] hover:shadow-[0_12px_24px_-8px_rgba(18,52,35,0.34)] dark:hover:shadow-[0_10px_20px_-6px_rgba(74,222,128,0.32),0_6px_16px_rgba(0,0,0,0.5)] hover:border-[var(--accent-dark)]/50 dark:hover:brightness-105 transition-all duration-200"
            >
                <div class="relative flex h-11 w-11 items-center justify-center rounded-full bg-gradient-to-br from-[#e7f8ec] to-[#d0f0da] dark:bg-none dark:bg-[#0d2215] ring-1 ring-[var(--accent-dark)]/15 dark:ring-[#071a0e]/25 shadow-inner shrink-0">
                    <img src="/images/mistri-ai-avatar.png" alt="Mistri AI" draggable="false" class="h-9 w-9 object-contain transition-transform duration-200 group-hover:scale-110 group-hover:-rotate-3">
                    <span
                        :class="aiOnline ? 'bg-emerald-500 dark:bg-[#4ade80]' : 'bg-rose-500'"
                        class="absolute bottom-0 right-0 h-2.5 w-2.5 rounded-full ring-2 ring-white dark:ring-[#0d2215] transition-colors"
                    ></span>
                </div>
                <div class="hidden sm:block text-left">
                    <p class="text-[13px] font-bold tracking-tight leading-none text-[var(--foreground)] dark:text-[#071a0e]">Mistri AI</p>
                    <p
                        class="text-[10.5px] font-medium dark:font-semibold leading-none mt-1 transition-colors"
                        :class="aiOnline ? 'text-[var(--muted-foreground)] dark:text-[#0c2e19]' : 'text-rose-700 dark:text-[#7f1d1d]'"
                        x-text="aiOnline ? 'Repair Assistant' : (aiEta ? ('Back in ' + aiEta) : 'Temporarily Offline')"
                    >Repair Assistant</p>
                </div>
                <i class="hidden sm:inline-flex fa-solid fa-chevron-right text-[10px] text-[var(--accent-dark)]/60 dark:text-[#071a0e]/75 transition-transform duration-200 group-hover:translate-x-0.5 group-hover:text-[var(--accent-dark)] dark:group-hover:text-[#071a0e]"></i>
            </a>
        </div>
    @endif

    {{-- Global Daily AI Quota Exceeded (HTTP 429) Pop-Up Modal --}}
    <script>
        window.meramotAiQuotaModal = function () {
            const initSt = window.__MISTRI_AI_INITIAL_STATUS__ || {};
            return {
                open: @json((bool) session('ai_quota_exceeded')),
                message: @json(session('ai_quota_exceeded') ?: 'Daily AI quota limit reached (HTTP 429) on Google Gemini Free Tier. Please try again after the reset or configure a fresh AI Studio key.'),
                feature: 'Mistri AI',
                resetAt: initSt.reset_at || null,
                countdownText: initSt.eta_text || '',
                localResetText: '',
                timerId: null,
                lastShownAt: 0,
                init() {
                    if (this.resetAt) this.refreshCountdown();
                    window.MeramotShowAiQuotaModal = (detail = {}) => {
                        this.show(detail);
                    };
                },
                refreshCountdown() {
                    if (this.timerId) {
                        clearInterval(this.timerId);
                        this.timerId = null;
                    }
                    const tick = () => {
                        if (!this.resetAt || !window.meramotFormatAiEta) {
                            this.countdownText = '';
                            this.localResetText = '';
                            return false;
                        }
                        const fmt = window.meramotFormatAiEta(this.resetAt);
                        this.countdownText = fmt.etaText;
                        this.localResetText = fmt.localTime;
                        return fmt.remainingSeconds > 0;
                    };
                    if (tick()) {
                        this.timerId = setInterval(() => {
                            if (!tick() && this.timerId) {
                                clearInterval(this.timerId);
                                this.timerId = null;
                            }
                        }, 1000);
                    }
                },
                show(detail = {}) {
                    const now = Date.now();
                    const isExplicitClick = Boolean(detail.force);
                    if (!isExplicitClick && this.open) return;
                    if (!isExplicitClick && this.lastShownAt && (now - this.lastShownAt) < 10000) return;

                    if (detail.message) this.message = String(detail.message);
                    if (detail.feature) this.feature = String(detail.feature);
                    if (detail.reset_at) {
                        this.resetAt = String(detail.reset_at);
                        this.refreshCountdown();
                    } else if (detail.retry_after_seconds) {
                        this.resetAt = new Date(Date.now() + Number(detail.retry_after_seconds) * 1000).toISOString();
                        this.refreshCountdown();
                    }
                    this.open = true;
                    this.lastShownAt = now;
                },
                close() {
                    this.open = false;
                }
            };
        };
    </script>
    <div
        id="meramot-ai-quota-modal"
        x-data="meramotAiQuotaModal()"
        @meramot-ai-quota-error.window="show($event.detail || {})"
        @keydown.escape.window="if (open) close()"
        x-show="open"
        x-cloak
        x-transition.opacity.duration.200ms
        role="dialog"
        aria-modal="true"
        aria-labelledby="ai-quota-modal-title"
        class="fixed inset-0 z-[120] flex items-center justify-center p-4 bg-black/70 backdrop-blur-sm"
    >
        <div
            @click.away="close()"
            class="w-full max-w-md rounded-[22px] border border-amber-300/40 bg-white dark:bg-[var(--card)] text-[var(--foreground)] shadow-2xl overflow-hidden"
        >
            <div class="bg-gradient-to-r from-amber-500 via-orange-500 to-rose-500 px-5 py-4 text-white flex items-start justify-between gap-3">
                <div class="flex items-center gap-3">
                    <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-white/20 ring-1 ring-white/30">
                        <i class="fa-solid fa-gauge-high text-lg"></i>
                    </div>
                    <div>
                        <p class="text-[11px] font-bold uppercase tracking-wider text-white/85">HTTP 429 • RESOURCE_EXHAUSTED</p>
                        <h3 id="ai-quota-modal-title" class="text-base font-extrabold leading-tight">Daily AI Quota Reached</h3>
                    </div>
                </div>
                <button
                    type="button"
                    @click="close()"
                    aria-label="Close quota alert"
                    class="rounded-md p-1.5 text-white/85 hover:text-white hover:bg-white/15 transition"
                >
                    <i class="fa-solid fa-xmark text-base"></i>
                </button>
            </div>

            <div class="p-5 space-y-4">
                <div class="rounded-lg border border-amber-200 dark:border-amber-800/60 bg-amber-50/90 dark:bg-amber-950/40 p-3.5 text-sm leading-relaxed text-amber-950 dark:text-amber-100 space-y-2">
                    <p class="font-semibold" x-text="`${feature} could not reach Gemini AI:`"></p>
                    <p x-text="message"></p>
                    <div
                        x-show="countdownText"
                        x-cloak
                        class="inline-flex items-center gap-2 rounded-md border border-amber-300/70 bg-white/80 dark:bg-[var(--mint-100)] px-2.5 py-1 text-xs font-bold text-amber-900 dark:text-amber-200"
                    >
                        <i class="fa-regular fa-clock"></i>
                        <span x-text="`Mistri AI will be back in ${countdownText}` + (localResetText ? ` (~${localResetText})` : '')"></span>
                    </div>
                </div>

                <ul class="text-xs text-[var(--muted-foreground)] space-y-1.5 list-disc pl-4">
                    <li>Google AI Studio Free Tier daily request quotas reset at <strong>Midnight Pacific Time</strong>.</li>
                    <li>Automatic hardware triage &amp; catalog fallbacks continue keeping core booking flows usable while Gemini is throttled.</li>
                    <li>To restore Gemini AI requests immediately, configure a fresh API key under a Google Cloud project and update <code class="px-1 py-0.5 rounded bg-[var(--mint-100)] font-mono text-[11px] text-[var(--foreground)]">GEMINI_API_KEY</code>.</li>
                </ul>

                <div class="flex flex-col-reverse sm:flex-row sm:items-center sm:justify-end gap-2.5 pt-1">
                    <a
                        href="https://aistudio.google.com/rate-limit"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="meramot-btn-secondary py-2"
                    >
                        <i class="fa-solid fa-arrow-up-right-from-square text-[11px]"></i>
                        View AI Studio Rate Limits
                    </a>
                    <button
                        type="button"
                        @click="close()"
                        class="inline-flex items-center justify-center rounded-full bg-amber-600 hover:bg-amber-700 px-5 py-2 text-xs font-bold text-white shadow-sm transition"
                    >
                        Got It, Continue
                    </button>
                </div>
            </div>
        </div>
    </div>
    @include('partials.sandbox-demo-hud')
</body>
</html>
