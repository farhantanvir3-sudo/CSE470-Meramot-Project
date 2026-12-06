<?php

namespace App\Http\Controllers;

use App\Models\AIChatMessage;
use App\Models\AIChatSession;
use App\Services\GeminiHydrogenService;
use App\Services\MistriShopRecommenderService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;

/**
 * ============================================================================
 * FEATURE R10: Mistri AI Repair Diagnostic Consultant
 * ============================================================================
 */
class AIChatController extends Controller
{
    private const DEFAULT_GREETING = "Describe your device and the issue you're facing — English, Bengali, or Banglish are all supported. I can help identify the likely fault, suggest verified workshops nearby, and draft a repair request when you're ready.";

    public function __construct(
        private readonly GeminiHydrogenService $gemini,
        private readonly MistriShopRecommenderService $shopRecommender
    ) {
    }

    /**
     * Show AI Diagnostic Consultant interface.
     * Route: GET /ai-consultant/chat
     */
    public function index()
    {
        return view('ai-consultant.chat');
    }

    /**
     * List saved AI chat sessions for the authenticated user.
     * Route: GET /ai-consultant/sessions
     */
    public function sessions(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $sessions = AIChatSession::where('user_id', $user->id)
            ->with(['messages' => fn ($q) => $q->orderBy('created_at')->orderBy('id')])
            ->orderByDesc('updated_at')
            ->get();

        return response()->json(
            $sessions->map(fn (AIChatSession $session) => [
                'id' => (int) $session->id,
                'title' => (string) $session->title,
                'device_category' => (string) ($session->device_category ?? 'Auto'),
                'messages' => $session->messages->map(function (AIChatMessage $msg) {
                    $text = (string) $msg->text;
                    if (
                        str_contains($text, 'powered by Gemini Hydrogen')
                        || str_contains($text, 'Tell me your device model and what’s wrong with it')
                        || str_contains($text, "Tell me your device model and what's wrong with it")
                    ) {
                        $text = self::DEFAULT_GREETING;
                    }
                    return [
                        'role' => (string) $msg->role,
                        'text' => $text,
                    ];
                })->values(),
            ])->values()
        );
    }

    /**
     * Create a new persistent AI chat session for the authenticated user.
     * Route: POST /ai-consultant/sessions
     */
    public function createSession(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $validated = $request->validate([
            'title' => 'nullable|string|max:120',
            'device_category' => 'nullable|string|max:80',
        ]);

        $session = AIChatSession::create([
            'user_id' => $user->id,
            'title' => trim((string) ($validated['title'] ?? 'New Chat')) ?: 'New Chat',
            'device_category' => trim((string) ($validated['device_category'] ?? 'Auto')) ?: 'Auto',
        ]);

        return response()->json([
            'id' => (int) $session->id,
            'title' => (string) $session->title,
            'device_category' => (string) $session->device_category,
            'messages' => [],
        ], 201);
    }

    /**
     * Delete a persisted AI chat session belonging to the authenticated user.
     * Route: DELETE /ai-consultant/sessions/{sessionId}
     */
    public function deleteSession(Request $request, int $sessionId)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        AIChatSession::where('id', $sessionId)
            ->where('user_id', $user->id)
            ->delete();

        return response()->json(['ok' => true, 'message' => 'Chat deleted']);
    }

    /**
     * Send message to Python FastAPI AI microservice with direct Gemini 4 Hydrogen HTTPS fallback.
     * Route: POST /api/ai-consultant/message
     */
    public function sendMessage(Request $request)
    {
        $validated = $request->validate([
            'device_category' => 'required|string',
            'user_message' => 'required|string',
            'history' => 'nullable|array|max:30',
            'session_id' => 'nullable|integer',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'city' => 'nullable|string|max:80',
            'area' => 'nullable|string|max:80',
        ]);

        $aiUrl = rtrim((string) config('services.ai_microservice.url', 'http://127.0.0.1:5000'), '/');
        $history = is_array($validated['history'] ?? null) ? $validated['history'] : [];

        // Combine prior user turns + latest message to detect issue & match real DB workshops
        $userTurnsText = [];
        foreach ($history as $turn) {
            if (is_array($turn) && strtolower((string) ($turn['role'] ?? 'user')) === 'user' && !empty($turn['text'])) {
                $userTurnsText[] = trim((string) $turn['text']);
            }
        }
        $userTurnsText[] = trim((string) $validated['user_message']);
        $combinedUserText = implode("\n", array_filter(array_unique($userTurnsText)));
        $requestedCategory = trim((string) $validated['device_category']);
        $inferredCategory = $this->gemini->inferDeviceCategoryFromText($combinedUserText);
        $isAutoRequest = $requestedCategory === '' || strcasecmp($requestedCategory, 'Auto') === 0;
        $effectiveCategory = $isAutoRequest ? ($inferredCategory ?? 'Auto') : $requestedCategory;
        $inferredIssue = $this->gemini->inferIssueCategoryQuick($combinedUserText) ?: 'Other';

        $authUser = $request->user();
        $userLat = isset($validated['latitude'])
            ? (float) $validated['latitude']
            : ($authUser && $authUser->latitude !== null ? (float) $authUser->latitude : null);
        $userLng = isset($validated['longitude'])
            ? (float) $validated['longitude']
            : ($authUser && $authUser->longitude !== null ? (float) $authUser->longitude : null);
        $userCity = $validated['city'] ?? ($authUser?->city ?? null);
        $userArea = $validated['area'] ?? ($authUser?->area ?? null);

        $recommendedShops = $this->shopRecommender->recommend(
            $effectiveCategory === 'Auto' ? 'Other' : $effectiveCategory,
            $inferredIssue,
            $combinedUserText,
            $userLat,
            $userLng,
            $userArea ? (string) $userArea : null,
            $userCity ? (string) $userCity : null,
            3
        );

        $payload = null;
        $upstreamStatus = null;
        $connectionError = null;
        $quotaExceeded = false;
        $quotaMessage = null;
        $repairDraft = null;

        if ($aiUrl !== '') {
            try {
                $postData = [
                    'device_category' => $isAutoRequest ? ($inferredCategory ?? 'Auto') : $validated['device_category'],
                    'user_message' => $validated['user_message'],
                ];
                if (!empty($history)) {
                    $postData['history'] = $history;
                }

                $response = Http::timeout((float) config('services.ai_microservice.timeout', 14.0))
                    ->post("{$aiUrl}/api/ai/chat", $postData);

                if ($response->successful()) {
                    $payload = $response->json();
                    if (!empty($payload['quota_exceeded'])) {
                        $quotaExceeded = true;
                        $quotaMessage = $payload['quota_message'] ?? null;
                        $this->gemini->markQuotaOfflineFromExternal(
                            $payload['reset_at'] ?? null,
                            isset($payload['retry_after_seconds']) ? (int) $payload['retry_after_seconds'] : null,
                            (string) ($payload['quota_reason'] ?? 'daily_quota')
                        );
                        $payload = null;
                    }
                } else {
                    $upstreamStatus = $response->status();
                    if ($upstreamStatus === 429) {
                        $quotaExceeded = true;
                        $jsonErr = $response->json();
                        $quotaMessage = is_array($jsonErr) ? ($jsonErr['quota_message'] ?? $jsonErr['detail'] ?? null) : null;
                        $this->gemini->markQuotaOfflineFromExternal(
                            is_array($jsonErr) ? ($jsonErr['reset_at'] ?? null) : null,
                            is_array($jsonErr) && isset($jsonErr['retry_after_seconds']) ? (int) $jsonErr['retry_after_seconds'] : null,
                            is_array($jsonErr) ? (string) ($jsonErr['quota_reason'] ?? 'daily_quota') : 'daily_quota'
                        );
                    }
                }
            } catch (\Throwable $e) {
                $connectionError = $e->getMessage();
            }
        }

        // Direct Gemini 4 Hydrogen HTTPS call when FastAPI is unavailable/unconfigured
        if (!is_array($payload) && !$quotaExceeded && $this->gemini->isConfigured()) {
            $direct = $this->gemini->chat(
                $effectiveCategory,
                (string) $validated['user_message'],
                $history,
                $recommendedShops
            );
            if (!empty($direct['quota_exceeded'])) {
                $quotaExceeded = true;
                $quotaMessage = $direct['quota_message'] ?? $this->gemini->quotaExceededMessage();
            } elseif (is_array($direct) && !empty($direct['reply'])) {
                $repairDraft = $direct['repair_draft'] ?? null;
                $payload = [
                    'status' => 'success',
                    'provider' => $direct['provider'],
                    'model_name' => $direct['model'],
                    'reply' => $direct['reply'],
                ];
            }
        }

        if ($quotaExceeded) {
            $aiStatus = $this->gemini->getAiStatus();
            $resetAt = $aiStatus['reset_at'] ?? $this->gemini->quotaResetAt();
            $retrySecs = $aiStatus['retry_after_seconds'] ?? $this->gemini->quotaRetryAfterSeconds();
            $etaText = $aiStatus['eta_text'] ?? $this->gemini->quotaEtaText();
            $msg = $quotaMessage ?: ($this->gemini->quotaExceededMessage() ?: 'Daily AI quota limit reached (HTTP 429) on Google Gemini Free Tier.');

            return response()->json([
                'status' => 'error',
                'error_code' => 'AI_QUOTA_EXCEEDED',
                'quota_exceeded' => true,
                'quota_message' => $msg,
                'reply' => $this->gemini->randomOfflineChatReply($etaText),
                'reset_at' => $resetAt,
                'retry_after_seconds' => $retrySecs,
                'eta_text' => $etaText,
                'ai_status' => $aiStatus,
            ], 429);
        }

        if (is_array($payload)) {
            if (!empty($payload['reply'])) {
                [$cleanReply, $parsedDraft] = $this->gemini->extractRepairDraftFromReply(
                    (string) $payload['reply'],
                    $effectiveCategory
                );
                $payload['reply'] = $cleanReply;
                if ($repairDraft === null && $parsedDraft !== null) {
                    $repairDraft = $parsedDraft;
                }
            }

            if ($repairDraft === null) {
                $repairDraft = $this->gemini->buildFallbackRepairDraft(
                    $effectiveCategory,
                    $combinedUserText,
                    $inferredIssue
                );
            }

            $detectedCategory = null;
            if (!empty($repairDraft['device_type'])) {
                $mappedFromDraft = $this->gemini->mapDeviceTypeToChatCategory((string) $repairDraft['device_type']);
                if ($mappedFromDraft !== 'Auto') {
                    $detectedCategory = $mappedFromDraft;
                }
            }
            if ($detectedCategory === null && $inferredCategory !== null) {
                $detectedCategory = $inferredCategory;
            }
            if ($detectedCategory === null && strcasecmp($effectiveCategory, 'Auto') !== 0) {
                $detectedCategory = $effectiveCategory;
            }

            $payload['recommended_shops'] = $recommendedShops;
            $payload['repair_draft'] = $repairDraft;
            $payload['detected_device_category'] = $detectedCategory;

            $sessionMeta = $this->persistAuthenticatedTurn(
                $validated['session_id'] ?? null,
                $detectedCategory ?: $effectiveCategory,
                (string) $validated['user_message'],
                (string) ($payload['reply'] ?? '')
            );

            if ($sessionMeta) {
                $payload['session_id'] = $sessionMeta['id'];
                $payload['session_title'] = $sessionMeta['title'];
            }

            return response()->json($payload);
        }

        if ($connectionError !== null) {
            return response()->json([
                'status' => 'error',
                'reply' => 'AI Service unavailable: ' . $connectionError,
            ], 503);
        }

        return response()->json([
            'status' => 'error',
            'reply' => 'Our AI consultant is temporarily busy. Please create a direct repair request.',
        ], $upstreamStatus ? 500 : 500);
    }

    /**
     * Save user & assistant messages into `ai_chat_sessions` / `ai_chat_messages`.
     */
    private function persistAuthenticatedTurn(
        ?int $requestedSessionId,
        string $deviceCategory,
        string $userMessage,
        string $assistantReply
    ): ?array {
        if (!Auth::check()) {
            return null;
        }

        $userId = (int) Auth::id();
        $session = null;

        if ($requestedSessionId) {
            $session = AIChatSession::where('id', $requestedSessionId)
                ->where('user_id', $userId)
                ->first();
        }

        if (!$session) {
            $sessionTitle = strcasecmp($deviceCategory, 'Auto') === 0
                ? 'Repair Diagnostic'
                : ($deviceCategory . ' Hardware Diagnostic');
            $session = AIChatSession::firstOrCreate(
                [
                    'user_id' => $userId,
                    'device_category' => $deviceCategory,
                    'title' => $sessionTitle,
                ]
            );
        }

        AIChatMessage::create([
            'ai_chat_session_id' => $session->id,
            'role' => 'user',
            'text' => $userMessage,
        ]);

        if (trim($assistantReply) !== '') {
            AIChatMessage::create([
                'ai_chat_session_id' => $session->id,
                'role' => 'assistant',
                'text' => $assistantReply,
            ]);
        }

        $updates = [];
        if (strcasecmp((string) $session->device_category, 'Auto') === 0 && strcasecmp($deviceCategory, 'Auto') !== 0) {
            $updates['device_category'] = $deviceCategory;
        }
        $cleanTitle = trim($userMessage);
        if (in_array($session->title, ['New Chat', 'General Support'], true) && $cleanTitle !== '') {
            $updates['title'] = mb_strlen($cleanTitle) > 38 ? mb_substr($cleanTitle, 0, 38) . '...' : $cleanTitle;
        }
        if (!empty($updates)) {
            $session->update($updates);
        } else {
            $session->touch();
        }

        return [
            'id' => (int) $session->id,
            'title' => (string) $session->title,
        ];
    }
}
