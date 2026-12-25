<?php

namespace App\Http\Controllers;

use App\Models\DeliveryAgent;
use App\Models\DeliveryJob;
use App\Models\RepairShop;
use App\Models\RiderChatMessage;
use App\Models\User;
use App\Services\DeliveryLifecycleService;
use App\Services\NotificationHubService;
use App\Services\RealtimeBroadcastService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * ============================================================================
 * FEATURE R5: Real-Time Rider Support & Trip Chat
 * ============================================================================
 * Handles authenticated 1-on-1 real-time messaging between:
 *   - Admin / Operations Support <-> Any Rider (general support or job-scoped)
 *   - Customer <-> Active Assigned Rider (strictly job-scoped)
 *   - Vendor <-> Active Assigned Rider (strictly job-scoped)
 * ============================================================================
 */
class RiderChatController extends Controller
{
    public function __construct(private readonly RealtimeBroadcastService $realtime)
    {
    }

    /**
     * Render the Rider Chat workspace (or return JSON payload if requested).
     * Route: GET /support/rider-chat/{riderId}
     */
    public function index(Request $request, $riderId)
    {
        $user = $request->user();
        if (!$user) {
            return $this->unauthenticatedResponse($request);
        }

        $resolved = $this->resolveReadContext($request, $user, $riderId);
        if ($resolved instanceof JsonResponse || $resolved instanceof \Illuminate\Http\Response) {
            return $resolved;
        }

        [
            'agent' => $agent,
            'caller_role' => $callerRole,
            'selected_job' => $selectedJob,
            'eligible_jobs' => $eligibleJobs,
            'counterparts' => $counterparts,
            'active_counterpart' => $activeCounterpart,
            'chat_channel' => $chatChannel,
            'authorized_channels' => $authorizedChannels,
        ] = $resolved;

        $messagesQuery = $this->buildMessagesQuery(
            $user,
            $callerRole,
            $agent,
            $selectedJob,
            $activeCounterpart,
            $request->boolean('all_partners', false)
        );

        $messages = $messagesQuery->with(['sender', 'recipient'])->get();
        $messagesPayload = $messages
            ->map(fn (RiderChatMessage $m) => $m->toChatPayload((int) $agent->id))
            ->values()
            ->all();
        $activeJobsCount = $eligibleJobs->filter(fn (DeliveryJob $j) => $this->isActiveJob($j))->count();

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'status' => 'success',
                'data' => [
                    'rider_id' => (int) $agent->id,
                    'rider_user_id' => (int) $agent->user_id,
                    'delivery_job_id' => $selectedJob?->id,
                    'active_jobs_count' => $activeJobsCount,
                    'channel' => $chatChannel,
                    'channels' => $authorizedChannels,
                    'counterpart' => $activeCounterpart,
                    'counterparts' => $counterparts,
                    'messages' => $messagesPayload,
                ],
            ]);
        }

        return view('support.rider-chat', [
            'rider' => $agent,
            'riderId' => (int) $agent->id,
            'user' => $user,
            'callerRole' => $callerRole,
            'selectedJob' => $selectedJob,
            'selectedJobId' => $selectedJob?->id,
            'eligibleJobs' => $eligibleJobs,
            'activeJobsCount' => $activeJobsCount,
            'counterparts' => $counterparts,
            'activeCounterpart' => $activeCounterpart,
            'chatChannel' => $chatChannel,
            'authorizedChannels' => $authorizedChannels,
            'messages' => $messages,
            'messagesPayload' => $messagesPayload,
        ]);
    }

    /**
     * Poll / fetch JSON message history (optionally incremental via ?after_id=<id>).
     * Route: GET /support/rider-chat/{riderId}/messages
     */
    public function messages(Request $request, $riderId): JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['status' => 'error', 'message' => 'Unauthenticated.'], 401);
        }

        $resolved = $this->resolveReadContext($request, $user, $riderId, true);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        [
            'agent' => $agent,
            'caller_role' => $callerRole,
            'selected_job' => $selectedJob,
            'active_counterpart' => $activeCounterpart,
            'chat_channel' => $chatChannel,
        ] = $resolved;

        $hasExplicitPartnerFilter = $request->filled('partner_user_id') || $request->filled('recipient_role');
        $messagesQuery = $this->buildMessagesQuery(
            $user,
            $callerRole,
            $agent,
            $selectedJob,
            $activeCounterpart,
            !$hasExplicitPartnerFilter
        );

        if ($request->filled('after_id') && ctype_digit((string) $request->query('after_id'))) {
            $messagesQuery->where('id', '>', (int) $request->query('after_id'));
        }

        $messages = $messagesQuery->with(['sender', 'recipient'])->get();
        $messagesPayload = $messages
            ->map(fn (RiderChatMessage $m) => $m->toChatPayload((int) $agent->id))
            ->values()
            ->all();

        return response()->json([
            'status' => 'success',
            'data' => [
                'rider_id' => (int) $agent->id,
                'delivery_job_id' => $selectedJob?->id,
                'channel' => $chatChannel,
                'messages' => $messagesPayload,
            ],
        ]);
    }

    /**
     * Persist and broadcast a rider chat message over Pusher Channels.
     * Routes: POST /support/rider-chat/send | POST /api/support/rider-chat/send
     */
    public function sendMessage(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return $this->unauthenticatedResponse($request);
        }

        $isJsonRequest = $request->expectsJson() || $request->is('api/*');

        $rawMessage = $request->has('message')
            ? $request->input('message')
            : $request->input('message_text');

        $input = $request->all();
        $input['message'] = is_string($rawMessage) ? trim($rawMessage) : $rawMessage;
        if (isset($input['recipient_role']) && is_string($input['recipient_role'])) {
            $input['recipient_role'] = strtoupper(trim($input['recipient_role']));
        }

        $validator = Validator::make($input, [
            'rider_id' => 'nullable|integer|min:1',
            'delivery_agent_id' => 'nullable|integer|min:1',
            'delivery_job_id' => 'nullable|integer|exists:delivery_jobs,id',
            'recipient_role' => 'nullable|string|in:ADMIN,CUSTOMER,VENDOR,DELIVERY',
            'recipient_user_id' => 'nullable|integer|exists:users,id',
            'message' => 'required|string|min:1|max:2000',
        ], [
            'message.required' => 'Please enter a message before sending.',
            'message.min' => 'Message cannot be empty.',
            'message.max' => 'Message must not exceed 2000 characters.',
        ]);

        if ($validator->fails()) {
            return $this->validationErrorResponse($request, $validator->errors()->toArray(), $isJsonRequest);
        }

        $validated = $validator->validated();
        $callerRole = $this->normalizeRole($user->role);

        if (!in_array($callerRole, ['admin', 'delivery', 'customer', 'vendor'], true)) {
            return $this->forbiddenResponse($request, 'Your account role is not authorized for rider chat.', $isJsonRequest);
        }

        $job = null;
        if (!empty($validated['delivery_job_id'])) {
            $job = DeliveryJob::with([
                'deliveryAgent.user',
                'repairRequest.customer',
                'repairRequest.repairJob.shop.vendorProfile',
                'repairRequest.requestedShop.vendorProfile',
                'repairJob.shop.vendorProfile',
            ])->find((int) $validated['delivery_job_id']);
        }

        // Resolve target DeliveryAgent
        $rawRiderId = $validated['rider_id'] ?? $validated['delivery_agent_id'] ?? null;
        $agent = null;

        if ($rawRiderId !== null) {
            $agent = DeliveryAgent::with('user')->find((int) $rawRiderId)
                ?? DeliveryAgent::with('user')->where('user_id', (int) $rawRiderId)->first();
            if (!$agent || !$agent->user) {
                return $this->notFoundResponse($request, 'Courier profile not found.', $isJsonRequest);
            }
        } elseif ($job !== null) {
            if ($job->delivery_agent_id === null) {
                if ($callerRole === 'customer' && !$this->customerOwnsJob($user, $job)) {
                    return $this->forbiddenResponse($request, 'You are not authorized to message on this delivery job.', $isJsonRequest);
                }
                if ($callerRole === 'vendor' && !$this->vendorOwnsJob($user, $job)) {
                    return $this->forbiddenResponse($request, 'You are not authorized to message on this delivery job.', $isJsonRequest);
                }
                return $this->validationErrorResponse($request, [
                    'delivery_job_id' => ['This delivery job has not been assigned to a courier yet.'],
                ], $isJsonRequest);
            }

            $agent = $job->deliveryAgent;
            if (!$agent || !$agent->user) {
                return $this->notFoundResponse($request, 'Assigned courier profile not found.', $isJsonRequest);
            }
        } elseif ($callerRole === 'delivery') {
            $agent = DeliveryAgent::with('user')->where('user_id', $user->id)->first();
            if (!$agent || !$agent->user) {
                return $this->forbiddenResponse($request, 'Delivery partner profile is required.', $isJsonRequest);
            }
        } else {
            return $this->validationErrorResponse($request, [
                'rider_id' => ['Please specify a courier or delivery job for this message.'],
            ], $isJsonRequest);
        }

        // Enforce role + active-assignment authorization and resolve server-side sender_role / recipient_user_id
        $senderRole = 'CUSTOMER';
        $recipientUserId = null;

        if ($callerRole === 'admin') {
            $senderRole = 'ADMIN';
            $recipientUserId = (int) $agent->user_id;

            if ($job !== null) {
                if ($job->delivery_agent_id === null) {
                    return $this->validationErrorResponse($request, [
                        'delivery_job_id' => ['Cannot attach chat to an unassigned delivery job.'],
                    ], $isJsonRequest);
                }
                if ((int) $job->delivery_agent_id !== (int) $agent->id) {
                    return $this->validationErrorResponse($request, [
                        'delivery_job_id' => ['Selected delivery job belongs to another courier.'],
                    ], $isJsonRequest);
                }
            }
        } elseif ($callerRole === 'delivery') {
            $callerAgent = DeliveryAgent::with('user')->where('user_id', $user->id)->first();
            if (!$this->isApprovedActiveAgent($callerAgent) || (int) $callerAgent->id !== (int) $agent->id) {
                return $this->forbiddenResponse($request, 'Approved active courier credentials matching this thread are required.', $isJsonRequest);
            }

            $senderRole = 'DELIVERY';
            $requestedRecipientRole = $validated['recipient_role'] ?? null;
            $requestedRecipientUserId = isset($validated['recipient_user_id']) ? (int) $validated['recipient_user_id'] : null;

            if ($job === null) {
                if ($requestedRecipientRole !== null && $requestedRecipientRole !== 'ADMIN') {
                    return $this->forbiddenResponse($request, 'Select an active delivery job before messaging a customer or workshop.', $isJsonRequest);
                }
                if ($requestedRecipientUserId !== null) {
                    $isAdminTarget = User::where('id', $requestedRecipientUserId)->where('role', 'admin')->exists();
                    if (!$isAdminTarget) {
                        return $this->forbiddenResponse($request, 'General rider support messages can only be addressed to platform support.', $isJsonRequest);
                    }
                    $recipientUserId = $requestedRecipientUserId;
                } else {
                    $recipientUserId = $this->defaultSupportAdminId($user->id);
                }
            } else {
                if ($job->delivery_agent_id === null) {
                    return $this->validationErrorResponse($request, [
                        'delivery_job_id' => ['Cannot send trip chat for an unassigned delivery job.'],
                    ], $isJsonRequest);
                }
                if ((int) $job->delivery_agent_id !== (int) $callerAgent->id) {
                    return $this->forbiddenResponse($request, 'You can only message on trips assigned to you.', $isJsonRequest);
                }

                $participants = $this->jobParticipantsForRider($job);
                if ($requestedRecipientUserId !== null) {
                    if ($requestedRecipientUserId === $participants['customer_id']) {
                        $recipientUserId = $participants['customer_id'];
                    } elseif ($requestedRecipientUserId === $participants['vendor_user_id']) {
                        $recipientUserId = $participants['vendor_user_id'];
                    } elseif (User::where('id', $requestedRecipientUserId)->where('role', 'admin')->exists()) {
                        $recipientUserId = $requestedRecipientUserId;
                    } else {
                        return $this->forbiddenResponse($request, 'Recipient is not an authorized participant on this delivery trip.', $isJsonRequest);
                    }
                } elseif ($requestedRecipientRole === 'CUSTOMER') {
                    if (!$participants['customer_id']) {
                        return $this->forbiddenResponse($request, 'No active customer participant is available on this trip.', $isJsonRequest);
                    }
                    $recipientUserId = $participants['customer_id'];
                } elseif ($requestedRecipientRole === 'VENDOR') {
                    if (!$participants['vendor_user_id']) {
                        return $this->forbiddenResponse($request, 'No active workshop participant is available on this trip.', $isJsonRequest);
                    }
                    $recipientUserId = $participants['vendor_user_id'];
                } else {
                    $recipientUserId = $this->defaultSupportAdminId($user->id);
                }
            }
        } elseif ($callerRole === 'customer') {
            $senderRole = 'CUSTOMER';
            $activeJobs = $this->customerActiveJobsWithAgent($user, $agent);

            if ($job !== null) {
                if (!$this->customerOwnsJob($user, $job)) {
                    return $this->forbiddenResponse($request, 'You are not authorized to message on this delivery job.', $isJsonRequest);
                }
                if ($job->delivery_agent_id === null) {
                    return $this->validationErrorResponse($request, [
                        'delivery_job_id' => ['A courier has not been assigned to this delivery yet.'],
                    ], $isJsonRequest);
                }
                if (!$activeJobs->contains('id', $job->id)) {
                    return $this->forbiddenResponse($request, 'Chat is only available during an active delivery assignment with this courier.', $isJsonRequest);
                }
            } else {
                if ($activeJobs->count() === 1) {
                    $job = $activeJobs->first();
                } elseif ($activeJobs->count() === 0) {
                    return $this->forbiddenResponse($request, 'You can only message a courier currently assigned to your active order.', $isJsonRequest);
                } else {
                    return $this->validationErrorResponse($request, [
                        'delivery_job_id' => ['Please select which active delivery trip this message is for.'],
                    ], $isJsonRequest);
                }
            }

            $recipientUserId = (int) $agent->user_id;
        } elseif ($callerRole === 'vendor') {
            $senderRole = 'VENDOR';
            $activeJobs = $this->vendorActiveJobsWithAgent($user, $agent);

            if ($job !== null) {
                if (!$this->vendorOwnsJob($user, $job)) {
                    return $this->forbiddenResponse($request, 'You are not authorized to message on this delivery job.', $isJsonRequest);
                }
                if ($job->delivery_agent_id === null) {
                    return $this->validationErrorResponse($request, [
                        'delivery_job_id' => ['A courier has not been assigned to this delivery yet.'],
                    ], $isJsonRequest);
                }
                if (!$activeJobs->contains('id', $job->id)) {
                    return $this->forbiddenResponse($request, 'Chat is only available during an active delivery assignment for your workshop.', $isJsonRequest);
                }
            } else {
                if ($activeJobs->count() === 1) {
                    $job = $activeJobs->first();
                } elseif ($activeJobs->count() === 0) {
                    return $this->forbiddenResponse($request, 'You can only message a courier currently assigned to your workshop\'s active orders.', $isJsonRequest);
                } else {
                    return $this->validationErrorResponse($request, [
                        'delivery_job_id' => ['Please select which active delivery trip this message is for.'],
                    ], $isJsonRequest);
                }
            }

            $recipientUserId = (int) $agent->user_id;
        }

        $chatMessage = RiderChatMessage::create([
            'delivery_job_id' => $job?->id,
            'sender_user_id' => (int) $user->id,
            'sender_role' => $senderRole,
            'recipient_user_id' => (int) $recipientUserId,
            'message' => $validated['message'],
        ]);

        $chatMessage->load(['sender', 'recipient']);
        $payload = $chatMessage->toChatPayload((int) $agent->id);

        $chatChannel = $chatMessage->delivery_job_id !== null
            ? RealtimeBroadcastService::riderChatChannel(
                (int) $chatMessage->delivery_job_id,
                (int) $chatMessage->sender_user_id,
                (int) $chatMessage->recipient_user_id
            )
            : RealtimeBroadcastService::riderSupportChannel((int) $agent->id);

        $this->realtime->trigger([$chatChannel], 'rider-chat.message', $payload);
        $this->realtime->trigger("private-user.{$chatMessage->recipient_user_id}", 'rider-chat.message', $payload);

        $recipientUser = $chatMessage->recipient;
        if ($recipientUser && strtolower(trim((string) $recipientUser->role)) === 'admin') {
            $this->realtime->trigger('private-role.admins', 'rider-chat.message', $payload);

            try {
                $riderDisplay = $agent->applicant_name ?: ($agent->user?->name ?: ('Rider #' . $agent->id));
                $chatActionUrl = route('support.rider-chat.show', array_filter([
                    'riderId' => $agent->id,
                    'delivery_job_id' => $chatMessage->delivery_job_id,
                ], fn ($v) => $v !== null), false);

                app(NotificationHubService::class)->notifyAdmins(
                    sourceKey: 'moderation_disputes',
                    type: 'RIDER_CHAT_MESSAGE',
                    title: "Rider Support Message from {$riderDisplay}",
                    message: Str::limit((string) $chatMessage->message, 160),
                    actionUrl: $chatActionUrl,
                    severity: 'info',
                    meta: [
                        'rider_id' => (int) $agent->id,
                        'delivery_job_id' => $chatMessage->delivery_job_id,
                        'message_id' => (int) $chatMessage->id,
                    ]
                );
            } catch (\Throwable $e) {
                // Non-blocking admin bell notification
            }
        }

        if ($isJsonRequest) {
            return response()->json([
                'status' => 'success',
                'data' => $payload,
            ], 201);
        }

        return back()->with('success', 'Message sent.');
    }

    /**
     * Resolve target rider/job and enforce §4.3 + §4.4 read authorization.
     *
     * @return array<string, mixed>|JsonResponse|\Illuminate\Http\Response
     */
    private function resolveReadContext(Request $request, User $user, mixed $riderId, bool $forceJson = false): array|JsonResponse|\Illuminate\Http\Response
    {
        $isJson = $forceJson || $request->expectsJson() || $request->is('api/*');
        $riderIdStr = trim((string) $riderId);
        if ($riderIdStr === '' || !ctype_digit($riderIdStr) || (int) $riderIdStr <= 0) {
            return $this->notFoundResponse($request, 'Courier not found.', $isJson);
        }
        $riderIdInt = (int) $riderIdStr;

        $callerRole = $this->normalizeRole($user->role);
        if (!in_array($callerRole, ['admin', 'delivery', 'customer', 'vendor'], true)) {
            $exists = DeliveryAgent::where('id', $riderIdInt)->whereNotNull('user_id')->exists()
                || DeliveryJob::where('id', $riderIdInt)->exists()
                || DeliveryAgent::where('user_id', $riderIdInt)->exists();

            return $exists
                ? $this->forbiddenResponse($request, 'Your account role cannot access rider chat.', $isJson)
                : $this->notFoundResponse($request, 'Courier not found.', $isJson);
        }

        $requestedJobId = null;
        if ($request->filled('delivery_job_id')) {
            $rawJobId = trim((string) $request->query('delivery_job_id'));
            if (!ctype_digit($rawJobId) || (int) $rawJobId <= 0) {
                return $this->unprocessableResponse($request, 'Invalid delivery_job_id parameter.', $isJson);
            }
            $requestedJobId = (int) $rawJobId;
        }

        $agent = null;
        $selectedJob = null;

        if ($requestedJobId !== null) {
            $agent = DeliveryAgent::with('user')->find($riderIdInt)
                ?? DeliveryAgent::with('user')->where('user_id', $riderIdInt)->first();

            if (!$agent || !$agent->user) {
                return $this->notFoundResponse($request, 'Courier profile not found.', $isJson);
            }

            $job = DeliveryJob::with([
                'deliveryAgent.user',
                'repairRequest.customer',
                'repairRequest.repairJob.shop.vendorProfile',
                'repairRequest.requestedShop.vendorProfile',
                'repairJob.shop.vendorProfile',
            ])->find($requestedJobId);

            if ($callerRole === 'admin') {
                if (!$job) {
                    return $this->notFoundResponse($request, 'Delivery job not found.', $isJson);
                }
                if ($job->delivery_agent_id === null || (int) $job->delivery_agent_id !== (int) $agent->id) {
                    return $this->unprocessableResponse($request, 'Selected delivery job is unassigned or belongs to another courier.', $isJson);
                }
                $selectedJob = $job;
            } elseif ($callerRole === 'delivery') {
                $callerAgent = DeliveryAgent::with('user')->where('user_id', $user->id)->first();
                if (!$this->isApprovedActiveAgent($callerAgent) || (int) $callerAgent->id !== (int) $agent->id) {
                    return $this->forbiddenResponse($request, 'You are not authorized to access this courier chat.', $isJson);
                }
                if (!$job) {
                    return $this->notFoundResponse($request, 'Delivery job not found.', $isJson);
                }
                if ($job->delivery_agent_id === null) {
                    return $this->unprocessableResponse($request, 'Delivery job is not assigned to any courier.', $isJson);
                }
                if ((int) $job->delivery_agent_id !== (int) $callerAgent->id) {
                    return $this->forbiddenResponse($request, 'You can only view chats for trips assigned to you.', $isJson);
                }
                $selectedJob = $job;
            } elseif ($callerRole === 'customer') {
                $activeJobs = $this->customerActiveJobsWithAgent($user, $agent);
                if (!$job || !$activeJobs->contains('id', $job->id)) {
                    return $this->forbiddenResponse($request, 'You can only chat on your own active deliveries assigned to this courier.', $isJson);
                }
                $selectedJob = $job;
            } elseif ($callerRole === 'vendor') {
                $activeJobs = $this->vendorActiveJobsWithAgent($user, $agent);
                if (!$job || !$activeJobs->contains('id', $job->id)) {
                    return $this->forbiddenResponse($request, 'You can only chat on active deliveries for your workshop assigned to this courier.', $isJson);
                }
                $selectedJob = $job;
            }
        } else {
            // §4.3 Resolution Order when ?delivery_job_id is absent:
            // 1. DeliveryAgent::find($riderId)
            $agentById = DeliveryAgent::with('user')->find($riderIdInt);
            if ($agentById && $agentById->user && $this->isUserAuthorizedForAgent($user, $callerRole, $agentById)) {
                $agent = $agentById;
            }

            // 2. DeliveryJob::find($riderId)
            $jobById = null;
            if (!$agent) {
                $jobById = DeliveryJob::with([
                    'deliveryAgent.user',
                    'repairRequest.customer',
                    'repairRequest.repairJob.shop.vendorProfile',
                    'repairRequest.requestedShop.vendorProfile',
                    'repairJob.shop.vendorProfile',
                ])->find($riderIdInt);

                if (
                    $jobById
                    && $jobById->delivery_agent_id !== null
                    && $jobById->deliveryAgent?->user
                    && $this->isUserAuthorizedForJob($user, $callerRole, $jobById)
                ) {
                    $agent = $jobById->deliveryAgent;
                    $selectedJob = $jobById;
                }
            }

            // 3. Fallback: DeliveryAgent::where('user_id', $riderId)
            $agentByUserId = null;
            if (!$agent) {
                $agentByUserId = DeliveryAgent::with('user')->where('user_id', $riderIdInt)->first();
                if ($agentByUserId && $agentByUserId->user && $this->isUserAuthorizedForAgent($user, $callerRole, $agentByUserId)) {
                    $agent = $agentByUserId;
                }
            }

            // 4. Denied -> 403 if entity exists in DB (including unassigned DeliveryJob), else 404
            if (!$agent) {
                $agentExists = ($agentById && $agentById->user) || ($agentByUserId && $agentByUserId->user);
                $jobExists = $jobById !== null
                    && ($jobById->delivery_agent_id === null || $jobById->deliveryAgent?->user !== null);

                if ($agentExists || $jobExists) {
                    return $this->forbiddenResponse($request, 'You are not authorized to access this courier chat.', $isJson);
                }

                return $this->notFoundResponse($request, 'Courier chat target not found.', $isJson);
            }
        }

        // Gather eligible jobs & resolve default selectedJob for customer/vendor
        $eligibleJobs = $this->eligibleJobsForCaller($user, $callerRole, $agent);
        if (in_array($callerRole, ['customer', 'vendor'], true) && $selectedJob === null) {
            $selectedJob = $eligibleJobs->first();
            if (!$selectedJob) {
                return $this->forbiddenResponse($request, 'No active delivery assignment found with this courier.', $isJson);
            }
        }

        // Build authorized counterparts and Pusher channel(s)
        [$counterparts, $activeCounterpart, $chatChannel, $authorizedChannels] = $this->resolveCounterpartsAndChannels(
            $request,
            $user,
            $callerRole,
            $agent,
            $selectedJob
        );

        return [
            'agent' => $agent,
            'caller_role' => $callerRole,
            'selected_job' => $selectedJob,
            'eligible_jobs' => $eligibleJobs,
            'counterparts' => $counterparts,
            'active_counterpart' => $activeCounterpart,
            'chat_channel' => $chatChannel,
            'authorized_channels' => $authorizedChannels,
        ];
    }

    private function normalizeRole(?string $role): string
    {
        $r = strtolower(trim((string) $role));
        return $r === 'delivery_agent' ? 'delivery' : $r;
    }

    private function isApprovedActiveAgent(?DeliveryAgent $agent): bool
    {
        return $agent !== null
            && $agent->user !== null
            && $agent->user->is_active !== false
            && strtoupper((string) $agent->registration_status) === 'APPROVED'
            && strtoupper((string) $agent->status) !== 'SUSPENDED'
            && (bool) $agent->is_active;
    }

    private function isUserAuthorizedForAgent(User $user, string $callerRole, DeliveryAgent $agent): bool
    {
        if ($callerRole === 'admin') {
            return true;
        }
        if ($callerRole === 'delivery') {
            $callerAgent = DeliveryAgent::with('user')->where('user_id', $user->id)->first();
            return $this->isApprovedActiveAgent($callerAgent) && (int) $callerAgent->id === (int) $agent->id;
        }
        if ($callerRole === 'customer') {
            return $this->customerActiveJobsWithAgent($user, $agent)->isNotEmpty();
        }
        if ($callerRole === 'vendor') {
            return $this->vendorActiveJobsWithAgent($user, $agent)->isNotEmpty();
        }

        return false;
    }

    private function isUserAuthorizedForJob(User $user, string $callerRole, DeliveryJob $job): bool
    {
        if ($job->delivery_agent_id === null || !$job->deliveryAgent?->user) {
            return false;
        }

        if ($callerRole === 'admin') {
            return true;
        }
        if ($callerRole === 'delivery') {
            $callerAgent = DeliveryAgent::with('user')->where('user_id', $user->id)->first();
            return $this->isApprovedActiveAgent($callerAgent)
                && (int) $callerAgent->id === (int) $job->delivery_agent_id;
        }
        if ($callerRole === 'customer') {
            return $this->isActiveJob($job) && $this->customerOwnsJob($user, $job);
        }
        if ($callerRole === 'vendor') {
            return $this->isActiveJob($job) && $this->vendorOwnsJob($user, $job);
        }

        return false;
    }

    private function isActiveJob(DeliveryJob $job): bool
    {
        if (!in_array(strtoupper((string) $job->status), DeliveryLifecycleService::ACTIVE_STATUSES, true)) {
            return false;
        }

        $req = $job->repairRequest ?? $job->repairJob?->repairRequest;
        if ($req && in_array(strtoupper((string) $req->status), ['CANCELLED', 'REJECTED'], true)) {
            return false;
        }

        return true;
    }

    private function customerOwnsJob(User $user, DeliveryJob $job): bool
    {
        $req = $job->repairRequest ?? $job->repairJob?->repairRequest;
        return $req !== null && (int) $req->customer_id === (int) $user->id;
    }

    private function vendorOwnsJob(User $user, DeliveryJob $job): bool
    {
        $shopIds = RepairShop::whereHas('vendorProfile', fn ($q) => $q->where('user_id', $user->id))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($shopIds === []) {
            return false;
        }

        $req = $job->repairRequest ?? $job->repairJob?->repairRequest;
        $jobShopId = $job->repairJob?->shop_id ?? $req?->repairJob?->shop_id ?? $req?->requested_shop_id;

        return $jobShopId !== null && in_array((int) $jobShopId, $shopIds, true);
    }

    private function customerActiveJobsWithAgent(User $user, DeliveryAgent $agent): Collection
    {
        return DeliveryJob::with([
            'repairRequest.customer',
            'repairRequest.requestedShop.vendorProfile',
            'repairJob.shop.vendorProfile',
        ])
            ->where('delivery_agent_id', $agent->id)
            ->whereIn('status', DeliveryLifecycleService::ACTIVE_STATUSES)
            ->whereHas('repairRequest', function ($q) use ($user) {
                $q->where('customer_id', $user->id)
                    ->whereNotIn('status', ['CANCELLED', 'REJECTED']);
            })
            ->orderByDesc('updated_at')
            ->get();
    }

    private function vendorActiveJobsWithAgent(User $user, DeliveryAgent $agent): Collection
    {
        $shopIds = RepairShop::whereHas('vendorProfile', fn ($q) => $q->where('user_id', $user->id))
            ->pluck('id')
            ->all();

        if ($shopIds === []) {
            return collect();
        }

        return DeliveryJob::with([
            'repairRequest.customer',
            'repairRequest.requestedShop.vendorProfile',
            'repairJob.shop.vendorProfile',
        ])
            ->where('delivery_agent_id', $agent->id)
            ->whereIn('status', DeliveryLifecycleService::ACTIVE_STATUSES)
            ->where(function ($q) {
                $q->whereDoesntHave('repairRequest')
                    ->orWhereHas('repairRequest', fn ($rq) => $rq->whereNotIn('status', ['CANCELLED', 'REJECTED']));
            })
            ->where(function ($q) use ($shopIds) {
                $q->whereHas('repairJob', fn ($rjq) => $rjq->whereIn('shop_id', $shopIds))
                    ->orWhereHas('repairRequest', fn ($rq) => $rq->whereIn('requested_shop_id', $shopIds))
                    ->orWhereHas('repairRequest.repairJob', fn ($rjq) => $rjq->whereIn('shop_id', $shopIds));
            })
            ->orderByDesc('updated_at')
            ->get();
    }

    private function eligibleJobsForCaller(User $user, string $callerRole, DeliveryAgent $agent): Collection
    {
        if ($callerRole === 'customer') {
            return $this->customerActiveJobsWithAgent($user, $agent);
        }
        if ($callerRole === 'vendor') {
            return $this->vendorActiveJobsWithAgent($user, $agent);
        }

        $relations = [
            'repairRequest.customer',
            'repairRequest.requestedShop.vendorProfile',
            'repairJob.shop.vendorProfile',
        ];

        $activeJobs = DeliveryJob::with($relations)
            ->where('delivery_agent_id', $agent->id)
            ->whereRaw('UPPER(status) IN (?, ?, ?, ?, ?)', DeliveryLifecycleService::ACTIVE_STATUSES)
            ->where(function ($q) {
                $q->whereDoesntHave('repairRequest')
                    ->orWhereHas('repairRequest', fn ($rq) => $rq->whereRaw("UPPER(status) NOT IN ('CANCELLED', 'REJECTED')"));
            })
            ->orderByDesc('updated_at')
            ->get();

        $recentCompletedJobs = DeliveryJob::with($relations)
            ->where('delivery_agent_id', $agent->id)
            ->where(function ($q) {
                $q->whereRaw('UPPER(status) NOT IN (?, ?, ?, ?, ?)', DeliveryLifecycleService::ACTIVE_STATUSES)
                    ->orWhereHas('repairRequest', fn ($rq) => $rq->whereRaw("UPPER(status) IN ('CANCELLED', 'REJECTED')"));
            })
            ->orderByDesc('updated_at')
            ->take(15)
            ->get();

        return $activeJobs->concat($recentCompletedJobs)->values();
    }

    /**
     * @return array{customer_id: ?int, customer_name: ?string, vendor_user_id: ?int, vendor_name: ?string}
     */
    private function jobParticipantsForRider(DeliveryJob $job): array
    {
        if (!$this->isActiveJob($job)) {
            return [
                'customer_id' => null,
                'customer_name' => null,
                'vendor_user_id' => null,
                'vendor_name' => null,
            ];
        }

        $req = $job->repairRequest ?? $job->repairJob?->repairRequest;
        $shop = $job->repairJob?->shop ?? $req?->repairJob?->shop ?? $req?->requestedShop;
        $vendorUser = $shop?->vendorProfile?->user;

        return [
            'customer_id' => $req?->customer_id ? (int) $req->customer_id : null,
            'customer_name' => $req?->customer?->name ?: 'Customer',
            'vendor_user_id' => $vendorUser?->id ? (int) $vendorUser->id : null,
            'vendor_name' => $shop?->name ?: ($vendorUser?->name ?: 'Workshop'),
        ];
    }

    private function defaultSupportAdminId(?int $fallbackUserId = null): int
    {
        return (int) (
            User::where('email', 'delivery.admin@meramot.demo')->value('id')
            ?? User::where('role', 'admin')->orderBy('id')->value('id')
            ?? $fallbackUserId
        );
    }

    /**
     * Compute authorized counterpart tabs and Pusher channel(s) for the current view.
     *
     * @return array{0: list<array<string, mixed>>, 1: array<string, mixed>, 2: string, 3: list<string>}
     */
    private function resolveCounterpartsAndChannels(
        Request $request,
        User $user,
        string $callerRole,
        DeliveryAgent $agent,
        ?DeliveryJob $selectedJob
    ): array {
        $riderUserId = (int) $agent->user_id;
        $riderName = (string) ($agent->applicant_name ?: $agent->user?->name ?: 'Meramot Courier');

        if (in_array($callerRole, ['customer', 'vendor'], true)) {
            $channel = RealtimeBroadcastService::riderChatChannel((int) $selectedJob->id, (int) $user->id, $riderUserId);
            $counterpart = [
                'role' => 'DELIVERY',
                'user_id' => $riderUserId,
                'name' => $riderName,
                'label' => $riderName,
                'channel' => $channel,
            ];

            return [[$counterpart], $counterpart, $channel, [$channel]];
        }

        if ($callerRole === 'admin') {
            $channel = $selectedJob !== null
                ? RealtimeBroadcastService::riderChatChannel((int) $selectedJob->id, (int) $user->id, $riderUserId)
                : RealtimeBroadcastService::riderSupportChannel((int) $agent->id);

            $counterpart = [
                'role' => 'DELIVERY',
                'user_id' => $riderUserId,
                'name' => $riderName,
                'label' => $riderName,
                'channel' => $channel,
            ];

            $channels = [$channel];
            $supportChannel = RealtimeBroadcastService::riderSupportChannel((int) $agent->id);
            if (!in_array($supportChannel, $channels, true)) {
                $channels[] = $supportChannel;
            }

            return [[$counterpart], $counterpart, $channel, $channels];
        }

        // Caller is delivery/delivery_agent
        $supportAdminId = $this->defaultSupportAdminId($user->id);
        $supportChannel = $selectedJob !== null
            ? RealtimeBroadcastService::riderChatChannel((int) $selectedJob->id, $riderUserId, $supportAdminId)
            : RealtimeBroadcastService::riderSupportChannel((int) $agent->id);

        $counterparts = [[
            'role' => 'ADMIN',
            'user_id' => $supportAdminId,
            'name' => 'Meramot Support Desk',
            'label' => 'Support Desk',
            'channel' => $supportChannel,
        ]];

        if ($selectedJob !== null) {
            $participants = $this->jobParticipantsForRider($selectedJob);
            if ($participants['customer_id']) {
                $counterparts[] = [
                    'role' => 'CUSTOMER',
                    'user_id' => $participants['customer_id'],
                    'name' => $participants['customer_name'],
                    'label' => 'Customer: ' . $participants['customer_name'],
                    'channel' => RealtimeBroadcastService::riderChatChannel(
                        (int) $selectedJob->id,
                        $riderUserId,
                        $participants['customer_id']
                    ),
                ];
            }
            if ($participants['vendor_user_id']) {
                $counterparts[] = [
                    'role' => 'VENDOR',
                    'user_id' => $participants['vendor_user_id'],
                    'name' => $participants['vendor_name'],
                    'label' => 'Workshop: ' . $participants['vendor_name'],
                    'channel' => RealtimeBroadcastService::riderChatChannel(
                        (int) $selectedJob->id,
                        $riderUserId,
                        $participants['vendor_user_id']
                    ),
                ];
            }
        }

        $requestedPartnerRole = strtoupper(trim((string) $request->query('recipient_role', '')));
        $requestedPartnerUserId = $request->filled('partner_user_id') ? (int) $request->query('partner_user_id') : null;

        $activeCounterpart = null;
        if ($requestedPartnerUserId !== null) {
            foreach ($counterparts as $cp) {
                if ((int) $cp['user_id'] === $requestedPartnerUserId) {
                    $activeCounterpart = $cp;
                    break;
                }
            }
        }
        if ($activeCounterpart === null && $requestedPartnerRole !== '') {
            foreach ($counterparts as $cp) {
                if ($cp['role'] === $requestedPartnerRole) {
                    $activeCounterpart = $cp;
                    break;
                }
            }
        }
        if ($activeCounterpart === null) {
            if ($selectedJob !== null) {
                foreach ($counterparts as $cp) {
                    if ($cp['role'] === 'CUSTOMER') {
                        $activeCounterpart = $cp;
                        break;
                    }
                }
            }
            $activeCounterpart ??= $counterparts[0];
        }

        $authorizedChannels = array_values(array_unique(array_column($counterparts, 'channel')));
        $supportDirect = RealtimeBroadcastService::riderSupportChannel((int) $agent->id);
        if (!in_array($supportDirect, $authorizedChannels, true)) {
            $authorizedChannels[] = $supportDirect;
        }

        return [$counterparts, $activeCounterpart, $activeCounterpart['channel'], $authorizedChannels];
    }

    /**
     * Build strictly isolated message query for the authenticated caller.
     */
    private function buildMessagesQuery(
        User $user,
        string $callerRole,
        DeliveryAgent $agent,
        ?DeliveryJob $selectedJob,
        array $activeCounterpart,
        bool $allowAllPartnersOnJob = false
    ) {
        $riderUserId = (int) $agent->user_id;
        $query = RiderChatMessage::query()->orderBy('created_at')->orderBy('id');

        if (in_array($callerRole, ['customer', 'vendor'], true)) {
            return $query->where('delivery_job_id', $selectedJob->id)
                ->where(function ($q) use ($user, $riderUserId) {
                    $q->where(function ($q1) use ($user, $riderUserId) {
                        $q1->where('sender_user_id', $user->id)
                            ->where('recipient_user_id', $riderUserId);
                    })->orWhere(function ($q2) use ($user, $riderUserId) {
                        $q2->where('sender_user_id', $riderUserId)
                            ->where('recipient_user_id', $user->id);
                    });
                });
        }

        if ($callerRole === 'admin') {
            if ($selectedJob !== null) {
                return $query->where('delivery_job_id', $selectedJob->id)
                    ->where(function ($q) use ($riderUserId) {
                        $q->where('sender_user_id', $riderUserId)
                            ->orWhere('recipient_user_id', $riderUserId);
                    });
            }

            $adminIds = User::where('role', 'admin')->pluck('id')->all();
            return $query->whereNull('delivery_job_id')
                ->where(function ($q) use ($riderUserId, $adminIds) {
                    $q->where(function ($q1) use ($riderUserId, $adminIds) {
                        $q1->where('sender_user_id', $riderUserId)
                            ->whereIn('recipient_user_id', $adminIds ?: [-1]);
                    })->orWhere(function ($q2) use ($riderUserId, $adminIds) {
                        $q2->whereIn('sender_user_id', $adminIds ?: [-1])
                            ->where('recipient_user_id', $riderUserId);
                    });
                });
        }

        // Caller is delivery/delivery_agent
        if ($selectedJob === null) {
            $adminIds = User::where('role', 'admin')->pluck('id')->all();
            return $query->whereNull('delivery_job_id')
                ->where(function ($q) use ($riderUserId, $adminIds) {
                    $q->where(function ($q1) use ($riderUserId, $adminIds) {
                        $q1->where('sender_user_id', $riderUserId)
                            ->whereIn('recipient_user_id', $adminIds ?: [-1]);
                    })->orWhere(function ($q2) use ($riderUserId, $adminIds) {
                        $q2->whereIn('sender_user_id', $adminIds ?: [-1])
                            ->where('recipient_user_id', $riderUserId);
                    });
                });
        }

        $query->where('delivery_job_id', $selectedJob->id);

        if ($allowAllPartnersOnJob) {
            return $query->where(function ($q) use ($riderUserId) {
                $q->where('sender_user_id', $riderUserId)
                    ->orWhere('recipient_user_id', $riderUserId);
            });
        }

        if (($activeCounterpart['role'] ?? '') === 'ADMIN') {
            $adminIds = User::where('role', 'admin')->pluck('id')->all();
            return $query->where(function ($q) use ($riderUserId, $adminIds) {
                $q->where(function ($q1) use ($riderUserId, $adminIds) {
                    $q1->where('sender_user_id', $riderUserId)
                        ->whereIn('recipient_user_id', $adminIds ?: [-1]);
                })->orWhere(function ($q2) use ($riderUserId, $adminIds) {
                    $q2->whereIn('sender_user_id', $adminIds ?: [-1])
                        ->where('recipient_user_id', $riderUserId);
                });
            });
        }

        $partnerUserId = (int) ($activeCounterpart['user_id'] ?? 0);
        return $query->where(function ($q) use ($riderUserId, $partnerUserId) {
            $q->where(function ($q1) use ($riderUserId, $partnerUserId) {
                $q1->where('sender_user_id', $riderUserId)
                    ->where('recipient_user_id', $partnerUserId);
            })->orWhere(function ($q2) use ($riderUserId, $partnerUserId) {
                $q2->where('sender_user_id', $partnerUserId)
                    ->where('recipient_user_id', $riderUserId);
            });
        });
    }

    private function unauthenticatedResponse(Request $request)
    {
        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json(['status' => 'error', 'message' => 'Unauthenticated.'], 401);
        }

        return redirect('/login');
    }

    private function forbiddenResponse(Request $request, string $message, bool $isJson)
    {
        if ($isJson) {
            return response()->json(['status' => 'error', 'message' => $message], 403);
        }

        abort(403, $message);
    }

    private function notFoundResponse(Request $request, string $message, bool $isJson)
    {
        if ($isJson) {
            return response()->json(['status' => 'error', 'message' => $message], 404);
        }

        abort(404, $message);
    }

    private function unprocessableResponse(Request $request, string $message, bool $isJson)
    {
        if ($isJson) {
            return response()->json([
                'status' => 'error',
                'message' => $message,
                'errors' => ['delivery_job_id' => [$message]],
            ], 422);
        }

        abort(422, $message);
    }

    private function validationErrorResponse(Request $request, array $errors, bool $isJson)
    {
        if ($isJson) {
            $firstMessage = collect($errors)->flatten()->first() ?: 'The given data was invalid.';
            return response()->json([
                'status' => 'error',
                'message' => $firstMessage,
                'errors' => $errors,
            ], 422);
        }

        throw ValidationException::withMessages($errors);
    }
}
