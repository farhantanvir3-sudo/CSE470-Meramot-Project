<?php

namespace App\Services;

use App\Http\Controllers\ServicePackageController;
use App\Http\Controllers\StatusTransitionController;
use App\Models\Bid;
use App\Models\Cart;
use App\Models\DeliveryJob;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\RepairJob;
use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\SparePartListing;
use App\Models\SparePartStockMovement;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\Tracking;
use App\Models\User;
use App\Models\VendorProfile;
use App\Support\InputSanitizer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Complete Human-in-the-Loop System Agent Service for Mistri AI.
 *
 * Architectural guarantee:
 * - `detectAndPrepareAction()` runs inside chat turns and is STRICTLY READ-ONLY:
 *   it prepares structured confirmation cards (`requires_manual_click: true`), smart
 *   cheapest/best-rated selections, and pre-filled vendor quotes without ever finalizing
 *   orders, payments, bids, quotes, cancellations, or vendor messages automatically.
 * - `executeConfirmedAction()` runs ONLY when the customer or vendor manually clicks
 *   the confirmation button on an action card (`POST /ai-consultant/actions/execute`),
 *   enforcing authentication, role checks, ownership guards, and server-side pricing.
 */
class MistriAgentActionService
{
    public function __construct(
        private readonly MistriDraftAndCostService $draftAndCost,
        private readonly MistriVendorQuoteService $vendorQuotes,
        private readonly MistriShopRecommenderService $shopRecommender,
        private readonly GadgetSpecLookupService $specLookup,
        private readonly GeminiHydrogenService $gemini
    ) {
    }

    /**
     * Detect whether the user's message requests a system action (customer order,
     * cancel/update, bid accept, quote response, vendor messaging, order list, or
     * vendor AI quote / batch queue). Returns null for normal diagnostic/price Q&A.
     *
     * @param  array<int, array<string, mixed>>  $history
     * @param  array<string, mixed>  $convContext
     * @param  array<string, mixed>|null  $storeInventory
     * @param  array<int, array<string, mixed>>  $recommendedShops
     * @return array{
     *   reply: string,
     *   assistant_action: array<string, mixed>,
     *   matched_parts?: array<int, array<string, mixed>>,
     *   store_search?: ?array<string, mixed>,
     *   recommended_shops?: array<int, array<string, mixed>>,
     *   needs_location_permission?: bool,
     *   model_gate: string
     * }|null
     */
    public function detectAndPrepareAction(
        ?User $user,
        string $rawMessage,
        array $history,
        array $convContext,
        ?array $storeInventory,
        array $recommendedShops,
        bool $hasUserLocation,
        bool $replyInBengali,
        ?float $userLat = null,
        ?float $userLng = null,
        ?string $userArea = null,
        ?string $userCity = null
    ): ?array {
        $msg = trim($rawMessage);
        if ($msg === '' || $this->draftAndCost->isMetaControlMessage($msg)) {
            return null;
        }

        // Never hijack pure listing browse requests ("Show the listings") or acknowledgements ("ok")
        if (
            $this->draftAndCost->userAskedToShowStoreListings($msg)
            || $this->draftAndCost->isPureAcknowledgement($msg)
        ) {
            return null;
        }

        // ── 1. VENDOR ROLE INTENTS (Quote Generator & Simultaneous Multi-Order Queue) ──
        if ($user && $user->role === 'vendor') {
            $wantsBatchQueue = preg_match(
                '/\b(process|handle|prepare|manage|draft|check|show)\s+(?:(?:all|my|the)\s+)*(?:pending\s+|offline\s+)?(?:orders?|queue|requests?|bids?|inquiries|tickets?)\b|\b(all\s+pending\s+orders?|pending\s+queue|offline\s+orders?|batch\s+quotes?|multi[\s\-]*order)\b|(সব\s*অর্ডার|পেন্ডিং\s*অর্ডার|অফলাইন\s*অর্ডার)/iu',
                $msg
            ) === 1;

            if ($wantsBatchQueue) {
                return $this->prepareVendorBatchQueueResponse($user, $msg, $replyInBengali);
            }

            $wantsVendorQuote = preg_match(
                '/\b(?:generate|draft|make|create|prepare|write)\s+(?:a\s+|an\s+|clean\s+)?(?:quote|quotation|estimate|bid|installation\s+quote)\b|\b(?:quote|bid)\s+(?:for|on)\s+(?:order|job|request|#)\s*#?\d+\b|(কোট\s*তৈরি|কোটেশন\s*বানাও|ড্রাফট\s*কোট)/iu',
                $msg
            ) === 1;

            if ($wantsVendorQuote) {
                return $this->prepareVendorQuoteDraftResponse($user, $msg, $replyInBengali);
            }
        }

        // ── 2. CHECK VENDOR REPLIES ──
        $wantsVendorReplies = preg_match(
            '/\b(did\s+(?:the\s+)?(?:vendor|shop|seller)\s+reply|check\s+(?:vendor|shop|seller)\s*(?:reply|replies|messages?)|vendor\s*(?:reply|replies|messages?)|any\s+reply\s+from\s+(?:the\s+)?(?:vendor|shop))\b|(ভেন্ডর\s*রিপ্লাই|দোকান\s*রিপ্লাই|ভেন্ডর\s*উত্তর\s*দিয়েছে)/iu',
            $msg
        ) === 1;

        if ($wantsVendorReplies) {
            return $this->prepareVendorRepliesResponse($user, $replyInBengali);
        }

        // ── 3. TALK TO VENDOR / MESSAGE SHOP ──
        $wantsMessageVendor = preg_match(
            '/\b(talk\s+to\s+(?:the\s+)?(?:vendor|shop|seller)|message\s+(?:the\s+)?(?:vendor|shop|seller)|contact\s+(?:the\s+)?(?:vendor|shop|seller)|ask\s+(?:the\s+)?(?:vendor|shop|seller)\b|send\s+(?:a\s+)?message\s+to\s+(?:the\s+)?(?:vendor|shop|seller))\b|(ভেন্ডরকে\s*(?:মেসেজ|জিজ্ঞেস|বল)|দোকানকে\s*(?:মেসেজ|জিজ্ঞেস))/iu',
            $msg
        ) === 1 || preg_match('/^\s*(?:ask|message)\s+[A-Z][\w\s&\'-]{2,35}\s+(?:about|if|whether|to|for)\b/i', $msg) === 1;

        if ($wantsMessageVendor) {
            return $this->prepareMessageVendorResponse($user, $msg, $convContext, $storeInventory, $replyInBengali);
        }

        // ── 4. LIST / TRACK ORDERS ──
        $wantsOrdersList = preg_match(
            '/\b(?:show|list|view|check|track|see|get|what\s+is\s+the\s+status\s+of|status\s+of)\s+(?:all\s+|my\s+|the\s+)?(?:active\s+|recent\s+)?(?:orders?|repair\s*requests?|order\s*#\d+|request\s*#\d+)\b|\bmy\s+orders?\b|\btrack\s*(?:order|request)?\s*#?\d+\b|(আমার\s*অর্ডার|অর্ডার\s*স্ট্যাটাস|অর্ডার\s*দেখাও)/iu',
            $msg
        ) === 1;

        if ($wantsOrdersList) {
            return $this->prepareOrdersListResponse($user, $msg, $replyInBengali);
        }

        // ── 5. CANCEL ORDER ──
        $wantsCancelOrder = preg_match(
            '/\b(cancel\s+(?:my\s+|the\s+|this\s+|latest\s+)?(?:order|repair\s*request|booking|request)(?:\s*#?\d+)?|cancel\s*#\d+)\b|(অর্ডার\s*ক্যানসেল|রিকোয়েস্ট\s*ক্যানসেল)/iu',
            $msg
        ) === 1;

        if ($wantsCancelOrder) {
            return $this->prepareCancelOrderResponse($user, $msg, $replyInBengali);
        }

        // ── 6. ACCEPT BID (Cheapest / Highest Rated / #ID) ──
        $wantsAcceptBid = preg_match(
            '/\b(accept\s+(?:the\s+)?(?:cheapest|lowest|best|highest[\s\-]*rated|first)?\s*(?:bid|quote|offer)(?:\s+(?:on|for)\s+(?:order|request)?\s*#?\d+)?|choose\s+(?:cheapest|highest[\s\-]*rated)\s+bid)\b|(সবচেয়ে\s*কম\s*বিড|বিড\s*(?:অ্যাক্সেপ্ট|গ্রহণ))/iu',
            $msg
        ) === 1;

        if ($wantsAcceptBid) {
            return $this->prepareAcceptBidResponse($user, $msg, $replyInBengali);
        }

        // ── 7. APPROVE / REJECT QUOTE OR INSTALLATION QUOTE ──
        $wantsRespondQuote = preg_match(
            '/\b(approve|accept|decline|reject|skip)\s+(?:the\s+)?(?:final\s+|bench\s+|workshop\s+|installation\s+)?quote\b|\bproceed\s+(?:with|without)\s+(?:the\s+)?installation(?:\s+quote)?\b|\bpart[\-\s]*only\b|(কোট\s*(?:অ্যাপ্রুভ|গ্রহণ|বাতিল|রিজেক্ট)|ইনস্টলেশন\s*সহ|পার্টস\s*শুধু)/iu',
            $msg
        ) === 1;

        if ($wantsRespondQuote) {
            return $this->prepareRespondQuoteResponse($user, $msg, $replyInBengali);
        }

        // ── 8. UPDATE ORDER DETAILS (Address / Phone / Notes) ──
        $wantsUpdateOrder = preg_match(
            '/\b(?:update|change|edit|modify|add\s+note\s+to)\s+(?:my\s+|the\s+)?(?:order|repair\s*request|request)(?:\s*#?\d+)?\b|\b(?:change|update)\s+(?:delivery\s+|pickup\s+)?(?:address|phone|number|notes?)\s+(?:on|for)\s+(?:order|request)?\s*#?\d+\b|(অর্ডার\s*(?:আপডেট|পরিবর্তন))/iu',
            $msg
        ) === 1;

        if ($wantsUpdateOrder) {
            return $this->prepareUpdateOrderResponse($user, $msg, $replyInBengali);
        }

        // ── 9. SUBMIT / BOOK A DIRECT REPAIR REQUEST ──
        $wantsSubmitRepair = preg_match(
            '/\b(submit|post|book|send|place)\s+(?:a\s+|this\s+|the\s+|my\s+)?repair\s*(?:request|booking|order)\b|\b(?:repair|fix)\s+(?:my\s+\w+\s+)?at\s+(?:the\s+)?(?:closest|nearest|highest[\s\-]*rated|best[\s\-]*rated|cheapest)\s+(?:shop|workshop)\b|(রিপেয়ার\s*রিকোয়েস্ট\s*(?:সাবমিট|পোস্ট|পাঠাও))/iu',
            $msg
        ) === 1;

        if ($wantsSubmitRepair) {
            return $this->prepareCreateRepairRequestResponse($user, $msg, $convContext, $recommendedShops, $hasUserLocation, $replyInBengali);
        }

        // ── 10. PLACE SPARE PART ORDER / ADD TO CART ──
        $wantsOrderSparePart = preg_match(
            '/\b(order|buy|purchase|add\s+to\s+cart|place\s+(?:an?\s+)?order|checkout|confirm\s+order)\b|(অর্ডার\s*কর|কিনতে\s*চাই|কার্টে\s*যোগ)/iu',
            $msg
        ) === 1;

        if ($wantsOrderSparePart) {
            // Never mistake pure "how much does X cost" or "is it in stock to buy?" info questions for an order intent
            $isPureInfoQuestion = preg_match(
                '/\b(how\s+much|what(?:\'s|\s+is)\s+the\s+price|where\s+(?:can|to)\s+(?:i\s+)?(?:buy|order)|available\s+to\s+buy)\b|(দাম\s*কত|কোথায়\s*কিনব)/iu',
                $msg
            ) === 1;

            if (!$isPureInfoQuestion) {
                return $this->prepareSparePartOrderResponse($user, $msg, $convContext, $storeInventory, $replyInBengali);
            }
        }

        // ── 11. SMART PICK CLOSEST HIGH-RATED SHOP (Permission-Aware!) ──
        $wantsSmartShop = preg_match(
            '/\b(closest|nearest|best[\s\-]*rated|highest[\s\-]*rated|top[\s\-]*rated)\s+(?:verified\s+)?(?:shop|shops|workshop|workshops)\b/iu',
            $msg
        ) === 1;

        if ($wantsSmartShop) {
            if (!$hasUserLocation) {
                $reply = $replyInBengali
                    ? 'আপনার কাছাকাছি সর্বোচ্চ রেটিংপ্রাপ্ত ওয়ার্কশপগুলো সঠিকভাবে খুঁজে দিতে নিচের **Allow Location** বাটনে ক্লিক করুন অথবা আপনার এলাকার নাম লিখে জানান।'
                    : 'To smartly pick the closest highest-rated workshops near you, please click **Allow Location** below or share your neighborhood/area name.';
                return [
                    'reply' => $reply,
                    'assistant_action' => [
                        'type' => 'location_needed',
                        'requires_manual_click' => false,
                    ],
                    'recommended_shops' => [],
                    'needs_location_permission' => true,
                    'model_gate' => 'action',
                ];
            }

            $ranked = $recommendedShops;
            usort($ranked, function ($a, $b) {
                $dDiff = (($a['distance_km'] ?? 999) <=> ($b['distance_km'] ?? 999));
                $rDiff = (($b['rating'] ?? 0) <=> ($a['rating'] ?? 0));
                if (abs((float) ($a['distance_km'] ?? 99) - (float) ($b['distance_km'] ?? 99)) <= 1.5 && $rDiff !== 0) {
                    return $rDiff;
                }
                return $dDiff !== 0 ? $dDiff : $rDiff;
            });

            $top = $ranked[0] ?? null;
            $reply = $top
                ? ($replyInBengali
                    ? "আপনার এলাকার সবচেয়ে কাছাকাছি ও সেরা রেটিংপ্রাপ্ত ওয়ার্কশপ: **{$top['name']}** ({$top['area']} • " . number_format((float) ($top['rating'] ?? 0), 1) . '★' . (isset($top['distance_km']) ? " • {$top['distance_km']} km" : '') . ')। নিচের তালিকা থেকে বেছে নিয়ে রিপেয়ার রিকোয়েস্ট পাঠাতে পারেন।'
                    : "Closest high-rated workshop near you: **{$top['name']}** ({$top['area']} • " . number_format((float) ($top['rating'] ?? 0), 1) . '★' . (isset($top['distance_km']) ? " • {$top['distance_km']} km" : '') . '). Review the options below to start your request.')
                : ($replyInBengali ? 'আপনার এলাকায় এই মুহূর্তে সক্রিয় ওয়ার্কশপ পাওয়া যায়নি।' : 'No active workshops matched right now.');

            return [
                'reply' => $reply,
                'assistant_action' => [
                    'type' => 'smart_shops',
                    'requires_manual_click' => false,
                    'shops' => $ranked,
                ],
                'recommended_shops' => $ranked,
                'needs_location_permission' => false,
                'model_gate' => 'action',
            ];
        }

        return null;
    }

    /**
     * Execute a confirmed, user-clicked action from Mistri AI.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws AuthorizationException|ValidationException
     */
    public function executeConfirmedAction(User $user, string $actionType, array $payload): array
    {
        return match ($actionType) {
            'customer_add_to_cart' => $this->execCustomerAddToCart($user, $payload),
            'customer_place_spare_part_order' => $this->execCustomerPlaceSparePartOrder($user, $payload),
            'customer_create_repair_request' => $this->execCustomerCreateRepairRequest($user, $payload),
            'customer_cancel_order' => $this->execCustomerCancelOrder($user, $payload),
            'customer_update_order' => $this->execCustomerUpdateOrder($user, $payload),
            'customer_accept_bid' => $this->execCustomerAcceptBid($user, $payload),
            'customer_respond_final_quote' => $this->execCustomerRespondFinalQuote($user, $payload),
            'customer_respond_installation_quote' => $this->execCustomerRespondInstallationQuote($user, $payload),
            'customer_message_vendor' => $this->execCustomerMessageVendor($user, $payload),
            'vendor_submit_bid' => $this->execVendorSubmitBid($user, $payload),
            'vendor_submit_final_quote' => $this->execVendorSubmitFinalQuote($user, $payload),
            'vendor_submit_installation_quote' => $this->execVendorSubmitInstallationQuote($user, $payload),
            'vendor_respond_direct_order' => $this->execVendorRespondDirectOrder($user, $payload),
            'vendor_reply_ticket' => $this->execVendorReplyTicket($user, $payload),
            default => throw ValidationException::withMessages([
                'action_type' => "Unsupported assistant action '{$actionType}'.",
            ]),
        };
    }

    // =========================================================================
    // PREPARE BUILDERS (READ-ONLY)
    // =========================================================================

    private function prepareVendorBatchQueueResponse(User $vendorUser, string $msg, bool $replyInBengali): array
    {
        $queue = $this->vendorQuotes->prepareBatchQueueForVendor($vendorUser, $msg);
        $total = (int) $queue['total_prepared'];

        if ($total === 0) {
            $reply = $replyInBengali
                ? 'এই মুহূর্তে আপনার শপগুলোতে কোনো পেন্ডিং ডাইরেক্ট অর্ডার, ইনস্টলেশন কোট, বেঞ্চ কোট, ওপেন বিড বা উত্তরহীন কাস্টমার মেসেজ নেই।'
                : 'Your shops currently have **0 pending orders, installation quotes, bench quotes, open bids, or unanswered customer messages** in queue.';
        } else {
            $counts = $queue['counts'];
            $parts = [];
            if ($counts['installation_quotes'] > 0) {
                $parts[] = "{$counts['installation_quotes']} installation quote(s)";
            }
            if ($counts['final_quotes'] > 0) {
                $parts[] = "{$counts['final_quotes']} bench quote(s)";
            }
            if ($counts['direct_orders'] > 0) {
                $parts[] = "{$counts['direct_orders']} direct order(s)";
            }
            if ($counts['marketplace_bids'] > 0) {
                $parts[] = "{$counts['marketplace_bids']} open request bid(s)";
            }
            if ($counts['customer_inquiries'] > 0) {
                $parts[] = "{$counts['customer_inquiries']} customer message(s)";
            }
            $breakdown = implode(', ', $parts);
            $reply = $replyInBengali
                ? "আপনার শপগুলোর জন্য একসাথে **{$total}টি পেন্ডিং কাজের ড্রাফট** ({$breakdown}) তৈরি করা হয়েছে। প্রতিটি আইটেম যাচাই করে নিচের বাটনে ম্যানুয়ালি ক্লিক করে পাঠান।"
                : "Prepared **{$total} pending queue item(s)** simultaneously ({$breakdown}). Review each draft below and click its confirmation button to send or accept.";
        }

        return [
            'reply' => $reply,
            'assistant_action' => [
                'type' => 'vendor_batch_queue',
                'requires_manual_click' => true,
                'total_prepared' => $total,
                'counts' => $queue['counts'],
                'items' => $queue['items'],
            ],
            'model_gate' => 'action',
        ];
    }

    private function prepareVendorQuoteDraftResponse(User $vendorUser, string $msg, bool $replyInBengali): array
    {
        $profile = VendorProfile::where('user_id', $vendorUser->id)->first();
        $shopIds = $profile ? $profile->shops()->pluck('id')->map(fn ($id) => (int) $id)->all() : [];

        $targetJob = null;
        $targetReq = null;
        $targetShop = null;
        $quoteType = 'final_quote';

        $explicitId = null;
        if (preg_match('/#\s*(\d+)/', $msg, $m)) {
            $explicitId = (int) $m[1];
        } elseif (preg_match('/\b(?:order|job|request)\s+(\d+)\b/i', $msg, $m)) {
            $explicitId = (int) $m[1];
        }

        $wantsBid = preg_match('/\b(bid|open\s*market)\b/i', $msg) === 1;
        $wantsInstallQuote = preg_match('/\binstallation\s*quote\b/i', $msg) === 1;

        if ($wantsInstallQuote) {
            $quoteType = 'installation_quote';
            $q = RepairRequest::with(['repairJob', 'requestedShop'])
                ->whereIn('requested_shop_id', $shopIds)
                ->where('source', 'DIRECT_SERVICE')
                ->where('status', RepairRequest::STATUS_PENDING);
            if ($explicitId) {
                $q->where('id', $explicitId);
            }
            $targetReq = $q->orderByDesc('id')->first();
            $targetJob = $targetReq?->repairJob;
            $targetShop = $targetReq?->requestedShop;
        } elseif ($wantsBid) {
            $quoteType = 'bid';
            $q = RepairRequest::query()
                ->whereIn('status', [RepairRequest::STATUS_PENDING, RepairRequest::STATUS_BIDDING]);
            if ($explicitId) {
                $q->where('id', $explicitId);
            }
            $targetReq = $q->orderByDesc('id')->first();
            $targetShop = RepairShop::whereIn('id', $shopIds)->first();
        } else {
            // Try owned RepairJob first (by job_id or repair_request_id)
            $jobQ = RepairJob::with(['repairRequest', 'shop'])->whereIn('shop_id', $shopIds);
            if ($explicitId) {
                $jobQ->where(function ($w) use ($explicitId) {
                    $w->where('id', $explicitId)->orWhere('repair_request_id', $explicitId);
                });
            }
            $targetJob = $jobQ->orderByDesc('id')->first();
            $targetReq = $targetJob?->repairRequest;
            $targetShop = $targetJob?->shop ?: RepairShop::whereIn('id', $shopIds)->first();

            if (!$targetJob && $explicitId) {
                // Check if explicit ID is an open BIDDING request for a bid quote
                $openReq = RepairRequest::whereIn('status', [RepairRequest::STATUS_PENDING, RepairRequest::STATUS_BIDDING])
                    ->find($explicitId);
                if ($openReq) {
                    $quoteType = 'bid';
                    $targetReq = $openReq;
                }
            }
        }

        // Security check: if explicit ID was supplied and not found among vendor-owned or open bidding targets
        if ($explicitId && !$targetJob && !$targetReq) {
            return [
                'reply' => $replyInBengali
                    ? "অর্ডার/জব #{$explicitId} আপনার শপের জন্য পাওয়া যায়নি বা আপনি এটিতে কোট করার অনুমতিপ্রাপ্ত নন।"
                    : "Order or job #{$explicitId} was not found in your owned workshop queue.",
                'assistant_action' => ['type' => 'notice', 'requires_manual_click' => false],
                'model_gate' => 'action',
            ];
        }

        $generated = $this->vendorQuotes->generateQuoteFromPrompt($msg, [
            'quote_type' => $quoteType,
            'repair_request' => $targetReq,
            'repair_job' => $targetJob,
            'shop' => $targetShop,
        ]);

        if ($quoteType === 'installation_quote' && $targetReq) {
            $execType = 'vendor_submit_installation_quote';
            $execPayload = [
                'repair_request_id' => (int) $targetReq->id,
                'quote_action' => 'quote',
                'quoted_installation_fee_per_unit' => $generated['quoted_installation_fee_per_unit'],
            ];
            $confirmLabel = 'Send Installation Quote to Customer';
        } elseif ($quoteType === 'bid' && $targetReq && $targetShop) {
            $execType = 'vendor_submit_bid';
            $execPayload = [
                'repair_request_id' => (int) $targetReq->id,
                'shop_id' => (int) $targetShop->id,
                'parts_items' => $generated['parts_items'],
                'labor_cost' => $generated['labor_cost'],
                'estimated_days' => $generated['estimated_days'],
                'technician_note' => $generated['diagnosis_notes'],
            ];
            $confirmLabel = 'Submit Bid Estimate';
        } elseif ($targetJob) {
            $execType = 'vendor_submit_final_quote';
            $execPayload = [
                'repair_job_id' => (int) $targetJob->id,
                'parts_items' => $generated['parts_items'],
                'labor_cost' => $generated['labor_cost'],
                'diagnosis_notes' => $generated['diagnosis_notes'],
            ];
            $confirmLabel = 'Send Final Quote to Customer';
        } else {
            $execType = null;
            $execPayload = [];
            $confirmLabel = null;
        }

        $totalStr = '৳' . number_format((float) $generated['total_amount'], 0);
        $reply = $replyInBengali
            ? "আপনার নির্দেশনা অনুযায়ী পরিষ্কার কোটেশন ড্রাফট তৈরি করা হয়েছে (**{$totalStr}**)। নিচে যাচাই করে **{$confirmLabel}** বাটনে ক্লিক করে গ্রাহকের কাছে পাঠান।"
            : "Prepared a clean itemized quote (**{$totalStr}**): {$generated['clean_customer_summary']} Review below and click the button to send it for customer approval.";

        return [
            'reply' => $reply,
            'assistant_action' => [
                'type' => 'vendor_quote_draft',
                'requires_manual_click' => $execType !== null,
                'execute_action_type' => $execType,
                'payload' => $execPayload,
                'quote_type' => $quoteType,
                'order_id' => $targetReq ? (int) $targetReq->id : null,
                'job_id' => $targetJob ? (int) $targetJob->id : null,
                'shop_id' => $targetShop ? (int) $targetShop->id : null,
                'shop_name' => $targetShop?->name,
                'quote' => $generated,
                'confirm_label' => $confirmLabel,
            ],
            'model_gate' => 'action',
        ];
    }

    private function prepareOrdersListResponse(?User $user, string $msg, bool $replyInBengali): array
    {
        if (!$user) {
            return $this->authRequiredResponse(
                $replyInBengali
                    ? 'আপনার অর্ডার ও রিপেয়ার রিকোয়েস্টের স্ট্যাটাস দেখতে অনুগ্রহ করে আগে সাইন ইন করুন।'
                    : 'Please sign in to view and manage your active orders and repair requests.'
            );
        }

        $explicitId = preg_match('/#?\b(\d+)\b/', $msg, $m) ? (int) $m[1] : null;
        $query = RepairRequest::with(['requestedShop', 'repairJob.shop', 'bids.shop'])
            ->where('customer_id', $user->id)
            ->orderByDesc('id');
        if ($explicitId) {
            $query->where('id', $explicitId);
        }

        $orders = $query->limit(8)->get()->map(function (RepairRequest $req) {
            $shopName = $req->repairJob?->shop?->name ?? $req->requestedShop?->name ?? 'Open Marketplace';
            $pricing = OrderPricingEngine::forRepairRequest($req);
            $activeBids = $req->bids->where('status', 'ACTIVE')->count();
            $installStatus = $pricing['installation_quote_status'] ?? 'NONE';
            $needsCustomerAction = strtoupper((string) $req->status) === RepairRequest::STATUS_WAITING_APPROVAL
                || in_array($installStatus, ['QUOTED', 'UNAVAILABLE'], true);

            return [
                'id' => (int) $req->id,
                'title' => (string) ($req->title ?: ($req->brand . ' ' . $req->model_name)),
                'status' => strtoupper((string) $req->status),
                'shop_name' => (string) $shopName,
                'total_payable' => round((float) ($pricing['total_payable'] ?? $req->quoted_final_amount ?? 0), 2),
                'active_bids_count' => $activeBids,
                'installation_quote_status' => $installStatus,
                'needs_customer_action' => $needsCustomerAction,
                'track_url' => '/requests/' . $req->id . '/track',
            ];
        })->values()->all();

        $count = count($orders);
        if ($count === 0) {
            $reply = $replyInBengali
                ? ($explicitId ? "আপনার অ্যাকাউন্টে অর্ডার #{$explicitId} পাওয়া যায়নি।" : 'আপনার অ্যাকাউন্টে এখনো কোনো অর্ডার বা রিপেয়ার রিকোয়েস্ট নেই।')
                : ($explicitId ? "Order #{$explicitId} was not found under your account." : "You don't have any repair requests or spare-part orders yet.");
        } else {
            $reply = $replyInBengali
                ? "আপনার সাম্প্রতিক **{$count}টি অর্ডার/রিকোয়েস্ট** নিচে দেওয়া হলো। যেকোনোটির ট্র্যাকিং লিংক বা চ্যাটে ক্যানসেল/আপডেট করতে পারেন।"
                : "Found **{$count} order(s)** on your account. You can open any order to track, or ask me to cancel, update, accept a bid, or approve/decline quotes.";
        }

        return [
            'reply' => $reply,
            'assistant_action' => [
                'type' => 'orders_list',
                'requires_manual_click' => false,
                'orders' => $orders,
            ],
            'model_gate' => 'action',
        ];
    }

    private function prepareSparePartOrderResponse(
        ?User $user,
        string $msg,
        array $convContext,
        ?array $storeInventory,
        bool $replyInBengali
    ): array {
        $lower = mb_strtolower($msg);
        $sortMode = 'relevance';
        if (preg_match('/\b(cheap|cheapest|lowest|budget|affordable|kom|sosta)\b|(কম\s*দাম|সবচেয়ে\s*কম)/iu', $lower)) {
            $sortMode = 'cheapest';
        } elseif (preg_match('/\b(highest\s*rated|best\s*rated|top\s*rated|best\s*seller)\b/iu', $lower)) {
            $sortMode = 'highest_rated';
        }

        // Parse quantity ("qty 3", "3 pcs", "2 units", "2 ta")
        $qty = 1;
        if (preg_match('/\b(?:qty|quantity)\s*[:=]?\s*(\d{1,3})\b|\b(\d{1,3})\s*(?:pcs?|pieces?|units?|ta)\b/i', $msg, $qm)) {
            $qty = max(1, min(100, (int) ($qm[1] ?: $qm[2])));
        }

        $includeInstallation = preg_match('/\b(with\s+installation|with\s+fitting|install\s+it|include\s+installation|fitting\s+soho|ইনস্টলেশন\s*সহ)\b/iu', $lower) === 1;
        $wantsCourier = preg_match('/\b(courier|deliver|delivery|shipping|home\s*delivery)\b/i', $lower) === 1;
        $wantsPickup = preg_match('/\b(pick\s*up|pickup|in[\s\-]*shop|walk[\s\-]*in|store\s*pickup)\b/i', $lower) === 1;

        $paymentMethod = 'CASH';
        if (preg_match('/\b(bkash|b-kash)\b|(বিকাশ)/iu', $lower)) {
            $paymentMethod = 'BKASH';
        } elseif (preg_match('/\b(card|visa|mastercard|debit|credit|pay(?:ing|ment)?\s+online|online\s+pay(?:ment)?)\b|(কার্ড|অনলাইন\s*পেমেন্ট)/iu', $lower)) {
            $paymentMethod = 'CARD';
        } elseif (preg_match('/\b(cash|cod|cash\s*on\s*delivery|pay\s*at\s*(?:store|shop))\b|(ক্যাশ|নগদ\s*টাকা)/iu', $lower)) {
            $paymentMethod = 'CASH';
        }

        $deliveryType = 'REGULAR';
        if (preg_match('/\b(express|urgent|same[\s\-]*day|fast\s*delivery|asap)\b|(এক্সপ্রেস|জরুরি|আজকের\s*মধ্যে)/iu', $lower)) {
            $deliveryType = 'EXPRESS';
        }

        $activeIdentity = $convContext['active_identity'] ?? [];
        $activeQuery = (string) ($convContext['active_query'] ?? $msg);
        $brand = (string) ($activeIdentity['brand'] ?? '');
        $modelName = (string) ($activeIdentity['model_name'] ?? '');
        $deviceType = (string) ($activeIdentity['device_type'] ?? 'Other');

        // Re-query store inventory using exact sortMode & active query (or inherit from context)
        $freshInv = $this->draftAndCost->inspectStoreInventory(
            $deviceType,
            $brand,
            $modelName,
            'Other',
            $activeQuery !== '' ? $activeQuery : $msg,
            $sortMode
        );
        $matchedParts = $freshInv['matched_parts'] ?? ($storeInventory['matched_parts'] ?? []);
        $storeSearch = $freshInv['store_search'] ?? ($storeInventory['store_search'] ?? null);

        if (empty($matchedParts)) {
            $reply = $replyInBengali
                ? 'অর্ডার তৈরি করার জন্য এই ডিভাইস/যন্ত্রাংশের কোনো সক্রিয় স্টককৃত লিস্টিং Meramot স্টোরে পাওয়া যায়নি। ডিভাইসের মডেল ও পার্টের নাম লিখুন অথবা একটি রিপেয়ার রিকোয়েস্ট পোস্ট করুন।'
                : 'No in-stock spare part listing matched that request in Meramot\'s store yet. Tell me the exact device model and part name (e.g. `order cheapest iPhone 16 Pro camera`), or ask to create a Repair Request.';
            return [
                'reply' => $reply,
                'assistant_action' => ['type' => 'notice', 'requires_manual_click' => false],
                'matched_parts' => [],
                'store_search' => $storeSearch,
                'model_gate' => 'action',
            ];
        }

        $pickedMeta = $matchedParts[0];
        /** @var SparePartListing|null $listing */
        $listing = SparePartListing::with(['shop.vendorProfile', 'shop.services', 'shop.servicePackages', 'warrantyCoverage'])
            ->where('is_active', true)
            ->where('stock_quantity', '>=', $qty)
            ->find((int) $pickedMeta['id']);

        if (!$listing || !$listing->shop) {
            $reply = $replyInBengali
                ? 'নির্বাচিত যন্ত্রাংশটির পর্যাপ্ত স্টক এই মুহূর্তে নেই। অনুগ্রহ করে স্টোর লিস্টিং থেকে অন্য একটি অপশন দেখুন।'
                : 'That listing does not currently have enough stock for your requested quantity. Please check the store search options below.';
            return [
                'reply' => $reply,
                'assistant_action' => ['type' => 'notice', 'requires_manual_click' => false],
                'matched_parts' => $matchedParts,
                'store_search' => $storeSearch,
                'model_gate' => 'action',
            ];
        }

        if (!$user) {
            return array_merge(
                $this->authRequiredResponse(
                    $replyInBengali
                        ? "**{$listing->title}** (৳" . number_format($listing->effectiveBasePrice(), 0) . " • {$listing->shop->name}) অর্ডার নিশ্চিত করতে অনুগ্রহ করে আগে সাইন ইন করুন।"
                        : "Found **{$listing->title}** (৳" . number_format($listing->effectiveBasePrice(), 0) . " at {$listing->shop->name}). Sign in first so you can review and confirm the order."
                ),
                ['matched_parts' => $matchedParts, 'store_search' => $storeSearch]
            );
        }

        $shop = $listing->shop;
        $variantOptions = [];
        $specOpt = null;
        if ($listing->has_specs) {
            $allSpecs = $listing->normalizedSpecOptions();
            foreach ($allSpecs as $opt) {
                $optStock = $listing->availableStock($opt['code']);
                $optBreakdown = $listing->calculatePricingBreakdown($qty, $opt['code']);
                $variantOptions[] = [
                    'code' => (string) $opt['code'],
                    'name' => (string) $opt['name'],
                    'subtitle' => (string) ($opt['subtitle'] ?? ''),
                    'unit_price' => round((float) $optBreakdown['effective_unit_price'], 2),
                    'stock' => $optStock,
                    'in_stock' => $optStock >= $qty,
                ];
            }
            // Pick first variant with sufficient stock for requested qty, then any stock > 0, then [0]
            foreach ($allSpecs as $opt) {
                if ($listing->availableStock($opt['code']) >= $qty) {
                    $specOpt = $opt;
                    break;
                }
            }
            if (!$specOpt) {
                foreach ($allSpecs as $opt) {
                    if ($listing->availableStock($opt['code']) > 0) {
                        $specOpt = $opt;
                        break;
                    }
                }
            }
            if (!$specOpt && !empty($allSpecs)) {
                $specOpt = $allSpecs[0];
            }
        }
        $specCode = $specOpt['code'] ?? null;
        $installPolicy = $listing->resolveInstallationPricing($shop);
        $maxInstallQty = $listing->maxInstallationQuantity();
        $canInstallBase = ($user->role !== 'vendor') && !empty($installPolicy['eligible']);
        $canInstall = $canInstallBase && $qty <= $maxInstallQty;
        $includeInstallation = $includeInstallation && $canInstall;

        $cartPreview = $this->buildSparePartCartArray($listing, $shop, $qty, $specCode, $includeInstallation, $user);
        $canStorePickup = !$shop->isPureSparePartsWholesaler() && $shop->supportsInShopRepair();
        $shopSupportsCourier = $shop->supportsCourierPickup();
        $canCourierDelivery = $includeInstallation ? $shopSupportsCourier : true;
        $requestedDeliveryMethod = ($wantsPickup && $canStorePickup && !$wantsCourier)
            ? OrderPricingEngine::METHOD_IN_SHOP
            : OrderPricingEngine::METHOD_COURIER;

        $customerLoc = array_filter([
            'city' => $user->city ?: ($shop->city ?: 'Dhaka'),
            'area' => $user->area ?: $shop->area,
        ]);

        // Auto-select best active voucher for this shop + subtotal
        $bestVoucherCode = null;
        $bestDiscount = 0.0;
        $ratePct = ServicePackageController::resolveCommissionRatePct($shop, $customerLoc, $cartPreview);
        $rawItemsSubtotal = collect($cartPreview)->sum(fn ($i) => ((float) $i['price']) * ((int) $i['quantity']));
        $prelimLogistics = OrderPricingEngine::resolveAndValidateLogistics(
            [
                'pickup_method' => $includeInstallation ? $requestedDeliveryMethod : OrderPricingEngine::METHOD_NONE,
                'return_method' => $requestedDeliveryMethod,
                'delivery_type' => $deliveryType,
            ],
            $cartPreview,
            $shop,
            $customerLoc,
            false
        );

        // Emit coerced delivery method & speed from OrderPricingEngine so in-shop-only workshops never emit COURIER
        $deliveryMethod = (string) ($prelimLogistics['return_method'] ?? $requestedDeliveryMethod);
        $resolvedDeliveryType = (string) ($prelimLogistics['delivery_type'] ?? $deliveryType);

        foreach ($shop->availableVouchers() as $voucher) {
            $eval = ServicePackageController::evaluateVoucher(
                $voucher->code,
                $rawItemsSubtotal,
                (float) ($prelimLogistics['logistics_total'] ?? 0),
                $shop,
                $user,
                $ratePct,
                $paymentMethod,
                (bool) ($prelimLogistics['needs_courier'] ?? false),
                false
            );
            if (!empty($eval['valid']) && (float) ($eval['discount'] ?? 0) > $bestDiscount) {
                $bestDiscount = (float) $eval['discount'];
                $bestVoucherCode = (string) $eval['code'];
            }
        }

        $pricing = OrderPricingEngine::calculateCartBreakdown(
            $cartPreview,
            $shop,
            $customerLoc,
            [
                'pickup_method' => $includeInstallation ? $deliveryMethod : OrderPricingEngine::METHOD_NONE,
                'return_method' => $deliveryMethod,
                'delivery_type' => $resolvedDeliveryType,
            ],
            $bestVoucherCode,
            $user,
            $paymentMethod,
            true,
            false
        );

        $unitPrice = round($listing->calculatePricingBreakdown($qty, $specCode)['effective_unit_price'], 2);
        $pickReason = $sortMode === 'cheapest'
            ? 'lowest in-stock price'
            : ($sortMode === 'highest_rated' ? 'highest seller rating' : 'best catalog match');

        $reply = $replyInBengali
            ? "আপনার জন্য সবচেয়ে উপযুক্ত অপশনটি বাছাই করা হয়েছে: **{$listing->title}** ({$shop->name}) — একক মূল্য **৳" . number_format($unitPrice, 0) . "**, মোট সম্ভাব্য পেমেন্ট **৳" . number_format((float) $pricing['total_payable'], 2) . "**। অর্ডার চূড়ান্ত করতে নিচের তথ্য যাচাই করে **Confirm & Place Order** বাটনে ক্লিক করুন।"
            : "Selected **{$listing->title}** from **{$shop->name}** ({$pickReason}) — ৳" . number_format($unitPrice, 0) . " × {$qty}, estimated total **৳" . number_format((float) $pricing['total_payable'], 2) . '**. Review details below and click **Confirm & Place Order** when ready.';

        return [
            'reply' => $reply,
            'assistant_action' => [
                'type' => 'prepare_spare_part_order',
                'requires_manual_click' => true,
                'execute_action_type' => 'customer_place_spare_part_order',
                'secondary_action_type' => 'customer_add_to_cart',
                'confirm_label' => 'Confirm & Place Order',
                'secondary_label' => 'Add to Cart & Checkout',
                'listing' => [
                    'id' => (int) $listing->id,
                    'title' => (string) $listing->title,
                    'slug' => (string) $listing->slug,
                    'url' => '/spare-parts/' . rawurlencode((string) $listing->slug),
                    'unit_price' => $unitPrice,
                    'stock_quantity' => (int) $listing->availableStock($specCode),
                    'spec_code' => $specCode,
                    'spec_name' => $specOpt['name'] ?? null,
                    'spec_label' => (string) ($listing->spec_label ?: 'Variant'),
                    'shop_id' => (int) $shop->id,
                    'shop_name' => (string) $shop->name,
                    'shop_rating' => round((float) ($shop->rating ?? 0), 2),
                    'shop_area' => (string) ($shop->area ?: ($shop->city ?? '')),
                    'can_store_pickup' => $canStorePickup,
                    'can_courier' => $canCourierDelivery,
                    'shop_supports_courier' => $shopSupportsCourier,
                    'installation_eligible' => $canInstallBase,
                    'max_install_qty' => $maxInstallQty,
                    'installation_mode' => (string) ($installPolicy['mode'] ?? 'NONE'),
                    'installation_fee_per_unit' => isset($installPolicy['fee_per_unit']) ? (float) $installPolicy['fee_per_unit'] : null,
                    'regular_delivery_fee' => round((float) ($prelimLogistics['regular_delivery_fee'] ?? 80.0), 2),
                    'express_delivery_fee' => round((float) ($prelimLogistics['express_delivery_fee'] ?? 150.0), 2),
                    'regular_leg_fee' => (float) OrderPricingEngine::REPAIR_REGULAR_LEG_FEE,
                    'express_leg_fee' => (float) OrderPricingEngine::REPAIR_EXPRESS_LEG_FEE,
                    'platform_fee_rate_pct' => round((float) $ratePct, 2),
                ],
                'variant_options' => $variantOptions,
                'selected_spec_code' => $specCode,
                'quantity' => $qty,
                'include_installation' => $includeInstallation,
                'delivery_method' => $deliveryMethod,
                'delivery_type' => $resolvedDeliveryType,
                'payment_method' => $paymentMethod,
                'contact_phone' => (string) ($user->phone ?? ''),
                'delivery_address' => (string) ($user->address ?? ''),
                'area' => (string) ($user->area ?? ''),
                'voucher_code' => $bestVoucherCode,
                'pricing' => [
                    'items_subtotal' => (float) $pricing['items_subtotal'],
                    'logistics_total' => (float) $pricing['logistics_total'],
                    'platform_fee' => (float) $pricing['platform_fee'],
                    'discount_amount' => (float) ($pricing['discount_amount'] ?? 0),
                    'total_payable' => (float) $pricing['total_payable'],
                ],
            ],
            'matched_parts' => $matchedParts,
            'store_search' => $storeSearch,
            'model_gate' => 'action',
        ];
    }

    private function prepareCreateRepairRequestResponse(
        ?User $user,
        string $msg,
        array $convContext,
        array $recommendedShops,
        bool $hasUserLocation,
        bool $replyInBengali
    ): array {
        $activeIdentity = $convContext['active_identity'] ?? [];
        $activeQuery = (string) ($convContext['active_query'] ?? $msg);
        $scopedFault = (string) ($convContext['scoped_fault_text'] ?? $msg);
        $issueCat = $this->gemini->inferIssueCategoryQuick($scopedFault . ' ' . $activeQuery) ?: 'Other';

        $gate = ['status' => !empty($activeIdentity['has_specific_model']) ? 'ready' : 'sibling_fallback'];
        $draft = $this->draftAndCost->finalizeDraft(
            $activeIdentity,
            $gate,
            trim($scopedFault . "\n" . $msg),
            $issueCat
        );

        if (!$user) {
            return array_merge(
                $this->authRequiredResponse(
                    $replyInBengali
                        ? 'সরাসরি রিপেয়ার রিকোয়েস্ট পোস্ট করতে অনুগ্রহ করে আগে সাইন ইন করুন।'
                        : 'Please sign in first to submit your repair request directly.'
                ),
                ['repair_draft' => $draft]
            );
        }

        $wantsClosestOrBestShop = preg_match('/\b(closest|nearest|best|highest[\s\-]*rated|top[\s\-]*rated)\b/i', $msg) === 1;
        $targetShop = null;
        if ($wantsClosestOrBestShop && $hasUserLocation && !empty($recommendedShops)) {
            $nonWholesalers = array_values(array_filter($recommendedShops, function ($s) {
                $shopModel = RepairShop::find((int) ($s['id'] ?? 0));
                return $shopModel && !$shopModel->isPureSparePartsWholesaler();
            }));
            $targetShop = $nonWholesalers[0] ?? null;
        }

        $needsLoc = $wantsClosestOrBestShop && !$hasUserLocation;
        $reply = $targetShop
            ? ($replyInBengali
                ? "আপনার **{$draft['brand']} {$draft['model_name']}**-এর রিপেয়ার রিকোয়েস্ট **{$targetShop['name']}**-এর জন্য প্রস্তুত করা হয়েছে। নিচের তথ্য যাচাই করে **Confirm & Post Repair Request** বাটনে ক্লিক করুন।"
                : "Prepared your Repair Request for **{$draft['brand']} {$draft['model_name']}** targeting **{$targetShop['name']}**. Review the details and click **Confirm & Post Repair Request** to submit.")
            : ($replyInBengali
                ? "আপনার **{$draft['brand']} {$draft['model_name']}**-এর রিপেয়ার রিকোয়েস্ট ড্রাফট তৈরি আছে। নিচে ফোন ও ঠিকানা যাচাই করে **Confirm & Post Repair Request** বাটনে ক্লিক করুন।"
                : "Prepared your Repair Request for **{$draft['brand']} {$draft['model_name']}** ({$draft['issue_category']}). Review your contact info and click **Confirm & Post Repair Request** to publish.");

        return [
            'reply' => $reply,
            'assistant_action' => [
                'type' => 'prepare_repair_request',
                'requires_manual_click' => true,
                'execute_action_type' => 'customer_create_repair_request',
                'confirm_label' => 'Confirm & Post Repair Request',
                'draft' => $draft,
                'target_shop' => $targetShop,
                'service_mode' => 'walk_in',
                'contact_phone' => (string) ($user->phone ?? ''),
                'pickup_address' => (string) ($user->address ?? ''),
                'area' => (string) ($user->area ?? ''),
                'city' => (string) ($user->city ?? ''),
            ],
            'recommended_shops' => $hasUserLocation ? $recommendedShops : [],
            'needs_location_permission' => $needsLoc,
            'model_gate' => 'action',
        ];
    }

    private function prepareCancelOrderResponse(?User $user, string $msg, bool $replyInBengali): array
    {
        if (!$user) {
            return $this->authRequiredResponse(
                $replyInBengali
                    ? 'অর্ডার ক্যানসেল করতে অনুগ্রহ করে আগে সাইন ইন করুন।'
                    : 'Please sign in first to cancel one of your orders.'
            );
        }

        $req = $this->findCustomerTargetOrder($user, $msg);
        if (!$req) {
            return [
                'reply' => $replyInBengali ? 'আপনার অ্যাকাউন্টে ক্যানসেল করার মতো অর্ডার পাওয়া যায়নি।' : 'I could not find a matching order under your account.',
                'assistant_action' => ['type' => 'notice', 'requires_manual_click' => false],
                'model_gate' => 'action',
            ];
        }

        $status = strtoupper((string) $req->status);
        $allowed = in_array(RepairRequest::STATUS_CANCELLED, RepairRequest::$validTransitions[$status] ?? [], true);
        if (!$allowed) {
            return [
                'reply' => $replyInBengali
                    ? "অর্ডার #{$req->id} ({$req->title}) বর্তমানে **{$status}** অবস্থায় আছে, তাই এটি এখন ক্যানসেল করা যাবে না।"
                    : "Order #{$req->id} ({$req->title}) is currently **{$status}** and cannot be cancelled at this stage.",
                'assistant_action' => [
                    'type' => 'orders_list',
                    'requires_manual_click' => false,
                    'orders' => [[
                        'id' => (int) $req->id,
                        'title' => (string) $req->title,
                        'status' => $status,
                        'shop_name' => (string) ($req->requestedShop?->name ?? 'Open Marketplace'),
                        'total_payable' => round((float) ($req->quoted_final_amount ?? 0), 2),
                        'track_url' => '/requests/' . $req->id . '/track',
                    ]],
                ],
                'model_gate' => 'action',
            ];
        }

        $reply = $replyInBengali
            ? "আপনি কি অর্ডার **#{$req->id} ({$req->title})** (স্ট্যাটাস: {$status}) ক্যানসেল করতে চান? নিশ্চিত করতে নিচের **Confirm Cancellation** বাটনে ক্লিক করুন।"
            : "Ready to cancel Order **#{$req->id} — {$req->title}** (Status: **{$status}**). Click **Confirm Cancellation** below to proceed.";

        return [
            'reply' => $reply,
            'assistant_action' => [
                'type' => 'confirm_cancel_order',
                'requires_manual_click' => true,
                'execute_action_type' => 'customer_cancel_order',
                'confirm_label' => 'Confirm Cancellation',
                'order' => [
                    'id' => (int) $req->id,
                    'title' => (string) $req->title,
                    'status' => $status,
                    'shop_name' => (string) ($req->repairJob?->shop?->name ?? $req->requestedShop?->name ?? 'Open Marketplace'),
                    'total_payable' => round((float) ($req->quoted_final_amount ?? 0), 2),
                    'track_url' => '/requests/' . $req->id . '/track',
                ],
                'reason' => '',
            ],
            'model_gate' => 'action',
        ];
    }

    private function prepareUpdateOrderResponse(?User $user, string $msg, bool $replyInBengali): array
    {
        if (!$user) {
            return $this->authRequiredResponse(
                $replyInBengali ? 'অর্ডার আপডেট করতে সাইন ইন করুন।' : 'Please sign in first to update your order.'
            );
        }

        $req = $this->findCustomerTargetOrder($user, $msg);
        if (!$req) {
            return [
                'reply' => $replyInBengali ? 'আপনার অ্যাকাউন্টে আপডেট করার মতো সক্রিয় অর্ডার পাওয়া যায়নি।' : 'No matching active order found to update.',
                'assistant_action' => ['type' => 'notice', 'requires_manual_click' => false],
                'model_gate' => 'action',
            ];
        }

        $status = strtoupper((string) $req->status);
        if (in_array($status, [RepairRequest::STATUS_COMPLETED, RepairRequest::STATUS_RETURNED_TO_CUSTOMER, RepairRequest::STATUS_CANCELLED, RepairRequest::STATUS_REJECTED], true)) {
            return [
                'reply' => $replyInBengali
                    ? "অর্ডার #{$req->id} ইতিমধ্যে **{$status}** অবস্থায় রয়েছে, তাই আর পরিবর্তন করা যাবে না।"
                    : "Order #{$req->id} is already **{$status}** and can no longer be edited.",
                'assistant_action' => ['type' => 'notice', 'requires_manual_click' => false],
                'model_gate' => 'action',
            ];
        }

        $proposedPhone = (string) ($req->contact_phone ?? '');
        if (preg_match('/(?:\+?88)?(01[3-9]\d{8})\b/', preg_replace('/[\s\-]+/', '', $msg) ?? $msg, $pm)) {
            $proposedPhone = $pm[1];
        }

        $proposedAddress = (string) ($req->pickup_address ?? '');
        if (preg_match('/\baddress\s+(?:to\s+|:?\s*)([^\n]+)$/i', $msg, $am)) {
            $proposedAddress = trim($am[1], " .\"'");
        }

        $proposedNote = '';
        if (preg_match('/\b(?:note|notes?|instruction)\s+(?:to\s+|:?\s*|that\s+)([^\n]+)$/i', $msg, $nm)) {
            $proposedNote = trim($nm[1], " .\"'");
        }

        $reply = $replyInBengali
            ? "অর্ডার **#{$req->id}**-এর তথ্য আপডেট করার জন্য নিচের ফিল্ডগুলো যাচাই করে **Save Order Update** বাটনে ক্লিক করুন।"
            : "Review the updated details for Order **#{$req->id} ({$req->title})** below and click **Save Order Update** to apply.";

        return [
            'reply' => $reply,
            'assistant_action' => [
                'type' => 'confirm_update_order',
                'requires_manual_click' => true,
                'execute_action_type' => 'customer_update_order',
                'confirm_label' => 'Save Order Update',
                'order' => [
                    'id' => (int) $req->id,
                    'title' => (string) $req->title,
                    'status' => $status,
                    'track_url' => '/requests/' . $req->id . '/track',
                ],
                'updates' => [
                    'contact_phone' => $proposedPhone,
                    'pickup_address' => $proposedAddress,
                    'notes' => $proposedNote,
                ],
            ],
            'model_gate' => 'action',
        ];
    }

    private function prepareAcceptBidResponse(?User $user, string $msg, bool $replyInBengali): array
    {
        if (!$user) {
            return $this->authRequiredResponse(
                $replyInBengali ? 'বিড গ্রহণ করতে সাইন ইন করুন।' : 'Please sign in first to review and accept a workshop bid.'
            );
        }

        $explicitId = preg_match('/#?\b(\d+)\b/', $msg, $m) ? (int) $m[1] : null;
        $reqQ = RepairRequest::with(['bids.shop'])
            ->where('customer_id', $user->id)
            ->whereIn('status', [RepairRequest::STATUS_PENDING, RepairRequest::STATUS_BIDDING])
            ->orderByDesc('id');
        if ($explicitId) {
            $reqQ->where('id', $explicitId);
        }
        $req = $reqQ->first();

        if (!$req) {
            return [
                'reply' => $replyInBengali ? 'বিড গ্রহণের উপযোগী কোনো ওপেন রিপেয়ার রিকোয়েস্ট পাওয়া যায়নি।' : 'No open repair request awaiting bid selection was found on your account.',
                'assistant_action' => ['type' => 'notice', 'requires_manual_click' => false],
                'model_gate' => 'action',
            ];
        }

        $activeBids = $req->bids->where('status', 'ACTIVE')->values();
        if ($activeBids->isEmpty()) {
            return [
                'reply' => $replyInBengali
                    ? "রিকোয়েস্ট #{$req->id}-এ এখনো কোনো সক্রিয় ওয়ার্কশপ বিড জমা পড়েনি।"
                    : "Request #{$req->id} does not have any active workshop bids yet.",
                'assistant_action' => ['type' => 'notice', 'requires_manual_click' => false],
                'model_gate' => 'action',
            ];
        }

        $wantsHighestRated = preg_match('/\b(highest[\s\-]*rated|best[\s\-]*rated|top[\s\-]*rated|best\s+shop)\b/i', $msg) === 1;
        $sortedBids = $activeBids->sort(function (Bid $a, Bid $b) use ($wantsHighestRated) {
            if ($wantsHighestRated) {
                $rDiff = ((float) ($b->shop?->rating ?? 0)) <=> ((float) ($a->shop?->rating ?? 0));
                return $rDiff !== 0 ? $rDiff : ((float) $a->proposed_cost <=> (float) $b->proposed_cost);
            }
            $cDiff = ((float) $a->proposed_cost <=> (float) $b->proposed_cost);
            return $cDiff !== 0 ? $cDiff : ((float) ($b->shop?->rating ?? 0) <=> (float) ($a->shop?->rating ?? 0));
        })->values();

        /** @var Bid $picked */
        $picked = $sortedBids->first();
        $criteriaLabel = $wantsHighestRated ? 'highest-rated shop' : 'lowest quote';

        $reply = $replyInBengali
            ? "রিকোয়েস্ট **#{$req->id}**-এর {$criteriaLabel} হিসেবে **{$picked->shop?->name}**-এর **৳" . number_format((float) $picked->proposed_cost, 0) . "** বিডটি বাছাই করা হয়েছে। নিশ্চিত করতে নিচের **Confirm & Accept Bid** বাটনে ক্লিক করুন।"
            : "Selected **{$picked->shop?->name}** (৳" . number_format((float) $picked->proposed_cost, 0) . " • {$criteriaLabel}) for Request **#{$req->id}**. Click **Confirm & Accept Bid** below to assign the workshop.";

        return [
            'reply' => $reply,
            'assistant_action' => [
                'type' => 'confirm_accept_bid',
                'requires_manual_click' => true,
                'execute_action_type' => 'customer_accept_bid',
                'confirm_label' => 'Confirm & Accept Bid',
                'order' => [
                    'id' => (int) $req->id,
                    'title' => (string) $req->title,
                    'track_url' => '/requests/' . $req->id . '/track',
                ],
                'selected_bid' => [
                    'id' => (int) $picked->id,
                    'shop_id' => (int) $picked->shop_id,
                    'shop_name' => (string) ($picked->shop?->name ?? 'Verified Workshop'),
                    'shop_rating' => round((float) ($picked->shop?->rating ?? 0), 2),
                    'proposed_cost' => round((float) $picked->proposed_cost, 2),
                    'estimated_days' => (int) $picked->estimated_days,
                    'warranty_summary' => Bid::formatPartsWarrantySummary($picked->resolvedPartsItems(), (bool) $picked->has_warranty, (int) $picked->warranty_days),
                    'technician_note' => (string) ($picked->technician_note ?? ''),
                ],
            ],
            'model_gate' => 'action',
        ];
    }

    private function prepareRespondQuoteResponse(?User $user, string $msg, bool $replyInBengali): array
    {
        if (!$user) {
            return $this->authRequiredResponse(
                $replyInBengali ? 'কোট অনুমোদন বা বাতিল করতে সাইন ইন করুন।' : 'Please sign in first to respond to workshop quotes.'
            );
        }

        $explicitId = preg_match('/#?\b(\d+)\b/', $msg, $m) ? (int) $m[1] : null;
        $ordersQ = RepairRequest::with(['repairJob.shop', 'requestedShop'])
            ->where('customer_id', $user->id)
            ->orderByDesc('id');
        if ($explicitId) {
            $ordersQ->where('id', $explicitId);
        }
        $candidates = $ordersQ->limit(15)->get();

        $wantsDecline = preg_match('/\b(decline|reject|without|skip|part[\-\s]*only)\b|(রিজেক্ট|বাতিল|ছাড়া)/iu', $msg) === 1;

        foreach ($candidates as $req) {
            if (strtoupper((string) $req->status) === RepairRequest::STATUS_WAITING_APPROVAL && $req->repairJob) {
                $amount = (float) ($req->repairJob->final_quoted_amount ?? $req->quoted_final_amount ?? 0);
                $shopName = $req->repairJob->shop?->name ?? 'Workshop';
                $reply = $replyInBengali
                    ? "অর্ডার **#{$req->id}**-এর ফাইনাল কোট **৳" . number_format($amount, 2) . "** ({$shopName}) আপনার সিদ্ধান্তের জন্য অপেক্ষমান। নিচের বাটন থেকে **Approve Quote** অথবা **Decline Quote** নির্বাচন করুন।"
                    : "Final bench quote for Order **#{$req->id}** is **৳" . number_format($amount, 2) . "** from **{$shopName}**. Choose **Approve Quote** or **Decline Quote** below.";

                return [
                    'reply' => $reply,
                    'assistant_action' => [
                        'type' => 'confirm_quote_response',
                        'quote_kind' => 'final_quote',
                        'requires_manual_click' => true,
                        'execute_action_type' => 'customer_respond_final_quote',
                        'suggested_decision' => $wantsDecline ? 'decline' : 'approve',
                        'order' => [
                            'id' => (int) $req->id,
                            'title' => (string) $req->title,
                            'shop_name' => (string) $shopName,
                            'amount' => $amount,
                            'diagnosis_notes' => (string) ($req->repairJob->diagnosis_notes ?? ''),
                            'track_url' => '/requests/' . $req->id . '/track',
                        ],
                        'primary_decision' => 'approve',
                        'primary_label' => 'Approve Quote',
                        'secondary_decision' => 'decline',
                        'secondary_label' => 'Decline Quote',
                    ],
                    'model_gate' => 'action',
                ];
            }

            $jobItems = is_array($req->repairJob?->final_quote_items) ? $req->repairJob->final_quote_items : [];
            $installSum = !empty($jobItems) ? OrderPricingEngine::summarizeQuoteItemsInstallation($jobItems) : ['installation_quote_status' => 'NONE'];
            $installStatus = (string) ($installSum['installation_quote_status'] ?? 'NONE');

            if (in_array($installStatus, ['QUOTED', 'UNAVAILABLE', 'REQUESTED'], true)) {
                $shopName = $req->requestedShop?->name ?? 'Workshop';
                $reply = $replyInBengali
                    ? "অর্ডার **#{$req->id}**-এর ইনস্টলেশন আপডেট ({$shopName}) প্রস্তুত আছে। নিচে **Proceed With Quote** অথবা **Proceed Part-Only** নির্বাচন করুন।"
                    : "Installation quote update for Order **#{$req->id}** ({$shopName}, status: **{$installStatus}**). Click your preferred option below to confirm.";

                return [
                    'reply' => $reply,
                    'assistant_action' => [
                        'type' => 'confirm_quote_response',
                        'quote_kind' => 'installation_quote',
                        'requires_manual_click' => true,
                        'execute_action_type' => 'customer_respond_installation_quote',
                        'suggested_decision' => $wantsDecline ? 'without_quote' : ($installStatus === 'QUOTED' ? 'with_quote' : 'without_quote'),
                        'order' => [
                            'id' => (int) $req->id,
                            'title' => (string) $req->title,
                            'shop_name' => (string) $shopName,
                            'installation_quote_status' => $installStatus,
                            'quoted_installation_subtotal' => round((float) ($installSum['quoted_installation_subtotal'] ?? 0), 2),
                            'track_url' => '/requests/' . $req->id . '/track',
                        ],
                        'primary_decision' => 'with_quote',
                        'primary_label' => $installStatus === 'QUOTED' ? 'Proceed With Installation Quote' : null,
                        'secondary_decision' => 'without_quote',
                        'secondary_label' => 'Proceed Part-Only (Without Installation)',
                    ],
                    'model_gate' => 'action',
                ];
            }
        }

        return [
            'reply' => $replyInBengali
                ? 'এই মুহূর্তে আপনার কোনো অর্ডারে পেন্ডিং ফাইনাল কোট বা ইনস্টলেশন কোট অপেক্ষমাণ নেই।'
                : 'None of your orders currently have a pending Final Quote or Installation Quote awaiting approval.',
            'assistant_action' => ['type' => 'notice', 'requires_manual_click' => false],
            'model_gate' => 'action',
        ];
    }

    private function prepareMessageVendorResponse(
        ?User $user,
        string $msg,
        array $convContext,
        ?array $storeInventory,
        bool $replyInBengali
    ): array {
        if (!$user) {
            return $this->authRequiredResponse(
                $replyInBengali
                    ? 'ভেন্ডরের সাথে যোগাযোগ করতে অনুগ্রহ করে আগে সাইন ইন করুন।'
                    : 'Please sign in first to send a message to a verified workshop.'
            );
        }

        $targetShop = null;
        $linkedReqId = null;

        // 1. Explicit order reference (#N)
        if (preg_match('/#?\b(?:order|request)\s*#?(\d+)\b|#(\d+)/i', $msg, $m)) {
            $reqId = (int) ($m[1] ?: $m[2]);
            $req = RepairRequest::with(['requestedShop', 'repairJob.shop'])
                ->where('customer_id', $user->id)
                ->find($reqId);
            if ($req) {
                $linkedReqId = (int) $req->id;
                $targetShop = $req->repairJob?->shop ?? $req->requestedShop;
            }
        }

        // 2. Match shop name directly against active shops in DB
        if (!$targetShop && Schema::hasTable('repair_shops')) {
            $lowerMsg = strtolower($msg);
            $shops = RepairShop::where('is_active', true)->orderByDesc('rating')->limit(100)->get();
            foreach ($shops as $s) {
                if (strlen($s->name) >= 3 && str_contains($lowerMsg, strtolower($s->name))) {
                    $targetShop = $s;
                    break;
                }
            }
        }

        // 3. Fallback to seller shop of top matched part in conversation
        if (!$targetShop && is_array($storeInventory) && !empty($storeInventory['matched_parts'][0]['shop_id'])) {
            $targetShop = RepairShop::where('is_active', true)->find((int) $storeInventory['matched_parts'][0]['shop_id']);
        }

        // 4. Fallback to customer's latest shop order
        if (!$targetShop) {
            $latestOrder = RepairRequest::with(['requestedShop', 'repairJob.shop'])
                ->where('customer_id', $user->id)
                ->whereNotNull('requested_shop_id')
                ->orderByDesc('id')
                ->first();
            if ($latestOrder) {
                $linkedReqId = (int) $latestOrder->id;
                $targetShop = $latestOrder->repairJob?->shop ?? $latestOrder->requestedShop;
            }
        }

        if (!$targetShop) {
            return [
                'reply' => $replyInBengali
                    ? 'কোন নির্দিষ্ট ওয়ার্কশপ বা দোকানে বার্তা পাঠাতে চান? দোকানের নাম বা অর্ডার নম্বর (#ID) লিখুন।'
                    : 'Which verified workshop would you like me to message? Please mention the shop name or an Order #ID.',
                'assistant_action' => ['type' => 'notice', 'requires_manual_click' => false],
                'model_gate' => 'action',
            ];
        }

        $activeIdentity = $convContext['active_identity'] ?? [];
        $deviceStr = trim(($activeIdentity['brand'] ?? '') . ' ' . ($activeIdentity['model_name'] ?? ''));
        $subject = $linkedReqId
            ? "Inquiry regarding Order #{$linkedReqId}"
            : ($deviceStr !== '' ? "{$deviceStr} inquiry" : "Customer Inquiry for {$targetShop->name}");

        $cleanInquiry = trim((string) preg_replace(
            '/^(?:please\s+)?(?:talk\s+to|message|contact|ask)\s+(?:the\s+)?(?:vendor|shop|seller|' . preg_quote($targetShop->name, '/') . ')\s*(?:about|to|for|:)?\s*/iu',
            '',
            $msg
        ));
        if ($cleanInquiry === '') {
            $cleanInquiry = $msg;
        }
        $composedBody = ucfirst($cleanInquiry);
        $catalogBrief = $this->vendorQuotes->buildOfflineShopCatalogBrief($targetShop, $msg);

        $reply = $replyInBengali
            ? "**{$targetShop->name}**-এর জন্য বার্তাটি প্রস্তুত করা হয়েছে। পাঠাতে নিচের **Send Message to Vendor** বাটনে ক্লিক করুন।"
            : "Drafted a message for **{$targetShop->name}**" . ($linkedReqId ? " (Order #{$linkedReqId})" : '') . '. Review and click **Send Message to Vendor** below.';

        return [
            'reply' => $reply,
            'assistant_action' => [
                'type' => 'confirm_vendor_message',
                'requires_manual_click' => true,
                'execute_action_type' => 'customer_message_vendor',
                'confirm_label' => 'Send Message to Vendor',
                'shop' => [
                    'id' => (int) $targetShop->id,
                    'name' => (string) $targetShop->name,
                    'area' => (string) ($targetShop->area ?: ($targetShop->city ?? '')),
                    'rating' => round((float) ($targetShop->rating ?? 0), 2),
                ],
                'repair_request_id' => $linkedReqId,
                'subject' => Str::limit($subject, 160),
                'message' => Str::limit($composedBody, 1100),
                'offline_catalog_brief' => $catalogBrief,
            ],
            'model_gate' => 'action',
        ];
    }

    private function prepareVendorRepliesResponse(?User $user, bool $replyInBengali): array
    {
        if (!$user) {
            return $this->authRequiredResponse(
                $replyInBengali ? 'ভেন্ডরের উত্তর দেখতে সাইন ইন করুন।' : 'Please sign in to view your vendor messages and replies.'
            );
        }

        $tickets = SupportTicket::with(['shop', 'messages.author'])
            ->where('user_id', $user->id)
            ->whereNotNull('shop_id')
            ->latest('updated_at')
            ->limit(6)
            ->get()
            ->map(function (SupportTicket $t) {
                $msgs = $t->messages->sortBy('id')->values();
                $latest = $msgs->last();
                $vendorReplied = $msgs->contains(fn ($m) => in_array($m->sender_type, ['vendor', 'admin'], true));
                $latestVendorMsg = $msgs->whereIn('sender_type', ['vendor', 'admin'])->last();

                return [
                    'id' => (int) $t->id,
                    'shop_id' => (int) $t->shop_id,
                    'shop_name' => (string) ($t->shop?->name ?? 'Workshop'),
                    'subject' => (string) $t->subject,
                    'status' => (string) $t->status,
                    'vendor_replied' => $vendorReplied,
                    'latest_reply' => $latestVendorMsg?->message,
                    'latest_message' => $latest?->message ?? $t->message,
                    'support_url' => '/support',
                ];
            })->values()->all();

        $replyCount = collect($tickets)->where('vendor_replied', true)->count();
        if (empty($tickets)) {
            $reply = $replyInBengali
                ? 'আপনি এখনো কোনো ভেন্ডরের কাছে সরাসরি মেসেজ পাঠাননি।'
                : 'You have no open vendor message threads yet.';
        } elseif ($replyCount > 0) {
            $reply = $replyInBengali
                ? "**{$replyCount}টি ভেন্ডর থ্রেডে** উত্তর এসেছে — নিচে সর্বশেষ রিপ্লাই দেখুন।"
                : "Found **{$replyCount} vendor thread(s)** with replies below.";
        } else {
            $reply = $replyInBengali
                ? 'আপনার মেসেজটি ভেন্ডরের কাছে পাঠানো আছে এবং এখনো ভেন্ডরের উত্তরের অপেক্ষায় রয়েছে।'
                : 'Your inquiry has been delivered to the workshop and is still awaiting their reply.';
        }

        return [
            'reply' => $reply,
            'assistant_action' => [
                'type' => 'vendor_replies',
                'requires_manual_click' => false,
                'tickets' => $tickets,
            ],
            'model_gate' => 'action',
        ];
    }

    // =========================================================================
    // CONFIRMED EXECUTION HANDLERS (RUNS ONLY AFTER MANUAL CLICK)
    // =========================================================================

    private function execCustomerAddToCart(User $user, array $payload): array
    {
        $this->guardCustomerOrderingUser($user);
        $listingId = (int) ($payload['spare_part_id'] ?? 0);
        $qty = max(1, (int) ($payload['quantity'] ?? 1));
        $includeInstall = filter_var($payload['include_installation'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $specCode = trim((string) ($payload['spec_code'] ?? ''));

        $listing = SparePartListing::with(['shop.vendorProfile', 'warrantyCoverage'])
            ->where('is_active', true)
            ->findOrFail($listingId);
        $shop = $listing->shop;
        if (!$shop || !$shop->is_active) {
            throw ValidationException::withMessages(['shop_id' => 'Seller workshop is currently unavailable.']);
        }
        $this->guardNotSelfOrder($user, $shop);

        if ($listing->availableStock($specCode !== '' ? $specCode : null) < $qty) {
            throw ValidationException::withMessages(['quantity' => "Insufficient stock for '{$listing->title}'."]);
        }

        $cartMap = $this->buildSparePartCartArray($listing, $shop, $qty, $specCode !== '' ? $specCode : null, $includeInstall, $user);

        if (session()->isStarted()) {
            session()->put('cart', $cartMap);
            session()->put('cart_shop_id', $shop->id);
            session()->put('cart_shop_locked', true);
            session()->put('cart_shop_manual', true);
        }

        DB::transaction(function () use ($user, $shop, $cartMap) {
            Cart::where('user_id', $user->id)->where('status', 'ACTIVE')->delete();
            $cartModel = Cart::create([
                'user_id' => $user->id,
                'shop_id' => $shop->id,
                'status' => 'ACTIVE',
            ]);
            foreach ($cartMap as $item) {
                $cartModel->items()->create([
                    'service_name' => $item['title'],
                    'description' => $item['description'] ?? null,
                    'price' => $item['price'],
                    'quantity' => $item['quantity'],
                    'metadata' => $item,
                ]);
            }
        });

        return [
            'ok' => true,
            'action_type' => 'customer_add_to_cart',
            'message' => "Added {$qty} × {$listing->title} to your cart.",
            'redirect_url' => '/cart/checkout',
        ];
    }

    private function execCustomerPlaceSparePartOrder(User $user, array $payload): array
    {
        $this->guardCustomerOrderingUser($user);

        $listingId = (int) ($payload['spare_part_id'] ?? 0);
        $qty = max(1, (int) ($payload['quantity'] ?? 1));
        $includeInstall = filter_var($payload['include_installation'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $specCode = trim((string) ($payload['spec_code'] ?? ''));
        $rawPhone = trim((string) ($payload['phone'] ?? $payload['contact_phone'] ?? $user->phone ?? ''));
        $cleanPhone = InputSanitizer::sanitizePhone($rawPhone);

        if (!InputSanitizer::isValidBdPhone($cleanPhone)) {
            throw ValidationException::withMessages([
                'contact_phone' => 'Please enter a valid Bangladeshi mobile number (e.g. 01712345678) before placing your order.',
            ]);
        }

        $listing = SparePartListing::with(['shop.vendorProfile.user', 'shop.services', 'shop.servicePackages', 'warrantyCoverage'])
            ->where('is_active', true)
            ->findOrFail($listingId);
        $shop = $listing->shop;
        if (!$shop || !$shop->is_active) {
            throw ValidationException::withMessages(['shop_id' => 'This seller workshop is currently unavailable.']);
        }
        $this->guardNotSelfOrder($user, $shop);

        $specOpt = $listing->has_specs ? $listing->resolveSpecOption($specCode !== '' ? $specCode : null) : null;
        if ($listing->has_specs && !$specOpt) {
            throw ValidationException::withMessages(['spec_code' => 'Please choose a valid specification option.']);
        }
        $avail = $listing->availableStock($specOpt['code'] ?? null);
        if ($avail < $qty) {
            throw ValidationException::withMessages(['quantity' => "Only {$avail} unit(s) of '{$listing->title}' are in stock."]);
        }

        $cart = $this->buildSparePartCartArray($listing, $shop, $qty, $specOpt['code'] ?? null, $includeInstall, $user);
        $cartItem = reset($cart);
        $effectiveIncludeInstall = !empty($cartItem['include_installation']);

        $deliveryMethod = strtoupper(trim((string) ($payload['delivery_method'] ?? OrderPricingEngine::METHOD_COURIER)));
        $deliveryType = strtoupper(trim((string) ($payload['delivery_type'] ?? 'REGULAR'))) === 'EXPRESS'
            ? 'EXPRESS'
            : 'REGULAR';
        $paymentMethod = strtoupper(trim((string) ($payload['payment_method'] ?? 'CASH')));
        if (!in_array($paymentMethod, ['CASH', 'BKASH', 'CARD'], true)) {
            $paymentMethod = 'CASH';
        }

        $customerLocation = array_filter([
            'city' => trim((string) ($payload['city'] ?? $user->city ?? $shop->city ?? 'Dhaka')),
            'area' => trim((string) ($payload['area'] ?? $user->area ?? $shop->area ?? '')),
        ]);

        $logisticsInput = [
            'pickup_method' => $effectiveIncludeInstall ? $deliveryMethod : OrderPricingEngine::METHOD_NONE,
            'return_method' => $deliveryMethod,
            'delivery_type' => $deliveryType,
        ];
        $logisticsCheck = OrderPricingEngine::resolveAndValidateLogistics($logisticsInput, $cart, $shop, $customerLocation, true);
        $isCourierPickup = (bool) $logisticsCheck['needs_courier'];
        $resolvedDeliveryType = (string) ($logisticsCheck['delivery_type'] ?? $deliveryType);
        $address = trim((string) ($payload['delivery_address'] ?? $payload['address'] ?? $user->address ?? ''));

        if ($isCourierPickup && $address === '') {
            throw ValidationException::withMessages([
                'delivery_address' => 'Please provide a doorstep delivery address for courier delivery, or switch to Store Pickup.',
            ]);
        }

        $voucherCode = trim((string) ($payload['voucher_code'] ?? ''));
        $orderPricing = OrderPricingEngine::calculateCartBreakdown(
            $cart,
            $shop,
            $customerLocation,
            $logisticsInput,
            $voucherCode !== '' ? $voucherCode : null,
            $user,
            $paymentMethod,
            true,
            true
        );

        $subtotal = (float) $orderPricing['items_subtotal'];
        $serviceCharge = (float) $orderPricing['platform_fee'];
        $deliveryFee = (float) $orderPricing['logistics_total'];
        $pickupMethod = (string) $orderPricing['pickup_method'];
        $returnMethod = (string) $orderPricing['return_method'];
        $pickupFee = (float) $orderPricing['pickup_fee'];
        $returnFee = (float) $orderPricing['return_fee'];
        $orderArchetype = $effectiveIncludeInstall
            ? OrderWorkflowResolver::ARCHETYPE_SPARE_PART_WITH_INSTALL
            : OrderWorkflowResolver::ARCHETYPE_SPARE_PART_RETAIL;
        $isStorePickup = ($pickupMethod === OrderPricingEngine::METHOD_IN_SHOP || $returnMethod === OrderPricingEngine::METHOD_IN_SHOP);
        $pickupCode = $isStorePickup ? str_pad((string) random_int(1000, 9999), 4, '0', STR_PAD_LEFT) : null;
        $voucherEval = $orderPricing['voucher_eval'];
        $appliedVoucherId = !empty($voucherEval['valid']) ? $voucherEval['voucher_id'] : null;
        $appliedVoucherModel = !empty($voucherEval['valid']) ? $voucherEval['voucher'] : null;
        $appliedVoucherCode = !empty($voucherEval['valid']) ? $voucherEval['code'] : null;
        $discountAmount = !empty($voucherEval['valid']) ? (float) $voucherEval['discount'] : 0.0;
        $totalAmount = (float) $orderPricing['total_payable'];

        foreach ($cart as &$qItem) {
            $qItem['delivery_fee'] = $deliveryFee;
            $qItem['pickup_method'] = $pickupMethod;
            $qItem['return_method'] = $returnMethod;
            $qItem['pickup_fee'] = $pickupFee;
            $qItem['return_fee'] = $returnFee;
        }
        unset($qItem);

        $hasPendingInstallQuoteRequest = !empty(OrderPricingEngine::summarizeQuoteItemsInstallation(array_values($cart))['has_pending_installation_quote']);
        $firstItem = reset($cart);
        $title = (string) $firstItem['title'];
        $serviceLines = "1. {$title} × {$qty} — ৳" . number_format(((float) $firstItem['price']) * $qty, 2);
        $warrantyDays = max(0, (int) ($firstItem['warranty_days'] ?? 0));
        $isPureSparePartOrder = ($orderArchetype === OrderWorkflowResolver::ARCHETYPE_SPARE_PART_RETAIL);
        $isCourierReturn = ($returnMethod === OrderPricingEngine::METHOD_COURIER);
        $listingBrand = trim((string) ($listing->brand ?? ''));
        if ($listingBrand !== '' && strcasecmp($listingBrand, (string) $shop->name) === 0) {
            $listingBrand = '';
        }
        $handoverLabel = (string) ($orderPricing['logistics_label'] ?? OrderPricingEngine::formatHandoverLabel($pickupMethod, $returnMethod, !$isPureSparePartOrder));
        $discountLine = $discountAmount > 0 ? " | Discount ({$appliedVoucherCode}): -৳" . number_format($discountAmount, 2) : '';
        $logisticsSummary = $isCourierPickup
            ? "{$handoverLabel} ({$resolvedDeliveryType} • ৳" . number_format($deliveryFee, 2) . ')'
            : "{$handoverLabel} (৳0.00)";

        $repairRequest = DB::transaction(function () use (
            $user, $shop, $cart, $firstItem, $listingBrand, $cleanPhone, $title, $serviceLines,
            $subtotal, $serviceCharge, $deliveryFee, $isCourierPickup, $pickupMethod, $returnMethod,
            $pickupFee, $returnFee, $resolvedDeliveryType, $orderArchetype, $pickupCode, $effectiveIncludeInstall,
            $isPureSparePartOrder, $isCourierReturn, $handoverLabel, $logisticsSummary, $discountLine,
            $totalAmount, $address, $paymentMethod, $appliedVoucherId,
            $appliedVoucherModel, $appliedVoucherCode, $discountAmount, $warrantyDays, $hasPendingInstallQuoteRequest
        ) {
            $headerLine = $isPureSparePartOrder
                ? "Spare Parts Order ({$shop->name})"
                : "Parts & Installation Order ({$shop->name})";
            $itemsHeading = $isPureSparePartOrder ? 'Ordered Spare Parts' : 'Ordered Parts & Installation';
            $scheduleLabel = $isPureSparePartOrder
                ? ($isCourierReturn ? 'Courier Delivery (Dispatch ASAP)' : 'Store Pickup (Today)')
                : ($isCourierPickup ? 'Immediate Courier Pickup (NOW)' : 'Walk-In Drop-Off (Today)');

            $req = RepairRequest::create([
                'customer_id' => $user->id,
                'source' => 'DIRECT_SERVICE',
                'requested_shop_id' => $shop->id,
                'requested_service_id' => null,
                'order_archetype' => $orderArchetype,
                'payment_method' => $paymentMethod,
                'pickup_code' => $pickupCode,
                'title' => $title,
                'description' => "{$headerLine}\n"
                    . "Schedule: {$scheduleLabel}\n"
                    . "Handover: {$logisticsSummary}\n"
                    . "Payment: {$paymentMethod}\n"
                    . "Items Price: ৳" . number_format($subtotal, 2) . " | Service & Protection Fee: ৳" . number_format($serviceCharge, 2) . $discountLine . " | Total Payable: ৳" . number_format($totalAmount, 2) . "\n\n"
                    . "{$itemsHeading}:\n{$serviceLines}",
                'problem' => $isPureSparePartOrder
                    ? "Ordered Spare Parts:\n{$serviceLines}"
                    : "Booked Direct Services:\n{$serviceLines}",
                'device_type' => $firstItem['category'] ?? ($isPureSparePartOrder ? 'Spare Part' : 'Spare Parts'),
                'brand' => $isPureSparePartOrder
                    ? ($listingBrand !== '' ? $listingBrand : 'Spare Parts')
                    : ($listingBrand !== '' ? $listingBrand : $shop->name),
                'model_name' => $isPureSparePartOrder ? 'Spare Parts Order' : 'Parts + Installation',
                'issue_category' => $isPureSparePartOrder ? 'Spare Parts Order' : 'Direct Order',
                'mode' => $effectiveIncludeInstall ? 'CHECKUP_AND_REPAIR' : 'DIRECT_REPAIR',
                'status' => RepairRequest::STATUS_PENDING,
                'preferred_pickup' => $pickupMethod === 'COURIER',
                'preferred_service_type' => $isPureSparePartOrder
                    ? ($isCourierReturn ? 'courier_delivery' : 'store_pickup')
                    : ($isCourierPickup ? 'pickup_dropoff' : 'walk_in'),
                'pickup_method' => $pickupMethod,
                'return_method' => $returnMethod,
                'pickup_fee' => $pickupFee,
                'return_fee' => $returnFee,
                'delivery_type' => $isCourierPickup ? $resolvedDeliveryType : null,
                'contact_phone' => $cleanPhone,
                'pickup_address' => $isCourierPickup ? $address : null,
                'dropoff_address' => $shop->public_address ?: ($shop->address ?: trim(implode(', ', array_filter([$shop->area, $shop->city])))),
                'checkup_fee' => $serviceCharge,
                'commission_amount' => $serviceCharge,
                'quoted_final_amount' => $totalAmount,
                'voucher_id' => $appliedVoucherId,
                'voucher_code' => $appliedVoucherCode,
                'discount_amount' => $discountAmount,
            ]);

            if ($appliedVoucherModel) {
                app(VoucherService::class)->recordRedemption($appliedVoucherModel, $user, $req, $shop, $discountAmount);
            }

            RepairJob::create([
                'repair_request_id' => $req->id,
                'shop_id' => $shop->id,
                'status' => 'CREATED',
                'has_warranty' => $warrantyDays > 0,
                'warranty_days' => $warrantyDays,
                'final_quoted_amount' => $totalAmount,
                'final_quote_items' => array_values($cart),
            ]);

            PaymentTransaction::create([
                'user_id' => $user->id,
                'repair_request_id' => $req->id,
                'amount' => $totalAmount,
                'currency' => 'BDT',
                'payment_method' => $paymentMethod,
                'status' => 'PENDING',
                'transaction_reference' => 'MRM-AI-' . strtoupper(Str::random(8)),
            ]);

            app(SparePartInventoryService::class)->reserveForOrder($req, $cart, $user->id);

            $orderRecord = Order::syncFromRepairRequest($req, [
                'is_spare_part' => true,
                'order_archetype' => $orderArchetype,
                'payment_method' => $paymentMethod,
                'item_summary' => $title,
                'total_amount' => $totalAmount,
            ]);

            $trackingRecord = Tracking::recordEvent($req, 'ORDER_PLACED', 'Order placed via Mistri AI', [
                'actor_user_id' => $user->id,
                'location_text' => $shop->area ?: $shop->city,
            ]);

            $isVendorBuyer = $user->role === 'vendor';
            $hub = app(NotificationHubService::class);

            if ($shop->vendorProfile?->user && Schema::hasTable('user_notifications')) {
                $actionNote = $hasPendingInstallQuoteRequest
                    ? 'Installation quote per quantity requested by customer.'
                    : ($isCourierPickup
                        ? 'Review and confirm courier delivery.'
                        : 'Review and confirm store pickup order.');

                $hub->notify($shop->vendorProfile->user, [
                    'type' => $isVendorBuyer ? 'vendor_b2b_order_received' : 'direct_order_new',
                    'source_key' => $isVendorBuyer ? 'vendor_b2b_incoming' : 'incoming_orders',
                    'source_label' => $isVendorBuyer ? 'Vendor Orders Received' : 'Incoming Orders',
                    'order_id' => $orderRecord?->id,
                    'tracking_id' => $trackingRecord?->id,
                    'severity' => 'info',
                    'title' => $isVendorBuyer
                        ? "Vendor Bulk Order #{$req->id}"
                        : ($hasPendingInstallQuoteRequest ? "New Order #{$req->id} • Installation Quote Needed" : "New Direct Order #{$req->id}"),
                    'message' => "{$user->name} ordered {$title} (৳" . number_format($totalAmount, 0) . "). {$actionNote}",
                    'action_url' => '/vendor/dashboard?tab=direct_orders',
                ]);
            }

            if (Schema::hasTable('user_notifications')) {
                $hub->notify($user, [
                    'type' => $isVendorBuyer ? 'vendor_bulk_order_placed' : 'direct_order_placed',
                    'source_key' => $isVendorBuyer ? 'vendor_bulk_purchases' : 'orders',
                    'source_label' => $isVendorBuyer ? 'Bulk Parts Purchases' : 'Orders & Quotes',
                    'source_entity_type' => 'shop',
                    'source_entity_id' => $shop->id,
                    'order_id' => $orderRecord?->id,
                    'tracking_id' => $trackingRecord?->id,
                    'severity' => 'info',
                    'title' => $isVendorBuyer ? "Bulk Parts Order #{$req->id} Placed" : "Order #{$req->id} Placed",
                    'message' => "Placed with {$shop->name} for {$title} (৳" . number_format($totalAmount, 0) . ").",
                    'action_url' => '/requests/' . $req->id . '/track',
                    'meta' => ['shop_name' => $shop->name],
                ]);
            }

            return $req;
        });

        $trackUrl = '/requests/' . $repairRequest->id . '/track';
        $needsOnlinePayment = !$hasPendingInstallQuoteRequest && $paymentMethod !== 'CASH';

        return [
            'ok' => true,
            'action_type' => 'customer_place_spare_part_order',
            'order_id' => (int) $repairRequest->id,
            'track_url' => $trackUrl,
            'redirect_url' => $needsOnlinePayment ? "/checkout/payment/{$repairRequest->id}" : null,
            'message' => "Order #{$repairRequest->id} placed with {$shop->name} (৳" . number_format($totalAmount, 2) . ').',
        ];
    }

    private function execCustomerCreateRepairRequest(User $user, array $payload): array
    {
        $this->guardCustomerOrderingUser($user);

        $rawPhone = trim((string) ($payload['contact_phone'] ?? $payload['phone'] ?? $user->phone ?? ''));
        $cleanPhone = InputSanitizer::sanitizePhone($rawPhone);
        if (!InputSanitizer::isValidBdPhone($cleanPhone)) {
            throw ValidationException::withMessages([
                'contact_phone' => 'Please enter a valid Bangladeshi mobile number (e.g. 01712345678).',
            ]);
        }

        $deviceType = trim((string) ($payload['device_type'] ?? 'Mobile Phone'));
        $brand = $this->specLookup->formatBrandUpper(trim((string) ($payload['brand'] ?? '')));
        $modelName = $this->specLookup->formatModelUpper(trim((string) ($payload['model_name'] ?? '')), $brand);
        $issueTitle = trim((string) ($payload['issue_title'] ?? ''));
        $issueDesc = trim((string) ($payload['issue_description'] ?? ''));

        if ($brand === '' || $modelName === '' || $issueTitle === '' || $issueDesc === '') {
            throw ValidationException::withMessages([
                'draft' => 'Device brand, model, headline, and issue description are required.',
            ]);
        }

        $shopId = !empty($payload['shop_id']) ? (int) $payload['shop_id'] : null;
        $shop = $shopId ? RepairShop::where('is_active', true)->findOrFail($shopId) : null;
        if ($shop && $shop->isPureSparePartsWholesaler()) {
            throw ValidationException::withMessages([
                'shop_id' => "{$shop->name} operates exclusively as a Spare Parts Store and does not accept repair bookings.",
            ]);
        }

        $serviceMode = trim((string) ($payload['service_mode'] ?? 'walk_in')) === 'pickup_dropoff' ? 'pickup_dropoff' : 'walk_in';
        $pickupAddress = trim((string) ($payload['pickup_address'] ?? $user->address ?? ''));
        if ($serviceMode === 'pickup_dropoff' && $pickupAddress === '') {
            throw ValidationException::withMessages([
                'pickup_address' => 'Please provide a pickup address for courier service.',
            ]);
        }

        $req = DB::transaction(function () use ($user, $deviceType, $brand, $modelName, $issueTitle, $issueDesc, $payload, $shop, $serviceMode, $cleanPhone, $pickupAddress) {
            $isCourier = $serviceMode === 'pickup_dropoff';
            $pickupFee = $isCourier ? OrderPricingEngine::REPAIR_REGULAR_LEG_FEE : 0.0;
            $returnFee = $isCourier ? OrderPricingEngine::REPAIR_REGULAR_LEG_FEE : 0.0;

            $yearText = trim((string) ($payload['year'] ?? ''));
            $specsText = trim((string) ($payload['specs'] ?? ''));
            $extraMeta = [];
            if ($yearText !== '') {
                $extraMeta[] = "Release Year: {$yearText}";
            }
            if ($specsText !== '') {
                $extraMeta[] = "Specifications: {$specsText}";
            }
            $enrichedDesc = !empty($extraMeta)
                ? $issueDesc . "\n\n" . implode(' | ', $extraMeta)
                : $issueDesc;

            $created = RepairRequest::create([
                'customer_id' => $user->id,
                'source' => $shop ? 'DIRECT_CUSTOM_SHOP' : 'MARKETPLACE',
                'order_archetype' => OrderWorkflowResolver::ARCHETYPE_CUSTOM_REPAIR,
                'requested_shop_id' => $shop?->id,
                'title' => $issueTitle,
                'description' => $enrichedDesc,
                'problem' => $enrichedDesc,
                'device_type' => $deviceType,
                'brand' => $brand,
                'model_name' => $modelName,
                'issue_category' => trim((string) ($payload['issue_category'] ?? 'Other')) ?: 'Other',
                'mode' => $shop ? 'DIRECT_REPAIR' : 'CHECKUP_AND_REPAIR',
                'status' => RepairRequest::STATUS_BIDDING,
                'preferred_pickup' => $isCourier,
                'preferred_service_type' => $serviceMode,
                'pickup_method' => $isCourier ? OrderPricingEngine::METHOD_COURIER : OrderPricingEngine::METHOD_IN_SHOP,
                'return_method' => $isCourier ? OrderPricingEngine::METHOD_COURIER : OrderPricingEngine::METHOD_IN_SHOP,
                'pickup_fee' => $pickupFee,
                'return_fee' => $returnFee,
                'contact_phone' => $cleanPhone,
                'pickup_address' => $isCourier ? $pickupAddress : null,
                'dropoff_address' => $shop ? ($shop->public_address ?: $shop->address) : null,
            ]);

            Order::syncFromRepairRequest($created);
            Tracking::recordEvent($created, 'BIDDING', 'Repair request posted via Mistri AI', [
                'actor_user_id' => $user->id,
            ]);

            if ($shop && $shop->vendorProfile?->user && Schema::hasTable('user_notifications')) {
                app(NotificationHubService::class)->notify($shop->vendorProfile->user, [
                    'type' => 'repair_request_new',
                    'source_key' => 'incoming_orders',
                    'source_label' => 'Incoming Requests',
                    'severity' => 'info',
                    'title' => "New Repair Request #{$created->id}",
                    'message' => "{$user->name} posted {$issueTitle} targeting {$shop->name}.",
                    'action_url' => '/vendor/dashboard?tab=bidding_queue',
                ]);
            }

            return $created;
        });

        return [
            'ok' => true,
            'action_type' => 'customer_create_repair_request',
            'order_id' => (int) $req->id,
            'track_url' => '/requests/' . $req->id . '/track',
            'message' => "Repair Request #{$req->id} posted" . ($shop ? " for {$shop->name}." : ' to Open Market Bidding.'),
        ];
    }

    private function execCustomerCancelOrder(User $user, array $payload): array
    {
        $reqId = (int) ($payload['repair_request_id'] ?? $payload['order_id'] ?? 0);
        $repairRequest = RepairRequest::with(['repairJob.shop.vendorProfile.user', 'payments', 'requestedShop.vendorProfile.user'])
            ->findOrFail($reqId);

        if ($user->role !== 'admin' && (int) $repairRequest->customer_id !== (int) $user->id) {
            throw new AuthorizationException('You are not authorized to cancel another customer\'s order.');
        }

        $previousStatus = (string) $repairRequest->status;
        $reason = trim((string) ($payload['reason'] ?? '')) ?: 'Cancelled by customer';

        if (!$repairRequest->transitionTo(RepairRequest::STATUS_CANCELLED)) {
            throw ValidationException::withMessages([
                'status' => "Order #{$repairRequest->id} is in {$previousStatus} status and cannot be cancelled.",
            ]);
        }

        $postDispatch = ['PICKED_UP', 'AT_SHOP', 'DIAGNOSING', 'WAITING_APPROVAL', 'REPAIRING', 'RETURN_SCHEDULED', 'RETURNING', 'RETURNED_TO_CUSTOMER', 'COMPLETED'];

        DB::transaction(function () use ($repairRequest, $previousStatus, $reason, $user, $postDispatch) {
            $repairRequest->update(['rejected_at' => now()]);
            if ($repairRequest->repairJob) {
                $repairRequest->repairJob->update(['status' => 'CANCELLED']);
            }
            $repairRequest->bids()->whereIn('status', ['ACTIVE', 'ACCEPTED'])->update(['status' => 'WITHDRAWN']);
            StatusTransitionController::refundOrderPayments($repairRequest, $reason, $user->id);
            DeliveryJob::where('repair_request_id', $repairRequest->id)
                ->whereNotIn('status', ['DELIVERED', 'CANCELLED'])
                ->update(['status' => 'CANCELLED', 'cancellation_reason' => $reason]);

            $restoreType = in_array(strtoupper($previousStatus), $postDispatch, true)
                ? SparePartStockMovement::TYPE_RETURN_RESTORE
                : SparePartStockMovement::TYPE_ORDER_CANCEL_RESTORE;

            app(SparePartInventoryService::class)->restoreForOrder($repairRequest, $restoreType, $reason, $user->id);
            app(VoucherService::class)->releaseRedemptionForCancelledOrder($repairRequest);
            Order::syncFromRepairRequest($repairRequest->fresh());
            Tracking::recordEvent($repairRequest->fresh(), 'CANCELLED', 'Order cancelled', [
                'actor_user_id' => $user->id,
                'notes' => $reason,
            ]);
        });

        $vendorUser = $repairRequest->repairJob?->shop?->vendorProfile?->user ?? $repairRequest->requestedShop?->vendorProfile?->user;
        if ($vendorUser && Schema::hasTable('user_notifications')) {
            app(NotificationHubService::class)->notify($vendorUser, [
                'type' => 'ORDER_CANCELLED',
                'source_key' => 'incoming_orders',
                'source_label' => 'Incoming Orders',
                'severity' => 'warning',
                'title' => "Order #{$repairRequest->id} Cancelled",
                'message' => "Customer cancelled Order #{$repairRequest->id} ({$reason}).",
                'action_url' => '/vendor/dashboard',
            ]);
        }

        return [
            'ok' => true,
            'action_type' => 'customer_cancel_order',
            'order_id' => (int) $repairRequest->id,
            'track_url' => '/requests/' . $repairRequest->id . '/track',
            'message' => "Order #{$repairRequest->id} has been cancelled.",
        ];
    }

    private function execCustomerUpdateOrder(User $user, array $payload): array
    {
        $reqId = (int) ($payload['repair_request_id'] ?? $payload['order_id'] ?? 0);
        $repairRequest = RepairRequest::with(['repairJob.shop.vendorProfile.user', 'requestedShop.vendorProfile.user'])
            ->findOrFail($reqId);

        if ($user->role !== 'admin' && (int) $repairRequest->customer_id !== (int) $user->id) {
            throw new AuthorizationException('You are not authorized to update another customer\'s order.');
        }

        $status = strtoupper((string) $repairRequest->status);
        if (in_array($status, [RepairRequest::STATUS_COMPLETED, RepairRequest::STATUS_RETURNED_TO_CUSTOMER, RepairRequest::STATUS_CANCELLED, RepairRequest::STATUS_REJECTED], true)) {
            throw ValidationException::withMessages(['status' => "Order #{$reqId} cannot be modified in {$status} status."]);
        }

        $updates = [];
        if (!empty($payload['contact_phone'])) {
            $clean = InputSanitizer::sanitizePhone((string) $payload['contact_phone']);
            if (!InputSanitizer::isValidBdPhone($clean)) {
                throw ValidationException::withMessages(['contact_phone' => 'Please enter a valid Bangladeshi mobile number.']);
            }
            $updates['contact_phone'] = $clean;
        }
        if (array_key_exists('pickup_address', $payload) && trim((string) $payload['pickup_address']) !== '') {
            $updates['pickup_address'] = Str::limit(trim((string) $payload['pickup_address']), 450);
        }
        if (!empty($payload['notes'])) {
            $note = Str::limit(trim((string) $payload['notes']), 400);
            $updates['description'] = trim((string) $repairRequest->description) . "\n[Customer Note]: {$note}";
        }

        if (empty($updates)) {
            throw ValidationException::withMessages(['updates' => 'Please change at least one field (phone, address, or note).']);
        }

        $repairRequest->update($updates);
        Tracking::recordEvent($repairRequest->fresh(), $repairRequest->status, 'Order details updated by customer', [
            'actor_user_id' => $user->id,
        ]);

        return [
            'ok' => true,
            'action_type' => 'customer_update_order',
            'order_id' => (int) $repairRequest->id,
            'track_url' => '/requests/' . $repairRequest->id . '/track',
            'message' => "Order #{$repairRequest->id} details updated successfully.",
        ];
    }

    private function execCustomerAcceptBid(User $user, array $payload): array
    {
        $reqId = (int) ($payload['repair_request_id'] ?? $payload['order_id'] ?? 0);
        $bidId = (int) ($payload['bid_id'] ?? 0);

        $repairRequest = RepairRequest::findOrFail($reqId);
        if ($user->role !== 'admin' && (int) $repairRequest->customer_id !== (int) $user->id) {
            throw new AuthorizationException('You are not authorized to accept bids on another customer\'s repair request.');
        }

        if (!in_array(strtoupper((string) $repairRequest->status), ['PENDING', 'BIDDING'], true)) {
            throw ValidationException::withMessages(['status' => 'This request is no longer open for bid selection.']);
        }

        $bid = $repairRequest->bids()->with('shop.vendorProfile.user')->findOrFail($bidId);
        if ($bid->status !== 'ACTIVE') {
            throw ValidationException::withMessages(['bid_id' => 'Selected bid is no longer active.']);
        }

        $subReq = Request::create("/requests/{$repairRequest->id}/accept-bid", 'POST', ['bid_id' => $bid->id]);
        $subReq->setUserResolver(fn () => $user);
        app(StatusTransitionController::class)->acceptBid($subReq, $repairRequest->id);

        return [
            'ok' => true,
            'action_type' => 'customer_accept_bid',
            'order_id' => (int) $repairRequest->id,
            'track_url' => '/requests/' . $repairRequest->id . '/track',
            'message' => "Accepted {$bid->shop?->name}'s bid (৳" . number_format((float) $bid->proposed_cost, 0) . ") for Order #{$repairRequest->id}.",
        ];
    }

    private function execCustomerRespondFinalQuote(User $user, array $payload): array
    {
        $reqId = (int) ($payload['repair_request_id'] ?? $payload['order_id'] ?? 0);
        $decision = strtolower(trim((string) ($payload['decision'] ?? '')));
        if (!in_array($decision, ['approve', 'accept', 'decline'], true)) {
            throw ValidationException::withMessages(['decision' => 'Invalid quote decision.']);
        }

        $repairRequest = RepairRequest::findOrFail($reqId);
        if ($user->role !== 'admin' && (int) $repairRequest->customer_id !== (int) $user->id) {
            throw new AuthorizationException('You are not authorized to respond to quotes on another customer\'s order.');
        }

        if (strtoupper((string) $repairRequest->status) !== RepairRequest::STATUS_WAITING_APPROVAL) {
            throw ValidationException::withMessages(['status' => 'This order is not currently awaiting final quote approval.']);
        }

        $subReq = Request::create("/requests/{$repairRequest->id}/respond-final-quote", 'POST', ['decision' => $decision]);
        $subReq->setUserResolver(fn () => $user);
        app(StatusTransitionController::class)->respondToFinalQuote($subReq, $repairRequest->id);

        $approved = in_array($decision, ['approve', 'accept'], true);

        return [
            'ok' => true,
            'action_type' => 'customer_respond_final_quote',
            'order_id' => (int) $repairRequest->id,
            'track_url' => '/requests/' . $repairRequest->id . '/track',
            'message' => $approved
                ? "Final diagnostic quote approved for Order #{$repairRequest->id}. Repair is now underway."
                : "Final diagnostic quote declined for Order #{$repairRequest->id}. Device return scheduled.",
        ];
    }

    private function execCustomerRespondInstallationQuote(User $user, array $payload): array
    {
        $reqId = (int) ($payload['repair_request_id'] ?? $payload['order_id'] ?? 0);
        $decision = trim((string) ($payload['decision'] ?? ''));
        if (!in_array($decision, ['with_quote', 'without_quote'], true)) {
            throw ValidationException::withMessages(['decision' => 'Invalid installation quote decision.']);
        }

        $repairRequest = RepairRequest::findOrFail($reqId);
        if ($user->role !== 'admin' && (int) $repairRequest->customer_id !== (int) $user->id) {
            throw new AuthorizationException('You are not authorized to respond to updates on another customer\'s order.');
        }

        $subReq = Request::create("/requests/{$repairRequest->id}/respond-installation-quote", 'POST', ['decision' => $decision]);
        $subReq->setUserResolver(fn () => $user);
        $subReq->headers->set('Accept', 'application/json');
        $resp = app(StatusTransitionController::class)->respondToInstallationQuote($subReq, $repairRequest->id);

        if (method_exists($resp, 'getData')) {
            $data = (array) $resp->getData(true);
            return [
                'ok' => true,
                'action_type' => 'customer_respond_installation_quote',
                'order_id' => (int) $repairRequest->id,
                'track_url' => '/requests/' . $repairRequest->id . '/track',
                'total_payable' => $data['total_payable'] ?? null,
                'message' => (string) ($data['message'] ?? 'Installation quote decision saved.'),
            ];
        }

        throw ValidationException::withMessages(['decision' => 'No active installation quote update is pending for this order.']);
    }

    private function execCustomerMessageVendor(User $user, array $payload): array
    {
        $shopId = (int) ($payload['shop_id'] ?? 0);
        $shop = RepairShop::with('vendorProfile.user')->where('is_active', true)->findOrFail($shopId);
        $reqId = !empty($payload['repair_request_id']) ? (int) $payload['repair_request_id'] : null;

        if ($reqId) {
            $req = RepairRequest::findOrFail($reqId);
            if ($user->role !== 'admin' && (int) $req->customer_id !== (int) $user->id) {
                throw new AuthorizationException('You cannot attach another customer\'s order to a vendor message.');
            }
        }

        $subject = trim((string) ($payload['subject'] ?? 'Customer Inquiry'));
        $messageText = trim((string) ($payload['message'] ?? ''));
        if (mb_strlen($messageText) < 2) {
            throw ValidationException::withMessages(['message' => 'Please enter a message for the workshop.']);
        }

        $ticket = DB::transaction(function () use ($user, $shop, $reqId, $subject, $messageText) {
            $existing = SupportTicket::where('user_id', $user->id)
                ->where('shop_id', $shop->id)
                ->when($reqId !== null, fn ($q) => $q->where('repair_request_id', $reqId))
                ->whereIn('status', ['OPEN', 'IN_PROGRESS'])
                ->orderByDesc('id')
                ->first();

            if ($existing) {
                SupportMessage::create([
                    'ticket_id' => $existing->id,
                    'author_id' => $user->id,
                    'sender_type' => 'user',
                    'message' => Str::limit($messageText, 1200),
                ]);
                $existing->touch();
                return $existing;
            }

            $t = SupportTicket::create([
                'user_id' => $user->id,
                'shop_id' => $shop->id,
                'repair_request_id' => $reqId,
                'subject' => Str::limit($subject, 180),
                'message' => Str::limit($messageText, 1500),
                'status' => 'OPEN',
                'priority' => 'normal',
            ]);

            SupportMessage::create([
                'ticket_id' => $t->id,
                'author_id' => $user->id,
                'sender_type' => 'user',
                'message' => Str::limit($messageText, 1200),
            ]);

            return $t;
        });

        if ($shop->vendorProfile?->user && Schema::hasTable('user_notifications')) {
            app(NotificationHubService::class)->notify($shop->vendorProfile->user, [
                'type' => 'VENDOR_INQUIRY',
                'source_key' => 'support_messages',
                'source_label' => 'Customer Messages',
                'severity' => 'info',
                'title' => "Customer Message from {$user->name}",
                'message' => Str::limit($messageText, 140),
                'action_url' => '/support',
            ]);
        }

        return [
            'ok' => true,
            'action_type' => 'customer_message_vendor',
            'ticket_id' => (int) $ticket->id,
            'support_url' => '/support',
            'message' => "Message sent to {$shop->name} (Ticket #{$ticket->id}). Ask me anytime to check for their reply.",
        ];
    }

    private function execVendorSubmitBid(User $user, array $payload): array
    {
        $shop = $this->resolveOwnedVendorShop($user, (int) ($payload['shop_id'] ?? 0));
        $reqId = (int) ($payload['repair_request_id'] ?? 0);
        $repairRequest = RepairRequest::with('customer')->findOrFail($reqId);

        if (!in_array(strtoupper((string) $repairRequest->status), ['PENDING', 'BIDDING'], true)) {
            throw ValidationException::withMessages(['status' => "Request #{$reqId} is no longer accepting new bids."]);
        }

        $normalizedParts = Bid::normalizePartsList($payload['parts_items'] ?? [], true, 90, true);
        $partsCost = round((float) collect($normalizedParts)->sum('cost'), 2);
        $laborCost = round(max(0.0, (float) ($payload['labor_cost'] ?? 0)), 2);
        $proposedCost = round($partsCost + $laborCost, 2);
        if ($proposedCost <= 0) {
            throw ValidationException::withMessages(['proposed_cost' => 'Bid total must be greater than ৳0.']);
        }
        $warrantySum = Bid::summarizePartsWarranty($normalizedParts);
        $estimatedDays = max(1, min(60, (int) ($payload['estimated_days'] ?? 2)));
        $note = Str::limit(trim((string) ($payload['technician_note'] ?? '')), 950);

        $bid = DB::transaction(function () use ($repairRequest, $shop, $user, $normalizedParts, $partsCost, $laborCost, $proposedCost, $estimatedDays, $warrantySum, $note) {
            $created = Bid::updateOrCreate(
                [
                    'repair_request_id' => $repairRequest->id,
                    'shop_id' => $shop->id,
                ],
                [
                    'parts_cost' => $partsCost,
                    'parts_items' => $normalizedParts,
                    'labor_cost' => $laborCost,
                    'proposed_cost' => $proposedCost,
                    'estimated_days' => $estimatedDays,
                    'has_warranty' => (bool) $warrantySum['has_warranty'],
                    'warranty_days' => (int) $warrantySum['warranty_days'],
                    'technician_note' => $note,
                    'status' => 'ACTIVE',
                ]
            );
            if (strtoupper((string) $repairRequest->status) === RepairRequest::STATUS_PENDING) {
                $repairRequest->transitionTo(RepairRequest::STATUS_BIDDING);
            }
            return $created;
        });

        if ($repairRequest->customer && Schema::hasTable('user_notifications')) {
            app(NotificationHubService::class)->notify($repairRequest->customer, [
                'type' => 'NEW_BID_RECEIVED',
                'source_key' => 'orders',
                'source_label' => 'Orders & Quotes',
                'severity' => 'info',
                'title' => "New Quote from {$shop->name} (#{$repairRequest->id})",
                'message' => "{$shop->name} quoted ৳" . number_format($proposedCost, 0) . " (Est. {$estimatedDays}d).",
                'action_url' => '/requests/' . $repairRequest->id . '/track',
            ]);
        }

        return [
            'ok' => true,
            'action_type' => 'vendor_submit_bid',
            'bid_id' => (int) $bid->id,
            'order_id' => (int) $repairRequest->id,
            'message' => "Submitted itemized bid of ৳" . number_format($proposedCost, 0) . " on Request #{$repairRequest->id}.",
        ];
    }

    private function execVendorSubmitFinalQuote(User $user, array $payload): array
    {
        $jobId = (int) ($payload['repair_job_id'] ?? 0);
        $job = RepairJob::with(['repairRequest.customer', 'shop.vendorProfile'])->findOrFail($jobId);
        $this->resolveOwnedVendorShop($user, (int) $job->shop_id);

        $repairRequest = $job->repairRequest;
        if (!$repairRequest) {
            throw ValidationException::withMessages(['repair_job_id' => 'Parent repair request not found.']);
        }

        $normalizedParts = Bid::normalizePartsList($payload['parts_items'] ?? [], true, 90, true);
        $partsCost = round((float) collect($normalizedParts)->sum('cost'), 2);
        $laborCost = round(max(0.0, (float) ($payload['labor_cost'] ?? 0)), 2);
        $computedFinal = round($partsCost + $laborCost, 2);
        if ($computedFinal <= 0) {
            throw ValidationException::withMessages(['labor_cost' => 'Total quote amount must be greater than ৳0.']);
        }

        $finalQuoteItems = array_map(fn (array $p) => [
            'title' => $p['name'],
            'amount' => (float) $p['cost'],
            'type' => 'part',
            'has_warranty' => (bool) $p['has_warranty'],
            'warranty_days' => (int) $p['warranty_days'],
        ], $normalizedParts);
        if ($laborCost > 0 || empty($finalQuoteItems)) {
            $finalQuoteItems[] = ['title' => 'Technician Labor & Calibration', 'amount' => $laborCost, 'type' => 'labor'];
        }
        $warrantySum = !empty($normalizedParts)
            ? Bid::summarizePartsWarranty($normalizedParts)
            : ['has_warranty' => false, 'warranty_days' => 0];
        $notes = Str::limit(trim((string) ($payload['diagnosis_notes'] ?? '')), 950);

        DB::transaction(function () use ($job, $repairRequest, $normalizedParts, $partsCost, $laborCost, $computedFinal, $finalQuoteItems, $warrantySum, $notes, $user) {
            if (in_array(strtoupper((string) $repairRequest->status), [RepairRequest::STATUS_ASSIGNED, RepairRequest::STATUS_AT_SHOP, RepairRequest::STATUS_DIAGNOSING], true)) {
                $repairRequest->transitionTo(RepairRequest::STATUS_WAITING_APPROVAL);
            }
            $repairRequest->update(['quoted_final_amount' => $computedFinal]);

            $job->update([
                'status' => RepairRequest::STATUS_WAITING_APPROVAL,
                'parts_items' => $normalizedParts,
                'parts_cost' => $partsCost,
                'labor_cost' => $laborCost,
                'final_quoted_amount' => $computedFinal,
                'final_quote_items' => $finalQuoteItems,
                'has_warranty' => (bool) $warrantySum['has_warranty'],
                'warranty_days' => (int) $warrantySum['warranty_days'],
                'diagnosis_notes' => $notes !== '' ? $notes : $job->diagnosis_notes,
            ]);

            Order::syncFromRepairRequest($repairRequest->fresh());
            Tracking::recordEvent($repairRequest->fresh(), 'WAITING_APPROVAL', 'Final bench quote sent for customer approval', [
                'actor_user_id' => $user->id,
            ]);
        });

        if ($repairRequest->customer && Schema::hasTable('user_notifications')) {
            app(NotificationHubService::class)->notify($repairRequest->customer, [
                'type' => 'FINAL_QUOTE_SENT',
                'source_key' => 'orders',
                'source_label' => 'Orders & Quotes',
                'severity' => 'info',
                'title' => "Final Quote Ready for Order #{$repairRequest->id}",
                'message' => ($job->shop?->name ?? 'Workshop') . ' sent an itemized bench quote of ৳' . number_format($computedFinal, 0) . '. Approve or decline from tracking.',
                'action_url' => '/requests/' . $repairRequest->id . '/track',
            ]);
        }

        return [
            'ok' => true,
            'action_type' => 'vendor_submit_final_quote',
            'order_id' => (int) $repairRequest->id,
            'job_id' => (int) $job->id,
            'message' => "Final quote (৳" . number_format($computedFinal, 2) . ") sent to customer for approval on Order #{$repairRequest->id}.",
        ];
    }

    private function execVendorSubmitInstallationQuote(User $user, array $payload): array
    {
        $reqId = (int) ($payload['repair_request_id'] ?? $payload['order_id'] ?? 0);
        $repairRequest = RepairRequest::with('requestedShop')->findOrFail($reqId);
        $this->resolveOwnedVendorShop($user, (int) $repairRequest->requested_shop_id);

        $subPayload = [
            'quote_action' => ($payload['quote_action'] ?? 'quote') === 'unavailable' ? 'unavailable' : 'quote',
            'fee_per_unit' => $payload['fee_per_unit'] ?? $payload['quoted_installation_fee_per_unit'] ?? 0,
            'note' => $payload['note'] ?? $payload['quote_note'] ?? null,
        ];
        $subReq = Request::create("/vendor/direct-orders/{$reqId}/installation-quote", 'POST', $subPayload);
        $subReq->setUserResolver(fn () => $user);
        $subReq->headers->set('Accept', 'application/json');

        $resp = app(StatusTransitionController::class)->submitInstallationQuote($subReq, $reqId);
        if (method_exists($resp, 'getData')) {
            $data = (array) $resp->getData(true);
            return [
                'ok' => true,
                'action_type' => 'vendor_submit_installation_quote',
                'order_id' => $reqId,
                'message' => (string) ($data['message'] ?? "Installation quote updated for Order #{$reqId}."),
            ];
        }

        throw ValidationException::withMessages(['quote_action' => "Installation quote could not be updated for Order #{$reqId}."]);
    }

    private function execVendorRespondDirectOrder(User $user, array $payload): array
    {
        $reqId = (int) ($payload['repair_request_id'] ?? $payload['order_id'] ?? 0);
        $decision = ($payload['decision'] ?? 'accept') === 'decline' ? 'decline' : 'accept';
        $repairRequest = RepairRequest::findOrFail($reqId);
        $this->resolveOwnedVendorShop($user, (int) $repairRequest->requested_shop_id);

        $subReq = Request::create("/vendor/direct-orders/{$reqId}/respond", 'POST', [
            'decision' => $decision,
            'reason' => $payload['reason'] ?? null,
        ]);
        $subReq->setUserResolver(fn () => $user);
        $resp = app(StatusTransitionController::class)->respondToDirectOrder($subReq, $reqId);

        $sessionError = null;
        if ($resp instanceof \Illuminate\Http\RedirectResponse && $resp->getSession()) {
            $sessionError = $resp->getSession()->get('error');
        }
        if (!$sessionError && session()->isStarted()) {
            $sessionError = session()->get('error');
        }
        if ($sessionError) {
            if (session()->isStarted()) {
                session()->forget('error');
            }
            throw ValidationException::withMessages([
                'decision' => (string) $sessionError,
            ]);
        }

        $freshOrder = $repairRequest->fresh();
        $freshStatus = strtoupper((string) ($freshOrder?->status ?? ''));
        if ($decision === 'accept' && $freshStatus !== RepairRequest::STATUS_ASSIGNED) {
            throw ValidationException::withMessages([
                'decision' => "Direct Order #{$reqId} could not be accepted (current status: {$freshStatus}).",
            ]);
        }
        if ($decision === 'decline' && $freshStatus !== RepairRequest::STATUS_REJECTED) {
            throw ValidationException::withMessages([
                'decision' => "Direct Order #{$reqId} could not be declined (current status: {$freshStatus}).",
            ]);
        }

        return [
            'ok' => true,
            'action_type' => 'vendor_respond_direct_order',
            'order_id' => $reqId,
            'message' => $decision === 'accept'
                ? "Direct Order #{$reqId} accepted and moved to Assigned Jobs."
                : "Direct Order #{$reqId} declined.",
        ];
    }

    private function execVendorReplyTicket(User $user, array $payload): array
    {
        $ticketId = (int) ($payload['ticket_id'] ?? 0);
        $ticket = SupportTicket::with(['shop.vendorProfile', 'user'])->findOrFail($ticketId);
        if (!$ticket->shop_id) {
            throw new AuthorizationException('This support ticket does not target a workshop.');
        }
        $this->resolveOwnedVendorShop($user, (int) $ticket->shop_id);

        $msgText = Str::limit(trim((string) ($payload['message'] ?? '')), 1200);
        if (mb_strlen($msgText) < 2) {
            throw ValidationException::withMessages(['message' => 'Reply message cannot be empty.']);
        }

        SupportMessage::create([
            'ticket_id' => $ticket->id,
            'author_id' => $user->id,
            'sender_type' => 'vendor',
            'message' => $msgText,
        ]);

        if ($ticket->status === 'OPEN') {
            $ticket->update(['status' => 'IN_PROGRESS']);
        } else {
            $ticket->touch();
        }

        if ($ticket->user && Schema::hasTable('user_notifications')) {
            app(NotificationHubService::class)->notify($ticket->user, [
                'type' => 'VENDOR_REPLY',
                'source_key' => 'support_messages',
                'source_label' => 'Vendor Reply',
                'severity' => 'info',
                'title' => ($ticket->shop?->name ?? 'Workshop') . " replied on Ticket #{$ticket->id}",
                'message' => Str::limit($msgText, 140),
                'action_url' => '/support',
            ]);
        }

        return [
            'ok' => true,
            'action_type' => 'vendor_reply_ticket',
            'ticket_id' => (int) $ticket->id,
            'message' => "Reply posted to Customer Inquiry #{$ticket->id}.",
        ];
    }

    // =========================================================================
    // HELPERS & AUTHORIZATION GUARDS
    // =========================================================================

    private function authRequiredResponse(string $message): array
    {
        return [
            'reply' => $message,
            'assistant_action' => [
                'type' => 'auth_required',
                'requires_manual_click' => false,
                'login_url' => '/login',
                'register_url' => '/register',
            ],
            'model_gate' => 'action',
        ];
    }

    private function guardCustomerOrderingUser(User $user): void
    {
        if ($user->isBanned()) {
            throw new AuthorizationException('Account restricted: banned accounts cannot place new orders or repair requests.');
        }
        if ($user->role === 'admin' || str_contains((string) $user->role, 'delivery')) {
            throw new AuthorizationException('Please use a customer account to place orders.');
        }
    }

    private function guardNotSelfOrder(User $user, RepairShop $shop): void
    {
        if ($user->role === 'vendor') {
            $ownedProfileId = VendorProfile::where('user_id', $user->id)->value('id');
            if ($ownedProfileId && (int) $shop->vendor_profile_id === (int) $ownedProfileId) {
                throw ValidationException::withMessages([
                    'shop_id' => 'You cannot order spare parts from your own workshop.',
                ]);
            }
        }
    }

    private function resolveOwnedVendorShop(User $user, int $shopId): RepairShop
    {
        if ($user->role === 'admin' && $shopId > 0) {
            return RepairShop::findOrFail($shopId);
        }
        if ($user->role !== 'vendor') {
            throw new AuthorizationException('Only verified workshop vendors can perform this action.');
        }

        $profile = VendorProfile::where('user_id', $user->id)->first();
        if (!$profile || strtolower((string) $profile->verification_status) !== 'approved') {
            throw new AuthorizationException('Your vendor account must be approved before performing workshop actions.');
        }

        $shop = RepairShop::where('vendor_profile_id', $profile->id)
            ->when($shopId > 0, fn ($q) => $q->where('id', $shopId))
            ->first();

        if (!$shop) {
            throw new AuthorizationException('You are not authorized to act on behalf of this workshop.');
        }

        return $shop;
    }

    private function findCustomerTargetOrder(User $user, string $msg): ?RepairRequest
    {
        $explicitId = preg_match('/#?\b(\d+)\b/', $msg, $m) ? (int) $m[1] : null;
        $query = RepairRequest::with(['repairJob.shop', 'requestedShop'])
            ->where('customer_id', $user->id)
            ->orderByDesc('id');

        if ($explicitId) {
            return $query->where('id', $explicitId)->first();
        }

        return $query->whereNotIn('status', [
            RepairRequest::STATUS_COMPLETED,
            RepairRequest::STATUS_RETURNED_TO_CUSTOMER,
            RepairRequest::STATUS_CANCELLED,
            RepairRequest::STATUS_REJECTED,
        ])->first() ?: RepairRequest::with(['repairJob.shop', 'requestedShop'])
            ->where('customer_id', $user->id)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Build canonical cart line array matching ServicePackageController::addSparePartToCart.
     *
     * @return array<string, array<string, mixed>>
     */
    private function buildSparePartCartArray(
        SparePartListing $listing,
        RepairShop $shop,
        int $qty,
        ?string $specCode,
        bool $wantInstallation,
        User $user
    ): array {
        $selectedSpec = $listing->has_specs ? $listing->resolveSpecOption($specCode) : null;
        $listing->setRelation('shop', $shop);
        $installPricing = ($user->role === 'vendor')
            ? ['eligible' => false, 'mode' => 'NONE', 'fee_per_unit' => null, 'source' => null]
            : $listing->resolveInstallationPricing($shop);
        $supportsInstall = (bool) ($installPricing['eligible'] ?? false);
        $maxInstallQty = $listing->maxInstallationQuantity();
        $includeInstallation = $wantInstallation && $supportsInstall && $qty <= $maxInstallQty;

        $breakdown = $listing->calculatePricingBreakdown($qty, $selectedSpec['code'] ?? null);
        $partUnitPrice = (float) $breakdown['effective_unit_price'];
        $installMode = $includeInstallation ? (string) ($installPricing['mode'] ?? 'NONE') : 'NONE';
        $installFeePerUnit = ($includeInstallation && $installMode === 'FIXED')
            ? round((float) ($installPricing['fee_per_unit'] ?? 0), 2)
            : 0.0;
        $effectiveLineUnit = round($partUnitPrice + $installFeePerUnit, 2);

        $specSuffix = $selectedSpec ? (' (' . ($listing->spec_label ?: 'Spec') . ': ' . $selectedSpec['name'] . ')') : '';
        $baseTitle = $listing->title . $specSuffix;
        $title = $includeInstallation ? ($baseTitle . ' + Workshop Installation') : $baseTitle;
        $installQuoteStatus = $includeInstallation
            ? ($installMode === 'QUOTE_REQUIRED' ? 'REQUESTED' : 'FIXED')
            : null;

        $itemKey = 'sp_' . $listing->id . ($selectedSpec ? ('_' . $selectedSpec['code']) : '');
        $warrantyDays = (int) ($listing->warrantyCoverage?->duration_days ?? $listing->warranty_days ?? 0);

        return [
            $itemKey => [
                'id' => $itemKey,
                'spare_part_id' => $listing->id,
                'slug' => $listing->slug,
                'base_title' => $baseTitle,
                'title' => $title,
                'description' => $listing->part_category . ' • Seller: ' . $shop->name,
                'part_unit_price' => $partUnitPrice,
                'supports_installation' => $supportsInstall,
                'max_install_qty' => $maxInstallQty,
                'installation_pricing_mode' => (string) ($installPricing['mode'] ?? 'NONE'),
                'vendor_preset_install_fee' => $installPricing['fee_per_unit'] ?? null,
                'include_installation' => $includeInstallation,
                'installation_eligible' => $supportsInstall,
                'installation_mode' => $installMode,
                'installation_fee_per_unit' => $installFeePerUnit,
                'installation_quote_status' => $installQuoteStatus,
                'quoted_installation_fee_per_unit' => null,
                'price' => $effectiveLineUnit,
                'normal_unit_price' => (float) $breakdown['normal_unit_price'],
                'raw_unit_price' => (float) $breakdown['raw_unit_price'],
                'has_active_offer' => (bool) $breakdown['has_active_offer'],
                'wholesale_enabled' => (bool) $listing->wholesale_enabled,
                'wholesale_min_qty' => (int) ($listing->wholesale_min_qty ?: 100),
                'wholesale_discount_pct' => (float) $breakdown['wholesale_discount_pct'],
                'wholesale_savings' => (float) $breakdown['wholesale_savings'],
                'spec_code' => $selectedSpec['code'] ?? null,
                'spec_name' => $selectedSpec['name'] ?? null,
                'brand' => trim((string) ($listing->brand ?? '')) ?: null,
                'image_url' => $listing->image_url,
                'part_category' => $listing->part_category,
                'category' => 'Spare Parts • ' . $listing->part_category,
                'duration' => max(1, (int) ($listing->handling_hours ?: 1)),
                'has_warranty' => (bool) ($listing->warrantyCoverage !== null || $warrantyDays > 0),
                'warranty_days' => $warrantyDays,
                'warranty_coverage_type' => $listing->warrantyCoverage?->coverage_type ?? \App\Models\SparePartWarranty::COVERAGE_FULL_PROTECTION,
                'warranty_terms' => $listing->warrantyCoverage?->terms,
                'warranty_months' => max(0, (int) round($warrantyDays / 30)),
                'max_stock' => (int) $listing->stock_quantity,
                'quantity' => $qty,
                'source' => 'SPARE_PART',
            ],
        ];
    }
}
