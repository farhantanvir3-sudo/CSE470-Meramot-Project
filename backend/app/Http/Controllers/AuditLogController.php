<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use Illuminate\Http\Request;

/**
 * ============================================================================
 * FEATURE R20: System Audit Logging & Security Compliance Monitor
 * ============================================================================
 * Assigned Member: Md. Nawshad Zaman Khan [Student ID: 23301622]
 * Sprint: Sprint 4 (Dec 10 – Dec 20, 2026)
 * Architectural Layer: Controller (AuditLogController)
 * Models Touched: AuditLog
 * View Rendered: resources/views/admin/audit-logs.blade.php
 *
 * INSTRUCTIONS FOR NAWSHAD:
 * 1. Implement index(): View immutable audit trail with IP address tracking,
 *    suspicious flag filters, and actor user info.
 * 2. Implement logEvent($userId, $action, $before, $after): Security compliance
 *    helper executed upon state-altering actions (e.g. payout, role change).
 * ============================================================================
 */
class AuditLogController extends Controller
{
    /**
     * Display system security and compliance audit trail.
     * Route: GET /admin/audit-logs
     */
    public function index(Request $request)
    {
        $colTimestamp = trim((string) $request->query('col_timestamp', ''));
        $colAction = trim((string) $request->query('col_action', ''));
        $colResource = trim((string) $request->query('col_resource', ''));
        $colActor = trim((string) $request->query('col_actor', ''));
        $colIp = trim((string) $request->query('col_ip', ''));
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
            $query->where(function ($q) use ($actorNeedle, $colActor) {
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

        if ($sortCol === 'timestamp') {
            $query->orderBy('created_at', $sortDir);
        } elseif ($sortCol === 'action') {
            $query->orderBy('action', $sortDir);
        } elseif ($sortCol === 'resource') {
            $query->orderBy('target_resource', $sortDir);
        } elseif ($sortCol === 'ip') {
            $query->orderBy('ip_address', $sortDir);
        } else {
            $query->latest();
        }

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

        $activeAuditFilters = [
            'col_timestamp' => $colTimestamp,
            'col_action' => $colAction,
            'col_resource' => $colResource,
            'col_actor' => $colActor,
            'col_ip' => $colIp,
            'actions' => $selectedActions,
            'ips' => $selectedIps,
        ];

        return view('admin.audit-logs', compact('logs', 'auditFilterOptions', 'activeAuditFilters'));
    }
}
