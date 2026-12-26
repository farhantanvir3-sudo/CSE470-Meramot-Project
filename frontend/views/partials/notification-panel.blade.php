@php
    $isModal = ($mode ?? 'dropdown') === 'modal';
@endphp

<!-- Header -->
<div class="flex items-center justify-between gap-2 border-b border-[var(--border)] px-4 py-3">
    <div class="flex items-center gap-2 min-w-0">
        <template x-if="view === 'sources'">
            <button
                type="button"
                @click="view = 'feed'; openMenuId = null"
                class="inline-flex items-center gap-1.5 text-sm font-bold text-[var(--foreground)] hover:text-[var(--accent-dark)] transition"
            >
                <i class="fa-solid fa-arrow-left text-xs"></i>
                <span>Notification sources</span>
            </button>
        </template>
        <template x-if="view !== 'sources'">
            <div class="flex items-center gap-2 min-w-0">
                <h2 @if($isModal) id="meramot-notif-modal-title" @endif class="font-bold text-sm text-[var(--foreground)] truncate">
                    Notifications
                </h2>
                <span
                    x-show="authenticated && unreadCount > 0"
                    x-cloak
                    x-text="unreadCount"
                    class="inline-flex h-5 min-w-[20px] items-center justify-center rounded-full bg-rose-600 px-1.5 text-[10px] font-bold text-white"
                ></span>
            </div>
        </template>
    </div>

    <div class="flex items-center gap-1.5 shrink-0">
        <template x-if="authenticated && view === 'feed'">
            <div class="flex items-center gap-1">
                <button
                    type="button"
                    x-show="unreadCount > 0"
                    x-cloak
                    @click="markAllRead()"
                    :disabled="busy"
                    class="rounded-md px-2 py-1 text-[11px] font-semibold text-[var(--accent-dark)] hover:bg-[var(--mint-100)] transition disabled:opacity-50"
                >
                    Mark all read
                </button>
                <button
                    type="button"
                    x-show="items.length > 0"
                    x-cloak
                    @click="clearAll()"
                    :disabled="busy"
                    class="rounded-md px-2 py-1 text-[11px] font-semibold text-[var(--muted-foreground)] hover:text-rose-700 dark:hover:text-rose-400 hover:bg-rose-50 dark:hover:bg-rose-950/40 transition disabled:opacity-50"
                >
                    Clear
                </button>
            </div>
        </template>

        <template x-if="authenticated">
            <button
                type="button"
                @click="view = view === 'sources' ? 'feed' : 'sources'; openMenuId = null"
                class="relative flex h-7 w-7 items-center justify-center rounded-md text-[var(--muted-foreground)] hover:bg-[var(--mint-100)] hover:text-[var(--foreground)] transition"
                title="Mute preferences"
                aria-label="Notification sources"
            >
                <i class="fa-solid fa-sliders text-xs"></i>
                <span
                    x-show="mutedCount() > 0"
                    x-cloak
                    class="absolute top-1 right-1 h-1.5 w-1.5 rounded-full bg-amber-500"
                ></span>
            </button>
        </template>

        @if($isModal)
            <button
                type="button"
                @click="closeContainer()"
                class="flex h-7 w-7 items-center justify-center rounded-md text-[var(--muted-foreground)] hover:bg-[var(--mint-100)] hover:text-[var(--foreground)] transition"
                aria-label="Close notifications"
            >
                <i class="fa-solid fa-xmark text-xs"></i>
            </button>
        @endif
    </div>
</div>

<!-- Filter Tabs (Authenticated Feed Only) -->
<div
    x-show="authenticated && view === 'feed'"
    x-cloak
    class="flex items-center gap-1.5 border-b border-[var(--border)] bg-[var(--mint-100)]/40 px-4 py-2"
>
    <button
        type="button"
        @click="setTab('all')"
        :class="tab === 'all' ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)]' : 'bg-[var(--card)] text-[var(--foreground)] hover:bg-[var(--mint-200)]/70'"
        class="rounded-full px-3 py-1 text-[11px] font-semibold border border-[var(--border)] transition"
    >
        All
    </button>
    <button
        type="button"
        @click="setTab('unread')"
        :class="tab === 'unread' ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)]' : 'bg-[var(--card)] text-[var(--foreground)] hover:bg-[var(--mint-200)]/70'"
        class="rounded-full px-3 py-1 text-[11px] font-semibold border border-[var(--border)] inline-flex items-center gap-1 transition"
    >
        <span>Unread</span>
        <span x-show="unreadCount > 0" x-cloak x-text="'(' + unreadCount + ')'"></span>
    </button>
</div>

<!-- Main Body -->
<div class="max-h-80 overflow-y-auto divide-y divide-[var(--border)]/70" @click="openMenuId = null" @scroll="openMenuId = null">

    <!-- Feed View -->
    <template x-if="view === 'feed'">
        <div>
            <template x-for="item in filteredItems()" :key="item.id">
                <div
                    @click="openItem(item)"
                    :class="[
                        item.severity === 'danger'
                            ? 'bg-rose-50/85 hover:bg-rose-100/80 dark:bg-rose-950/35 dark:hover:bg-rose-900/50'
                            : (item.is_read
                                ? 'bg-transparent hover:bg-[var(--mint-100)]/60'
                                : 'bg-[var(--mint-100)]/90 hover:bg-[var(--mint-200)]/70'),
                        item.action_url ? 'cursor-pointer' : 'cursor-default'
                    ]"
                    class="relative group px-4 py-3 flex items-start gap-3 transition"
                >
                    <!-- Icon -->
                    <div
                        :class="item.severity === 'danger'
                            ? 'bg-rose-100 text-rose-700 dark:bg-rose-900/60 dark:text-rose-200'
                            : (item.severity === 'warning'
                                ? 'bg-amber-100 text-amber-700 dark:bg-amber-900/50 dark:text-amber-200'
                                : 'bg-[var(--mint-200)] text-[var(--accent-dark)]')"
                        class="mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-full"
                    >
                        <i :class="'fa-solid ' + (item.icon || 'fa-bell') + ' text-xs'"></i>
                    </div>

                    <!-- Content -->
                    <div class="min-w-0 flex-1 pr-6">
                        <div class="flex items-start justify-between gap-2">
                            <p
                                :class="[
                                    item.severity === 'danger' ? 'text-rose-900 dark:text-rose-200' : 'text-[var(--foreground)]',
                                    item.is_read ? 'font-medium' : 'font-bold'
                                ]"
                                class="text-xs leading-snug"
                                x-text="item.title"
                            ></p>
                        </div>
                        <p
                            :class="item.severity === 'danger' ? 'text-rose-800 dark:text-rose-300' : 'text-[var(--muted-foreground)]'"
                            class="mt-0.5 text-[11px] leading-relaxed line-clamp-2"
                            x-text="item.message"
                        ></p>
                        <div class="mt-1 flex items-center gap-1.5 text-[10px] text-[var(--muted-foreground)]">
                            <span class="font-medium text-[var(--foreground)]/75" x-text="item.source_label"></span>
                            <span>&middot;</span>
                            <span x-text="item.time_ago"></span>
                        </div>
                    </div>

                    <!-- Unread Dot + Three-Dot Action Menu -->
                    <div class="flex items-center gap-1.5 shrink-0">
                        <span
                            x-show="!item.is_read"
                            class="h-2 w-2 rounded-full"
                            :class="item.severity === 'danger' ? 'bg-rose-600' : 'bg-[var(--accent-dark)]'"
                        ></span>

                        <div class="relative">
                            <button
                                type="button"
                                @click.stop="toggleItemMenu(item.id, $event)"
                                class="flex h-7 w-7 items-center justify-center rounded-full text-[var(--muted-foreground)] hover:bg-[var(--mint-200)] hover:text-[var(--foreground)] transition"
                                title="Notification options"
                                aria-label="Notification options"
                            >
                                <i class="fa-solid fa-ellipsis text-xs"></i>
                            </button>

                            <div
                                x-show="openMenuId === item.id"
                                x-cloak
                                @click.stop
                                @resize.window="openMenuId = null"
                                :style="openMenuId === item.id ? menuStyle : {}"
                                class="fixed z-[160] w-52 rounded-lg border border-[var(--border)] bg-[var(--card)] py-1 shadow-xl text-[11px]"
                            >
                                <button
                                    type="button"
                                    @click="toggleRead(item)"
                                    class="flex w-full items-center gap-2 px-3 py-1.5 text-left text-[var(--foreground)] hover:bg-[var(--mint-100)] transition"
                                >
                                    <i class="fa-regular fa-envelope-open text-[10px] w-3.5 text-[var(--muted-foreground)]"></i>
                                    <span x-text="item.is_read ? 'Mark as unread' : 'Mark as read'"></span>
                                </button>

                                <template x-if="item.can_mute">
                                    <button
                                        type="button"
                                        @click="muteSource(item.source_key, item.source_label)"
                                        class="flex w-full items-center gap-2 px-3 py-1.5 text-left text-[var(--foreground)] hover:bg-[var(--mint-100)] transition"
                                    >
                                        <i class="fa-regular fa-bell-slash text-[10px] w-3.5 text-[var(--muted-foreground)]"></i>
                                        <span class="truncate" x-text="'Mute ' + item.source_label"></span>
                                    </button>
                                </template>

                                <template x-if="item.can_mute && item.source_entity_key && item.source_entity_label">
                                    <button
                                        type="button"
                                        @click="muteSource(item.source_entity_key, item.source_entity_label)"
                                        class="flex w-full items-center gap-2 px-3 py-1.5 text-left text-[var(--foreground)] hover:bg-[var(--mint-100)] transition"
                                    >
                                        <i class="fa-solid fa-store-slash text-[10px] w-3.5 text-[var(--muted-foreground)]"></i>
                                        <span class="truncate" x-text="'Mute ' + item.source_entity_label"></span>
                                    </button>
                                </template>

                                <button
                                    type="button"
                                    @click="dismissItem(item.id)"
                                    class="flex w-full items-center gap-2 px-3 py-1.5 text-left text-rose-700 dark:text-rose-400 hover:bg-rose-50 dark:hover:bg-rose-950/40 transition"
                                >
                                    <i class="fa-regular fa-trash-can text-[10px] w-3.5"></i>
                                    <span>Remove</span>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </template>

            <!-- Empty State -->
            <div x-show="filteredItems().length === 0" class="px-5 py-8 text-center">
                <div class="mx-auto mb-2.5 flex h-10 w-10 items-center justify-center rounded-full bg-[var(--mint-100)] text-[var(--muted-foreground)]">
                    <i class="fa-regular fa-bell text-base"></i>
                </div>
                <p
                    class="text-xs font-semibold text-[var(--foreground)]"
                    x-text="!authenticated ? 'No notifications' : (tab === 'unread' ? 'No unread notifications' : 'No new notifications')"
                ></p>
                <div class="mt-2.5 flex items-center justify-center gap-3">
                    <template x-if="authenticated && mutedCount() > 0">
                        <button
                            type="button"
                            @click="view = 'sources'"
                            class="text-[11px] font-semibold text-[var(--accent-dark)] hover:underline"
                        >
                            Manage muted sources
                        </button>
                    </template>
                    <template x-if="!authenticated">
                        <a
                            href="/login"
                            @click="closeContainer()"
                            class="meramot-btn-primary px-4 py-1.5 text-[11px]"
                        >
                            Sign in
                        </a>
                    </template>
                </div>
            </div>
        </div>
    </template>

    <!-- Notification Sources / Mute Preferences View -->
    <template x-if="view === 'sources'">
        <div class="p-3 space-y-2">
            <template x-for="src in sources" :key="src.key">
                <div class="flex items-center justify-between gap-3 rounded-lg border border-[var(--border)] bg-[var(--mint-100)]/45 px-3 py-2.5">
                    <div class="flex items-center gap-2.5 min-w-0">
                        <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-[var(--mint-200)] text-[var(--accent-dark)]">
                            <i :class="'fa-solid ' + (src.icon || 'fa-bell') + ' text-[11px]'"></i>
                        </span>
                        <span class="text-xs font-semibold text-[var(--foreground)] truncate" x-text="src.label"></span>
                    </div>

                    <template x-if="src.can_mute">
                        <button
                            type="button"
                            @click="toggleSourceMute(src)"
                            :disabled="busy"
                            :class="src.muted
                                ? 'bg-slate-200 text-slate-700 hover:bg-slate-300 dark:bg-slate-700 dark:text-slate-200 dark:hover:bg-[var(--mint-200)]'
                                : 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] hover:opacity-90'"
                            class="rounded-full px-3 py-1 text-[10px] font-bold transition shrink-0 disabled:opacity-50"
                            x-text="src.muted ? 'Muted' : 'On'"
                        ></button>
                    </template>
                    <template x-if="!src.can_mute">
                        <span class="rounded-full bg-[var(--mint-200)] px-2.5 py-0.5 text-[10px] font-semibold text-[var(--muted-foreground)] shrink-0">
                            Required
                        </span>
                    </template>
                </div>
            </template>

            <template x-if="entityMutes.length > 0">
                <div class="pt-2 space-y-1.5">
                    <p class="px-1 text-[10px] font-bold uppercase tracking-wider text-[var(--muted-foreground)]">Muted shops</p>
                    <template x-for="em in entityMutes" :key="em.source_key">
                        <div class="flex items-center justify-between gap-2 rounded-lg border border-[var(--border)] bg-[var(--card)] px-3 py-2">
                            <span class="text-xs font-medium text-[var(--foreground)] truncate" x-text="em.source_label"></span>
                            <button
                                type="button"
                                @click="unmuteSource(em.source_key)"
                                :disabled="busy"
                                class="text-[11px] font-bold text-[var(--accent-dark)] hover:underline shrink-0"
                            >
                                Unmute
                            </button>
                        </div>
                    </template>
                </div>
            </template>
        </div>
    </template>
</div>

<!-- Role-Specific Footer -->
<div class="border-t border-[var(--border)] bg-[var(--mint-100)]/35 px-4 py-2.5 flex items-center justify-between gap-2 text-[11px]">
    @if($isVendorAuth)
        <div class="flex items-center gap-3">
            <a href="{{ $vendorWorkspaceUrl }}" @click="closeContainer()" class="font-bold text-[var(--accent-dark)] hover:underline">Dashboard</a>
            <a href="/orders" @click="closeContainer()" class="font-medium text-[var(--muted-foreground)] hover:text-[var(--foreground)]">Bulk Orders</a>
        </div>
        <a href="/notifications" @click="closeContainer()" class="font-semibold text-[var(--muted-foreground)] hover:text-[var(--foreground)]">All notifications &rarr;</a>
    @elseif($isAdminAuth)
        <div class="flex items-center gap-3">
            <a href="/admin/financial-overview" @click="closeContainer()" class="font-bold text-[var(--accent-dark)] hover:underline">Ledger</a>
            <a href="/admin/moderation" @click="closeContainer()" class="font-medium text-[var(--muted-foreground)] hover:text-[var(--foreground)]">Users</a>
        </div>
        <a href="/notifications" @click="closeContainer()" class="font-semibold text-[var(--muted-foreground)] hover:text-[var(--foreground)]">All notifications &rarr;</a>
    @elseif($isRiderAuth)
        <a href="/delivery" @click="closeContainer()" class="font-bold text-[var(--accent-dark)] hover:underline">Deliveries</a>
        <a href="/notifications" @click="closeContainer()" class="font-semibold text-[var(--muted-foreground)] hover:text-[var(--foreground)]">All notifications &rarr;</a>
    @elseif(auth()->check())
        <a href="/requests" @click="closeContainer()" class="font-bold text-[var(--accent-dark)] hover:underline">{{ $isBannedCustomer ? 'Orders' : 'My Orders' }}</a>
        <a href="/notifications" @click="closeContainer()" class="font-semibold text-[var(--muted-foreground)] hover:text-[var(--foreground)]">All notifications &rarr;</a>
    @else
        <a href="/login" @click="closeContainer()" class="font-bold text-[var(--accent-dark)] hover:underline">Sign in</a>
        <a href="/shops/explore" @click="closeContainer()" class="font-semibold text-[var(--muted-foreground)] hover:text-[var(--foreground)]">Explore Workshops &rarr;</a>
    @endif
</div>
