@props(['repairRequest', 'allowRegenerate' => false])

@php
    $req = $repairRequest ?? null;
@endphp

@if($req)
<div
    class="mt-4 rounded-lg border border-[var(--border)] bg-[var(--mint-100)]/60 overflow-hidden shadow-sm"
    x-data="{
        summary: @js($req->ai_summary ?? ''),
        loading: false,
        error: '',
        formatSummary(raw) {
            const esc = String(raw || '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;');
            return esc
                .split('\n')
                .map(line => {
                    const bolded = line.replace(/\*\*([^*]+)\*\*/g, '<strong class=\'text-[var(--foreground)]\'>\$1</strong>');
                    return '<div class=\'leading-relaxed\'>' + (bolded || '&nbsp;') + '</div>';
                })
                .join('');
        },
        async generate(force = false) {
            if (this.loading) return;
            this.loading = true;
            this.error = '';
            try {
                const csrf = document.querySelector('meta[name=csrf-token]')?.getAttribute('content') || '';
                const res = await fetch('/ai/summarize-issue', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrf
                    },
                    body: JSON.stringify({
                        request_id: {{ (int) $req->id }},
                        force: !!force
                    })
                });
                const data = await res.json().catch(() => ({}));
                if (res.status === 429 || data.quota_exceeded) {
                    window.dispatchEvent(new CustomEvent('meramot-ai-quota-error', {
                        detail: {
                            force: true,
                            feature: 'Mistri AI Problem Summary',
                            message: data.quota_message,
                            reset_at: data.reset_at || null,
                            retry_after_seconds: data.retry_after_seconds || null,
                            eta_text: data.eta_text || ''
                        }
                    }));
                }
                if (res.ok && data.ok && data.summary) {
                    this.summary = data.summary;
                } else {
                    this.error = data.quota_message || data.message || 'Could not generate AI issue summary right now.';
                }
            } catch (e) {
                this.error = 'Unable to connect to the AI summary service.';
            } finally {
                this.loading = false;
            }
        }
    }"
>
    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-[var(--border)] bg-[var(--card)] px-4 py-2.5">
        <div class="flex items-center gap-2 text-xs font-bold text-[var(--accent-dark)]">
            <img src="/images/mistri-ai-avatar.png" alt="Mistri AI" class="h-6 w-6 rounded-full bg-[var(--mint-100)] border border-[var(--border)] p-0.5 object-contain shrink-0">
            <span>AI Issue Summary</span>
            <span class="rounded bg-[var(--mint-100)] border border-[var(--border)] px-1.5 py-0.5 text-[10px] font-semibold text-[var(--accent-dark)]">Mistri AI</span>
        </div>
        @if($allowRegenerate)
            <button
                type="button"
                @click="generate(true)"
                :disabled="loading"
                x-show="summary"
                x-cloak
                class="text-[11px] font-bold text-[var(--accent-dark)] hover:underline disabled:opacity-50"
            >
                <i class="fa-solid fa-arrows-rotate mr-1" :class="loading ? 'fa-spin' : ''"></i>
                Regenerate
            </button>
        @endif
    </div>

    <div class="p-4 text-xs text-[var(--foreground)]">
        <template x-if="!summary && !loading && !error">
            <button
                type="button"
                @click="generate(false)"
                class="inline-flex items-center gap-2 rounded-md border border-[var(--border)] bg-[var(--card)] px-3.5 py-2 text-xs font-bold text-[var(--accent-dark)] hover:bg-[var(--mint-200)] transition shadow-sm"
            >
                <i class="fa-solid fa-screwdriver-wrench text-[var(--accent-dark)]"></i>
                <span>Generate AI Summary</span>
            </button>
        </template>

        <template x-if="loading">
            <div class="flex items-center gap-2 text-[var(--muted-foreground)] py-1">
                <i class="fa-solid fa-spinner fa-spin text-[var(--accent-dark)]"></i>
                <span>Summarizing issue with Mistri AI...</span>
            </div>
        </template>

        <template x-if="error && !loading">
            <div class="text-rose-700 dark:text-rose-400 font-semibold flex flex-wrap items-center gap-2">
                <span x-text="error"></span>
                <button type="button" @click="generate(false)" class="underline text-[var(--accent-dark)]">Try again</button>
            </div>
        </template>

        <template x-if="summary && !loading">
            <div class="space-y-1 text-xs text-[var(--muted-foreground)]" x-html="formatSummary(summary)"></div>
        </template>
    </div>
</div>
@endif
