<?php

namespace App\Http\Controllers;

use App\Models\AIChatMessage;
use App\Models\AIChatSession;
use App\Services\GeminiHydrogenService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;

/**
 * ============================================================================
 * FEATURE R10: AI-Powered Repair Diagnostic Conversational Consultant
 * ============================================================================
 * Assigned Member: Shanid Sajjatuz Islam [Student ID: 23201465]
 * Upgraded by: Farhan Tanvir [22299179] — Gemini 4 Hydrogen Multi-Turn Chat & History
 * Architectural Layer: Controller (AIChatController)
 * Models Touched: AIChatSession, AIChatMessage
 * View Rendered: frontend/views/ai-consultant/chat.blade.php
 * ============================================================================
 */
class AIChatController extends Controller
{
    public function __construct(private readonly GeminiHydrogenService $gemini)
    {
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
                'device_category' => (string) ($session->device_category ?? 'Laptop'),
                'messages' => $session->messages->map(fn (AIChatMessage $msg) => [
                    'role' => (string) $msg->role,
                    'text' => (string) $msg->text,
                ])->values(),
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
            'device_category' => trim((string) ($validated['device_category'] ?? 'Laptop')) ?: 'Laptop',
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
        ]);

        $aiUrl = rtrim((string) config('services.ai_microservice.url', 'http://127.0.0.1:5000'), '/');
        $history = is_array($validated['history'] ?? null) ? $validated['history'] : [];

        $payload = null;
        $upstreamStatus = null;
        $connectionError = null;
        $quotaExceeded = false;
        $quotaMessage = null;

        try {
            $postData = [
                'device_category' => $validated['device_category'],
                'user_message' => $validated['user_message'],
            ];
            if (!empty($history)) {
                $postData['history'] = $history;
            }

            $response = Http::timeout((float) config('services.ai_microservice.timeout', 4.0))
                ->post("{$aiUrl}/api/ai/chat", $postData);

            if ($response->successful()) {
                $payload = $response->json();
                if (!empty($payload['quota_exceeded'])) {
                    $quotaExceeded = true;
                    $quotaMessage = $payload['quota_message'] ?? null;
                    $payload = null;
                }
            } else {
                $upstreamStatus = $response->status();
                if ($upstreamStatus === 429) {
                    $quotaExceeded = true;
                    $jsonErr = $response->json();
                    $quotaMessage = is_array($jsonErr) ? ($jsonErr['quota_message'] ?? $jsonErr['detail'] ?? null) : null;
                }
            }
        } catch (\Throwable $e) {
            $connectionError = $e->getMessage();
        }

        // Direct Gemini 4 Hydrogen fallback when FastAPI is unavailable AND GEMINI_API_KEY is configured
        if (!is_array($payload) && !$quotaExceeded && $this->gemini->isConfigured()) {
            $direct = $this->gemini->chat(
                (string) $validated['device_category'],
                (string) $validated['user_message'],
                $history
            );
            if (!empty($direct['quota_exceeded'])) {
                $quotaExceeded = true;
                $quotaMessage = $direct['quota_message'] ?? $this->gemini->quotaExceededMessage();
            } elseif (is_array($direct) && !empty($direct['reply'])) {
                $payload = [
                    'status' => 'success',
                    'provider' => $direct['provider'],
                    'model_name' => $direct['model'],
                    'reply' => $direct['reply'],
                ];
            }
        }

        if ($quotaExceeded) {
            $msg = $quotaMessage ?: ($this->gemini->quotaExceededMessage() ?: 'Daily AI quota limit reached (HTTP 429) on Google Gemini Free Tier.');

            return response()->json([
                'status' => 'error',
                'error_code' => 'AI_QUOTA_EXCEEDED',
                'quota_exceeded' => true,
                'quota_message' => $msg,
                'reply' => $msg,
            ], 429);
        }

        if (is_array($payload)) {
            $sessionMeta = $this->persistAuthenticatedTurn(
                $validated['session_id'] ?? null,
                (string) $validated['device_category'],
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
            $session = AIChatSession::firstOrCreate(
                [
                    'user_id' => $userId,
                    'device_category' => $deviceCategory,
                    'title' => $deviceCategory . ' Hardware Diagnostic',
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

        $cleanTitle = trim($userMessage);
        if (in_array($session->title, ['New Chat', 'General Support'], true) && $cleanTitle !== '') {
            $autoTitle = mb_strlen($cleanTitle) > 38 ? mb_substr($cleanTitle, 0, 38) . '...' : $cleanTitle;
            $session->update(['title' => $autoTitle]);
        } else {
            $session->touch();
        }

        return [
            'id' => (int) $session->id,
            'title' => (string) $session->title,
        ];
    }
}
