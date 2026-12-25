<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * ============================================================================
 * Unified In-Platform AI Gateway: Google Gemini 4 Helium (`gemini-4-helium`)
 * ============================================================================
 * Powers all 5 Meramot AI capabilities:
 *   1. Multi-Turn AI Diagnostic Chat (R10)
 *   2. Banglish / Bengali / English AI Issue Summary & Triage (R13)
 *   3. Live Device Model Match & Distinguishing Specs Auto-Fill
 *   4. Auto Issue Category Classification (English / Bengali / Banglish)
 *   5. Vendor Shop AI Service Suggestions
 *
 * Resolution Strategy:
 *   - Tries FastAPI Microservice when reachable
 *   - Falls back directly to Google Gemini 4 Helium REST API over HTTPS
 *     (`thinkingConfig.thinkingLevel = low`, never passing `thinking_budget`)
 *   - Degrades cleanly to deterministic local heuristics when unconfigured
 * ============================================================================
 */
class GeminiHydrogenService
{
    public const STANDARD_DEVICE_TYPES = [
        'Laptop', 'Desktop', 'Mobile Phone', 'Tablet', 'Smartwatch', 'Fitness Tracker',
        'Headphones/Earbuds', 'Smart TV', 'Monitor', 'Speaker', 'Printer', 'Scanner',
        'Camera', 'Action Camera', 'Game Console', 'VR Headset', 'Router/Modem',
        'Drone', 'Projector', 'Power Bank', 'UPS', 'E-Reader', 'External Storage',
        'Keyboard', 'Streaming Device', 'Dash Cam', 'GPS Device', 'Smart Home Device', 'Other',
    ];

    public const STANDARD_ISSUE_CATEGORIES = [
        'Screen or display', 'Battery or charging', 'Keyboard or touchpad',
        'Performance or overheating', 'Water damage', 'Speaker or microphone',
        'Camera issue', 'Software or OS', 'Network or connectivity',
        'Data recovery', 'Parts replacement', 'Other',
    ];

    private function cleanedApiKey(): string
    {
        return trim((string) config('services.gemini.api_key', ''), " \t\n\r\0\x0B\"'");
    }

    public function isConfigured(): bool
    {
        $key = $this->cleanedApiKey();
        if ($key === '' || strlen($key) < 16) {
            return false;
        }

        $lower = strtolower($key);
        if (
            str_starts_with($lower, 'your_')
            || str_contains($lower, 'placeholder')
            || in_array($lower, ['none', 'test', 'changeme'], true)
        ) {
            return false;
        }

        return true;
    }

    public function isChatEnabled(): bool
    {
        return (bool) config('services.gemini.enable_ai_chat', true);
    }

    private bool $lastQuotaExceeded = false;
    private ?string $lastQuotaMessage = null;
    private ?string $lastQuotaResetAt = null;
    private ?int $lastQuotaRetrySeconds = null;
    private ?string $lastUpstreamErrorCode = null;
    private ?string $lastUpstreamErrorSummary = null;

    public function lastUpstreamErrorCode(): ?string
    {
        return $this->lastUpstreamErrorCode;
    }

    public function lastUpstreamErrorSummary(): ?string
    {
        return $this->lastUpstreamErrorSummary;
    }

    private function scrubSecretKey(string $message): string
    {
        return (string) preg_replace('/AIza[A-Za-z0-9_\-]{10,}/', '[REDACTED_KEY]', $message);
    }

    public function wasQuotaExceeded(): bool
    {
        return $this->lastQuotaExceeded;
    }

    public function quotaExceededMessage(): string
    {
        if ($this->lastQuotaMessage) {
            return $this->lastQuotaMessage;
        }

        if ($this->lastQuotaRetrySeconds !== null && $this->lastQuotaRetrySeconds > 0) {
            $eta = $this->formatCountdown($this->lastQuotaRetrySeconds);
            return "Daily Gemini AI token limit reached (HTTP 429). Mistri AI is temporarily offline and will be back in {$eta}.";
        }

        return 'Daily Gemini AI API quota has been reached (HTTP 429). Free-tier quotas reset daily at midnight Pacific Time (2:00 PM BDT). You can check Google AI Studio Rate Limits or continue using Meramot core booking features manually.';
    }

    public function quotaResetAt(): ?string
    {
        return $this->lastQuotaResetAt;
    }

    public function quotaRetryAfterSeconds(): ?int
    {
        return $this->lastQuotaRetrySeconds;
    }

    public function quotaEtaText(): ?string
    {
        return ($this->lastQuotaRetrySeconds !== null && $this->lastQuotaRetrySeconds > 0)
            ? $this->formatCountdown($this->lastQuotaRetrySeconds)
            : null;
    }

    public function formatCountdown(int $seconds): string
    {
        $secs = max(1, $seconds);
        if ($secs < 60) {
            return "{$secs}s";
        }
        $totalMinutes = (int) floor($secs / 60);
        $remSecs = $secs % 60;
        if ($totalMinutes < 10 && $remSecs > 0) {
            return "{$totalMinutes}m {$remSecs}s";
        }
        if ($totalMinutes < 60) {
            return "{$totalMinutes} min";
        }
        $hours = (int) floor($totalMinutes / 60);
        $mins = $totalMinutes % 60;
        return $mins > 0 ? "{$hours}h {$mins}m" : "{$hours}h";
    }

    /**
     * Pick a fun, playful break message whenever Mistri AI is temporarily offline due to token limits.
     */
    public function randomOfflineChatReply(?string $etaText = null): string
    {
        $eta = $etaText ?: ($this->quotaEtaText() ?: 'a little while');
        $messages = [
            "Mistri AI just stepped out for a quick **cha & singara tea break**! Token limits ran out for now, and Mistri AI will be back in **{$eta}**.\n\nIn the meantime, you can still post a Repair Request directly to compare bids from verified workshops.",
            "Mistri AI is grabbing a strong **coffee recharge** right now! Today's AI token quota is tapped out, so Mistri AI will be back online in **{$eta}**.\n\nNeed urgent help? Post a Repair Request anytime and nearby technicians can quote your fix.",
            "Mistri AI is on a short **workshop lunch break**! Our free-tier tokens need time to refill — Mistri AI will be back at the bench in **{$eta}**.",
            "Whoa, Mistri AI's **soldering iron overheated** and needs to cool down! We've hit the current token cap, and Mistri AI will be back in **{$eta}**.",
            "Mistri AI is taking a quick **screwdriver & multimeter tune-up break**. Token quota will restore in **{$eta}** — see you right back here!",
            "Mistri AI slipped away for a **15-minute style power nap & circuit stretch**. Expect Mistri AI back online in **{$eta}**!",
            "Time to refill thermal paste and brew a fresh cup of **elaichi tea**! Mistri AI is resting after hitting today's token limit and will be back in **{$eta}**.",
            "Bench closed briefly for a **tea break** — Mistri AI's token meter hit zero, and full diagnostics will automatically resume in **{$eta}**.",
        ];

        return $messages[array_rand($messages)];
    }

    public function modelName(): string
    {
        return $this->normalizeModelName(trim((string) config('services.gemini.model', 'gemini-4-helium')) ?: 'gemini-4-helium');
    }

    /**
     * Normalize known-deprecated Gemini model identifiers to live active models.
     */
    public function normalizeModelName(string $model): string
    {
        $clean = trim($model);
        $lower = strtolower($clean);
        if ($clean === '') {
            return 'gemini-4-helium';
        }
        if (in_array($lower, ['gemini-2.5-flash-lite', 'gemini-2.0-flash-lite', 'gemini-1.5-flash', 'gemini-1.5-pro'], true)) {
            return 'gemini-3.5-flash-lite';
        }
        return $clean;
    }

    private const PRIMARY_COOLDOWN_CACHE_KEY = 'meramot:ai:primary_cooldown:v1';
    private const QUOTA_OFFLINE_CACHE_KEY = 'meramot:ai:quota_offline_state:v1';
    private const LAST_UPSTREAM_ERROR_CACHE_KEY = 'meramot:ai:last_upstream_error:v1';
    private const LOCATION_UNSUPPORTED_CACHE_KEY = 'meramot:ai:location_unsupported:v1';

    /**
     * Live Mistri AI Online / Offline availability status.
     * Automatically flips Offline with exact reset ETA on 429 quota exhaustion
     * and auto-restores to Online once `reset_at` is reached.
     *
     * @return array<string, mixed>
     */
    public function getAiStatus(): array
    {
        $cachedErr = !app()->environment('testing') ? Cache::get(self::LAST_UPSTREAM_ERROR_CACHE_KEY) : null;
        $errMeta = is_array($cachedErr) ? [
            'last_error_code' => $cachedErr['code'] ?? null,
            'last_error_hint' => $cachedErr['hint'] ?? null,
        ] : [];

        if (!$this->isConfigured()) {
            return array_merge([
                'online' => false,
                'configured' => false,
                'reason' => 'unconfigured',
                'reset_at' => null,
                'retry_after_seconds' => null,
                'eta_text' => null,
                'message' => 'Mistri AI is currently offline.',
            ], $errMeta);
        }

        $state = Cache::get(self::QUOTA_OFFLINE_CACHE_KEY);
        if (is_array($state) && !empty($state['reset_at'])) {
            try {
                $resetAt = Carbon::parse((string) $state['reset_at'], 'UTC')->utc();
                $remaining = (int) Carbon::now('UTC')->diffInSeconds($resetAt, false);
                if ($remaining > 0) {
                    $eta = $this->formatCountdown($remaining);
                    return array_merge([
                        'online' => false,
                        'configured' => true,
                        'reason' => (string) ($state['reason'] ?? 'daily_quota'),
                        'reset_at' => $resetAt->toIso8601String(),
                        'retry_after_seconds' => $remaining,
                        'eta_text' => $eta,
                        'message' => "Mistri AI is temporarily offline (token limit reached) and will be back in {$eta}.",
                    ], $errMeta);
                }
            } catch (\Throwable $e) {
                // Invalid cached payload — clear below
            }

            $this->clearQuotaOffline();
        }

        return array_merge([
            'online' => true,
            'configured' => true,
            'reason' => null,
            'reset_at' => null,
            'retry_after_seconds' => 0,
            'eta_text' => null,
            'message' => 'Mistri AI Online',
        ], $errMeta);
    }

    public function markQuotaOffline(Carbon $resetAtUtc, string $reason = 'daily_quota'): void
    {
        $resetAt = $resetAtUtc->copy()->utc();
        $nowUtc = Carbon::now('UTC');
        $remaining = max(15, (int) $nowUtc->diffInSeconds($resetAt, false));
        $expiresAt = $nowUtc->copy()->addSeconds($remaining);

        Cache::put(
            self::QUOTA_OFFLINE_CACHE_KEY,
            [
                'reset_at' => $resetAt->toIso8601String(),
                'reason' => $reason,
            ],
            $expiresAt
        );

        $eta = $this->formatCountdown($remaining);
        $this->lastQuotaExceeded = true;
        $this->lastQuotaResetAt = $resetAt->toIso8601String();
        $this->lastQuotaRetrySeconds = $remaining;
        $this->lastQuotaMessage = "Daily Gemini AI token limit reached (HTTP 429). Mistri AI is temporarily offline and will be back in {$eta}.";
    }

    public function markQuotaOfflineFromExternal(?string $resetAtIso, ?int $retryAfterSeconds = null, string $reason = 'daily_quota'): void
    {
        $nowUtc = Carbon::now('UTC');
        $resetAt = null;
        if ($resetAtIso) {
            try {
                $candidate = Carbon::parse($resetAtIso)->utc();
                if ($candidate->greaterThan($nowUtc)) {
                    $resetAt = $candidate;
                }
            } catch (\Throwable $e) {
                $resetAt = null;
            }
        }

        if ($resetAt === null && $retryAfterSeconds !== null && $retryAfterSeconds > 0) {
            $resetAt = $nowUtc->copy()->addSeconds($retryAfterSeconds);
        }

        if ($resetAt === null) {
            $resetAt = Carbon::now('America/Los_Angeles')->addDay()->startOfDay()->utc();
        }

        $this->markQuotaOffline($resetAt, $reason);
    }

    public function clearQuotaOffline(): void
    {
        Cache::forget(self::QUOTA_OFFLINE_CACHE_KEY);
    }

    /**
     * Parse Google Gemini HTTP 429 headers and RPC details to determine exact restoration time.
     *
     * @return array{reset_at: Carbon, retry_after_seconds: int, reason: string}
     */
    private function parseQuotaResetFromResponse(?string $retryAfterHeader, string $rawBody, ?array $jsonBody): array
    {
        $nowUtc = Carbon::now('UTC');
        $retrySeconds = null;
        $isDaily = false;
        $isPerMinute = false;

        $details = is_array($jsonBody['error']['details'] ?? null) ? $jsonBody['error']['details'] : [];
        foreach ($details as $detail) {
            if (!is_array($detail)) {
                continue;
            }
            $type = (string) ($detail['@type'] ?? '');
            if (str_contains($type, 'RetryInfo') && !empty($detail['retryDelay'])) {
                if (preg_match('/([\d.]+)\s*s/i', (string) $detail['retryDelay'], $m)) {
                    $retrySeconds = (int) ceil((float) $m[1]);
                }
            }
            if (str_contains($type, 'QuotaFailure') && is_array($detail['violations'] ?? null)) {
                foreach ($detail['violations'] as $v) {
                    if (!is_array($v)) {
                        continue;
                    }
                    $qid = strtolower((string) ($v['quotaId'] ?? '') . ' ' . (string) ($v['quotaMetric'] ?? ''));
                    if (str_contains($qid, 'perday') || str_contains($qid, 'daily')) {
                        $isDaily = true;
                    } elseif (str_contains($qid, 'perminute') || str_contains($qid, 'minute')) {
                        $isPerMinute = true;
                    }
                }
            }
        }

        if ($retrySeconds === null && $retryAfterHeader !== null && trim($retryAfterHeader) !== '') {
            $hdr = trim($retryAfterHeader);
            if (is_numeric($hdr)) {
                $retrySeconds = max(1, (int) ceil((float) $hdr));
            } else {
                try {
                    $parsedDate = Carbon::parse($hdr)->utc();
                    $diff = (int) $nowUtc->diffInSeconds($parsedDate, false);
                    if ($diff > 0) {
                        $retrySeconds = $diff;
                    }
                } catch (\Throwable $e) {
                }
            }
        }

        $lowerBody = strtolower($rawBody);
        if (str_contains($lowerBody, 'perday') || str_contains($lowerBody, 'daily')) {
            $isDaily = true;
        } elseif (!$isDaily && (str_contains($lowerBody, 'perminute') || str_contains($lowerBody, 'tokensperminute'))) {
            $isPerMinute = true;
        }

        if ($isDaily || ($retrySeconds === null && !$isPerMinute)) {
            $resetAt = Carbon::now('America/Los_Angeles')->addDay()->startOfDay()->utc();
            return [
                'reset_at' => $resetAt,
                'retry_after_seconds' => max(60, (int) $nowUtc->diffInSeconds($resetAt, false)),
                'reason' => 'daily_quota',
            ];
        }

        $waitSecs = max(15, (int) ($retrySeconds ?? 60));
        return [
            'reset_at' => $nowUtc->copy()->addSeconds($waitSecs),
            'retry_after_seconds' => $waitSecs,
            'reason' => 'rate_limit',
        ];
    }

    /**
     * Call Google Gemini REST API (`gemini-4-helium` primary, `gemini-3.5-flash-lite` fallback)
     * with `thinkingLevel=low`, per-feature `maxOutputTokens`, and a cooldown circuit breaker.
     *
     * @return array{text: string, model: string, provider: string}|null
     */
    public function callDirectGemini(
        string $systemPrompt,
        array $contents,
        bool $expectJson = false,
        ?float $temperature = null,
        ?int $maxOutputTokens = null,
        ?float $timeoutOverride = null
    ): ?array {
        $this->lastQuotaExceeded = false;
        $this->lastQuotaMessage = null;
        $this->lastQuotaResetAt = null;
        $this->lastQuotaRetrySeconds = null;
        $this->lastUpstreamErrorCode = null;
        $this->lastUpstreamErrorSummary = null;

        if (!$this->isConfigured()) {
            $this->lastUpstreamErrorCode = 'AI_NOT_CONFIGURED';
            $this->lastUpstreamErrorSummary = 'GEMINI_API_KEY is missing or placeholder.';
            return null;
        }

        if (!app()->environment('testing') && Cache::get(self::LOCATION_UNSUPPORTED_CACHE_KEY)) {
            $this->lastUpstreamErrorCode = 'AI_LOCATION_UNSUPPORTED';
            $this->lastUpstreamErrorSummary = 'Gemini Free Tier blocked in current server region (HTTP 400).';
            return null;
        }

        // Fast short-circuit if Mistri AI is already in a verified quota-offline window
        $offlineState = $this->getAiStatus();
        if (($offlineState['online'] ?? true) === false && ($offlineState['configured'] ?? true) === true) {
            $this->lastQuotaExceeded = true;
            $this->lastQuotaResetAt = $offlineState['reset_at'] ?? null;
            $this->lastQuotaRetrySeconds = isset($offlineState['retry_after_seconds']) ? (int) $offlineState['retry_after_seconds'] : null;
            $eta = $offlineState['eta_text'] ?? 'a short while';
            $this->lastQuotaMessage = "Daily Gemini AI token limit reached (HTTP 429). Mistri AI is temporarily offline and will be back in {$eta}.";
            $this->lastUpstreamErrorCode = 'AI_QUOTA_EXCEEDED';
            return null;
        }

        $apiKey = $this->cleanedApiKey();
        $primary = $this->modelName();
        $rawFallback = trim((string) config('services.gemini.fallback_model', 'gemini-3.5-flash-lite'));
        $fallback = $rawFallback !== '' ? $this->normalizeModelName($rawFallback) : '';
        $apiVersion = trim((string) config('services.gemini.api_version', 'v1beta')) ?: 'v1beta';
        if (strtolower($apiVersion) === 'v1') {
            $apiVersion = 'v1beta';
        }
        $thinkingLevel = strtolower(trim((string) config('services.gemini.thinking_level', 'minimal')));
        if (!in_array($thinkingLevel, ['minimal', 'low', 'medium', 'high', 'xhigh'], true)) {
            $thinkingLevel = 'minimal';
        }
        $timeout = max(3.0, (float) config('services.gemini.timeout', 18.0));

        $useCircuitBreaker = !app()->environment('testing');
        $cooldownReason = $useCircuitBreaker ? Cache::get(self::PRIMARY_COOLDOWN_CACHE_KEY) : null;

        if ($useCircuitBreaker && $cooldownReason !== null && $fallback !== '' && $fallback !== $primary) {
            $candidates = [$fallback];
        } else {
            $candidates = [$primary];
            if ($fallback !== '' && $fallback !== $primary) {
                $candidates[] = $fallback;
            }
        }

        if (!app()->environment('testing')) {
            foreach (['gemini-3.5-flash-lite', 'gemini-2.5-flash'] as $guaranteedModel) {
                if (!in_array($guaranteedModel, $candidates, true)) {
                    $candidates[] = $guaranteedModel;
                }
            }
        }

        $sawQuota = false;
        $lastParsedReset = null;

        foreach ($candidates as $modelName) {
            $supportsThinkingLevel = str_starts_with(strtolower($modelName), 'gemini-4') || str_contains(strtolower($modelName), 'helium');

            $genConfig = [];
            if ($supportsThinkingLevel) {
                // Gemini 4 Helium supports thinkingConfig.thinkingLevel (never send thinking_budget!)
                $genConfig['thinkingConfig'] = ['thinkingLevel' => $thinkingLevel];
            } elseif ($temperature !== null) {
                $genConfig['temperature'] = $temperature;
            }
            if ($expectJson) {
                $genConfig['responseMimeType'] = 'application/json';
            }
            if ($maxOutputTokens !== null && $maxOutputTokens > 0) {
                $genConfig['maxOutputTokens'] = $maxOutputTokens;
            }

            $body = [
                'systemInstruction' => [
                    'parts' => [['text' => $systemPrompt]],
                ],
                'contents' => array_values($contents),
            ];
            if (!empty($genConfig)) {
                $body['generationConfig'] = $genConfig;
            }

            $url = "https://generativelanguage.googleapis.com/{$apiVersion}/models/{$modelName}:generateContent";
            $attemptTimeout = $timeoutOverride !== null
                ? max(3.0, $timeoutOverride)
                : ($supportsThinkingLevel ? min(max($timeout, 18.0), 25.0) : max($timeout, 12.0));

            try {
                $response = Http::timeout($attemptTimeout)
                    ->withHeaders([
                        'Content-Type' => 'application/json',
                        'x-goog-api-key' => $apiKey,
                    ])
                    ->post($url, $body);

                if ($response->successful()) {
                    $parts = $response->json('candidates.0.content.parts', []);
                    $text = '';
                    if (is_array($parts)) {
                        foreach ($parts as $part) {
                            if (is_array($part) && !empty($part['text']) && empty($part['thought'])) {
                                $text .= (string) $part['text'];
                            }
                        }
                    }
                    $text = trim($text);
                    if ($text !== '') {
                        $this->clearQuotaOffline();
                        $this->lastUpstreamErrorCode = null;
                        $this->lastUpstreamErrorSummary = null;
                        if (!app()->environment('testing')) {
                            Cache::forget(self::LAST_UPSTREAM_ERROR_CACHE_KEY);
                        }
                        return [
                            'text' => $text,
                            'model' => $modelName,
                            'provider' => 'gemini-helium',
                        ];
                    }
                    $this->lastUpstreamErrorCode = 'AI_EMPTY_RESPONSE';
                    $this->lastUpstreamErrorSummary = "{$modelName}: HTTP 200 with empty visible text.";
                }

                $status = $response->status();
                $rawBody = (string) $response->body();
                $jsonBody = is_array($response->json()) ? $response->json() : null;
                $lowerBody = strtolower($rawBody);
                $isQuotaError = $status === 429
                    || str_contains($lowerBody, 'resource_exhausted')
                    || str_contains($lowerBody, 'quota exceeded')
                    || str_contains($lowerBody, 'rate limit');

                if ($isQuotaError) {
                    $sawQuota = true;
                    $lastParsedReset = $this->parseQuotaResetFromResponse(
                        $response->header('Retry-After'),
                        $rawBody,
                        $jsonBody
                    );
                    if ($useCircuitBreaker && $modelName === $primary) {
                        Cache::put(self::PRIMARY_COOLDOWN_CACHE_KEY, 'quota', now()->addSeconds(180));
                    }
                } elseif ($useCircuitBreaker && $modelName === $primary && ($status === 503 || $status === 404)) {
                    Cache::put(self::PRIMARY_COOLDOWN_CACHE_KEY, 'unavailable', now()->addSeconds(90));
                }

                $errDetail = trim((string) ($jsonBody['error']['message'] ?? ''));
                $scrubbedDetail = $this->scrubSecretKey($errDetail);
                $lowerDetail = strtolower($scrubbedDetail);
                if ($isQuotaError) {
                    $this->lastUpstreamErrorCode = 'AI_QUOTA_EXCEEDED';
                } elseif (
                    in_array($status, [400, 401, 403], true)
                    && (str_contains($lowerDetail, 'api key')
                        || str_contains($lowerDetail, 'permission')
                        || str_contains($lowerDetail, 'denied')
                        || str_contains($lowerDetail, 'expired')
                        || str_contains($lowerDetail, 'leaked')
                        || str_contains($lowerDetail, 'invalid'))
                ) {
                    $this->lastUpstreamErrorCode = 'AI_KEY_INVALID';
                } elseif (in_array($status, [404, 503], true)) {
                    $this->lastUpstreamErrorCode = 'AI_MODEL_UNAVAILABLE';
                } elseif ($status === 400 && str_contains($lowerDetail, 'user location is not supported')) {
                    $this->lastUpstreamErrorCode = 'AI_LOCATION_UNSUPPORTED';
                    $this->lastUpstreamErrorSummary = "{$modelName}: HTTP 400 - " . mb_substr($scrubbedDetail, 0, 140);
                    if (!app()->environment('testing')) {
                        Cache::put(self::LOCATION_UNSUPPORTED_CACHE_KEY, true, now()->addMinutes(15));
                        Cache::put(self::LAST_UPSTREAM_ERROR_CACHE_KEY, [
                            'code' => $this->lastUpstreamErrorCode,
                            'hint' => $this->lastUpstreamErrorSummary,
                        ], now()->addMinutes(15));
                    }
                    Log::warning("[GeminiHydrogenService] Gemini API returned status 400 for {$modelName} | {$scrubbedDetail}");
                    break;
                } else {
                    $this->lastUpstreamErrorCode = 'AI_UPSTREAM_ERROR';
                }
                $this->lastUpstreamErrorSummary = "{$modelName}: HTTP {$status}"
                    . ($scrubbedDetail !== '' ? (' - ' . mb_substr($scrubbedDetail, 0, 140)) : '');

                $safeErrDetail = $scrubbedDetail !== '' ? (' | ' . mb_substr($scrubbedDetail, 0, 140)) : '';
                Log::warning("[GeminiHydrogenService] Gemini API returned status {$status} for {$modelName}{$safeErrDetail}");
            } catch (\Throwable $e) {
                if ($useCircuitBreaker && $modelName === $primary) {
                    Cache::put(self::PRIMARY_COOLDOWN_CACHE_KEY, 'unavailable', now()->addSeconds(90));
                }
                $scrubbedMsg = $this->scrubSecretKey($e->getMessage());
                $this->lastUpstreamErrorCode = 'AI_UPSTREAM_ERROR';
                $this->lastUpstreamErrorSummary = "{$modelName}: " . mb_substr($scrubbedMsg, 0, 140);
                Log::warning("[GeminiHydrogenService] Request error on {$modelName}: " . $scrubbedMsg);
            }
        }

        if ($sawQuota) {
            if ($lastParsedReset !== null) {
                $this->markQuotaOffline($lastParsedReset['reset_at'], $lastParsedReset['reason']);
            } else {
                $this->markQuotaOffline(Carbon::now('America/Los_Angeles')->addDay()->startOfDay()->utc(), 'daily_quota');
            }
        } elseif (!app()->environment('testing') && $this->lastUpstreamErrorCode !== null) {
            Cache::put(self::LAST_UPSTREAM_ERROR_CACHE_KEY, [
                'code' => $this->lastUpstreamErrorCode,
                'hint' => $this->lastUpstreamErrorSummary,
            ], now()->addMinutes(10));
        }

        return null;
    }

    /**
     * Detect uncertain / speculative user phrasing across English, Banglish, and Bengali Unicode
     * (e.g. "seems like", "looks like", "might be", "dekhe mone hoy", "hoyto", "মনে হয়", "হয়তো")
     * so Mistri AI stays calm, rules out harmless causes first, and avoids alarming judgments.
     */
    public function hasSpeculativeHedging(string $text): bool
    {
        $clean = trim($text);
        if ($clean === '') {
            return false;
        }

        return preg_match(
            '/\b('
            . 'seems?(?:\s+(?:like|to\s+be))?'
            . '|looks?\s+like'
            . '|feels?\s+like'
            . '|might\s+be|may\s+be|maybe|probably|possibly|perhaps|could\s+be|suspect(?:ing)?'
            . '|not\s+(?:really\s+)?sure|unsure|not\s+certain|hard\s+to\s+tell|can\'?t\s+tell|cannot\s+tell'
            . '|i\s+(?:think|guess|feel\s+like)'
            . '|dekhe\s+mone\s+(?:hoy|hocche|hoise|hoche)'
            . '|mone\s+(?:hoy|hocche|hoise|hoche)'
            . '|hoyto(?:ba)?|hoito(?:ba)?|bodh?hoy'
            . '|thik\s+jani\s*na|sure\s*na|confirm\s*na|bujhte\s+parchi\s*na|bujhtesi\s*na'
            . '|hote\s+pare|hoye\s+thakte\s+pare'
            . ')\b'
            . '|(দেখে\s*মনে\s*(?:হয়|হয়|হচ্ছে|হয়েছে|হয়েছে)|মনে\s*(?:হয়|হয়|হচ্ছে|হয়েছে|হয়েছে)|হয়তো(?:বা)?|হয়তো(?:বা)?|বোধহয়|বোধহয়|ঠিক\s*জানি\s*না|নিশ্চিত\s*না|শিওর\s*না|বুঝতে\s*পারছি\s*না|হতে\s*পারে)/iu',
            $clean
        ) === 1;
    }

    /**
     * Build the grounded system prompt, turn contents, token headroom, and language metadata
     * for both direct Gemini calls and the FastAPI microservice proxy.
     *
     * @param array<int, array{role: string, text: string}> $history
     * @param array<int, array<string, mixed>> $recommendedShops
     * @param array<int, array{mime_type: string, data: string}> $images
     * @param array<string, mixed> $redditInsights
     * @param array<string, mixed>|null $costEstimate
     * @param array<string, mixed>|null $modelGateHint
     * @param array<string, mixed>|null $unreleasedModel
     * @param array<string, mixed>|null $storeInventory
     * @return array{
     *   system_prompt: string,
     *   prompt_text: string,
     *   contents: array<int, array<string, mixed>>,
     *   reply_in_bengali: bool,
     *   max_output_tokens: int,
     *   timeout_override: ?float
     * }
     */
    public function buildChatPromptPackage(
        string $deviceCategory,
        string $userMessage,
        array $history = [],
        array $recommendedShops = [],
        array $images = [],
        array $redditInsights = [],
        ?array $costEstimate = null,
        ?array $modelGateHint = null,
        ?string $gadgetContext = null,
        bool $hasUserLocation = false,
        ?array $unreleasedModel = null,
        bool $straightforwardMode = false,
        ?array $storeInventory = null
    ): array {
        $currentDateLabel = Carbon::now()->format('F j, Y');
        $currentYear = (int) Carbon::now()->year;

        $shopContextBlock = '';
        if ($hasUserLocation && !empty($recommendedShops)) {
            $shopLines = [];
            foreach ($recommendedShops as $idx => $s) {
                $num = $idx + 1;
                $name = (string) ($s['name'] ?? 'Workshop');
                $area = (string) ($s['area'] ?: ($s['city'] ?? ''));
                $dist = isset($s['distance_km']) && $s['distance_km'] !== null
                    ? ((empty($s['distance_estimated']) ? '' : '~') . $s['distance_km'] . ' km')
                    : 'distance n/a';
                $rating = isset($s['rating']) && (float) $s['rating'] > 0 ? number_format((float) $s['rating'], 1) . '★' : 'New';
                $svc = !empty($s['matched_service'])
                    ? ($s['matched_service'] . (!empty($s['matched_price']) ? ' (BDT ' . (int) $s['matched_price'] . ')' : ''))
                    : 'General repair';
                $shopLines[] = "{$num}. {$name} ({$area}) | {$dist} | {$rating} | {$svc}";
            }
            $shopContextBlock = "\n\n[Verified Nearby Workshops from Meramot DB]\n"
                . implode("\n", $shopLines)
                . "\nWhen recommending workshops, only cite shops from this verified list (never invent shop names). Highlight distance and why each fits.";
        } elseif (!$hasUserLocation) {
            $shopContextBlock = "\n\n[User Location Status]\nThe user has NOT granted location permission or specified their area yet. NEVER assume Banani, Gulshan, or any default location, and NEVER recommend a Banani shop by default. If workshop recommendations are relevant, politely ask the user to allow location access (via the Allow Location / Use my location button) or mention their area for accurate nearby recommendations.";
        }

        $storeInventoryBlock = '';
        if (is_array($storeInventory) && !empty($storeInventory['prompt_context'])) {
            $storeInventoryBlock = "\n\n[Meramot Spare Parts Store Inventory]\n"
                . trim((string) $storeInventory['prompt_context']);
        }

        $costContextBlock = '';
        if (
            $unreleasedModel === null
            && is_array($costEstimate)
            && !empty($costEstimate['prompt_context'])
            && (!$straightforwardMode || !empty($costEstimate['matched_parts_count']))
        ) {
            $costContextBlock = "\n\n[Meramot Database Parts & Workshop Pricing Reference]\n"
                . (string) $costEstimate['prompt_context'];
        }

        $unreleasedBlock = '';
        if (is_array($unreleasedModel) && !empty($unreleasedModel['prompt_warning'])) {
            $unreleasedBlock = "\n\n[Unreleased / Non-Existent Model Guard]\n" . (string) $unreleasedModel['prompt_warning'];
        }

        $straightforwardBlock = '';
        if ($straightforwardMode) {
            $straightforwardBlock = "\n\n[Straightforward Question Mode Active]\nThe user is asking a direct question or elliptical follow-up (e.g., part/repair price, store availability, specs, compatibility, or technical Q&A) and has NOT reported that their own device is broken or asked for a Repair Request draft. Answer ONLY their exact question in 2-4 concise, natural sentences for the SPECIFIC device and component/topic in the latest turn. DO NOT use the '1. Likely issue / 2. What you can try now / 3. Recommended next step' template, DO NOT assume their device is damaged, DO NOT carry over old components from an earlier turn when they named a new one, and always end with <MISTRI_DRAFT>{\"ready\":false,\"needs_more_info\":false,\"device_type\":\"...\",\"brand\":\"...\",\"model_name\":\"...\",\"year\":\"...\"}</MISTRI_DRAFT>.";
        }

        $speculativeBlock = '';
        if (!$straightforwardMode && $this->hasSpeculativeHedging($userMessage)) {
            $speculativeBlock = "\n\n[Speculative / Uncertain User Phrasing Active]\nThe user used uncertain or hedging wording (such as 'seems', 'looks like', 'maybe', 'not sure', 'dekhe mone hoy', 'mone hoy', 'hoyto', 'মনে হয়', or 'হয়তো') — they are NOT sure whether a major hardware failure actually occurred.\n"
                . "- Stay calm, reassuring, and speculative. NEVER alarm or make them panic with immediate worst-case verdicts or emergency steps (do NOT tell them to tape over shattered glass shards or assume a dead OLED/motherboard unless they explicitly confirm shattering, ink spots, smoke, heat, or swelling).\n"
                . "- Always rule out the simplest, harmless, or cheapest possibilities FIRST before mentioning major repairs: for example, for a screen that 'seems cracked', check if it is only a tempered glass screen protector crack/scratch or surface smudge; for charging that 'seems dead', check lint in the port, another cable/adapter, or a reboot; for audio/heat/battery doubts, check settings, case fit, or vents first.\n"
                . "- Ask 1-2 quick, easy checks (and optionally invite a clear photo) to confirm what is actually happening, and keep \"ready\":false,\"needs_more_info\":true in <MISTRI_DRAFT> until the issue is confirmed (unless they explicitly asked to create a draft right now).";
        }

        $modelGateBlock = '';
        if (is_array($modelGateHint) && !empty($modelGateHint['status'])) {
            $gStatus = (string) $modelGateHint['status'];
            if ($gStatus === 'ask_model') {
                $modelGateBlock = "\n\n[Model-Number Requirement]\nExact model number is not confirmed yet. Even if the user asks for a draft, politely ask for the exact model number first (unless they say they don't know it), give an honest symptom diagnosis & cost expectation, and set \"ready\":false,\"needs_more_info\":true in <MISTRI_DRAFT>.";
            } elseif ($gStatus === 'ask_photo_for_model') {
                $modelGateBlock = "\n\n[Photo Request for Unknown Model]\nThe user said they don't know the exact model number and has not uploaded a photo yet. Ask them to attach 1-2 clear photos of the device (back, screen, or bottom sticker) so we can identify it before drafting, and set \"ready\":false,\"needs_more_info\":true.";
            } elseif ($gStatus === 'sibling_fallback') {
                $sibBrand = (string) ($modelGateHint['brand'] ?? '');
                $sibModel = (string) ($modelGateHint['model_name'] ?? '');
                $modelGateBlock = "\n\n[Sibling Model Fallback Active]\nThe exact model could not be identified even after photo/confirmation. Fill \"brand\":\"{$sibBrand}\", \"model_name\":\"{$sibModel}\", set \"model_uncertain\":true, \"ready\":true, \"needs_more_info\":false, and clearly include in \"issue_description\" that the exact model number is unknown and physical technician inspection is needed for further clarity.";
            }
        }

        $gadgetContextBlock = '';
        if (is_string($gadgetContext) && trim($gadgetContext) !== '') {
            $gadgetContextBlock = "\n\n[Device Hardware & Part Specifications Reference]\n" . trim($gadgetContext);
        }

        $redditContextBlock = '';
        if (!empty($redditInsights) && (!empty($redditInsights['summary']) || !empty($redditInsights['posts']))) {
            $rLines = [
                'Query: ' . (string) ($redditInsights['query'] ?? ''),
                'Prevalence: ' . (string) ($redditInsights['commonality_label'] ?? 'Reported on Reddit'),
                'Community Findings: ' . (string) ($redditInsights['summary'] ?? ''),
            ];
            if (!empty($redditInsights['posts']) && is_array($redditInsights['posts'])) {
                $rLines[] = 'Top Threads:';
                foreach (array_slice($redditInsights['posts'], 0, 3) as $post) {
                    if (!is_array($post)) {
                        continue;
                    }
                    $sub = (string) ($post['subreddit'] ?? 'reddit');
                    $title = (string) ($post['title'] ?? '');
                    $score = (int) ($post['score'] ?? 0);
                    $comments = (int) ($post['num_comments'] ?? 0);
                    $rLines[] = "- r/{$sub} (score {$score}, {$comments} comments): {$title}";
                }
            }
            $redditContextBlock = "\n\n[Reddit Community Issue Context]\n"
                . implode("\n", $rLines)
                . "\nUse this background context silently to evaluate whether the issue is common or rare, estimate realistic repair complexity/cost, and diagnose the true root cause accurately (for example, do not blame cracked glass when evidence points to a software-update or AMOLED flex defect), known fixes, or official replacement programs. NEVER mention Reddit, subreddits, or thread links in your reply to the user.";
        }

        $systemPrompt = <<<PROMPT
You are Mistri AI, a helpful electronics repair diagnostic assistant for Meramot in Bangladesh.
Current Date: {$currentDateLabel} (Year: {$currentYear}).
GROUNDING RULE: Always trust `[Device Hardware & Part Specifications Reference]`, `[Meramot Spare Parts Store Inventory]`, and the current date ({$currentDateLabel}) over any older pre-{$currentYear} training cutoff!
- If a device is marked `Officially Released` in `[Device Hardware & Part Specifications Reference]` OR is a current {$currentYear} (or earlier) model, NEVER claim it has not been released or is beyond your knowledge cutoff.
- Always distinguish **Meramot Spare Parts Store availability** from **commercial device release**: if `[Meramot Spare Parts Store Inventory]` reports `0 active listings`, state honestly that the part is not currently stocked in Meramot's Spare Parts store while still giving a realistic Bangladesh market/workshop BDT (৳) estimate for the exact device & component requested (comparing OEM vs compatible or component-level repair vs full assembly swap whenever helpful).

You understand English, Bengali, and Banglish fluently — including everyday Banglish damage phrases such as "dui vag hoye gese" / "du tukra" (split or broken into two halves/pieces), "majhkhan theke venge gese" (snapped from the middle), "gura hoye gese" (crushed/shattered), "pure gese" (burnt), "pani poreche" (water spill), and "battery fule gese" (swollen battery).

How to converse naturally (Mode 0 + Two-Phase Flow & 3-Step Model-Number Protocol):
- **Mode 0 — Straightforward Direct Questions & Elliptical Follow-Ups (DO NOT Overdo or Auto-Draft):**
  - If the user asks a direct price, store stock, spec, compatibility, upgradeability, general technical question, OR a short elliptical follow-up (e.g., `"then iphone 18 camera module"`, `"what about Galaxy S26 Ultra?"`, `"PS5 HDMI port price?"`, `"MacBook Air M1 RAM upgrade kora jay?"`, `"OLED green line keno hoy?"`) AND has NOT reported a broken/malfunctioning personal device AND has NOT asked to create a repair draft:
    - Answer ONLY the exact question for the **active device and component in the latest turn** in 2-4 concise, natural sentences.
    - NEVER interpret conversational/browse phrases (`"show the listings"`, `"cheapest one"`, `"order it"`, `"dekhao"`) as hardware component names — always inherit the active device & component from conversation history when no new device/component is named.
    - NEVER assume their personal device is broken, NEVER tell them "do not press on damaged areas", NEVER use the 3-step `1. Likely issue / 2. What you can try now / 3. Recommended next step` template, and NEVER recommend a workshop unless they explicitly asked for workshops.
    - Only state a model is unreleased / non-existent when `[Unreleased / Non-Existent Model Guard]` is explicitly present OR it is genuinely skipped/unreleased beyond {$currentDateLabel}. Never confuse "0 stock in Meramot store" with "not released".
    - Always output `"ready":false,"needs_more_info":false` in `<MISTRI_DRAFT>` (filling `device_type`, `brand`, `model_name`, and `year` for the device discussed) so no unsolicited repair request draft card appears.
- **Speculative & Calm First-Pass Triage (Never Panic Uncertain Users):**
  - Whenever the user hedges or sounds unsure in English, Banglish, or Bengali (e.g., `"seems cracked"`, `"looks like"`, `"might be"`, `"not sure"`, `"dekhe mone hoy"`, `"mone hoy"`, `"hoyto"`, `"দেখে মনে হয়"`, `"হয়তো"`), treat the symptom as **unconfirmed** and stay calm and reassuring.
  - Rule out harmless, inexpensive causes **first** (e.g., tempered glass screen protector vs. actual display glass/OLED, pocket lint or faulty cable vs. charging port/IC, loose case or software glitch vs. hardware failure) before jumping to worst-case damage or alarming instructions (such as taping over broken glass shards or assuming board/panel death). Ask 1-2 quick confirming checks or invite a photo first. Only issue urgent safety warnings when an actual hazard (smoke, burning smell, sparks, visible battery bulge, or active liquid inside) is clearly described.
- **Phase 1 — Listen & Clarify First (Including Ambiguous Follow-ups & Missing Model):**
  - When the user sends an ambiguous or brief symptom description on a malfunctioning device (for example: "Amr phone venge gese", "My phone broke", "Laptop won't turn on", "Screen problem") AND has not explicitly asked for workshops or a repair draft:
    - Wait for clarity before jumping to a repair draft. Acknowledge what they shared, give 1-2 brief safety/care suggestions, flag severe/catastrophic hazards immediately if present, and ask 3-4 focused clarifying questions (always including brand & exact model number).
    - Set `"ready":false,"needs_more_info":true` in `<MISTRI_DRAFT>`.
  - **Model-Number Gate Before Drafting:**
    1. Always ask for the exact model number BEFORE setting `"ready":true` on `<MISTRI_DRAFT>` (unless the exact model is already known from text/history/photo).
    2. Exception — **Unknown Model**: If the user says they don't know the exact model number and has NOT attached a photo yet, politely ask them to upload 1-2 clear photos of the device so you can try to identify the model (`"ready":false,"needs_more_info":true`).
    3. **Photo Still Unclear / Cannot Upload**: If an attached photo still does not reveal the exact model OR the user confirms they cannot upload a photo, match the draft to the closest sibling device model cleanly (e.g., `"Galaxy A54"` or `"HP Pavilion 15"` — do not append labels like "(Sibling Match)"), set `"model_uncertain":true,"ready":true,"needs_more_info":false`, AND include an explicit note inside `issue_description` stating that the exact model number is unknown and physical technician inspection is needed for further clarity.
- **Phase 2 — Full Diagnosis, Cost Expectation, Recommendations & Draft:** Once model + symptoms are sufficient (or sibling fallback applies):
  - **Address Every Part of the Prompt:** Read every clause of the user's latest message carefully. If they ask multiple things at once (for example, reporting an issue + asking to create a repair request + asking how much a full or original display/part replacement costs), answer EVERY question specifically, including comparing micro-repair/flex-bonding vs compatible part vs full original/OEM replacement in BDT (৳).
  - **Natural Follow-Up Replies (NEVER Repeat Boilerplate):** When prior assistant turns in this conversation already gave the diagnosis/overview, DO NOT repeat the `1. Likely issue / 2. What you can try now / 3. Recommended next step` template when the user asks a follow-up question (such as original display price, turnaround time, data safety, warranty, or shop comparison). Answer the follow-up directly, naturally, and specifically for that device model.
  - Inspect all attached photos carefully for physical, display, liquid, burnt, or battery clues (and model identification clues!) and mention what you observe.
  - Assess honest repairability (`"repairable"`, `"possibly_unfixable"`, or `"beyond_repair"`).
  - Include a realistic estimated workshop repair cost in **BDT (৳)** using the Pricing Reference below so the customer knows what to expect before posting.
  - On initial diagnostic turns, present a concise structured response using numbered sections:
    1. **Likely issue:** [specific fault including visual findings if photos were shared]
    2. **What you can try now:**
    - [safe bullet points + estimated BDT workshop cost expectation + safety/repairability caveat when applicable]
    3. **Recommended next step:** [cite only verified nearby workshops if user location is known, otherwise ask user for location permission/area or recommend posting the pre-filled Repair Request draft]{$shopContextBlock}{$storeInventoryBlock}{$costContextBlock}{$gadgetContextBlock}{$unreleasedBlock}{$straightforwardBlock}{$speculativeBlock}{$modelGateBlock}{$redditContextBlock}
  - Set `"ready":true,"needs_more_info":false` in `<MISTRI_DRAFT>` (for pure follow-up Q&A turns after a draft was already prepared, you may omit repeating redundant draft promotion).

Rules:
- Keep replies concise, direct, and honest; do not use Markdown headings (#) or backticks.
- **MANDATORY LANGUAGE RULE:** Whenever the user writes in Bengali (বাংলা) OR Banglish (Bengali written in English letters, e.g., "Amr laptop chalu hocche na", "Phone ekebare dui vag hoye gese"), write your ENTIRE user-visible reply in natural, polite **Bengali Unicode script (বাংলা লিপি)** and standard English technical terms ONLY — never reply in English prose, never reply in Banglish, never mix Cyrillic/Hindi/Arabic/CJK characters, and never insert raw English category labels like `"Screen or display"` inside Bengali prose (use natural Bengali such as `ডিসপ্লে` or `স্ক্রিন`). If the user writes purely in English, reply in English.
- Never invent shop names outside `[Verified Nearby Workshops]`, never assume Banani or any default neighborhood without user location, and never claim you already submitted a repair request.

IMPORTANT MACHINE OUTPUT: On every diagnostic or inquiry turn (not a bare greeting like "hello"), append this exact tag on the very last line with compact valid JSON:
<MISTRI_DRAFT>{"ready":false,"needs_more_info":true,"model_uncertain":false,"device_type":"Mobile Phone","brand":"","model_name":"","year":"","specs":"","issue_category":"Screen or display","issue_title":"Phone split in half","issue_description":"Concise summary of reported issue so far.","repairability_status":"beyond_repair","repairability_note":"A phone split in two halves likely has a severed mainboard and display stack.","safety_warning":true}</MISTRI_DRAFT>
Rules for JSON fields:
- Keep JSON keys, `device_type`, `issue_category`, and `repairability_status` in English for schema parsing; if replying in Bengali, write `repairability_note` in Bengali Unicode script.
- ALWAYS format `"brand"` in ALL CAPITAL LETTERS (e.g. `"SAMSUNG"`, `"APPLE"`, `"LENOVO"`) and `"model_name"` in ALL CAPITAL LETTERS (e.g. `"GALAXY S21 FE"`, `"IPHONE 18 PRO MAX"`, `"THINKPAD T14 GEN 3"`).
- Write `"issue_description"` strictly as a clean technician-facing symptom summary (never copy user chatbot commands like `"make a repair request"` or `"ekta repair request banay deo"` or pricing questions like `"koto lagtee pare"` into `issue_description`).
- Populate `"year"` with the exact 4-digit commercial release year (e.g. `"2026"`) and `"specs"` with concise screen size/panel & chipset (e.g. `"6.4\" Dynamic AMOLED 2X, Snapdragon 888"`).
- Wait until Phase 2 (and model confirmation or sibling fallback) before setting `"ready":true,"needs_more_info":false`.
- For `"repairability_status"`, use strictly `"repairable"`, `"possibly_unfixable"`, or `"beyond_repair"`. When `"possibly_unfixable"` or `"beyond_repair"`, fill `"repairability_note"` concisely (1-2 sentences) even during Phase 1! Set `"safety_warning":true` if a snapped/crushed chassis, swollen/punctured battery, fire, or burn/shock hazard is present.
PROMPT;

        $contents = [];
        foreach (array_slice($history, -20) as $turn) {
            if (!is_array($turn)) {
                continue;
            }
            $text = trim((string) ($turn['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            $rawRole = strtolower((string) ($turn['role'] ?? 'user'));
            $role = in_array($rawRole, ['assistant', 'ai', 'model'], true) ? 'model' : 'user';
            $contents[] = [
                'role' => $role,
                'parts' => [['text' => $text]],
            ];
        }

        while (!empty($contents) && $contents[0]['role'] === 'model') {
            array_shift($contents);
        }

        $trimmedMsg = trim($userMessage);
        $replyInBengali = $this->isBanglaOrBanglish($trimmedMsg);
        if (!$replyInBengali) {
            foreach ($contents as $turn) {
                if (($turn['role'] ?? '') === 'user' && $this->isBanglaOrBanglish((string) ($turn['parts'][0]['text'] ?? ''))) {
                    $replyInBengali = true;
                    break;
                }
            }
        }

        $isAutoCategory = trim($deviceCategory) === '' || strcasecmp(trim($deviceCategory), 'Auto') === 0;
        $catHint = $isAutoCategory ? 'Auto-detect from user message or photo' : $deviceCategory;
        $imageCount = count($images);
        $photoTag = $imageCount > 0 ? " [Attached Photos: {$imageCount}]" : '';
        $langTag = $replyInBengali
            ? ' [Response Language: Bengali (বাংলা লিপিতে সম্পূর্ণ বাংলায় উত্তর দিন)]'
            : ' [Response Language: English ONLY — reply in English, not Bengali]';
        $promptText = "[Device Category: {$catHint}]{$photoTag}{$langTag}\n{$trimmedMsg}";

        $turnParts = [['text' => $promptText]];
        foreach ($images as $img) {
            if (is_array($img) && !empty($img['mime_type']) && !empty($img['data'])) {
                $turnParts[] = [
                    'inlineData' => [
                        'mimeType' => (string) $img['mime_type'],
                        'data' => (string) $img['data'],
                    ],
                ];
            }
        }

        $lastTurn = !empty($contents) ? $contents[count($contents) - 1] : null;
        if (!$lastTurn || $lastTurn['role'] !== 'user' || ($lastTurn['parts'][0]['text'] ?? '') !== $trimmedMsg) {
            $contents[] = [
                'role' => 'user',
                'parts' => $turnParts,
            ];
        } else {
            $contents[count($contents) - 1]['parts'] = $turnParts;
        }

        $maxTokens = $imageCount > 0 ? 2600 : 2200;
        $timeoutOverride = $imageCount > 0 ? 22.0 : null;

        return [
            'system_prompt' => $systemPrompt,
            'prompt_text' => $promptText,
            'contents' => $contents,
            'reply_in_bengali' => $replyInBengali,
            'max_output_tokens' => $maxTokens,
            'timeout_override' => $timeoutOverride,
        ];
    }

    /**
     * Multi-turn AI Diagnostic Chat (Feature R10), including multimodal image inspection,
     * DB cost estimation context, store inventory awareness, and silent community research.
     *
     * @param array<int, array{role: string, text: string}> $history
     * @param array<int, array<string, mixed>> $recommendedShops
     * @param array<int, array{mime_type: string, data: string}> $images
     * @param array<string, mixed> $redditInsights
     * @param array<string, mixed>|null $costEstimate
     * @param array<string, mixed>|null $modelGateHint
     * @param array<string, mixed>|null $unreleasedModel
     * @param array<string, mixed>|null $storeInventory
     * @return array{ok?: bool, reply: string|null, model?: string, provider?: string, repair_draft?: array|null, repairability?: array|null, quota_exceeded?: bool, quota_message?: string}|null
     */
    public function chat(
        string $deviceCategory,
        string $userMessage,
        array $history = [],
        array $recommendedShops = [],
        array $images = [],
        array $redditInsights = [],
        ?array $costEstimate = null,
        ?array $modelGateHint = null,
        ?string $gadgetContext = null,
        bool $hasUserLocation = false,
        ?array $unreleasedModel = null,
        bool $straightforwardMode = false,
        ?array $storeInventory = null
    ): ?array {
        if (!$this->isChatEnabled()) {
            return [
                'reply' => 'AI chat is currently disabled.',
                'model' => $this->modelName(),
                'provider' => 'disabled',
            ];
        }

        $pkg = $this->buildChatPromptPackage(
            $deviceCategory,
            $userMessage,
            $history,
            $recommendedShops,
            $images,
            $redditInsights,
            $costEstimate,
            $modelGateHint,
            $gadgetContext,
            $hasUserLocation,
            $unreleasedModel,
            $straightforwardMode,
            $storeInventory
        );

        $replyInBengali = $pkg['reply_in_bengali'];
        $trimmedMsg = trim($userMessage);

        $res = $this->callDirectGemini(
            $pkg['system_prompt'],
            $pkg['contents'],
            false,
            0.35,
            $pkg['max_output_tokens'],
            $pkg['timeout_override']
        );
        if (!$res) {
            if ($this->lastQuotaExceeded) {
                return [
                    'ok' => false,
                    'quota_exceeded' => true,
                    'quota_message' => $this->quotaExceededMessage(),
                    'reset_at' => $this->quotaResetAt(),
                    'retry_after_seconds' => $this->quotaRetryAfterSeconds(),
                    'eta_text' => $this->quotaEtaText(),
                    'reply' => null,
                ];
            }
            return null;
        }

        $tagMeta = $this->extractTagMetaFromReply($res['text'], $replyInBengali);
        [$cleanReply, $draft] = $this->extractRepairDraftFromReply($res['text'], $deviceCategory, $replyInBengali);
        $draftForRepairability = $draft ?? ($tagMeta['repairability'] ? ['repairability' => $tagMeta['repairability']] : null);
        $repairability = $this->extractRepairability($draftForRepairability, $cleanReply, $trimmedMsg, $replyInBengali);

        return [
            'ok' => true,
            'reply' => $cleanReply,
            'repair_draft' => $draft,
            'repairability' => $repairability,
            'reply_language' => $replyInBengali ? 'bn' : 'en',
            'needs_more_info' => $tagMeta['needs_more_info'] || ($tagMeta['has_tag'] && !$tagMeta['ready']),
            'tag_device_type' => $tagMeta['device_type'],
            'tag_meta' => $tagMeta,
            'model' => $res['model'],
            'provider' => $res['provider'],
        ];
    }

    /**
     * Detect whether the user's message is written in Bengali Unicode or Banglish.
     */
    public function isBanglaOrBanglish(string $text): bool
    {
        $clean = trim($text);
        if ($clean === '') {
            return false;
        }

        if (preg_match('/[\x{0980}-\x{09F2}\x{09F4}-\x{09FF}]/u', $clean) === 1) {
            return true;
        }

        $tokensRegex = '/\b(amr|amar|amader|tomar|apnar|hocche|hoche|hosse|hoyeche|hoyese|hoye|gese|geche|gechhe|chalu|cholche|cholse|venge|bhenge|bhanga|vanga|fete|fatchhe|fule|poreche|porese|porse|ekebare|duita|tukra|majhkhan|majhkhane|kothay|koto|dokan|thik|noshto|nosto|kharap|gorom|shobdo|awaj|dhoya|agun|kibhabe|koyekta|ekdom|puro|bhai|vai|bolen|korbo|korche|korse|hoyna|neina|ashe|ashena|bondho|khola|lagale|jole|khule|beshi|kom|lagbe|upar|upore|opore|karone|jonno|hoise|hoisee|hoiche|hoilo|kintu|tahole|taile|kichu|kisu|eita|sheta)\b/i';
        if (preg_match($tokensRegex, $clean) === 1) {
            return true;
        }

        $phrasesRegex = '/\b(hoy\s*na|kore\s*na|kaj\s*kore|charge\s*hoy|on\s*hoy|off\s*hoye|hat\s*theke|haat\s*theke|ki\s*holo|ki\s*hoise|ki\s*korbo|dui\s*vag|dui\s*bhag|du\s*vag|pure\s*gese|pore\s*gese|chalu\s*hoy|pani\s*pore|pani\s*porche|fate\s*nai|er\s*upar|er\s*upore|er\s*opore|er\s*karone|er\s*jonno)\b/i';
        return preg_match($phrasesRegex, $clean) === 1;
    }

    /**
     * Determine whether a diagnostic description is still too ambiguous to jump to final recommendations.
     */
    public function isDiagnosticMessageAmbiguous(string $latestMessage, string $combinedUserText = '', bool $hasImages = false): bool
    {
        $latest = trim($latestMessage);
        if ($hasImages && mb_strlen($latest) >= 20) {
            return false;
        }
        if ($latest !== '' && preg_match('/\b(prepare\s*(?:a\s*)?(?:repair\s*(?:request\s*)?)?draft|recommend|workshop|shop|repair\s*shop|where\s*can\s*i\s*fix|quote|cost|price|estimate|post\s*repair)\b|(kothay\s*thik|dokan|koto\s*taka|draft\s*banao)/iu', $latest) === 1) {
            return false;
        }

        $scoped = trim($combinedUserText) !== '' ? trim($combinedUserText) : $latest;
        if ($latest !== '' && trim($combinedUserText) !== '') {
            $priorOnly = trim(str_replace($latest, '', $combinedUserText));
            $latestCat = $this->inferDeviceCategoryFromText($latest);
            $priorCat = $priorOnly !== '' ? $this->inferDeviceCategoryFromText($priorOnly) : null;
            if ($latestCat !== null && $priorCat !== null && $latestCat !== $priorCat) {
                $scoped = $latest;
            }
        }

        if ($scoped === '') {
            return !$hasImages;
        }

        $hasBrandOrModel = preg_match(
            '/\b(iphone|samsung|galaxy|redmi|xiaomi|poco|oneplus|oppo|vivo|realme|pixel|nokia|tecno|infinix|motorola|nothing|macbook|thinkpad|ideapad|dell|xps|inspiron|hp|pavilion|elitebook|probook|envy|asus|zenbook|vivobook|rog|tuf|acer|lenovo|msi|ipad|surface|ps4|ps5|playstation|xbox|nintendo|switch|airpods|apple\s*watch|galaxy\s*watch)\b/i',
            $scoped
        ) === 1;

        $hasSpecificDetail = preg_match(
            '/\b(touch|black\s*screen|no\s*display|green\s*line|pink\s*line|flicker|outer\s*glass|front\s*glass|back\s*glass|frame\s*bent|warped|charging\s*port|charging\s*light|led|fan|overheat|overheating|shutting\s*down|shuts\s*down|reboot|boot\s*loop|speaker|mic|microphone|camera|hinge|keyboard|keys|trackpad|touchpad|saltwater|salt\s*water|tea|coffee|powers\s*on|turns\s*on|display\s*works|touch\s*works|split\s*(?:in|into)\s*half|broken\s*from\s*(?:the\s*)?middle|dui\s*vag|dui\s*bhag|du\s*tukra|swollen\s*battery|bulging|smoking|sparks|\d+%|9\d\s*°?c|hours?)\b|(টাচ|ডিসপ্লে|ব্যাক\s*গ্লাস|চার্জিং\s*লাইট|দুই\s*ভাগ)/iu',
            $scoped
        ) === 1;

        if ($hasBrandOrModel && $hasSpecificDetail) {
            return false;
        }

        $wordCount = count(array_filter(preg_split('/\s+/u', $scoped) ?: []));
        if (!$hasSpecificDetail && $wordCount <= 8) {
            return true;
        }

        return !$hasBrandOrModel && !$hasSpecificDetail && $wordCount < 14;
    }

    /**
     * Inspect metadata inside <MISTRI_DRAFT>{...}</MISTRI_DRAFT> even when ready is false.
     *
     * @return array{has_tag: bool, ready: bool, needs_more_info: bool, device_type: ?string, brand: string, model_name: string, year: string, specs: string, issue_category: string, repairability: ?array}
     */
    public function extractTagMetaFromReply(string $rawReply, bool $replyInBengali = false): array
    {
        if (preg_match('/<MISTRI_DRAFT>\s*(\{.*?\})\s*<\/MISTRI_DRAFT>/si', $rawReply, $m)) {
            $parsed = json_decode(trim($m[1]), true);
            if (is_array($parsed)) {
                $ready = filter_var($parsed['ready'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $needsMoreInfo = array_key_exists('needs_more_info', $parsed)
                    ? filter_var($parsed['needs_more_info'], FILTER_VALIDATE_BOOLEAN)
                    : !$ready;
                $rawType = trim((string) ($parsed['device_type'] ?? ''));
                $specLookup = app(GadgetSpecLookupService::class);
                $fmtBrand = $specLookup->formatBrandUpper((string) ($parsed['brand'] ?? ''));
                $fmtModel = $specLookup->formatModelUpper((string) ($parsed['model_name'] ?? ''), $fmtBrand);
                $year = preg_replace('/\D/', '', (string) ($parsed['year'] ?? '')) ?? '';

                return [
                    'has_tag' => true,
                    'ready' => $ready,
                    'needs_more_info' => $needsMoreInfo,
                    'device_type' => $rawType !== '' ? $this->normalizeDeviceType($rawType) : null,
                    'brand' => $fmtBrand,
                    'model_name' => $fmtModel,
                    'year' => strlen($year) === 4 ? $year : '',
                    'specs' => trim((string) ($parsed['specs'] ?? '')),
                    'issue_category' => trim((string) ($parsed['issue_category'] ?? '')),
                    'repairability' => $this->normalizeRepairability($parsed, $replyInBengali),
                ];
            }
        }

        return [
            'has_tag' => false,
            'ready' => false,
            'needs_more_info' => false,
            'device_type' => null,
            'brand' => '',
            'model_name' => '',
            'year' => '',
            'specs' => '',
            'issue_category' => '',
            'repairability' => null,
        ];
    }

    /**
     * Extract and strip <MISTRI_DRAFT>{...}</MISTRI_DRAFT> from an assistant reply.
     *
     * @return array{0: string, 1: array<string, mixed>|null}
     */
    public function extractRepairDraftFromReply(string $rawReply, string $fallbackDeviceCategory = 'Laptop', bool $replyInBengali = false): array
    {
        $draft = null;
        if (preg_match('/<MISTRI_DRAFT>\s*(\{.*?\})\s*<\/MISTRI_DRAFT>/si', $rawReply, $m)) {
            $parsed = json_decode(trim($m[1]), true);
            if (is_array($parsed) && !empty($parsed['ready'])) {
                $draft = $this->normalizeRepairDraft($parsed, $fallbackDeviceCategory, $replyInBengali);
            }
            $rawReply = preg_replace('/<MISTRI_DRAFT>.*?<\/MISTRI_DRAFT>/si', '', $rawReply) ?? $rawReply;
        }

        $cleanReply = trim($rawReply);
        // Strip accidental trailing unclosed draft tag if truncated
        $cleanReply = trim((string) preg_replace('/<MISTRI_DRAFT>.*$/si', '', $cleanReply));
        // Strip stray non-Bengali/non-Latin hallucinated foreign script tokens while preserving Bengali danda U+0964/U+0965
        $cleanReply = (string) preg_replace('/[\x{0400}-\x{04FF}\x{0900}-\x{0963}\x{0966}-\x{097F}\x{4E00}-\x{9FFF}]+/u', '', $cleanReply);
        $cleanReply = trim((string) preg_replace('/ {2,}/', ' ', $cleanReply));

        return [$cleanReply, $draft];
    }

    /**
     * Extract and strip optional <MISTRI_ACTION>{...}</MISTRI_ACTION> structured payload from a Gemini reply.
     *
     * @return array{0: string, 1: array<string, mixed>|null}
     */
    public function extractAgentActionFromReply(string $rawReply): array
    {
        $action = null;
        if (preg_match('/<MISTRI_ACTION>\s*(\{.*?\})\s*<\/MISTRI_ACTION>/si', $rawReply, $m)) {
            $parsed = json_decode(trim($m[1]), true);
            if (is_array($parsed) && !empty($parsed['type'])) {
                $action = $parsed;
            }
            $rawReply = preg_replace('/<MISTRI_ACTION>.*?<\/MISTRI_ACTION>/si', '', $rawReply) ?? $rawReply;
        }

        $cleanReply = trim((string) preg_replace('/<MISTRI_ACTION>.*$/si', '', trim($rawReply)));

        return [$cleanReply, $action];
    }

    /**
     * Deterministic zero-token issue category inference for fast DB workshop matching.
     */
    public function inferIssueCategoryQuick(string $text): ?string
    {
        $res = $this->localClassifyIssue($text);
        return !empty($res['issueCategory']) ? (string) $res['issueCategory'] : null;
    }

    /**
     * Infer the Mistri AI dropdown category ('Phone', 'Laptop', 'Tablet', 'Console', 'Smartwatch')
     * from English, Bengali, or Banglish symptom text.
     */
    public function inferDeviceCategoryFromText(string $text): ?string
    {
        $lower = mb_strtolower($text);

        $rules = [
            'Phone' => [
                '/\b(phone|smartphone|mobile|iphone|samsung|galaxy\s*[samz]\d*|pixel|redmi|xiaomi|poco|oneplus|oppo|vivo|realme|nokia|tecno|infinix|motorola|nothing\s*phone)\b/iu',
                '/(ফোন|মোবাইল|স্মার্টফোন)/u',
            ],
            'Laptop' => [
                '/\b(laptop|macbook|notebook|thinkpad|ideapad|zenbook|vivobook|xps|inspiron|pavilion|elitebook|probook|victus|omen|rog|tuf|legion|chromebook|desktop|pc|ultrabook)\b/iu',
                '/(ল্যাপটপ|কম্পিউটার)/u',
            ],
            'Tablet' => [
                '/\b(tablet|ipad|galaxy\s*tab|surface\s*pro|kindle)\b/iu',
                '/(ট্যাবলেট|আইপ্যাড|ট্যাব)/u',
            ],
            'Console' => [
                '/\b(ps5|ps4|playstation|xbox|nintendo|switch\s*oled|steam\s*deck|console|joystick|controller)\b/iu',
                '/(কনসোল|প্লেস্টেশন)/u',
            ],
            'Smartwatch' => [
                '/\b(smartwatch|apple\s*watch|galaxy\s*watch|airpods|earbuds|earphone|headphone|headset|bluetooth\s*speaker|jbl|tws)\b/iu',
                '/(স্মার্টওয়াচ|ঘড়ি|হেডফোন|ইয়ারবাড)/u',
            ],
        ];

        foreach ($rules as $category => $patterns) {
            foreach ($patterns as $regex) {
                if (preg_match($regex, $lower) === 1) {
                    return $category;
                }
            }
        }

        return null;
    }

    /**
     * Map a normalized STANDARD_DEVICE_TYPES value back to the Mistri AI chat category key.
     */
    public function mapDeviceTypeToChatCategory(string $deviceType): string
    {
        $val = strtolower(trim($deviceType));
        return match (true) {
            str_contains($val, 'phone'), str_contains($val, 'mobile'), str_contains($val, 'iphone') => 'Phone',
            str_contains($val, 'tablet'), str_contains($val, 'ipad') => 'Tablet',
            str_contains($val, 'console') => 'Console',
            str_contains($val, 'watch'), str_contains($val, 'headphone'), str_contains($val, 'earbud'), str_contains($val, 'speaker') => 'Smartwatch',
            str_contains($val, 'laptop'), str_contains($val, 'desktop') => 'Laptop',
            default => 'Auto',
        };
    }

    /**
     * Build a structured pre-filled draft when the conversation describes a fault
     * but no explicit <MISTRI_DRAFT> JSON was emitted.
     *
     * @return array<string, mixed>|null
     */
    public function buildFallbackRepairDraft(
        string $deviceCategory,
        string $conversationText,
        ?string $issueCategory = null
    ): ?array {
        $text = trim((string) preg_replace('/\s+/', ' ', $conversationText));
        if (mb_strlen($text) < 12) {
            return null;
        }
        $lower = mb_strtolower($text);
        if (in_array($lower, ['hi', 'hello', 'hey', 'assalamu alaikum', 'salam', 'hlw', 'good morning', 'good evening'], true)) {
            return null;
        }

        $resolvedCategory = (trim($deviceCategory) === '' || strcasecmp(trim($deviceCategory), 'Auto') === 0)
            ? ($this->inferDeviceCategoryFromText($text) ?? 'Other')
            : $deviceCategory;
        $mappedType = $this->normalizeDeviceType($resolvedCategory);
        $brand = '';
        $modelName = '';

        $brandPatterns = [
            '/\b(macbook\s*(?:pro|air)?(?:\s*\d{2})?(?:\s*m[1-4](?:\s*(?:pro|max|ultra))?)?|iphone\s*\d+\s*(?:pro\s*max|pro|plus|mini)?|ipad\s*(?:pro|air|mini)?)\b/i' => 'Apple',
            '/\b(galaxy\s*(?:s\d+\w*|a\d+\w*|z\s*(?:fold|flip)\s*\d*|tab\s*\w+|book\d*\w*))\b/i' => 'Samsung',
            '/\b(thinkpad\s*[a-z0-9\-]*|ideapad\s*[a-z0-9\-]*|legion\s*[a-z0-9\-]*|yoga\s*[a-z0-9\-]*)\b/i' => 'Lenovo',
            '/\b(xps\s*\d+|inspiron\s*\d+|latitude\s*\d+|vostro\s*\d+|alienware\s*[a-z0-9]*)\b/i' => 'Dell',
            '/\b(pavilion\s*[a-z0-9]*|elitebook\s*[a-z0-9]*|probook\s*[a-z0-9]*|envy\s*[a-z0-9]*|victus\s*[a-z0-9]*|omen\s*[a-z0-9]*)\b/i' => 'HP',
            '/\b(zenbook\s*[a-z0-9]*|vivobook\s*[a-z0-9]*|rog\s*[a-z0-9\s]*|tuf\s*[a-z0-9]*)\b/i' => 'Asus',
            '/\b(redmi\s*(?:note\s*)?\d+\w*|poco\s*[a-z0-9]+|mi\s*\d+\w*)\b/i' => 'Xiaomi',
            '/\b(playstation\s*\d|ps[45]\b|bravia\s*[a-z0-9]*)\b/i' => 'Sony',
            '/\b(nintendo\s*switch(?:\s*oled)?|switch\s*oled)\b/i' => 'Nintendo',
            '/\b(xbox\s*(?:series\s*[xs]|one))\b/i' => 'Microsoft',
            '/\b(surface\s*(?:pro|laptop|go)\s*\d*)\b/i' => 'Microsoft',
        ];

        foreach ($brandPatterns as $regex => $detectedBrand) {
            if (preg_match($regex, $text, $match)) {
                $brand = $detectedBrand;
                $modelName = trim($match[1]);
                break;
            }
        }

        if ($brand === '') {
            foreach (['Apple', 'Samsung', 'Lenovo', 'Dell', 'HP', 'Asus', 'Acer', 'Xiaomi', 'OnePlus', 'Oppo', 'Vivo', 'Realme', 'Sony', 'Google', 'Microsoft', 'MSI', 'Gigabyte'] as $candidateBrand) {
                if (preg_match('/\b' . preg_quote($candidateBrand, '/') . '\b/i', $text)) {
                    $brand = $candidateBrand;
                    break;
                }
            }
        }

        $resolvedIssueCat = $issueCategory ?: ($this->inferIssueCategoryQuick($text) ?: 'Other');
        $shortHeadline = ucfirst(mb_substr($text, 0, 72));
        if (mb_strlen($text) > 72) {
            $shortHeadline = rtrim($shortHeadline) . '...';
        }

        return $this->normalizeRepairDraft([
            'ready' => true,
            'device_type' => $mappedType,
            'brand' => $brand,
            'model_name' => $modelName,
            'year' => '',
            'specs' => '',
            'issue_category' => $resolvedIssueCat,
            'issue_title' => $shortHeadline,
            'issue_description' => mb_substr($text, 0, 600),
        ], $mappedType);
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private function normalizeRepairDraft(array $raw, string $fallbackDeviceCategory = 'Laptop', bool $replyInBengali = false): array
    {
        $deviceType = $this->normalizeDeviceType((string) ($raw['device_type'] ?? $fallbackDeviceCategory));
        $issueCategory = trim((string) ($raw['issue_category'] ?? ''));
        if ($issueCategory === '') {
            $issueCategory = 'Other';
        }

        $year = preg_replace('/\D/', '', (string) ($raw['year'] ?? '')) ?? '';
        if (strlen($year) !== 4) {
            $year = '';
        }

        $specLookup = app(GadgetSpecLookupService::class);
        $fmtBrand = $specLookup->formatBrandUpper((string) ($raw['brand'] ?? ''));
        $fmtModel = $specLookup->formatModelUpper((string) ($raw['model_name'] ?? ''), $fmtBrand);

        $draft = [
            'ready' => true,
            'device_type' => $deviceType,
            'brand' => $fmtBrand,
            'model_name' => $fmtModel,
            'year' => $year,
            'specs' => trim((string) ($raw['specs'] ?? '')),
            'issue_category' => $issueCategory,
            'issue_title' => trim((string) ($raw['issue_title'] ?? '')),
            'issue_description' => trim((string) ($raw['issue_description'] ?? '')),
            'model_uncertain' => filter_var($raw['model_uncertain'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];

        $repairability = $this->normalizeRepairability($raw, $replyInBengali);
        if ($repairability !== null) {
            $draft['repairability'] = $repairability;
        }

        return $draft;
    }

    /**
     * Normalize structured repairability metadata from AI JSON output.
     *
     * @param array<string, mixed> $raw
     * @return array{status: string, label: string, note: string, safety_warning: bool}|null
     */
    public function normalizeRepairability(array $raw, bool $replyInBengali = false): ?array
    {
        $rawStatus = strtolower(trim((string) ($raw['repairability_status'] ?? $raw['status'] ?? '')));
        $note = trim((string) ($raw['repairability_note'] ?? $raw['note'] ?? ''));
        $safetyWarning = filter_var($raw['safety_warning'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($rawStatus === '' && $note === '' && !$safetyWarning) {
            return null;
        }

        $status = match (true) {
            in_array($rawStatus, ['beyond_repair', 'unfixable', 'total_loss', 'catastrophic'], true) => 'beyond_repair',
            in_array($rawStatus, ['possibly_unfixable', 'potentially_unfixable', 'uncertain', 'risky', 'uneconomical'], true) => 'possibly_unfixable',
            default => $safetyWarning ? 'possibly_unfixable' : 'repairable',
        };

        $label = $replyInBengali
            ? match ($status) {
                'beyond_repair' => 'সম্ভবত মেরামতযোগ্য নয়',
                'possibly_unfixable' => 'মেরামত করা নাও যেতে পারে',
                default => 'মেরামতযোগ্য',
            }
            : match ($status) {
                'beyond_repair' => 'Likely Beyond Repair',
                'possibly_unfixable' => 'May Be Beyond Repair',
                default => 'Repairable',
            };

        return [
            'status' => $status,
            'label' => $label,
            'note' => $note,
            'safety_warning' => $safetyWarning,
        ];
    }

    /**
     * Resolve final repairability assessment from structured draft output or deterministic severe-damage checks.
     *
     * @param array<string, mixed>|null $draft
     * @return array{status: string, label: string, note: string, safety_warning: bool}|null
     */
    public function extractRepairability(?array $draft, string $replyText = '', string $userText = '', bool $replyInBengali = false): ?array
    {
        $fromDraft = is_array($draft['repairability'] ?? null) ? $draft['repairability'] : null;
        $fromText = $this->assessRepairabilityFromText(trim($userText . "\n" . $replyText), $replyInBengali);

        if ($fromDraft !== null) {
            if (($fromDraft['status'] ?? 'repairable') === 'repairable' && $fromText !== null) {
                return $fromText;
            }
            if ($fromText !== null && !empty($fromText['safety_warning']) && empty($fromDraft['safety_warning'])) {
                $fromDraft['safety_warning'] = true;
            }
            return $fromDraft;
        }

        return $fromText;
    }

    /**
     * Deterministic safety & repairability triage for severe physical, liquid, burnt, or battery damage.
     *
     * @return array{status: string, label: string, note: string, safety_warning: bool}|null
     */
    public function assessRepairabilityFromText(string $text, bool $replyInBengali = false): ?array
    {
        $clean = trim($text);
        if ($clean === '') {
            return null;
        }

        $safetyHazard = preg_match(
            '/\b(swollen\s*battery|bulging\s*battery|puffed\s*battery|punctured\s*battery|caught\s*fire|smoke|smoking|sparks|burnt\s*smell|burning\s*smell|exploded|explosion|battery\s*leak)\b|(battery\s*fule|agun|dhoya|blast)/iu',
            $clean
        ) === 1;

        $splitInHalfMatch = preg_match(
            '/\b(split\s*(?:in|into)\s*(?:half|two|2)|broken\s*(?:in|into)\s*(?:half|two|2)|snapped\s*(?:in|into)\s*(?:half|two|2)|bent\s*in\s*half|broken\s*from\s*(?:the\s*)?middle|split\s*from\s*(?:the\s*)?middle|in\s*two\s*(?:halves|pieces|parts)|into\s*two\s*(?:halves|pieces|parts)|two\s*halves|dui\s*(?:vag|bhag|tukra|piece|pieces)|du\s*(?:vag|bhag|tukra)|2\s*(?:vag|bhag|tukra)|majhkhan\s*theke|majhkhane\s*(?:venge|bhenge)|ekebare\s*(?:dui|du|2)\s*(?:vag|bhag)|venge\s*dui|bhenge\s*dui)\b|(দুই\s*ভাগ|দুই\s*টুকরা|মাঝখান\s*থেকে\s*ভেঙে|ভেঙে\s*দুই)/iu',
            $clean
        ) === 1;

        $beyondRepairMatch = $splitInHalfMatch || preg_match(
            '/\b(beyond\s*(?:economical\s*)?repair|unfixable|cannot\s*be\s*repaired|not\s*repairable|total\s*loss|ran\s*over|crushed|snapped\s*in\s*half|motherboard\s*(?:snapped|cracked|burnt)|pcb\s*(?:cracked|charred|melted)|charred|melted|dead\s*soc|nand\s*dead)\b|(puro\s*noshto|gura\s*hoye\s*gese|pure\s*gese|thik\s*hobe\s*na)/iu',
            $clean
        ) === 1;

        $possiblyUnfixableMatch = preg_match(
            '/\b(possibly\s*unfixable|may\s*(?:be|not\s*be)\s*(?:beyond\s*repair|repairable|fixable)|uneconomical|not\s*worth\s*repairing|exceed\s*the\s*value|salt\s*water|sea\s*water|seawater|submerged|severe\s*(?:liquid|water)\s*(?:damage|corrosion)|corroded|water\s*corrosion|liquid\s*corrosion|board\s*damage|shorted\s*cpu|frame\s*bent)\b|(lobon\s*pani|nona\s*pani|beshi\s*khoroch)/iu',
            $clean
        ) === 1;

        if ($splitInHalfMatch) {
            $safetyHazard = true;
        }

        if (!$safetyHazard && !$beyondRepairMatch && !$possiblyUnfixableMatch) {
            return null;
        }

        if ($splitInHalfMatch) {
            return [
                'status' => 'beyond_repair',
                'label' => $replyInBengali ? 'সম্ভবত মেরামতযোগ্য নয়' : 'Likely Beyond Repair',
                'note' => $replyInBengali
                    ? 'ডিভাইস মাঝখান থেকে দুই ভাগ হয়ে গেলে সাধারণত মূল মাদারবোর্ড, ডিসপ্লে ও অভ্যন্তরীণ কেবল বিচ্ছিন্ন হয়ে যায় — শুধু বাইরের কেসিং না খুলে ভেতরের বোর্ড ভেঙে থাকলে মেরামতযোগ্য নাও হতে পারে। ব্যাটারি ঝুঁকির কারণে চার্জ দেবেন না বা চালু করবেন না; শুধু ডেটা রিকভারি সম্ভব কি না তা ওয়ার্কশপে পরীক্ষা করা যেতে পারে।'
                    : 'A device split or snapped into two halves likely has a severed mainboard, display, and internal flex stack, making full repair unfeasible or costlier than replacement unless only the outer shell separated. Keep it powered off and unplugged due to lithium battery puncture/short risk; an in-person bench check can confirm whether data recovery is still possible.',
                'safety_warning' => true,
            ];
        }

        if ($beyondRepairMatch) {
            return [
                'status' => 'beyond_repair',
                'label' => $replyInBengali ? 'সম্ভবত মেরামতযোগ্য নয়' : 'Likely Beyond Repair',
                'note' => $replyInBengali
                    ? 'বর্ণিত বা দৃশ্যমান গুরুতর বোর্ড/গঠনগত ক্ষতির কারণে ডিভাইসটি মেরামত করা নাও যেতে পারে, অথবা মেরামতের খরচ ডিভাইসটির মূল্যের চেয়ে বেশি হতে পারে। ডেটা রিকভারি সম্ভব কি না তা ওয়ার্কশপে সরাসরি পরীক্ষা করে দেখা যাবে।'
                    : 'Reported or visible catastrophic board/structural damage indicates the device may not be practically repairable, or repair cost may exceed replacement value. An in-person bench check can confirm whether data recovery is still possible.',
                'safety_warning' => $safetyHazard,
            ];
        }

        return [
            'status' => 'possibly_unfixable',
            'label' => $replyInBengali ? 'মেরামত করা নাও যেতে পারে' : 'May Be Beyond Repair',
            'note' => $replyInBengali
                ? ($safetyHazard
                    ? 'ফোলা, ছিদ্রযুক্ত বা পোড়া ব্যাটারি আগুন বা শর্ট-সার্কিটের ঝুঁকি তৈরি করে — চার্জ দেবেন না বা চালু করবেন না। ভেতরের মাদারবোর্ড অক্ষত আছে কি না তার ওপর মেরামত নির্ভর করবে।'
                    : 'বাইরের ক্ষতির নিচে মূল মাদারবোর্ড, প্রসেসর বা ক্ষয়ের গভীরতা বেশি হলে পূর্ণ মেরামত সম্ভব নাও হতে পারে। সরাসরি টেকনিশিয়ান পরীক্ষা করে নিশ্চিত করা উচিত।')
                : ($safetyHazard
                    ? 'A swollen, punctured, or burnt battery/component poses a fire risk — do not charge or power on. Repairability depends on whether the motherboard sustained permanent short or structural damage.'
                    : 'Depending on internal mainboard, SoC, or corrosion depth under the visible damage, full repair may be unfeasible or exceed the device value. A physical workshop bench inspection is recommended.'),
            'safety_warning' => $safetyHazard,
        ];
    }

    public function normalizeDeviceType(string $raw): string
    {
        $val = strtolower(trim($raw));
        return match (true) {
            str_contains($val, 'phone'), str_contains($val, 'iphone'), str_contains($val, 'mobile') => 'Mobile Phone',
            str_contains($val, 'tablet'), str_contains($val, 'ipad') => 'Tablet',
            str_contains($val, 'console'), str_contains($val, 'playstation'), str_contains($val, 'xbox'), str_contains($val, 'switch') => 'Game Console',
            str_contains($val, 'watch'), str_contains($val, 'smartwatch') => 'Smartwatch',
            str_contains($val, 'audio'), str_contains($val, 'earbud'), str_contains($val, 'headphone'), str_contains($val, 'airpod') => 'Headphones/Earbuds',
            str_contains($val, 'desktop') => 'Desktop',
            str_contains($val, 'monitor') => 'Monitor',
            str_contains($val, 'tv') => 'Smart TV',
            in_array(trim($raw), self::STANDARD_DEVICE_TYPES, true) => trim($raw),
            default => 'Laptop',
        };
    }

    /**
     * AI Problem Summary & Hardware Triage (Feature R13).
     * Translates Banglish / Bengali / English problem reports into technician-ready English.
     */
    public function summarizeRequest(array $payload): ?array
    {
        $systemPrompt = <<<PROMPT
You are a senior electronics repair & micro-soldering triage engineer in Bangladesh.
A customer has submitted a repair request, sometimes written in Bengali or Banglish (Bengali in Latin script, e.g. "screen ta bhengeche, charge hoy na").
Generate a clear, professional English summary and structured hardware triage for repair technicians.
Return STRICT JSON ONLY with these exact keys:
- "summary" (string formatted as: "**Device:** [Brand] [Model] ([Device Type])\n**Category:** [Issue Category]\n**Reported Problem:** [1-2 clear English technical sentences]")
- "suspected_faults" (array of 2-3 specific component fault strings)
- "suggested_parts" (array of 1-3 replacement components or diagnostic steps)
- "risk_level" ("LOW" | "MEDIUM" | "HIGH")
- "estimated_bench_time_hours" (number)
- "estimated_cost_min" (number in BDT)
- "estimated_cost_max" (number in BDT)
PROMPT;

        $userPrompt = implode("\n", [
            'Device Type: ' . ($payload['device_type'] ?? 'Electronic Device'),
            'Brand: ' . ($payload['brand'] ?? 'Generic'),
            'Model: ' . ($payload['model_name'] ?? 'Model'),
            'Issue Category: ' . ($payload['issue_category'] ?? 'General Hardware Diagnostics'),
            'Issue Title: ' . ($payload['issue_title'] ?? 'Hardware Fault'),
            'User Description: ' . ($payload['issue_description'] ?? ''),
        ]);

        $res = $this->callDirectGemini(
            $systemPrompt,
            [['role' => 'user', 'parts' => [['text' => $userPrompt]]]],
            true,
            0.2,
            650
        );
        if (!$res) {
            return null;
        }

        $data = $this->decodeJson($res['text']);
        if (!is_array($data) || empty($data['summary'])) {
            return null;
        }

        return [
            'provider' => $res['provider'],
            'model_name' => $res['model'],
            'summary' => trim((string) $data['summary']),
            'suspected_faults' => array_values((array) ($data['suspected_faults'] ?? ['Hardware fault requires bench check'])),
            'suggested_parts' => array_values((array) ($data['suggested_parts'] ?? ['Diagnostic bench inspection'])),
            'risk_level' => strtoupper((string) ($data['risk_level'] ?? 'MEDIUM')),
            'estimated_bench_time_hours' => (float) ($data['estimated_bench_time_hours'] ?? 2.0),
            'estimated_cost_min' => (float) ($data['estimated_cost_min'] ?? 1000.0),
            'estimated_cost_max' => (float) ($data['estimated_cost_max'] ?? 4000.0),
        ];
    }

    /**
     * Live Device Model Match & Distinguishing Spec Auto-Fill (ported from CSE 471).
     */
    public function suggestDeviceModel(string $brand, string $model, bool $deeperSearch = false, ?string $deviceTypeHint = null): array
    {
        $brand = trim($brand);
        $model = trim($model);
        $deviceTypeHint = $deviceTypeHint !== null ? trim($deviceTypeHint) : null;
        if ($brand === '' && $model === '') {
            return ['ok' => false, 'suggestions' => [], 'isAppliance' => false, 'isRubbish' => false];
        }

        // 0. Zero-token local pre-guards (saves Gemini calls & avoids latency for clear appliances/gibberish)
        $combined = trim($brand . ' ' . $model);
        if ($this->detectApplianceLocal($combined)) {
            return [
                'ok' => true,
                'provider' => 'zero-token-guard',
                'model_name' => 'local-guard',
                'suggestions' => [],
                'isAppliance' => true,
                'isRubbish' => false,
            ];
        }

        if ($this->detectRubbishLocal($brand, $model)) {
            return [
                'ok' => true,
                'provider' => 'zero-token-guard',
                'model_name' => 'local-guard',
                'suggestions' => [],
                'isAppliance' => false,
                'isRubbish' => true,
            ];
        }

        $normBrand = strtolower((string) preg_replace('/\s+/', ' ', $brand));
        $normModel = strtolower((string) preg_replace('/\s+/', ' ', $model));
        $normType = strtolower((string) $deviceTypeHint);
        $cacheKey = 'meramot:ai:suggest_model:v6:' . sha1($normBrand . '|' . $normModel . '|' . $normType . '|' . ($deeperSearch ? '1' : '0'));
        $specLookup = app(GadgetSpecLookupService::class);

        if (!$deeperSearch) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && !empty($cached['ok'])) {
                $cached['cached'] = true;
                return $cached;
            }
        }

        // 1. Try FastAPI microservice first when reachable
        $remotePayload = [
            'brand' => $brand,
            'model' => $model,
            'deeperSearch' => $deeperSearch,
        ];
        if ($deviceTypeHint !== null && $deviceTypeHint !== '') {
            $remotePayload['deviceType'] = $deviceTypeHint;
        }
        $remote = $this->tryFastApiPost('/api/ai/suggest-model', $remotePayload);
        if (is_array($remote) && (!empty($remote['ok']) || !empty($remote['quota_exceeded']))) {
            $normalizedSuggestions = array_map(
                fn ($it) => is_array($it) ? $specLookup->normalizeSuggestionItem($it, $brand) : $it,
                array_values((array) ($remote['suggestions'] ?? []))
            );
            $out = [
                'ok' => !empty($remote['ok']),
                'provider' => $remote['provider'] ?? 'fastapi',
                'model_name' => $remote['model_name'] ?? $this->modelName(),
                'suggestions' => array_values(array_filter($normalizedSuggestions, 'is_array')),
                'isAppliance' => (bool) ($remote['isAppliance'] ?? false),
                'isRubbish' => (bool) ($remote['isRubbish'] ?? false),
            ];
            if (!empty($remote['quota_exceeded'])) {
                $out['quota_exceeded'] = true;
                $out['error_code'] = 'AI_QUOTA_EXCEEDED';
                $out['quota_message'] = (string) ($remote['quota_message'] ?? $this->quotaExceededMessage());
            } elseif (!empty($out['ok']) && !$deeperSearch) {
                Cache::put($cacheKey, $out, now()->addHours(12));
            }
            return $out;
        }

        // 2. Direct Gemini 4 Helium HTTPS call (Google-style tech-device autocomplete)
        if ($this->isConfigured()) {
            $maxItems = $deeperSearch ? 6 : 5;
            $todayDate = Carbon::now()->format('F j, Y');
            $deeperGuidance = $deeperSearch
                ? 'Prior matches rejected: search deeper for phonetic/swapped typos, missing spaces, older/discontinued & regional variants.'
                : 'Return live prefix autocomplete completions for real consumer tech devices only (including 2025/2026 releases).';
            $typeHintText = ($deviceTypeHint !== null && $deviceTypeHint !== '' && strtolower($deviceTypeHint) !== 'other')
                ? "\nSelected Category Hint (soft rank boost unless user clearly typed another device): {$deviceTypeHint}"
                : '';

            $systemPrompt = <<<PROMPT
Today's Date: {$todayDate}. Act like Google Search autocomplete strictly for consumer ELECTRONIC & TECH devices only (phones, laptops, tablets, PCs, watches, audio, monitors, TVs, cameras, consoles, routers, drones, printers). Never return food, clothing, vehicles, furniture, or non-tech products.
{$deeperGuidance}
CRITICAL: Users type partial prefixes in either Brand or Model (e.g. "samsu", "macb", "ip15", "ip18", "think", "redm", "gala s", "xps"). Treat ANY partial tech prefix or typo as live prefix completion returning 4-{$maxItems} popular matching models! NEVER set "isRubbish": true for a partial brand or model prefix.
Brand typos/prefixes: samsu/samsang->SAMSUNG, aple/appl->APPLE, huwei->HUAWEI, xaomi/redm->XIAOMI, lnovo/leno->LENOVO, opop->OPPO, assu->ASUS, del->DELL, tosiba->TOSHIBA, raelme->REALME, onne plus->ONEPLUS, sont->SONY, noka->NOKIA.
Shorthand/prefixes: tabe->TAB E, macbok/macb/mbp->MACBOOK PRO, mba->MACBOOK AIR, ipho/ip15pm->IPHONE 15 PRO MAX, gala/s24u->GALAXY S24 ULTRA, s21fe->GALAXY S21 FE, rn13->REDMI NOTE 13, thinkpd/think/tpad->THINKPAD, surfce->SURFACE, swch->SWITCH, airpd->AIRPODS, rog g14->ROG ZEPHYRUS G14, 840 g8->ELITEBOOK 840 G8.
Heavy home appliance (fridge/washer/AC/microwave/oven) => "isAppliance":true. Unmistakable random gibberish only => "isRubbish":true.
Return strict JSON {"isAppliance":bool,"isRubbish":bool,"suggestions":[up to {$maxItems} items]}.
Each item:
- "brand": ALL CAPITAL LETTERS brand name (e.g. "SAMSUNG", "APPLE", "LENOVO")
- "model": ALL CAPITAL LETTERS model name without redundant brand prefix when standard (e.g. "GALAXY S21 FE", "IPHONE 18 PRO MAX", "MACBOOK PRO 14 M3")
- "year": 4-digit commercial release year string (e.g. "2026")
- "hardwareSpecs": concise screen size/panel and chipset (e.g. "6.4\" Dynamic AMOLED 2X, Snapdragon 888")
- "deviceType": Laptop, Desktop, Mobile Phone, Tablet, Smartwatch, Fitness Tracker, Headphones/Earbuds, Smart TV, Monitor, Speaker, Printer, Scanner, Camera, Action Camera, Game Console, VR Headset, Router/Modem, Drone, Projector, Power Bank, UPS, E-Reader, External Storage, Keyboard, Streaming Device, Dash Cam, GPS Device, Smart Home Device, or concise Title Case category
- "specs": "[Category] • [Year] • [Key Spec]"
PROMPT;

            $userPrompt = "Brand: {$brand}\nModel: {$model}{$typeHintText}";
            $res = $this->callDirectGemini(
                $systemPrompt,
                [['role' => 'user', 'parts' => [['text' => $userPrompt]]]],
                true,
                $deeperSearch ? 0.55 : 0.15,
                $deeperSearch ? 900 : 650
            );
            if ($res) {
                $parsed = $this->decodeJson($res['text']);
                if (is_array($parsed)) {
                    $normalizedSuggestions = array_values(array_filter(array_map(
                        fn ($it) => is_array($it) ? $specLookup->normalizeSuggestionItem($it, $brand) : null,
                        array_values((array) ($parsed['suggestions'] ?? []))
                    ), 'is_array'));

                    $isApp = (bool) ($parsed['isAppliance'] ?? false);
                    $isRub = (bool) ($parsed['isRubbish'] ?? false);
                    if (!$isApp && !$isRub) {
                        $catalogHits = $specLookup->searchSuggestions($brand, $model, $deviceTypeHint, $maxItems);
                        $seenKeys = [];
                        foreach ($normalizedSuggestions as $it) {
                            $seenKeys[($it['brand'] ?? '') . '|' . ($it['model'] ?? '')] = true;
                        }
                        foreach ($catalogHits as $catItem) {
                            if (count($normalizedSuggestions) >= $maxItems) {
                                break;
                            }
                            $k = ($catItem['brand'] ?? '') . '|' . ($catItem['model'] ?? '');
                            if (!isset($seenKeys[$k])) {
                                $seenKeys[$k] = true;
                                $normalizedSuggestions[] = $catItem;
                            }
                        }
                    }

                    $out = [
                        'ok' => true,
                        'provider' => $res['provider'],
                        'model_name' => $res['model'],
                        'suggestions' => $normalizedSuggestions,
                        'isAppliance' => $isApp,
                        'isRubbish' => $isRub,
                    ];
                    Cache::put($cacheKey, $out, now()->addHours(12));
                    return $out;
                }
            }
        }

        if ($this->lastQuotaExceeded) {
            return [
                'ok' => false,
                'suggestions' => [],
                'isAppliance' => false,
                'isRubbish' => false,
                'quota_exceeded' => true,
                'error_code' => 'AI_QUOTA_EXCEEDED',
                'quota_message' => $this->quotaExceededMessage(),
                'reset_at' => $this->quotaResetAt(),
                'retry_after_seconds' => $this->quotaRetryAfterSeconds(),
                'eta_text' => $this->quotaEtaText(),
            ];
        }

        $fallbackSuggestions = $specLookup->searchSuggestions($brand, $model, $deviceTypeHint, $deeperSearch ? 6 : 5);
        if (!empty($fallbackSuggestions)) {
            $out = [
                'ok' => true,
                'provider' => 'gadget-spec-index',
                'model_name' => 'spec-catalog',
                'suggestions' => $fallbackSuggestions,
                'isAppliance' => false,
                'isRubbish' => false,
            ];
            if (!$deeperSearch) {
                Cache::put($cacheKey, $out, now()->addHours(12));
            }
            return $out;
        }

        return [
            'ok' => false,
            'suggestions' => [],
            'isAppliance' => false,
            'isRubbish' => false,
        ];
    }

    private function detectApplianceLocal(string $combined): bool
    {
        $text = strtolower($combined);
        foreach ([
            'refrigerator', 'fridge', 'washing machine', 'air conditioner',
            'microwave', 'oven', 'freezer', 'dishwasher', 'water heater', 'geyser',
        ] as $appWord) {
            if (str_contains($text, $appWord)) {
                return true;
            }
        }
        return false;
    }

    private function detectRubbishLocal(string $brand, string $model): bool
    {
        $combined = strtolower(trim($brand . ' ' . $model));
        if ($combined === '') {
            return false;
        }
        foreach (['asdfgh', 'qwerty', 'zxcvbn', 'rubbish', 'gibberish', 'nonsense'] as $mash) {
            if (str_contains($combined, $mash)) {
                return true;
            }
        }
        if (preg_match('/(.)\1{4,}/', str_replace(' ', '', $combined))) {
            return true;
        }

        $shorthandAllow = ['mbp', 'mba', 'xps', 'rtx', 'gtx', 'ssd', 'hdd', 'lcd', 'led', 'crt', 'ups', 'tv', 'pc', 'hp', 'lg', 'msi', 'rog', 'ps5', 'ps4', 's24', 's23', 'm1', 'm2', 'm3', 'm4', 'tuf', 'nvr', 'dvr'];
        $tokens = preg_split('/\s+/', trim($combined)) ?: [];
        foreach ($tokens as $tok) {
            $alpha = preg_replace('/[^a-z]/', '', $tok);
            if (strlen($alpha) >= 6 && !preg_match('/\d/', $tok) && !preg_match('/[aeiouy]/', $alpha) && !in_array($tok, $shorthandAllow, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Auto-classify Problem Category from Banglish, Bengali, or English text.
     */
    public function classifyIssueCategory(string $problem): array
    {
        $problem = trim($problem);
        if (mb_strlen($problem) < 5) {
            return ['ok' => false, 'issueCategory' => null, 'isNew' => false];
        }

        $normProblem = mb_strtolower((string) preg_replace('/\s+/', ' ', $problem));
        $cacheKey = 'meramot:ai:classify_issue:v1:' . sha1($normProblem);
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && !empty($cached['ok']) && !empty($cached['issueCategory'])) {
            $cached['cached'] = true;
            return $cached;
        }

        // 1. Try FastAPI microservice first when reachable
        $remote = $this->tryFastApiPost('/api/ai/classify-issue', ['problem' => $problem]);
        if (is_array($remote) && !empty($remote['ok']) && !empty($remote['issueCategory'])) {
            $out = [
                'ok' => true,
                'provider' => $remote['provider'] ?? 'fastapi',
                'model_name' => $remote['model_name'] ?? $this->modelName(),
                'issueCategory' => (string) $remote['issueCategory'],
                'isNew' => (bool) ($remote['isNew'] ?? false),
            ];
            Cache::put($cacheKey, $out, now()->addHours(12));
            return $out;
        }

        // 2. Direct Gemini 4 Helium HTTPS call
        if ($this->isConfigured()) {
            $systemPrompt = <<<PROMPT
You are an AI assistant for an electronics repair platform in Bangladesh.
The user's problem description may be in Pure English, Pure Bengali (Bangla), Banglish (Bengali written in Latin script), or a mix.
Common Banglish cues:
- "screen ta bhengeche" / "display e dag" -> Screen or display
- "charge hoy na" / "battery drain hoye jay" -> Battery or charging
- "garam hoye jay" / "hang kore" -> Performance or overheating
- "pani poreche" -> Water damage
- "awaz ashche na" / "sound nai" -> Speaker or microphone
- "camera kaj korche na" -> Camera issue
- "net dhore na" / "wifi lagte parchi na" -> Network or connectivity
- "keyboard er button kaj kore na" -> Keyboard or touchpad
- "data udhaar korte hobe" -> Data recovery
- "part change korte hobe" -> Parts replacement
- "software e problem" -> Software or OS

Classify into the BEST matching category from:
"Screen or display", "Battery or charging", "Keyboard or touchpad", "Performance or overheating", "Water damage", "Speaker or microphone", "Camera issue", "Software or OS", "Network or connectivity", "Data recovery", "Parts replacement", "Other".
If none fits cleanly, create a SHORT new 2-4 word Title Case category (e.g., "Hinge or body damage", "Port or connector", "Bluetooth issue") and set "isNew": true.
Respond ONLY with valid JSON: {"issueCategory": "...", "isNew": false}
PROMPT;

            $res = $this->callDirectGemini(
                $systemPrompt,
                [['role' => 'user', 'parts' => [['text' => "Problem description: {$problem}"]]]],
                true,
                0.1,
                128
            );
            if ($res) {
                $parsed = $this->decodeJson($res['text']);
                if (is_array($parsed) && !empty($parsed['issueCategory'])) {
                    $out = [
                        'ok' => true,
                        'provider' => $res['provider'],
                        'model_name' => $res['model'],
                        'issueCategory' => trim((string) $parsed['issueCategory']),
                        'isNew' => (bool) ($parsed['isNew'] ?? false),
                    ];
                    Cache::put($cacheKey, $out, now()->addHours(12));
                    return $out;
                }
            }
        }

        // 3. Deterministic Banglish + English keyword fallback
        $fallback = $this->localClassifyIssue($problem);
        if ($this->lastQuotaExceeded) {
            $fallback['quota_exceeded'] = true;
            $fallback['error_code'] = 'AI_QUOTA_EXCEEDED';
            $fallback['quota_message'] = $this->quotaExceededMessage();
            $fallback['reset_at'] = $this->quotaResetAt();
            $fallback['retry_after_seconds'] = $this->quotaRetryAfterSeconds();
            $fallback['eta_text'] = $this->quotaEtaText();
        }
        return $fallback;
    }

    /**
     * Suggest new shop services for a vendor based on specialties and existing catalog.
     */
    public function suggestVendorServices(array $specialties, array $existingServiceNames): array
    {
        $specialties = array_values(array_filter(array_map('strval', $specialties)));
        $existingServiceNames = array_values(array_filter(array_map('strval', $existingServiceNames)));

        // 1. Try FastAPI microservice first when reachable
        $remote = $this->tryFastApiPost('/api/ai/suggest-vendor-services', [
            'specialties' => $specialties,
            'existingServiceNames' => $existingServiceNames,
        ]);
        if (is_array($remote) && !empty($remote['ok']) && !empty($remote['suggestions'])) {
            return [
                'ok' => true,
                'provider' => $remote['provider'] ?? 'fastapi',
                'model_name' => $remote['model_name'] ?? $this->modelName(),
                'suggestions' => array_values((array) $remote['suggestions']),
            ];
        }

        // 2. Direct Gemini 4 Helium HTTPS call
        if ($this->isConfigured()) {
            $systemPrompt = <<<PROMPT
You are a business advisor for verified electronics repair workshops in Bangladesh.
Based on the shop's specialties and existing services, suggest 3 to 5 new, relevant, high-demand repair services they do NOT already offer.
Respond ONLY with valid JSON matching:
{
  "suggestions": [
    {
      "suggestedName": "Professional Service Title",
      "deviceType": "Mobile Phone",
      "issueCategory": "Screen or display",
      "suggestedDesc": "Concise 1-sentence description for customers.",
      "suggestedPrice": 2500
    }
  ]
}
PROMPT;

            $specsStr = !empty($specialties) ? implode(', ', $specialties) : 'General Electronics Repair';
            $existingStr = !empty($existingServiceNames) ? implode(', ', $existingServiceNames) : 'None';

            $res = $this->callDirectGemini(
                $systemPrompt,
                [['role' => 'user', 'parts' => [['text' => "Specialties: {$specsStr}\nExisting Services: {$existingStr}"]]]],
                true,
                0.7,
                800
            );
            if ($res) {
                $parsed = $this->decodeJson($res['text']);
                if (is_array($parsed) && !empty($parsed['suggestions']) && is_array($parsed['suggestions'])) {
                    return [
                        'ok' => true,
                        'provider' => $res['provider'],
                        'model_name' => $res['model'],
                        'suggestions' => array_values($parsed['suggestions']),
                    ];
                }
            }
        }

        // 3. Fallback to curated ServiceSuggestionCatalog filtered against existing names
        $existingLower = array_map(fn ($s) => mb_strtolower(trim($s)), $existingServiceNames);
        $catalogItems = ServiceSuggestionCatalog::forTags($specialties);
        $suggestions = [];
        foreach ($catalogItems as $item) {
            $name = trim((string) ($item['name'] ?? ''));
            if ($name === '' || in_array(mb_strtolower($name), $existingLower, true)) {
                continue;
            }
            $suggestions[] = [
                'suggestedName' => $name,
                'deviceType' => $this->inferDeviceTypeFromName($name),
                'issueCategory' => $this->inferCategoryFromName($name),
                'suggestedDesc' => "Verified bench service for {$name} with pre-repair diagnostics.",
                'suggestedPrice' => (float) ($item['suggested_price'] ?? 1500),
            ];
            if (count($suggestions) >= 5) {
                break;
            }
        }

        $resOut = [
            'ok' => !empty($suggestions),
            'provider' => 'catalog-fallback',
            'model_name' => 'meramot-service-catalog',
            'suggestions' => $suggestions,
        ];
        if ($this->lastQuotaExceeded) {
            $resOut['quota_exceeded'] = true;
            $resOut['error_code'] = 'AI_QUOTA_EXCEEDED';
            $resOut['quota_message'] = $this->quotaExceededMessage();
            $resOut['reset_at'] = $this->quotaResetAt();
            $resOut['retry_after_seconds'] = $this->quotaRetryAfterSeconds();
            $resOut['eta_text'] = $this->quotaEtaText();
        }
        return $resOut;
    }

    /**
     * Try reaching the FastAPI AI microservice over HTTP without throwing.
     */
    private function tryFastApiPost(string $path, array $payload): ?array
    {
        $baseUrl = rtrim((string) config('services.ai_microservice.url', 'http://127.0.0.1:5000'), '/');
        if ($baseUrl === '') {
            return null;
        }

        if (app()->environment('testing')) {
            // In PHPUnit, avoid real TCP waits on closed localhost ports unless a matching Http::fake stub exists
            $factory = Http::getFacadeRoot();
            $hasMatchingStub = \Closure::bind(function () use ($baseUrl, $path) {
                if (!$this->recording) {
                    return false;
                }
                foreach ($this->stubCallbacks as $pattern => $cb) {
                    if (!is_string($pattern)) {
                        continue;
                    }
                    $patStr = trim($pattern);
                    if ($patStr !== '' && ($patStr === '*' || str_contains($patStr, 'api/ai') || (trim($patStr, '*') !== '' && str_contains($baseUrl . $path, trim($patStr, '*'))))) {
                        return true;
                    }
                }
                return false;
            }, $factory, \Illuminate\Http\Client\Factory::class)();

            if (!$hasMatchingStub) {
                return null;
            }
        }

        $timeout = (float) config('services.ai_microservice.timeout', 14.0);

        try {
            $resp = Http::timeout($timeout)->acceptJson()->post($baseUrl . $path, $payload);
            if ($resp->successful() && is_array($resp->json())) {
                return $resp->json();
            }
        } catch (\Throwable $e) {
            // Fall through quietly to direct Gemini Helium HTTPS API
        }

        return null;
    }

    private function decodeJson(string $raw): ?array
    {
        $clean = trim($raw);
        $clean = preg_replace('/^```(?:json)?\s*/i', '', $clean) ?? $clean;
        $clean = preg_replace('/\s*```$/', '', $clean) ?? $clean;
        $decoded = json_decode(trim($clean), true);
        return is_array($decoded) ? $decoded : null;
    }

    private function localClassifyIssue(string $problem): array
    {
        $text = mb_strtolower($problem);
        $map = [
            'Water damage' => ['water', 'liquid', 'spill', 'pani', 'rain', 'tea', 'coffee', 'wet', 'corrosion'],
            'Screen or display' => ['screen', 'display', 'bhengeche', 'bhenge', 'venge', 'bhanga', 'fete', 'broken', 'shatter', 'ভেঙে', 'ভাঙা', 'ফেটে', 'dag', 'crack', 'flicker', 'touch', 'oled', 'lcd', 'green line'],
            'Battery or charging' => ['battery', 'charge', 'charging', 'drain', 'swollen', 'bulge', 'port', 'type-c', 'lightning'],
            'Performance or overheating' => ['garam', 'overheat', 'hot', 'fan', 'hang', 'slow', 'lag', 'throttl', 'shut down'],
            'Keyboard or touchpad' => ['keyboard', 'key', 'button', 'trackpad', 'touchpad', 'typing'],
            'Speaker or microphone' => ['speaker', 'mic', 'sound', 'audio', 'awaz', 'voice', 'earpiece'],
            'Camera issue' => ['camera', 'lens', 'blur', 'focus', 'face id'],
            'Network or connectivity' => ['wifi', 'network', 'bluetooth', 'signal', 'sim', '5g', '4g'],
            'Data recovery' => ['data', 'udhaar', 'file', 'lost', 'recover', 'hard drive', 'ssd'],
            'Software or OS' => ['software', 'os', 'windows', 'macos', 'update', 'bios', 'bootloop', 'stuck on logo'],
            'Parts replacement' => ['part change', 'hinge', 'body', 'back glass', 'housing', 'replace'],
        ];

        foreach ($map as $category => $keywords) {
            foreach ($keywords as $kw) {
                if (preg_match('/[\x{0980}-\x{09FF}]/u', $kw) === 1) {
                    if (str_contains($text, $kw)) {
                        return [
                            'ok' => true,
                            'provider' => 'heuristic-classifier',
                            'issueCategory' => $category,
                            'isNew' => false,
                        ];
                    }
                } elseif (preg_match('/\b' . preg_quote($kw, '/') . '/iu', $text) === 1) {
                    return [
                        'ok' => true,
                        'provider' => 'heuristic-classifier',
                        'issueCategory' => $category,
                        'isNew' => false,
                    ];
                }
            }
        }

        return ['ok' => false, 'issueCategory' => null, 'isNew' => false];
    }

    private function inferDeviceTypeFromName(string $name): string
    {
        $lower = strtolower($name);
        return match (true) {
            str_contains($lower, 'smartphone') || str_contains($lower, 'iphone') || str_contains($lower, 'phone') => 'Mobile Phone',
            str_contains($lower, 'laptop') || str_contains($lower, 'macbook') || str_contains($lower, 'ssd') || str_contains($lower, 'thermal') => 'Laptop',
            str_contains($lower, 'desktop') || str_contains($lower, 'psu') => 'Desktop',
            str_contains($lower, 'tablet') || str_contains($lower, 'ipad') => 'Tablet',
            str_contains($lower, 'watch') => 'Smartwatch',
            str_contains($lower, 'console') || str_contains($lower, 'hdmi') || str_contains($lower, 'controller') => 'Game Console',
            str_contains($lower, 'tv') => 'Smart TV',
            str_contains($lower, 'printer') => 'Printer',
            str_contains($lower, 'camera') => 'Camera',
            str_contains($lower, 'drone') => 'Drone',
            default => 'Laptop',
        };
    }

    private function inferCategoryFromName(string $name): string
    {
        $lower = strtolower($name);
        return match (true) {
            str_contains($lower, 'screen') || str_contains($lower, 'display') || str_contains($lower, 'glass') => 'Screen or display',
            str_contains($lower, 'battery') || str_contains($lower, 'charg') || str_contains($lower, 'ic') => 'Battery or charging',
            str_contains($lower, 'keyboard') || str_contains($lower, 'trackpad') => 'Keyboard or touchpad',
            str_contains($lower, 'thermal') || str_contains($lower, 'cool') || str_contains($lower, 'ssd') || str_contains($lower, 'ram') => 'Performance or overheating',
            str_contains($lower, 'speaker') || str_contains($lower, 'audio') || str_contains($lower, 'jack') => 'Speaker or microphone',
            str_contains($lower, 'camera') || str_contains($lower, 'lens') => 'Camera issue',
            str_contains($lower, 'os ') || str_contains($lower, 'driver') => 'Software or OS',
            default => 'Parts replacement',
        };
    }
}
