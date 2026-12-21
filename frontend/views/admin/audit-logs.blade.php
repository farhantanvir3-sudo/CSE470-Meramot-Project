{{--
=============================================================================
FEATURE R20: System Audit Logging & Security Compliance Monitor
=============================================================================
Assigned Member: Md. Nawshad Zaman Khan [Student ID: 23301622]
Sprint: Sprint 4 (Dec 10 – Dec 20, 2026)
Architectural Layer: View (Admin/AuditLogs)
Controller: AuditLogController@index, exportCsv
=============================================================================
--}}
@extends('layouts.app')

@section('title', 'System Audit Trail & Security Monitor | Meramot')

@section('content')
@php
    $aOpts = $auditFilterOptions ?? [];
    $aAct = $activeAuditFilters ?? [];
    $activeCategory = strtoupper((string) ($aAct['category'] ?? 'ALL'));
    $flaggedOnly = (bool) ($aAct['flagged'] ?? false);
    $searchTerm = (string) ($aAct['q'] ?? '');
    $kpiStats = $kpis ?? [
        'total_events' => 0,
        'approval_events' => 0,
        'payout_events' => 0,
        'moderation_events' => 0,
        'security_flagged' => 0,
        'unique_ips' => 0,
    ];
    $hasAnyFilter = $activeCategory !== 'ALL'
        || $flaggedOnly
        || $searchTerm !== ''
        || !empty($aAct['col_timestamp'])
        || !empty($aAct['col_action'])
        || !empty($aAct['col_resource'])
        || !empty($aAct['col_actor'])
        || !empty($aAct['col_ip'])
        || !empty($aAct['actions'])
        || !empty($aAct['ips']);
@endphp

<div class="mx-auto max-w-7xl px-3.5 py-4 sm:px-4 sm:py-6 md:px-6 space-y-4 sm:space-y-6" x-data="{ inspectAudit: null }">
    @include('admin.partials.nav')

    <!-- Header & Compliance Actions -->
    <div class="flex flex-col md:flex-row md:items-center justify-between gap-4 border-b border-[var(--border)] pb-4">
        <div>
            <div class="flex flex-wrap items-center gap-2">
                <span class="dev-only-badge inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-emerald-100 text-emerald-900 dark:bg-emerald-950/80 dark:text-emerald-300 border border-emerald-300 dark:border-emerald-800">
                    Feature R20
                </span>
                <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-[var(--mint-100)] text-[var(--accent-dark)] border border-[var(--border)]">
                    <i class="fa-solid fa-lock text-[10px]"></i> Append-Only Immutable Trail
                </span>
            </div>
            <h1 class="text-xl sm:text-2xl md:text-3xl font-bold text-[var(--foreground)] mt-2 flex items-center gap-2.5">
                <i class="fa-solid fa-shield-halved text-[var(--accent-dark)]"></i>
                <span>Platform Audit Logging &amp; Security Compliance Monitor</span>
            </h1>
            <p class="text-xs text-[var(--muted-foreground)] mt-1">
                <span class="dev-only-badge">Assigned to: <strong class="text-[var(--foreground)]">Md. Nawshad Zaman Khan [23301622]</strong> &bull;</span>
                Real-time immutable monitoring of admin approvals, payout disbursements, moderation sanctions, state diffs, and security alerts across <strong>{{ $kpiStats['unique_ips'] }}</strong> unique IP addresses.
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2.5 shrink-0">
            <a
                href="{{ route('admin.audit-logs.export', request()->query()) }}"
                class="inline-flex items-center gap-2 rounded-lg bg-[var(--accent-dark)] px-4 py-2.5 text-xs font-bold text-[var(--accent-foreground)] shadow-sm hover:opacity-90 transition"
            >
                <i class="fa-solid fa-file-csv"></i>
                <span>Export CSV Report</span>
            </a>
        </div>
    </div>

    <!-- Security & Governance KPI Cards -->
    <div class="grid grid-cols-2 lg:grid-cols-5 gap-3 sm:gap-4">
        <div class="rounded-xl border border-[var(--border)] bg-[var(--card)] p-4 shadow-2xs">
            <span class="text-[10px] font-bold uppercase tracking-wider text-[var(--muted-foreground)] block">Immutable Events</span>
            <p class="mt-1.5 text-2xl font-black font-mono text-[var(--foreground)]">{{ number_format($kpiStats['total_events']) }}</p>
            <span class="text-[11px] text-[var(--muted-foreground)]">Append-only database records</span>
        </div>

        <div class="rounded-xl border border-[var(--border)] bg-[var(--card)] p-4 shadow-2xs">
            <span class="text-[10px] font-bold uppercase tracking-wider text-[var(--muted-foreground)] block">Admin Approvals</span>
            <p class="mt-1.5 text-2xl font-black font-mono text-emerald-700 dark:text-emerald-400">{{ number_format($kpiStats['approval_events']) }}</p>
            <span class="text-[11px] text-[var(--muted-foreground)]">Vendor, rider &amp; voucher actions</span>
        </div>

        <div class="rounded-xl border border-[var(--border)] bg-[var(--card)] p-4 shadow-2xs">
            <span class="text-[10px] font-bold uppercase tracking-wider text-[var(--muted-foreground)] block">Payouts &amp; Finance</span>
            <p class="mt-1.5 text-2xl font-black font-mono text-teal-700 dark:text-teal-400">{{ number_format($kpiStats['payout_events']) }}</p>
            <span class="text-[11px] text-[var(--muted-foreground)]">Disbursements &amp; escrow refunds</span>
        </div>

        <div class="rounded-xl border border-[var(--border)] bg-[var(--card)] p-4 shadow-2xs">
            <span class="text-[10px] font-bold uppercase tracking-wider text-[var(--muted-foreground)] block">Moderation</span>
            <p class="mt-1.5 text-2xl font-black font-mono text-amber-700 dark:text-amber-400">{{ number_format($kpiStats['moderation_events']) }}</p>
            <span class="text-[11px] text-[var(--muted-foreground)]">Disputes, bans &amp; delistings</span>
        </div>

        <div class="col-span-2 lg:col-span-1 rounded-xl border {{ $kpiStats['security_flagged'] > 0 ? 'border-rose-400/70 bg-rose-50/70 dark:bg-rose-950/30 dark:border-rose-800/70' : 'border-[var(--border)] bg-[var(--card)]' }} p-4 shadow-2xs">
            <span class="text-[10px] font-bold uppercase tracking-wider {{ $kpiStats['security_flagged'] > 0 ? 'text-rose-800 dark:text-rose-300' : 'text-[var(--muted-foreground)]' }} block">Security &amp; Risk Alerts</span>
            <p class="mt-1.5 text-2xl font-black font-mono {{ $kpiStats['security_flagged'] > 0 ? 'text-rose-700 dark:text-rose-400' : 'text-[var(--foreground)]' }}">{{ number_format($kpiStats['security_flagged']) }}</p>
            <span class="text-[11px] text-[var(--muted-foreground)]">Failed auth, 403 blocks &amp; bans</span>
        </div>
    </div>

    <!-- Category Pills & Global Search -->
    <div class="rounded-xl border border-[var(--border)] bg-[var(--card)] p-4 shadow-2xs space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-2 text-xs">
                @foreach([
                    'ALL' => ['label' => 'All Events', 'icon' => 'fa-layer-group'],
                    'APPROVAL' => ['label' => 'Approvals', 'icon' => 'fa-check-double'],
                    'PAYOUT' => ['label' => 'Payouts', 'icon' => 'fa-money-bill-transfer'],
                    'MODERATION' => ['label' => 'Moderation', 'icon' => 'fa-gavel'],
                    'SECURITY' => ['label' => 'Security', 'icon' => 'fa-key'],
                ] as $catKey => $catMeta)
                    <a
                        href="{{ route('admin.audit-logs', array_merge(request()->except(['page', 'category']), ['category' => $catKey])) }}"
                        class="inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 font-bold transition {{ $activeCategory === $catKey && !$flaggedOnly ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] shadow-2xs' : 'border border-[var(--border)] bg-[var(--mint-100)] text-[var(--foreground)] hover:bg-[var(--mint-200)]' }}"
                    >
                        <i class="fa-solid {{ $catMeta['icon'] }} text-[10px]"></i>
                        <span>{{ $catMeta['label'] }}</span>
                    </a>
                @endforeach

                <a
                    href="{{ route('admin.audit-logs', array_merge(request()->except(['page', 'flagged']), ['flagged' => $flaggedOnly ? '0' : '1'])) }}"
                    class="inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 font-bold transition {{ $flaggedOnly ? 'bg-rose-600 text-white shadow-2xs' : 'border border-rose-300 dark:border-rose-800 bg-rose-50 dark:bg-rose-950/50 text-rose-800 dark:text-rose-300 hover:bg-rose-100 dark:hover:bg-rose-900/50' }}"
                >
                    <i class="fa-solid fa-triangle-exclamation text-[10px]"></i>
                    <span>Flagged Alerts ({{ $kpiStats['security_flagged'] }})</span>
                </a>
            </div>

            <form method="GET" action="{{ route('admin.audit-logs') }}" class="flex flex-wrap items-center gap-2 w-full md:w-auto">
                @if($activeCategory !== 'ALL')
                    <input type="hidden" name="category" value="{{ $activeCategory }}">
                @endif
                @if($flaggedOnly)
                    <input type="hidden" name="flagged" value="1">
                @endif
                <div class="relative flex-1 md:w-64">
                    <span class="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none text-[var(--muted-foreground)]">
                        <i class="fa-solid fa-magnifying-glass text-xs"></i>
                    </span>
                    <input
                        type="text"
                        name="q"
                        value="{{ $searchTerm }}"
                        placeholder="Search action, IP, actor, payload..."
                        class="w-full rounded-lg border border-[var(--border)] bg-[var(--mint-100)] pl-8 pr-3 py-1.5 text-xs text-[var(--foreground)] placeholder:text-[var(--muted-foreground)] focus:outline-none focus:ring-2 focus:ring-[var(--accent-dark)]"
                    >
                </div>
                <button type="submit" class="rounded-lg bg-[var(--accent-dark)] px-3.5 py-1.5 text-xs font-bold text-[var(--accent-foreground)] hover:opacity-90 transition">
                    Search
                </button>
                @if($hasAnyFilter)
                    <a href="{{ route('admin.audit-logs') }}" class="rounded-lg border border-[var(--border)] bg-[var(--mint-100)] px-3 py-1.5 text-xs font-semibold text-[var(--foreground)] hover:bg-[var(--mint-200)] transition">
                        Reset
                    </a>
                @endif
            </form>
        </div>
    </div>

    <!-- Immutable Audit Trail Table -->
    <div data-live-region="admin-audit-logs" class="rounded-xl border border-[var(--border)] bg-[var(--card)] shadow-sm overflow-hidden">
        <div class="overflow-x-auto">
            <table
                data-server-filter-table="true"
                data-filter-action="{{ route('admin.audit-logs') }}"
                class="min-w-full divide-y divide-[var(--border)] text-xs"
            >
                <thead class="bg-[var(--mint-100)] text-[var(--muted-foreground)] uppercase font-bold">
                    <tr>
                        <th
                            class="px-5 py-3.5 text-left whitespace-nowrap"
                            data-col-key="timestamp"
                            data-col-search-param="col_timestamp"
                            data-col-search-value="{{ $aAct['col_timestamp'] ?? '' }}"
                            data-col-sort-key="timestamp"
                        >Timestamp</th>
                        <th
                            class="px-5 py-3.5 text-left whitespace-nowrap"
                            data-col-key="action"
                            data-col-search-param="col_action"
                            data-col-search-value="{{ $aAct['col_action'] ?? '' }}"
                            data-col-check-param="actions"
                            data-col-options='@json($aOpts["actions"] ?? [])'
                            data-col-selected='@json($aAct["actions"] ?? [])'
                            data-col-sort-key="action"
                        >Action</th>
                        <th
                            class="px-5 py-3.5 text-left whitespace-nowrap"
                            data-col-key="resource"
                            data-col-search-param="col_resource"
                            data-col-search-value="{{ $aAct['col_resource'] ?? '' }}"
                            data-col-sort-key="resource"
                        >Resource</th>
                        <th
                            class="px-5 py-3.5 text-left whitespace-nowrap"
                            data-col-key="actor"
                            data-col-search-param="col_actor"
                            data-col-search-value="{{ $aAct['col_actor'] ?? '' }}"
                        >Actor</th>
                        <th
                            class="px-5 py-3.5 text-left whitespace-nowrap"
                            data-col-key="ip"
                            data-col-search-param="col_ip"
                            data-col-search-value="{{ $aAct['col_ip'] ?? '' }}"
                            data-col-check-param="ips"
                            data-col-options='@json($aOpts["ips"] ?? [])'
                            data-col-selected='@json($aAct["ips"] ?? [])'
                            data-col-sort-key="ip"
                        >IP Address</th>
                        <th class="px-5 py-3.5 text-left whitespace-nowrap">State Diff / Payloads</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-[var(--border)] font-mono">
                    @forelse($logs ?? [] as $audit)
                        @php
                            $cat = $audit->category();
                            $sev = $audit->severity();
                            $isSuspicious = $audit->isSuspicious();
                            $diffs = $audit->changedFieldsDiff();
                            $catClass = match ($cat) {
                                'SECURITY' => 'bg-rose-100 text-rose-900 dark:bg-rose-950/80 dark:text-rose-300 border-rose-300 dark:border-rose-800',
                                'PAYOUT' => 'bg-teal-100 text-teal-900 dark:bg-teal-950/80 dark:text-teal-300 border-teal-300 dark:border-teal-800',
                                'MODERATION' => 'bg-amber-100 text-amber-900 dark:bg-amber-950/80 dark:text-amber-300 border-amber-300 dark:border-amber-800',
                                'APPROVAL' => 'bg-emerald-100 text-emerald-900 dark:bg-emerald-950/80 dark:text-emerald-300 border-emerald-300 dark:border-emerald-800',
                                default => 'bg-[var(--mint-100)] text-[var(--foreground)] border-[var(--border)]',
                            };
                            $inspectPayload = [
                                'id' => $audit->id,
                                'timestamp' => $audit->created_at?->format('Y-m-d H:i:s'),
                                'action' => $audit->action ?? 'SYSTEM_EVENT',
                                'category' => $cat,
                                'severity' => $sev,
                                'resource' => $audit->target_resource ?? 'platform',
                                'actor' => $audit->actor?->email ?? 'System',
                                'ip' => $audit->ip_address ?? '127.0.0.1',
                                'before' => $audit->payload_before,
                                'after' => $audit->payload_after,
                            ];
                        @endphp
                        <tr class="hover:bg-[var(--mint-50)]/70 transition {{ $isSuspicious ? 'bg-rose-50/40 dark:bg-rose-950/15' : '' }}">
                            <td class="px-5 py-3.5 text-[var(--muted-foreground)] whitespace-nowrap text-[11px]">
                                <div>{{ $audit->created_at?->format('Y-m-d H:i:s') }}</div>
                                <span class="text-[10px] opacity-75">#{{ str_pad((string) $audit->id, 4, '0', STR_PAD_LEFT) }}</span>
                            </td>
                            <td class="px-5 py-3.5 whitespace-nowrap">
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <span class="font-bold text-[var(--foreground)]">{{ $audit->action ?? 'SYSTEM_EVENT' }}</span>
                                    @if($isSuspicious)
                                        <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[9px] font-black uppercase bg-rose-600 text-white font-sans">
                                            {{ $sev }}
                                        </span>
                                    @endif
                                </div>
                                <span class="mt-1 inline-flex items-center px-2 py-0.5 rounded-full border text-[9px] font-bold uppercase font-sans {{ $catClass }}">
                                    {{ $cat }}
                                </span>
                            </td>
                            <td class="px-5 py-3.5 text-[var(--muted-foreground)] whitespace-nowrap">{{ $audit->target_resource ?? 'platform' }}</td>
                            <td class="px-5 py-3.5 text-[var(--foreground)] font-sans whitespace-nowrap">
                                <span class="font-medium">{{ $audit->actor->email ?? 'System' }}</span>
                                @if($audit->actor?->role)
                                    <span class="block text-[10px] text-[var(--muted-foreground)] uppercase">{{ $audit->actor->role }}</span>
                                @endif
                            </td>
                            <td class="px-5 py-3.5 text-[var(--muted-foreground)] whitespace-nowrap">{{ $audit->ip_address ?? '127.0.0.1' }}</td>
                            <td class="px-5 py-3.5 font-sans max-w-xs">
                                @if(!empty($diffs))
                                    <div class="space-y-1">
                                        @foreach(array_slice($diffs, 0, 2) as $d)
                                            <div class="text-[11px] leading-snug truncate" title="{{ $d['field'] }}: {{ $d['before'] }} -> {{ $d['after'] }}">
                                                <span class="font-mono font-bold text-[var(--foreground)]">{{ $d['field'] }}:</span>
                                                @if($d['before'] !== 'null')
                                                    <span class="line-through text-rose-700 dark:text-rose-400">{{ \Illuminate\Support\Str::limit($d['before'], 20) }}</span>
                                                    <span class="text-[var(--muted-foreground)]">&rarr;</span>
                                                @endif
                                                <span class="text-emerald-700 dark:text-emerald-400 font-semibold">{{ \Illuminate\Support\Str::limit($d['after'], 28) }}</span>
                                            </div>
                                        @endforeach
                                    </div>
                                @else
                                    <span class="text-[11px] text-[var(--muted-foreground)] italic">No state payload diff</span>
                                @endif

                                @if($audit->payload_before || $audit->payload_after)
                                    <button
                                        type="button"
                                        @click='inspectAudit = @json($inspectPayload)'
                                        class="mt-1 inline-flex items-center gap-1 text-[10px] font-bold text-[var(--accent-dark)] hover:underline"
                                    >
                                        <i class="fa-solid fa-code text-[9px]"></i>
                                        <span>Inspect JSON</span>
                                    </button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-6 py-10 text-center text-[var(--muted-foreground)] font-sans space-y-2">
                                <p class="font-semibold text-[var(--foreground)]">No compliance audit events match the selected filters.</p>
                                <p class="text-xs">Administrative approvals, payouts, moderation sanctions, and security alerts are automatically recorded here.</p>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if(isset($logs) && method_exists($logs, 'links'))
            <div class="px-6 py-3 border-t border-[var(--border)] bg-[var(--mint-50)]/40">
                {{ $logs->links() }}
            </div>
        @endif
    </div>

    <!-- JSON State-Diff Inspector Modal -->
    <div
        x-show="inspectAudit !== null"
        x-cloak
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 backdrop-blur-xs p-4"
        @keydown.escape.window="inspectAudit = null"
    >
        <div
            @click.away="inspectAudit = null"
            class="w-full max-w-2xl rounded-2xl border border-[var(--border)] bg-[var(--card)] shadow-2xl overflow-hidden"
        >
            <div class="flex items-center justify-between px-5 py-4 border-b border-[var(--border)] bg-[var(--mint-100)]">
                <div>
                    <span class="text-[10px] font-bold uppercase tracking-wider text-[var(--muted-foreground)]">Immutable Audit Record #<span x-text="inspectAudit?.id"></span></span>
                    <h3 class="text-sm font-black font-mono text-[var(--foreground)]" x-text="inspectAudit?.action"></h3>
                </div>
                <button type="button" @click="inspectAudit = null" class="h-8 w-8 rounded-lg border border-[var(--border)] bg-[var(--card)] text-[var(--foreground)] hover:bg-[var(--mint-200)]">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>
            <div class="p-5 space-y-4 text-xs max-h-[75vh] overflow-y-auto">
                <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 font-mono text-[11px]">
                    <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-50)] p-2.5">
                        <span class="block text-[9px] uppercase text-[var(--muted-foreground)] font-sans font-bold">Actor</span>
                        <span class="font-bold text-[var(--foreground)] break-all" x-text="inspectAudit?.actor"></span>
                    </div>
                    <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-50)] p-2.5">
                        <span class="block text-[9px] uppercase text-[var(--muted-foreground)] font-sans font-bold">IP Address</span>
                        <span class="font-bold text-[var(--foreground)]" x-text="inspectAudit?.ip"></span>
                    </div>
                    <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-50)] p-2.5">
                        <span class="block text-[9px] uppercase text-[var(--muted-foreground)] font-sans font-bold">Resource</span>
                        <span class="font-bold text-[var(--foreground)] break-all" x-text="inspectAudit?.resource"></span>
                    </div>
                    <div class="rounded-lg border border-[var(--border)] bg-[var(--mint-50)] p-2.5">
                        <span class="block text-[9px] uppercase text-[var(--muted-foreground)] font-sans font-bold">Timestamp</span>
                        <span class="font-bold text-[var(--foreground)]" x-text="inspectAudit?.timestamp"></span>
                    </div>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <span class="block text-[11px] font-bold uppercase text-rose-700 dark:text-rose-400 mb-1.5">Payload Before</span>
                        <pre class="rounded-xl border border-[var(--border)] bg-[var(--mint-50)] p-3 text-[11px] font-mono text-[var(--foreground)] overflow-x-auto" x-text="inspectAudit?.before ? JSON.stringify(inspectAudit.before, null, 2) : 'null'"></pre>
                    </div>
                    <div>
                        <span class="block text-[11px] font-bold uppercase text-emerald-700 dark:text-emerald-400 mb-1.5">Payload After</span>
                        <pre class="rounded-xl border border-[var(--border)] bg-[var(--mint-50)] p-3 text-[11px] font-mono text-[var(--foreground)] overflow-x-auto" x-text="inspectAudit?.after ? JSON.stringify(inspectAudit.after, null, 2) : 'null'"></pre>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
