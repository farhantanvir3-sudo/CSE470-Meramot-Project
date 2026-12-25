<?php

namespace App\Services;

use App\Models\AIChatMessage;
use App\Models\AIChatSession;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;

/**
 * ============================================================================
 * Mistri AI Chat Orchestrator Service (Week 4 Layered SoC + Week 8 Extract Class)
 * ============================================================================
 * Coordinates multimodal image extraction, conversation context resolution,
 * human-in-the-loop agent actions, FastAPI/Gemini AI invocation, fallback
 * diagnostics, and session persistence for AIChatController::sendMessage().
 * ============================================================================
 */
class MistriChatOrchestratorService
{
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
     * Orchestrate one full user diagnostic or action turn.
     *
     * @param  array<string, mixed>  $validated
     * @return array{status_code: int, payload: array<string, mixed>}
     */
    public function processUserTurn(array $validated, mixed $uploadedImages = [], ?User $user = null): array
    {
        $images = $this->extractImages($uploadedImages);
        $ctx = $this->gatherConversationContext($validated, $images['gemini_images'], $user);

        if ($ctx['unreleased_model'] === null && $ctx['can_attempt_agent_action']) {
            $agentResponse = $this->tryAgentActionTurn($validated, $ctx, $images['attachment_data_uris'], $user);
            if ($agentResponse !== null) {
                return ['status_code' => 200, 'payload' => $agentResponse];
            }
        }

        $aiResult = $this->invokeAiBackend($ctx, $validated);

        if ($aiResult['quota_exceeded']) {
            return $this->buildQuotaExceededResponse($aiResult['quota_message']);
        }

        if (is_array($aiResult['payload'])) {
            return [
                'status_code' => 200,
                'payload' => $this->finalizeAiPayloadResponse(
                    $aiResult['payload'],
                    $aiResult['repair_draft'],
                    $aiResult['repairability'],
                    $aiResult['tag_meta'],
                    $validated,
                    $ctx,
                    $images['attachment_data_uris'],
                    $user
                ),
            ];
        }

        return $this->buildFallbackResponse(
            $validated,
            $ctx,
            $images['attachment_data_uris'],
            $aiResult['connection_error'],
            $aiResult['upstream_status'],
            $user
        );
    }

    /**
     * Extract and normalize up to 3 uploaded images into base64 data URIs and Gemini inline payloads.
     *
     * @return array{attachment_data_uris: array<int, string>, gemini_images: array<int, array{mime_type: string, data: string}>}
     */
    public function extractImages(mixed $uploadedImages): array
    {
        $attachmentDataUris = [];
        $geminiImages = [];

        if ($uploadedImages instanceof UploadedFile) {
            $uploadedImages = [$uploadedImages];
        }

        if (!is_array($uploadedImages)) {
            return compact('attachmentDataUris', 'geminiImages');
        }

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

        return [
            'attachment_data_uris' => $attachmentDataUris,
            'gemini_images' => $geminiImages,
        ];
    }

    /**
     * Gather history, active device identity, location permissions, catalog/cost estimates, and intent flags.
     *
     * @param  array<string, mixed>  $validated
     * @param  array<int, array{mime_type: string, data: string}>  $geminiImages
     * @return array<string, mixed>
     */
    public function gatherConversationContext(array $validated, array $geminiImages, ?User $user = null): array
    {
        $rawUserMessage = trim((string) ($validated['user_message'] ?? ''));
        $promptMessage = $rawUserMessage !== ''
            ? $rawUserMessage
            : 'Please examine the attached photo(s) of my device, identify its brand/model and visible damage, tell me if it is repairable or possibly beyond repair under certain conditions, and suggest next steps.';

        $history = is_array($validated['history'] ?? null) ? $validated['history'] : [];
        $authUserId = $user?->id ?? Auth::id();
        [$userTurnsText, $conversationHasImages, $priorDraftAlreadyDelivered] = $this->parseHistoryAndSessionState(
            $history,
            $rawUserMessage,
            $geminiImages,
            $validated['session_id'] ?? null,
            $authUserId ? (int) $authUserId : null
        );

        $combinedUserText = implode("\n", array_filter(array_unique($userTurnsText)));
        $replyInBengali = $this->gemini->isBanglaOrBanglish(trim($combinedUserText . "\n" . $rawUserMessage));

        $askedForDraft = $rawUserMessage !== '' && preg_match(
            '/\b(prepare\s*(?:a\s*)?(?:repair\s*(?:request\s*)?)?draft|generate\s*(?:a\s*)?draft|create\s*(?:a\s*)?draft|fill\s*(?:the\s*)?form|(?:repair\s*request|request|draft)\s*(?:banay|baniye|bani|banao|toiri|koro|kore\s*dao|kore\s*deo|make|create)|form\s*(?:puron|filap))\b|(ড্রাফট|রিপেয়ার\s*রিকোয়েস্ট\s*(?:বানিয়ে|বানাও|তৈরি|করে))/iu',
            $rawUserMessage
        ) === 1;
        $askedForShops = $rawUserMessage !== '' && preg_match(
            '/\b(recommend|workshop|workshops|shop|shops|repair\s*shop|where\s*can\s*i\s*fix|nearest|nearby)\b|(kothay\s*thik|valo\s*dokan|dokan\s*kothay|কাছের\s*ওয়ার্কশপ|ওয়ার্কশপ|মেরামতের\s*দোকান|কোথায়\s*ঠিক)/iu',
            $rawUserMessage
        ) === 1;

        $requestedCategory = trim((string) ($validated['device_category'] ?? 'Auto'));
        $latestCat = $rawUserMessage !== '' ? $this->gemini->inferDeviceCategoryFromText($rawUserMessage) : null;
        $combinedCat = $combinedUserText !== '' ? $this->gemini->inferDeviceCategoryFromText($combinedUserText) : null;
        $inferredCategory = $latestCat ?? $combinedCat;
        $isAutoRequest = $requestedCategory === '' || strcasecmp($requestedCategory, 'Auto') === 0;
        $effectiveCategory = $isAutoRequest ? ($inferredCategory ?? 'Auto') : $requestedCategory;

        $convContext = $this->draftAndCost->resolveActiveConversationContext($userTurnsText, $rawUserMessage, $history, $effectiveCategory);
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

        $issueSource = $deviceSwitched ? $activeQuery : ($scopedFaultText !== '' ? $scopedFaultText : ($activeQuery !== '' ? $activeQuery : $combinedUserText));
        $inferredIssue = ($issueSource !== '' ? $this->gemini->inferIssueCategoryQuick($issueSource) : null)
            ?: ($combinedUserText !== '' ? $this->gemini->inferIssueCategoryQuick($combinedUserText) : null)
            ?: 'Other';

        $location = $this->resolveUserLocation($validated, $combinedUserText);
        $recommendedShops = $this->shopRecommender->recommend(
            $effectiveCategory === 'Auto' ? 'Other' : $effectiveCategory,
            $inferredIssue,
            $activeQuery !== '' ? $activeQuery : ($combinedUserText !== '' ? $combinedUserText : 'device photo inspection damage check'),
            $location['lat'],
            $location['lng'],
            $location['area'],
            $location['city'],
            3
        );

        $unreleasedScanText = !empty($latestIdentity['model_name']) ? $rawUserMessage : ($rawUserMessage !== '' ? $rawUserMessage : $activeQuery);
        $unreleasedModel = $this->specLookup->detectUnreleasedOrInvalidModel(
            $unreleasedScanText,
            (string) ($initialIdentity['brand'] ?? ''),
            (string) ($initialIdentity['model_name'] ?? '')
        );
        $isStraightforwardQuestion = ($unreleasedModel !== null)
            || $this->draftAndCost->isStraightforwardQuestionOnly($rawUserMessage, $scopedFaultText, $conversationHasImages && !$deviceSwitched, $askedForDraft);
        $activeConversationText = $deviceSwitched ? ($activeQuery !== '' ? $activeQuery : $rawUserMessage) : ($scopedFaultText !== '' ? $scopedFaultText : $combinedUserText);

        $redditText = $deviceSwitched ? $activeQuery : ($scopedFaultText !== '' ? $scopedFaultText : $combinedUserText);
        $redditInsights = ($redditText !== '' && $unreleasedModel === null) ? $this->redditLookup->lookup($effectiveCategory, $redditText, $replyInBengali) : null;
        $knownIssueHint = (is_array($redditInsights) && !empty($redditInsights['summary'])) ? [
            'commonality' => (string) ($redditInsights['commonality'] ?? 'reported'),
            'label' => (string) ($redditInsights['commonality_label'] ?? ''),
            'summary' => str_ireplace('reddit', 'reported repair history', (string) $redditInsights['summary']),
        ] : null;

        $initialGate = $this->draftAndCost->evaluateModelGate($initialIdentity, $rawUserMessage, $scopedFaultText, $conversationHasImages, $history);
        $storeSortMode = $this->detectStoreSortMode($rawUserMessage);
        $userAskedToShowListings = $unreleasedModel === null && $this->draftAndCost->userAskedToShowStoreListings($rawUserMessage);

        $brandArg = (string) ($initialIdentity['brand'] ?? '') !== '' ? (string) $initialIdentity['brand'] : (string) ($initialGate['brand'] ?? '');
        $modelArg = (string) ($initialIdentity['model_name'] ?? '') !== '' ? (string) $initialIdentity['model_name'] : (string) ($initialGate['model_name'] ?? '');

        $storeInventory = $unreleasedModel === null
            ? $this->draftAndCost->inspectStoreInventory((string) ($initialIdentity['device_type'] ?? 'Other'), $brandArg, $modelArg, $inferredIssue, $activeQuery !== '' ? $activeQuery : $promptMessage, $storeSortMode)
            : null;
        $costEstimateFull = $unreleasedModel === null
            ? $this->draftAndCost->estimateRepairCost($initialIdentity['device_type'], $brandArg, $modelArg, $inferredIssue, $activeQuery !== '' ? $activeQuery : $promptMessage, $redditInsights, $replyInBengali)
            : null;
        $publicCostEstimate = $costEstimateFull ? array_diff_key($costEstimateFull, ['prompt_context' => true]) : null;
        if ($isStraightforwardQuestion && ($unreleasedModel !== null || ($costEstimateFull !== null && empty($costEstimateFull['matched_parts_count'])))) {
            $publicCostEstimate = null;
        }

        return [
            'raw_user_message' => $rawUserMessage,
            'prompt_message' => $promptMessage,
            'history' => $history,
            'gemini_images' => $geminiImages,
            'conversation_has_images' => $conversationHasImages,
            'combined_user_text' => $combinedUserText,
            'reply_in_bengali' => $replyInBengali,
            'user_turn_count' => count($userTurnsText),
            'asked_for_draft' => $askedForDraft,
            'asked_for_shops' => $askedForShops,
            'explicitly_asked_for_action' => $askedForDraft || $askedForShops,
            'requested_category' => $requestedCategory,
            'is_auto_request' => $isAutoRequest,
            'inferred_category' => $inferredCategory,
            'effective_category' => $effectiveCategory,
            'conv_context' => $convContext,
            'initial_identity' => $initialIdentity,
            'device_switched' => $deviceSwitched,
            'active_query' => $activeQuery,
            'scoped_fault_text' => $scopedFaultText,
            'is_pure_followup' => $isPureFollowupOnSameDevice,
            'inferred_issue' => $inferredIssue,
            'location' => $location,
            'has_user_location' => $location['has_location'],
            'recommended_shops' => $recommendedShops,
            'unreleased_model' => $unreleasedModel,
            'is_straightforward_question' => $isStraightforwardQuestion,
            'active_conversation_text' => $activeConversationText,
            'reddit_insights' => $redditInsights,
            'known_issue_hint' => $knownIssueHint,
            'initial_gate' => $initialGate,
            'store_sort_mode' => $storeSortMode,
            'user_asked_to_show_listings' => $userAskedToShowListings,
            'store_inventory' => $storeInventory,
            'cost_estimate_full' => $costEstimateFull,
            'public_cost_estimate' => $publicCostEstimate,
            'can_attempt_agent_action' => $this->canAttemptAgentAction($geminiImages, $rawUserMessage),
        ];
    }

    /**
     * Invoke the local Python FastAPI AI microservice or fall back to direct Gemini HTTPS.
     *
     * @param  array<string, mixed>  $ctx
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public function invokeAiBackend(array $ctx, array $validated): array
    {
        $promptPackage = $this->gemini->buildChatPromptPackage(
            $ctx['effective_category'],
            $ctx['prompt_message'],
            $ctx['history'],
            $ctx['has_user_location'] ? $ctx['recommended_shops'] : [],
            $ctx['gemini_images'],
            $ctx['reddit_insights'] ?? [],
            $ctx['cost_estimate_full'],
            $ctx['is_straightforward_question'] ? null : $ctx['initial_gate'],
            $ctx['unreleased_model'] === null ? ($ctx['initial_identity']['gadget_context'] ?? null) : null,
            $ctx['has_user_location'],
            $ctx['unreleased_model'],
            $ctx['is_straightforward_question'],
            $ctx['store_inventory']
        );

        $payload = null;
        $upstreamStatus = null;
        $connectionError = null;
        $quotaExceeded = false;
        $quotaMessage = null;
        $repairDraft = null;
        $repairability = null;
        $tagMeta = null;

        $aiUrl = rtrim((string) config('services.ai_microservice.url', 'http://127.0.0.1:5000'), '/');
        if ($aiUrl !== '' && empty($ctx['gemini_images'])) {
            [$payload, $upstreamStatus, $connectionError, $quotaExceeded, $quotaMessage] = $this->callFastApiMicroservice(
                $aiUrl,
                $ctx,
                $validated,
                $promptPackage
            );
        }

        if (!is_array($payload) && !$quotaExceeded && $this->gemini->isConfigured()) {
            $direct = $this->gemini->chat(
                $ctx['effective_category'],
                $ctx['prompt_message'],
                $ctx['history'],
                $ctx['has_user_location'] ? $ctx['recommended_shops'] : [],
                $ctx['gemini_images'],
                $ctx['reddit_insights'] ?? [],
                $ctx['cost_estimate_full'],
                $ctx['is_straightforward_question'] ? null : $ctx['initial_gate'],
                $ctx['unreleased_model'] === null ? ($ctx['initial_identity']['gadget_context'] ?? null) : null,
                $ctx['has_user_location'],
                $ctx['unreleased_model'],
                $ctx['is_straightforward_question'],
                $ctx['store_inventory']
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

        return [
            'payload' => $payload,
            'upstream_status' => $upstreamStatus,
            'connection_error' => $connectionError,
            'quota_exceeded' => $quotaExceeded,
            'quota_message' => $quotaMessage,
            'repair_draft' => $repairDraft,
            'repairability' => $repairability,
            'tag_meta' => $tagMeta,
        ];
    }

    /**
     * Persist user + assistant messages into `ai_chat_sessions` / `ai_chat_messages` when authenticated.
     *
     * @param  array<int, string>  $userAttachments
     * @param  array<string, mixed>|null  $repairability
     * @param  array<string, mixed>|null  $repairDraft
     * @param  array<string, mixed>|null  $costEstimate
     * @param  array<int, array<string, mixed>>  $recommendedShops
     * @param  array<int, array<string, mixed>>  $matchedParts
     * @param  array<string, mixed>|null  $storeSearch
     * @param  array<string, mixed>|null  $assistantAction
     * @return array{id: int, title: string}|null
     */
    public function persistAssistantReply(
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
        ?array $assistantAction = null,
        ?User $user = null
    ): ?array {
        $userId = $user?->id ?? (Auth::check() ? Auth::id() : null);
        if (!$userId) {
            return null;
        }
        $userId = (int) $userId;

        $session = $requestedSessionId
            ? AIChatSession::where('id', $requestedSessionId)->where('user_id', $userId)->first()
            : null;

        if (!$session) {
            $sessionTitle = strcasecmp($deviceCategory, 'Auto') === 0 ? 'Repair Diagnostic' : ($deviceCategory . ' Hardware Diagnostic');
            $session = AIChatSession::firstOrCreate([
                'user_id' => $userId,
                'device_category' => $deviceCategory,
                'title' => $sessionTitle,
            ]);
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

        return ['id' => (int) $session->id, 'title' => (string) $session->title];
    }

    /**
     * @return array{0: array<int, string>, 1: bool, 2: bool}
     */
    private function parseHistoryAndSessionState(
        array $history,
        string $rawUserMessage,
        array $geminiImages,
        ?int $sessionId,
        ?int $authUserId
    ): array {
        $userTurnsText = [];
        $conversationHasImages = !empty($geminiImages);
        $priorDraftAlreadyDelivered = false;

        foreach ($history as $turn) {
            if (!is_array($turn)) {
                continue;
            }
            if (!empty($turn['has_images']) || !empty($turn['attachments'])) {
                $conversationHasImages = true;
            }
            $role = strtolower((string) ($turn['role'] ?? 'user'));
            if ($role === 'assistant' && !empty($turn['has_draft'])) {
                $priorDraftAlreadyDelivered = true;
            }
            if ($role === 'user' && !empty($turn['text'])) {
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

        if ($sessionId && $authUserId) {
            if (!$conversationHasImages) {
                $conversationHasImages = AIChatMessage::where('ai_chat_session_id', $sessionId)
                    ->whereHas('session', fn ($q) => $q->where('user_id', $authUserId))
                    ->whereNotNull('attachments')
                    ->exists();
            }
            if (!$priorDraftAlreadyDelivered) {
                $priorDraftAlreadyDelivered = AIChatMessage::where('ai_chat_session_id', $sessionId)
                    ->whereHas('session', fn ($q) => $q->where('user_id', $authUserId))
                    ->whereNotNull('metadata')
                    ->get(['metadata'])
                    ->contains(fn ($msg) => is_array($msg->metadata) && !empty($msg->metadata['repair_draft']));
            }
        }

        return [$userTurnsText, $conversationHasImages, $priorDraftAlreadyDelivered];
    }

    /**
     * @return array{lat: float|null, lng: float|null, city: string|null, area: string|null, has_location: bool}
     */
    private function resolveUserLocation(array $validated, string $combinedUserText): array
    {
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

        return [
            'lat' => $userLat,
            'lng' => $userLng,
            'city' => $userCity,
            'area' => $userArea,
            'has_location' => $hasUserLocation,
        ];
    }

    private function detectStoreSortMode(string $rawUserMessage): string
    {
        $rawLowerMsg = mb_strtolower($rawUserMessage);
        if (preg_match('/\b(cheap|cheapest|lowest|budget|affordable|kom|sosta)\b|(কম\s*দাম|সবচেয়ে\s*কম)/iu', $rawLowerMsg) === 1) {
            return 'cheapest';
        }
        if (preg_match('/\b(highest\s*rated|best\s*rated|top\s*rated)\b/i', $rawLowerMsg) === 1) {
            return 'highest_rated';
        }
        return 'relevance';
    }

    private function canAttemptAgentAction(array $geminiImages, string $rawUserMessage): bool
    {
        if (empty($geminiImages)) {
            return true;
        }
        if ($rawUserMessage === '' || $this->draftAndCost->isMetaControlMessage($rawUserMessage)) {
            return false;
        }
        $explicitAction = preg_match(
            '/\b(order|buy|purchase|add\s+to\s+cart|place\s+(?:an?\s+)?order|checkout|confirm\s+order|cancel\s+(?:my|the|this|latest|#)|accept\s+(?:the\s+)?(?:\w+\s+)?bid|(?:approve|decline|reject)\s+(?:the\s+)?(?:final\s+|bench\s+|workshop\s+|installation\s+)?quote|(?:submit|post|book|place)\s+(?:a\s+|this\s+|the\s+|my\s+)?repair\s*(?:request|booking|order)|(?:talk\s+to|message|contact|ask)\s+(?:the\s+)?(?:vendor|shop|seller)|(?:update|change|edit|modify)\s+(?:my|the)?\s*(?:order|repair\s*request|request)|(?:show|list|view|check|track)\s+(?:all\s+|my\s+|the\s+)?(?:active\s+|recent\s+)?orders?|my\s+orders?|did\s+(?:the\s+)?(?:vendor|shop|seller)\s+reply|(?:generate|draft|make|create|prepare|write)\s+(?:a\s+|an\s+|clean\s+)?(?:quote|quotation|estimate|bid)|(?:process|handle|prepare|manage|draft|check|show)\s+(?:(?:all|my|the)\s+)*(?:pending\s+|offline\s+)?(?:orders?|queue|requests?))\b|(অর্ডার\s*কর|কিনতে\s*চাই|কার্টে\s*যোগ|অর্ডার\s*ক্যানসেল|কোট\s*(?:তৈরি|অ্যাপ্রুভ|বাতিল|রিজেক্ট)|ভেন্ডরকে\s*(?:মেসেজ|জিজ্ঞেস|বল)|দোকানকে\s*(?:মেসেজ|জিজ্ঞেস)|আমার\s*অর্ডার|অর্ডার\s*দেখাও)/iu',
            $rawUserMessage
        ) === 1;
        $diagnosticQuestion = preg_match('/\b(should\s+i\s+(?:order|buy)|is\s+it\s+worth\s+(?:buying|ordering)|worth\s+(?:fixing|buying|ordering)|can\s+i\s+fix|what\s+is\s+wrong|diagnos(?:e|tic))\b/iu', $rawUserMessage) === 1;

        return $explicitAction && !$diagnosticQuestion;
    }

    private function tryAgentActionTurn(array $validated, array $ctx, array $attachmentDataUris, ?User $user): ?array
    {
        $agentResult = $this->agentActions->detectAndPrepareAction(
            $user ?? Auth::user(),
            $ctx['raw_user_message'],
            $ctx['history'],
            $ctx['conv_context'],
            $ctx['store_inventory'],
            $ctx['recommended_shops'],
            $ctx['has_user_location'],
            $ctx['reply_in_bengali'],
            $ctx['location']['lat'],
            $ctx['location']['lng'],
            $ctx['location']['area'],
            $ctx['location']['city']
        );

        if (!is_array($agentResult)) {
            return null;
        }

        $storeInventory = $ctx['store_inventory'];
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

        $sessionMeta = $this->persistAssistantReply(
            $validated['session_id'] ?? null,
            $ctx['inferred_category'] ?: $ctx['effective_category'],
            $ctx['raw_user_message'],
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
            $agentAction,
            $user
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
            'reply_language' => $ctx['reply_in_bengali'] ? 'bn' : 'en',
            'user_attachments' => $attachmentDataUris,
            'detected_device_category' => $ctx['inferred_category'] ?: $ctx['effective_category'],
        ];
        if ($sessionMeta) {
            $agentPayload['session_id'] = $sessionMeta['id'];
            $agentPayload['session_title'] = $sessionMeta['title'];
        }

        return $agentPayload;
    }

    /**
     * @return array{0: array<string, mixed>|null, 1: int|null, 2: string|null, 3: bool, 4: string|null}
     */
    private function callFastApiMicroservice(string $aiUrl, array $ctx, array $validated, array $promptPackage): array
    {
        $payload = null;
        $upstreamStatus = null;
        $connectionError = null;
        $quotaExceeded = false;
        $quotaMessage = null;

        try {
            $postData = [
                'device_category' => $ctx['is_auto_request'] ? ($ctx['inferred_category'] ?? 'Auto') : $validated['device_category'],
                'user_message' => $ctx['prompt_message'],
                'system_prompt' => $promptPackage['system_prompt'],
                'prompt_text' => $promptPackage['prompt_text'],
                'max_output_tokens' => $promptPackage['max_output_tokens'],
            ];
            if (!empty($ctx['history'])) {
                $postData['history'] = $ctx['history'];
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

        return [$payload, $upstreamStatus, $connectionError, $quotaExceeded, $quotaMessage];
    }

    /**
     * @return array{status_code: int, payload: array<string, mixed>}
     */
    private function buildQuotaExceededResponse(?string $quotaMessage): array
    {
        $aiStatus = $this->gemini->getAiStatus();
        $etaText = $aiStatus['eta_text'] ?? $this->gemini->quotaEtaText();
        $msg = $quotaMessage ?: ($this->gemini->quotaExceededMessage() ?: 'Daily AI quota limit reached (HTTP 429) on Google Gemini Free Tier.');

        return [
            'status_code' => 429,
            'payload' => [
                'status' => 'error',
                'error_code' => 'AI_QUOTA_EXCEEDED',
                'quota_exceeded' => true,
                'quota_message' => $msg,
                'reply' => $this->gemini->randomOfflineChatReply($etaText),
                'reset_at' => $aiStatus['reset_at'] ?? $this->gemini->quotaResetAt(),
                'retry_after_seconds' => $aiStatus['retry_after_seconds'] ?? $this->gemini->quotaRetryAfterSeconds(),
                'eta_text' => $etaText,
                'ai_status' => $aiStatus,
            ],
        ];
    }

    private function finalizeAiPayloadResponse(
        array $payload,
        ?array $repairDraft,
        ?array $repairability,
        ?array $tagMeta,
        array $validated,
        array $ctx,
        array $attachmentDataUris,
        ?User $user
    ): array {
        $effectiveCategory = $ctx['effective_category'];
        $replyInBengali = $ctx['reply_in_bengali'];

        if (!empty($payload['reply'])) {
            if ($tagMeta === null) {
                $tagMeta = $this->gemini->extractTagMetaFromReply((string) $payload['reply'], $replyInBengali);
            }
            [$cleanReply, $parsedDraft] = $this->gemini->extractRepairDraftFromReply((string) $payload['reply'], $effectiveCategory, $replyInBengali);
            $payload['reply'] = $cleanReply;
            if ($repairDraft === null && $parsedDraft !== null) {
                $repairDraft = $parsedDraft;
            }
        }

        [$finalIdentity, $finalGate, $costEstimateFull, $publicCostEstimate, $storeInventory] = $this->reconcileIdentityAndEstimates(
            $ctx,
            $repairDraft,
            $tagMeta
        );

        if ($repairability === null) {
            $draftForRepairability = $repairDraft ?? (!empty($tagMeta['repairability']) ? ['repairability' => $tagMeta['repairability']] : null);
            $repairability = $this->gemini->extractRepairability($draftForRepairability, (string) ($payload['reply'] ?? ''), $ctx['scoped_fault_text'], $replyInBengali);
        }

        [$needsMoreInfo, $modelGate, $repairDraft, $repairability, $publicCostEstimate, $payload] = $this->applyDiagnosticGateAndReplyGuards(
            $ctx,
            $finalIdentity,
            $finalGate,
            $repairDraft,
            $tagMeta,
            $repairability,
            $costEstimateFull,
            $publicCostEstimate,
            $storeInventory,
            $payload
        );

        $detectedCategory = $this->resolveDetectedCategory($repairDraft, $tagMeta, $ctx['inferred_category'], $effectiveCategory);
        if ($ctx['is_pure_followup'] && !$needsMoreInfo && in_array($modelGate, ['ready', 'sibling_fallback'], true)) {
            $repairDraft = null;
        }

        [$outShops, $needsLocPermission] = $this->resolveShopsAndPermissionFlag(
            $ctx['recommended_shops'],
            $ctx['has_user_location'],
            $ctx['asked_for_shops'],
            $needsMoreInfo,
            $ctx['is_pure_followup'],
            $ctx['is_straightforward_question'],
            $ctx['unreleased_model'] !== null,
            $repairDraft !== null
        );

        $outMatchedParts = ($ctx['unreleased_model'] === null && is_array($storeInventory['matched_parts'] ?? null)) ? $storeInventory['matched_parts'] : [];
        $outStoreSearch = ($ctx['unreleased_model'] === null && is_array($storeInventory['store_search'] ?? null))
            ? array_merge($storeInventory['store_search'], ['auto_navigate' => $ctx['user_asked_to_show_listings'] && !empty($storeInventory['store_search']['url'])])
            : null;

        $payload = array_merge($payload, [
            'recommended_shops' => $outShops,
            'needs_location_permission' => $needsLocPermission,
            'repair_draft' => $repairDraft,
            'cost_estimate' => $publicCostEstimate,
            'model_gate' => $modelGate,
            'needs_more_info' => $needsMoreInfo,
            'repairability' => $repairability,
            'matched_parts' => $outMatchedParts,
            'store_search' => $outStoreSearch,
            'assistant_action' => null,
            'reply_language' => $replyInBengali ? 'bn' : 'en',
            'user_attachments' => $attachmentDataUris,
            'detected_device_category' => $detectedCategory,
        ]);
        unset($payload['reddit_insights'], $payload['known_issue_hint']);

        if (is_string($payload['reply'] ?? null)) {
            $payload['reply'] = $this->sanitizeFinalReplyText($payload['reply'], $ctx, $publicCostEstimate);
        }

        $persistedStoreSearch = is_array($outStoreSearch) ? array_merge($outStoreSearch, ['auto_navigate' => false]) : null;
        $sessionMeta = $this->persistAssistantReply(
            $validated['session_id'] ?? null,
            $detectedCategory ?: $effectiveCategory,
            $ctx['raw_user_message'],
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
            null,
            $user
        );

        if ($sessionMeta) {
            $payload['session_id'] = $sessionMeta['id'];
            $payload['session_title'] = $sessionMeta['title'];
        }

        return $payload;
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: array<string, mixed>|null, 3: array<string, mixed>|null, 4: array<string, mixed>|null}
     */
    private function reconcileIdentityAndEstimates(array $ctx, ?array $repairDraft, ?array $tagMeta): array
    {
        $initialIdentity = $ctx['initial_identity'];
        $costEstimateFull = $ctx['cost_estimate_full'];
        $publicCostEstimate = $ctx['public_cost_estimate'];
        $storeInventory = $ctx['store_inventory'];

        $tagEntityHint = $repairDraft;
        if ($tagEntityHint === null && is_array($tagMeta) && !empty($tagMeta['model_name']) && empty($initialIdentity['has_specific_model'])) {
            $tagEntityHint = [
                'device_type' => $tagMeta['device_type'] ?? $ctx['effective_category'],
                'brand' => (string) ($tagMeta['brand'] ?? ''),
                'model_name' => (string) ($tagMeta['model_name'] ?? ''),
                'year' => (string) ($tagMeta['year'] ?? ''),
                'specs' => (string) ($tagMeta['specs'] ?? ''),
            ];
        }

        $identityText = $ctx['device_switched']
            ? $ctx['active_query']
            : ($ctx['scoped_fault_text'] !== '' ? $ctx['scoped_fault_text'] : $ctx['combined_user_text']);
        $finalIdentity = $this->draftAndCost->extractDeviceIdentity($identityText, $ctx['effective_category'], $tagEntityHint);
        if (empty($finalIdentity['has_specific_model']) && !empty($initialIdentity['has_specific_model'])) {
            $finalIdentity = $initialIdentity;
        }

        $finalGate = $this->draftAndCost->evaluateModelGate(
            $finalIdentity,
            $ctx['raw_user_message'],
            $ctx['scoped_fault_text'],
            $ctx['conversation_has_images'],
            $ctx['history']
        );

        if ($costEstimateFull === null || ($finalIdentity['model_name'] !== '' && $finalIdentity['model_name'] !== $initialIdentity['model_name'])) {
            $brandArg = $finalIdentity['brand'] !== '' ? $finalIdentity['brand'] : (string) ($finalGate['brand'] ?? '');
            $modelArg = $finalIdentity['model_name'] !== '' ? $finalIdentity['model_name'] : (string) ($finalGate['model_name'] ?? '');
            $issueArg = !empty($repairDraft['issue_category']) ? (string) $repairDraft['issue_category'] : $ctx['inferred_issue'];
            $queryArg = $ctx['active_query'] !== '' ? $ctx['active_query'] : $ctx['prompt_message'];

            $updatedCost = $this->draftAndCost->estimateRepairCost(
                $finalIdentity['device_type'],
                $brandArg,
                $modelArg,
                $issueArg,
                $queryArg,
                $ctx['reddit_insights'],
                $ctx['reply_in_bengali']
            );
            if ($updatedCost !== null) {
                $costEstimateFull = $updatedCost;
                $publicCostEstimate = ($ctx['is_straightforward_question'] && empty($updatedCost['matched_parts_count']))
                    ? null
                    : array_diff_key($updatedCost, ['prompt_context' => true]);
            }
            if ($ctx['unreleased_model'] === null) {
                $storeInventory = $this->draftAndCost->inspectStoreInventory(
                    $finalIdentity['device_type'],
                    $brandArg,
                    $modelArg,
                    $issueArg,
                    $queryArg,
                    $ctx['store_sort_mode']
                );
            }
        }

        return [$finalIdentity, $finalGate, $costEstimateFull, $publicCostEstimate, $storeInventory];
    }

    /**
     * @return array{0: bool, 1: string, 2: array<string, mixed>|null, 3: array<string, mixed>|null, 4: array<string, mixed>|null, 5: array<string, mixed>}
     */
    private function applyDiagnosticGateAndReplyGuards(
        array $ctx,
        array $finalIdentity,
        array $finalGate,
        ?array $repairDraft,
        ?array $tagMeta,
        ?array $repairability,
        ?array $costEstimateFull,
        ?array $publicCostEstimate,
        ?array $storeInventory,
        array $payload
    ): array {
        $needsMoreInfo = false;
        $modelGate = $finalGate['status'];
        $combinedUserText = $ctx['combined_user_text'];

        if ($ctx['is_straightforward_question']) {
            $repairDraft = null;
            $modelGate = 'info';
            $repairability = null;
            if ($ctx['unreleased_model'] !== null || ($costEstimateFull !== null && empty($costEstimateFull['matched_parts_count']))) {
                $publicCostEstimate = null;
            }
            $payload['reply'] = $this->guardStraightforwardReply($payload['reply'] ?? '', $ctx, $finalIdentity, $publicCostEstimate, $storeInventory);

            return [false, $modelGate, $repairDraft, $repairability, $publicCostEstimate, $payload];
        }

        $aiEmittedReadyDraft = !$ctx['asked_for_draft'] && $repairDraft !== null && empty($tagMeta['needs_more_info']);

        if ($aiEmittedReadyDraft) {
            if ($finalIdentity['has_specific_model'] || $finalGate['status'] === 'sibling_fallback') {
                $repairDraft = $this->draftAndCost->finalizeDraft($finalIdentity, $finalGate, $combinedUserText, $ctx['inferred_issue'], $repairDraft, $publicCostEstimate, $repairability);
            } elseif ($publicCostEstimate !== null) {
                $repairDraft['estimated_cost_min'] = $publicCostEstimate['min'];
                $repairDraft['estimated_cost_max'] = $publicCostEstimate['max'];
                $repairDraft['estimated_cost_formatted'] = $publicCostEstimate['formatted'];
            }
            $modelGate = !empty($repairDraft['model_uncertain']) ? 'sibling_fallback' : ($finalIdentity['has_specific_model'] ? 'ready' : $modelGate);
        } elseif ($ctx['asked_for_draft'] || in_array($finalGate['status'], ['ask_photo_for_model', 'sibling_fallback'], true)) {
            if (in_array($finalGate['status'], ['ask_model', 'ask_photo_for_model'], true)) {
                $repairDraft = null;
                $needsMoreInfo = true;
                $modelGate = $finalGate['status'];
                $replyLower = mb_strtolower((string) ($payload['reply'] ?? ''));
                $alreadyAsks = str_contains($replyLower, 'model') || str_contains($replyLower, 'মডেল') || str_contains($replyLower, 'photo') || str_contains($replyLower, 'ছবি');
                if (!$alreadyAsks) {
                    $payload['reply'] = $this->draftAndCost->buildSmartBackendReply(
                        $finalIdentity, $finalGate, $combinedUserText, $ctx['inferred_issue'], $publicCostEstimate,
                        $ctx['reddit_insights'], $ctx['recommended_shops'], $repairability, $ctx['conversation_has_images'],
                        $ctx['reply_in_bengali'], $ctx['raw_user_message'], $ctx['history'], $ctx['asked_for_draft'], $ctx['has_user_location']
                    );
                }
            } else {
                $modelGate = $finalGate['status'];
                $repairDraft = $this->draftAndCost->finalizeDraft(
                    $finalIdentity, $finalGate, $ctx['active_conversation_text'] !== '' ? $ctx['active_conversation_text'] : $ctx['prompt_message'],
                    $ctx['inferred_issue'], $repairDraft, $publicCostEstimate, $repairability
                );
            }
        } else {
            [$needsMoreInfo, $repairDraft] = $this->evaluateExploratoryTurn($ctx, $finalIdentity, $finalGate, $repairDraft, $tagMeta, $publicCostEstimate, $repairability);
        }

        if (!$ctx['has_user_location'] && is_string($payload['reply'] ?? null) && stripos($combinedUserText, 'banani') === false) {
            if (preg_match('/\bBanani\b|বনানী|ProTech Solutions/iu', $payload['reply']) === 1) {
                $payload['reply'] = $this->draftAndCost->buildSmartBackendReply(
                    $finalIdentity, $finalGate,
                    $ctx['device_switched'] ? $ctx['active_query'] : ($ctx['scoped_fault_text'] !== '' ? $ctx['scoped_fault_text'] : $combinedUserText),
                    $ctx['inferred_issue'], $publicCostEstimate, $ctx['reddit_insights'], $ctx['recommended_shops'],
                    $repairability, $ctx['conversation_has_images'], $ctx['reply_in_bengali'], $ctx['raw_user_message'],
                    $ctx['history'], $ctx['asked_for_draft'], false
                );
            }
        }

        return [$needsMoreInfo, $modelGate, $repairDraft, $repairability, $publicCostEstimate, $payload];
    }

    private function guardStraightforwardReply(
        string $liveReply,
        array $ctx,
        array $finalIdentity,
        ?array $publicCostEstimate,
        ?array $storeInventory
    ): string {
        $leakedBrokenTemplate = preg_match('/(^\s*[1১]\.\s*\*\*?(?:Likely issue|সম্ভাব্য সমস্যা)|Screen or display|ক্ষতিগ্রস্ত অংশে)/imu', $liveReply) === 1;
        $leakedUnsolicitedBanani = !$ctx['has_user_location']
            && stripos($ctx['combined_user_text'], 'banani') === false
            && mb_stripos($ctx['combined_user_text'], 'বনানী') === false
            && preg_match('/(\bBanani\b|বনানী)/iu', $liveReply) === 1;
        $missedUnreleased = $ctx['unreleased_model'] !== null
            && preg_match('/(unreleased|not\s+(?:yet\s+)?(?:been\s+)?(?:officially\s+)?released|skipped|does\s+not\s+exist|রিলিজ\s*হয়নি|বাজারে\s*আসেনি|বের\s*হয়নি)/iu', $liveReply) !== 1;
        $isVerifiedReleasedModel = $ctx['unreleased_model'] === null
            && !empty($finalIdentity['has_specific_model'])
            && !empty($finalIdentity['year'])
            && ((int) $finalIdentity['year'] <= (int) now()->year);
        $hallucinatedUnreleasedOnReleased = $ctx['unreleased_model'] === null
            && ($isVerifiedReleasedModel || stripos($liveReply, 'knowledge cutoff') !== false)
            && preg_match('/(\bknowledge\s+cutoff\b|\b(?:has|have|was)\s+not\s+(?:yet\s+)?(?:been\s+)?(?:officially\s+|commercially\s+)?released\b|\bnot\s+(?:yet\s+)?released\b|\bhasn\'t\s+(?:been\s+)?released\b|\bunreleased\s+(?:model|device)\b|এখনো[^\n।.]*রিলিজ\s*হয়নি|বাজারে\s*রিলিজ\s*হয়নি)/iu', $liveReply) === 1;
        $leakedLiteralActionWords = preg_match('/\b(show\s+listings|show\s+the\s+listings)\b/i', $liveReply) === 1;

        if (trim($liveReply) === '' || $leakedBrokenTemplate || $leakedUnsolicitedBanani || $missedUnreleased || $hallucinatedUnreleasedOnReleased || $leakedLiteralActionWords || $ctx['user_asked_to_show_listings']) {
            return $this->draftAndCost->buildStraightforwardAnswer(
                $finalIdentity,
                $ctx['active_query'] !== '' ? $ctx['active_query'] : $ctx['combined_user_text'],
                $ctx['inferred_issue'],
                $publicCostEstimate,
                $ctx['unreleased_model'],
                $ctx['recommended_shops'],
                $ctx['has_user_location'],
                $ctx['asked_for_shops'],
                $ctx['reply_in_bengali'],
                $storeInventory,
                $ctx['raw_user_message']
            );
        }

        return $liveReply;
    }

    /**
     * @return array{0: bool, 1: array<string, mixed>|null}
     */
    private function evaluateExploratoryTurn(
        array $ctx,
        array $finalIdentity,
        array $finalGate,
        ?array $repairDraft,
        ?array $tagMeta,
        ?array $publicCostEstimate,
        ?array $repairability
    ): array {
        $needsMoreInfo = false;
        if (is_array($tagMeta) && !empty($tagMeta['has_tag']) && (empty($tagMeta['ready']) || !empty($tagMeta['needs_more_info']))) {
            $needsMoreInfo = true;
        } elseif (
            !$ctx['explicitly_asked_for_action']
            && (!is_array($tagMeta) || empty($tagMeta['has_tag']))
            && $repairDraft === null
            && (
                ($ctx['user_turn_count'] < 2 && empty($ctx['gemini_images']) && mb_strlen($ctx['active_conversation_text']) < 55)
                || $this->gemini->isDiagnosticMessageAmbiguous($ctx['raw_user_message'], $ctx['active_conversation_text'], !empty($ctx['gemini_images']))
            )
        ) {
            $needsMoreInfo = true;
        }

        if ($needsMoreInfo) {
            return [true, null];
        }

        if ($repairDraft === null && $ctx['active_conversation_text'] !== '') {
            if (in_array($finalGate['status'], ['ask_model', 'ask_photo_for_model'], true)) {
                return [true, null];
            }
            $repairDraft = $this->draftAndCost->finalizeDraft(
                $finalIdentity, $finalGate, $ctx['active_conversation_text'], $ctx['inferred_issue'], null, $publicCostEstimate, $repairability
            );
        }

        return [false, $repairDraft];
    }

    private function resolveDetectedCategory(?array $repairDraft, ?array $tagMeta, ?string $inferredCategory, string $effectiveCategory): ?string
    {
        if (!empty($repairDraft['device_type'])) {
            $mapped = $this->gemini->mapDeviceTypeToChatCategory((string) $repairDraft['device_type']);
            if ($mapped !== 'Auto') {
                return $mapped;
            }
        }
        if (!empty($tagMeta['device_type'])) {
            $mapped = $this->gemini->mapDeviceTypeToChatCategory((string) $tagMeta['device_type']);
            if ($mapped !== 'Auto') {
                return $mapped;
            }
        }
        if ($inferredCategory !== null) {
            return $inferredCategory;
        }
        return strcasecmp($effectiveCategory, 'Auto') !== 0 ? $effectiveCategory : null;
    }

    private function sanitizeFinalReplyText(string $reply, array $ctx, ?array $publicCostEstimate): string
    {
        $reply = trim((string) preg_replace('/\bReddit\b/i', 'community reports', $reply));
        if (
            $ctx['unreleased_model'] === null
            && !$ctx['is_straightforward_question']
            && $publicCostEstimate !== null
            && !empty($publicCostEstimate['formatted'])
            && $this->gemini->isConfigured()
            && !preg_match('/([০-৯]{3,}\s*টাকা|৳|bdt|টাকা)/iu', $reply)
        ) {
            $costLine = $ctx['reply_in_bengali']
                ? "আনুমানিক মেরামত খরচ: যন্ত্রাংশের মান ও পরীক্ষার ওপর নির্ভর করে প্রায় **{$publicCostEstimate['formatted']}** হতে পারে।"
                : "Estimated workshop cost: typically **{$publicCostEstimate['formatted']}** depending on part grade and inspection.";
            $reply = rtrim($reply) . "\n\n" . $costLine;
        }
        return $reply;
    }

    /**
     * @return array{status_code: int, payload: array<string, mixed>}
     */
    private function buildFallbackResponse(
        array $validated,
        array $ctx,
        array $attachmentDataUris,
        ?string $connectionError,
        ?int $upstreamStatus,
        ?User $user
    ): array {
        $fbNeedsMoreInfo = false;
        $fbRepairDraft = null;
        $fbModelGate = $ctx['initial_gate']['status'];
        $fbRepairability = $this->gemini->extractRepairability(null, '', $ctx['combined_user_text'], $ctx['reply_in_bengali']);

        if ($ctx['is_straightforward_question']) {
            $fbModelGate = 'info';
            $fbRepairability = null;
            $smartFallbackReply = $this->draftAndCost->buildStraightforwardAnswer(
                $ctx['initial_identity'],
                $ctx['active_query'] !== '' ? $ctx['active_query'] : $ctx['combined_user_text'],
                $ctx['inferred_issue'],
                $ctx['public_cost_estimate'],
                $ctx['unreleased_model'],
                $ctx['recommended_shops'],
                $ctx['has_user_location'],
                $ctx['asked_for_shops'],
                $ctx['reply_in_bengali'],
                $ctx['store_inventory'],
                $ctx['raw_user_message']
            );
        } else {
            if (in_array($ctx['initial_gate']['status'], ['ask_model', 'ask_photo_for_model'], true)) {
                $fbNeedsMoreInfo = true;
            } elseif (!$ctx['is_pure_followup']) {
                $isAmbiguous = !$ctx['asked_for_draft'] && (
                    ($ctx['user_turn_count'] < 2 && !$ctx['conversation_has_images'] && mb_strlen($ctx['active_conversation_text']) < 55)
                    || $this->gemini->isDiagnosticMessageAmbiguous($ctx['raw_user_message'], $ctx['active_conversation_text'], $ctx['conversation_has_images'] && !$ctx['device_switched'])
                );
                if ($isAmbiguous) {
                    $fbNeedsMoreInfo = true;
                    $fbModelGate = 'clarify';
                } else {
                    $fbRepairDraft = $this->draftAndCost->finalizeDraft(
                        $ctx['initial_identity'],
                        $ctx['initial_gate'],
                        $ctx['active_conversation_text'] !== '' ? $ctx['active_conversation_text'] : $ctx['prompt_message'],
                        $ctx['inferred_issue'],
                        null,
                        $ctx['public_cost_estimate'],
                        $fbRepairability
                    );
                }
            }

            $smartFallbackReply = $this->draftAndCost->buildSmartBackendReply(
                $ctx['initial_identity'],
                $ctx['initial_gate'],
                $ctx['active_conversation_text'] !== '' ? $ctx['active_conversation_text'] : $ctx['prompt_message'],
                $ctx['inferred_issue'],
                $ctx['public_cost_estimate'],
                $ctx['reddit_insights'],
                $ctx['recommended_shops'],
                $fbRepairability,
                $ctx['conversation_has_images'] && !$ctx['device_switched'],
                $ctx['reply_in_bengali'],
                $ctx['raw_user_message'],
                $ctx['history'],
                $ctx['asked_for_draft'],
                $ctx['has_user_location']
            );
        }

        $detectedFallbackCategory = $ctx['inferred_category']
            ?: ($ctx['initial_identity']['device_type'] !== 'Other' ? $this->gemini->mapDeviceTypeToChatCategory($ctx['initial_identity']['device_type']) : 'Auto');
        [$fbShops, $fbNeedsLocPermission] = $this->resolveShopsAndPermissionFlag(
            $ctx['recommended_shops'],
            $ctx['has_user_location'],
            $ctx['asked_for_shops'],
            $fbNeedsMoreInfo,
            $ctx['is_pure_followup'],
            $ctx['is_straightforward_question'],
            $ctx['unreleased_model'] !== null,
            $fbRepairDraft !== null
        );

        $storeInventory = $ctx['store_inventory'];
        $fbMatchedParts = ($ctx['unreleased_model'] === null && is_array($storeInventory['matched_parts'] ?? null)) ? $storeInventory['matched_parts'] : [];
        $fbStoreSearch = ($ctx['unreleased_model'] === null && is_array($storeInventory['store_search'] ?? null))
            ? array_merge($storeInventory['store_search'], ['auto_navigate' => $ctx['user_asked_to_show_listings'] && !empty($storeInventory['store_search']['url'])])
            : null;
        $fbPersistedStoreSearch = is_array($fbStoreSearch) ? array_merge($fbStoreSearch, ['auto_navigate' => false]) : null;

        if ($this->gemini->isConfigured()) {
            $sessionMeta = $this->persistAssistantReply(
                $validated['session_id'] ?? null,
                $detectedFallbackCategory ?: $ctx['effective_category'],
                $ctx['raw_user_message'],
                $smartFallbackReply,
                $attachmentDataUris,
                $fbRepairability,
                $fbRepairDraft,
                $ctx['public_cost_estimate'],
                $fbModelGate,
                $fbShops,
                $fbNeedsLocPermission,
                $fbMatchedParts,
                $fbPersistedStoreSearch,
                null,
                $user
            );

            $resPayload = [
                'status' => 'success',
                'provider' => 'mistri-diagnostic-engine',
                'model_name' => 'mistri-db-triage',
                'reply' => $smartFallbackReply,
                'recommended_shops' => $fbShops,
                'needs_location_permission' => $fbNeedsLocPermission,
                'repair_draft' => $fbRepairDraft,
                'cost_estimate' => $ctx['public_cost_estimate'],
                'model_gate' => $fbModelGate,
                'needs_more_info' => $fbNeedsMoreInfo,
                'repairability' => $fbRepairability,
                'matched_parts' => $fbMatchedParts,
                'store_search' => $fbStoreSearch,
                'assistant_action' => null,
                'reply_language' => $ctx['reply_in_bengali'] ? 'bn' : 'en',
                'user_attachments' => $attachmentDataUris,
                'detected_device_category' => $detectedFallbackCategory,
            ];
            if ($sessionMeta) {
                $resPayload['session_id'] = $sessionMeta['id'];
                $resPayload['session_title'] = $sessionMeta['title'];
            }

            return ['status_code' => 200, 'payload' => $resPayload];
        }

        if ($connectionError !== null) {
            return [
                'status_code' => 503,
                'payload' => [
                    'status' => 'error',
                    'known_issue_hint' => $ctx['known_issue_hint'],
                    'fallback_reply' => $smartFallbackReply,
                    'repair_draft' => $fbRepairDraft,
                    'cost_estimate' => $ctx['public_cost_estimate'],
                    'model_gate' => $fbModelGate,
                    'recommended_shops' => $fbShops,
                    'repairability' => $fbRepairability,
                    'detected_device_category' => $detectedFallbackCategory,
                    'reply' => 'AI Service unavailable: ' . $connectionError,
                ],
            ];
        }

        return [
            'status_code' => $upstreamStatus ? 500 : 500,
            'payload' => [
                'status' => 'error',
                'error_code' => $this->gemini->lastUpstreamErrorCode() ?: 'AI_UPSTREAM_UNAVAILABLE',
                'error_hint' => $this->gemini->lastUpstreamErrorSummary(),
                'known_issue_hint' => $ctx['known_issue_hint'],
                'fallback_reply' => $smartFallbackReply,
                'repair_draft' => $fbRepairDraft,
                'cost_estimate' => $ctx['public_cost_estimate'],
                'model_gate' => $fbModelGate,
                'recommended_shops' => $fbShops,
                'matched_parts' => $fbMatchedParts,
                'store_search' => $fbStoreSearch,
                'repairability' => $fbRepairability,
                'detected_device_category' => $detectedFallbackCategory,
                'reply' => 'Our AI consultant is temporarily busy. Please create a direct repair request.',
            ],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $recommendedShops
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
            return [($askedForShops && $hasUserLocation) ? $recommendedShops : [], $askedForShops && !$hasUserLocation];
        }
        if ($needsMoreInfo || $isPureFollowupOnSameDevice) {
            return [[], false];
        }

        $shops = ($hasUserLocation || $askedForShops) ? $recommendedShops : [];
        $needsPermission = (!$hasUserLocation && ($hasDraft || $askedForShops));

        return [$shops, $needsPermission];
    }
}
