<?php

namespace Tests\Feature;

use App\Models\Bid;
use App\Models\RepairJob;
use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\SparePartListing;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\User;
use App\Models\UserNotification;
use App\Models\VendorProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MistriAgentAssistantTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Simulate Render EU production fallback mode (Gemini HTTP 400 location blocked)
        // so every single test proves dual-engine PHP resilience.
        Config::set('services.gemini.api_key', 'AIzaSyTestHydrogenKey1234567890');
        Config::set('services.gemini.model', 'gemini-4-hydrogen');
        Config::set('services.gemini.enable_ai_chat', true);
    }

    private function fakeRegionBlockedUpstream(): void
    {
        Http::fake([
            'http://127.0.0.1:5000/*' => Http::response([], 503),
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'error' => ['message' => 'User location is not supported for the API use.'],
            ], 400),
            '*' => Http::response([], 404),
        ]);
    }

    private function seedVendorShop(string $name = 'Dhanmondi Phone Fix', string $slug = 'dhanmondi-phone-fix', float $rating = 4.9): array
    {
        $vendorUser = User::factory()->create(['role' => 'vendor', 'name' => "{$name} Owner"]);
        $profile = VendorProfile::create([
            'user_id' => $vendorUser->id,
            'owner_name' => $vendorUser->name,
            'shop_name' => $name,
            'business_license_no' => 'TL-' . rand(10000, 99999),
            'nid_number' => '1990123456789',
            'verification_status' => 'approved',
            'shop_address' => 'Road 27, Dhanmondi, Dhaka',
        ]);
        $shop = RepairShop::create([
            'vendor_profile_id' => $profile->id,
            'name' => $name,
            'slug' => $slug,
            'address' => 'Road 27, Dhanmondi, Dhaka',
            'area' => 'Dhanmondi',
            'city' => 'Dhaka',
            'latitude' => 23.7465,
            'longitude' => 90.3760,
            'rating' => $rating,
            'review_count' => 24,
            'is_active' => true,
            'is_public' => true,
            'setup_complete' => true,
            'accepts_direct_orders' => true,
            'supports_pickup' => true,
            'supports_onsite_repair' => true,
            'categories' => ['IN_SHOP_REPAIR', 'COURIER_PICKUP', 'SPARE_PARTS', 'FIXED_PACKAGES'],
            'base_labor_fee' => 800,
        ]);

        return [$vendorUser, $profile, $shop];
    }

    private function seedSparePart(RepairShop $shop, VendorProfile $profile, string $title, string $slug, float $price, int $stock = 5, ?float $assemblyFee = null): SparePartListing
    {
        return SparePartListing::create([
            'shop_id' => $shop->id,
            'vendor_profile_id' => $profile->id,
            'slug' => $slug,
            'product_group_key' => $slug,
            'title' => $title,
            'part_category' => 'Camera Module & Lens',
            'brand' => 'Apple',
            'compatible_model' => 'iPhone 16 Pro',
            'condition_label' => 'Brand New',
            'base_price' => $price,
            'assembly_fee' => $assemblyFee,
            'warranty_days' => 90,
            'stock_quantity' => $stock,
            'is_active' => true,
        ]);
    }

    /** @test */
    public function show_the_listings_followup_inherits_device_and_triggers_prefilled_store_navigation_without_leaking_shop_labor()
    {
        $this->fakeRegionBlockedUpstream();
        [$vendorUser, $profile, $shop] = $this->seedVendorShop();
        $this->seedSparePart($shop, $profile, 'Original iPhone 16 Pro Back Camera', 'orig-iphone-16-pro-back-camera', 7999, 4);
        $this->seedSparePart($shop, $profile, 'iPhone 16 Pro Camera Glass Ring', 'iphone-16-pro-camera-glass', 599, 10);

        $customer = User::factory()->create(['role' => 'customer']);

        // Turn 1: Ask about iPhone 16 Pro camera module
        $t1 = $this->actingAs($customer)->postJson('/ai-consultant/message', [
            'device_category' => 'Auto',
            'user_message' => 'iPhone 16 Pro camera module',
            'history' => [],
        ]);
        $t1->assertStatus(200);
        $this->assertNotEmpty($t1->json('matched_parts'));
        $this->assertSame('/spare-parts?q=iPhone%2016%20Pro%20camera', $t1->json('store_search.url'));
        $this->assertFalse((bool) $t1->json('store_search.auto_navigate'));

        // Turn 2: Follow-up "Show the listings"
        $t2 = $this->actingAs($customer)->postJson('/ai-consultant/message', [
            'device_category' => 'Phone',
            'user_message' => 'Show the listings',
            'session_id' => $t1->json('session_id'),
            'history' => [
                ['role' => 'user', 'text' => 'iPhone 16 Pro camera module'],
                ['role' => 'assistant', 'text' => $t1->json('reply')],
            ],
        ]);
        $t2->assertStatus(200);

        $reply = (string) $t2->json('reply');
        $this->assertStringNotContainsStringIgnoringCase('show listings', $reply);
        $this->assertStringNotContainsString('1,000', $reply);
        $this->assertStringNotContainsString('1,300', $reply);
        $this->assertStringContainsString('iPhone 16 Pro', $reply);
        $this->assertTrue((bool) $t2->json('store_search.auto_navigate'));
        $this->assertSame('/spare-parts?q=iPhone%2016%20Pro%20camera', $t2->json('store_search.url'));
        $this->assertSame('Original iPhone 16 Pro Back Camera', $t2->json('matched_parts.0.title'));

        // Reloading sessions never triggers auto_navigate redirect loop
        $sessionsRes = $this->actingAs($customer)->getJson('/ai-consultant/sessions');
        $sessionsRes->assertStatus(200);
        $savedMsgs = $sessionsRes->json('0.messages') ?? [];
        $lastSaved = end($savedMsgs);
        $this->assertFalse((bool) ($lastSaved['store_search']['auto_navigate'] ?? false));
    }

    /** @test */
    public function smart_cheapest_spare_part_order_prepares_in_chat_with_zero_mutations_and_executes_only_on_manual_click()
    {
        $this->fakeRegionBlockedUpstream();
        [$v1, $p1, $shop1] = $this->seedVendorShop('Budget Fixer', 'budget-fixer', 4.5);
        [$v2, $p2, $shop2] = $this->seedVendorShop('Premium Apple Lab', 'premium-apple-lab', 4.9);

        $expensive = $this->seedSparePart($shop2, $p2, 'Original iPhone 16 Pro Back Camera', 'oem-cam-16p-prem', 7999, 5);
        $cheaper = $this->seedSparePart($shop1, $p1, 'iPhone 16 Pro Back Camera Module', 'budget-cam-16p', 4800, 6);

        $customer = User::factory()->create([
            'role' => 'customer',
            'phone' => '01712345678',
            'address' => 'House 12, Road 4, Dhanmondi',
            'area' => 'Dhanmondi',
            'city' => 'Dhaka',
        ]);

        // Chat turn prepares order — ZERO DB mutations allowed yet
        $prep = $this->actingAs($customer)->postJson('/ai-consultant/message', [
            'device_category' => 'Phone',
            'user_message' => 'Order the cheapest iPhone 16 Pro camera module qty 2',
            'history' => [],
        ]);
        $prep->assertStatus(200);
        $this->assertSame('prepare_spare_part_order', $prep->json('assistant_action.type'));
        $this->assertTrue((bool) $prep->json('assistant_action.requires_manual_click'));
        $this->assertSame((int) $cheaper->id, (int) $prep->json('assistant_action.listing.id'));
        $this->assertSame(2, (int) $prep->json('assistant_action.quantity'));
        $this->assertDatabaseCount('repair_requests', 0);
        $this->assertSame(6, (int) $cheaper->fresh()->stock_quantity);

        // Manual click executes real order & deducts stock
        $exec = $this->actingAs($customer)->postJson('/ai-consultant/actions/execute', [
            'action_type' => 'customer_place_spare_part_order',
            'session_id' => $prep->json('session_id'),
            'payload' => [
                'spare_part_id' => $cheaper->id,
                'quantity' => 2,
                'delivery_method' => 'IN_SHOP',
                'payment_method' => 'CASH',
                'contact_phone' => '01712345678',
            ],
        ]);
        $exec->assertStatus(200)->assertJson(['status' => 'success']);
        $orderId = (int) $exec->json('order_id');
        $this->assertGreaterThan(0, $orderId);
        $this->assertDatabaseHas('repair_requests', ['id' => $orderId, 'customer_id' => $customer->id]);
        $this->assertSame(4, (int) $cheaper->fresh()->stock_quantity);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $v1->id, 'type' => 'direct_order_new']);
    }

    /** @test */
    public function guest_cannot_finalize_orders_and_cross_customer_actions_return_403()
    {
        $this->fakeRegionBlockedUpstream();
        [$v, $p, $shop] = $this->seedVendorShop();
        $part = $this->seedSparePart($shop, $p, 'iPhone 16 Pro Back Camera', 'cam-16p', 5500, 3);

        // Guest gets auth_required card cleanly on chat & 401 on execute
        $guestChat = $this->postJson('/ai-consultant/message', [
            'device_category' => 'Phone',
            'user_message' => 'Order iPhone 16 Pro camera',
            'history' => [],
        ]);
        $guestChat->assertStatus(200);
        $this->assertSame('auth_required', $guestChat->json('assistant_action.type'));

        $this->postJson('/ai-consultant/actions/execute', [
            'action_type' => 'customer_place_spare_part_order',
            'payload' => ['spare_part_id' => $part->id, 'quantity' => 1],
        ])->assertStatus(401);

        // Owner places order, another customer tries to cancel -> 403
        $owner = User::factory()->create(['role' => 'customer']);
        $attacker = User::factory()->create(['role' => 'customer']);
        $req = RepairRequest::create([
            'customer_id' => $owner->id,
            'requested_shop_id' => $shop->id,
            'title' => 'Camera Repair',
            'description' => 'Blurry rear camera',
            'device_type' => 'Mobile Phone',
            'brand' => 'APPLE',
            'model_name' => 'IPHONE 16 PRO',
            'status' => RepairRequest::STATUS_PENDING,
        ]);

        $this->actingAs($attacker)->postJson('/ai-consultant/actions/execute', [
            'action_type' => 'customer_cancel_order',
            'payload' => ['repair_request_id' => $req->id],
        ])->assertStatus(403);
    }

    /** @test */
    public function customer_can_list_update_cancel_accept_cheapest_bid_and_approve_quotes_with_manual_confirmation()
    {
        $this->fakeRegionBlockedUpstream();
        [$v1, $p1, $shop1] = $this->seedVendorShop('Fix Lab One', 'fix-lab-one', 4.6);
        [$v2, $p2, $shop2] = $this->seedVendorShop('Fix Lab Two', 'fix-lab-two', 4.9);

        $customer = User::factory()->create(['role' => 'customer', 'phone' => '01711112222', 'address' => 'Old Address']);

        // 1. Prepare and execute Repair Request via chat + manual execute
        $prepReq = $this->actingAs($customer)->postJson('/ai-consultant/message', [
            'device_category' => 'Phone',
            'user_message' => 'Samsung Galaxy S21 FE green line on screen, post a repair request',
            'history' => [],
        ]);
        $prepReq->assertStatus(200);
        $this->assertSame('prepare_repair_request', $prepReq->json('assistant_action.type'));
        $this->assertDatabaseCount('repair_requests', 0);

        $execReq = $this->actingAs($customer)->postJson('/ai-consultant/actions/execute', [
            'action_type' => 'customer_create_repair_request',
            'payload' => array_merge($prepReq->json('assistant_action.draft'), [
                'service_mode' => 'walk_in',
                'contact_phone' => '01711112222',
            ]),
        ]);
        $execReq->assertStatus(200);
        $orderId = (int) $execReq->json('order_id');
        $req = RepairRequest::findOrFail($orderId);

        // Two competing bids arrive
        $lowBid = Bid::create([
            'repair_request_id' => $req->id,
            'shop_id' => $shop1->id,
            'parts_cost' => 2500,
            'labor_cost' => 700,
            'proposed_cost' => 3200,
            'estimated_days' => 2,
            'status' => 'ACTIVE',
        ]);
        Bid::create([
            'repair_request_id' => $req->id,
            'shop_id' => $shop2->id,
            'parts_cost' => 4000,
            'labor_cost' => 900,
            'proposed_cost' => 4900,
            'estimated_days' => 1,
            'status' => 'ACTIVE',
        ]);

        // 2. List orders
        $listRes = $this->actingAs($customer)->postJson('/ai-consultant/message', [
            'device_category' => 'Auto',
            'user_message' => 'Show my orders',
            'history' => [],
        ]);
        $listRes->assertStatus(200);
        $this->assertSame('orders_list', $listRes->json('assistant_action.type'));
        $this->assertSame($orderId, (int) $listRes->json('assistant_action.orders.0.id'));

        // 3. Update order address/note
        $updPrep = $this->actingAs($customer)->postJson('/ai-consultant/message', [
            'device_category' => 'Auto',
            'user_message' => "Update order #{$orderId} address to House 44, Banani Road 11",
            'history' => [],
        ]);
        $updPrep->assertStatus(200);
        $this->assertSame('confirm_update_order', $updPrep->json('assistant_action.type'));

        $this->actingAs($customer)->postJson('/ai-consultant/actions/execute', [
            'action_type' => 'customer_update_order',
            'payload' => [
                'repair_request_id' => $orderId,
                'pickup_address' => 'House 44, Banani Road 11',
                'notes' => 'Call before arriving',
            ],
        ])->assertStatus(200);
        $this->assertSame('House 44, Banani Road 11', $req->fresh()->pickup_address);

        // 4. Smartly pick cheapest bid + manually accept
        $bidPrep = $this->actingAs($customer)->postJson('/ai-consultant/message', [
            'device_category' => 'Auto',
            'user_message' => "Accept the cheapest bid on order #{$orderId}",
            'history' => [],
        ]);
        $bidPrep->assertStatus(200);
        $this->assertSame('confirm_accept_bid', $bidPrep->json('assistant_action.type'));
        $this->assertSame((int) $lowBid->id, (int) $bidPrep->json('assistant_action.selected_bid.id'));
        $this->assertSame('BIDDING', $req->fresh()->status);

        $this->actingAs($customer)->postJson('/ai-consultant/actions/execute', [
            'action_type' => 'customer_accept_bid',
            'payload' => ['repair_request_id' => $orderId, 'bid_id' => $lowBid->id],
        ])->assertStatus(200);
        $this->assertSame(RepairRequest::STATUS_ASSIGNED, $req->fresh()->status);

        // 5. Cancel order + verify status transitions cleanly
        $cancelPrep = $this->actingAs($customer)->postJson('/ai-consultant/message', [
            'device_category' => 'Auto',
            'user_message' => "Cancel order #{$orderId}",
            'history' => [],
        ]);
        $cancelPrep->assertStatus(200);
        $this->assertSame('confirm_cancel_order', $cancelPrep->json('assistant_action.type'));
        $this->assertSame(RepairRequest::STATUS_ASSIGNED, $req->fresh()->status);

        $this->actingAs($customer)->postJson('/ai-consultant/actions/execute', [
            'action_type' => 'customer_cancel_order',
            'payload' => ['repair_request_id' => $orderId, 'reason' => 'Changed plan'],
        ])->assertStatus(200);
        $this->assertSame(RepairRequest::STATUS_CANCELLED, $req->fresh()->status);
    }

    /** @test */
    public function two_way_vendor_messaging_creates_support_ticket_notifies_vendor_and_surfaces_replies_in_chat()
    {
        $this->fakeRegionBlockedUpstream();
        [$vendorUser, $profile, $shop] = $this->seedVendorShop('Mirpur Tech Clinic', 'mirpur-tech-clinic', 4.8);
        $this->seedSparePart($shop, $profile, 'iPhone 16 Pro Back Camera', 'mirpur-cam-16p', 6200, 3);

        $customer = User::factory()->create(['role' => 'customer']);

        $prepMsg = $this->actingAs($customer)->postJson('/ai-consultant/message', [
            'device_category' => 'Phone',
            'user_message' => 'Ask Mirpur Tech Clinic if they have original iPhone 16 Pro camera installation warranty',
            'history' => [],
        ]);
        $prepMsg->assertStatus(200);
        $this->assertSame('confirm_vendor_message', $prepMsg->json('assistant_action.type'));
        $this->assertSame((int) $shop->id, (int) $prepMsg->json('assistant_action.shop.id'));
        $this->assertDatabaseCount('support_tickets', 0);

        $execMsg = $this->actingAs($customer)->postJson('/ai-consultant/actions/execute', [
            'action_type' => 'customer_message_vendor',
            'payload' => [
                'shop_id' => $shop->id,
                'subject' => $prepMsg->json('assistant_action.subject'),
                'message' => $prepMsg->json('assistant_action.message'),
            ],
        ]);
        $execMsg->assertStatus(200);
        $ticketId = (int) $execMsg->json('ticket_id');
        $this->assertDatabaseHas('support_tickets', ['id' => $ticketId, 'shop_id' => $shop->id, 'user_id' => $customer->id]);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $vendorUser->id, 'type' => 'VENDOR_INQUIRY']);

        // Vendor replies via support ticket endpoint
        $this->actingAs($vendorUser)->post("/support/tickets/{$ticketId}/reply", [
            'message' => 'Yes, 90-day replacement warranty is included with fitting.',
        ])->assertRedirect();

        $this->assertDatabaseHas('support_messages', [
            'ticket_id' => $ticketId,
            'sender_type' => 'vendor',
            'message' => 'Yes, 90-day replacement warranty is included with fitting.',
        ]);

        // Customer checks vendor reply via Mistri AI
        $replyCheck = $this->actingAs($customer)->postJson('/ai-consultant/message', [
            'device_category' => 'Phone',
            'user_message' => 'Did the vendor reply?',
            'history' => [],
        ]);
        $replyCheck->assertStatus(200);
        $this->assertSame('vendor_replies', $replyCheck->json('assistant_action.type'));
        $this->assertTrue((bool) $replyCheck->json('assistant_action.tickets.0.vendor_replied'));
        $this->assertStringContainsString('90-day replacement warranty', (string) $replyCheck->json('assistant_action.tickets.0.latest_reply'));
    }

    /** @test */
    public function vendor_ai_quote_generator_parses_descriptive_prompts_without_mutating_db_until_manual_submit_and_customer_approval()
    {
        $this->fakeRegionBlockedUpstream();
        [$vendorUser, $profile, $shop] = $this->seedVendorShop('Banani MicroLab', 'banani-microlab', 4.9);
        $customer = User::factory()->create(['role' => 'customer']);

        $req = RepairRequest::create([
            'customer_id' => $customer->id,
            'requested_shop_id' => $shop->id,
            'title' => 'Galaxy S21 FE Green Line',
            'description' => 'Green line appeared on AMOLED screen',
            'device_type' => 'Mobile Phone',
            'brand' => 'SAMSUNG',
            'model_name' => 'GALAXY S21 FE',
            'status' => RepairRequest::STATUS_AT_SHOP,
        ]);
        $job = RepairJob::create([
            'repair_request_id' => $req->id,
            'shop_id' => $shop->id,
            'status' => 'AT_SHOP',
        ]);

        // 1. Vendor Dashboard AI Quote Generator endpoint (no DB writes)
        $genRes = $this->actingAs($vendorUser)->postJson('/vendor/ai-quote/generate', [
            'prompt' => 'Original AMOLED display 11500, waterproof adhesive seal 500 taka, labor 1200, 90 days warranty, 2 days',
            'quote_type' => 'final_quote',
            'repair_job_id' => $job->id,
            'repair_request_id' => $req->id,
        ]);
        $genRes->assertStatus(200)->assertJson(['status' => 'success']);
        $this->assertEquals(12000.0, (float) $genRes->json('quote.parts_cost'));
        $this->assertEquals(1200.0, (float) $genRes->json('quote.labor_cost'));
        $this->assertEquals(13200.0, (float) $genRes->json('quote.total_amount'));
        $this->assertSame(90, (int) $genRes->json('quote.warranty_days'));
        $this->assertSame(2, (int) $genRes->json('quote.estimated_days'));
        // Job remains AT_SHOP because vendor has NOT clicked Send Quote yet
        $this->assertSame(RepairRequest::STATUS_AT_SHOP, $req->fresh()->status);

        // 2. Vendor Chat Quote Draft also stays read-only until clicked
        $chatDraft = $this->actingAs($vendorUser)->postJson('/ai-consultant/message', [
            'device_category' => 'Auto',
            'user_message' => "Generate a quote for job #{$job->id}: Original AMOLED 11500, labor 1200, 90 days warranty",
            'history' => [],
        ]);
        $chatDraft->assertStatus(200);
        $this->assertSame('vendor_quote_draft', $chatDraft->json('assistant_action.type'));
        $this->assertSame(RepairRequest::STATUS_AT_SHOP, $req->fresh()->status);

        // 3. Vendor manually clicks Send Final Quote -> WAITING_APPROVAL + customer notified
        $submitRes = $this->actingAs($vendorUser)->postJson('/ai-consultant/actions/execute', [
            'action_type' => 'vendor_submit_final_quote',
            'payload' => $chatDraft->json('assistant_action.payload'),
        ]);
        $submitRes->assertStatus(200);
        $this->assertSame(RepairRequest::STATUS_WAITING_APPROVAL, $req->fresh()->status);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $customer->id, 'type' => 'FINAL_QUOTE_SENT']);

        // 4. Customer reviews quote in AI chat & manually approves -> REPAIRING
        $custPrep = $this->actingAs($customer)->postJson('/ai-consultant/message', [
            'device_category' => 'Auto',
            'user_message' => "Approve the final quote for order #{$req->id}",
            'history' => [],
        ]);
        $custPrep->assertStatus(200);
        $this->assertSame('confirm_quote_response', $custPrep->json('assistant_action.type'));
        $this->assertSame(RepairRequest::STATUS_WAITING_APPROVAL, $req->fresh()->status);

        $this->actingAs($customer)->postJson('/ai-consultant/actions/execute', [
            'action_type' => 'customer_respond_final_quote',
            'payload' => ['repair_request_id' => $req->id, 'decision' => 'approve'],
        ])->assertStatus(200);
        $this->assertSame(RepairRequest::STATUS_REPAIRING, $req->fresh()->status);
    }

    /** @test */
    public function vendor_ai_batch_queue_simultaneously_prepares_multiple_orders_without_auto_finalizing()
    {
        $this->fakeRegionBlockedUpstream();
        [$vendorUser, $profile, $shop] = $this->seedVendorShop('Uttara Repair Hub', 'uttara-repair-hub', 4.8);
        $customer = User::factory()->create(['role' => 'customer']);

        // Pending Item 1: Direct Order awaiting confirmation
        $directReq = RepairRequest::create([
            'customer_id' => $customer->id,
            'source' => 'DIRECT_SERVICE',
            'requested_shop_id' => $shop->id,
            'title' => 'iPhone 16 Pro Back Camera',
            'description' => 'Direct spare part order',
            'device_type' => 'Mobile Phone',
            'brand' => 'APPLE',
            'model_name' => 'IPHONE 16 PRO',
            'issue_category' => 'Direct Order',
            'status' => RepairRequest::STATUS_PENDING,
            'quoted_final_amount' => 7999,
        ]);

        // Pending Item 2: Direct Order needing Installation Quote
        $installReq = RepairRequest::create([
            'customer_id' => $customer->id,
            'source' => 'DIRECT_SERVICE',
            'requested_shop_id' => $shop->id,
            'title' => 'Samsung Display + Workshop Installation',
            'description' => 'Installation quote requested',
            'device_type' => 'Mobile Phone',
            'brand' => 'SAMSUNG',
            'model_name' => 'GALAXY S21 FE',
            'issue_category' => 'Direct Order',
            'status' => RepairRequest::STATUS_PENDING,
            'quoted_final_amount' => 5500,
        ]);
        RepairJob::create([
            'repair_request_id' => $installReq->id,
            'shop_id' => $shop->id,
            'status' => 'CREATED',
            'final_quote_items' => [[
                'source' => 'SPARE_PART',
                'title' => 'Samsung Display + Workshop Installation',
                'part_category' => 'Screen & Display',
                'quantity' => 2,
                'price' => 5500,
                'part_unit_price' => 5500,
                'include_installation' => true,
                'installation_mode' => 'QUOTE_REQUIRED',
                'installation_quote_status' => 'REQUESTED',
            ]],
        ]);

        // Pending Item 3: Assigned bench job needing Final Quote
        $benchReq = RepairRequest::create([
            'customer_id' => $customer->id,
            'source' => 'MARKETPLACE',
            'requested_shop_id' => $shop->id,
            'title' => 'ThinkPad Fan Replacement',
            'description' => 'Overheating issue',
            'device_type' => 'Laptop',
            'brand' => 'LENOVO',
            'model_name' => 'THINKPAD T14',
            'issue_category' => 'Overheating or fan',
            'status' => RepairRequest::STATUS_AT_SHOP,
        ]);
        $benchJob = RepairJob::create([
            'repair_request_id' => $benchReq->id,
            'shop_id' => $shop->id,
            'status' => 'AT_SHOP',
        ]);

        // Pending Item 4: Customer inquiry ticket needing reply
        $ticket = SupportTicket::create([
            'user_id' => $customer->id,
            'shop_id' => $shop->id,
            'subject' => 'Turnaround inquiry',
            'message' => 'How many hours for installation?',
            'status' => 'OPEN',
        ]);
        SupportMessage::create([
            'ticket_id' => $ticket->id,
            'author_id' => $customer->id,
            'sender_type' => 'user',
            'message' => 'How many hours for installation?',
        ]);

        // Vendor asks AI to process all pending items simultaneously
        $batchRes = $this->actingAs($vendorUser)->postJson('/ai-consultant/message', [
            'device_category' => 'Auto',
            'user_message' => 'Process all my pending orders and queue',
            'history' => [],
        ]);
        $batchRes->assertStatus(200);
        $this->assertSame('vendor_batch_queue', $batchRes->json('assistant_action.type'));
        $this->assertSame(4, (int) $batchRes->json('assistant_action.total_prepared'));

        // Strictly zero mutations happened automatically
        $this->assertSame(RepairRequest::STATUS_PENDING, $directReq->fresh()->status);
        $this->assertSame(RepairRequest::STATUS_PENDING, $installReq->fresh()->status);
        $this->assertSame(RepairRequest::STATUS_AT_SHOP, $benchReq->fresh()->status);
        $this->assertSame('OPEN', $ticket->fresh()->status);

        // Vendor manually confirms items one by one
        $items = collect($batchRes->json('assistant_action.items'));
        $installItem = $items->firstWhere('category', 'installation_quote');
        $benchItem = $items->firstWhere('category', 'final_quote');
        $ticketItem = $items->firstWhere('category', 'customer_inquiry');

        $this->assertNotNull($installItem);
        $this->assertNotNull($benchItem);
        $this->assertNotNull($ticketItem);

        $this->actingAs($vendorUser)->postJson('/ai-consultant/actions/execute', [
            'action_type' => $installItem['execute_action_type'],
            'payload' => $installItem['payload'],
        ])->assertStatus(200);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $customer->id, 'type' => 'INSTALLATION_QUOTE_UPDATED']);

        $this->actingAs($vendorUser)->postJson('/ai-consultant/actions/execute', [
            'action_type' => $benchItem['execute_action_type'],
            'payload' => $benchItem['payload'],
        ])->assertStatus(200);
        $this->assertSame(RepairRequest::STATUS_WAITING_APPROVAL, $benchReq->fresh()->status);

        $this->actingAs($vendorUser)->postJson('/ai-consultant/actions/execute', [
            'action_type' => $ticketItem['execute_action_type'],
            'payload' => ['ticket_id' => $ticket->id, 'message' => $ticketItem['draft_reply']],
        ])->assertStatus(200);
        $this->assertDatabaseHas('support_messages', ['ticket_id' => $ticket->id, 'sender_type' => 'vendor']);
    }
}
