<?php

namespace App\Services;

use App\Models\Bid;
use App\Models\RepairJob;
use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\ShopService;
use App\Models\SparePartListing;
use App\Models\SupportTicket;
use App\Models\User;
use App\Models\VendorProfile;
use Illuminate\Support\Str;

/**
 * Generates itemized vendor quotes from descriptive English/Bengali/Banglish prompts
 * and prepares simultaneous multi-order pending queues for offline or busy vendors.
 *
 * STRICTLY READ-ONLY: Never writes or commits orders, quotes, bids, or messages.
 */
class MistriVendorQuoteService
{
    public function __construct(
        private readonly GeminiHydrogenService $gemini
    ) {
    }

    /**
     * Generate a clean, itemized quote draft from a vendor's descriptive prompt.
     *
     * @param  array{
     *   quote_type?: string,
     *   repair_request?: RepairRequest|null,
     *   repair_job?: RepairJob|null,
     *   shop?: RepairShop|null,
     *   skip_ai?: bool
     * }  $context
     * @return array<string, mixed>
     */
    public function generateQuoteFromPrompt(string $prompt, array $context = []): array
    {
        $cleanPrompt = trim($prompt);
        $quoteType = in_array($context['quote_type'] ?? '', ['bid', 'final_quote', 'installation_quote'], true)
            ? (string) $context['quote_type']
            : 'final_quote';

        /** @var RepairRequest|null $req */
        $req = $context['repair_request'] ?? null;
        /** @var RepairJob|null $job */
        $job = $context['repair_job'] ?? null;
        /** @var RepairShop|null $shop */
        $shop = $context['shop'] ?? ($job?->shop ?? $req?->requestedShop);

        $geminiData = null;
        if (empty($context['skip_ai']) && $cleanPrompt !== '' && $this->gemini->isConfigured()) {
            $geminiData = $this->tryGeminiQuoteParse($cleanPrompt, $quoteType, $req, $job, $shop);
        }

        if (is_array($geminiData)) {
            return $this->finalizeGeneratedQuote($geminiData, $quoteType, $cleanPrompt, $req, $shop, 'gemini');
        }

        $parsed = $this->deterministicParseQuotePrompt($cleanPrompt, $quoteType, $req, $job, $shop);

        return $this->finalizeGeneratedQuote($parsed, $quoteType, $cleanPrompt, $req, $shop, 'deterministic');
    }

    /**
     * Scan all pending workstreams across a vendor's verified shops simultaneously and
     * prepare ready-to-click draft actions without executing any mutation automatically.
     *
     * @return array{
     *   shop_count: int,
     *   total_prepared: int,
     *   counts: array<string, int>,
     *   items: array<int, array<string, mixed>>
     * }
     */
    public function prepareBatchQueueForVendor(
        User $vendorUser,
        ?string $vendorInstruction = null,
        int $limitPerCategory = 5
    ): array {
        $profile = VendorProfile::where('user_id', $vendorUser->id)->first();
        if (!$profile) {
            return [
                'shop_count' => 0,
                'total_prepared' => 0,
                'counts' => [
                    'installation_quotes' => 0,
                    'final_quotes' => 0,
                    'direct_orders' => 0,
                    'marketplace_bids' => 0,
                    'customer_inquiries' => 0,
                ],
                'items' => [],
            ];
        }

        $shops = RepairShop::where('vendor_profile_id', $profile->id)
            ->where('is_active', true)
            ->get()
            ->keyBy('id');
        $shopIds = $shops->keys()->map(fn ($id) => (int) $id)->all();

        if (empty($shopIds)) {
            return [
                'shop_count' => 0,
                'total_prepared' => 0,
                'counts' => [
                    'installation_quotes' => 0,
                    'final_quotes' => 0,
                    'direct_orders' => 0,
                    'marketplace_bids' => 0,
                    'customer_inquiries' => 0,
                ],
                'items' => [],
            ];
        }

        $items = [];
        $counts = [
            'installation_quotes' => 0,
            'final_quotes' => 0,
            'direct_orders' => 0,
            'marketplace_bids' => 0,
            'customer_inquiries' => 0,
        ];

        $instructionClean = trim((string) $vendorInstruction);

        // 1. Direct Orders awaiting PENDING response or Installation Quote
        $pendingDirectOrders = RepairRequest::with(['repairJob', 'customer'])
            ->whereIn('requested_shop_id', $shopIds)
            ->where('source', 'DIRECT_SERVICE')
            ->where('status', RepairRequest::STATUS_PENDING)
            ->orderByDesc('created_at')
            ->limit(25)
            ->get();

        foreach ($pendingDirectOrders as $order) {
            /** @var RepairShop|null $shop */
            $shop = $shops->get((int) $order->requested_shop_id);
            $jobItems = is_array($order->repairJob?->final_quote_items) ? $order->repairJob->final_quote_items : [];
            $installSummary = !empty($jobItems)
                ? OrderPricingEngine::summarizeQuoteItemsInstallation($jobItems)
                : ['installation_quote_status' => 'NONE'];

            $installStatus = strtoupper(trim((string) ($installSummary['installation_quote_status'] ?? 'NONE')));

            if ($installStatus === 'REQUESTED') {
                if ($counts['installation_quotes'] >= $limitPerCategory) {
                    continue;
                }
                $requestedQty = 0;
                foreach ($jobItems as $ji) {
                    if (!is_array($ji)) {
                        continue;
                    }
                    $jiStatus = strtoupper(trim((string) ($ji['installation_quote_status'] ?? '')));
                    if ($jiStatus === 'REQUESTED' || ($jiStatus === '' && !empty($ji['include_installation']))) {
                        $requestedQty += max(1, (int) ($ji['quantity'] ?? 1));
                    }
                }
                $qty = max(1, (int) ($installSummary['requested_quote_qty'] ?? ($requestedQty > 0 ? $requestedQty : 1)));
                $perUnitFee = $this->inferInstallationRateForOrder($shop, $jobItems, $instructionClean);
                $summaryText = "Installation quote requested for {$qty} unit(s). Proposed rate: ৳" . number_format($perUnitFee, 0) . "/unit (+৳" . number_format($perUnitFee * $qty, 0) . ' total fitting).';

                $counts['installation_quotes']++;
                $items[] = [
                    'id' => 'install_' . $order->id,
                    'category' => 'installation_quote',
                    'category_label' => 'Installation Quote',
                    'order_id' => (int) $order->id,
                    'shop_id' => (int) $order->requested_shop_id,
                    'shop_name' => (string) ($shop?->name ?? 'Branch'),
                    'title' => "Order #{$order->id} • " . ($order->title ?: 'Spare Part Installation'),
                    'customer_name' => (string) ($order->customer?->name ?? 'Customer'),
                    'summary' => $summaryText,
                    'quote' => [
                        'quoted_installation_fee_per_unit' => $perUnitFee,
                        'requested_qty' => $qty,
                        'total_installation_fee' => round($perUnitFee * $qty, 2),
                    ],
                    'execute_action_type' => 'vendor_submit_installation_quote',
                    'payload' => [
                        'repair_request_id' => (int) $order->id,
                        'quote_action' => 'quote',
                        'quoted_installation_fee_per_unit' => $perUnitFee,
                    ],
                    'confirm_label' => 'Send ৳' . number_format($perUnitFee, 0) . '/unit Quote',
                    'secondary_action_type' => 'vendor_submit_installation_quote',
                    'secondary_payload' => [
                        'repair_request_id' => (int) $order->id,
                        'quote_action' => 'unavailable',
                    ],
                    'secondary_label' => 'Mark Part-Only',
                ];
            } elseif (in_array($installStatus, ['QUOTED', 'UNAVAILABLE'], true)) {
                // Waiting on customer decision — not ready to accept in Direct Orders bucket.
                continue;
            } else {
                if ($counts['direct_orders'] >= $limitPerCategory) {
                    continue;
                }
                $total = (float) ($order->quoted_final_amount ?? $order->repairJob?->final_quoted_amount ?? 0);
                $counts['direct_orders']++;
                $items[] = [
                    'id' => 'direct_' . $order->id,
                    'category' => 'direct_order',
                    'category_label' => 'Direct Order',
                    'order_id' => (int) $order->id,
                    'shop_id' => (int) $order->requested_shop_id,
                    'shop_name' => (string) ($shop?->name ?? 'Branch'),
                    'title' => "Order #{$order->id} • " . ($order->title ?: 'Direct Booking'),
                    'customer_name' => (string) ($order->customer?->name ?? 'Customer'),
                    'summary' => "New direct booking (৳" . number_format($total, 0) . ') awaiting confirmation.',
                    'execute_action_type' => 'vendor_respond_direct_order',
                    'payload' => [
                        'repair_request_id' => (int) $order->id,
                        'decision' => 'accept',
                    ],
                    'confirm_label' => 'Accept Order',
                    'secondary_action_type' => 'vendor_respond_direct_order',
                    'secondary_payload' => [
                        'repair_request_id' => (int) $order->id,
                        'decision' => 'decline',
                    ],
                    'secondary_label' => 'Decline Order',
                ];
            }
        }

        // 2. Assigned Bench Jobs needing Final Bench Quote (Quote 2 -> WAITING_APPROVAL)
        $benchJobs = RepairJob::with(['repairRequest.customer', 'shop'])
            ->whereIn('shop_id', $shopIds)
            ->whereHas('repairRequest', function ($q) {
                $q->whereIn('status', [
                    RepairRequest::STATUS_ASSIGNED,
                    RepairRequest::STATUS_AT_SHOP,
                    RepairRequest::STATUS_DIAGNOSING,
                ])->where('source', '!=', 'DIRECT_SERVICE');
            })
            ->orderByDesc('updated_at')
            ->limit($limitPerCategory)
            ->get();

        foreach ($benchJobs as $job) {
            $req = $job->repairRequest;
            if (!$req) {
                continue;
            }
            $draftPrompt = $instructionClean !== '' && !preg_match('/^(process|handle|prepare|check|show|draft|offline|pending|my)\b/i', $instructionClean)
                ? $instructionClean
                : trim(($req->brand ?? '') . ' ' . ($req->model_name ?? '') . ' ' . ($req->issue_title ?? $req->title ?? ''));

            $quote = $this->generateQuoteFromPrompt($draftPrompt, [
                'quote_type' => 'final_quote',
                'repair_request' => $req,
                'repair_job' => $job,
                'shop' => $job->shop,
                'skip_ai' => true,
            ]);

            $counts['final_quotes']++;
            $items[] = [
                'id' => 'job_' . $job->id,
                'category' => 'final_quote',
                'category_label' => 'Bench Final Quote',
                'order_id' => (int) $req->id,
                'job_id' => (int) $job->id,
                'shop_id' => (int) $job->shop_id,
                'shop_name' => (string) ($job->shop?->name ?? 'Workshop'),
                'title' => "Job #{$job->id} (Order #{$req->id}) • " . ($req->title ?: 'Bench Diagnosis'),
                'customer_name' => (string) ($req->customer?->name ?? 'Customer'),
                'summary' => $quote['clean_customer_summary'],
                'quote' => $quote,
                'execute_action_type' => 'vendor_submit_final_quote',
                'payload' => [
                    'repair_job_id' => (int) $job->id,
                    'parts_items' => $quote['parts_items'],
                    'labor_cost' => $quote['labor_cost'],
                    'diagnosis_notes' => $quote['diagnosis_notes'],
                ],
                'confirm_label' => 'Send Final Quote (৳' . number_format((float) $quote['total_amount'], 0) . ')',
            ];
        }

        // 3. Open Marketplace Requests matching shop (no existing active bid from vendor)
        $openMarketRequests = RepairRequest::with(['customer', 'bids'])
            ->whereIn('status', [RepairRequest::STATUS_PENDING, RepairRequest::STATUS_BIDDING])
            ->where(function ($q) {
                $q->whereNull('source')->orWhere('source', '!=', 'DIRECT_SERVICE');
            })
            ->whereNull('selected_bid_id')
            ->orderByDesc('created_at')
            ->limit(20)
            ->get();

        $primaryShop = $shops->first();
        foreach ($openMarketRequests as $req) {
            if ($counts['marketplace_bids'] >= $limitPerCategory) {
                break;
            }
            $alreadyBid = $req->bids->contains(fn ($b) => in_array((int) $b->shop_id, $shopIds, true) && $b->status === 'ACTIVE');
            if ($alreadyBid || !$primaryShop) {
                continue;
            }

            $bidPrompt = trim(($req->brand ?? '') . ' ' . ($req->model_name ?? '') . ' ' . ($req->issue_title ?? $req->title ?? ''));
            $quote = $this->generateQuoteFromPrompt($bidPrompt, [
                'quote_type' => 'bid',
                'repair_request' => $req,
                'shop' => $primaryShop,
                'skip_ai' => true,
            ]);

            $counts['marketplace_bids']++;
            $items[] = [
                'id' => 'bid_' . $req->id,
                'category' => 'marketplace_bid',
                'category_label' => 'Open Market Bid',
                'order_id' => (int) $req->id,
                'shop_id' => (int) $primaryShop->id,
                'shop_name' => (string) $primaryShop->name,
                'title' => "Request #{$req->id} • " . ($req->title ?: 'Repair Request'),
                'customer_name' => (string) ($req->customer?->name ?? 'Customer'),
                'summary' => $quote['clean_customer_summary'],
                'quote' => $quote,
                'execute_action_type' => 'vendor_submit_bid',
                'payload' => [
                    'repair_request_id' => (int) $req->id,
                    'shop_id' => (int) $primaryShop->id,
                    'parts_items' => $quote['parts_items'],
                    'labor_cost' => $quote['labor_cost'],
                    'estimated_days' => $quote['estimated_days'],
                    'technician_note' => $quote['diagnosis_notes'],
                ],
                'confirm_label' => 'Submit Bid (৳' . number_format((float) $quote['total_amount'], 0) . ')',
            ];
        }

        // 4. Unanswered Customer Inquiries addressed to Vendor's Shops
        $openTickets = SupportTicket::with(['user', 'shop', 'messages'])
            ->whereIn('shop_id', $shopIds)
            ->whereIn('status', ['OPEN', 'IN_PROGRESS'])
            ->orderByDesc('updated_at')
            ->limit(15)
            ->get();

        foreach ($openTickets as $ticket) {
            if ($counts['customer_inquiries'] >= $limitPerCategory) {
                break;
            }
            $latestMsg = $ticket->messages->sortBy('id')->last();
            if ($latestMsg && $latestMsg->sender_type === 'vendor') {
                continue;
            }
            /** @var RepairShop|null $tShop */
            $tShop = $shops->get((int) $ticket->shop_id);
            $questionText = (string) ($latestMsg?->message ?: $ticket->message);
            $catalogBrief = $tShop ? $this->buildOfflineShopCatalogBrief($tShop, $questionText) : null;
            $replyDraft = "Hello " . ($ticket->user?->name ?? 'there') . ", thanks for contacting " . ($tShop?->name ?? 'our workshop') . " regarding \"{$ticket->subject}\". "
                . ($catalogBrief ? ($catalogBrief . ' ') : 'Yes, we can inspect and assist with this right away. ')
                . "Let us know if you'd like to confirm a booking or visit our shop.";

            $counts['customer_inquiries']++;
            $items[] = [
                'id' => 'ticket_' . $ticket->id,
                'category' => 'customer_inquiry',
                'category_label' => 'Customer Message',
                'ticket_id' => (int) $ticket->id,
                'shop_id' => (int) $ticket->shop_id,
                'shop_name' => (string) ($tShop?->name ?? 'Shop'),
                'title' => "Ticket #{$ticket->id} • {$ticket->subject}",
                'customer_name' => (string) ($ticket->user?->name ?? 'Customer'),
                'summary' => "Customer asked: \"" . Str::limit($questionText, 120) . "\"",
                'draft_reply' => $replyDraft,
                'execute_action_type' => 'vendor_reply_ticket',
                'payload' => [
                    'ticket_id' => (int) $ticket->id,
                    'message' => $replyDraft,
                ],
                'confirm_label' => 'Send Reply',
            ];
        }

        return [
            'shop_count' => $shops->count(),
            'total_prepared' => count($items),
            'counts' => $counts,
            'items' => $items,
        ];
    }

    /**
     * Build a real-DB catalog & policy snapshot for a shop when the customer sends an inquiry
     * (useful immediately when the vendor is offline).
     */
    public function buildOfflineShopCatalogBrief(RepairShop $shop, string $customerMessage): ?string
    {
        $parts = [];
        $kwTokens = array_values(array_filter(
            preg_split('/[^a-z0-9]+/i', strtolower($customerMessage)) ?: [],
            fn ($t) => strlen($t) >= 3 && !in_array($t, ['the', 'and', 'for', 'with', 'how', 'much', 'does', 'cost', 'price', 'this', 'that', 'shop', 'vendor', 'order', 'have', 'you'], true)
        ));

        $listings = SparePartListing::where('shop_id', $shop->id)
            ->where('is_active', true)
            ->where('stock_quantity', '>', 0)
            ->limit(25)
            ->get();

        $matchedParts = [];
        foreach ($listings as $listing) {
            $blob = strtolower($listing->title . ' ' . $listing->compatible_model . ' ' . $listing->part_category);
            $score = 0;
            foreach ($kwTokens as $tok) {
                if (str_contains($blob, $tok)) {
                    $score++;
                }
            }
            if ($score > 0) {
                $matchedParts[] = [
                    'score' => $score,
                    'title' => $listing->title,
                    'price' => $listing->effectiveBasePrice(),
                    'stock' => (int) $listing->stock_quantity,
                ];
            }
        }
        usort($matchedParts, fn ($a, $b) => $b['score'] <=> $a['score']);
        if (!empty($matchedParts)) {
            $top = array_slice($matchedParts, 0, 2);
            $parts[] = 'Catalog match: ' . implode('; ', array_map(
                fn ($p) => "{$p['title']} at ৳" . number_format($p['price'], 0) . " ({$p['stock']} in stock)",
                $top
            ));
        }

        $services = ShopService::where('shop_id', $shop->id)->where('is_active', true)->limit(20)->get();
        foreach ($services as $svc) {
            $sBlob = strtolower((string) $svc->name . ' ' . (string) $svc->issue_category);
            foreach ($kwTokens as $tok) {
                if (str_contains($sBlob, $tok) && $svc->effectivePrice() > 0) {
                    $parts[] = "{$svc->name}: ৳" . number_format((float) $svc->effectivePrice(), 0);
                    break 2;
                }
            }
        }

        $areaStr = trim(implode(', ', array_filter([$shop->area, $shop->city])));
        $handover = [];
        if ($shop->supportsInShopRepair()) {
            $handover[] = 'Walk-in';
        }
        if ($shop->supportsCourierPickup()) {
            $handover[] = 'Courier pickup/delivery';
        }
        if (!empty($handover) || $areaStr !== '') {
            $parts[] = trim(($areaStr !== '' ? "{$areaStr}" : 'Workshop') . (!empty($handover) ? (' • ' . implode(' & ', $handover)) : ''));
        }

        return !empty($parts) ? implode(' | ', $parts) . '.' : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function tryGeminiQuoteParse(
        string $prompt,
        string $quoteType,
        ?RepairRequest $req,
        ?RepairJob $job,
        ?RepairShop $shop
    ): ?array {
        $systemPrompt = <<<PROMPT
You are Mistri AI Quote Assistant for verified repair shops on Meramot (Bangladesh).
Convert the vendor's rough or descriptive quote prompt (English, Bengali, or Banglish) into a clean, transparent, customer-ready itemized repair quote.
Return STRICT JSON ONLY with these exact keys:
- "parts_items": array of {"name": string, "cost": number, "has_warranty": boolean, "warranty_days": integer}
- "labor_cost": number (bench labor / technician fitting fee in BDT; >= 0)
- "estimated_days": integer (1 to 60)
- "quoted_installation_fee_per_unit": number (only if quote_type is installation_quote, else 0)
- "diagnosis_notes": string (clean 1-2 sentence technical note for the customer)
- "clean_customer_summary": string (polished, polite 2-3 sentence quote explanation ready for the customer to review and Approve/Reject)
PROMPT;

        $ctxLines = [
            "Quote Type: {$quoteType}",
            'Shop: ' . ($shop?->name ?? 'Verified Workshop'),
        ];
        if ($req) {
            $ctxLines[] = "Order #{$req->id}: {$req->title} ({$req->brand} {$req->model_name} • {$req->issue_category})";
        }
        if ($job) {
            $ctxLines[] = "Existing Parts Subtotal: ৳" . number_format((float) ($job->parts_cost ?? 0), 2) . ", Existing Labor: ৳" . number_format((float) ($job->labor_cost ?? 0), 2);
        }
        $ctxLines[] = "Vendor Prompt: {$prompt}";

        $res = $this->gemini->callDirectGemini(
            $systemPrompt,
            [['role' => 'user', 'parts' => [['text' => implode("\n", $ctxLines)]]]],
            true,
            0.2,
            900
        );

        if (!$res || empty($res['text'])) {
            return null;
        }

        $rawJson = trim((string) $res['text']);
        $rawJson = preg_replace('/^```(?:json)?\s*|\s*```$/m', '', $rawJson) ?? $rawJson;
        $decoded = json_decode($rawJson, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Deterministic offline / fallback parser for vendor quote prompts.
     *
     * @return array<string, mixed>
     */
    private function deterministicParseQuotePrompt(
        string $prompt,
        string $quoteType,
        ?RepairRequest $req,
        ?RepairJob $job,
        ?RepairShop $shop
    ): array {
        $asciiPrompt = $this->bengaliDigitsToAscii($prompt);
        $lower = strtolower($asciiPrompt);

        // Parse warranty duration globally from prompt
        $hasWarranty = !preg_match('/\b(no\s*warranty|without\s*warranty|warranty\s*nai|ওয়ারেন্টি\s*নেই)\b/iu', $asciiPrompt);
        $warrantyDays = $hasWarranty ? 90 : 0;
        if ($hasWarranty && preg_match('/(\d{1,3})\s*(?:days?|d|din|দিন)\b\s*(?:of\s*)?(?:warranty|ওয়ারেন্টি)/iu', $asciiPrompt, $wm)) {
            $warrantyDays = max(1, min(730, (int) $wm[1]));
        } elseif ($hasWarranty && preg_match('/(\d{1,2})\s*(?:months?|mas|mash|মাস)\b\s*(?:of\s*)?(?:warranty|ওয়ারেন্টি)?/iu', $asciiPrompt, $wm)) {
            $warrantyDays = max(30, min(730, (int) $wm[1] * 30));
        } elseif ($hasWarranty && preg_match('/(\d)\s*(?:years?|yr|bochor|বছর)\b\s*(?:of\s*)?(?:warranty|ওয়ারেন্টি)?/iu', $asciiPrompt, $wm)) {
            $warrantyDays = max(365, min(730, (int) $wm[1] * 365));
        }

        // Parse turnaround days after stripping explicit warranty phrases to prevent regex backtracking
        $turnaroundScan = (string) preg_replace('/\b\d{1,3}\s*(?:days?|d|din|দিন|months?|mas|mash|মাস|years?|yr|bochor|বছর)\b\s*(?:of\s*)?(?:warranty|ওয়ারেন্টি)\b/iu', ' ', $lower);
        $estimatedDays = 2;
        if (preg_match('/\b(same\s*day|today|ajke|আজকে)\b/iu', $turnaroundScan)) {
            $estimatedDays = 1;
        } elseif (preg_match('/(\d{1,3})\s*(?:hours?|hrs?|ghonta|ঘণ্টা)\b/iu', $turnaroundScan, $tm)) {
            $estimatedDays = max(1, (int) ceil(((int) $tm[1]) / 24));
        } elseif (preg_match('/(?<!\d)(\d{1,2})\s*(?:days?|din|দিন)\b/iu', $turnaroundScan, $tm)) {
            $estimatedDays = max(1, min(60, (int) $tm[1]));
        }

        // Parse installation per-unit fee if applicable
        $installPerUnit = 0.0;
        if ($quoteType === 'installation_quote') {
            if (preg_match('/(?:৳|bdt|tk|taka)?\s*([\d,]+(?:\.\d+)?)\s*(?:\/|\s*per\s*(?:unit|qty|piece|pc)|each|প্রতি)?/i', $asciiPrompt, $im)) {
                $installPerUnit = round((float) str_replace(',', '', $im[1]), 2);
            }
            if ($installPerUnit <= 0 && $shop) {
                $installPerUnit = $this->inferInstallationRateForOrder($shop, is_array($job?->final_quote_items) ? $job->final_quote_items : [], $asciiPrompt);
            }
        }

        $partsItems = [];
        $laborCost = 0.0;

        // Split clauses cleanly while avoiding splitting thousand separators inside numbers
        $clauses = preg_split('/\s*(?:,|;|\+|\n|\band\b|\bar\b|এবং|আর)\s*/iu', $asciiPrompt) ?: [$asciiPrompt];

        foreach ($clauses as $clause) {
            $c = trim($clause);
            if ($c === '') {
                continue;
            }

            // Skip pure warranty or turnaround clauses so "90 days" isn't treated as BDT 90
            $isPureMeta = preg_match('/^[\d,\s]*(days?|months?|years?|hrs?|hours?|din|warranty|turnaround|eta)\b/i', $c) === 1
                && !preg_match('/(৳|tk|taka|bdt|labor|fitting|service|display|screen|battery|camera|port|motherboard|ic|fan|keyboard|hinge|glass|seal|gasket)/i', $c);
            if ($isPureMeta) {
                continue;
            }

            // Extract candidate price from clause (ignoring numbers attached to warranty/days)
            $cleanedForPrice = (string) preg_replace('/\b\d+\s*(?:days?|months?|years?|hours?|hrs?|din|mas|bochor)\b/i', ' ', $c);
            $cleanedForPrice = (string) preg_replace('/\b(?:s|a|m|i|x|gen|pro|t)\d{1,3}\b/i', ' ', $cleanedForPrice);

            $clausePrice = 0.0;
            if (preg_match('/(?:৳|bdt|tk|taka)\s*([\d,]{2,7}(?:\.\d+)?)/iu', $cleanedForPrice, $pm)) {
                $clausePrice = (float) str_replace(',', '', $pm[1]);
            } elseif (preg_match('/([\d,]{2,7}(?:\.\d+)?)\s*(?:৳|bdt|tk|taka)?\b/i', $cleanedForPrice, $pm)) {
                $clausePrice = (float) str_replace(',', '', $pm[1]);
            }

            if ($clausePrice <= 0) {
                continue;
            }

            $isLaborClause = preg_match('/\b(labor|labour|bench\s*fee|service\s*charge|fitting|installation|technician|majuri|workmanship)\b|(মজুরি|ফিটিং|সার্ভিস\s*চার্জ)/iu', $c) === 1;
            if ($isLaborClause) {
                $laborCost += $clausePrice;
                continue;
            }

            $partName = (string) preg_replace('/(?:৳|bdt|tk|taka)\s*[\d,]+(?:\.\d+)?/iu', '', $cleanedForPrice);
            $partName = (string) preg_replace('/\b[\d,]+(?:\.\d+)?\s*(?:৳|bdt|tk|taka)?\b/iu', '', $partName);
            $partName = (string) preg_replace('/\b(warranty|with|for|include|includes|included|price|cost|quote|only|per|unit|approx)\b/i', '', $partName);
            $partName = trim((string) preg_replace('/[:\-–\s]{2,}|^[:\-–\s]+|[:\-–\s]+$/', ' ', $partName));
            if ($partName === '') {
                $partName = ($req?->issue_category && $req->issue_category !== 'Other')
                    ? ($req->issue_category . ' Replacement Part')
                    : 'Replacement Component';
            }

            $partsItems[] = [
                'name' => Str::title(Str::limit($partName, 90, '')),
                'cost' => round($clausePrice, 2),
                'has_warranty' => $hasWarranty,
                'warranty_days' => $warrantyDays,
            ];
        }

        // If vendor typed a descriptive fault prompt without numbers, pull baseline from job or catalog
        if (empty($partsItems) && $laborCost <= 0 && $quoteType !== 'installation_quote') {
            if ($job && is_array($job->parts_items) && !empty($job->parts_items)) {
                $partsItems = Bid::normalizePartsList($job->parts_items, false, $warrantyDays, $hasWarranty);
                $laborCost = max(500.0, (float) ($job->labor_cost ?? 800.0));
            } else {
                $catalogMatch = $shop ? $this->matchShopCatalogForRequest($shop, $req, $asciiPrompt) : null;
                if ($catalogMatch) {
                    $partsItems[] = [
                        'name' => $catalogMatch['name'],
                        'cost' => $catalogMatch['cost'],
                        'has_warranty' => $hasWarranty,
                        'warranty_days' => $warrantyDays,
                    ];
                } elseif ($req) {
                    $label = trim(($req->brand ?? '') . ' ' . ($req->model_name ?? '') . ' ' . ($req->issue_category ?: 'Repair Component'));
                    $partsItems[] = [
                        'name' => trim($label) ?: 'Replacement Assembly',
                        'cost' => 1500.0,
                        'has_warranty' => $hasWarranty,
                        'warranty_days' => $warrantyDays,
                    ];
                }
                $laborCost = (float) ($shop?->base_labor_fee > 0 ? $shop->base_labor_fee : 800.0);
            }
        }

        // Clean technical note from raw prompt
        $note = trim($prompt);
        if (strlen($note) < 8 && $req) {
            $note = "Inspection & replacement prepared for {$req->title}.";
        }

        return [
            'parts_items' => $partsItems,
            'labor_cost' => round($laborCost, 2),
            'estimated_days' => $estimatedDays,
            'quoted_installation_fee_per_unit' => $installPerUnit,
            'diagnosis_notes' => Str::limit($note, 450),
        ];
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private function finalizeGeneratedQuote(
        array $raw,
        string $quoteType,
        string $prompt,
        ?RepairRequest $req,
        ?RepairShop $shop,
        string $source
    ): array {
        $normalizedParts = Bid::normalizePartsList($raw['parts_items'] ?? [], true, 90, true);
        foreach ($normalizedParts as &$np) {
            $np['cost'] = round(min(2000000.0, max(0.0, (float) $np['cost'])), 2);
            $np['warranty_days'] = $np['has_warranty'] ? max(1, min(730, (int) $np['warranty_days'])) : 0;
        }
        unset($np);

        $partsCost = round((float) collect($normalizedParts)->sum('cost'), 2);
        $laborCost = round(min(2000000.0, max(0.0, (float) ($raw['labor_cost'] ?? 0))), 2);
        $estimatedDays = max(1, min(60, (int) ($raw['estimated_days'] ?? 2)));
        $installPerUnit = round(min(50000.0, max(0.0, (float) ($raw['quoted_installation_fee_per_unit'] ?? 0))), 2);

        $totalAmount = $quoteType === 'installation_quote'
            ? $installPerUnit
            : round($partsCost + $laborCost, 2);

        $warrantySummary = !empty($normalizedParts)
            ? Bid::summarizePartsWarranty($normalizedParts)
            : ['has_warranty' => false, 'warranty_days' => 0, 'warrantied_count' => 0, 'total_count' => 0];
        $warrantyLabel = Bid::formatPartsWarrantySummary($normalizedParts);

        $diagnosisNotes = trim((string) ($raw['diagnosis_notes'] ?? ''));
        if ($diagnosisNotes === '') {
            $diagnosisNotes = trim($prompt) ?: 'Bench inspection & component quote prepared.';
        }

        $cleanCustomerSummary = trim((string) ($raw['clean_customer_summary'] ?? ''));
        if ($cleanCustomerSummary === '') {
            if ($quoteType === 'installation_quote') {
                $cleanCustomerSummary = ($shop?->name ?? 'Workshop') . " quoted ৳" . number_format($installPerUnit, 0) . "/unit for workshop installation. Choose to proceed with installation or part-only.";
            } else {
                $partsListText = !empty($normalizedParts)
                    ? implode(', ', array_map(fn ($p) => "{$p['name']} (৳" . number_format($p['cost'], 0) . ')', $normalizedParts))
                    : 'Bench labor service';
                $cleanCustomerSummary = "Itemized quote totaling ৳" . number_format($totalAmount, 2)
                    . " ({$partsListText}; Bench Labor ৳" . number_format($laborCost, 0) . ") • {$warrantyLabel} • Est. {$estimatedDays} day(s).";
            }
        }

        return [
            'quote_type' => $quoteType,
            'source' => $source,
            'parts_items' => $normalizedParts,
            'parts_cost' => $partsCost,
            'labor_cost' => $laborCost,
            'total_amount' => $totalAmount,
            'estimated_days' => $estimatedDays,
            'quoted_installation_fee_per_unit' => $installPerUnit,
            'has_warranty' => (bool) ($warrantySummary['has_warranty'] ?? false),
            'warranty_days' => (int) ($warrantySummary['warranty_days'] ?? 0),
            'warranty_summary' => $warrantyLabel,
            'diagnosis_notes' => Str::limit($diagnosisNotes, 900),
            'clean_customer_summary' => Str::limit($cleanCustomerSummary, 900),
        ];
    }

    private function inferInstallationRateForOrder(?RepairShop $shop, array $jobItems, string $hintText): float
    {
        if (preg_match('/(?:৳|bdt|tk|taka)?\s*([\d,]{2,6})\s*(?:\/|\s*per\s*(?:unit|qty|piece)|each)?/iu', $hintText, $m)) {
            $parsed = round((float) str_replace(',', '', $m[1]), 2);
            if ($parsed >= 50 && $parsed <= 50000) {
                return $parsed;
            }
        }

        if ($shop) {
            foreach ($jobItems as $it) {
                $cat = trim((string) ($it['category'] ?? $it['part_category'] ?? ''));
                if ($cat !== '') {
                    $rate = $shop->getPartCategoryInstallationRate($cat);
                    if ($rate !== null && $rate > 0) {
                        return $rate;
                    }
                }
            }

            if ((float) ($shop->base_labor_fee ?? 0) > 0) {
                return round((float) $shop->base_labor_fee, 2);
            }
        }

        return 450.00;
    }

    /**
     * @return array{name: string, cost: float}|null
     */
    private function matchShopCatalogForRequest(RepairShop $shop, ?RepairRequest $req, string $text): ?array
    {
        $needleText = strtolower(trim(($req?->brand ?? '') . ' ' . ($req?->model_name ?? '') . ' ' . ($req?->issue_title ?? '') . ' ' . $text));
        $tokens = array_values(array_filter(
            preg_split('/[^a-z0-9]+/i', $needleText) ?: [],
            fn ($t) => strlen($t) >= 3
        ));

        $listings = SparePartListing::where('shop_id', $shop->id)
            ->where('is_active', true)
            ->where('stock_quantity', '>', 0)
            ->limit(25)
            ->get();

        $best = null;
        $bestScore = 0;
        foreach ($listings as $listing) {
            $blob = strtolower($listing->title . ' ' . $listing->compatible_model . ' ' . $listing->part_category);
            $score = 0;
            foreach ($tokens as $tok) {
                if (str_contains($blob, $tok)) {
                    $score++;
                }
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = ['name' => $listing->title, 'cost' => round($listing->effectiveBasePrice(), 2)];
            }
        }

        return $best;
    }

    private function bengaliDigitsToAscii(string $input): string
    {
        return str_replace(
            ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'],
            ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'],
            $input
        );
    }
}
