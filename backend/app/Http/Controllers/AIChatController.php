<?php

namespace App\Http\Controllers;

use App\Models\AIChatMessage;
use App\Models\AIChatSession;
use App\Services\GeminiHydrogenService;
use App\Services\MistriAgentActionService;
use App\Services\MistriChatOrchestratorService;
use App\Services\MistriShopRecommenderService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * ============================================================================
 * FEATURE R10: Mistri AI Repair Diagnostic Consultant
 * ============================================================================
 */
class AIChatController extends Controller
{
    private const DEFAULT_GREETING = "Describe your device and issue, or attach photos of the damage — English, Bengali, or Banglish are supported. I can help identify the fault, assess repairability, match nearby workshops, and prepare a repair request draft.";

    public function __construct(
        private readonly GeminiHydrogenService $gemini,
        private readonly MistriShopRecommenderService $shopRecommender,
        private readonly MistriAgentActionService $agentActions,
        private readonly MistriChatOrchestratorService $orchestrator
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
                        || str_contains($text, "Describe your device and the issue you're facing")
                    ) {
                        $text = self::DEFAULT_GREETING;
                    }
                    $meta = is_array($msg->metadata) ? $msg->metadata : [];
                    return [
                        'role' => (string) $msg->role,
                        'text' => $text,
                        'attachments' => is_array($msg->attachments) ? $msg->attachments : [],
                        'repairability' => is_array($meta['repairability'] ?? null) ? $meta['repairability'] : null,
                        'repair_draft' => is_array($meta['repair_draft'] ?? null) ? $meta['repair_draft'] : null,
                        'cost_estimate' => is_array($meta['cost_estimate'] ?? null) ? $meta['cost_estimate'] : null,
                        'model_gate' => isset($meta['model_gate']) ? (string) $meta['model_gate'] : null,
                        'needs_location_permission' => !empty($meta['needs_location_permission']),
                        'recommended_shops' => is_array($meta['recommended_shops'] ?? null) ? $meta['recommended_shops'] : [],
                        'matched_parts' => is_array($meta['matched_parts'] ?? null) ? $meta['matched_parts'] : [],
                        'store_search' => is_array($meta['store_search'] ?? null)
                            ? array_merge($meta['store_search'], ['auto_navigate' => false])
                            : null,
                        'assistant_action' => is_array($meta['assistant_action'] ?? null) ? $meta['assistant_action'] : null,
                        'action_result' => is_array($meta['action_result'] ?? null) ? $meta['action_result'] : null,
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
     * Resolve accurate nearby workshops once user grants geolocation permission.
     * Route: POST /api/ai-consultant/nearby-shops
     */
    public function nearbyShops(Request $request)
    {
        $validated = $request->validate([
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'device_category' => 'nullable|string|max:80',
            'issue_category' => 'nullable|string|max:80',
            'query' => 'nullable|string|max:2000',
            'session_id' => 'nullable|integer',
        ]);

        $rawQuery = trim((string) ($validated['query'] ?? ''));
        $cat = trim((string) ($validated['device_category'] ?? ''));
        if ($cat === '' || strcasecmp($cat, 'Auto') === 0) {
            $cat = ($rawQuery !== '' ? $this->gemini->inferDeviceCategoryFromText($rawQuery) : null) ?: 'Other';
        }

        $issue = trim((string) ($validated['issue_category'] ?? ''));
        if ($issue === '' || strcasecmp($issue, 'Other') === 0) {
            $issue = ($rawQuery !== '' ? $this->gemini->inferIssueCategoryQuick($rawQuery) : null) ?: 'Other';
        }

        $shops = $this->shopRecommender->recommend(
            $cat,
            $issue,
            $rawQuery !== '' ? $rawQuery : 'device repair diagnosis',
            (float) $validated['latitude'],
            (float) $validated['longitude'],
            null,
            null,
            3
        );

        if (!empty($validated['session_id']) && Auth::check()) {
            $session = AIChatSession::where('id', (int) $validated['session_id'])
                ->where('user_id', (int) Auth::id())
                ->first();
            if ($session) {
                $latestAssistant = AIChatMessage::where('ai_chat_session_id', $session->id)
                    ->where('role', 'assistant')
                    ->orderByDesc('id')
                    ->first();
                if ($latestAssistant) {
                    $meta = is_array($latestAssistant->metadata) ? $latestAssistant->metadata : [];
                    $meta['recommended_shops'] = $shops;
                    $meta['needs_location_permission'] = false;
                    $latestAssistant->update(['metadata' => $meta]);
                }
            }
        }

        return response()->json([
            'status' => 'success',
            'recommended_shops' => $shops,
        ]);
    }

    /**
     * Send message to Python FastAPI AI microservice with direct Gemini 4 Helium HTTPS fallback.
     * Route: POST /api/ai-consultant/message
     */
    public function sendMessage(Request $request)
    {
        if ($request->has('history') && is_string($request->input('history'))) {
            $decodedHistory = json_decode((string) $request->input('history'), true);
            if (is_array($decodedHistory)) {
                $request->merge(['history' => $decodedHistory]);
            }
        }

        $validated = $request->validate([
            'device_category' => 'required|string',
            'user_message' => 'required_without:images|nullable|string',
            'history' => 'nullable|array|max:30',
            'session_id' => 'nullable|integer',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'city' => 'nullable|string|max:80',
            'area' => 'nullable|string|max:80',
            'images' => 'nullable|array|max:3',
            'images.*' => 'file|mimetypes:image/jpeg,image/pjpeg,image/png,image/webp,image/gif|max:10240',
        ]);

        $result = $this->orchestrator->processUserTurn(
            $validated,
            $request->file('images', []),
            $request->user()
        );

        return response()->json($result['payload'], $result['status_code']);
    }

    /**
     * Execute a user-confirmed action triggered by a manual button click in Mistri AI.
     * Route: POST /ai-consultant/actions/execute
     */
    public function executeAction(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Authentication required. Please sign in first.',
                'login_url' => '/login',
            ], 401);
        }

        $validated = $request->validate([
            'action_type' => 'required|string|max:80',
            'payload' => 'required|array',
            'session_id' => 'nullable|integer',
        ]);

        try {
            $result = $this->agentActions->executeConfirmedAction(
                $user,
                (string) $validated['action_type'],
                (array) $validated['payload']
            );
        } catch (AuthorizationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage() ?: 'Forbidden.',
            ], 403);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => collect($e->errors())->flatten()->first() ?: $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        }

        if (!empty($validated['session_id'])) {
            $session = AIChatSession::where('id', (int) $validated['session_id'])
                ->where('user_id', (int) $user->id)
                ->first();
            if ($session && !empty($result['message'])) {
                AIChatMessage::create([
                    'ai_chat_session_id' => $session->id,
                    'role' => 'assistant',
                    'text' => (string) $result['message'],
                    'metadata' => ['action_result' => $result],
                ]);
                $session->touch();
            }
        }

        return response()->json(array_merge(['status' => 'success'], $result));
    }
}
