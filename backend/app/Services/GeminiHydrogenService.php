<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * ============================================================================
 * Unified In-Platform AI Gateway: Google Gemini 4 Hydrogen (`gemini-4-hydrogen`)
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
 *   - Falls back directly to Google Gemini 4 Hydrogen REST API over HTTPS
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

    public function isConfigured(): bool
    {
        $key = trim((string) config('services.gemini.api_key', ''));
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

    public function wasQuotaExceeded(): bool
    {
        return $this->lastQuotaExceeded;
    }

    public function quotaExceededMessage(): string
    {
        return $this->lastQuotaMessage
            ?: 'Daily Gemini AI API quota has been reached (HTTP 429). Free-tier quotas reset daily at midnight Pacific Time (2:00 PM BDT). You can check Google AI Studio Rate Limits or continue using Meramot core booking features manually.';
    }

    public function modelName(): string
    {
        return trim((string) config('services.gemini.model', 'gemini-4-hydrogen')) ?: 'gemini-4-hydrogen';
    }

    private const PRIMARY_COOLDOWN_CACHE_KEY = 'meramot:ai:primary_cooldown:v1';

    /**
     * Call Google Gemini REST API (`gemini-4-hydrogen` primary, `gemini-3.5-flash-lite` fallback)
     * with `thinkingLevel=low`, per-feature `maxOutputTokens`, and a cooldown circuit breaker.
     *
     * @return array{text: string, model: string, provider: string}|null
     */
    public function callDirectGemini(
        string $systemPrompt,
        array $contents,
        bool $expectJson = false,
        ?float $temperature = null,
        ?int $maxOutputTokens = null
    ): ?array {
        $this->lastQuotaExceeded = false;
        $this->lastQuotaMessage = null;

        if (!$this->isConfigured()) {
            return null;
        }

        $apiKey = trim((string) config('services.gemini.api_key'));
        $primary = $this->modelName();
        $fallback = trim((string) config('services.gemini.fallback_model', 'gemini-3.5-flash-lite'));
        $apiVersion = trim((string) config('services.gemini.api_version', 'v1beta')) ?: 'v1beta';
        $thinkingLevel = strtolower(trim((string) config('services.gemini.thinking_level', 'low')));
        if (!in_array($thinkingLevel, ['low', 'medium', 'high', 'xhigh'], true)) {
            $thinkingLevel = 'low';
        }
        $timeout = max(3.0, (float) config('services.gemini.timeout', 7.0));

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

        $sawQuota = false;

        foreach ($candidates as $modelName) {
            $isGen4 = str_starts_with(strtolower($modelName), 'gemini-4');

            $genConfig = [];
            if ($isGen4) {
                // Gemini 4 Hydrogen supports thinkingConfig.thinkingLevel (never send thinking_budget!)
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
            $attemptTimeout = $isGen4 ? min($timeout, 6.5) : max($timeout, 10.0);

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
                            if (is_array($part) && !empty($part['text'])) {
                                $text .= (string) $part['text'];
                            }
                        }
                    }
                    $text = trim($text);
                    if ($text !== '') {
                        return [
                            'text' => $text,
                            'model' => $modelName,
                            'provider' => 'gemini-hydrogen',
                        ];
                    }
                }

                $status = $response->status();
                $rawBody = strtolower((string) $response->body());
                $isQuotaError = $status === 429
                    || str_contains($rawBody, 'resource_exhausted')
                    || str_contains($rawBody, 'quota exceeded')
                    || str_contains($rawBody, 'rate limit');

                if ($isQuotaError) {
                    $sawQuota = true;
                    if ($useCircuitBreaker && $modelName === $primary) {
                        Cache::put(self::PRIMARY_COOLDOWN_CACHE_KEY, 'quota', now()->addSeconds(180));
                    }
                } elseif ($useCircuitBreaker && $modelName === $primary && ($status === 503 || $status === 404)) {
                    Cache::put(self::PRIMARY_COOLDOWN_CACHE_KEY, 'unavailable', now()->addSeconds(90));
                }

                // Retry with fallback model if 400/404/429 or model unavailable
                Log::warning("[GeminiHydrogenService] Gemini API returned status {$status} for {$modelName}");
            } catch (\Throwable $e) {
                if ($useCircuitBreaker && $modelName === $primary) {
                    Cache::put(self::PRIMARY_COOLDOWN_CACHE_KEY, 'unavailable', now()->addSeconds(90));
                }
                Log::warning("[GeminiHydrogenService] Request error on {$modelName}: " . $e->getMessage());
            }
        }

        if ($sawQuota || ($cooldownReason === 'quota' && $sawQuota)) {
            $this->lastQuotaExceeded = true;
            $this->lastQuotaMessage = $this->quotaExceededMessage();
        }

        return null;
    }

    /**
     * Multi-turn AI Diagnostic Chat (Feature R10).
     *
     * @param array<int, array{role: string, text: string}> $history
     * @return array{reply: string, model: string, provider: string}|null
     */
    public function chat(string $deviceCategory, string $userMessage, array $history = []): ?array
    {
        if (!$this->isChatEnabled()) {
            return [
                'reply' => 'AI chat is currently disabled.',
                'model' => $this->modelName(),
                'provider' => 'disabled',
            ];
        }

        $systemPrompt = <<<PROMPT
You are Meramot AI, a repair assistant for a Bangladesh-based electronics repair platform.

Your job:
- Help users describe device issues clearly
- Suggest likely causes in simple language
- Suggest safe next steps
- Recommend when the user should stop using the device
- Encourage booking a repair request when appropriate

Rules:
- Do not claim certainty when diagnosis is uncertain
- Do not give dangerous repair instructions
- If there is smoke, sparks, swelling battery, burning smell, or electric shock risk, tell the user to stop using the device immediately
- Keep replies concise, practical, and user-friendly
- Do not use Markdown headings (#) or backticks
- Structure helpful replies clearly using numbered sections:
  1. **Likely issue:** [short description of issue]
  2. **What you can try now:**
  - [safe step bullet list]
  3. **When to seek repair:** [when to post a Repair Request on Meramot]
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

        $trimmedMsg = trim($userMessage);
        $lastTurn = !empty($contents) ? $contents[count($contents) - 1] : null;
        if (!$lastTurn || $lastTurn['role'] !== 'user' || ($lastTurn['parts'][0]['text'] ?? '') !== $trimmedMsg) {
            $contents[] = [
                'role' => 'user',
                'parts' => [['text' => "[Device Category: {$deviceCategory}]\n{$trimmedMsg}"]],
            ];
        }

        $res = $this->callDirectGemini($systemPrompt, $contents, false, 0.4, 420);
        if (!$res) {
            if ($this->lastQuotaExceeded) {
                return [
                    'ok' => false,
                    'quota_exceeded' => true,
                    'quota_message' => $this->quotaExceededMessage(),
                    'reply' => null,
                ];
            }
            return null;
        }

        return [
            'ok' => true,
            'reply' => $res['text'],
            'model' => $res['model'],
            'provider' => $res['provider'],
        ];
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
            360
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
    public function suggestDeviceModel(string $brand, string $model, bool $deeperSearch = false): array
    {
        $brand = trim($brand);
        $model = trim($model);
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
        $cacheKey = 'meramot:ai:suggest_model:v2:' . sha1($normBrand . '|' . $normModel . '|' . ($deeperSearch ? '1' : '0'));

        if (!$deeperSearch) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && !empty($cached['ok'])) {
                $cached['cached'] = true;
                return $cached;
            }
        }

        // 1. Try FastAPI microservice first when reachable
        $remote = $this->tryFastApiPost('/api/ai/suggest-model', [
            'brand' => $brand,
            'model' => $model,
            'deeperSearch' => $deeperSearch,
        ]);
        if (is_array($remote) && (!empty($remote['ok']) || !empty($remote['quota_exceeded']))) {
            $out = [
                'ok' => !empty($remote['ok']),
                'provider' => $remote['provider'] ?? 'fastapi',
                'model_name' => $remote['model_name'] ?? $this->modelName(),
                'suggestions' => array_values((array) ($remote['suggestions'] ?? [])),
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

        // 2. Direct Gemini 4 Hydrogen HTTPS call (compact prompt + low token cap)
        if ($this->isConfigured()) {
            $maxItems = $deeperSearch ? 5 : 3;
            $deeperGuidance = $deeperSearch
                ? 'Prior matches rejected: search deeper for phonetic/swapped typos, missing spaces, older/discontinued & regional variants.'
                : 'Identify exact commercial device quickly; fix typos/shorthand aggressively.';

            $systemPrompt = <<<PROMPT
Identify an electronics repair device from Brand+Model (user may put both in one field). {$deeperGuidance}
Brand typos: Samsang/Samsi=Samsung, Aple=Apple, Huwei=Huawei, Xaomi=Xiaomi, Lnovo=Lenovo, Opop=Oppo, Assu=Asus, Del=Dell, Tosiba=Toshiba, Raelme=Realme, Onne Plus=OnePlus, Sont=Sony, Noka=Nokia, Panasnic=Panasonic.
Shorthand/typos: tabe=Tab E, macbok/mbp=MacBook Pro, mba=MacBook Air, ip15pm=iPhone 15 Pro Max, s24u=Galaxy S24 Ultra, rn13=Redmi Note 13, thinkpd/tpad=ThinkPad, surfce=Surface, swch=Switch, airpd=AirPods, rog g14=ROG Zephyrus G14, 840 g8=EliteBook 840 G8.
Heavy home appliance (fridge/washer/AC/microwave/oven) => "isAppliance":true. Gibberish => "isRubbish":true.
Return strict JSON {"isAppliance":bool,"isRubbish":bool,"suggestions":[up to {$maxItems} items]}.
Each item:
- "brand": corrected brand
- "model": FULL variant name w/ size, CPU/chip, RAM/storage, panel, "(Year)" (e.g. "MacBook Pro 14 M3 Pro 18GB 512GB Mini-LED (2023)")
- "deviceType": Laptop, Desktop, Mobile Phone, Tablet, Smartwatch, Fitness Tracker, Headphones/Earbuds, Smart TV, Monitor, Speaker, Printer, Scanner, Camera, Action Camera, Game Console, VR Headset, Router/Modem, Drone, Projector, Power Bank, UPS, E-Reader, External Storage, Keyboard, Streaming Device, Dash Cam, GPS Device, Smart Home Device, or concise Title Case category
- "specs": "[Category] • [Year] • [Key Spec]"
PROMPT;

            $res = $this->callDirectGemini(
                $systemPrompt,
                [['role' => 'user', 'parts' => [['text' => "Brand: {$brand}\nModel: {$model}"]]]],
                true,
                $deeperSearch ? 0.55 : 0.15,
                $deeperSearch ? 420 : 260
            );
            if ($res) {
                $parsed = $this->decodeJson($res['text']);
                if (is_array($parsed)) {
                    $out = [
                        'ok' => true,
                        'provider' => $res['provider'],
                        'model_name' => $res['model'],
                        'suggestions' => array_values((array) ($parsed['suggestions'] ?? [])),
                        'isAppliance' => (bool) ($parsed['isAppliance'] ?? false),
                        'isRubbish' => (bool) ($parsed['isRubbish'] ?? false),
                    ];
                    Cache::put($cacheKey, $out, now()->addHours(12));
                    return $out;
                }
            }
        }

        $resOut = [
            'ok' => false,
            'suggestions' => [],
            'isAppliance' => false,
            'isRubbish' => false,
        ];
        if ($this->lastQuotaExceeded) {
            $resOut['quota_exceeded'] = true;
            $resOut['error_code'] = 'AI_QUOTA_EXCEEDED';
            $resOut['quota_message'] = $this->quotaExceededMessage();
        }
        return $resOut;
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

        $shorthandAllow = ['mbp', 'mba', 'xps', 'rtx', 'gtx', 'ssd', 'hdd', 'lcd', 'led', 'crt', 'ups', 'tv', 'pc', 'hp', 'lg', 'msi', 'rog', 'ps5', 'ps4', 's24', 's23', 'm1', 'm2', 'm3', 'm4'];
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

        // 2. Direct Gemini 4 Hydrogen HTTPS call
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
                64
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

        // 2. Direct Gemini 4 Hydrogen HTTPS call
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
                450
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
            // Fall through quietly to direct Gemini Hydrogen HTTPS API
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
            'Screen or display' => ['screen', 'display', 'bhengeche', 'dag', 'crack', 'flicker', 'touch', 'oled', 'lcd', 'green line'],
            'Battery or charging' => ['battery', 'charge', 'charging', 'drain', 'swollen', 'bulge', 'port', 'type-c', 'lightning'],
            'Performance or overheating' => ['garam', 'overheat', 'hot', 'fan', 'hang', 'slow', 'lag', 'throttl', 'shut down'],
            'Keyboard or touchpad' => ['keyboard', 'key', 'button', 'trackpad', 'touchpad', 'typing'],
            'Speaker or microphone' => ['speaker', 'mic', 'sound', 'audio', 'awaz', 'voice', 'earpiece'],
            'Camera issue' => ['camera', 'lens', 'blur', 'focus', 'face id'],
            'Network or connectivity' => ['wifi', 'net ', 'network', 'bluetooth', 'signal', 'sim ', '5g', '4g'],
            'Data recovery' => ['data', 'udhaar', 'file', 'lost', 'recover', 'hard drive', 'ssd'],
            'Software or OS' => ['software', 'os', 'windows', 'macos', 'update', 'bios', 'bootloop', 'stuck on logo'],
            'Parts replacement' => ['part change', 'hinge', 'body', 'back glass', 'housing', 'replace'],
        ];

        foreach ($map as $category => $keywords) {
            foreach ($keywords as $kw) {
                if (str_contains($text, $kw)) {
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
