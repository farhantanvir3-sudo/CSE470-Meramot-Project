@php
    $partsList = is_array($partsItems ?? null) ? $partsItems : [];
    $partsTotal = round((float) ($partsCost ?? collect($partsList)->sum('cost')), 2);
    $laborTotal = round((float) ($laborCost ?? 0), 2);
    $warrantyActive = (bool) ($hasWarranty ?? false) && (int) ($warrantyDays ?? 0) > 0;
    $warrantyPeriod = $warrantyActive ? (int) ($warrantyDays ?? 0) : 0;
    $warrantySummary = \App\Models\Bid::formatPartsWarrantySummary($partsList, $warrantyActive, $warrantyPeriod);
    $theme = $theme ?? 'mint';
    $tileThemeCls = $theme === 'amber'
        ? '!border-amber-300/90 dark:!border-amber-600/60 bg-amber-50/45 dark:bg-amber-950/20'
        : '';
    $compact = (bool) ($compact ?? false);
@endphp

<div class="meramot-console-tile {{ $tileThemeCls }} {{ $compact ? 'p-3.5 space-y-2' : 'p-4 space-y-2.5' }} text-xs">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <span class="text-[10px] font-bold uppercase tracking-[0.14em] text-[var(--accent-dark)]">
            Parts Pricing Breakdown
        </span>
        <span class="text-[11px] font-bold text-[var(--foreground)] tabular-nums">
            Parts Subtotal: ৳{{ number_format($partsTotal, 2) }}
        </span>
    </div>

    @if(count($partsList) > 0)
        <ol class="space-y-2">
            @foreach($partsList as $index => $part)
                @php
                    $partDays = array_key_exists('warranty_days', $part)
                        ? (int) $part['warranty_days']
                        : ($warrantyActive ? $warrantyPeriod : 0);
                    $partWarranty = array_key_exists('has_warranty', $part)
                        ? ((bool) $part['has_warranty'] && $partDays > 0)
                        : ($warrantyActive && $partDays > 0);
                @endphp
                <li class="flex flex-wrap items-start justify-between gap-2 text-[11px]">
                    <div class="flex flex-wrap items-center gap-1.5 min-w-0 flex-1">
                        <span class="text-[var(--foreground)] min-w-0 break-words">
                            <span class="font-bold text-[var(--accent-dark)] tabular-nums mr-1">{{ $index + 1 }}.</span>{{ $part['name'] ?? ('Part #' . ($index + 1)) }}
                        </span>
                        <span class="inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-[10px] font-bold shrink-0 tabular-nums {{ $partWarranty ? 'bg-emerald-100 dark:bg-emerald-950/60 text-emerald-900 dark:text-emerald-200 border border-emerald-300 dark:border-emerald-700/50' : 'bg-[var(--mint-100)] text-[var(--muted-foreground)] border border-[var(--border)]' }}">
                            <i class="{{ $partWarranty ? 'fa-solid fa-shield-halved text-[9px] text-emerald-700 dark:text-emerald-400' : 'fa-regular fa-circle-xmark text-[9px]' }}"></i>
                            {{ $partWarranty ? "{$partDays}d warranty" : 'No warranty' }}
                        </span>
                    </div>
                    <span class="font-semibold text-[var(--foreground)] shrink-0 tabular-nums">
                        ৳{{ number_format((float) ($part['cost'] ?? 0), 2) }}
                    </span>
                </li>
            @endforeach
        </ol>
    @else
        <p class="text-[11px] text-[var(--muted-foreground)] italic">
            No separate replacement parts required (bench service &amp; labor only).
        </p>
    @endif

    <div class="flex flex-wrap items-center justify-between gap-2 border-t border-[var(--border)]/60 pt-2 text-[11px]">
        <span class="text-[var(--muted-foreground)] tabular-nums">
            Bench Labor: <strong class="text-[var(--foreground)]">৳{{ number_format($laborTotal, 2) }}</strong>
        </span>
        <span class="inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-[10px] font-bold tabular-nums {{ $warrantyActive ? 'bg-emerald-100 dark:bg-emerald-950/60 text-emerald-900 dark:text-emerald-200 border border-emerald-300 dark:border-emerald-700/50' : 'bg-[var(--mint-100)] text-[var(--muted-foreground)] border border-[var(--border)]' }}">
            <i class="{{ $warrantyActive ? 'fa-solid fa-circle-check text-emerald-700 dark:text-emerald-400' : 'fa-regular fa-circle-xmark' }}"></i>
            {{ $warrantySummary }}
        </span>
    </div>
</div>
