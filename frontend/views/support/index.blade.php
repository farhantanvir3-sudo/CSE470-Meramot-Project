{{--
=============================================================================
FEATURE R19: Unified Customer & Partner Support & Escrow Dispute Desk
=============================================================================
Assigned Member: Md. Nawshad Zaman Khan [Student ID: 23301622]
Sprint: Sprint 3
Controller: AdminModerationController@supportDesk, storeDispute, storeSupportTicket
=============================================================================
--}}
@extends('layouts.app')

@section('title', 'Help, Support & Dispute Desk | Meramot')

@section('content')
<div class="mx-auto max-w-6xl px-4 py-6 md:px-6 space-y-6">
    <!-- Hero Banner -->
    <div class="meramot-panel p-6 md:p-8 flex flex-wrap items-center justify-between gap-4">
        <div class="max-w-2xl">
            <span class="inline-flex items-center gap-1.5 rounded bg-[var(--mint-100)] border border-[var(--border)] px-3 py-1 text-[10px] font-bold uppercase tracking-wider text-[var(--accent-dark)]">
                <i class="fa-solid fa-headset"></i> Meramot Trust &amp; Resolution Center
            </span>
            <h1 class="mt-2 text-2xl md:text-3xl font-bold text-[var(--foreground)]">Support &amp; Dispute Desk</h1>
            <p class="text-xs text-[var(--muted-foreground)] mt-1 leading-relaxed">
                Protected by Meramot Buyer Protection — open a refund claim if a completed service differs from your approved quote, or reach our customer support team.
            </p>
        </div>
        @if(auth()->user()?->role === 'admin')
            <a href="/admin/moderation" class="meramot-btn-primary min-h-[40px] px-5 font-bold">
                Open Admin Governance Panel &rarr;
            </a>
        @endif
    </div>

    @if(session('success'))
        <div class="rounded-lg border border-emerald-400 dark:border-emerald-700/60 bg-emerald-50 dark:bg-emerald-950/40 p-4 text-xs font-bold text-emerald-950 dark:text-emerald-200 flex items-center gap-3">
            <i class="fa-solid fa-circle-check text-emerald-700 dark:text-emerald-400 text-base"></i>
            <span>{{ session('success') }}</span>
        </div>
    @endif

    @if($errors->any())
        <div class="rounded-lg border border-rose-300 dark:border-rose-700/60 bg-rose-50 dark:bg-rose-950/40 p-4 text-xs font-bold text-rose-900 dark:text-rose-200">
            {{ $errors->first() }}
        </div>
    @endif

    @guest
        <div class="meramot-panel p-6 text-center space-y-3 text-xs">
            <p class="text-sm font-bold text-[var(--foreground)]">Sign in to file an Order Dispute or track your Support Tickets</p>
            <p class="text-[var(--muted-foreground)]">Emergency hotline: <strong>+880 9648-908088</strong> • Email: <strong>support@meramot.bd</strong></p>
            <div class="pt-1">
                <a href="/login" class="meramot-btn-primary min-h-[42px] px-6 font-bold">
                    Sign In to Continue &rarr;
                </a>
            </div>
        </div>
    @else
        @if(($activeCourierChats ?? collect())->isNotEmpty())
            <section class="meramot-panel p-5 sm:p-6 space-y-3 text-xs">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h2 class="text-base font-bold text-[var(--foreground)]">
                            <i class="fa-solid fa-motorcycle mr-1.5 text-[var(--accent-dark)]"></i>Active Courier Conversations
                        </h2>
                        <p class="text-[11px] text-[var(--muted-foreground)] mt-0.5">
                            Direct coordination with assigned couriers and platform dispatch.
                        </p>
                    </div>
                    @php
                        $activeTripCount = isset($activeCourierTripsCount)
                            ? (int) $activeCourierTripsCount
                            : $activeCourierChats->filter(fn ($chat) => !empty($chat['delivery_job_id']))->count();
                    @endphp
                    <span class="rounded bg-[var(--mint-100)] border border-[var(--border)] px-2.5 py-0.5 text-[10px] font-bold text-[var(--accent-dark)] tabular-nums">
                        {{ $activeTripCount > 0 ? ($activeTripCount . ' Active') : 'Direct Support' }}
                    </span>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                    @foreach($activeCourierChats as $chat)
                        <a
                            href="{{ $chat['url'] }}"
                            class="meramot-console-tile flex flex-col sm:flex-row sm:items-center justify-between gap-3 p-3.5"
                        >
                            <div class="min-w-0">
                                <p class="font-bold text-[var(--foreground)] truncate">{{ $chat['title'] }}</p>
                                <p class="text-[11px] text-[var(--muted-foreground)] truncate mt-0.5">{{ $chat['subtitle'] }}</p>
                            </div>
                            <div class="flex items-center gap-2 shrink-0">
                                <span class="rounded border border-[var(--border)] bg-[var(--card)] px-2 py-0.5 text-[10px] font-bold uppercase text-[var(--foreground)]">
                                    {{ $chat['badge'] }}
                                </span>
                                <span class="meramot-btn-primary !px-3.5 !py-1.5 text-[11px] font-bold">
                                    Open Chat &rarr;
                                </span>
                            </div>
                        </a>
                    @endforeach
                </div>
            </section>
        @endif

        <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 text-xs">
            <!-- Left: File Order Dispute -->
            <div class="lg:col-span-6 meramot-panel p-6 space-y-4">
                <div>
                    <h2 class="text-base font-bold text-[var(--foreground)]"><i class="fa-solid fa-scale-balanced mr-1.5 text-amber-700 dark:text-amber-400"></i> Open Order Dispute</h2>
                    <p class="text-[11px] text-[var(--muted-foreground)] mt-0.5">Places workshop payout on hold while our resolution team reviews diagnostic notes and handover records.</p>
                </div>

                @if(($myOrders ?? collect())->isNotEmpty())
                    <form method="POST" action="{{ route('disputes.store') }}" class="space-y-3">
                        @csrf
                        <div>
                            <label class="block font-bold text-[var(--foreground)] mb-1">Select Order</label>
                            <select name="repair_request_id" required class="meramot-input py-2.5 font-bold">
                                @foreach($myOrders as $ord)
                                    <option value="{{ $ord->id }}" @selected((string) ($preselectedOrderId ?? '') === (string) $ord->id)>
                                        Order #{{ $ord->id }} — {{ $ord->title }} ({{ $ord->status }})
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block font-bold text-[var(--foreground)] mb-1">Dispute Evidence &amp; Claim Details</label>
                            <textarea name="reason" rows="3" required minlength="10"
                                      placeholder="Describe the issue with parts quality, warranty terms, or courier handover..."
                                      class="meramot-input py-2.5"></textarea>
                        </div>
                        <button type="submit" class="meramot-btn-primary w-full min-h-[42px] !bg-amber-700 hover:!bg-amber-800 !text-white font-bold">
                            Submit Dispute Claim
                        </button>
                    </form>
                @else
                    <div class="rounded-lg border border-dashed border-[var(--border)] bg-[var(--mint-100)]/60 p-6 text-center text-[var(--muted-foreground)]">
                        You have no orders to attach to a dispute yet. Use the General Support form on the right for account or platform inquiries.
                    </div>
                @endif
            </div>

            <!-- Right: General Support Ticket -->
            <div class="lg:col-span-6 meramot-panel p-6 space-y-4">
                <div>
                    <h2 class="text-base font-bold text-[var(--foreground)]"><i class="fa-solid fa-life-ring mr-1.5 text-[var(--accent-dark)]"></i> Open Help &amp; Support Ticket</h2>
                    <p class="text-[11px] text-[var(--muted-foreground)] mt-0.5">Ask about billing, courier scheduling, workshop onboarding, or technical assistance.</p>
                </div>

                <form method="POST" action="{{ route('support.tickets.store') }}" class="space-y-3">
                    @csrf
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div class="sm:col-span-2">
                            <label class="block font-bold text-[var(--foreground)] mb-1">Subject</label>
                            <input type="text" name="subject" required placeholder="e.g., Courier reschedule or invoice question"
                                   class="meramot-input py-2.5 font-semibold">
                        </div>
                        <div>
                            <label class="block font-bold text-[var(--foreground)] mb-1">Priority</label>
                            <select name="priority" class="meramot-input py-2.5 font-bold">
                                <option value="normal">Normal</option>
                                <option value="high">High</option>
                                <option value="urgent">Urgent</option>
                            </select>
                        </div>
                    </div>
                    <div>
                        <label class="block font-bold text-[var(--foreground)] mb-1">Message</label>
                        <textarea name="message" rows="3" required minlength="8"
                                  placeholder="How can our support engineers help you today?"
                                  class="meramot-input py-2.5"></textarea>
                    </div>
                    <button type="submit" class="meramot-btn-primary w-full min-h-[42px] py-2.5 px-5 font-bold">
                        Create Support Ticket
                    </button>
                </form>
            </div>
        </div>

        <!-- Active Disputes & Support Threads -->
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 text-xs">
            <div class="meramot-panel p-6 space-y-3">
                <h3 class="text-base font-bold text-[var(--foreground)] tabular-nums">My Dispute Cases ({{ ($myDisputes ?? collect())->count() }})</h3>
                @forelse($myDisputes ?? [] as $dc)
                    <div class="meramot-console-tile p-4 space-y-2">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="font-bold text-[var(--foreground)] tabular-nums">Dispute #{{ $dc->id }} • Order #{{ $dc->repair_request_id }}</span>
                            <span class="rounded-full bg-[var(--mint-100)] border border-[var(--border)] px-2.5 py-0.5 text-[10px] font-bold text-[var(--foreground)]">{{ $dc->status }}</span>
                        </div>
                        @foreach($dc->notes as $n)
                            <p class="text-[11px] text-[var(--muted-foreground)] break-words"><strong>{{ $n->author?->name ?? 'Participant' }}:</strong> {{ $n->note }}</p>
                        @endforeach
                        @if(in_array($dc->status, ['OPEN', 'INVESTIGATING', 'WAITING_EVIDENCE', 'WAITING_RESPONSE'], true))
                            <form method="POST" action="{{ route('disputes.notes.store', $dc->id) }}" class="flex flex-wrap sm:flex-nowrap gap-2 pt-1">
                                @csrf
                                <input type="text" name="note" required placeholder="Add follow-up note..."
                                       class="meramot-input flex-1 min-w-0 py-1.5">
                                <button type="submit" class="meramot-btn-primary min-h-[38px] px-3.5 py-1.5 font-bold shrink-0">Post</button>
                            </form>
                        @endif
                    </div>
                @empty
                    <p class="text-[var(--muted-foreground)]">No dispute cases on file.</p>
                @endforelse
            </div>

            <div class="meramot-panel p-6 space-y-3">
                <h3 class="text-base font-bold text-[var(--foreground)] tabular-nums">My Support Tickets ({{ ($myTickets ?? collect())->count() }})</h3>
                @forelse($myTickets ?? [] as $tk)
                    <div class="meramot-console-tile p-4 space-y-2">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="font-bold text-[var(--foreground)] tabular-nums">#{{ $tk->id }} — {{ $tk->subject }}</span>
                            <span class="rounded-full bg-[var(--mint-100)] border border-[var(--border)] px-2.5 py-0.5 text-[10px] font-bold text-[var(--foreground)]">{{ $tk->status }}</span>
                        </div>
                        @foreach($tk->messages as $msg)
                            <p class="text-[11px] break-words {{ $msg->sender_type === 'admin' ? 'text-emerald-900 dark:text-emerald-300 font-semibold' : 'text-[var(--muted-foreground)]' }}">
                                <strong>{{ $msg->sender_type === 'admin' ? 'Meramot Support' : ($msg->author?->name ?? 'You') }}:</strong> {{ $msg->message }}
                            </p>
                        @endforeach
                        @if($tk->status !== 'CLOSED')
                            <form method="POST" action="{{ route('support.tickets.reply', $tk->id) }}" class="flex flex-wrap sm:flex-nowrap gap-2 pt-1">
                                @csrf
                                <input type="text" name="message" required placeholder="Write a reply..."
                                       class="meramot-input flex-1 min-w-0 py-1.5">
                                <button type="submit" class="meramot-btn-primary min-h-[38px] px-3.5 py-1.5 font-bold shrink-0">Reply</button>
                            </form>
                        @endif
                    </div>
                @empty
                    <p class="text-[var(--muted-foreground)]">No support tickets opened yet.</p>
                @endforelse
            </div>
        </div>
    @endguest
</div>
@endsection
