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
    <meta name="description" content="@yield('meta_description', 'Meramot (মেরামত) — Verified electronic repair workshops, doorstep courier pickup, spare parts with installation, fixed-price packages, and Mistri AI diagnostics across Bangladesh.')">
    <title>@yield('title', 'Meramot (মেরামত) — Digital Electronic Repair Marketplace')</title>
    <link rel="icon" type="image/svg+xml" href="/favicon.svg?v=2">
    <link rel="shortcut icon" type="image/svg+xml" href="/favicon.svg?v=2">
    <link rel="apple-touch-icon" href="/favicon.svg?v=2">

    <!-- Zero-Flicker Theme, Language & Low-End Hardware Initializer (Applies at Frame 0) -->
    <script>
        try {
            if (localStorage.getItem('meramot_theme') === 'dark') {
                document.documentElement.classList.add('dark');
                document.getElementById('meramot-theme-color')?.setAttribute('content', '#0f1512');
            }
            window.meramotEnsureBnFont = function () {
                if (document.getElementById('meramot-bn-font')) return;
                var l = document.createElement('link');
                l.id = 'meramot-bn-font';
                l.rel = 'stylesheet';
                l.href = 'https://fonts.googleapis.com/css2?family=Hind+Siliguri:wght@400;500;600;700&display=swap';
                document.head.appendChild(l);
            };
            window.meramotApplyFaSwap = function () {
                if (document.getElementById('meramot-fa-swap')) return;
                var s = document.createElement('style');
                s.id = 'meramot-fa-swap';
                s.textContent = '@font-face{font-family:"Font Awesome 6 Free";font-style:normal;font-weight:900;font-display:swap;src:url("https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/webfonts/fa-solid-900.woff2") format("woff2")}'
                    + '@font-face{font-family:"Font Awesome 6 Free";font-style:normal;font-weight:400;font-display:swap;src:url("https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/webfonts/fa-regular-400.woff2") format("woff2")}'
                    + '@font-face{font-family:"Font Awesome 6 Brands";font-style:normal;font-weight:400;font-display:swap;src:url("https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/webfonts/fa-brands-400.woff2") format("woff2")}';
                document.head.appendChild(s);
            };
            if (localStorage.getItem('meramot_lang') === 'bn') {
                document.documentElement.lang = 'bn';
                window.meramotEnsureBnFont();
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
    
    <!-- Non-blocking Crisp E-Commerce Typography (Inter on EN; Hind Siliguri loaded lazily on BN) -->
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" media="print" onload="this.media='all'">
    <noscript><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap"></noscript>

    <!-- Local Compiled Tailwind Styles & FontAwesome Icons (No Runtime Tailwind JIT) -->
    @php
        $cssAssetVer = @filemtime(base_path('../frontend/src/styles/compiled.css')) ?: 1;
        $shellCssVer = @filemtime(base_path('../frontend/src/styles/app-shell.css')) ?: 1;
        $shellJsVer = @filemtime(base_path('../frontend/js/app-shell.js')) ?: 1;
        $i18nJsVer = @filemtime(base_path('../frontend/js/i18n-bn.js')) ?: 1;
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
    <link rel="stylesheet" href="/styles/app-shell.css?v={{ $shellCssVer }}">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" media="print" onload="this.media='all';window.meramotApplyFaSwap && window.meramotApplyFaSwap()">
    <noscript><link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css"></noscript>

    <!-- Externalized App Shell JS & Bengali Dictionary (Cached immutably; loaded before Alpine) -->
    <script defer src="/js/app-shell.js?v={{ $shellJsVer }}"></script>
    <script defer src="/js/i18n-bn.js?v={{ $i18nJsVer }}"></script>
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
    <link rel="preconnect" href="https://cdn.jsdelivr.net" crossorigin>
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.14.9/dist/cdn.min.js"></script>
    
    @php
        $isDevMode = \App\Services\SandboxDemoService::isDevModeEnabled();
        $canSeeDevControls = \App\Services\SandboxDemoService::canSeeDevControls(request());
        $navCartCount = count(session('cart', []));
    @endphp
    @if(!$isDevMode)
        <style>.dev-only-badge, .cse470-dev-badge { display: none !important; }</style>
    @endif
</head>
<body class="min-h-[100dvh] flex flex-col antialiased" x-data="meramotAppShell()"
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
            <div class="meramot-header-top-row relative z-40 flex items-center justify-between gap-3 md:grid md:grid-cols-[auto_minmax(0,1fr)_auto] md:items-center md:gap-3 lg:gap-4">
                
                <!-- Hamburger — mobile only -->
                <button
                    type="button"
                    @click="mobileMenuOpen = !mobileMenuOpen"
                    class="flex h-[43px] w-[43px] shrink-0 items-center justify-center rounded-[10px] border border-[var(--tile-border-idle)] bg-[var(--card)] dark:bg-[var(--mint-200)] text-lg text-[var(--foreground)] shadow-sm transition hover:border-[var(--accent-dark)] md:hidden"
                    aria-label="Toggle navigation menu"
                >
                    <span x-text="mobileMenuOpen ? '✕' : '☰'">☰</span>
                </button>

                <!-- Brand Logo (Centered on mobile, left-aligned on desktop) -->
                <div class="flex flex-1 justify-center md:justify-start">
                    <a href="/" class="inline-flex items-center">
                        <picture>
                            <source srcset="/images/meramot-logo.webp" type="image/webp">
                            <img
                                src="/images/meramot.svg"
                                alt="Meramot Logo"
                                width="180"
                                height="98"
                                decoding="async"
                                fetchpriority="high"
                                class="h-[4.62rem] w-auto object-contain md:h-[5.1975rem] lg:h-[6.3525rem]"
                            />
                        </picture>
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
                                    @keydown.escape.window="userMenuOpen = false"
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
                                        <a href="/admin/moderation" class="block rounded-lg px-4 py-2.5 text-[var(--foreground)] transition hover:bg-[var(--mint-50)]">
                                            Moderation &amp; Disputes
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
                                @keydown.escape.window="langMenuOpen = false"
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
            <div class="relative z-30 mt-1 md:mt-0 md:hidden">
                <div class="relative flex items-center gap-2">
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
                          class="flex-1 min-w-0">
                        @if(request('lat') && request('lng'))
                            <input type="hidden" name="lat" value="{{ request('lat') }}">
                            <input type="hidden" name="lng" value="{{ request('lng') }}">
                        @endif
                        <div class="relative">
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
                                class="w-full rounded-full border border-[var(--border)] bg-white/90 dark:bg-[var(--mint-100)] py-2 pl-4 pr-20 text-[0.875rem] text-[var(--foreground)] shadow-sm outline-none placeholder:text-[var(--muted-foreground)] focus:border-[var(--tile-border-hover)]"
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
                        </div>
                        @include('partials.search-suggest-dropdown')
                    </form>
                </div>
            </div>

            <!-- ── Row 3: Category Tabs + Search (Desktop) ── -->
            <div class="relative z-20 mt-1 flex flex-col gap-2 md:mt-0 lg:flex-row lg:items-center lg:justify-between lg:gap-4">
                @php
                    $activeCategory = request('category', '');
                    $isSparePartsNav = request()->is('spare-parts*') || $activeCategory === 'SPARE_PARTS';
                @endphp
                <div class="flex items-center justify-between sm:justify-start gap-1.5 sm:gap-2 overflow-x-auto no-scrollbar whitespace-nowrap text-[12px] sm:text-[13px] font-medium text-[var(--foreground)] md:flex-nowrap md:shrink-0 md:items-center md:gap-2 md:text-[13.5px]">
                    <a
                        href="/shops?category=COURIER_PICKUP"
                        data-header-cat-tab
                        class="inline-flex items-center rounded-full px-3.5 py-1.5 transition {{ $activeCategory === 'COURIER_PICKUP' ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] font-semibold shadow-sm' : 'text-[var(--foreground)] hover:bg-[var(--card)] hover:text-[var(--tile-border-hover)]' }}"
                        data-i18n="nav_courier_pickup"
                    >
                        Courier Pickup
                    </a>
                    <a
                        href="/shops?category=IN_SHOP_REPAIR"
                        data-header-cat-tab
                        class="inline-flex items-center rounded-full px-3.5 py-1.5 transition {{ $activeCategory === 'IN_SHOP_REPAIR' ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] font-semibold shadow-sm' : 'text-[var(--foreground)] hover:bg-[var(--card)] hover:text-[var(--tile-border-hover)]' }}"
                        data-i18n="nav_inshop_repair"
                    >
                        In-shop Repair
                    </a>
                    <a
                        href="/spare-parts"
                        data-header-cat-tab
                        class="inline-flex items-center rounded-full px-3.5 py-1.5 transition {{ $isSparePartsNav ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] font-semibold shadow-sm' : 'text-[var(--foreground)] hover:bg-[var(--card)] hover:text-[var(--tile-border-hover)]' }}"
                        data-i18n="nav_spare_parts"
                    >
                        Spare Parts
                    </a>
                    <a
                        href="/packages/catalog"
                        data-header-cat-tab
                        class="inline-flex items-center rounded-full px-3.5 py-1.5 transition {{ request()->is('packages*') ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] font-semibold shadow-sm' : 'text-[var(--foreground)] hover:bg-[var(--card)] hover:text-[var(--tile-border-hover)]' }}"
                        data-i18n="nav_fixed_packages"
                    >
                        Fixed Packages
                    </a>
                    <a
                        href="/about"
                        data-header-cat-tab
                        class="inline-flex items-center rounded-full px-3.5 py-1.5 transition {{ (request()->routeIs('about') || request()->is('about*')) ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] font-semibold shadow-sm' : 'text-[var(--foreground)] hover:bg-[var(--card)] hover:text-[var(--tile-border-hover)]' }}"
                    >
                        About Us
                    </a>
                </div>

                <form action="{{ $headerSearchAction }}"
                      method="GET"
                      x-data="meramotTypeahead(@js(request('q', '')), @js($headerScope))"
                      @click.outside="close()"
                      @submit="close()"
                      class="relative hidden w-full min-w-0 md:block meramot-header-search-form">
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
                    <picture>
                        <source srcset="/images/meramot-logo.webp" type="image/webp">
                        <img src="/images/meramot.svg" alt="Meramot" width="103" height="56" loading="lazy" decoding="async" class="h-14 w-auto object-contain">
                    </picture>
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
                    <a href="/admin/moderation" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]">
                        Moderation &amp; Disputes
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
                    <a href="/support" @click="mobileMenuOpen = false" class="block rounded-xl px-4 py-3 text-sm text-[var(--foreground)] hover:bg-[var(--mint-50)]" data-i18n="support_disputes">
                        Support &amp; Disputes
                    </a>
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
                    <picture>
                        <source srcset="/images/meramot-logo.webp" type="image/webp">
                        <img src="/images/meramot.svg" alt="Meramot" width="74" height="40" loading="lazy" decoding="async" class="h-9 sm:h-10 w-auto mb-2.5">
                    </picture>
                    <p class="leading-relaxed max-w-md text-[var(--muted-foreground)]" data-i18n="footer_tagline">
                        Bangladesh's premier digital electronics repair marketplace connecting device owners with vetted local workshops and tracked doorstep couriers.
                    </p>
                </div>
                <div class="col-span-1 lg:col-span-2">
                    <h2 class="font-bold text-[var(--foreground)] mb-2.5 uppercase tracking-wider text-[11px]" data-i18n="popular_services">Popular Services</h2>
                    <ul class="space-y-1">
                        <li><a href="/shops?q=screen" class="inline-block py-1 hover:text-[var(--foreground)] hover:underline transition" data-i18n="srv_screen">Screen Replacement</a></li>
                        <li><a href="/shops?q=battery" class="inline-block py-1 hover:text-[var(--foreground)] hover:underline transition" data-i18n="srv_battery">Battery Replacement</a></li>
                        <li><a href="/shops?q=motherboard" class="inline-block py-1 hover:text-[var(--foreground)] hover:underline transition" data-i18n="srv_logic_board">Logic Board Diagnostics</a></li>
                        <li><a href="/shops?q=keyboard" class="inline-block py-1 hover:text-[var(--foreground)] hover:underline transition" data-i18n="srv_keyboard_port">Keyboard &amp; Port Repair</a></li>
                    </ul>
                </div>
                <div class="col-span-1 lg:col-span-3">
                    <h2 class="font-bold text-[var(--foreground)] mb-2.5 uppercase tracking-wider text-[11px]" data-i18n="service_hubs">Service Hubs</h2>
                    <ul class="space-y-1">
                        <li><a href="/shops?area=Banani" class="inline-block py-1 hover:text-[var(--foreground)] hover:underline transition">Banani DOHS &amp; Road 11</a></li>
                        <li><a href="/shops?area=Gulshan" class="inline-block py-1 hover:text-[var(--foreground)] hover:underline transition">Gulshan 1 &amp; 2 Circle</a></li>
                        <li><a href="/shops?area=Dhanmondi" class="inline-block py-1 hover:text-[var(--foreground)] hover:underline transition">Dhanmondi &amp; Panthapath</a></li>
                        <li><a href="/shops?area=Uttara" class="inline-block py-1 hover:text-[var(--foreground)] hover:underline transition">Uttara Sector 3 &amp; 7</a></li>
                    </ul>
                </div>
                <div class="col-span-2 sm:col-span-1 lg:col-span-3">
                    @if($isDevMode)
                        <h2 class="font-bold text-[var(--foreground)] mb-2.5 uppercase tracking-wider text-[11px]">Academic Course Work</h2>
                        <p class="mb-1.5">CSE 470: Software Engineering (Section 06)</p>
                        <p>Faculty: <strong>Nazmul Islam [NZU]</strong></p>
                        <p class="mt-2 text-[10px] text-emerald-800 font-bold">Strict MVC Architecture • Laravel 10 • FastAPI Microservice • PostgreSQL</p>
                    @else
                        <h2 class="font-bold text-[var(--foreground)] mb-2.5 uppercase tracking-wider text-[11px]" data-i18n="customer_partner_hub">Customer &amp; Partner Hub</h2>
                        <ul class="grid grid-cols-2 sm:grid-cols-1 gap-x-4 gap-y-1">
                            @if(!$isAdminAuth && !$isVendorAuth && !$isRiderAuth && !$isBannedCustomer)
                                <li><a href="/requests/create" class="inline-block py-1 hover:text-[var(--foreground)] hover:underline transition" data-i18n="post_repair_request">Post Repair Request</a></li>
                            @endif
                            <li><a href="/ai-consultant/chat" class="inline-block py-1 hover:text-[var(--foreground)] hover:underline transition" data-i18n="ai_fault_diagnostics">AI Fault Diagnostics</a></li>
                            <li><a href="/packages/catalog" class="inline-block py-1 hover:text-[var(--foreground)] hover:underline transition" data-i18n="fixed_price_packages">Fixed-Price Packages</a></li>
                            <li><a href="{{ route('about') }}" class="inline-block py-1 hover:text-[var(--foreground)] hover:underline transition">About Us</a></li>
                            @if($isVendorAuth)
                                <li><a href="{{ $vendorWorkspaceUrl }}" class="inline-block py-1 font-semibold text-[var(--accent-dark)] hover:underline">{{ $vendorWorkspaceLabel }}</a></li>
                            @elseif($isRiderAuth)
                                <li><a href="/delivery" class="inline-block py-1 font-semibold text-[var(--accent-dark)] hover:underline">Rider Dashboard</a></li>
                            @elseif($isAdminAuth)
                                <li><a href="/admin" class="inline-block py-1 font-semibold text-[var(--accent-dark)] hover:underline">Admin Console</a></li>
                            @else
                                <li><a href="/vendor/apply" class="inline-block py-1 hover:text-[var(--foreground)] hover:underline transition" data-i18n="register_partner_shop">Register as Partner Shop</a></li>
                                <li><a href="{{ $isCustomerAuth ? '/delivery-agent/register' : '/delivery/login' }}" class="inline-block py-1 hover:text-[var(--foreground)] hover:underline transition">{{ $isCustomerAuth ? 'Become a Delivery Partner' : 'Delivery Partner Portal' }}</a></li>
                            @endif
                        </ul>
                    @endif
                </div>
            </div>
            <div class="border-t border-[var(--border)] pt-5 flex flex-col sm:flex-row items-center justify-between gap-3 text-[11px] text-center sm:text-left">
                <p>&copy; 2026 Meramot (মেরামত) Digital Marketplace. All rights reserved.</p>
                <div class="flex flex-wrap items-center justify-center sm:justify-end gap-x-4 gap-y-1">
                    <a href="/shops" class="inline-block py-1 hover:text-[var(--foreground)] hover:underline transition" data-i18n="explore_all_shops">Explore All Shops</a>
                    <a href="/spare-parts" class="inline-block py-1 hover:text-[var(--foreground)] hover:underline transition" data-i18n="spare_parts_market">Spare Parts Marketplace</a>
                    <a href="/packages/catalog" class="inline-block py-1 hover:text-[var(--foreground)] hover:underline transition" data-i18n="service_packages">Service Packages</a>
                    @if(!$isAdminAuth && !$isVendorAuth && !$isRiderAuth && !$isBannedCustomer)
                        <a href="/requests/create" class="inline-block py-1 hover:text-[var(--foreground)] hover:underline transition" data-i18n="request_repair_short">Request Repair</a>
                    @endif
                    <a href="/ai-consultant/chat" class="inline-block py-1 hover:text-[var(--foreground)] hover:underline transition" data-i18n="ai_diagnostics">AI Diagnostics</a>
                    <a href="{{ route('about') }}" class="inline-block py-1 hover:text-[var(--foreground)] hover:underline transition">About Us</a>
                    <a href="/support" class="inline-block py-1 hover:text-[var(--foreground)] hover:underline transition" data-i18n="support_disputes">Support &amp; Disputes</a>
                    <a href="/terms" class="inline-block py-1 hover:text-[var(--foreground)] hover:underline transition">Terms</a>
                    <a href="/privacy" class="inline-block py-1 hover:text-[var(--foreground)] hover:underline transition">Privacy</a>
                    @if($canSeeDevControls)
                        <a href="{{ request()->fullUrlWithQuery(['dev' => $isDevMode ? '0' : '1']) }}" class="inline-block py-1 text-[10px] text-[var(--muted-foreground)] opacity-40 hover:opacity-100 transition" title="Toggle developer presentation mode (Ctrl+Shift+D)">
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
             class="fixed bottom-0 inset-x-0 z-[75] md:hidden border-t border-[var(--border)] bg-[var(--card)]/85 backdrop-blur-xl shadow-[0_-6px_24px_-8px_rgba(15,32,20,0.22)] meramot-bottom-nav">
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
    @endif

    @if($canSeeDevControls)
    <script>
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
    </script>
    @endif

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
        window.__MISTRI_AI_QUOTA_OPEN__ = @json((bool) session('ai_quota_exceeded'));
        window.__MISTRI_AI_QUOTA_MESSAGE__ = @json(session('ai_quota_exceeded') ?: '');
    </script>
    @if($floatingAllowed && !$floatingBlocked)
        <div
            x-data="meramotFloatingLauncher()"
            @meramot-ai-quota-error.window="syncStatus(false, $event.detail?.reset_at || null, $event.detail?.eta_text || '')"
            @meramot-ai-online.window="syncStatus(true)"
            x-show="mounted"
            x-cloak
            class="fixed z-20"
            :style="{ left: x + 'px', top: y + 'px' }"
        >
            <a
                href="/ai-consultant/chat"
                aria-label="Mistri AI Repair Assistant"
                draggable="false"
                @click="if (moved) { $event.preventDefault(); moved = false; }"
                @mousedown="if ($event.button === 0) startDrag($event.clientX, $event.clientY)"
                @touchstart="if ($event.touches.length) startDrag($event.touches[0].clientX, $event.touches[0].clientY)"
                :class="dragging ? 'cursor-grabbing select-none scale-[0.98]' : 'cursor-grab hover:-translate-y-1'"
                class="group flex items-center gap-2.5 sm:gap-3 rounded-full bg-white/95 dark:bg-gradient-to-r dark:from-[#4ade80] dark:via-[#6ee787] dark:to-[#9ef09a] backdrop-blur-md text-[var(--foreground)] dark:text-[#071a0e] p-1.5 sm:pl-2 sm:pr-4 sm:py-1.5 border border-[var(--accent-dark)]/25 dark:border-[#86efac]/45 shadow-[0_8px_20px_-8px_rgba(18,52,35,0.28)] dark:shadow-[0_6px_14px_-6px_rgba(74,222,128,0.22),0_4px_12px_rgba(0,0,0,0.45)] hover:shadow-[0_12px_24px_-8px_rgba(18,52,35,0.34)] dark:hover:shadow-[0_10px_20px_-6px_rgba(74,222,128,0.32),0_6px_16px_rgba(0,0,0,0.5)] hover:border-[var(--accent-dark)]/50 dark:hover:brightness-105 transition-all duration-200"
            >
                <div class="relative flex h-11 w-11 items-center justify-center rounded-full bg-gradient-to-br from-[#e7f8ec] to-[#d0f0da] dark:bg-none dark:bg-[#0d2215] ring-1 ring-[var(--accent-dark)]/15 dark:ring-[#071a0e]/25 shadow-inner shrink-0">
                    <img src="/images/mistri-ai-avatar.png" alt="Mistri AI" width="36" height="36" loading="lazy" decoding="async" draggable="false" class="h-9 w-9 object-contain transition-transform duration-200 group-hover:scale-110 group-hover:-rotate-3">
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
                <span class="hidden sm:inline-flex items-center">
                    <i class="fa-solid fa-chevron-right text-[10px] text-[var(--accent-dark)]/60 dark:text-[#071a0e]/75 transition-transform duration-200 group-hover:translate-x-0.5 group-hover:text-[var(--accent-dark)] dark:group-hover:text-[#071a0e]"></i>
                </span>
            </a>
        </div>
    @endif

    {{-- Global Daily AI Quota Exceeded (HTTP 429) Pop-Up Modal --}}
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
