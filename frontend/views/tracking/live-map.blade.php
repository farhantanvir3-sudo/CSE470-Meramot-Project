{{--
=============================================================================
FEATURE R4: Live Delivery Agent GPS Location & Route Sharing
=============================================================================
Assigned Member: Md. Nafiul Islam [Student ID: 22299035]
Sprint: Sprint 3
Architectural Layer: View (Tracking/LiveMap)
Controller: TrackingController@showMap, liveTelemetry, pingLocation
=============================================================================
--}}
@extends('layouts.app')

@section('title', 'Courier GPS Tracking | Meramot')

@section('content')
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>

<div class="mx-auto max-w-6xl px-4 py-6 md:px-6 space-y-5">
    @if($notFoundId ?? null)
        <div class="meramot-panel p-8 text-center space-y-4">
            <div class="mx-auto h-14 w-14 rounded-lg bg-[var(--mint-100)] border border-[var(--border)] flex items-center justify-center text-[var(--accent-dark)]">
                <i class="fa-solid fa-location-crosshairs text-xl"></i>
            </div>
            <h1 class="text-xl sm:text-2xl font-bold text-[var(--foreground)]">Courier GPS Map</h1>
            <p class="text-xs text-[var(--muted-foreground)] max-w-md mx-auto leading-relaxed">
                Dispatch reference <span class="font-mono font-bold text-[var(--foreground)] tabular-nums">#{{ $notFoundId }}</span> has no active courier trip yet. Once a rider accepts your pickup or return leg, courier GPS coordinates and ETA appear here automatically.
            </p>
            <div class="flex flex-wrap justify-center gap-3 pt-2">
                <a href="/requests" class="meramot-btn-primary min-h-[40px] px-5 font-bold">
                    View My Orders
                </a>
                <a href="/" class="meramot-btn-secondary min-h-[40px] px-5 font-bold">
                    Back to Marketplace
                </a>
            </div>
        </div>
    @else
        @php
            $t = $telemetry;
            $isPurePartTracking = $repairRequest?->isPureSparePartOrder() ?? false;
            $tripPurpose = strtoupper((string) ($t['shipment_purpose'] ?? $job?->shipment_purpose ?? ''));
            $isPartsDeliveryLeg = $isPurePartTracking || $tripPurpose === 'PARTS_DELIVERY';
            $visibleOtpLabelText = $visibleOtpLabel ?? $visible_otp_label ?? null;
            $visibleOtpCodeVal = $visibleOtpCode ?? $visible_otp_code ?? null;
            $milestones = [
                ['key' => 'PENDING', 'label' => 'Pool Queued', 'icon' => 'fa-clock'],
                ['key' => 'DISPATCHED', 'label' => 'Rider Assigned', 'icon' => 'fa-motorcycle'],
                ['key' => 'PICKED_UP', 'label' => 'Picked Up', 'icon' => 'fa-box-open'],
                ['key' => 'IN_TRANSIT', 'label' => 'En Route', 'icon' => 'fa-route'],
                ['key' => 'DELIVERED', 'label' => 'Handover Verified', 'icon' => 'fa-circle-check'],
            ];
            $statusOrder = ['PENDING' => 0, 'SCHEDULED' => 1, 'DISPATCHED' => 1, 'PICKED_UP' => 2, 'IN_TRANSIT' => 3, 'DELIVERED' => 4];
            $initialStep = $statusOrder[$t['status']] ?? 0;
            $toCustomerLegLabel = $isPartsDeliveryLeg ? 'Store → Customer Parts Delivery' : 'Workshop → Customer Return';
        @endphp

        <div x-data="meramotLiveTrackingMap(@js($t), @js($statusOrder))" x-init="boot()" class="space-y-5">
            <!-- Header & Refresh Controls -->
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-[var(--border)] pb-4">
                <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-2 text-xs text-[var(--muted-foreground)] mb-1">
                        <a href="/" class="hover:underline">Home</a>
                        @if($repairRequest)
                            <span>/</span>
                            <a href="{{ route('requests.track', $repairRequest->id) }}" class="hover:underline font-semibold text-[var(--accent-dark)] tabular-nums">
                                Order #{{ $repairRequest->id }}
                            </a>
                        @endif
                        <span>/</span>
                        <span class="font-semibold text-[var(--foreground)]">Courier GPS Tracking</span>
                    </div>
                    <div class="flex flex-wrap items-center gap-2.5">
                        <h1 class="text-xl sm:text-2xl font-bold text-[var(--foreground)]">Courier GPS Tracking</h1>
                        <span class="inline-flex items-center gap-1.5 rounded-full border border-emerald-300 dark:border-emerald-700/50 bg-emerald-100 dark:bg-emerald-950/60 px-2.5 py-0.5 text-[10px] font-bold uppercase tracking-wider text-emerald-900 dark:text-emerald-200">
                            <span class="h-1.5 w-1.5 rounded-full bg-emerald-600 dark:bg-emerald-400"></span>
                            Tracking Active
                        </span>
                    </div>
                    <p class="text-xs text-[var(--muted-foreground)] mt-1">
                        Ref: <span class="font-mono font-bold text-[var(--foreground)] tabular-nums" x-text="state.tracking_code"></span>
                        • Leg: <span class="font-bold text-[var(--foreground)]" x-text="state.direction === 'TO_CUSTOMER' ? @js($toCustomerLegLabel) : 'Customer → Workshop Pickup'"></span>
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-2 shrink-0">
                    <button type="button" @click="toggleAutoRefresh()"
                            :class="autoRefresh ? 'meramot-btn-primary' : 'meramot-btn-secondary'"
                            class="min-h-[40px] font-bold tabular-nums">
                        <span class="h-2 w-2 rounded-full" :class="autoRefresh ? 'bg-emerald-200 dark:bg-emerald-950' : 'bg-slate-400'"></span>
                        <span x-text="autoRefresh ? 'Auto-refresh: 5s' : 'Auto-refresh Paused'"></span>
                    </button>
                    <button type="button" @click="pollNow()"
                            class="meramot-btn-secondary min-h-[40px] font-bold">
                        <i class="fa-solid fa-arrows-rotate" :class="loading ? 'fa-spin' : ''"></i> Refresh
                    </button>
                </div>
            </div>

            <!-- 5-Step Courier Milestone Progress Strip -->
            <div class="meramot-panel p-4 md:p-5">
                <div class="grid grid-cols-2 sm:grid-cols-5 gap-3 sm:gap-2 text-center">
                    @foreach($milestones as $idx => $ms)
                        <div class="flex flex-col items-center gap-1.5 min-w-0 {{ $loop->last ? 'col-span-2 sm:col-span-1' : '' }}">
                            <div :class="currentStep >= {{ $idx }} ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] shadow-sm' : 'bg-[var(--mint-100)] text-[var(--muted-foreground)] border border-[var(--border)]'"
                                 class="h-9 w-9 rounded-full flex items-center justify-center text-xs transition shrink-0">
                                <i class="fa-solid {{ $ms['icon'] }}"></i>
                            </div>
                            <span class="text-[11px] sm:text-xs font-bold leading-tight break-words"
                                  :class="currentStep >= {{ $idx }} ? 'text-[var(--foreground)]' : 'text-[var(--muted-foreground)]'">
                                {{ $ms['label'] }}
                            </span>
                        </div>
                    @endforeach
                </div>
            </div>

            <!-- Main Map + Telemetry Sidebar Grid -->
            <div class="grid grid-cols-1 lg:grid-cols-12 gap-5">
                <div class="lg:col-span-8 meramot-panel p-3 space-y-3">
                    <div class="relative z-10 overflow-hidden rounded-lg">
                        <div id="map" class="w-full h-[320px] sm:h-[420px] lg:h-[480px] rounded-lg bg-[var(--mint-100)] z-10"></div>

                        <!-- Floating ETA Pill -->
                        <div class="absolute top-3 right-3 z-[500] rounded-lg border border-[var(--border)] bg-[var(--accent-dark)] text-[var(--accent-foreground)] px-4 py-2.5 shadow-lg text-xs">
                            <p class="text-[10px] uppercase tracking-wider opacity-80 font-bold">Estimated Arrival</p>
                            <p class="text-sm sm:text-base font-bold tabular-nums" x-text="state.status === 'DELIVERED' ? 'Delivered' : (state.eta_minutes + ' mins (' + state.distance_km + ' km)')"></p>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center justify-between gap-2 px-2 py-1 text-[11px] text-[var(--muted-foreground)]">
                        <div class="flex flex-wrap items-center gap-3 font-semibold">
                            <span class="inline-flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-full bg-blue-600"></span> Pickup Point</span>
                            <span class="inline-flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-full bg-emerald-700"></span> Destination</span>
                            <span class="inline-flex items-center gap-1.5"><span class="h-2.5 w-2.5 rounded-full bg-[#163625] dark:bg-[var(--accent-dark)]"></span> Courier</span>
                        </div>
                        <span class="font-mono tabular-nums">Rider GPS: <span x-text="state.rider_lat.toFixed(5) + ', ' + state.rider_lng.toFixed(5)"></span></span>
                    </div>
                </div>

                <!-- Right Telemetry Column -->
                <div class="lg:col-span-4 space-y-4">
                    <!-- Courier Card -->
                    <div class="meramot-console-tile p-5 space-y-3 text-xs">
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-[10px] font-bold uppercase tracking-wider text-[var(--accent-dark)]">Assigned Courier</span>
                            <span class="rounded bg-[var(--mint-100)] border border-[var(--border)] px-2.5 py-0.5 text-[10px] font-bold uppercase text-[var(--accent-dark)]" x-text="state.status"></span>
                        </div>
                        <div class="flex items-center gap-3">
                            <div class="h-11 w-11 rounded-lg bg-[var(--accent-dark)] text-[var(--accent-foreground)] flex items-center justify-center font-bold text-sm shrink-0">
                                <i class="fa-solid fa-helmet-safety"></i>
                            </div>
                            <div class="min-w-0">
                                <p class="text-sm font-bold text-[var(--foreground)] truncate" x-text="state.rider_name"></p>
                                <p class="text-[11px] text-[var(--muted-foreground)]">
                                    <span x-text="state.vehicle_type"></span> • <span x-text="state.type"></span> Dispatch
                                </p>
                            </div>
                        </div>

                        @if($job)
                            @php
                                $canChatWithCourier = $job->delivery_agent_id
                                    && !in_array(strtoupper((string) $job->status), ['DELIVERED', 'CANCELLED', 'FAILED'], true);
                            @endphp
                            <div class="flex flex-wrap gap-2 pt-1">
                                @if($canChatWithCourier)
                                    <a href="{{ route('support.rider-chat.show', ['riderId' => $job->delivery_agent_id, 'delivery_job_id' => $job->id]) }}" class="meramot-btn-primary flex-1 min-h-[40px] font-bold">
                                        <i class="fa-solid fa-comments mr-1"></i> Chat with Courier
                                    </a>
                                @endif
                                <a href="{{ url('/support?order_id=' . ($repairRequest?->id ?? '')) }}" class="{{ $canChatWithCourier ? 'meramot-btn-secondary min-h-[40px] font-bold' : 'meramot-btn-primary flex-1 min-h-[40px] font-bold' }}">
                                    <i class="fa-solid fa-headset mr-1"></i> Support Desk
                                </a>
                                @if(!empty($t['rider_phone']))
                                    <a href="tel:{{ $t['rider_phone'] }}" aria-label="Call courier" class="meramot-btn-secondary min-h-[40px] px-4 font-bold">
                                        <i class="fa-solid fa-phone"></i>
                                    </a>
                                @endif
                            </div>
                        @endif
                    </div>

                    <!-- Route Waypoints Card -->
                    <div class="meramot-panel p-5 space-y-3 text-xs">
                        <p class="text-[10px] font-bold uppercase tracking-wider text-[var(--accent-dark)]">Route Waypoints</p>
                        <div class="space-y-2.5">
                            <div class="rounded-lg bg-[var(--mint-100)] p-3 border border-[var(--border)]">
                                <p class="text-[10px] font-semibold text-blue-700 dark:text-sky-400 uppercase">Origin / Pickup</p>
                                <p class="font-bold text-[var(--foreground)] mt-0.5 break-words">{{ $t['pickup_address'] }}</p>
                            </div>
                            <div class="rounded-lg bg-[var(--mint-100)] p-3 border border-[var(--border)]">
                                <p class="text-[10px] font-semibold text-emerald-800 dark:text-emerald-400 uppercase">Destination / Dropoff</p>
                                <p class="font-bold text-[var(--foreground)] mt-0.5 break-words">{{ $t['dropoff_address'] }}</p>
                            </div>
                        </div>
                        <p class="text-[11px] text-[var(--muted-foreground)] flex justify-between gap-2 tabular-nums">
                            <span>Last GPS Ping:</span>
                            <span class="font-semibold text-[var(--foreground)]" x-text="state.last_ping_at"></span>
                        </p>
                    </div>

                    <!-- Owner-Only Handover OTP Security Card -->
                    @if($canViewOtp && $job && !empty($visibleOtpCodeVal))
                        <div class="meramot-panel !border-emerald-300 dark:!border-emerald-700/50 bg-emerald-50/90 dark:bg-emerald-950/35 p-5 space-y-2 text-xs">
                            <p class="text-[10px] font-bold uppercase tracking-wider text-emerald-900 dark:text-emerald-200">
                                <i class="fa-solid fa-key mr-1"></i> Secure Chain-of-Custody Code
                            </p>
                            <p class="text-[11px] text-emerald-900/85 dark:text-emerald-200/85">Share this 4-digit handover code only when handing over or receiving {{ $isPurePartTracking ? 'your order' : 'your device' }} in person:</p>
                            <div class="rounded-lg bg-white dark:bg-[var(--mint-100)] border border-emerald-200 dark:border-emerald-700/50 p-3 text-center">
                                <span class="text-[10px] text-emerald-800 dark:text-emerald-300 font-bold block">{{ $visibleOtpLabelText ?: 'Handover Code' }}</span>
                                <span class="font-mono text-xl font-bold tracking-widest text-emerald-950 dark:text-emerald-100 tabular-nums">{{ $visibleOtpCodeVal }}</span>
                            </div>
                        </div>
                    @endif
                </div>
            </div>
        </div>

        <script>
            function meramotLiveTrackingMap(initialState, statusOrder) {
                return {
                    state: initialState,
                    statusMap: statusOrder,
                    autoRefresh: true,
                    loading: false,
                    timer: null,
                    map: null,
                    riderMarker: null,
                    trailLine: null,
                    routeLine: null,

                    get currentStep() {
                        return this.statusMap[this.state.status] ?? 0;
                    },

                    boot() {
                        this.$nextTick(() => {
                            this.initLeaflet();
                            this.startPolling();
                        });
                    },

                    initLeaflet() {
                        const el = document.getElementById('map');
                        if (!el || !window.L) return;

                        this.map = L.map(el).setView([this.state.rider_lat, this.state.rider_lng], 14);
                        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                            maxZoom: 19,
                            attribution: '&copy; OpenStreetMap'
                        }).addTo(this.map);

                        const makeBadgeIcon = (bg, iconCls) => L.divIcon({
                            className: '',
                            html: `<div style="width:32px;height:32px;border-radius:999px;background:${bg};color:#fff;display:flex;align-items:center;justify-content:center;border:2px solid #fff;box-shadow:0 3px 8px rgba(0,0,0,.28);"><i class="fa-solid ${iconCls}" style="font-size:13px;"></i></div>`,
                            iconSize: [32, 32],
                            iconAnchor: [16, 16]
                        });

                        L.marker([this.state.pickup_lat, this.state.pickup_lng], { icon: makeBadgeIcon('#2563eb', 'fa-box') })
                            .addTo(this.map)
                            .bindPopup('<strong>Pickup Origin</strong><br>' + this.state.pickup_address);

                        L.marker([this.state.dropoff_lat, this.state.dropoff_lng], { icon: makeBadgeIcon('#15803d', 'fa-screwdriver-wrench') })
                            .addTo(this.map)
                            .bindPopup('<strong>Destination</strong><br>' + this.state.dropoff_address);

                        this.riderMarker = L.marker([this.state.rider_lat, this.state.rider_lng], {
                            icon: makeBadgeIcon('#163625', 'fa-motorcycle')
                        }).addTo(this.map).bindPopup('<strong>' + this.state.rider_name + '</strong> • ' + this.state.status);

                        this.drawPolylines(true);
                    },

                    async drawPolylines(fitView = false) {
                        if (!this.map || !window.L) return;

                        if (this.trailLine) this.trailLine.remove();
                        if (this.routeLine) this.routeLine.remove();

                        if (Array.isArray(this.state.breadcrumbs) && this.state.breadcrumbs.length > 1) {
                            const crumbs = this.state.breadcrumbs.map(p => [p.lat, p.lng]);
                            this.trailLine = L.polyline(crumbs, { color: '#059669', weight: 4, opacity: 0.85 }).addTo(this.map);
                        }

                        const destLat = ['PENDING', 'SCHEDULED', 'DISPATCHED'].includes(this.state.status)
                            ? this.state.pickup_lat
                            : this.state.dropoff_lat;
                        const destLng = ['PENDING', 'SCHEDULED', 'DISPATCHED'].includes(this.state.status)
                            ? this.state.pickup_lng
                            : this.state.dropoff_lng;

                        try {
                            const url = `https://router.project-osrm.org/route/v1/driving/${this.state.rider_lng},${this.state.rider_lat};${destLng},${destLat}?overview=full&geometries=geojson`;
                            const resp = await fetch(url);
                            const json = await resp.json();
                            const coords = json?.routes?.[0]?.geometry?.coordinates || [];
                            if (coords.length >= 2) {
                                this.routeLine = L.polyline(coords.map(([lng, lat]) => [lat, lng]), {
                                    color: '#163625', weight: 4, opacity: 0.85, dashArray: '8,6'
                                }).addTo(this.map);
                            } else {
                                throw new Error('fallback');
                            }
                        } catch (e) {
                            this.routeLine = L.polyline(
                                [[this.state.rider_lat, this.state.rider_lng], [destLat, destLng]],
                                { color: '#163625', weight: 3.5, opacity: 0.8, dashArray: '6,6' }
                            ).addTo(this.map);
                        }

                        if (fitView) {
                            this.map.fitBounds([
                                [this.state.pickup_lat, this.state.pickup_lng],
                                [this.state.dropoff_lat, this.state.dropoff_lng],
                                [this.state.rider_lat, this.state.rider_lng]
                            ], { padding: [45, 45] });
                        }
                    },

                    startPolling() {
                        if (this.timer) clearInterval(this.timer);
                        this.timer = setInterval(() => {
                            if (this.autoRefresh) this.pollNow();
                        }, 5000);
                    },

                    toggleAutoRefresh() {
                        this.autoRefresh = !this.autoRefresh;
                    },

                    async pollNow() {
                        const targetId = this.state.delivery_job_id || this.state.repair_request_id;
                        if (!targetId) return;
                        this.loading = true;
                        try {
                            const res = await fetch(`/tracking/${targetId}/live`, { headers: { 'Accept': 'application/json' } });
                            if (res.ok) {
                                const payload = await res.json();
                                if (payload?.telemetry) {
                                    this.state = payload.telemetry;
                                    if (this.riderMarker) {
                                        this.riderMarker.setLatLng([this.state.rider_lat, this.state.rider_lng]);
                                    }
                                    this.drawPolylines(false);
                                }
                            }
                        } catch (e) {
                            // Keep last rendered coordinates smoothly
                        } finally {
                            this.loading = false;
                        }
                    }
                };
            }
        </script>
    @endif
</div>
@endsection
