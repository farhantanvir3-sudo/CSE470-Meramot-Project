@if(\App\Services\SandboxDemoService::isEnabled())
@php
    $initialSandboxOtps = \App\Services\SandboxDemoService::getOtps();
@endphp
<div
    id="meramot-sandbox-otp-hud"
    data-sandbox-otp-hud
    x-data="{
        expanded: false,
        copiedId: null,
        otps: @js($initialSandboxOtps),
        pollTimer: null,
        init() {
            this.fetchOtps();
            this.pollTimer = setInterval(() => {
                if (!document.hidden) this.fetchOtps();
            }, 2500);
        },
        async fetchOtps() {
            try {
                const resp = await fetch('/dev/sandbox-demo/otps', {
                    headers: { 'Accept': 'application/json' },
                    credentials: 'same-origin'
                });
                if (!resp.ok) return;
                const data = await resp.json();
                if (data && data.ok && Array.isArray(data.otps)) {
                    this.otps = data.otps;
                }
            } catch (e) {}
        },
        async copyCode(item) {
            try {
                await navigator.clipboard.writeText(String(item.code || ''));
                this.copiedId = item.id;
                setTimeout(() => { if (this.copiedId === item.id) this.copiedId = null; }, 1600);
            } catch (e) {}
        },
        async clearAll() {
            try {
                await fetch('/dev/sandbox-demo/clear', {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]')?.content || ''
                    },
                    credentials: 'same-origin'
                });
                this.otps = [];
            } catch (e) {}
        }
    }"
    class="fixed bottom-[calc(4.5rem+env(safe-area-inset-bottom))] md:bottom-5 left-4 z-[92] w-[calc(100vw-2rem)] max-w-xs sm:max-w-sm text-xs select-none"
>
    <div class="rounded-[20px] border border-[#14532d]/45 dark:border-[#39ff7a]/55 bg-[#f7fef4]/95 dark:bg-[#101c15]/95 backdrop-blur-xl shadow-2xl overflow-hidden">
        <!-- Compact Header / Latest OTP Strip -->
        <div class="px-3.5 py-2.5 flex items-center justify-between gap-2 bg-[#163625] text-white">
            <button type="button" @click="expanded = !expanded" class="flex items-center gap-2 min-w-0 text-left flex-1 cursor-pointer" data-console-plain>
                <span class="flex h-2 w-2 rounded-full bg-[#39ff7a] shrink-0"></span>
                <span class="font-bold tracking-wide uppercase text-[10px] truncate">Sandbox OTP HUD</span>
                <span class="rounded-full bg-white/15 px-2 py-0.5 text-[10px] font-mono font-bold tabular-nums" x-text="otps.length">0</span>
            </button>
            <div class="flex items-center gap-1.5 shrink-0">
                <a href="/dev/sandbox-demo/inbox" target="_blank" rel="noopener" title="Open full Sandbox OTP Inbox"
                   class="rounded-md bg-white/15 hover:bg-white/25 px-2 py-0.5 text-[10px] font-semibold text-white transition" data-console-plain>
                    Inbox
                </a>
                <button type="button" @click="expanded = !expanded" aria-label="Toggle Sandbox OTP list"
                        class="rounded-md bg-white/15 hover:bg-white/25 px-1.5 py-0.5 text-[10px] text-white transition cursor-pointer" data-console-plain>
                    <i class="fa-solid" :class="expanded ? 'fa-chevron-up' : 'fa-chevron-down'"></i>
                </button>
            </div>
        </div>

        <!-- Latest OTP Preview -->
        <div class="p-3 space-y-2">
            <template x-if="otps.length === 0">
                <div class="text-[11px] text-[var(--muted-foreground)] flex items-center justify-between gap-2">
                    <span>No OTPs captured yet. Trigger any OTP flow.</span>
                    <button type="button" @click="fetchOtps()" class="font-semibold text-[var(--accent-dark)] hover:underline cursor-pointer" data-console-plain>Sync</button>
                </div>
            </template>

            <template x-if="otps.length > 0">
                <div class="flex items-center justify-between gap-2.5">
                    <div class="min-w-0">
                        <div class="flex items-center gap-1.5">
                            <span class="rounded px-1.5 py-0.5 text-[9px] font-bold uppercase bg-[var(--mint-100)] text-[var(--accent-dark)] border border-[var(--border)]" x-text="otps[0].channel"></span>
                            <span class="text-[11px] font-semibold text-[var(--foreground)] truncate" x-text="otps[0].type"></span>
                        </div>
                        <p class="text-[10px] text-[var(--muted-foreground)] truncate mt-0.5" x-text="otps[0].recipient + ' • ' + otps[0].created_at"></p>
                    </div>
                    <div class="flex items-center gap-1.5 shrink-0">
                        <code data-sandbox-latest-otp class="rounded-lg bg-[var(--mint-100)] border border-[var(--tile-border-idle)] px-2.5 py-1 text-base font-mono font-extrabold tracking-[0.18em] text-[var(--accent-dark)] tabular-nums select-all" x-text="otps[0].code"></code>
                        <button type="button" @click="copyCode(otps[0])"
                                class="rounded-lg bg-[var(--accent-dark)] text-[var(--accent-foreground)] px-2.5 py-1.5 text-[10px] font-bold hover:opacity-90 transition cursor-pointer" data-console-plain>
                            <span x-text="copiedId === otps[0].id ? 'Copied' : 'Copy'">Copy</span>
                        </button>
                    </div>
                </div>
            </template>

            <!-- Expanded OTP Feed -->
            <div x-show="expanded" x-cloak class="pt-2 border-t border-[var(--border)] space-y-2 max-h-64 overflow-y-auto">
                <template x-for="item in otps.slice(1)" :key="item.id">
                    <div class="rounded-xl border border-[var(--border)] bg-[var(--mint-50)] p-2.5 flex items-center justify-between gap-2">
                        <div class="min-w-0">
                            <div class="flex items-center gap-1.5">
                                <span class="rounded px-1.5 py-0.5 text-[9px] font-bold uppercase bg-[var(--mint-100)] text-[var(--accent-dark)]" x-text="item.channel"></span>
                                <span class="font-semibold text-[11px] text-[var(--foreground)] truncate" x-text="item.type"></span>
                            </div>
                            <p class="text-[10px] text-[var(--muted-foreground)] truncate" x-text="item.recipient + ' • ' + item.created_at"></p>
                        </div>
                        <div class="flex items-center gap-1.5 shrink-0">
                            <code class="font-mono font-bold text-xs text-[var(--accent-dark)] tracking-wider select-all" x-text="item.code"></code>
                            <button type="button" @click="copyCode(item)" class="rounded border border-[var(--border)] px-2 py-0.5 text-[10px] font-semibold text-[var(--foreground)] hover:bg-[var(--mint-100)] cursor-pointer" data-console-plain>
                                <span x-text="copiedId === item.id ? '✓' : 'Copy'">Copy</span>
                            </button>
                        </div>
                    </div>
                </template>

                <div class="flex items-center justify-between gap-2 pt-1 text-[10px]">
                    <button type="button" @click="clearAll()" x-show="otps.length > 0" class="font-semibold text-rose-700 dark:text-rose-400 hover:underline cursor-pointer" data-console-plain>
                        Clear captured OTPs
                    </button>
                    <form method="POST" action="{{ route('dev.sandbox-demo.toggle') }}" class="ml-auto inline">
                        @csrf
                        <input type="hidden" name="enabled" value="0">
                        <button type="submit" class="font-semibold text-[var(--muted-foreground)] hover:text-[var(--foreground)] hover:underline cursor-pointer" data-console-plain>
                            Turn Sandbox OFF
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>
@endif
