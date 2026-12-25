@extends('delivery.layout')

@section('title', 'Delivery Map | Meramot')

@section('content')
<div
    class="meramot-panel flex flex-col p-4 sm:p-6"
    x-data="meramotRiderMap()"
    x-init="initMap()"
>
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-xl sm:text-2xl font-bold tracking-tight text-[var(--foreground)]">Delivery Map</h1>
            <p class="text-xs text-[var(--muted-foreground)]">Route dispatch pins and turn-by-turn courier navigation</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            @if($activeDeliveries->count() > 0)
                <button
                    type="button"
                    @click="simulateNextWaypoint({{ $activeDeliveries->first()->id }})"
                    :disabled="updatingLocation"
                    class="meramot-btn-secondary min-h-[40px] disabled:opacity-60"
                >
                    <i class="fa-solid fa-satellite-dish"></i>
                    <span>Simulate GPS Step</span>
                </button>
            @endif
            <button
                type="button"
                @click="updateMyLocation()"
                :disabled="updatingLocation"
                class="meramot-btn-primary min-h-[40px] disabled:opacity-60"
            >
                <i class="fa-solid fa-rotate" :class="updatingLocation ? 'fa-spin' : ''"></i>
                <span x-text="updatingLocation ? 'Updating...' : 'Update my location'">Update my location</span>
            </button>
        </div>
    </div>

    <div class="mb-4 grid gap-3 md:grid-cols-3">
        <div class="meramot-console-tile p-4 min-w-0">
            <p class="text-xs font-semibold text-[var(--muted-foreground)]">Current coordinates</p>
            <p class="mt-1 font-mono text-sm font-bold text-[var(--foreground)] tabular-nums" x-text="coordsText"></p>
        </div>
        <div class="meramot-console-tile p-4 min-w-0">
            <p class="text-xs font-semibold text-[var(--muted-foreground)]">Active deliveries</p>
            <p class="mt-1 text-sm font-bold text-[var(--foreground)] tabular-nums">{{ $activeDeliveries->count() }}</p>
        </div>
        <div class="meramot-console-tile p-4 min-w-0">
            <p class="text-xs font-semibold text-[var(--muted-foreground)]">Rider status</p>
            <p class="mt-1 text-sm font-bold text-[var(--foreground)]">{{ $agent->status ?? 'AVAILABLE' }}</p>
        </div>
    </div>

    <div class="mb-4 meramot-inset flex flex-wrap items-center justify-between gap-3 p-3">
        <p class="text-xs font-semibold text-[var(--muted-foreground)]">Direction view</p>
        <select
            x-model="directionFilter"
            @change="selectedPoint = null; selectedGroup = []; renderMarkers()"
            class="meramot-input w-full sm:w-auto font-bold min-h-[38px]"
        >
            <option value="ALL">All directions</option>
            <option value="TO_SHOP">To Shop</option>
            <option value="TO_CUSTOMER">To Customer</option>
        </select>
    </div>

    <div class="mb-4 meramot-inset flex flex-col gap-2.5 p-3">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-2 min-w-0">
                <p class="text-xs font-semibold text-[var(--foreground)] min-w-0 break-words" x-text="selectedPoint ? ('Selected: ' + selectedPoint.label + ' — ' + selectedPoint.title + ' (' + Number(selectedPoint.lat).toFixed(5) + ', ' + Number(selectedPoint.lng).toFixed(5) + ')') : 'Select any pickup or delivery marker on the map to draw route'"></p>
                <span
                    x-show="selectedPoint && selectedPoint.is_approximate"
                    x-cloak
                    class="inline-flex items-center gap-1 rounded border border-amber-300 bg-amber-100 dark:border-amber-700/60 dark:bg-amber-950/60 px-2 py-0.5 text-[10px] font-bold text-amber-950 dark:text-amber-200 shrink-0"
                >
                    <i class="fa-solid fa-location-dot"></i> Approximate location
                </span>
            </div>
            <button
                type="button"
                :disabled="!selectedPoint"
                @click="navigateToSelected()"
                class="meramot-btn-primary shrink-0 min-h-[38px] disabled:opacity-45"
            >
                Navigate to selected point
            </button>
        </div>

        <template x-if="selectedGroup.length > 1">
            <div class="rounded-md border border-[var(--border)] bg-[var(--card)] p-2.5 space-y-1.5">
                <p class="text-[11px] font-bold text-[var(--muted-foreground)]" x-text="selectedGroup.length + ' jobs at this location — choose one:'"></p>
                <div class="flex flex-wrap gap-1.5">
                    <template x-for="item in selectedGroup" :key="item.key">
                        <button
                            type="button"
                            @click="selectClusterPoint(item)"
                            class="inline-flex items-center gap-1.5 rounded-md border px-2.5 py-1 text-[11px] font-semibold transition"
                            :class="selectedPoint && selectedPoint.key === item.key ? 'border-[var(--accent-dark)] bg-[var(--accent-dark)] text-[var(--accent-foreground)]' : 'border-[var(--border)] bg-[var(--mint-100)] text-[var(--foreground)] hover:border-[var(--accent-dark)]'"
                        >
                            <span x-text="item.label + ': ' + item.title"></span>
                            <template x-if="item.is_approximate">
                                <span class="rounded bg-amber-200/90 px-1.5 py-0.2 text-[9px] font-bold text-amber-950">Approx.</span>
                            </template>
                        </button>
                    </template>
                </div>
            </div>
        </template>
    </div>

    <div x-show="errorMsg" x-cloak class="mb-3 rounded-lg border border-rose-200 dark:border-rose-800/60 bg-rose-50 dark:bg-rose-950/50 px-4 py-2.5 text-xs font-semibold text-rose-700 dark:text-rose-200 flex flex-wrap items-center justify-between gap-2">
        <span x-text="errorMsg"></span>
        <div class="flex items-center gap-2">
            <a x-show="errorAction === 'login'" href="/delivery/login" class="rounded-full bg-rose-700 px-3 py-1 text-[11px] font-bold text-white hover:bg-rose-800">Sign In</a>
            <button x-show="errorAction === 'refresh'" type="button" @click="window.location.reload()" class="rounded-full bg-rose-700 px-3 py-1 text-[11px] font-bold text-white hover:bg-rose-800">Refresh Page</button>
        </div>
    </div>

    <div class="relative rounded-lg border border-[var(--border)] bg-[var(--mint-100)] dark:bg-[#141f18] p-2">
        <div id="rider-live-leaflet-map" class="h-[300px] sm:h-[420px] lg:h-[460px] w-full rounded-md z-10"></div>

        <div class="pointer-events-none absolute right-4 top-4 z-[400] rounded-md bg-[#ffffff] text-[#17281d] border-[#9fb5a1] dark:bg-[#0f1713] dark:text-[#f0fde8] dark:border-[#35523d] px-2.5 py-1 text-[11px] font-semibold shadow-md border">
            Courier GPS
        </div>

        <div class="pointer-events-none absolute left-4 bottom-4 right-4 sm:right-auto z-[400] rounded-lg bg-[#ffffff] text-[#17281d] border-[#9fb5a1] dark:bg-[#0f1713] dark:text-[#f0fde8] dark:border-[#35523d] px-3 py-2 text-[11px] font-semibold shadow-md border flex flex-wrap gap-3">
            <span class="inline-flex items-center gap-1.5">
                <span class="inline-block h-2.5 w-2.5 rounded-full bg-[#2563eb]"></span> Customer pickup
            </span>
            <span class="inline-flex items-center gap-1.5">
                <span class="inline-block h-2.5 w-2.5 rounded-full bg-[#16a34a]"></span> Shop pickup
            </span>
            <span class="inline-flex items-center gap-1.5">
                <span class="inline-block h-2.5 w-2.5 rounded-[2px] bg-[#14532d]"></span> Shop delivery
            </span>
            <span class="inline-flex items-center gap-1.5">
                <span class="inline-block h-2.5 w-2.5 rounded-[2px] bg-[#1e40af]"></span> Customer delivery
            </span>
            <span class="inline-flex items-center gap-1.5">
                <span class="inline-block h-2.5 w-2.5 rounded-full bg-[#163625] border border-white/60"></span> Rider
            </span>
        </div>
    </div>
</div>

<script>
function meramotRiderMap() {
    return {
        riderLat: @json($riderLat),
        riderLng: @json($riderLng),
        riderInitial: @json(strtoupper(substr($user->name ?? 'R', 0, 1))),
        allPoints: @json($mapPoints),
        directionFilter: 'ALL',
        selectedPoint: null,
        selectedGroup: [],
        updatingLocation: false,
        errorMsg: '',
        errorAction: '',
        map: null,
        riderMarker: null,
        markersGroup: null,
        routeLine: null,

        escapeHtml(val) {
            return String(val ?? '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#39;');
        },

        selectClusterPoint(point) {
            this.selectedPoint = point;
            this.drawRoute(point);
        },

        handleHttpAuthError(resp, data, fallbackMessage) {
            if (resp.status === 401) {
                this.errorMsg = (data && data.message && !String(data.message).toLowerCase().includes('csrf'))
                    ? data.message
                    : 'Please sign in again.';
                this.errorAction = 'login';
                return true;
            }
            if (resp.status === 403) {
                this.errorMsg = (data && data.message) || 'Approved courier access required.';
                this.errorAction = 'login';
                return true;
            }
            if (resp.status === 419) {
                this.errorMsg = 'Your session refreshed after a site update. Please refresh and try again.';
                this.errorAction = 'refresh';
                return true;
            }
            this.errorMsg = (data && data.message) || fallbackMessage;
            this.errorAction = '';
            return true;
        },

        get coordsText() {
            if (typeof this.riderLat !== 'number' || typeof this.riderLng !== 'number') {
                return 'Location not set';
            }
            return this.riderLat.toFixed(5) + ', ' + this.riderLng.toFixed(5);
        },

        initMap() {
            setTimeout(() => {
                if (!window.L) return;
                const el = document.getElementById('rider-live-leaflet-map');
                if (!el) return;

                this.map = L.map(el, {
                    center: [this.riderLat || 23.7512, this.riderLng || 90.3789],
                    zoom: 13
                });

                L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                    maxZoom: 19,
                    attribution: '&copy; OpenStreetMap contributors'
                }).addTo(this.map);

                this.markersGroup = L.layerGroup().addTo(this.map);
                this.renderRiderPin();
                this.renderMarkers();
            }, 50);
        },

        renderRiderPin() {
            if (!this.map || !window.L) return;
            if (this.riderMarker) {
                this.riderMarker.remove();
            }
            const icon = L.divIcon({
                className: '',
                html: `<div style="position:relative;width:38px;height:50px;">
                    <div style="position:absolute;top:0;left:50%;width:38px;height:38px;transform:translateX(-50%);display:flex;align-items:center;justify-content:center;border-radius:999px;border:2px solid #ffffff;box-shadow:0 3px 10px rgba(15,23,42,.35);background:#163625;color:#E4FCD5;font-weight:800;font-size:14px;">${this.escapeHtml(this.riderInitial)}</div>
                    <div style="position:absolute;bottom:0;left:50%;width:0;height:0;border-left:9px solid transparent;border-right:9px solid transparent;border-top:12px solid #163625;transform:translateX(-50%);"></div>
                </div>`,
                iconSize: [38, 50],
                iconAnchor: [19, 50],
                popupAnchor: [0, -46]
            });

            this.riderMarker = L.marker([this.riderLat, this.riderLng], { icon })
                .bindPopup(`<strong>Your Current Rider Location</strong><br/><span>${this.coordsText}</span>`)
                .addTo(this.map);
        },

        renderMarkers() {
            if (!this.map || !this.markersGroup) return;
            this.selectedPoint = null;
            this.selectedGroup = [];
            this.markersGroup.clearLayers();
            if (this.routeLine) {
                this.routeLine.remove();
                this.routeLine = null;
            }

            const filtered = this.directionFilter === 'ALL'
                ? this.allPoints
                : this.allPoints.filter(p => p.direction === this.directionFilter);

            const bounds = [[this.riderLat, this.riderLng]];
            const kindColors = {
                CUSTOMER_PICKUP: { bg: '#2563eb', radius: '999px' },
                SHOP_PICKUP: { bg: '#16a34a', radius: '999px' },
                SHOP_DELIVERY: { bg: '#14532d', radius: '4px' },
                CUSTOMER_DELIVERY: { bg: '#1e40af', radius: '4px' }
            };

            const clusters = new Map();
            filtered.forEach((point) => {
                const lat = Number(point.lat);
                const lng = Number(point.lng);
                const coordKey = `${lat.toFixed(6)},${lng.toFixed(6)}`;
                if (!clusters.has(coordKey)) {
                    clusters.set(coordKey, []);
                }
                clusters.get(coordKey).push(point);
            });

            clusters.forEach((group) => {
                const primary = group[0];
                const lat = Number(primary.lat);
                const lng = Number(primary.lng);
                const style = kindColors[primary.kind] || kindColors.CUSTOMER_PICKUP;
                const count = group.length;
                bounds.push([lat, lng]);

                const countBadge = count > 1
                    ? `<span style="position:absolute;top:-7px;right:-9px;min-width:18px;height:18px;padding:0 4px;border-radius:999px;background:#0f172a;color:#ffffff;border:1.5px solid #ffffff;font-size:10px;font-weight:800;line-height:15px;text-align:center;box-shadow:0 2px 5px rgba(15,23,42,.35);">${count}</span>`
                    : '';

                const icon = L.divIcon({
                    className: '',
                    html: `<div style="position:relative;width:20px;height:20px;border-radius:${style.radius};background:${style.bg};border:2px solid #ffffff;box-shadow:0 2px 5px rgba(15,23,42,.28);">${countBadge}</div>`,
                    iconSize: [20, 20],
                    iconAnchor: [10, 10]
                });

                const itemsHtml = group.map((pt) => {
                    const approxTag = pt.is_approximate
                        ? `<span style="display:inline-block;margin-left:4px;padding:1px 6px;border-radius:4px;background:#fef3c7;border:1px solid #f59e0b;color:#78350f;font-size:10px;font-weight:700;">Approximate location</span>`
                        : '';
                    return `<div style="padding:${count > 1 ? '6px 0' : '0'};${count > 1 ? 'border-top:1px solid #e2e8f0;' : ''}">
                        <strong>${this.escapeHtml(pt.label)}</strong> (${this.escapeHtml(pt.status)})${approxTag}<br/>
                        <span style="font-size:12px;font-weight:600;">${this.escapeHtml(pt.title)}</span><br/>
                        <span style="font-size:11px;color:#475569;">${this.escapeHtml(pt.address || '')}</span><br/>
                        <a href="/delivery/order/${encodeURIComponent(pt.deliveryId)}" style="font-size:11px;font-weight:700;color:#163625;text-decoration:underline;">View order details &rarr;</a>
                    </div>`;
                }).join('');

                const clusterHeader = count > 1
                    ? `<div style="font-size:11px;font-weight:800;color:#163625;margin-bottom:4px;">${count} jobs sharing this location</div>`
                    : '';

                L.marker([lat, lng], { icon })
                    .on('click', () => {
                        this.selectedGroup = group;
                        this.selectedPoint = primary;
                        this.drawRoute(primary);
                    })
                    .bindPopup(
                        `<div style="min-width:220px;max-height:240px;overflow-y:auto;font-family:system-ui,sans-serif;color:#0f172a;">
                            ${clusterHeader}
                            ${itemsHtml}
                        </div>`
                    )
                    .addTo(this.markersGroup);
            });

            if (bounds.length > 1) {
                this.map.fitBounds(bounds, { padding: [45, 45] });
            } else {
                this.map.setView([this.riderLat, this.riderLng], 14);
            }
        },

        async drawRoute(point) {
            if (!this.map || !point) return;
            if (this.routeLine) {
                this.routeLine.remove();
                this.routeLine = null;
            }
            try {
                const res = await fetch(`https://router.project-osrm.org/route/v1/driving/${this.riderLng},${this.riderLat};${point.lng},${point.lat}?overview=full&geometries=geojson`);
                if (!res.ok) throw new Error('OSRM unavailable');
                const data = await res.json();
                const coords = data?.routes?.[0]?.geometry?.coordinates || [];
                if (coords.length < 2) throw new Error('Empty route');
                const latLngs = coords.map(([lng, lat]) => [lat, lng]);
                this.routeLine = L.polyline(latLngs, { color: '#163625', weight: 5, opacity: 0.9 }).addTo(this.map);
            } catch (e) {
                this.routeLine = L.polyline([[this.riderLat, this.riderLng], [point.lat, point.lng]], {
                    color: '#163625', weight: 4, opacity: 0.85, dashArray: '8,6'
                }).addTo(this.map);
            }
        },

        navigateToSelected() {
            if (!this.selectedPoint) return;
            const url = `https://www.google.com/maps/dir/?api=1&origin=${this.riderLat},${this.riderLng}&destination=${this.selectedPoint.lat},${this.selectedPoint.lng}&travelmode=driving`;
            window.open(url, '_blank', 'noopener,noreferrer');
        },

        async simulateNextWaypoint(deliveryJobId) {
            this.updatingLocation = true;
            this.errorMsg = '';
            this.errorAction = '';
            try {
                const resp = await fetch('/delivery/location/simulate', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || ''
                    },
                    body: JSON.stringify({ delivery_job_id: deliveryJobId })
                });
                const data = await resp.json().catch(() => ({}));
                if (resp.ok && typeof data.latitude === 'number' && typeof data.longitude === 'number') {
                    this.riderLat = data.latitude;
                    this.riderLng = data.longitude;
                    this.renderRiderPin();
                    this.map.flyTo([this.riderLat, this.riderLng], 14);
                    if (this.selectedPoint) {
                        this.drawRoute(this.selectedPoint);
                    }
                } else {
                    this.handleHttpAuthError(resp, data, 'Could not simulate next GPS waypoint.');
                }
            } catch (e) {
                this.errorMsg = 'Simulated GPS step failed.';
            } finally {
                this.updatingLocation = false;
            }
        },

        async updateMyLocation() {
            if (!navigator.geolocation) {
                this.errorMsg = 'Browser geolocation is not supported on this device.';
                this.errorAction = '';
                return;
            }
            this.updatingLocation = true;
            this.errorMsg = '';
            this.errorAction = '';

            // Prefer the shared best-fix routine (waits for satellite GPS instead of the first coarse estimate)
            let pos;
            try {
                if (window.MeramotGeolocation && typeof window.MeramotGeolocation.getCurrentPosition === 'function') {
                    pos = await window.MeramotGeolocation.getCurrentPosition({ desiredAccuracy: 15, maxWaitMs: 12000 });
                } else {
                    pos = await new Promise((resolve, reject) => navigator.geolocation.getCurrentPosition(
                        (p) => resolve({ lat: p.coords.latitude, lng: p.coords.longitude, accuracy: p.coords.accuracy }),
                        reject,
                        { enableHighAccuracy: true, timeout: 12000, maximumAge: 0 }
                    ));
                }
            } catch (geoErr) {
                this.errorMsg = geoErr && geoErr.code === 1
                    ? 'Location permission denied by browser.'
                    : 'Could not get a GPS fix. Move near a window or outdoors and try again.';
                this.updatingLocation = false;
                return;
            }

            try {
                const lat = pos.lat;
                const lng = pos.lng;
                const resp = await fetch('/delivery/location', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || ''
                    },
                    body: JSON.stringify({ latitude: lat, longitude: lng })
                });
                const data = await resp.json().catch(() => ({}));
                if (resp.ok) {
                    this.riderLat = lat;
                    this.riderLng = lng;
                    this.renderRiderPin();
                    this.map.flyTo([lat, lng], window.MeramotGeolocation ? window.MeramotGeolocation.zoomForAccuracy(pos.accuracy) : 16);
                } else {
                    this.handleHttpAuthError(resp, data, 'Could not sync GPS coordinates.');
                }
            } catch (err) {
                this.errorMsg = 'Could not sync GPS coordinates.';
            } finally {
                this.updatingLocation = false;
            }
        }
    };
}
</script>
@endsection
