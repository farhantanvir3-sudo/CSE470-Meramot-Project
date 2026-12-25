<?php

namespace App\Services;

use App\Models\DeliveryAgent;
use App\Models\DeliveryJob;
use App\Models\User;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\Log;
use Pusher\Pusher;

/**
 * Lightweight Pusher Channels broadcaster & private-channel authorizer.
 */
class RealtimeBroadcastService
{
    /** @var callable|null */
    private static $fakeTriggerHandler = null;

    private ?Pusher $client = null;

    /**
     * Intercept outgoing trigger calls during automated tests without network I/O.
     */
    public static function fakeUsing(?callable $handler): void
    {
        self::$fakeTriggerHandler = $handler;
    }

    public static function resetFake(): void
    {
        self::$fakeTriggerHandler = null;
    }

    public function isConfigured(): bool
    {
        if (config('broadcasting.default') !== 'pusher') {
            return false;
        }

        if (app()->environment('testing') && !config('broadcasting.allow_in_testing', false)) {
            return false;
        }

        $cfg = $this->pusherConfig();
        $appId = trim((string) ($cfg['app_id'] ?? ''));
        $key = trim((string) ($cfg['key'] ?? ''));
        $secret = trim((string) ($cfg['secret'] ?? ''));
        $cluster = trim((string) ($cfg['options']['cluster'] ?? ''));

        if ($appId === '' || $key === '' || $secret === '' || $cluster === '') {
            return false;
        }

        foreach ([$appId, $key, $secret] as $val) {
            if (str_starts_with(strtolower($val), 'your_pusher_')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Private channels owned by a signed-in user.
     *
     * @return list<string>
     */
    public function channelsForUser(?User $user): array
    {
        if (!$user) {
            return [];
        }

        $channels = ["private-user.{$user->id}"];
        $role = strtolower(trim((string) $user->role));

        if ($role === 'vendor') {
            $channels[] = 'private-role.vendors';
        } elseif ($role === 'admin') {
            $channels[] = 'private-role.admins';
        } elseif ($role === 'delivery_agent' || $role === 'delivery') {
            $channels[] = 'private-role.riders';
        }

        return $channels;
    }

    /**
     * Public client bootstrap payload safe to embed in Blade (never exposes app secret).
     *
     * @return array<string, mixed>
     */
    public function publicClientConfig(?User $user): array
    {
        if (!$user || !$this->isConfigured()) {
            return ['enabled' => false];
        }

        $cfg = $this->pusherConfig();

        return [
            'enabled' => true,
            'key' => (string) ($cfg['key'] ?? ''),
            'cluster' => (string) ($cfg['options']['cluster'] ?? 'ap2'),
            'auth_endpoint' => '/realtime/auth',
            'user_id' => (int) $user->id,
            'role' => strtolower(trim((string) $user->role)),
            'channels' => $this->channelsForUser($user),
        ];
    }

    /**
     * Broadcast an event over Pusher Channels safely with short timeouts.
     *
     * @param string|list<string> $channels
     * @param array<string, mixed> $payload
     */
    public function trigger(string|array $channels, string $event, array $payload): bool
    {
        if (!$this->isConfigured()) {
            return false;
        }

        $channelList = is_array($channels) ? array_values(array_filter($channels)) : [$channels];
        if ($channelList === []) {
            return false;
        }

        if (self::$fakeTriggerHandler !== null) {
            call_user_func(self::$fakeTriggerHandler, $channelList, $event, $payload);
            return true;
        }

        try {
            $this->client()->trigger($channelList, $event, $payload);
            return true;
        } catch (\Throwable $e) {
            Log::warning('[RealtimeBroadcastService] trigger failed: ' . $e->getMessage(), [
                'channels' => $channelList,
                'event' => $event,
            ]);
            return false;
        }
    }

    /**
     * Authorize subscription to private user and role channels.
     */
    public function authorizeChannel(User $user, string $channelName, string $socketId): ?string
    {
        $channel = trim($channelName);
        $sid = trim($socketId);
        if ($channel === '' || $sid === '' || !preg_match('/^\d+\.\d+$/', $sid)) {
            return null;
        }

        if (!$this->isConfigured() || !$this->userCanAccessChannel($user, $channel)) {
            return null;
        }

        try {
            return $this->client()->authorizeChannel($channel, $sid);
        } catch (\Throwable $e) {
            Log::warning('[RealtimeBroadcastService] authorizeChannel failed: ' . $e->getMessage(), [
                'user_id' => $user->id,
                'channel' => $channel,
            ]);
            return null;
        }
    }

    public static function riderSupportChannel(int $riderId): string
    {
        return "private-rider-support.{$riderId}";
    }

    public static function riderChatChannel(int $deliveryJobId, int $userAId, int $userBId): string
    {
        $minUserId = min($userAId, $userBId);
        $maxUserId = max($userAId, $userBId);

        return "private-rider-chat.{$deliveryJobId}.{$minUserId}.{$maxUserId}";
    }

    private function userCanAccessChannel(User $user, string $channel): bool
    {
        if (preg_match('/^private-user\.(\d+)$/', $channel, $matches)) {
            return (int) $matches[1] === (int) $user->id;
        }

        $role = strtolower(trim((string) $user->role));

        if (preg_match('/^private-rider-support\.(\d+)$/', $channel, $matches)) {
            $riderId = (int) $matches[1];
            if ($role === 'admin') {
                return true;
            }
            if (in_array($role, ['delivery_agent', 'delivery'], true)) {
                $agent = $user->deliveryAgent;
                return $this->isApprovedActiveAgent($user, $agent)
                    && (int) $agent->id === $riderId;
            }
            return false;
        }

        if (preg_match('/^private-rider-chat\.(\d+)\.(\d+)\.(\d+)$/', $channel, $matches)) {
            $jobId = (int) $matches[1];
            $userA = (int) $matches[2];
            $userB = (int) $matches[3];
            if ($userA <= 0 || $userB <= 0 || $userA > $userB) {
                return false;
            }

            $job = DeliveryJob::with([
                'deliveryAgent.user',
                'repairRequest.repairJob.shop.vendorProfile',
                'repairRequest.requestedShop.vendorProfile',
                'repairJob.shop.vendorProfile',
            ])->find($jobId);

            if (!$job || !$job->delivery_agent_id || !$job->deliveryAgent || !$job->deliveryAgent->user_id) {
                return false;
            }

            $riderUserId = (int) $job->deliveryAgent->user_id;
            if (!in_array($riderUserId, [$userA, $userB], true)) {
                return false;
            }

            if ($role === 'admin') {
                return true;
            }

            $req = $job->repairRequest ?? $job->repairJob?->repairRequest;
            $isActiveJob = in_array(strtoupper((string) $job->status), DeliveryLifecycleService::ACTIVE_STATUSES, true)
                && (!$req || !in_array(strtoupper((string) $req->status), ['CANCELLED', 'REJECTED'], true));

            $customerId = $req?->customer_id ? (int) $req->customer_id : null;
            $vendorUserId = $job->repairJob?->shop?->vendorProfile?->user_id
                ?? $req?->repairJob?->shop?->vendorProfile?->user_id
                ?? $req?->requestedShop?->vendorProfile?->user_id;
            $vendorUserId = $vendorUserId ? (int) $vendorUserId : null;

            if (in_array($role, ['delivery_agent', 'delivery'], true)) {
                $agent = $user->deliveryAgent;
                if (
                    !$this->isApprovedActiveAgent($user, $agent)
                    || (int) $agent->id !== (int) $job->delivery_agent_id
                    || !in_array((int) $user->id, [$userA, $userB], true)
                ) {
                    return false;
                }

                $otherUserId = ($userA === (int) $user->id) ? $userB : $userA;
                if ($isActiveJob && (($customerId && $otherUserId === $customerId) || ($vendorUserId && $otherUserId === $vendorUserId))) {
                    return true;
                }

                return User::where('id', $otherUserId)->where('role', 'admin')->exists();
            }

            if ($role === 'customer') {
                return $isActiveJob
                    && $customerId !== null
                    && $customerId === (int) $user->id
                    && in_array((int) $user->id, [$userA, $userB], true);
            }

            if ($role === 'vendor') {
                return $isActiveJob
                    && $vendorUserId !== null
                    && $vendorUserId === (int) $user->id
                    && in_array((int) $user->id, [$userA, $userB], true);
            }

            return false;
        }

        return match ($channel) {
            'private-role.vendors' => in_array($role, ['vendor', 'admin'], true),
            'private-role.admins' => $role === 'admin',
            'private-role.riders' => in_array($role, ['delivery_agent', 'delivery', 'admin'], true),
            default => false,
        };
    }

    private function isApprovedActiveAgent(User $user, ?DeliveryAgent $agent): bool
    {
        return $agent !== null
            && $user->is_active !== false
            && $agent->user !== null
            && $agent->user->is_active !== false
            && strtoupper((string) $agent->registration_status) === 'APPROVED'
            && strtoupper((string) $agent->status) !== 'SUSPENDED'
            && (bool) $agent->is_active;
    }

    /**
     * @return array<string, mixed>
     */
    private function pusherConfig(): array
    {
        return (array) config('broadcasting.connections.pusher', []);
    }

    private function client(): Pusher
    {
        if ($this->client !== null) {
            return $this->client;
        }

        $cfg = $this->pusherConfig();
        $opts = (array) ($cfg['options'] ?? []);
        $scheme = strtolower(trim((string) ($opts['scheme'] ?? 'https'))) ?: 'https';

        $pusherOptions = [
            'cluster' => trim((string) ($opts['cluster'] ?? 'ap2')) ?: 'ap2',
            'scheme' => $scheme,
            'port' => (int) ($opts['port'] ?? ($scheme === 'https' ? 443 : 80)),
            'useTLS' => (bool) ($opts['useTLS'] ?? ($scheme === 'https')),
        ];

        // Omit 'host' when empty so Pusher v7.x resolves api-<cluster>.pusher.com cleanly.
        $host = trim((string) ($opts['host'] ?? ''));
        if ($host !== '') {
            $pusherOptions['host'] = $host;
        }

        $httpClient = new Client([
            'timeout' => (float) ($cfg['client_options']['timeout'] ?? 2.5),
            'connect_timeout' => (float) ($cfg['client_options']['connect_timeout'] ?? 1.5),
        ]);

        $this->client = new Pusher(
            (string) ($cfg['key'] ?? ''),
            (string) ($cfg['secret'] ?? ''),
            (string) ($cfg['app_id'] ?? ''),
            $pusherOptions,
            $httpClient
        );

        return $this->client;
    }
}
