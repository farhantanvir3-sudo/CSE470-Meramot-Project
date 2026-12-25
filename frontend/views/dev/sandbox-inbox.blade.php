@extends('layouts.app')

@section('title', 'Sandbox Sprint Demo OTP Inbox | Meramot')

@section('content')
<div
    class="mx-auto max-w-4xl px-3.5 py-6 sm:px-6 space-y-5"
    x-data="{
        otps: @js($otps ?? []),
        copiedId: null,
        lastSync: '{{ \App\Support\BdTime::format(now(), 'H:i:s') }}',
        init() {
            setInterval(() => {
                if (!document.hidden) this.refresh();
            }, 2500);
        },
        async refresh() {
            try {
                const resp = await fetch('/dev/sandbox-demo/otps', { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' });
                if (!resp.ok) return;
                const data = await resp.json();
                if (data && data.ok && Array.isArray(data.otps)) {
                    this.otps = data.otps;
                    this.lastSync = new Date().toLocaleTimeString('en-GB', { timeZone: 'Asia/Dhaka', hour12: false });
                }
            } catch (e) {}
        },
        async copy(item) {
            try {
                await navigator.clipboard.writeText(String(item.code || ''));
                this.copiedId = item.id;
                setTimeout(() => { if (this.copiedId === item.id) this.copiedId = null; }, 1600);
            } catch (e) {}
        }
    }"
>
    <section class="meramot-panel p-5 sm:p-6 flex flex-wrap items-center justify-between gap-3">
        <div>
            <span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-100 dark:bg-emerald-950/60 border border-emerald-300/60 px-3 py-0.5 text-[10px] font-bold uppercase tracking-wider text-emerald-900 dark:text-emerald-300">
                <span class="h-2 w-2 rounded-full bg-[#39ff7a]"></span> Sandbox Sprint Demo Mode ON
            </span>
            <h1 class="mt-2 text-xl sm:text-2xl font-bold text-[var(--foreground)]">Session OTP Inbox</h1>
            <p class="text-xs text-[var(--muted-foreground)] mt-0.5">
                Auto-refreshes every 2.5s (last synced <span class="font-mono" x-text="lastSync"></span>). Captures Email, Phone SMS, Password Reset, Rider Status, bKash, and Handover OTPs.
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <button type="button" @click="refresh()" class="meramot-btn-secondary px-4 py-2 text-xs">
                <i class="fa-solid fa-rotate"></i> Refresh
            </button>
            <form method="POST" action="{{ route('dev.sandbox-demo.clear') }}">
                @csrf
                <button type="submit" class="meramot-btn-secondary px-4 py-2 text-xs text-rose-700 dark:text-rose-400">
                    Clear Feed
                </button>
            </form>
            <form method="POST" action="{{ route('dev.sandbox-demo.toggle') }}">
                @csrf
                <input type="hidden" name="enabled" value="0">
                <button type="submit" class="meramot-btn-primary px-4 py-2 text-xs">
                    Turn Sandbox OFF
                </button>
            </form>
        </div>
    </section>

    <section class="space-y-3">
        <template x-if="otps.length === 0">
            <div class="meramot-panel p-8 text-center text-xs text-[var(--muted-foreground)]">
                No OTPs recorded in this session yet. Keep this tab open while running any verification, password reset, delivery handover, or bKash sandbox checkout flow.
            </div>
        </template>

        <template x-for="item in otps" :key="item.id">
            <article class="meramot-console-tile p-4 sm:p-5 flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-xs">
                <div class="space-y-1 min-w-0">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="rounded-full bg-[var(--mint-100)] border border-[var(--border)] px-2.5 py-0.5 text-[10px] font-bold uppercase text-[var(--accent-dark)]" x-text="item.channel"></span>
                        <span class="font-bold text-sm text-[var(--foreground)]" x-text="item.type"></span>
                        <span class="text-[11px] font-mono text-[var(--muted-foreground)]" x-text="item.created_at"></span>
                    </div>
                    <p class="text-[var(--muted-foreground)]" x-text="'Recipient: ' + item.recipient"></p>
                    <p x-show="item.message" class="text-[11px] text-[var(--foreground)]" x-text="item.message"></p>
                </div>

                <div class="flex items-center gap-2 shrink-0">
                    <code class="rounded-xl bg-[var(--mint-100)] border border-[var(--tile-border-idle)] px-3.5 py-2 text-xl font-mono font-extrabold tracking-[0.22em] text-[var(--accent-dark)] tabular-nums select-all" x-text="item.code"></code>
                    <button type="button" @click="copy(item)" class="meramot-btn-primary px-4 py-2.5 text-xs">
                        <span x-text="copiedId === item.id ? 'Copied!' : 'Copy'">Copy</span>
                    </button>
                </div>
            </article>
        </template>
    </section>
</div>
@endsection
