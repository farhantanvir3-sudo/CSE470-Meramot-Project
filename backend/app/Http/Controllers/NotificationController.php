<?php

namespace App\Http\Controllers;

use App\Models\Notification;
use App\Models\NotificationMute;
use App\Services\NotificationHubService;
use Illuminate\Http\Request;

/**
 * Handles role-aware notification feed, clear-all, dismiss, read-state, and Facebook-style source muting.
 */
class NotificationController extends Controller
{
    public function __construct(
        private readonly NotificationHubService $hub
    ) {
    }

    public function feed(Request $request)
    {
        $filter = (string) $request->query('filter', 'all');
        return response()->json(
            $this->hub->buildFeedPayload($request->user(), $filter)
        );
    }

    public function markRead(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return $request->expectsJson()
                ? response()->json(['message' => 'Unauthorized'], 401)
                : redirect()->route('login');
        }

        if ($request->boolean('popup_only')) {
            Notification::where('user_id', $user->id)
                ->visible()
                ->where('is_read', false)
                ->whereNull('popup_shown_at')
                ->update(['popup_shown_at' => now()]);
        } elseif ($request->boolean('mark_unread') && $request->filled('notification_id')) {
            Notification::where('user_id', $user->id)
                ->where('id', (int) $request->input('notification_id'))
                ->update([
                    'is_read' => false,
                    'read_at' => null,
                ]);
        } else {
            $query = Notification::where('user_id', $user->id)
                ->visible()
                ->where('is_read', false);

            if ($request->filled('notification_id')) {
                $query->where('id', (int) $request->input('notification_id'));
            }

            $query->update([
                'is_read' => true,
                'read_at' => now(),
                'popup_shown_at' => now(),
            ]);
        }

        $feed = $this->hub->buildFeedPayload($user, (string) $request->input('filter', 'all'));

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'unread_count' => $feed['unread_count'],
                'feed' => $feed,
            ]);
        }

        return back()->with('success', 'Notifications updated.');
    }

    public function clearAll(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return $request->expectsJson()
                ? response()->json(['message' => 'Unauthorized'], 401)
                : redirect()->route('login');
        }

        $now = now();
        Notification::where('user_id', $user->id)
            ->visible()
            ->update([
                'is_read' => true,
                'read_at' => $now,
                'popup_shown_at' => $now,
                'cleared_at' => $now,
            ]);

        $feed = $this->hub->buildFeedPayload($user, 'all');

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'unread_count' => 0,
                'feed' => $feed,
            ]);
        }

        return back()->with('success', 'Notifications cleared.');
    }

    public function dismiss(Request $request, int $id)
    {
        $user = $request->user();
        if (!$user) {
            return $request->expectsJson()
                ? response()->json(['message' => 'Unauthorized'], 401)
                : redirect()->route('login');
        }

        $notif = Notification::where('user_id', $user->id)->findOrFail($id);
        $now = now();
        $notif->update([
            'is_read' => true,
            'read_at' => $notif->read_at ?? $now,
            'popup_shown_at' => $notif->popup_shown_at ?? $now,
            'cleared_at' => $now,
        ]);

        $feed = $this->hub->buildFeedPayload($user, (string) $request->input('filter', 'all'));

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'unread_count' => $feed['unread_count'],
                'feed' => $feed,
            ]);
        }

        return back();
    }

    public function toggleRead(Request $request, int $id)
    {
        $user = $request->user();
        if (!$user) {
            return $request->expectsJson()
                ? response()->json(['message' => 'Unauthorized'], 401)
                : redirect()->route('login');
        }

        $notif = Notification::where('user_id', $user->id)->findOrFail($id);
        $nextRead = !$notif->is_read;
        $notif->update([
            'is_read' => $nextRead,
            'read_at' => $nextRead ? now() : null,
            'popup_shown_at' => $notif->popup_shown_at ?? now(),
        ]);

        $feed = $this->hub->buildFeedPayload($user, (string) $request->input('filter', 'all'));

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'is_read' => $nextRead,
                'unread_count' => $feed['unread_count'],
                'feed' => $feed,
            ]);
        }

        return back();
    }

    public function muteSource(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return $request->expectsJson()
                ? response()->json(['message' => 'Unauthorized'], 401)
                : redirect()->route('login');
        }

        $validated = $request->validate([
            'source_key' => 'required|string|max:80',
            'source_label' => 'nullable|string|max:120',
        ]);

        $sourceKey = trim($validated['source_key']);
        if ($sourceKey === 'account_moderation') {
            return $request->expectsJson()
                ? response()->json(['ok' => false, 'message' => 'Account restriction notices cannot be muted.'], 422)
                : back()->with('warning', 'Account restriction notices cannot be muted.');
        }

        $label = trim((string) ($validated['source_label'] ?? ''));
        if ($label === '') {
            foreach (NotificationHubService::sourcesForRole($user->role) as $src) {
                if ($src['key'] === $sourceKey) {
                    $label = $src['label'];
                    break;
                }
            }
        }
        if ($label === '') {
            $label = $sourceKey;
        }

        NotificationMute::updateOrCreate(
            ['user_id' => $user->id, 'source_key' => $sourceKey],
            ['source_label' => mb_substr($label, 0, 120), 'muted_until' => null]
        );

        $feed = $this->hub->buildFeedPayload($user, (string) $request->input('filter', 'all'));

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'unread_count' => $feed['unread_count'],
                'feed' => $feed,
            ]);
        }

        return back()->with('success', "Muted {$label}.");
    }

    public function unmuteSource(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return $request->expectsJson()
                ? response()->json(['message' => 'Unauthorized'], 401)
                : redirect()->route('login');
        }

        $validated = $request->validate([
            'source_key' => 'required|string|max:80',
        ]);

        NotificationMute::where('user_id', $user->id)
            ->where('source_key', trim($validated['source_key']))
            ->delete();

        $feed = $this->hub->buildFeedPayload($user, (string) $request->input('filter', 'all'));

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'unread_count' => $feed['unread_count'],
                'feed' => $feed,
            ]);
        }

        return back()->with('success', 'Notification source unmuted.');
    }
}
