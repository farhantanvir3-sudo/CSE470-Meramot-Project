@once
<style>[x-cloak] { display: none !important; }</style>
<script>
(function () {
    if (window.meramotBidQuoteForm && window.meramotJobQuoteForm) {
        return;
    }

    function parseAmount(value) {
        const parsed = parseFloat(value);
        return Number.isFinite(parsed) && parsed > 0 ? parsed : 0;
    }

    function roundMoney(value) {
        return Math.round((Number(value) || 0) * 100) / 100;
    }

    function formatBdt(value) {
        return Number(roundMoney(value)).toLocaleString('en-US', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        });
    }

    function sumParts(parts) {
        return roundMoney((parts || []).reduce(function (sum, item) {
            return sum + parseAmount(item ? item.cost : 0);
        }, 0));
    }

    function defaultPartRow() {
        return {
            name: '',
            cost: '',
            has_warranty: true,
            warranty_days: 90
        };
    }

    function removePartRow(parts, index) {
        if (parts.length > 1) {
            parts.splice(index, 1);
        } else {
            parts[0] = defaultPartRow();
        }
    }

    function formatInputNumber(value) {
        if (value === '' || value === null || value === undefined) {
            return '';
        }
        const num = Number(value);
        return Number.isFinite(num) ? String(roundMoney(num)) : '';
    }

    function normalizeRows(rawList, minRows) {
        const rows = Array.isArray(rawList)
            ? rawList.map(function (item) {
                const rawDays = item && item.warranty_days !== undefined ? Number(item.warranty_days) : NaN;
                const hasWarranty = (item && item.has_warranty !== undefined)
                    ? Boolean(item.has_warranty)
                    : (Number.isFinite(rawDays) && rawDays > 0);
                const warrantyDays = Number.isFinite(rawDays) && rawDays > 0 ? Math.min(730, Math.round(rawDays)) : 90;

                return {
                    name: item && item.name ? String(item.name) : '',
                    cost: formatInputNumber(item ? item.cost : ''),
                    has_warranty: hasWarranty,
                    warranty_days: warrantyDays
                };
            })
            : [];

        while (rows.length < (minRows || 1)) {
            rows.push(defaultPartRow());
        }

        return rows;
    }

    function summarizeWarranty(parts) {
        const allRows = Array.isArray(parts) ? parts : [];
        const activeRows = allRows.filter(function (item) {
            return item && ((item.name && String(item.name).trim() !== '') || parseAmount(item.cost) > 0);
        });
        const targetRows = activeRows.length > 0 ? activeRows : allRows;

        if (!targetRows.length) {
            return 'No parts warrantied';
        }

        let warrantiedCount = 0;
        let maxDays = 0;
        let minDays = Infinity;

        targetRows.forEach(function (item) {
            const days = item && item.has_warranty ? Math.max(0, Math.min(730, Math.round(Number(item.warranty_days) || 0))) : 0;
            if (days > 0) {
                warrantiedCount += 1;
                if (days > maxDays) maxDays = days;
                if (days < minDays) minDays = days;
            }
        });

        if (warrantiedCount === 0) {
            return 'No parts warrantied';
        }

        if (warrantiedCount === targetRows.length && minDays === maxDays) {
            return targetRows.length === 1
                ? (maxDays + '-day part warranty')
                : (maxDays + '-day warranty on all parts');
        }

        return warrantiedCount + '/' + targetRows.length + ' parts warrantied • up to ' + maxDays + 'd';
    }

    window.meramotBidQuoteForm = function (config) {
        const cfg = config || {};
        const bidsByShop = cfg.existingBidsByShop || {};
        const fallbackShopId = cfg.initialShopId
            ? String(cfg.initialShopId)
            : (Object.keys(bidsByShop)[0] || '');

        return {
            selectedShopId: fallbackShopId,
            existingBidsByShop: bidsByShop,
            parts: [defaultPartRow(), defaultPartRow()],
            laborCost: '',
            estimatedDays: 2,
            technicianNote: '',
            editing: false,
            aiPrompt: '',
            aiLoading: false,
            aiError: '',
            aiSummary: '',

            init: function () {
                this.syncForShop(false);
            },

            addPart: function () {
                this.parts.push(defaultPartRow());
            },

            removePart: function (index) {
                removePartRow(this.parts, index);
            },

            formatMoney: formatBdt,

            get partsSubtotal() {
                return sumParts(this.parts);
            },

            get warrantySummaryText() {
                return summarizeWarranty(this.parts);
            },

            get existingBid() {
                if (this.selectedShopId && this.existingBidsByShop[this.selectedShopId]) {
                    return this.existingBidsByShop[this.selectedShopId];
                }
                return null;
            },

            get totalEstimate() {
                return roundMoney(this.partsSubtotal + parseAmount(this.laborCost));
            },

            syncForShop: function (keepEditing) {
                const bid = this.existingBid;
                if (bid) {
                    this.parts = normalizeRows(bid.parts_items, 1);
                    this.laborCost = formatInputNumber(bid.labor_cost);
                    this.estimatedDays = Number(bid.estimated_days) || 2;
                    this.technicianNote = bid.technician_note ? String(bid.technician_note) : '';
                    if (!keepEditing) {
                        this.editing = false;
                    }
                } else {
                    this.parts = [defaultPartRow(), defaultPartRow()];
                    this.laborCost = '';
                    this.estimatedDays = 2;
                    this.technicianNote = '';
                    this.editing = true;
                }
            },

            startEdit: function () {
                this.syncForShop(true);
                this.editing = true;
            },

            cancelEdit: function () {
                this.syncForShop(false);
            },

            prefillSuggestedParts: function (suggestedList) {
                const items = Array.isArray(suggestedList) ? suggestedList.filter(Boolean) : [];
                if (!items.length) return;
                this.editing = true;
                this.parts = items.map(function (entry) {
                    if (entry && typeof entry === 'object') {
                        return {
                            name: String(entry.name || entry.title || ''),
                            cost: formatInputNumber(entry.estimated_cost !== undefined ? entry.estimated_cost : (entry.cost || '')),
                            has_warranty: true,
                            warranty_days: 90
                        };
                    }
                    return {
                        name: String(entry),
                        cost: '',
                        has_warranty: true,
                        warranty_days: 90
                    };
                });
            },

            generateAiQuote: async function (repairRequestId) {
                const promptText = String(this.aiPrompt || '').trim();
                if (!promptText || this.aiLoading) return;
                this.aiLoading = true;
                this.aiError = '';
                this.aiSummary = '';
                const csrf = document.querySelector('meta[name=csrf-token]')?.getAttribute('content') || '';
                try {
                    const res = await fetch('/vendor/ai-quote/generate', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrf
                        },
                        body: JSON.stringify({
                            prompt: promptText,
                            quote_type: 'bid',
                            repair_request_id: repairRequestId || null,
                            shop_id: this.selectedShopId ? Number(this.selectedShopId) : null
                        })
                    });
                    const data = await res.json().catch(() => ({}));
                    if (res.ok && data.quote) {
                        const q = data.quote;
                        this.parts = normalizeRows(q.parts_items || [], 1);
                        this.laborCost = formatInputNumber(q.labor_cost);
                        this.estimatedDays = Number(q.estimated_days) || 2;
                        this.technicianNote = q.diagnosis_notes || this.technicianNote;
                        this.aiSummary = q.clean_customer_summary || '';
                        this.editing = true;
                    } else {
                        this.aiError = data.message || 'Could not draft quote.';
                    }
                } catch (e) {
                    this.aiError = 'Network error while generating quote.';
                } finally {
                    this.aiLoading = false;
                }
            }
        };
    };

    window.meramotJobQuoteForm = function (config) {
        const cfg = config || {};
        const saved = cfg.savedQuote || {};

        return {
            chosenStatus: cfg.initialStatus || 'AT_SHOP',
            savedQuote: saved,
            editingQuote: Boolean(cfg.openInitially),
            parts: normalizeRows(saved.parts_items, 1),
            laborCost: formatInputNumber(saved.labor_cost),
            diagnosisNotes: saved.diagnosis_notes ? String(saved.diagnosis_notes) : '',
            aiPrompt: '',
            aiLoading: false,
            aiError: '',
            aiSummary: '',

            addPart: function () {
                this.parts.push(defaultPartRow());
            },

            removePart: function (index) {
                removePartRow(this.parts, index);
            },

            formatMoney: formatBdt,

            get partsSubtotal() {
                return sumParts(this.parts);
            },

            get warrantySummaryText() {
                return summarizeWarranty(this.parts);
            },

            get showQuoteBuilder() {
                return this.chosenStatus === 'WAITING_APPROVAL' || this.editingQuote;
            },

            get totalQuote() {
                return roundMoney(this.partsSubtotal + parseAmount(this.laborCost));
            },

            toggleQuoteEditor: function () {
                if (this.editingQuote) {
                    this.resetToSaved();
                    this.editingQuote = false;
                } else {
                    this.resetToSaved();
                    this.editingQuote = true;
                }
            },

            resetToSaved: function () {
                this.parts = normalizeRows(this.savedQuote.parts_items, 1);
                this.laborCost = formatInputNumber(this.savedQuote.labor_cost);
                this.diagnosisNotes = this.savedQuote.diagnosis_notes ? String(this.savedQuote.diagnosis_notes) : '';
            },

            generateAiQuote: async function (repairJobId, repairRequestId) {
                const promptText = String(this.aiPrompt || '').trim();
                if (!promptText || this.aiLoading) return;
                this.aiLoading = true;
                this.aiError = '';
                this.aiSummary = '';
                const csrf = document.querySelector('meta[name=csrf-token]')?.getAttribute('content') || '';
                try {
                    const res = await fetch('/vendor/ai-quote/generate', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrf
                        },
                        body: JSON.stringify({
                            prompt: promptText,
                            quote_type: 'final_quote',
                            repair_job_id: repairJobId || null,
                            repair_request_id: repairRequestId || null
                        })
                    });
                    const data = await res.json().catch(() => ({}));
                    if (res.ok && data.quote) {
                        const q = data.quote;
                        this.parts = normalizeRows(q.parts_items || [], 1);
                        this.laborCost = formatInputNumber(q.labor_cost);
                        this.diagnosisNotes = q.diagnosis_notes || this.diagnosisNotes;
                        this.aiSummary = q.clean_customer_summary || '';
                        this.editingQuote = true;
                    } else {
                        this.aiError = data.message || 'Could not draft quote.';
                    }
                } catch (e) {
                    this.aiError = 'Network error while generating quote.';
                } finally {
                    this.aiLoading = false;
                }
            }
        };
    };

    window.meramotVendorBatchQueue = function () {
        return {
            open: false,
            instruction: '',
            loading: false,
            error: '',
            items: [],
            totalPrepared: 0,
            hasLoaded: false,

            prepareBatch: async function () {
                if (this.loading) return;
                this.loading = true;
                this.error = '';
                const csrf = document.querySelector('meta[name=csrf-token]')?.getAttribute('content') || '';
                try {
                    const res = await fetch('/vendor/ai-queue/prepare-batch', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrf
                        },
                        body: JSON.stringify({ instruction: this.instruction || null })
                    });
                    const data = await res.json().catch(() => ({}));
                    if (res.ok && data.queue) {
                        this.items = (data.queue.items || []).map(it => ({ ...it, _busy: false, _error: '', _result: null }));
                        this.totalPrepared = Number(data.queue.total_prepared || this.items.length);
                        this.hasLoaded = true;
                        this.open = true;
                    } else {
                        this.error = data.message || 'Could not load pending queue.';
                    }
                } catch (e) {
                    this.error = 'Network error while preparing queue.';
                } finally {
                    this.loading = false;
                }
            },

            executeItem: async function (item, useSecondary = false) {
                if (!item || item._busy || item._result) return;
                item._busy = true;
                item._error = '';
                const actionType = useSecondary ? item.secondary_action_type : item.execute_action_type;
                const payload = useSecondary ? { ...(item.secondary_payload || {}) } : { ...(item.payload || {}) };
                if (!useSecondary && item.category === 'customer_inquiry' && item.draft_reply !== undefined) {
                    payload.message = item.draft_reply;
                }
                const csrf = document.querySelector('meta[name=csrf-token]')?.getAttribute('content') || '';
                try {
                    const res = await fetch('/ai-consultant/actions/execute', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrf
                        },
                        body: JSON.stringify({ action_type: actionType, payload })
                    });
                    const data = await res.json().catch(() => ({}));
                    if (res.ok && (data.status === 'success' || data.ok)) {
                        item._result = data;
                    } else {
                        item._error = data.message || 'Action failed.';
                    }
                } catch (e) {
                    item._error = 'Network error.';
                } finally {
                    item._busy = false;
                }
            }
        };
    };
})();
</script>
@endonce
