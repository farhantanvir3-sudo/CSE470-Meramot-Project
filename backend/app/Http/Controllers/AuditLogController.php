<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Support\BdTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * ============================================================================
 * FEATURE R20: System Audit Logging & Security Compliance Monitor
 * ============================================================================
 * Assigned Member: Md. Nawshad Zaman Khan [Student ID: 23301622]
 * Sprint: Sprint 4 (Dec 10 – Dec 20, 2026)
 * Architectural Layer: Controller (AuditLogController)
 * Models Touched: AuditLog
 * View Rendered: frontend/views/admin/audit-logs.blade.php
 *
 * Implements:
 * 1. index(): Immutable audit trail with IP forensics, category/risk filters,
 *    before/after state diffs, and KPI summary counters.
 * 2. logEvent(): Static compliance helper for state-altering & security events.
 * 3. exportCsv(): Streamable compliance CSV export with formula neutralization.
 * ============================================================================
 */
class AuditLogController extends Controller
{
    /**
     * Neutralize spreadsheet formula injection characters in CSV cells.
     */
    private function sanitizeCsvCell(mixed $value): string
    {
        $str = (string) ($value ?? '');
        if ($str === '') {
            return '';
        }

        $trimmedLeft = ltrim($str, " \t\n\r\0\x0B");
        if (
            in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)
            || ($trimmedLeft !== '' && in_array($trimmedLeft[0], ['=', '+', '-', '@'], true))
        ) {
            return "'" . $str;
        }

        return $str;
    }

    /**
     * Build the filtered AuditLog query shared by index() and exportCsv().
     */
    private function buildFilteredQuery(Request $request): array
    {
        $colTimestamp = trim((string) $request->query('col_timestamp', ''));
        $colAction = trim((string) $request->query('col_action', ''));
        $colResource = trim((string) $request->query('col_resource', ''));
        $colActor = trim((string) $request->query('col_actor', ''));
        $colIp = trim((string) $request->query('col_ip', ''));
        $category = strtoupper(trim((string) $request->query('category', 'ALL')));
        $flaggedOnly = $request->boolean('flagged');
        $search = trim((string) $request->query('q', ''));
        $selectedActions = array_values(array_filter(array_map('strval', (array) $request->query('actions', []))));
        $selectedIps = array_values(array_filter(array_map('strval', (array) $request->query('ips', []))));
        $sortCol = (string) $request->query('sort_col', '');
        $sortDir = strtolower((string) $request->query('sort_dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        $query = AuditLog::with('actor');

        if ($colTimestamp !== '') {
            $tsNeedle = '%' . strtolower($colTimestamp) . '%';
            $query->whereRaw("LOWER(COALESCE(CAST(created_at AS TEXT), '')) LIKE ?", [$tsNeedle]);
        }

        if ($colAction !== '') {
            $actNeedle = '%' . strtolower($colAction) . '%';
            $query->whereRaw("LOWER(COALESCE(action, '')) LIKE ?", [$actNeedle]);
        }

        if ($selectedActions !== []) {
            $query->whereIn('action', $selectedActions);
        }

        if ($colResource !== '') {
            $resNeedle = '%' . strtolower($colResource) . '%';
            $query->whereRaw("LOWER(COALESCE(target_resource, '')) LIKE ?", [$resNeedle]);
        }

        if ($colActor !== '') {
            $actorNeedle = '%' . strtolower($colActor) . '%';
            $query->where(function (Builder $q) use ($actorNeedle, $colActor) {
                $q->whereHas('actor', function ($aq) use ($actorNeedle) {
                    $aq->whereRaw("LOWER(COALESCE(email, '')) LIKE ?", [$actorNeedle])
                       ->orWhereRaw("LOWER(COALESCE(name, '')) LIKE ?", [$actorNeedle]);
                });
                if (str_contains('system', strtolower($colActor))) {
                    $q->orWhereNull('actor_id');
                }
            });
        }

        if ($colIp !== '') {
            $ipNeedle = '%' . strtolower($colIp) . '%';
            $query->whereRaw("LOWER(COALESCE(ip_address, '')) LIKE ?", [$ipNeedle]);
        }

        if ($selectedIps !== []) {
            $query->whereIn('ip_address', $selectedIps);
        }

        if ($flaggedOnly) {
            $query->securityFlagged();
        }

        if (in_array($category, [
            AuditLog::CATEGORY_APPROVAL,
            AuditLog::CATEGORY_PAYOUT,
            AuditLog::CATEGORY_MODERATION,
            AuditLog::CATEGORY_SECURITY,
        ], true)) {
            $this->applyCategoryFilter($query, $category);
        } else {
            $category = 'ALL';
        }

        if ($search !== '') {
            $needle = '%' . strtolower($search) . '%';
            $query->where(function (Builder $q) use ($needle) {
                $q->whereRaw("LOWER(COALESCE(action, '')) LIKE ?", [$needle])
                  ->orWhereRaw("LOWER(COALESCE(target_resource, '')) LIKE ?", [$needle])
                  ->orWhereRaw("LOWER(COALESCE(ip_address, '')) LIKE ?", [$needle])
                  ->orWhereRaw("LOWER(COALESCE(CAST(payload_before AS TEXT), '')) LIKE ?", [$needle])
                  ->orWhereRaw("LOWER(COALESCE(CAST(payload_after AS TEXT), '')) LIKE ?", [$needle])
                  ->orWhereHas('actor', function ($aq) use ($needle) {
                      $aq->whereRaw("LOWER(COALESCE(email, '')) LIKE ?", [$needle])
                         ->orWhereRaw("LOWER(COALESCE(name, '')) LIKE ?", [$needle]);
                  });
            });
        }

        if ($sortCol === 'timestamp') {
            $query->orderBy('created_at', $sortDir)->orderBy('id', $sortDir);
        } elseif ($sortCol === 'action') {
            $query->orderBy('action', $sortDir)->orderByDesc('id');
        } elseif ($sortCol === 'resource') {
            $query->orderBy('target_resource', $sortDir)->orderByDesc('id');
        } elseif ($sortCol === 'ip') {
            $query->orderBy('ip_address', $sortDir)->orderByDesc('id');
        } else {
            $query->orderByDesc('created_at')->orderByDesc('id');
        }

        $activeAuditFilters = [
            'col_timestamp' => $colTimestamp,
            'col_action' => $colAction,
            'col_resource' => $colResource,
            'col_actor' => $colActor,
            'col_ip' => $colIp,
            'actions' => $selectedActions,
            'ips' => $selectedIps,
            'category' => $category,
            'flagged' => $flaggedOnly,
            'q' => $search,
        ];

        return [$query, $activeAuditFilters];
    }

    private function applyCategoryFilter(Builder $query, string $category): void
    {
        $patterns = match ($category) {
            AuditLog::CATEGORY_SECURITY => ['%login%', '%logout%', '%password%', '%unauthorized%', '%privilege%', '%security%', '%audit_export%'],
            AuditLog::CATEGORY_PAYOUT => ['%payout%', '%disburse%', '%settle%', '%commission%', '%refund%', '%payment%', '%ledger%'],
            AuditLog::CATEGORY_MODERATION => ['%ban%', '%moderation%', '%review%', '%dispute%', '%delist%', '%restore_shop%', '%suspend%', '%warn%'],
            AuditLog::CATEGORY_APPROVAL => ['%approve%', '%reject%', '%vendor_%', '%rider_%', '%voucher%', '%sms_pro%', '%status%'],
            default => [],
        };

        if ($patterns !== []) {
            $query->where(function (Builder $q) use ($patterns) {
                foreach ($patterns as $pattern) {
                    $q->orWhereRaw("LOWER(COALESCE(action, '')) LIKE ?", [$pattern]);
                }
            });
        }
    }

    /**
     * Display system security and compliance audit trail.
     * Route: GET /admin/audit-logs
     */
    public function index(Request $request)
    {
        [$query, $activeAuditFilters] = $this->buildFilteredQuery($request);

        $logs = $query->paginate(25)->withQueryString();

        $auditFilterOptions = [
            'actions' => AuditLog::whereNotNull('action')
                ->where('action', '!=', '')
                ->distinct()
                ->orderBy('action')
                ->pluck('action')
                ->map(fn ($a) => ['value' => (string) $a, 'label' => (string) $a])
                ->all(),
            'ips' => AuditLog::whereNotNull('ip_address')
                ->where('ip_address', '!=', '')
                ->distinct()
                ->orderBy('ip_address')
                ->pluck('ip_address')
                ->map(fn ($ip) => ['value' => (string) $ip, 'label' => (string) $ip])
                ->all(),
        ];

        $allForMetrics = AuditLog::select(['id', 'action', 'ip_address'])->get();
        $kpis = [
            'total_events' => $allForMetrics->count(),
            'approval_events' => $allForMetrics->filter(fn ($l) => $l->category() === AuditLog::CATEGORY_APPROVAL)->count(),
            'payout_events' => $allForMetrics->filter(fn ($l) => $l->category() === AuditLog::CATEGORY_PAYOUT)->count(),
            'moderation_events' => $allForMetrics->filter(fn ($l) => $l->category() === AuditLog::CATEGORY_MODERATION)->count(),
            'security_flagged' => $allForMetrics->filter(fn ($l) => $l->isSuspicious())->count(),
            'unique_ips' => $allForMetrics->pluck('ip_address')->filter()->unique()->count(),
        ];

        return view('admin.audit-logs', compact('logs', 'auditFilterOptions', 'activeAuditFilters', 'kpis'));
    }

    /**
     * Export filtered immutable audit trail as CSV for security compliance.
     * Route: GET /admin/audit-logs/export
     */
    public function exportCsv(Request $request)
    {
        [$query, $activeAuditFilters] = $this->buildFilteredQuery($request);
        $rows = $query->take(1000)->get();

        self::logEvent(
            $request->user()?->id,
            'audit_export_csv',
            'audit_logs:export',
            null,
            [
                'exported_count' => $rows->count(),
                'category' => $activeAuditFilters['category'] ?? 'ALL',
                'flagged_only' => (bool) ($activeAuditFilters['flagged'] ?? false),
            ],
            $request->ip()
        );

        $filename = 'meramot-audit-logs-' . BdTime::format(now(), 'Ymd-His', now()->format('Ymd-His')) . '.csv';

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, [
                'ID',
                'Timestamp',
                'Category',
                'Severity',
                'Action',
                'Target Resource',
                'Actor Email',
                'IP Address',
                'Payload Before',
                'Payload After',
            ]);

            foreach ($rows as $row) {
                $beforeJson = $row->payload_before ? json_encode($row->payload_before, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '';
                $afterJson = $row->payload_after ? json_encode($row->payload_after, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '';

                fputcsv($out, [
                    $row->id,
                    BdTime::format($row->created_at, 'Y-m-d H:i:s', ''),
                    $row->category(),
                    $row->severity(),
                    $this->sanitizeCsvCell($row->action),
                    $this->sanitizeCsvCell($row->target_resource),
                    $this->sanitizeCsvCell($row->actor?->email ?? 'System'),
                    $this->sanitizeCsvCell($row->ip_address ?? '127.0.0.1'),
                    $this->sanitizeCsvCell($beforeJson),
                    $this->sanitizeCsvCell($afterJson),
                ]);
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * Security compliance helper executed upon state-altering or security events.
     */
    public static function logEvent(
        ?int $userId,
        string $action,
        string $targetResource = 'platform',
        ?array $before = null,
        ?array $after = null,
        ?string $ipAddress = null
    ): ?AuditLog {
        return AuditLog::record($userId, $action, $targetResource, $before, $after, $ipAddress);
    }
}
