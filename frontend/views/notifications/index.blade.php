@extends('layouts.app')

@section('title', 'Notifications | Meramot')

@section('content')
<div data-live-region="notifications-center" class="mx-auto max-w-4xl px-3 py-3 sm:px-4 sm:py-5 md:px-6 space-y-4 sm:space-y-5" x-data="{ sourcesOpen: false }">
    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-[var(--border)] pb-4">
        <div>
            <h1 class="text-xl sm:text-2xl font-bold text-[var(--foreground)]">Notifications</h1>
            @if(($unreadCount ?? 0) > 0)
                <p class="text-xs text-[var(--muted-foreground)] mt-0.5 tabular-nums">{{ $unreadCount }} unread</p>
            @endif
        </div>

        <div class="flex flex-wrap items-center gap-2 text-xs">
            <a href="{{ url('/notifications?filter=ALL' . ($sourceFilter ? '&source=' . urlencode($sourceFilter) : '')) }}"
               class="inline-flex items-center min-h-[40px] rounded-md px-3.5 py-1.5 font-semibold border transition {{ ($channelFilter ?? 'ALL') === 'ALL' ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] border-[var(--accent-dark)] shadow-sm' : 'bg-[var(--card)] text-[var(--foreground)] border-[var(--border)] hover:bg-[var(--mint-100)]' }}">
                All
            </a>
            <a href="{{ url('/notifications?filter=UNREAD' . ($sourceFilter ? '&source=' . urlencode($sourceFilter) : '')) }}"
               class="inline-flex items-center min-h-[40px] rounded-md px-3.5 py-1.5 font-semibold border tabular-nums transition {{ ($channelFilter ?? 'ALL') === 'UNREAD' ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] border-[var(--accent-dark)] shadow-sm' : 'bg-[var(--card)] text-[var(--foreground)] border-[var(--border)] hover:bg-[var(--mint-100)]' }}">
                Unread ({{ $unreadCount ?? 0 }})
            </a>

            <button type="button"
                    @click="sourcesOpen = !sourcesOpen"
                    class="min-h-[40px] rounded-md border border-[var(--border)] bg-[var(--card)] hover:bg-[var(--mint-100)] px-3.5 py-1.5 font-semibold text-[var(--foreground)] inline-flex items-center gap-1.5 transition">
                <i class="fa-solid fa-sliders text-[11px]"></i>
                <span>Sources</span>
            </button>

            @if(($unreadCount ?? 0) > 0)
                <form method="POST" action="{{ route('notifications.mark-read') }}" class="inline">
                    @csrf
                    <button type="submit"
                            class="min-h-[40px] rounded-md border border-emerald-300 bg-emerald-50 hover:bg-emerald-100 px-3.5 py-1.5 font-semibold text-emerald-900 transition">
                        Mark all read
                    </button>
                </form>
            @endif

            @if(count($notifications) > 0)
                <form method="POST" action="{{ route('notifications.clear') }}" class="inline">
                    @csrf
                    <button type="submit"
                            class="min-h-[40px] rounded-md border border-rose-200 bg-rose-50 hover:bg-rose-100 px-3.5 py-1.5 font-semibold text-rose-800 transition">
                        Clear all
                    </button>
                </form>
            @endif
        </div>
    </div>

    <!-- Notification Sources / Mute Preferences Drawer -->
    <div x-show="sourcesOpen" x-cloak class="meramot-panel p-4 space-y-3">
        <div class="flex items-center justify-between border-b border-[var(--border)] pb-2">
            <span class="text-xs font-bold text-[var(--foreground)]">Notification sources</span>
            @if(!empty($sourceFilter))
                <a href="{{ url('/notifications?filter=' . ($channelFilter ?? 'ALL')) }}" class="text-[11px] font-semibold text-[var(--accent-dark)] hover:underline">
                    Reset source filter
                </a>
            @endif
        </div>

        <div class="grid gap-2 sm:grid-cols-2">
            @foreach(($sources ?? []) as $src)
                <div class="flex items-center justify-between gap-3 rounded-md border border-[var(--border)] bg-[var(--mint-100)]/55 px-3 py-2 text-xs">
                    <a href="{{ url('/notifications?filter=' . ($channelFilter ?? 'ALL') . '&source=' . urlencode($src['key'])) }}"
                       class="flex items-center gap-2 font-semibold text-[var(--foreground)] hover:text-[var(--accent-dark)] truncate">
                        <i class="fa-solid {{ $src['icon'] ?? 'fa-bell' }} text-[11px] text-[var(--accent-dark)]"></i>
                        <span class="truncate">{{ $src['label'] }}</span>
                    </a>

                    @if(!empty($src['can_mute']))
                        <form method="POST" action="{{ !empty($src['muted']) ? route('notifications.unmute') : route('notifications.mute') }}" class="inline shrink-0">
                            @csrf
                            <input type="hidden" name="source_key" value="{{ $src['key'] }}">
                            <input type="hidden" name="source_label" value="{{ $src['label'] }}">
                            <button type="submit"
                                    class="rounded-full px-3 py-1 text-[10px] font-bold transition {{ !empty($src['muted']) ? 'bg-[var(--mint-200)] text-[var(--muted-foreground)] hover:opacity-80' : 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] hover:opacity-90' }}">
                                {{ !empty($src['muted']) ? 'Muted' : 'On' }}
                            </button>
                        </form>
                    @else
                        <span class="rounded-full bg-[var(--mint-200)] px-2.5 py-0.5 text-[10px] font-semibold text-[var(--muted-foreground)] shrink-0">
                            Required
                        </span>
                    @endif
                </div>
            @endforeach
        </div>

        @if(!empty($entityMutes))
            <div class="pt-2 border-t border-[var(--border)] space-y-1.5">
                <p class="text-[10px] font-bold uppercase tracking-wider text-[var(--muted-foreground)]">Muted shops</p>
                <div class="flex flex-wrap gap-2">
                    @foreach($entityMutes as $em)
                        <form method="POST" action="{{ route('notifications.unmute') }}" class="inline-flex items-center gap-2 rounded-full border border-[var(--border)] bg-[var(--mint-100)] px-3 py-1 text-[11px]">
                            @csrf
                            <input type="hidden" name="source_key" value="{{ $em['source_key'] }}">
                            <span class="font-medium text-[var(--foreground)]">{{ $em['source_label'] }}</span>
                            <button type="submit" class="font-bold text-[var(--accent-dark)] hover:underline">Unmute</button>
                        </form>
                    @endforeach
                </div>
            </div>
        @endif
    </div>

    <!-- Notification List -->
    <div class="meramot-panel p-4 md:p-5 space-y-2.5">
        @forelse($notifications as $item)
            @php
                $isDanger = ($item->severity ?? '') === 'danger';
                $rowCls = $isDanger
                    ? 'border-rose-300 bg-rose-50/85'
                    : ($item->is_read ? 'border-[var(--border)] bg-[var(--mint-100)]/45' : 'border-emerald-300 bg-emerald-50/70');
                $canMute = ($item->source_key ?? '') !== 'account_moderation';
            @endphp
            <div class="rounded-lg border p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-xs {{ $rowCls }}">
                <div class="space-y-1 min-w-0 flex-1">
                    <div class="flex flex-wrap items-center gap-2">
                        @if(!$item->is_read)
                            <span class="h-2 w-2 rounded-full {{ $isDanger ? 'bg-rose-600' : 'bg-[var(--accent-dark)]' }}"></span>
                        @endif
                        <span class="{{ $item->is_read ? 'font-semibold' : 'font-bold' }} text-sm {{ $isDanger ? 'text-rose-900' : 'text-[var(--foreground)]' }} break-words">{{ $item->title }}</span>
                        <span class="text-[10px] text-[var(--muted-foreground)]">{{ $item->source_label ?: 'Notification' }} &middot; {{ optional($item->created_at)->diffForHumans() }}</span>
                    </div>
                    <p class="{{ $isDanger ? 'text-rose-800' : 'text-[var(--muted-foreground)]' }} leading-relaxed break-words">{{ $item->message }}</p>
                </div>

                <div class="flex items-center gap-2 shrink-0 self-start sm:self-center">
                    @if($item->action_url)
                        <a href="{{ $item->action_url }}" class="meramot-btn-primary min-h-[38px] px-3.5 py-1.5 text-[11px] font-bold">
                            Open &rarr;
                        </a>
                    @endif
                    @if($canMute && !empty($item->source_key))
                        <form method="POST" action="{{ route('notifications.mute') }}" class="inline">
                            @csrf
                            <input type="hidden" name="source_key" value="{{ $item->source_key }}">
                            <input type="hidden" name="source_label" value="{{ $item->source_label }}">
                            <button type="submit" title="Mute {{ $item->source_label }}" aria-label="Mute {{ $item->source_label }}" class="min-h-[38px] min-w-[38px] inline-flex items-center justify-center rounded-md border border-[var(--border)] bg-[var(--card)] hover:bg-[var(--mint-100)] px-2.5 py-1.5 text-[11px] text-[var(--muted-foreground)] hover:text-[var(--foreground)] transition">
                                <i class="fa-regular fa-bell-slash"></i>
                            </button>
                        </form>
                    @endif
                    <form method="POST" action="{{ route('notifications.dismiss', $item->id) }}" class="inline">
                        @csrf
                        <button type="submit" title="Remove" aria-label="Remove notification" class="min-h-[38px] min-w-[38px] inline-flex items-center justify-center rounded-md border border-[var(--border)] bg-[var(--card)] hover:bg-rose-50 px-2.5 py-1.5 text-[11px] text-[var(--muted-foreground)] hover:text-rose-700 transition">
                            <i class="fa-regular fa-trash-can"></i>
                        </button>
                    </form>
                </div>
            </div>
        @empty
            <div class="rounded-lg border border-dashed border-[var(--border)] bg-[var(--mint-100)]/45 p-10 text-center text-xs text-[var(--muted-foreground)]">
                <i class="fa-regular fa-bell text-2xl mb-2 block text-[var(--accent-dark)]"></i>
                {{ ($channelFilter ?? 'ALL') === 'UNREAD' ? 'No unread notifications' : 'No new notifications' }}
            </div>
        @endforelse

        @if(method_exists($notifications, 'links'))
            <div class="pt-3">
                {{ $notifications->links() }}
            </div>
        @endif
    </div>
</div>
@endsection
