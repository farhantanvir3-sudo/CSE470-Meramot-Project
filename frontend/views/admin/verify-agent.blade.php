@extends('layouts.app')

@section('title', 'Admin — Verify Delivery Agents | Meramot')

{{-- ==========================================================================
     FEATURE R1: Delivery Agent Onboarding & Credential Verification
     Assigned Member: Md. Nafiul Islam [Student ID: 22299035]
     Commits by Nafiul:
       - c6c0781: Pending rider table + Approve & Reject actions
       - d71bb8f: NID & Driving License number display in verification table
       - fdf5e6f: Inline rejection_reason input & persistence on Reject
     Renewed Verification Inspector, Document Viewer, One-Time `@meramotbd.com`
     Credential Generation & Application Deletion:
       - Farhan Tanvir [Student ID: 22299179]
     ========================================================================== --}}

@section('content')
<div class="mx-auto max-w-7xl px-3.5 py-4 sm:px-4 sm:py-6 md:px-6 space-y-4 sm:space-y-8" x-data="{ inspectAgent: null, lightboxDoc: null }">

    @include('admin.partials.nav')

    <!-- Page Header -->
    <div class="flex items-start justify-between gap-3 sm:gap-4">
        <div class="min-w-0">
            <p class="text-[10px] sm:text-[11px] font-bold uppercase tracking-wider text-[var(--accent-dark)]">Delivery Operations</p>
            <h1 class="text-xl sm:text-2xl md:text-3xl font-bold leading-tight text-[var(--foreground)]">Delivery Partner Management &amp; Verification</h1>
            <p class="text-[11px] sm:text-xs text-[var(--muted-foreground)] mt-1 leading-relaxed">
                Review applicant identity details, NID, driving license, and uploaded verification scans. Approving a partner automatically provisions and emails a unique <code class="font-mono font-bold text-[var(--accent-dark)]">@meramotbd.com</code> account credential to the applicant's email address.
            </p>
        </div>
        <a
            href="/admin/delivery-agents/pending"
            title="Refresh Desk"
            aria-label="Refresh Desk"
            class="group mt-1 inline-flex h-9 w-9 sm:h-11 sm:w-11 shrink-0 items-center justify-center rounded-full border border-[var(--border)] bg-[var(--card)] text-[var(--foreground)] shadow-sm transition-all duration-200 hover:border-[var(--accent-dark)] hover:bg-[var(--accent-dark)] hover:text-[var(--accent-foreground)]"
        >
            <i class="fa-solid fa-rotate-right text-xs sm:text-sm transition-transform duration-300 group-hover:rotate-180"></i>
        </a>
    </div>

    @error('rejection_reason')
        <div class="rounded-lg border border-rose-500/50 bg-rose-50 dark:bg-rose-950/40 px-4 py-3 text-xs font-bold text-rose-800 dark:text-rose-200">
            <i class="fa-solid fa-circle-exclamation mr-1"></i> {{ $message }}
        </div>
    @enderror

    @error('target_agent_id')
        <div class="rounded-lg border border-rose-500/50 bg-rose-50 dark:bg-rose-950/40 px-4 py-3 text-xs font-bold text-rose-800 dark:text-rose-200">
            <i class="fa-solid fa-circle-exclamation mr-1"></i> {{ $message }}
        </div>
    @enderror

    @error('delivery_job_id')
        <div class="rounded-lg border border-rose-500/50 bg-rose-50 dark:bg-rose-950/40 px-4 py-3 text-xs font-bold text-rose-800 dark:text-rose-200">
            <i class="fa-solid fa-circle-exclamation mr-1"></i> {{ $message }}
        </div>
    @enderror

    <!-- 6 Operations KPI StatCards (2x3 Matrix on Phone, 6-up on Desktop) -->
    @if(isset($stats))
        <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-2.5 sm:gap-3.5 tabular-nums">
            <div class="meramot-console-tile border-amber-500/40 p-3.5 sm:p-4 min-w-0 flex flex-col justify-between">
                <p class="text-[10px] font-bold uppercase tracking-wider leading-tight text-[var(--muted-foreground)]">
                    <span class="sm:hidden">Pending</span>
                    <span class="hidden sm:inline">Pending Approvals</span>
                </p>
                <p class="mt-1.5 text-xl sm:text-2xl font-bold text-amber-700 dark:text-amber-300">{{ $stats['pendingRegistrations'] ?? 0 }}</p>
            </div>
            <div class="meramot-console-tile border-emerald-500/40 p-3.5 sm:p-4 min-w-0 flex flex-col justify-between">
                <p class="text-[10px] font-bold uppercase tracking-wider leading-tight text-[var(--muted-foreground)]">
                    <span class="sm:hidden">Approved</span>
                    <span class="hidden sm:inline">Active Approved Partners</span>
                </p>
                <p class="mt-1.5 text-xl sm:text-2xl font-bold text-emerald-700 dark:text-emerald-400">{{ $stats['activeApprovedPartners'] ?? 0 }}</p>
            </div>
            <div class="meramot-console-tile border-sky-500/40 p-3.5 sm:p-4 min-w-0 flex flex-col justify-between">
                <p class="text-[10px] font-bold uppercase tracking-wider leading-tight text-[var(--muted-foreground)]">
                    <span class="sm:hidden">Deliveries</span>
                    <span class="hidden sm:inline">Completed Deliveries (All Time)</span>
                </p>
                <p class="mt-1.5 text-xl sm:text-2xl font-bold text-sky-700 dark:text-sky-300">{{ $stats['completedDeliveriesTotal'] ?? 0 }}</p>
            </div>
            <div class="meramot-console-tile border-violet-500/40 p-3.5 sm:p-4 min-w-0 flex flex-col justify-between">
                <p class="text-[10px] font-bold uppercase tracking-wider leading-tight text-[var(--muted-foreground)]">
                    <span class="sm:hidden">Active &ge;1</span>
                    <span class="hidden sm:inline">Partners With &ge;1 Completed Job</span>
                </p>
                <p class="mt-1.5 text-xl sm:text-2xl font-bold text-[var(--foreground)]">{{ $stats['partnersWithCompletedDeliveries'] ?? 0 }}</p>
            </div>
            <div class="meramot-console-tile p-3.5 sm:p-4 min-w-0 flex flex-col justify-between">
                <p class="text-[10px] font-bold uppercase tracking-wider leading-tight text-[var(--muted-foreground)]">
                    <span class="sm:hidden">Total</span>
                    <span class="hidden sm:inline">Total Partner Profiles</span>
                </p>
                <p class="mt-1.5 text-xl sm:text-2xl font-bold text-[var(--foreground)]">{{ $stats['totalPartners'] ?? 0 }}</p>
            </div>
            <div class="meramot-console-tile border-rose-500/40 p-3.5 sm:p-4 min-w-0 flex flex-col justify-between">
                <p class="text-[10px] font-bold uppercase tracking-wider leading-tight text-[var(--muted-foreground)]">
                    <span class="sm:hidden">Rejected</span>
                    <span class="hidden sm:inline">Rejected Registrations</span>
                </p>
                <p class="mt-1.5 text-xl sm:text-2xl font-bold text-rose-700 dark:text-rose-400">{{ $stats['rejectedPartners'] ?? 0 }}</p>
            </div>
        </div>
    @endif

    {{-- ======================================================================
         BLOCK 0B: Trips Requiring Rider Reassignment (Blocked / Suspended / Removed Riders)
         ====================================================================== --}}
    @if(($jobsRequiringReassignment ?? collect())->isNotEmpty())
        <section class="meramot-panel border-2 border-rose-400/70 dark:border-rose-700/70 overflow-hidden">
            <div class="px-4 sm:px-6 py-4 border-b border-rose-200 dark:border-rose-800/60 bg-rose-50 dark:bg-rose-950/40 flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-sm font-bold text-rose-950 dark:text-rose-100 flex items-center gap-2">
                    <i class="fa-solid fa-triangle-exclamation text-rose-700 dark:text-rose-400"></i>
                    Trips Requiring Rider Reassignment ({{ $jobsRequiringReassignment->count() }})
                </h2>
                <span class="text-[11px] font-semibold text-rose-800 dark:text-rose-200">Custody status (PICKED_UP / IN_TRANSIT) is preserved on handoff</span>
            </div>

            <div class="divide-y divide-[var(--border)]">
                @foreach($jobsRequiringReassignment as $stuckJob)
                    @php
                        $stuckRider = $stuckJob->deliveryAgent;
                        $stuckRiderName = $stuckJob->rider_name ?: ($stuckRider?->applicant_name ?: ($stuckRider?->user?->name ?? 'Unavailable Rider'));
                        $stuckStatusUpper = strtoupper((string) $stuckJob->status);
                        $stuckInCustody = in_array($stuckStatusUpper, ['PICKED_UP', 'IN_TRANSIT'], true);
                        $selectableRiders = ($eligibleReassignRiders ?? collect())
                            ->filter(fn ($r) => (int) $r->id !== (int) $stuckJob->delivery_agent_id && (int) ($r->active_jobs_count ?? 0) < \App\Services\DeliveryLifecycleService::MAX_ACTIVE_JOBS_PER_RIDER);
                    @endphp
                    <div class="p-4 sm:px-6 flex flex-col lg:flex-row lg:items-center justify-between gap-4 text-xs">
                        <div class="min-w-0 space-y-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-mono font-bold text-[var(--foreground)]">{{ $stuckJob->tracking_code ?: ('Trip #' . $stuckJob->id) }}</span>
                                <span class="rounded border px-2 py-0.5 text-[10px] font-bold uppercase {{ $stuckInCustody ? 'border-rose-300 bg-rose-100 text-rose-900 dark:border-rose-700/60 dark:bg-rose-900/60 dark:text-rose-100' : 'border-amber-300 bg-amber-100 text-amber-900 dark:border-amber-700/60 dark:bg-amber-900/60 dark:text-amber-100' }}">
                                    {{ $stuckInCustody ? 'In Custody • ' : '' }}{{ $stuckStatusUpper }}
                                </span>
                                @if($stuckRider)
                                    <span class="rounded border border-[var(--border)] bg-[var(--mint-100)] px-2 py-0.5 text-[10px] font-semibold text-[var(--muted-foreground)]">
                                        {{ $stuckRiderName }} ({{ $stuckRider->trashed() ? 'ARCHIVED' : strtoupper((string) ($stuckRider->status ?: $stuckRider->registration_status)) }})
                                    </span>
                                @endif
                            </div>
                            <p class="font-semibold text-[var(--foreground)] truncate">
                                {{ $stuckJob->repairRequest?->title ?: ('Delivery Order #' . $stuckJob->id) }}
                            </p>
                        </div>

                        @if($selectableRiders->isNotEmpty())
                            <form method="POST" action="{{ route('admin.delivery-jobs.reassign', $stuckJob->id) }}" class="flex flex-col sm:flex-row sm:items-center gap-2 shrink-0">
                                @csrf
                                <select name="target_agent_id" required class="meramot-input min-h-[38px] py-1.5 text-xs font-semibold sm:w-60">
                                    <option value="">Select approved rider...</option>
                                    @foreach($selectableRiders as $cand)
                                        @php $candName = $cand->applicant_name ?: ($cand->user?->name ?? ('Rider #' . $cand->id)); @endphp
                                        <option value="{{ $cand->id }}">{{ $candName }} — {{ (int) ($cand->active_jobs_count ?? 0) }}/{{ \App\Services\DeliveryLifecycleService::MAX_ACTIVE_JOBS_PER_RIDER }} active</option>
                                    @endforeach
                                </select>
                                <input type="text" name="reason" maxlength="200" placeholder="Reason (optional)" class="meramot-input min-h-[38px] py-1.5 text-xs sm:w-44">
                                <button type="submit" class="meramot-btn-primary min-h-[38px] px-4 text-xs font-bold shrink-0">
                                    <i class="fa-solid fa-right-left"></i>
                                    <span>Reassign Rider</span>
                                </button>
                            </form>
                        @else
                            <span class="rounded border border-amber-300 bg-amber-50 dark:border-amber-700/60 dark:bg-amber-950/40 px-3 py-2 text-[11px] font-semibold text-amber-900 dark:text-amber-200">
                                No approved active riders with spare capacity available.
                            </span>
                        @endif
                    </div>
                @endforeach
            </div>
        </section>
    @endif

    {{-- ======================================================================
         BLOCK 1: Pending Registration Approvals Table
         ====================================================================== --}}
    <section class="meramot-panel overflow-hidden">
        <div class="px-4 sm:px-6 py-4 border-b border-[var(--border)] flex flex-wrap items-center justify-between gap-2 bg-[var(--mint-100)]/60">
            <h2 class="text-sm font-bold text-[var(--foreground)] flex items-center gap-2">
                <i class="fa-solid fa-id-card-clip text-[var(--accent-dark)]"></i>
                Pending Registration Approvals ({{ ($pendingAgents ?? collect())->count() }})
            </h2>
            <span class="text-[11px] font-semibold text-[var(--muted-foreground)]">Verify Details &amp; Documents Before Approving or Rejecting</span>
        </div>

        <div class="overflow-x-auto">
            <table class="meramot-table min-w-full">
                <thead>
                    <tr>
                        <th class="px-5 py-3.5 text-left">Applicant &amp; Personal Email</th>
                        <th class="px-5 py-3.5 text-left">Vehicle</th>
                        <th class="px-5 py-3.5 text-left">NID / License No</th>
                        <th class="px-5 py-3.5 text-left">Documents &amp; Inspection</th>
                        <th class="px-5 py-3.5 text-right">Verify / Reject / Delete</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($pendingAgents ?? [] as $agent)
                        @php
                            $dispName = $agent->applicant_name ?: ($agent->user?->name ?? 'Delivery Applicant');
                            $dispPersonalEmail = $agent->personal_email ?: ($agent->user && !str_ends_with((string) $agent->user->email, '.meramot.internal') ? $agent->user->email : '—');
                            $dispPhone = $agent->applicant_phone ?: ($agent->user?->phone ?? '—');
                            $rawProfile = (string) ($agent->profile_picture_url ?: ($agent->user?->avatar_url ?? ''));
                            $rawNid = (string) ($agent->nid_document_url ?? '');
                            $rawLic = (string) ($agent->license_document_url ?? '');
                            $rawEdu = (string) ($agent->education_document_url ?? '');
                            $rawCv = (string) ($agent->cv_document_url ?? '');
                            $inspectorPayload = [
                                'id' => $agent->id,
                                'name' => $dispName,
                                'personal_email' => $dispPersonalEmail,
                                'company_email' => $agent->company_email,
                                'phone' => $dispPhone,
                                'vehicle_type' => $agent->vehicle_type,
                                'nid_number' => $agent->nid_number,
                                'license_number' => $agent->license_number,
                                'status' => $agent->registration_status,
                                'rejection_reason' => $agent->rejection_reason,
                                'submitted_at' => \App\Support\BdTime::format($agent->updated_at),
                                'has_profile' => (bool) $rawProfile,
                                'has_nid' => (bool) $rawNid,
                                'has_license' => (bool) $rawLic,
                                'has_education' => (bool) $rawEdu,
                                'has_cv' => (bool) $rawCv,
                                'profile_is_pdf' => str_starts_with($rawProfile, 'data:application/pdf') || str_ends_with(strtolower($rawProfile), '.pdf'),
                                'nid_is_pdf' => str_starts_with($rawNid, 'data:application/pdf') || str_ends_with(strtolower($rawNid), '.pdf'),
                                'license_is_pdf' => str_starts_with($rawLic, 'data:application/pdf') || str_ends_with(strtolower($rawLic), '.pdf'),
                                'education_is_pdf' => str_starts_with($rawEdu, 'data:application/pdf') || str_ends_with(strtolower($rawEdu), '.pdf'),
                                'cv_is_pdf' => str_starts_with($rawCv, 'data:application/pdf') || str_ends_with(strtolower($rawCv), '.pdf'),
                            ];
                        @endphp
                        <tr class="hover:bg-[var(--mint-100)]/50 transition align-top">
                            <td class="px-5 py-4" data-filter-value="{{ $dispName }}" data-filter-tokens="{{ $dispName }}|{{ $dispPersonalEmail }}|{{ $dispPhone }}">
                                <div class="font-bold text-[var(--foreground)]">{{ $dispName }}</div>
                                <div class="font-mono text-[11px] text-[var(--accent-dark)]">{{ $dispPersonalEmail }}</div>
                                <div class="text-[11px] text-[var(--muted-foreground)]">{{ $dispPhone }}</div>
                            </td>
                            <td class="px-5 py-4 capitalize font-semibold text-[var(--foreground)]" data-filter-value="{{ ucfirst(strtolower((string) ($agent->vehicle_type ?? 'Motorcycle'))) }}">
                                <span class="px-2.5 py-1 rounded-md bg-[var(--mint-100)] border border-[var(--border)]">
                                    {{ $agent->vehicle_type ?? 'Motorcycle' }}
                                </span>
                            </td>
                            <td class="px-5 py-4 font-mono text-xs text-[var(--foreground)]" data-filter-value="{{ $agent->nid_number ?? '' }}" data-filter-tokens="{{ $agent->nid_number ?? '' }}|{{ $agent->license_number ?? '' }}">
                                <div>NID: {{ $agent->nid_number ?? '-' }}</div>
                                <div>License: {{ $agent->license_number ?? '-' }}</div>
                            </td>
                            <td class="px-5 py-4 space-y-2.5" data-filter-tokens="{{ trim(($rawProfile ? 'Photo|' : '') . ($rawNid ? 'NID Scan|' : '') . ($rawLic ? 'License|' : '') . ($rawEdu ? 'Education|' : '') . ($rawCv ? 'CV|' : ''), '|') ?: 'None' }}">
                                <button
                                    type="button"
                                    @click='inspectAgent = @json($inspectorPayload)'
                                    class="meramot-btn-secondary border-[var(--accent-dark)]/50 px-3.5 py-1.5 text-[11px] text-[var(--accent-dark)]"
                                >
                                    <i class="fa-solid fa-magnifying-glass-plus"></i>
                                    <span>Inspect Info &amp; Docs</span>
                                </button>

                                <div class="flex flex-wrap items-center gap-2 text-[11px] font-semibold">
                                    @if($rawProfile)
                                        <button
                                            type="button"
                                            @click="lightboxDoc = { url: '/admin/delivery-agents/{{ $agent->id }}/document/profile', title: @js($dispName . ' — Profile Photo'), isPdf: {{ $inspectorPayload['profile_is_pdf'] ? 'true' : 'false' }} }"
                                            class="group relative flex items-center gap-1.5 rounded-xl border border-[var(--border)] bg-[var(--mint-100)] p-1 pr-2.5 text-[var(--accent-dark)] hover:border-[var(--accent-dark)] transition shadow-sm"
                                            title="Click to zoom Profile Photo"
                                        >
                                            @if(!$inspectorPayload['profile_is_pdf'])
                                                <img src="/admin/delivery-agents/{{ $agent->id }}/document/profile" alt="Photo" class="h-8 w-8 rounded-lg object-cover border border-[var(--border)]">
                                            @else
                                                <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-rose-100 text-rose-700"><i class="fa-solid fa-file-pdf"></i></span>
                                            @endif
                                            <span>Photo</span>
                                        </button>
                                    @endif
                                    @if($rawNid)
                                        <button
                                            type="button"
                                            @click="lightboxDoc = { url: '/admin/delivery-agents/{{ $agent->id }}/document/nid', title: @js($dispName . ' — NID Scan'), isPdf: {{ $inspectorPayload['nid_is_pdf'] ? 'true' : 'false' }} }"
                                            class="group relative flex items-center gap-1.5 rounded-xl border border-[var(--border)] bg-[var(--mint-100)] p-1 pr-2.5 text-[var(--accent-dark)] hover:border-[var(--accent-dark)] transition shadow-sm"
                                            title="Click to zoom NID Scan"
                                        >
                                            @if(!$inspectorPayload['nid_is_pdf'])
                                                <img src="/admin/delivery-agents/{{ $agent->id }}/document/nid" alt="NID" class="h-8 w-8 rounded-lg object-cover border border-[var(--border)]">
                                            @else
                                                <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-rose-100 text-rose-700"><i class="fa-solid fa-file-pdf"></i></span>
                                            @endif
                                            <span>NID Scan</span>
                                        </button>
                                    @endif
                                    @if($rawLic)
                                        <button
                                            type="button"
                                            @click="lightboxDoc = { url: '/admin/delivery-agents/{{ $agent->id }}/document/license', title: @js($dispName . ' — Driving License'), isPdf: {{ $inspectorPayload['license_is_pdf'] ? 'true' : 'false' }} }"
                                            class="group relative flex items-center gap-1.5 rounded-xl border border-[var(--border)] bg-[var(--mint-100)] p-1 pr-2.5 text-[var(--accent-dark)] hover:border-[var(--accent-dark)] transition shadow-sm"
                                            title="Click to zoom License Scan"
                                        >
                                            @if(!$inspectorPayload['license_is_pdf'])
                                                <img src="/admin/delivery-agents/{{ $agent->id }}/document/license" alt="License" class="h-8 w-8 rounded-lg object-cover border border-[var(--border)]">
                                            @else
                                                <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-rose-100 text-rose-700"><i class="fa-solid fa-file-pdf"></i></span>
                                            @endif
                                            <span>License</span>
                                        </button>
                                    @endif
                                    @if($rawEdu)
                                        <button
                                            type="button"
                                            @click="lightboxDoc = { url: '/admin/delivery-agents/{{ $agent->id }}/document/education', title: @js($dispName . ' — Education Certificate'), isPdf: {{ $inspectorPayload['education_is_pdf'] ? 'true' : 'false' }} }"
                                            class="group relative flex items-center gap-1.5 rounded-xl border border-[var(--border)] bg-[var(--mint-100)] p-1 pr-2.5 text-[var(--accent-dark)] hover:border-[var(--accent-dark)] transition shadow-sm"
                                            title="Click to preview Education Certificate"
                                        >
                                            @if(!$inspectorPayload['education_is_pdf'])
                                                <img src="/admin/delivery-agents/{{ $agent->id }}/document/education" alt="Education" class="h-8 w-8 rounded-lg object-cover border border-[var(--border)]">
                                            @else
                                                <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-rose-100 text-rose-700"><i class="fa-solid fa-file-pdf"></i></span>
                                            @endif
                                            <span>Education</span>
                                        </button>
                                    @endif
                                    @if($rawCv)
                                        <button
                                            type="button"
                                            @click="lightboxDoc = { url: '/admin/delivery-agents/{{ $agent->id }}/document/cv', title: @js($dispName . ' — CV / Resume'), isPdf: {{ $inspectorPayload['cv_is_pdf'] ? 'true' : 'false' }} }"
                                            class="group relative flex items-center gap-1.5 rounded-xl border border-[var(--border)] bg-[var(--mint-100)] p-1 pr-2.5 text-[var(--accent-dark)] hover:border-[var(--accent-dark)] transition shadow-sm"
                                            title="Click to preview CV"
                                        >
                                            @if(!$inspectorPayload['cv_is_pdf'])
                                                <img src="/admin/delivery-agents/{{ $agent->id }}/document/cv" alt="CV" class="h-8 w-8 rounded-lg object-cover border border-[var(--border)]">
                                            @else
                                                <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-rose-100 text-rose-700"><i class="fa-solid fa-file-pdf"></i></span>
                                            @endif
                                            <span>CV</span>
                                        </button>
                                    @endif
                                </div>
                            </td>
                            <td class="px-5 py-4 text-right space-y-2">
                                <div class="flex flex-wrap items-center justify-end gap-2">
                                    <form method="POST" action="/admin/delivery-agents/{{ $agent->id }}/approve" class="inline">
                                        @csrf
                                        <button type="submit" class="meramot-btn-primary px-3.5 py-1.5 text-xs">
                                            <i class="fa-solid fa-check"></i>Approve
                                        </button>
                                    </form>

                                    <form method="POST"
                                          action="/admin/delivery-agents/{{ $agent->id }}"
                                          data-confirm-delete
                                          data-confirm-title="Delete Rider Application?"
                                          data-confirm-item="{{ $agent->applicant_name ?? $agent->user?->name ?? 'Applicant' }} ({{ $agent->personal_email ?? $agent->company_email ?? '' }})"
                                          data-confirm-message="This will permanently remove the application and uploaded verification documents. The applicant will no longer be able to edit it."
                                          data-confirm-cta="Delete Application"
                                          class="inline">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="meramot-btn-secondary border-rose-300 bg-rose-50 text-rose-700 hover:bg-rose-100 px-3 py-1.5 text-xs">
                                            <i class="fa-solid fa-trash-can"></i> Delete
                                        </button>
                                    </form>
                                </div>

                                <form method="POST" action="/admin/delivery-agents/{{ $agent->id }}/reject" class="flex flex-wrap items-center justify-end gap-2 pt-1">
                                    @csrf
                                    <input type="text" name="rejection_reason" placeholder="Required textual reason for rejection..." required
                                           class="meramot-input w-60 py-1.5 text-xs focus:border-rose-600">
                                    <button type="submit" class="rounded-full bg-rose-700 px-4 py-1.5 text-xs font-bold text-white shadow-sm transition-all duration-200 hover:bg-rose-800 hover:shadow-md">
                                        Reject
                                    </button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-6 py-8 text-center text-[var(--muted-foreground)] text-xs">
                                No pending delivery agent onboarding applications right now.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    {{-- ======================================================================
         BLOCK 2: All Delivery Partners Directory
         ====================================================================== --}}
    @if(isset($allPartners) && $allPartners->count() > 0)
        <section class="meramot-panel overflow-hidden">
            <div class="px-4 sm:px-6 py-4 border-b border-[var(--border)] flex flex-wrap items-center justify-between gap-2 bg-[var(--mint-100)]/40">
                <h2 class="text-sm font-bold text-[var(--foreground)] flex items-center gap-2">
                    <i class="fa-solid fa-motorcycle text-[var(--accent-dark)]"></i>
                    All Delivery Partners Directory ({{ $allPartners->count() }})
                </h2>
                <span class="text-[11px] font-semibold text-[var(--muted-foreground)]">Approved (<code class="font-mono">@meramotbd.com</code>), Pending &amp; Rejected Applications</span>
            </div>

            <div class="overflow-x-auto">
                <table class="meramot-table min-w-full">
                    <thead>
                        <tr>
                            <th class="px-5 py-3 text-left">Partner &amp; Emails</th>
                            <th class="px-5 py-3 text-left">Registration</th>
                            <th class="px-5 py-3 text-left">NID / License No</th>
                            <th class="px-5 py-3 text-left">Completed</th>
                            <th class="px-5 py-3 text-left">Rejection Reason</th>
                            <th class="px-5 py-3 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($allPartners as $partner)
                            @php
                                $pName = $partner->applicant_name ?: ($partner->user?->name ?? ('Rider #' . $partner->id));
                                $pPersonal = $partner->personal_email ?: ($partner->user && !str_ends_with((string) $partner->user->email, '.meramot.internal') ? $partner->user->email : '—');
                                $pActiveCount = (int) ($partner->active_jobs_count ?? 0);
                                $pInCustodyCount = (int) ($partner->in_custody_jobs_count ?? 0);
                                $pActiveJobs = $partner->relationLoaded('deliveryJobs') ? $partner->deliveryJobs : collect();
                                $rowReassignTargets = ($eligibleReassignRiders ?? collect())
                                    ->filter(fn ($r) => (int) $r->id !== (int) $partner->id && (int) ($r->active_jobs_count ?? 0) < \App\Services\DeliveryLifecycleService::MAX_ACTIVE_JOBS_PER_RIDER);
                            @endphp
                            <tr class="hover:bg-[var(--mint-100)]/40 transition" x-data="{ openReassign: false }">
                                <td class="px-5 py-3.5" data-filter-value="{{ $pName }}" data-filter-tokens="{{ $pName }}|{{ $partner->company_email ?? '' }}|{{ $pPersonal }}">
                                    <div class="font-bold text-[var(--foreground)]">{{ $pName }}</div>
                                    @if($partner->company_email)
                                        <div class="font-mono text-[11px] font-bold text-emerald-800 dark:text-emerald-300">Company: {{ $partner->company_email }}</div>
                                    @endif
                                    <div class="text-[11px] text-[var(--muted-foreground)]">Personal: {{ $pPersonal }}</div>
                                    @if($pActiveCount > 0)
                                        <div class="mt-1 flex flex-wrap items-center gap-1.5">
                                            <span class="rounded border px-2 py-0.5 text-[10px] font-bold tabular-nums {{ $pInCustodyCount > 0 ? 'border-rose-300 bg-rose-50 text-rose-900 dark:border-rose-700/60 dark:bg-rose-950/50 dark:text-rose-200' : 'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-700/60 dark:bg-amber-950/50 dark:text-amber-200' }}">
                                                {{ $pActiveCount }} active{{ $pInCustodyCount > 0 ? " ({$pInCustodyCount} in custody)" : '' }}
                                            </span>
                                        </div>
                                    @endif
                                </td>
                                <td class="px-5 py-3.5" data-filter-value="{{ $partner->registration_status }}">
                                    @if($partner->registration_status === 'APPROVED')
                                        <span class="px-2.5 py-0.5 rounded text-[11px] font-bold bg-emerald-100 dark:bg-emerald-950/60 text-emerald-800 dark:text-emerald-200 border border-emerald-300 dark:border-emerald-700/50">APPROVED</span>
                                    @elseif($partner->registration_status === 'PENDING')
                                        <span class="px-2.5 py-0.5 rounded text-[11px] font-bold bg-amber-100 dark:bg-amber-950/60 text-amber-800 dark:text-amber-200 border border-amber-300 dark:border-amber-700/50">PENDING</span>
                                    @else
                                        <span class="px-2.5 py-0.5 rounded text-[11px] font-bold bg-rose-100 dark:bg-rose-950/60 text-rose-800 dark:text-rose-200 border border-rose-300 dark:border-rose-700/50">{{ $partner->registration_status }}</span>
                                    @endif
                                </td>
                                <td class="px-5 py-3.5 font-mono text-[11px] text-[var(--foreground)] tabular-nums">
                                    <div>NID: {{ $partner->nid_number ?? '-' }}</div>
                                    <div>License: {{ $partner->license_number ?? '-' }}</div>
                                </td>
                                <td class="px-5 py-3.5 font-mono font-bold text-[var(--foreground)] tabular-nums">
                                    {{ $partner->completed_deliveries_count ?? 0 }}
                                </td>
                                <td class="px-5 py-3.5 text-[var(--foreground)] max-w-xs">
                                    @if($partner->rejection_reason)
                                        <span class="inline-flex items-start gap-1.5 rounded-xl bg-rose-50 dark:bg-rose-950/40 border border-rose-200 dark:border-rose-800/60 px-3 py-1.5 text-rose-900 dark:text-rose-200 font-medium">
                                            <i class="fa-solid fa-circle-xmark text-rose-600 dark:text-rose-400 mt-0.5"></i>
                                            <span>{{ $partner->rejection_reason }}</span>
                                        </span>
                                    @else
                                        <span class="text-[var(--muted-foreground)]">&mdash;</span>
                                    @endif
                                </td>
                                <td class="px-5 py-3.5 text-right space-y-2">
                                    <div class="flex flex-wrap items-center justify-end gap-2">
                                        @if($pActiveCount > 0)
                                            <button type="button" @click="openReassign = !openReassign" class="meramot-btn-secondary border-sky-300 bg-sky-50 dark:bg-sky-950/40 dark:border-sky-700/60 text-sky-900 dark:text-sky-200 px-3 py-1 text-[11px]">
                                                <i class="fa-solid fa-right-left"></i>Reassign ({{ $pActiveCount }})
                                            </button>
                                        @endif
                                        @if($partner->registration_status === 'APPROVED')
                                            <a href="{{ route('support.rider-chat.show', ['riderId' => $partner->id]) }}" class="meramot-btn-secondary px-3 py-1 text-[11px] text-[var(--accent-dark)]">
                                                <i class="fa-solid fa-comments"></i>Rider Chat
                                            </a>
                                        @endif
                                        @if($partner->is_active)
                                            <form method="POST" action="/admin/delivery-agents/{{ $partner->id }}/block" class="inline">
                                                @csrf
                                                <button type="submit" class="meramot-btn-secondary border-amber-300 bg-amber-50 text-amber-800 hover:bg-amber-100 px-3 py-1 text-[11px]">
                                                    Suspend
                                                </button>
                                            </form>
                                        @else
                                            <form method="POST" action="/admin/delivery-agents/{{ $partner->id }}/approve" class="inline">
                                                @csrf
                                                <button type="submit" class="meramot-btn-primary px-3 py-1 text-[11px]">
                                                    {{ $partner->registration_status === 'APPROVED' ? 'Activate' : 'Approve' }}
                                                </button>
                                            </form>
                                        @endif

                                        @if($pInCustodyCount > 0)
                                            <button
                                                type="button"
                                                disabled
                                                aria-disabled="true"
                                                title="Reassign in-custody trips first"
                                                class="meramot-btn-secondary border-rose-300 bg-rose-50 text-rose-700 opacity-50 cursor-not-allowed px-2.5 py-1 text-[11px]"
                                                aria-label="Reassign in-custody trips first"
                                            >
                                                <i class="fa-solid fa-trash-can"></i>
                                            </button>
                                        @else
                                            <form method="POST"
                                                  action="/admin/delivery-agents/{{ $partner->id }}"
                                                  data-confirm-delete
                                                  data-confirm-title="Delete Delivery Partner?"
                                                  data-confirm-item="{{ $partner->applicant_name ?? $partner->user?->name ?? 'Applicant' }} ({{ $partner->personal_email ?? $partner->company_email ?? '' }})"
                                                  data-confirm-message="This permanently removes the delivery partner record from the Meramot directory and cannot be undone."
                                                  data-confirm-cta="Delete Partner"
                                                  class="inline">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="meramot-btn-secondary border-rose-300 bg-rose-50 text-rose-700 hover:bg-rose-100 px-2.5 py-1 text-[11px]" title="Delete Application" aria-label="Delete Delivery Partner Application">
                                                    <i class="fa-solid fa-trash-can"></i>
                                                </button>
                                            </form>
                                        @endif
                                    </div>

                                    @if($pActiveCount > 0)
                                        <div x-show="openReassign" x-cloak class="mt-2 rounded-lg border border-[var(--border)] bg-[var(--mint-100)]/60 p-3 text-left space-y-2">
                                            @foreach($pActiveJobs as $pj)
                                                <div class="flex flex-col gap-1.5 border-b last:border-b-0 border-[var(--border)] pb-2 last:pb-0">
                                                    <div class="flex items-center justify-between gap-2 text-[11px]">
                                                        <span class="font-mono font-bold text-[var(--foreground)]">{{ $pj->tracking_code ?: ('Trip #' . $pj->id) }}</span>
                                                        <span class="rounded border border-[var(--border)] bg-[var(--card)] px-1.5 py-0.5 text-[10px] font-bold uppercase text-[var(--foreground)]">{{ strtoupper((string) $pj->status) }}</span>
                                                    </div>
                                                    @if($rowReassignTargets->isNotEmpty())
                                                        <form method="POST" action="{{ route('admin.delivery-jobs.reassign', $pj->id) }}" class="flex flex-wrap items-center gap-1.5">
                                                            @csrf
                                                            <select name="target_agent_id" required class="meramot-input flex-1 min-w-[160px] py-1 text-[11px]">
                                                                <option value="">Target rider...</option>
                                                                @foreach($rowReassignTargets as $cand)
                                                                    @php $candName = $cand->applicant_name ?: ($cand->user?->name ?? ('Rider #' . $cand->id)); @endphp
                                                                    <option value="{{ $cand->id }}">{{ $candName }} ({{ (int) ($cand->active_jobs_count ?? 0) }}/{{ \App\Services\DeliveryLifecycleService::MAX_ACTIVE_JOBS_PER_RIDER }})</option>
                                                                @endforeach
                                                            </select>
                                                            <button type="submit" class="meramot-btn-primary px-3 py-1 text-[11px] font-bold shrink-0">
                                                                Reassign
                                                            </button>
                                                        </form>
                                                    @else
                                                        <span class="text-[10px] text-[var(--muted-foreground)]">No eligible active riders available.</span>
                                                    @endif
                                                </div>
                                            @endforeach
                                        </div>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    <!-- Applicant Info & Document Verification Modal -->
    <div x-show="inspectAgent" x-cloak class="fixed inset-0 z-[140] flex items-center justify-center p-4">
        <div class="fixed inset-0 bg-black/50 backdrop-blur-sm" @click="inspectAgent = null"></div>
        <div class="relative z-[141] w-full max-w-2xl rounded-lg border border-[var(--border)] bg-[var(--card)] p-6 md:p-8 shadow-2xl space-y-5 max-h-[90vh] overflow-y-auto">
            <div class="flex items-start justify-between gap-3 border-b border-[var(--border)] pb-4">
                <div>
                    <span class="text-[10px] font-bold uppercase tracking-wider text-[var(--accent-dark)]">Admin Verification Dossier</span>
                    <h3 class="text-xl font-bold text-[var(--foreground)]" x-text="inspectAgent?.name"></h3>
                    <p class="font-mono text-xs text-[var(--muted-foreground)]" x-text="'Personal Email: ' + (inspectAgent?.personal_email || '—')"></p>
                </div>
                <button type="button" @click="inspectAgent = null" class="h-9 w-9 rounded-full bg-[var(--mint-100)] border border-[var(--border)] text-[var(--foreground)] font-bold hover:bg-[var(--mint-200)] transition">✕</button>
            </div>

            <div class="meramot-inset grid grid-cols-1 sm:grid-cols-2 gap-3 p-4 text-xs">
                <div>
                    <span class="text-[var(--muted-foreground)] block">Mobile Phone</span>
                    <span class="font-bold text-[var(--foreground)] tabular-nums" x-text="inspectAgent?.phone || '—'"></span>
                </div>
                <div>
                    <span class="text-[var(--muted-foreground)] block">Vehicle Type</span>
                    <span class="font-bold capitalize text-[var(--foreground)]" x-text="inspectAgent?.vehicle_type || '—'"></span>
                </div>
                <div>
                    <span class="text-[var(--muted-foreground)] block">National ID (NID)</span>
                    <span class="font-mono font-bold text-[var(--foreground)] tabular-nums" x-text="inspectAgent?.nid_number || '—'"></span>
                </div>
                <div>
                    <span class="text-[var(--muted-foreground)] block">BRTA Driving License</span>
                    <span class="font-mono font-bold text-[var(--foreground)]" x-text="inspectAgent?.license_number || '—'"></span>
                </div>
                <div class="sm:col-span-2">
                    <span class="text-[var(--muted-foreground)] block">Last Updated</span>
                    <span class="font-semibold text-[var(--foreground)] tabular-nums" x-text="inspectAgent?.submitted_at || '—'"></span>
                </div>
            </div>

            <div class="space-y-2.5">
                <div class="flex items-center justify-between">
                    <h4 class="text-xs font-bold uppercase tracking-wider text-[var(--foreground)]">Uploaded Verification Documents</h4>
                    <span class="text-[11px] font-semibold text-[var(--muted-foreground)]">Click any card to zoom in Lightbox</span>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs">
                    <template x-if="inspectAgent?.has_profile">
                        <div class="meramot-inset p-3 space-y-2">
                            <div
                                @click="lightboxDoc = { url: '/admin/delivery-agents/' + inspectAgent.id + '/document/profile', title: inspectAgent.name + ' — Profile Photo', isPdf: inspectAgent.profile_is_pdf }"
                                class="group relative h-32 w-full cursor-pointer overflow-hidden rounded-md border border-[var(--border)] bg-[var(--card)] flex items-center justify-center"
                            >
                                <template x-if="!inspectAgent.profile_is_pdf">
                                    <img :src="'/admin/delivery-agents/' + inspectAgent.id + '/document/profile'" alt="Profile Photo" class="max-h-full max-w-full object-contain transition duration-200 group-hover:scale-105">
                                </template>
                                <template x-if="inspectAgent.profile_is_pdf">
                                    <div class="flex flex-col items-center text-rose-700">
                                        <i class="fa-solid fa-file-pdf text-3xl"></i>
                                        <span class="text-[10px] font-bold mt-1">PDF Document</span>
                                    </div>
                                </template>
                                <span class="absolute bottom-2 right-2 rounded bg-[var(--accent-dark)] px-2.5 py-0.5 text-[10px] font-bold text-[var(--accent-foreground)]"><i class="fa-solid fa-magnifying-glass-plus mr-1"></i>Zoom</span>
                            </div>
                            <div class="flex items-center justify-between font-bold text-[var(--foreground)]">
                                <span><i class="fa-solid fa-camera mr-1.5"></i>Profile Photo</span>
                                <a :href="'/admin/delivery-agents/' + inspectAgent.id + '/document/profile'" target="_blank" class="text-[11px] text-[var(--accent-dark)] underline">New Tab &nearr;</a>
                            </div>
                        </div>
                    </template>

                    <template x-if="inspectAgent?.has_nid">
                        <div class="meramot-inset p-3 space-y-2">
                            <div
                                @click="lightboxDoc = { url: '/admin/delivery-agents/' + inspectAgent.id + '/document/nid', title: inspectAgent.name + ' — NID Scan', isPdf: inspectAgent.nid_is_pdf }"
                                class="group relative h-32 w-full cursor-pointer overflow-hidden rounded-md border border-[var(--border)] bg-[var(--card)] flex items-center justify-center"
                            >
                                <template x-if="!inspectAgent.nid_is_pdf">
                                    <img :src="'/admin/delivery-agents/' + inspectAgent.id + '/document/nid'" alt="NID Scan" class="max-h-full max-w-full object-contain transition duration-200 group-hover:scale-105">
                                </template>
                                <template x-if="inspectAgent.nid_is_pdf">
                                    <div class="flex flex-col items-center text-rose-700">
                                        <i class="fa-solid fa-file-pdf text-3xl"></i>
                                        <span class="text-[10px] font-bold mt-1">PDF Document</span>
                                    </div>
                                </template>
                                <span class="absolute bottom-2 right-2 rounded bg-[var(--accent-dark)] px-2.5 py-0.5 text-[10px] font-bold text-[var(--accent-foreground)]"><i class="fa-solid fa-magnifying-glass-plus mr-1"></i>Zoom</span>
                            </div>
                            <div class="flex items-center justify-between font-bold text-[var(--foreground)]">
                                <span><i class="fa-solid fa-id-card mr-1.5"></i>NID Scan</span>
                                <a :href="'/admin/delivery-agents/' + inspectAgent.id + '/document/nid'" target="_blank" class="text-[11px] text-[var(--accent-dark)] underline">New Tab &nearr;</a>
                            </div>
                        </div>
                    </template>

                    <template x-if="inspectAgent?.has_license">
                        <div class="meramot-inset p-3 space-y-2">
                            <div
                                @click="lightboxDoc = { url: '/admin/delivery-agents/' + inspectAgent.id + '/document/license', title: inspectAgent.name + ' — Driving License Scan', isPdf: inspectAgent.license_is_pdf }"
                                class="group relative h-32 w-full cursor-pointer overflow-hidden rounded-md border border-[var(--border)] bg-[var(--card)] flex items-center justify-center"
                            >
                                <template x-if="!inspectAgent.license_is_pdf">
                                    <img :src="'/admin/delivery-agents/' + inspectAgent.id + '/document/license'" alt="Driving License Scan" class="max-h-full max-w-full object-contain transition duration-200 group-hover:scale-105">
                                </template>
                                <template x-if="inspectAgent.license_is_pdf">
                                    <div class="flex flex-col items-center text-rose-700">
                                        <i class="fa-solid fa-file-pdf text-3xl"></i>
                                        <span class="text-[10px] font-bold mt-1">PDF Document</span>
                                    </div>
                                </template>
                                <span class="absolute bottom-2 right-2 rounded bg-[var(--accent-dark)] px-2.5 py-0.5 text-[10px] font-bold text-[var(--accent-foreground)]"><i class="fa-solid fa-magnifying-glass-plus mr-1"></i>Zoom</span>
                            </div>
                            <div class="flex items-center justify-between font-bold text-[var(--foreground)]">
                                <span><i class="fa-solid fa-id-badge mr-1.5"></i>Driving License Scan</span>
                                <a :href="'/admin/delivery-agents/' + inspectAgent.id + '/document/license'" target="_blank" class="text-[11px] text-[var(--accent-dark)] underline">New Tab &nearr;</a>
                            </div>
                        </div>
                    </template>

                    <template x-if="inspectAgent?.has_education">
                        <div class="meramot-inset p-3 space-y-2">
                            <div
                                @click="lightboxDoc = { url: '/admin/delivery-agents/' + inspectAgent.id + '/document/education', title: inspectAgent.name + ' — Education Certificate', isPdf: inspectAgent.education_is_pdf }"
                                class="group relative h-32 w-full cursor-pointer overflow-hidden rounded-md border border-[var(--border)] bg-[var(--card)] flex items-center justify-center"
                            >
                                <template x-if="!inspectAgent.education_is_pdf">
                                    <img :src="'/admin/delivery-agents/' + inspectAgent.id + '/document/education'" alt="Education Certificate" class="max-h-full max-w-full object-contain transition duration-200 group-hover:scale-105">
                                </template>
                                <template x-if="inspectAgent.education_is_pdf">
                                    <div class="flex flex-col items-center text-rose-700">
                                        <i class="fa-solid fa-file-pdf text-3xl"></i>
                                        <span class="text-[10px] font-bold mt-1">PDF Document</span>
                                    </div>
                                </template>
                                <span class="absolute bottom-2 right-2 rounded bg-[var(--accent-dark)] px-2.5 py-0.5 text-[10px] font-bold text-[var(--accent-foreground)]"><i class="fa-solid fa-magnifying-glass-plus mr-1"></i>Zoom</span>
                            </div>
                            <div class="flex items-center justify-between font-bold text-[var(--foreground)]">
                                <span><i class="fa-solid fa-graduation-cap mr-1.5"></i>Education Certificate</span>
                                <a :href="'/admin/delivery-agents/' + inspectAgent.id + '/document/education'" target="_blank" class="text-[11px] text-[var(--accent-dark)] underline">New Tab &nearr;</a>
                            </div>
                        </div>
                    </template>

                    <template x-if="inspectAgent?.has_cv">
                        <div class="meramot-inset p-3 space-y-2 sm:col-span-2">
                            <div
                                @click="lightboxDoc = { url: '/admin/delivery-agents/' + inspectAgent.id + '/document/cv', title: inspectAgent.name + ' — CV / Resume', isPdf: inspectAgent.cv_is_pdf }"
                                class="group relative h-28 w-full cursor-pointer overflow-hidden rounded-md border border-[var(--border)] bg-[var(--card)] flex items-center justify-center"
                            >
                                <template x-if="!inspectAgent.cv_is_pdf">
                                    <img :src="'/admin/delivery-agents/' + inspectAgent.id + '/document/cv'" alt="CV / Resume" class="max-h-full max-w-full object-contain transition duration-200 group-hover:scale-105">
                                </template>
                                <template x-if="inspectAgent.cv_is_pdf">
                                    <div class="flex flex-col items-center text-rose-700">
                                        <i class="fa-solid fa-file-pdf text-3xl"></i>
                                        <span class="text-[10px] font-bold mt-1">Click to preview PDF Resume</span>
                                    </div>
                                </template>
                                <span class="absolute bottom-2 right-2 rounded bg-[var(--accent-dark)] px-2.5 py-0.5 text-[10px] font-bold text-[var(--accent-foreground)]"><i class="fa-solid fa-magnifying-glass-plus mr-1"></i>Preview</span>
                            </div>
                            <div class="flex items-center justify-between font-bold text-[var(--foreground)]">
                                <span><i class="fa-solid fa-file-lines mr-1.5"></i>CV / Resume</span>
                                <a :href="'/admin/delivery-agents/' + inspectAgent.id + '/document/cv'" target="_blank" class="text-[11px] text-[var(--accent-dark)] underline">New Tab &nearr;</a>
                            </div>
                        </div>
                    </template>
                </div>
                <template x-if="inspectAgent && !inspectAgent.has_profile && !inspectAgent.has_nid && !inspectAgent.has_license && !inspectAgent.has_education && !inspectAgent.has_cv">
                    <p class="rounded-lg border border-dashed border-[var(--border)] p-4 text-xs text-[var(--muted-foreground)]">No file scans attached — verify NID &amp; BRTA license numbers above or reject with a note requesting document scans.</p>
                </template>
            </div>
        </div>
    </div>

    <!-- Click-to-Zoom Document Lightbox Modal -->
    <div
        x-show="lightboxDoc"
        x-cloak
        @keydown.escape.window="lightboxDoc = null"
        class="fixed inset-0 z-[160] flex items-center justify-center p-4"
    >
        <div class="fixed inset-0 bg-black/80 backdrop-blur-sm" @click="lightboxDoc = null"></div>
        <div class="relative z-[161] w-full max-w-4xl rounded-lg border border-[var(--border)] bg-[var(--card)] p-4 md:p-6 shadow-2xl space-y-3">
            <div class="flex items-center justify-between gap-3 border-b border-[var(--border)] pb-3">
                <div>
                    <span class="text-[10px] font-bold uppercase tracking-wider text-[var(--accent-dark)]">Document Lightbox Preview</span>
                    <h3 class="text-base font-bold text-[var(--foreground)]" x-text="lightboxDoc?.title"></h3>
                </div>
                <div class="flex items-center gap-2">
                    <a :href="lightboxDoc?.url" target="_blank" class="meramot-btn-secondary px-3.5 py-1.5 text-xs">
                        Open Original &nearr;
                    </a>
                    <button type="button" @click="lightboxDoc = null" class="h-9 w-9 rounded-full bg-[var(--accent-dark)] text-[var(--accent-foreground)] font-bold">✕</button>
                </div>
            </div>
            <div class="flex max-h-[75vh] min-h-[320px] w-full items-center justify-center overflow-auto rounded-lg bg-[#0f1c12] p-3">
                <template x-if="lightboxDoc && !lightboxDoc.isPdf">
                    <img :src="lightboxDoc.url" :alt="lightboxDoc.title" class="max-h-[70vh] max-w-full rounded-md object-contain shadow-lg">
                </template>
                <template x-if="lightboxDoc && lightboxDoc.isPdf">
                    <iframe :src="lightboxDoc.url" class="h-[70vh] w-full rounded-md bg-white"></iframe>
                </template>
            </div>
        </div>
    </div>

</div>
@endsection
