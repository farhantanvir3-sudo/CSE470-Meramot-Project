<?php

namespace App\Http\Controllers;

use App\Models\AIChatMessage;
use App\Models\AIChatSession;
use App\Services\GadgetSpecLookupService;
use App\Services\GeminiHydrogenService;
use App\Services\MediaUploadService;
use App\Services\MistriAgentActionService;
use App\Services\MistriDraftAndCostService;
use App\Services\MistriShopRecommenderService;
use App\Services\RedditIssueLookupService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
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
        private readonly RedditIssueLookupService $redditLookup,
        private readonly MistriDraftAndCostService $draftAndCost,
        private readonly GadgetSpecLookupService $specLookup,
        private readonly MistriAgentActionService $agentActions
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

        $attachmentDataUris = [];
        $geminiImages = [];
        $uploadedImages = $request->file('images', []);
        if ($uploadedImages instanceof UploadedFile) {
            $uploadedImages = [$uploadedImages];
        }
        if (is_array($uploadedImages)) {
            foreach (array_slice($uploadedImages, 0, 3) as $imgFile) {
                if (!$imgFile instanceof UploadedFile || !$imgFile->isValid()) {
                    continue;
                }
                $dataUri = MediaUploadService::encode($imgFile, 1280, 80);
                if ($dataUri && preg_match('/^data:([^;]+);base64,(.+)$/s', $dataUri, $m)) {
                    $attachmentDataUris[] = $dataUri;
                    $geminiImages[] = [
                        'mime_type' => $m[1],
                        'data' => $m[2],
                    ];
                }
            }
        }

        $rawUserMessage = trim((string) ($validated['user_message'] ?? ''));
        $promptMessage = $rawUserMessage !== ''
            ? $rawUserMessage
            : 'Please examine the attached photo(s) of my device, identify its brand/model and visible damage, tell me if it is repairable or possibly beyond repair under certain conditions, and suggest next steps.';

        $aiUrl = rtrim((string) config('services.ai_microservice.url', 'http://127.0.0.1:5000'), '/');
        $history = is_array($validated['history'] ?? null) ? $validated['history'] : [];

        // Combine prior user turns + latest message to detect issue & match real DB workshops
        $userTurnsText = [];
        $conversationHasImages = !empty($geminiImages);
        foreach ($history as $turn) {
            if (!is_array($turn)) {
                continue;
            }
            if (!empty($turn['has_images']) || !empty($turn['attachments'])) {
                $conversationHasImages = true;
            }
            if (strtolower((string) ($turn['role'] ?? 'user')) === 'user' && !empty($turn['text'])) {
                $t = trim((string) $turn['text']);
                if (!$this->draftAndCost->isMetaControlMessage($t)) {
                    $userTurnsText[] = $t;
                }
            }
        }
        if ($rawUserMessage !== '' && !$this->draftAndCost->isMetaControlMessage($rawUserMessage)) {
            if (empty($userTurnsText) || strcasecmp((string) end($userTurnsText), $rawUserMessage) !== 0) {
                $userTurnsText[] = $rawUserMessage;
            }
        }
        if (!$conversationHasImages && !empty($validated['session_id']) && Auth::check()) {
            $conversationHasImages = AIChatMessage::where('ai_chat_session_id', (int) $validated['session_id'])
                ->whereHas('session', fn ($q) => $q->where('user_id', (int) Auth::id()))
                ->whereNotNull('attachments')
                ->exists();
        }

        $combinedUserText = implode("\n", array_filter(array_unique($userTurnsText)));
        $languageSource = trim($combinedUserText . "\n" . $rawUserMessage);
        $replyInBengali = $this->gemini->isBanglaOrBanglish($languageSource);
        $userTurnCount = count($userTurnsText);

        $askedForDraft = $rawUserMessage !== '' && preg_match(
            '/\b(prepare\s*(?:a\s*)?(?:repair\s*(?:request\s*)?)?draft|generate\s*(?:a\s*)?draft|create\s*(?:a\s*)?draft|fill\s*(?:the\s*)?form|(?:repair\s*request|request|draft)\s*(?:banay|baniye|bani|banao|toiri|koro|kore\s*dao|kore\s*deo|make|create)|form\s*(?:puron|filap))\b|(ড্রাফট|রিপেয়ার\s*রিকোয়েস্ট\s*(?:বানিয়ে|বানাও|তৈরি|করে))/iu',
            $rawUserMessage
        ) === 1;
        $askedForShops = $rawUserMessage !== '' && preg_match(
            '/\b(recommend|workshop|workshops|shop|shops|repair\s*shop|where\s*can\s*i\s*fix|nearest|nearby)\b|(kothay\s*thik|valo\s*dokan|dokan\s*kothay|কাছের\s*ওয়ার্কশপ|ওয়ার্কশপ|মেরামতের\s*দোকান|কোথায়\s*ঠিক)/iu',
            $rawUserMessage
        ) === 1;
        $explicitlyAskedForAction = $askedForDraft || $askedForShops;

        $priorDraftAlreadyDelivered = false;
        foreach ($history as $hTurn) {
            if (is_array($hTurn) && strtolower((string) ($hTurn['role'] ?? '')) === 'assistant' && !empty($hTurn['has_draft'])) {
                $priorDraftAlreadyDelivered = true;
                break;
            }
        }
        if (!$priorDraftAlreadyDelivered && !empty($validated['session_id']) && Auth::check()) {
            $priorDraftAlreadyDelivered = AIChatMessage::where('ai_chat_session_id', (int) $validated['session_id'])
                ->whereHas('session', fn ($q) => $q->where('user_id', (int) Auth::id()))
                ->whereNotNull('metadata')
                ->get(['metadata'])
                ->contains(fn ($msg) => is_array($msg->metadata) && !empty($msg->metadata['repair_draft']));
        }
        $requestedCategory = trim((string) $validated['device_category']);
        $latestCat = $rawUserMessage !== '' ? $this->gemini->inferDeviceCategoryFromText($rawUserMessage) : null;
        $combinedCat = $combinedUserText !== '' ? $this->gemini->inferDeviceCategoryFromText($combinedUserText) : null;
        $inferredCategory = $latestCat ?? $combinedCat;
        $isAutoRequest = $requestedCategory === '' || strcasecmp($requestedCategory, 'Auto') === 0;
        $effectiveCategory = $isAutoRequest ? ($inferredCategory ?? 'Auto') : $requestedCategory;

        $convContext = $this->draftAndCost->resolveActiveConversationContext(
            $userTurnsText,
            $rawUserMessage,
            $history,
            $effectiveCategory
        );
        $initialIdentity = $convContext['active_identity'];
        $latestIdentity = $convContext['latest_identity'];
        $deviceSwitched = (bool) $convContext['device_switched'];
        $activeQuery = (string) $convContext['active_query'];
        $scopedFaultText = (string) $convContext['scoped_fault_text'];

        if ($isAutoRequest && !empty($initialIdentity['device_type']) && $initialIdentity['device_type'] !== 'Other') {
            $mappedActiveCat = $this->gemini->mapDeviceTypeToChatCategory((string) $initialIdentity['device_type']);
            if ($mappedActiveCat !== 'Auto') {
                $inferredCategory = $mappedActiveCat;
                $effectiveCategory = $mappedActiveCat;
            }
        }

        $isPureFollowupOnSameDevice = !$deviceSwitched
            && $priorDraftAlreadyDelivered
            && !$askedForDraft
            && empty($geminiImages)
            && $this->draftAndCost->isPureFollowupQuestion($rawUserMessage);

        $issueSource = $deviceSwitched
            ? $activeQuery
            : ($scopedFaultText !== '' ? $scopedFaultText : ($activeQuery !== '' ? $activeQuery : $combinedUserText));
        $inferredIssue = ($issueSource !== '' ? $this->gemini->inferIssueCategoryQuick($issueSource) : null)
            ?: ($combinedUserText !== '' ? $this->gemini->inferIssueCategoryQuick($combinedUserText) : null)
            ?: 'Other';

        // Permission-first location resolution: never assume Banani or any default user profile area
        $userLat = isset($validated['latitude']) ? (float) $validated['latitude'] : null;
        $userLng = isset($validated['longitude']) ? (float) $validated['longitude'] : null;
        $userCity = isset($validated['city']) && trim((string) $validated['city']) !== '' ? trim((string) $validated['city']) : null;
        $userArea = isset($validated['area']) && trim((string) $validated['area']) !== '' ? trim((string) $validated['area']) : null;

        if ($userLat === null && $userLng === null && $userArea === null) {
            $textLoc = $this->shopRecommender->extractLocationFromText($combinedUserText);
            if ($textLoc !== null) {
                $userArea = $textLoc['area'];
                $userCity = $userCity ?? $textLoc['city'];
            }
        }

        $hasUserLocation = ($userLat !== null && $userLng !== null)
            || $userArea !== null
            || ($userCity !== null && strcasecmp($userCity, 'Dhaka') !== 0);

        $recommendedShops = $this->shopRecommender->recommend(
            $effectiveCategory === 'Auto' ? 'Other' : $effectiveCategory,
            $inferredIssue,
            $activeQuery !== '' ? $activeQuery : ($combinedUserText !== '' ? $combinedUserText : 'device photo inspection damage check'),
            $userLat,
            $userLng,
            $userArea,
            $userCity,
            3
        );

        $unreleasedScanText = !empty($latestIdentity['model_name'])
            ? $rawUserMessage
            : ($rawUserMessage !== '' ? $rawUserMessage : $activeQuery);
        $unreleasedModel = $this->specLookup->detectUnreleasedOrInvalidModel(
            $unreleasedScanText,
            (string) ($initialIdentity['brand'] ?? ''),
            (string) ($initialIdentity['model_name'] ?? '')
        );
        $isStraightforwardQuestion = ($unreleasedModel !== null)
            || $this->draftAndCost->isStraightforwardQuestionOnly(
                $rawUserMessage,
                $scopedFaultText,
                $conversationHasImages && !$deviceSwitched,
                $askedForDraft
            );
        $activeConversationText = $deviceSwitched
            ? ($activeQuery !== '' ? $activeQuery : $rawUserMessage)
            : ($scopedFaultText !== '' ? $scopedFaultText : $combinedUserText);

        $redditText = $deviceSwitched ? $activeQuery : ($scopedFaultText !== '' ? $scopedFaultText : $combinedUserText);
        $redditInsights = ($redditText !== '' && $unreleasedModel === null)
            ? $this->redditLookup->lookup($effectiveCategory, $redditText, $replyInBengali)
            : null;
        $knownIssueHint = (is_array($redditInsights) && !empty($redditInsights['summary']))
            ? [
                'commonality' => (string) ($redditInsights['commonality'] ?? 'reported'),
                'label' => (string) ($redditInsights['commonality_label'] ?? ''),
                'summary' => str_ireplace('reddit', 'reported repair history', (string) $redditInsights['summary']),
            ]
            : null;

        $initialGate = $this->draftAndCost->evaluateModelGate(
            $initialIdentity,
            $rawUserMessage,
            $scopedFaultText,
            $conversationHasImages,
            $history
        );
        $rawLowerMsg = mb_strtolower($rawUserMessage);
        $storeSortMode = 'relevance';
        if (preg_match('/\b(cheap|cheapest|lowest|budget|affordable|kom|sosta)\b|(কম\s*দাম|সবচেয়ে\s*কম)/iu', $rawLowerMsg) === 1) {
            $storeSortMode = 'cheapest';
        } elseif (preg_match('/\b(highest\s*rated|best\s*rated|top\s*rated)\b/i', $rawLowerMsg) === 1) {
            $storeSortMode = 'highest_rated';
        }
        $userAskedToShowListings = $unreleasedModel === null
            && $this->draftAndCost->userAskedToShowStoreListings($rawUserMessage);

        $storeInventory = $unreleasedModel === null
            ? $this->draftAndCost->inspectStoreInventory(
                (string) ($initialIdentity['device_type'] ?? 'Other'),
                (string) ($initialIdentity['brand'] ?? '') !== '' ? (string) $initialIdentity['brand'] : (string) ($initialGate['brand'] ?? ''),
                (string) ($initialIdentity['model_name'] ?? '') !== '' ? (string) $initialIdentity['model_name'] : (string) ($initialGate['model_name'] ?? ''),
                $inferredIssue,
                $activeQuery !== '' ? $activeQuery : $promptMessage,
                $storeSortMode
            )
            : null;
        $costEstimateFull = $unreleasedModel === null
            ? $this->draftAndCost->estimateRepairCost(
                $initialIdentity['device_type'],
                $initialIdentity['brand'] !== '' ? $initialIdentity['brand'] : (string) ($initialGate['brand'] ?? ''),
                $initialIdentity['model_name'] !== '' ? $initialIdentity['model_name'] : (string) ($initialGate['model_name'] ?? ''),
                $inferredIssue,
                $activeQuery !== '' ? $activeQuery : $promptMessage,
                $redditInsights,
                $replyInBengali
            )
            : null;
        $publicCostEstimate = $costEstimateFull ? array_diff_key($costEstimateFull, ['prompt_context' => true]) : null;
        if ($isStraightforwardQuestion && ($unreleasedModel !== null || ($costEstimateFull !== null && empty($costEstimateFull['matched_parts_count'])))) {
            $publicCostEstimate = null;
        }

        // Check whether the user is requesting a human-in-the-loop system action
        // (orders, bids, quotes, cancellations, updates, vendor messaging, or vendor AI queue).
        // When images are attached, only run action detection if the user explicitly asked to act
        // so diagnostic photo-only or "what's wrong?" turns never trigger accidental orders.
        $canAttemptAgentAction = empty($geminiImages)
            || ($rawUserMessage !== ''
                && !$this->draftAndCost->isMetaControlMessage($rawUserMessage)
                && preg_match(
                    '/\b(order|buy|purchase|add\s+to\s+cart|place\s+(?:an?\s+)?order|checkout|confirm\s+order|cancel\s+(?:my|the|this|latest|#)|accept\s+(?:the\s+)?(?:\w+\s+)?bid|(?:approve|decline|reject)\s+(?:the\s+)?(?:final\s+|bench\s+|workshop\s+|installation\s+)?quote|(?:submit|post|book|place)\s+(?:a\s+|this\s+|the\s+|my\s+)?repair\s*(?:request|booking|order)|(?:talk\s+to|message|contact|ask)\s+(?:the\s+)?(?:vendor|shop|seller)|(?:update|change|edit|modify)\s+(?:my|the)?\s*(?:order|repair\s*request|request)|(?:show|list|view|check|track)\s+(?:all\s+|my\s+|the\s+)?(?:active\s+|recent\s+)?orders?|my\s+orders?|did\s+(?:the\s+)?(?:vendor|shop|seller)\s+reply|(?:generate|draft|make|create|prepare|write)\s+(?:a\s+|an\s+|clean\s+)?(?:quote|quotation|estimate|bid)|(?:process|handle|prepare|manage|draft|check|show)\s+(?:(?:all|my|the)\s+)*(?:pending\s+|offline\s+)?(?:orders?|queue|requests?))\b|(অর্ডার\s*কর|কিনতে\s*চাই|কার্টে\s*যোগ|অর্ডার\s*ক্যানসেল|কোট\s*(?:তৈরি|অ্যাপ্রুভ|বাতিল|রিজেক্ট)|ভেন্ডরকে\s*(?:মেসেজ|জিজ্ঞেস|বল)|দোকানকে\s*(?:মেসেজ|জিজ্ঞেস)|আমার\s*অর্ডার|অর্ডার\s*দেখাও)/iu',
                    $rawUserMessage
                ) === 1
                && preg_match('/\b(should\s+i\s+(?:order|buy)|is\s+it\s+worth\s+(?:buying|ordering)|worth\s+(?:fixing|buying|ordering)|can\s+i\s+fix|what\s+is\s+wrong|diagnos(?:e|tic))\b/iu', $rawUserMessage) !== 1);

        if ($unreleasedModel === null && $canAttemptAgentAction) {
            $agentResult = $this->agentActions->detectAndPrepareAction(
                $request->user(),
                $rawUserMessage,
                $history,
                $convContext,
                $storeInventory,
                $recommendedShops,
                $hasUserLocation,
                $replyInBengali,
                $userLat,
                $userLng,
                $userArea,
                $userCity
            );
            if (is_array($agentResult)) {
                $agentMatchedParts = is_array($agentResult['matched_parts'] ?? null)
                    ? $agentResult['matched_parts']
                    : (is_array($storeInventory['matched_parts'] ?? null) ? $storeInventory['matched_parts'] : []);
                $agentStoreSearch = array_key_exists('store_search', $agentResult)
                    ? $agentResult['store_search']
                    : ($storeInventory['store_search'] ?? null);
                if (is_array($agentStoreSearch)) {
                    $agentStoreSearch['auto_navigate'] = false;
                }
                $agentShops = is_array($agentResult['recommended_shops'] ?? null) ? $agentResult['recommended_shops'] : [];
                $agentNeedsLoc = !empty($agentResult['needs_location_permission']);
                $agentAction = $agentResult['assistant_action'] ?? null;

                $sessionMeta = $this->persistAuthenticatedTurn(
                    $validated['session_id'] ?? null,
                    $inferredCategory ?: $effectiveCategory,
                    $rawUserMessage,
                    (string) ($agentResult['reply'] ?? ''),
                    $attachmentDataUris,
                    null,
                    null,
                    null,
                    (string) ($agentResult['model_gate'] ?? 'action'),
                    $agentShops,
                    $agentNeedsLoc,
                    $agentMatchedParts,
                    $agentStoreSearch,
                    $agentAction
                );

                $agentPayload = [
                    'status' => 'success',
                    'provider' => 'mistri-agent-assistant',
                    'model_name' => 'mistri-agent-v1',
                    'reply' => (string) ($agentResult['reply'] ?? ''),
                    'assistant_action' => $agentAction,
                    'matched_parts' => $agentMatchedParts,
                    'store_search' => $agentStoreSearch,
                    'recommended_shops' => $agentShops,
                    'needs_location_permission' => $agentNeedsLoc,
                    'repair_draft' => null,
                    'cost_estimate' => null,
                    'model_gate' => (string) ($agentResult['model_gate'] ?? 'action'),
                    'needs_more_info' => false,
                    'repairability' => null,
                    'reply_language' => $replyInBengali ? 'bn' : 'en',
                    'user_attachments' => $attachmentDataUris,
                    'detected_device_category' => $inferredCategory ?: $effectiveCategory,
                ];
                if ($sessionMeta) {
                    $agentPayload['session_id'] = $sessionMeta['id'];
                    $agentPayload['session_title'] = $sessionMeta['title'];
                }

                return response()->json($agentPayload);
            }
        }

        $promptPackage = $this->gemini->buildChatPromptPackage(
            $effectiveCategory,
            $promptMessage,
            $history,
            $hasUserLocation ? $recommendedShops : [],
            $geminiImages,
            $redditInsights ?? [],
            $costEstimateFull,
            $isStraightforwardQuestion ? null : $initialGate,
            $unreleasedModel === null ? ($initialIdentity['gadget_context'] ?? null) : null,
            $hasUserLocation,
            $unreleasedModel,
            $isStraightforwardQuestion,
            $storeInventory
        );

        $payload = null;
        $upstreamStatus = null;
        $connectionError = null;
        $quotaExceeded = false;
        $quotaMessage = null;
        $repairDraft = null;
        $repairability = null;
        $tagMeta = null;

        if ($aiUrl !== '' && empty($geminiImages)) {
            try {
                $postData = [
                    'device_category' => $isAutoRequest ? ($inferredCategory ?? 'Auto') : $validated['device_category'],
                    'user_message' => $promptMessage,
                    'system_prompt' => $promptPackage['system_prompt'],
                    'prompt_text' => $promptPackage['prompt_text'],
                    'max_output_tokens' => $promptPackage['max_output_tokens'],
                ];
                if (!empty($history)) {
                    $postData['history'] = $history;
                }

                $response = Http::connectTimeout(1.5)
                    ->timeout((float) config('services.ai_microservice.timeout', 14.0))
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

        // Direct Gemini 4 Helium HTTPS call when FastAPI is unavailable/unconfigured or images are attached
        if (!is_array($payload) && !$quotaExceeded && $this->gemini->isConfigured()) {
            $direct = $this->gemini->chat(
                $effectiveCategory,
                $promptMessage,
                $history,
                $hasUserLocation ? $recommendedShops : [],
                $geminiImages,
                $redditInsights ?? [],
                $costEstimateFull,
                $isStraightforwardQuestion ? null : $initialGate,
                $unreleasedModel === null ? ($initialIdentity['gadget_context'] ?? null) : null,
                $hasUserLocation,
                $unreleasedModel,
                $isStraightforwardQuestion,
                $storeInventory
            );
            if (!empty($direct['quota_exceeded'])) {
                $quotaExceeded = true;
                $quotaMessage = $direct['quota_message'] ?? $this->gemini->quotaExceededMessage();
            } elseif (is_array($direct) && !empty($direct['reply'])) {
                $repairDraft = $direct['repair_draft'] ?? null;
                $repairability = $direct['repairability'] ?? null;
                $tagMeta = $direct['tag_meta'] ?? [
                    'has_tag' => ($repairDraft !== null || !empty($direct['needs_more_info']) || !empty($direct['tag_device_type'])),
                    'ready' => $repairDraft !== null,
                    'needs_more_info' => !empty($direct['needs_more_info']),
                    'device_type' => $direct['tag_device_type'] ?? null,
                    'repairability' => $repairability,
                ];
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
                if ($tagMeta === null) {
                    $tagMeta = $this->gemini->extractTagMetaFromReply((string) $payload['reply'], $replyInBengali);
                }
                [$cleanReply, $parsedDraft] = $this->gemini->extractRepairDraftFromReply(
                    (string) $payload['reply'],
                    $effectiveCategory,
                    $replyInBengali
                );
                $payload['reply'] = $cleanReply;
                if ($repairDraft === null && $parsedDraft !== null) {
                    $repairDraft = $parsedDraft;
                }
            }

            $tagEntityHint = $repairDraft;
            if ($tagEntityHint === null && is_array($tagMeta) && !empty($tagMeta['model_name']) && empty($initialIdentity['has_specific_model'])) {
                $tagEntityHint = [
                    'device_type' => $tagMeta['device_type'] ?? $effectiveCategory,
                    'brand' => (string) ($tagMeta['brand'] ?? ''),
                    'model_name' => (string) ($tagMeta['model_name'] ?? ''),
                    'year' => (string) ($tagMeta['year'] ?? ''),
                    'specs' => (string) ($tagMeta['specs'] ?? ''),
                ];
            }
            $finalIdentity = $this->draftAndCost->extractDeviceIdentity(
                $deviceSwitched ? $activeQuery : ($scopedFaultText !== '' ? $scopedFaultText : $combinedUserText),
                $effectiveCategory,
                $tagEntityHint
            );
            if (empty($finalIdentity['has_specific_model']) && !empty($initialIdentity['has_specific_model'])) {
                $finalIdentity = $initialIdentity;
            }
            $finalGate = $this->draftAndCost->evaluateModelGate(
                $finalIdentity,
                $rawUserMessage,
                $scopedFaultText,
                $conversationHasImages,
                $history
            );

            // Recompute cost estimate & store inventory if AI Vision/draft identified a more specific brand/model
            if (
                $costEstimateFull === null
                || ($finalIdentity['model_name'] !== '' && $finalIdentity['model_name'] !== $initialIdentity['model_name'])
            ) {
                $updatedCost = $this->draftAndCost->estimateRepairCost(
                    $finalIdentity['device_type'],
                    $finalIdentity['brand'] !== '' ? $finalIdentity['brand'] : (string) ($finalGate['brand'] ?? ''),
                    $finalIdentity['model_name'] !== '' ? $finalIdentity['model_name'] : (string) ($finalGate['model_name'] ?? ''),
                    !empty($repairDraft['issue_category']) ? (string) $repairDraft['issue_category'] : $inferredIssue,
                    $activeQuery !== '' ? $activeQuery : $promptMessage,
                    $redditInsights,
                    $replyInBengali
                );
                if ($updatedCost !== null) {
                    $costEstimateFull = $updatedCost;
                    $publicCostEstimate = ($isStraightforwardQuestion && empty($updatedCost['matched_parts_count']))
                        ? null
                        : array_diff_key($updatedCost, ['prompt_context' => true]);
                }
                if ($unreleasedModel === null) {
                    $storeInventory = $this->draftAndCost->inspectStoreInventory(
                        $finalIdentity['device_type'],
                        $finalIdentity['brand'] !== '' ? $finalIdentity['brand'] : (string) ($finalGate['brand'] ?? ''),
                        $finalIdentity['model_name'] !== '' ? $finalIdentity['model_name'] : (string) ($finalGate['model_name'] ?? ''),
                        !empty($repairDraft['issue_category']) ? (string) $repairDraft['issue_category'] : $inferredIssue,
                        $activeQuery !== '' ? $activeQuery : $promptMessage,
                        $storeSortMode
                    );
                }
            }

            if ($repairability === null) {
                $draftForRepairability = $repairDraft ?? (!empty($tagMeta['repairability']) ? ['repairability' => $tagMeta['repairability']] : null);
                $repairability = $this->gemini->extractRepairability(
                    $draftForRepairability,
                    (string) ($payload['reply'] ?? ''),
                    $scopedFaultText,
                    $replyInBengali
                );
            }

            $needsMoreInfo = false;
            $modelGate = $finalGate['status'];

            if ($isStraightforwardQuestion) {
                $repairDraft = null;
                $needsMoreInfo = false;
                $modelGate = 'info';
                $repairability = null;
                if ($unreleasedModel !== null || ($costEstimateFull !== null && empty($costEstimateFull['matched_parts_count']))) {
                    $publicCostEstimate = null;
                }

                $liveReply = (string) ($payload['reply'] ?? '');
                $leakedBrokenTemplate = preg_match('/(^\s*[1১]\.\s*\*\*?(?:Likely issue|সম্ভাব্য সমস্যা)|Screen or display|ক্ষতিগ্রস্ত অংশে)/imu', $liveReply) === 1;
                $leakedUnsolicitedBanani = !$hasUserLocation
                    && stripos($combinedUserText, 'banani') === false
                    && mb_stripos($combinedUserText, 'বনানী') === false
                    && preg_match('/(\bBanani\b|বনানী)/iu', $liveReply) === 1;
                $missedUnreleased = $unreleasedModel !== null
                    && preg_match('/(unreleased|not\s+(?:yet\s+)?(?:been\s+)?(?:officially\s+)?released|skipped|does\s+not\s+exist|রিলিজ\s*হয়নি|বাজারে\s*আসেনি|বের\s*হয়নি)/iu', $liveReply) !== 1;
                $isVerifiedReleasedModel = $unreleasedModel === null
                    && !empty($finalIdentity['has_specific_model'])
                    && !empty($finalIdentity['year'])
                    && ((int) $finalIdentity['year'] <= (int) now()->year);
                $hallucinatedUnreleasedOnReleased = $unreleasedModel === null
                    && ($isVerifiedReleasedModel || stripos($liveReply, 'knowledge cutoff') !== false)
                    && preg_match('/(\bknowledge\s+cutoff\b|\b(?:has|have|was)\s+not\s+(?:yet\s+)?(?:been\s+)?(?:officially\s+|commercially\s+)?released\b|\bnot\s+(?:yet\s+)?released\b|\bhasn\'t\s+(?:been\s+)?released\b|\bunreleased\s+(?:model|device)\b|এখনো[^\n।.]*রিলিজ\s*হয়নি|বাজারে\s*রিলিজ\s*হয়নি)/iu', $liveReply) === 1;
                $leakedLiteralActionWords = preg_match('/\b(show\s+listings|show\s+the\s+listings)\b/i', $liveReply) === 1;

                if (trim($liveReply) === '' || $leakedBrokenTemplate || $leakedUnsolicitedBanani || $missedUnreleased || $hallucinatedUnreleasedOnReleased || $leakedLiteralActionWords || $userAskedToShowListings) {
                    $payload['reply'] = $this->draftAndCost->buildStraightforwardAnswer(
                        $finalIdentity,
                        $activeQuery !== '' ? $activeQuery : $combinedUserText,
                        $inferredIssue,
                        $publicCostEstimate,
                        $unreleasedModel,
                        $recommendedShops,
                        $hasUserLocation,
                        $askedForShops,
                        $replyInBengali,
                        $storeInventory,
                        $rawUserMessage
                    );
                }
            } else {
                $aiEmittedReadyDraft = !$askedForDraft
                    && $repairDraft !== null
                    && empty($tagMeta['needs_more_info']);

                if ($aiEmittedReadyDraft) {
                    if ($finalIdentity['has_specific_model'] || $finalGate['status'] === 'sibling_fallback') {
                        $repairDraft = $this->draftAndCost->finalizeDraft(
                            $finalIdentity,
                            $finalGate,
                            $combinedUserText,
                            $inferredIssue,
                            $repairDraft,
                            $publicCostEstimate,
                            $repairability
                        );
                    } elseif ($publicCostEstimate !== null) {
                        $repairDraft['estimated_cost_min'] = $publicCostEstimate['min'];
                        $repairDraft['estimated_cost_max'] = $publicCostEstimate['max'];
                        $repairDraft['estimated_cost_formatted'] = $publicCostEstimate['formatted'];
                    }
                    if (!empty($repairDraft['model_uncertain'])) {
                        $modelGate = 'sibling_fallback';
                    } elseif ($finalIdentity['has_specific_model']) {
                        $modelGate = 'ready';
                    }
                } elseif ($askedForDraft || in_array($finalGate['status'], ['ask_photo_for_model', 'sibling_fallback'], true)) {
                    if (in_array($finalGate['status'], ['ask_model', 'ask_photo_for_model'], true)) {
                        $repairDraft = null;
                        $needsMoreInfo = true;
                        $modelGate = $finalGate['status'];

                        $replyLower = mb_strtolower((string) ($payload['reply'] ?? ''));
                        $alreadyAsksModelOrPhoto = str_contains($replyLower, 'model') || str_contains($replyLower, 'মডেল') || str_contains($replyLower, 'photo') || str_contains($replyLower, 'ছবি');
                        if (!$alreadyAsksModelOrPhoto) {
                            $gateReply = $this->draftAndCost->buildSmartBackendReply(
                                $finalIdentity,
                                $finalGate,
                                $combinedUserText,
                                $inferredIssue,
                                $publicCostEstimate,
                                $redditInsights,
                                $recommendedShops,
                                $repairability,
                                $conversationHasImages,
                                $replyInBengali,
                                $rawUserMessage,
                                $history,
                                $askedForDraft,
                                $hasUserLocation
                            );
                            $payload['reply'] = $gateReply;
                        }
                    } else {
                        $needsMoreInfo = false;
                        $modelGate = $finalGate['status'];
                        $repairDraft = $this->draftAndCost->finalizeDraft(
                            $finalIdentity,
                            $finalGate,
                            $activeConversationText !== '' ? $activeConversationText : $promptMessage,
                            $inferredIssue,
                            $repairDraft,
                            $publicCostEstimate,
                            $repairability
                        );
                    }
                } else {
                    // Non-draft exploratory diagnostic turn (or AI replied with ready:false / no <MISTRI_DRAFT>)
                    if (is_array($tagMeta) && !empty($tagMeta['has_tag']) && (empty($tagMeta['ready']) || !empty($tagMeta['needs_more_info']))) {
                        $needsMoreInfo = true;
                    } elseif (
                        !$explicitlyAskedForAction
                        && (!is_array($tagMeta) || empty($tagMeta['has_tag']))
                        && $repairDraft === null
                        && (
                            ($userTurnCount < 2 && empty($geminiImages) && mb_strlen($activeConversationText) < 55)
                            || $this->gemini->isDiagnosticMessageAmbiguous($rawUserMessage, $activeConversationText, !empty($geminiImages))
                        )
                    ) {
                        $needsMoreInfo = true;
                    }

                    if ($needsMoreInfo) {
                        $repairDraft = null;
                    } elseif ($repairDraft === null && $activeConversationText !== '') {
                        if ($finalGate['status'] === 'ask_model' || $finalGate['status'] === 'ask_photo_for_model') {
                            $needsMoreInfo = true;
                            $repairDraft = null;
                        } else {
                            $repairDraft = $this->draftAndCost->finalizeDraft(
                                $finalIdentity,
                                $finalGate,
                                $activeConversationText,
                                $inferredIssue,
                                null,
                                $publicCostEstimate,
                                $repairability
                            );
                        }
                    }
                }

                // If Gemini ignored location instructions and hallucinated Banani without permission, sanitize it
                if (!$hasUserLocation && is_string($payload['reply'] ?? null) && stripos($combinedUserText, 'banani') === false) {
                    if (preg_match('/\bBanani\b|বনানী|ProTech Solutions/iu', $payload['reply']) === 1) {
                        $payload['reply'] = $this->draftAndCost->buildSmartBackendReply(
                            $finalIdentity,
                            $finalGate,
                            $deviceSwitched ? $activeQuery : ($scopedFaultText !== '' ? $scopedFaultText : $combinedUserText),
                            $inferredIssue,
                            $publicCostEstimate,
                            $redditInsights,
                            $recommendedShops,
                            $repairability,
                            $conversationHasImages,
                            $replyInBengali,
                            $rawUserMessage,
                            $history,
                            $askedForDraft,
                            false
                        );
                    }
                }
            }

            $detectedCategory = null;
            if (!empty($repairDraft['device_type'])) {
                $mappedFromDraft = $this->gemini->mapDeviceTypeToChatCategory((string) $repairDraft['device_type']);
                if ($mappedFromDraft !== 'Auto') {
                    $detectedCategory = $mappedFromDraft;
                }
            }
            if ($detectedCategory === null && !empty($tagMeta['device_type'])) {
                $mappedFromTag = $this->gemini->mapDeviceTypeToChatCategory((string) $tagMeta['device_type']);
                if ($mappedFromTag !== 'Auto') {
                    $detectedCategory = $mappedFromTag;
                }
            }
            if ($detectedCategory === null && $inferredCategory !== null) {
                $detectedCategory = $inferredCategory;
            }
            if ($detectedCategory === null && strcasecmp($effectiveCategory, 'Auto') !== 0) {
                $detectedCategory = $effectiveCategory;
            }

            if ($isPureFollowupOnSameDevice && !$needsMoreInfo && in_array($modelGate, ['ready', 'sibling_fallback'], true)) {
                $repairDraft = null;
            }

            [$outShops, $needsLocPermission] = $this->resolveShopsAndPermissionFlag(
                $recommendedShops,
                $hasUserLocation,
                $askedForShops,
                $needsMoreInfo,
                $isPureFollowupOnSameDevice,
                $isStraightforwardQuestion,
                $unreleasedModel !== null,
                $repairDraft !== null
            );

            $outMatchedParts = ($unreleasedModel === null && is_array($storeInventory['matched_parts'] ?? null))
                ? $storeInventory['matched_parts']
                : [];
            $outStoreSearch = ($unreleasedModel === null && is_array($storeInventory['store_search'] ?? null))
                ? array_merge($storeInventory['store_search'], [
                    'auto_navigate' => $userAskedToShowListings && !empty($storeInventory['store_search']['url']),
                ])
                : null;

            $payload['recommended_shops'] = $outShops;
            $payload['needs_location_permission'] = $needsLocPermission;
            $payload['repair_draft'] = $repairDraft;
            $payload['cost_estimate'] = $publicCostEstimate;
            $payload['model_gate'] = $modelGate;
            $payload['needs_more_info'] = $needsMoreInfo;
            $payload['repairability'] = $repairability;
            $payload['matched_parts'] = $outMatchedParts;
            $payload['store_search'] = $outStoreSearch;
            $payload['assistant_action'] = null;
            $payload['reply_language'] = $replyInBengali ? 'bn' : 'en';
            $payload['user_attachments'] = $attachmentDataUris;
            $payload['detected_device_category'] = $detectedCategory;

            // Ensure no accidental mention of Reddit ever leaks from payload
            unset($payload['reddit_insights'], $payload['known_issue_hint']);
            if (is_string($payload['reply'] ?? null)) {
                $payload['reply'] = trim((string) preg_replace('/\bReddit\b/i', 'community reports', $payload['reply']));
                if (
                    $unreleasedModel === null
                    && !$isStraightforwardQuestion
                    && $publicCostEstimate !== null
                    && !empty($publicCostEstimate['formatted'])
                    && $this->gemini->isConfigured()
                    && !preg_match('/([০-৯]{3,}\s*টাকা|৳|bdt|টাকা)/iu', $payload['reply'])
                ) {
                    $costLine = $replyInBengali
                        ? "আনুমানিক মেরামত খরচ: যন্ত্রাংশের মান ও পরীক্ষার ওপর নির্ভর করে প্রায় **{$publicCostEstimate['formatted']}** হতে পারে।"
                        : "Estimated workshop cost: typically **{$publicCostEstimate['formatted']}** depending on part grade and inspection.";
                    $payload['reply'] = rtrim($payload['reply']) . "\n\n" . $costLine;
                }
            }

            $persistedStoreSearch = is_array($outStoreSearch)
                ? array_merge($outStoreSearch, ['auto_navigate' => false])
                : null;
            $sessionMeta = $this->persistAuthenticatedTurn(
                $validated['session_id'] ?? null,
                $detectedCategory ?: $effectiveCategory,
                $rawUserMessage,
                (string) ($payload['reply'] ?? ''),
                $attachmentDataUris,
                $repairability,
                $repairDraft,
                $publicCostEstimate,
                $modelGate,
                $payload['recommended_shops'],
                $needsLocPermission,
                $outMatchedParts,
                $persistedStoreSearch,
                null
            );

            if ($sessionMeta) {
                $payload['session_id'] = $sessionMeta['id'];
                $payload['session_title'] = $sessionMeta['title'];
            }

            return response()->json($payload);
        }

        // Upstream AI unavailable or region-blocked (non-429): prepare structured backend intelligence
        $fbNeedsMoreInfo = false;
        $fbRepairDraft = null;
        $fbModelGate = $initialGate['status'];
        $fbRepairability = $this->gemini->extractRepairability(null, '', $combinedUserText, $replyInBengali);

        if ($isStraightforwardQuestion) {
            $fbNeedsMoreInfo = false;
            $fbRepairDraft = null;
            $fbModelGate = 'info';
            $fbRepairability = null;
            $smartFallbackReply = $this->draftAndCost->buildStraightforwardAnswer(
                $initialIdentity,
                $activeQuery !== '' ? $activeQuery : $combinedUserText,
                $inferredIssue,
                $publicCostEstimate,
                $unreleasedModel,
                $recommendedShops,
                $hasUserLocation,
                $askedForShops,
                $replyInBengali,
                $storeInventory,
                $rawUserMessage
            );
        } else {
            if (in_array($initialGate['status'], ['ask_model', 'ask_photo_for_model'], true)) {
                $fbNeedsMoreInfo = true;
            } elseif ($isPureFollowupOnSameDevice) {
                $fbNeedsMoreInfo = false;
                $fbRepairDraft = null;
            } elseif (
                !$askedForDraft
                && (
                    ($userTurnCount < 2 && !$conversationHasImages && mb_strlen($activeConversationText) < 55)
                    || $this->gemini->isDiagnosticMessageAmbiguous($rawUserMessage, $activeConversationText, $conversationHasImages && !$deviceSwitched)
                )
            ) {
                $fbNeedsMoreInfo = true;
                $fbModelGate = 'clarify';
            } else {
                $fbRepairDraft = $this->draftAndCost->finalizeDraft(
                    $initialIdentity,
                    $initialGate,
                    $activeConversationText !== '' ? $activeConversationText : $promptMessage,
                    $inferredIssue,
                    null,
                    $publicCostEstimate,
                    $fbRepairability
                );
            }

            $smartFallbackReply = $this->draftAndCost->buildSmartBackendReply(
                $initialIdentity,
                $initialGate,
                $activeConversationText !== '' ? $activeConversationText : $promptMessage,
                $inferredIssue,
                $publicCostEstimate,
                $redditInsights,
                $recommendedShops,
                $fbRepairability,
                $conversationHasImages && !$deviceSwitched,
                $replyInBengali,
                $rawUserMessage,
                $history,
                $askedForDraft,
                $hasUserLocation
            );
        }

        $detectedFallbackCategory = $inferredCategory
            ?: ($initialIdentity['device_type'] !== 'Other' ? $this->gemini->mapDeviceTypeToChatCategory($initialIdentity['device_type']) : 'Auto');
        [$fbShops, $fbNeedsLocPermission] = $this->resolveShopsAndPermissionFlag(
            $recommendedShops,
            $hasUserLocation,
            $askedForShops,
            $fbNeedsMoreInfo,
            $isPureFollowupOnSameDevice,
            $isStraightforwardQuestion,
            $unreleasedModel !== null,
            $fbRepairDraft !== null
        );

        $fbMatchedParts = ($unreleasedModel === null && is_array($storeInventory['matched_parts'] ?? null))
            ? $storeInventory['matched_parts']
            : [];
        $fbStoreSearch = ($unreleasedModel === null && is_array($storeInventory['store_search'] ?? null))
            ? array_merge($storeInventory['store_search'], [
                'auto_navigate' => $userAskedToShowListings && !empty($storeInventory['store_search']['url']),
            ])
            : null;
        $fbPersistedStoreSearch = is_array($fbStoreSearch)
            ? array_merge($fbStoreSearch, ['auto_navigate' => false])
            : null;

        // When Gemini key is configured in live production (e.g., Render US hitting location 400
        // or local dev without FastAPI on 127.0.0.1:5000), seamlessly serve our DB-backed
        // diagnostic + draft + cost response with HTTP 200.
        if ($this->gemini->isConfigured()) {
            $sessionMeta = $this->persistAuthenticatedTurn(
                $validated['session_id'] ?? null,
                $detectedFallbackCategory ?: $effectiveCategory,
                $rawUserMessage,
                $smartFallbackReply,
                $attachmentDataUris,
                $fbRepairability,
                $fbRepairDraft,
                $publicCostEstimate,
                $fbModelGate,
                $fbShops,
                $fbNeedsLocPermission,
                $fbMatchedParts,
                $fbPersistedStoreSearch,
                null
            );

            $resPayload = [
                'status' => 'success',
                'provider' => 'mistri-diagnostic-engine',
                'model_name' => 'mistri-db-triage',
                'reply' => $smartFallbackReply,
                'recommended_shops' => $fbShops,
                'needs_location_permission' => $fbNeedsLocPermission,
                'repair_draft' => $fbRepairDraft,
                'cost_estimate' => $publicCostEstimate,
                'model_gate' => $fbModelGate,
                'needs_more_info' => $fbNeedsMoreInfo,
                'repairability' => $fbRepairability,
                'matched_parts' => $fbMatchedParts,
                'store_search' => $fbStoreSearch,
                'assistant_action' => null,
                'reply_language' => $replyInBengali ? 'bn' : 'en',
                'user_attachments' => $attachmentDataUris,
                'detected_device_category' => $detectedFallbackCategory,
            ];
            if ($sessionMeta) {
                $resPayload['session_id'] = $sessionMeta['id'];
                $resPayload['session_title'] = $sessionMeta['title'];
            }

            return response()->json($resPayload);
        }

        if ($connectionError !== null) {
            return response()->json([
                'status' => 'error',
                'known_issue_hint' => $knownIssueHint,
                'fallback_reply' => $smartFallbackReply,
                'repair_draft' => $fbRepairDraft,
                'cost_estimate' => $publicCostEstimate,
                'model_gate' => $fbModelGate,
                'recommended_shops' => $fbShops,
                'repairability' => $fbRepairability,
                'detected_device_category' => $detectedFallbackCategory,
                'reply' => 'AI Service unavailable: ' . $connectionError,
            ], 503);
        }

        return response()->json([
            'status' => 'error',
            'error_code' => $this->gemini->lastUpstreamErrorCode() ?: 'AI_UPSTREAM_UNAVAILABLE',
            'error_hint' => $this->gemini->lastUpstreamErrorSummary(),
            'known_issue_hint' => $knownIssueHint,
            'fallback_reply' => $smartFallbackReply,
            'repair_draft' => $fbRepairDraft,
            'cost_estimate' => $publicCostEstimate,
            'model_gate' => $fbModelGate,
            'recommended_shops' => $fbShops,
            'matched_parts' => $fbMatchedParts,
            'store_search' => $fbStoreSearch,
            'repairability' => $fbRepairability,
            'detected_device_category' => $detectedFallbackCategory,
            'reply' => 'Our AI consultant is temporarily busy. Please create a direct repair request.',
        ], $upstreamStatus ? 500 : 500);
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

    /**
     * Resolve returned workshops and whether the UI should prompt the user for location permission.
     *
     * @param array<int, array<string, mixed>> $recommendedShops
     * @return array{0: array<int, array<string, mixed>>, 1: bool}
     */
    private function resolveShopsAndPermissionFlag(
        array $recommendedShops,
        bool $hasUserLocation,
        bool $askedForShops,
        bool $needsMoreInfo,
        bool $isPureFollowupOnSameDevice,
        bool $isStraightforwardQuestion,
        bool $hasUnreleasedModel,
        bool $hasDraft
    ): array {
        if ($hasUnreleasedModel) {
            return [[], false];
        }

        if ($isStraightforwardQuestion) {
            $shops = ($askedForShops && $hasUserLocation) ? $recommendedShops : [];
            $needsPermission = ($askedForShops && !$hasUserLocation);
            return [$shops, $needsPermission];
        }

        if ($needsMoreInfo || $isPureFollowupOnSameDevice) {
            return [[], false];
        }

        $shops = ($hasUserLocation || $askedForShops) ? $recommendedShops : [];
        $needsPermission = (!$hasUserLocation && ($hasDraft || $askedForShops));

        return [$shops, $needsPermission];
    }

    /**
     * Save user & assistant messages into `ai_chat_sessions` / `ai_chat_messages`.
     *
     * @param array<int, string> $userAttachments
     * @param array<string, mixed>|null $repairability
     * @param array<string, mixed>|null $repairDraft
     * @param array<string, mixed>|null $costEstimate
     * @param array<int, array<string, mixed>> $recommendedShops
     */
    private function persistAuthenticatedTurn(
        ?int $requestedSessionId,
        string $deviceCategory,
        string $userMessage,
        string $assistantReply,
        array $userAttachments = [],
        ?array $repairability = null,
        ?array $repairDraft = null,
        ?array $costEstimate = null,
        ?string $modelGate = null,
        array $recommendedShops = [],
        bool $needsLocationPermission = false,
        array $matchedParts = [],
        ?array $storeSearch = null,
        ?array $assistantAction = null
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
            'attachments' => !empty($userAttachments) ? $userAttachments : null,
        ]);

        if (is_array($storeSearch)) {
            $storeSearch['auto_navigate'] = false;
        }

        $meta = array_filter([
            'repairability' => $repairability,
            'repair_draft' => $repairDraft,
            'cost_estimate' => $costEstimate,
            'model_gate' => $modelGate,
            'recommended_shops' => !empty($recommendedShops) ? $recommendedShops : null,
            'needs_location_permission' => $needsLocationPermission ? true : null,
            'matched_parts' => !empty($matchedParts) ? $matchedParts : null,
            'store_search' => $storeSearch,
            'assistant_action' => $assistantAction,
        ], fn ($v) => $v !== null);

        if (trim($assistantReply) !== '') {
            AIChatMessage::create([
                'ai_chat_session_id' => $session->id,
                'role' => 'assistant',
                'text' => $assistantReply,
                'metadata' => !empty($meta) ? $meta : null,
            ]);
        }

        $updates = [];
        if (strcasecmp((string) $session->device_category, 'Auto') === 0 && strcasecmp($deviceCategory, 'Auto') !== 0) {
            $updates['device_category'] = $deviceCategory;
        }
        $cleanTitle = trim($userMessage);
        if (in_array($session->title, ['New Chat', 'General Support'], true)) {
            if ($cleanTitle !== '') {
                $updates['title'] = mb_strlen($cleanTitle) > 38 ? mb_substr($cleanTitle, 0, 38) . '...' : $cleanTitle;
            } elseif (!empty($userAttachments)) {
                $updates['title'] = 'Device Photo Diagnostic';
            }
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
