// Meramot App Shell — Extracted from layouts/app.blade.php for immutable browser caching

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

window.meramotAppShell = function () {
    return {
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
    };
};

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
                menuStyle: {},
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

                toggleItemMenu(id, ev) {
                    if (this.openMenuId === id) {
                        this.openMenuId = null;
                        return;
                    }
                    const btn = ev && ev.currentTarget ? ev.currentTarget : null;
                    if (btn && typeof btn.getBoundingClientRect === 'function') {
                        const rect = btn.getBoundingClientRect();
                        const menuW = 208;
                        const menuH = 160;
                        const left = Math.max(8, Math.min(rect.right - menuW, window.innerWidth - menuW - 8));
                        const spaceBelow = window.innerHeight - rect.bottom;
                        const top = spaceBelow < menuH && rect.top > menuH
                            ? Math.max(8, rect.top - menuH)
                            : Math.min(window.innerHeight - menuH - 8, rect.bottom + 6);
                        this.menuStyle = {
                            left: Math.round(left) + 'px',
                            top: Math.round(top) + 'px',
                        };
                    }
                    this.openMenuId = id;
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
                    || pathname === '/about'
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

            function isSaveDataEnabled() {
                try {
                    const conn = navigator && (navigator.connection || navigator.mozConnection || navigator.webkitConnection);
                    return Boolean(conn && (conn.saveData || /(^|-)2g$/i.test(conn.effectiveType || '')));
                } catch (e) {
                    return false;
                }
            }

            function prefetchUrl(rawHref) {
                if (isSaveDataEnabled()) return;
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
                    const catSelector = 'header a[data-header-cat-tab], header a[href^="/shops?category="], header a[href="/spare-parts"], header a[href="/packages/catalog"], header a[href="/about"], header a[href$="/about"]';
                    const normalizeNavKey = (href) => {
                        if (!href) return '';
                        try {
                            const u = new URL(href, window.location.origin);
                            return u.pathname + u.search;
                        } catch (e) {
                            return href;
                        }
                    };
                    const currentCatLinks = document.querySelectorAll(catSelector);
                    const nextCatLinks = doc.querySelectorAll(catSelector);
                    const nextByHref = new Map();
                    nextCatLinks.forEach((link) => {
                        nextByHref.set(normalizeNavKey(link.getAttribute('href')), link.className);
                    });
                    currentCatLinks.forEach((link) => {
                        const cls = nextByHref.get(normalizeNavKey(link.getAttribute('href')));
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

                mainEl.style.transition = 'opacity 70ms ease';
                mainEl.style.opacity = '0.82';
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

            document.addEventListener('pointerdown', function (e) {
                if (e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
                const anchor = e.target && e.target.closest ? e.target.closest('a[href]') : null;
                if (!anchor || anchor.hasAttribute('download') || anchor.hasAttribute('data-no-prefetch') || anchor.hasAttribute('data-no-softnav') || anchor.hasAttribute('data-no-soft-nav') || anchor.hasAttribute('data-hard-reload')) return;
                if (anchor.target && anchor.target !== '_self') return;
                prefetchUrl(anchor.href);
            }, { passive: true });

            document.addEventListener('touchstart', function (e) {
                const anchor = e.target && e.target.closest ? e.target.closest('a[href]') : null;
                if (!anchor || anchor.hasAttribute('download') || anchor.hasAttribute('data-no-prefetch') || anchor.hasAttribute('data-no-softnav') || anchor.hasAttribute('data-no-soft-nav') || anchor.hasAttribute('data-hard-reload')) return;
                if (anchor.target && anchor.target !== '_self') return;
                prefetchUrl(anchor.href);
            }, { passive: true });

            // Idle warm-prefetch of next 2 primary catalog tabs on capable devices
            window.addEventListener('load', function () {
                if (window.__MERAMOT_LOW_END__ || document.documentElement.classList.contains('meramot-low-end') || isSaveDataEnabled()) return;
                const schedule = typeof window.requestIdleCallback === 'function'
                    ? function (fn) { window.requestIdleCallback(fn, { timeout: 2000 }); }
                    : function (fn) { window.setTimeout(fn, 1200); };
                schedule(function () {
                    const cur = window.location.pathname;
                    const candidates = ['/shops', '/spare-parts', '/packages/catalog'].filter((p) => p !== cur).slice(0, 2);
                    candidates.forEach((p) => prefetchUrl(window.location.origin + p));
                });
            }, { once: true });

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
                            let hasSaved = false;
                            try {
                                hasSaved = Boolean(localStorage.getItem('meramot-ai-chat-position'));
                            } catch (e) {}
                            if (hasSaved) {
                                this.x = this.clamp(this.x, this.margin, window.innerWidth - s.w - this.margin);
                                this.y = this.clamp(this.y, this.margin, window.innerHeight - s.h - bm);
                            } else {
                                this.x = Math.max(this.margin, window.innerWidth - s.w - this.margin);
                                this.y = Math.max(this.margin, window.innerHeight - s.h - bm);
                            }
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
                        this.y = this.clamp(this.origY + (cy - this.startY), this.margin, window.innerHeight - s.h - this.bottomMargin());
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

        window.meramotAiQuotaModal = function () {
            const initSt = window.__MISTRI_AI_INITIAL_STATUS__ || {};
            return {
                open: Boolean(window.__MISTRI_AI_QUOTA_OPEN__),
                message: window.__MISTRI_AI_QUOTA_MESSAGE__ || 'Daily AI quota limit reached (HTTP 429) on Google Gemini Free Tier. Please try again after the reset or configure a fresh AI Studio key.',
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
