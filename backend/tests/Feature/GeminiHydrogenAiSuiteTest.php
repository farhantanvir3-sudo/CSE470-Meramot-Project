<?php

namespace Tests\Feature;

use App\Models\AIChatMessage;
use App\Models\AIChatSession;
use App\Models\AiServiceSuggestion;
use App\Models\RepairRequest;
use App\Models\RepairShop;
use App\Models\ServicePackage;
use App\Models\ShopService;
use App\Models\SparePartListing;
use App\Models\User;
use App\Models\VendorProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * End-to-End Integration Suite for Unified Google Gemini 4 Helium AI Architecture:
 *   1. REST payload compliance (v1beta/models/gemini-4-helium:generateContent, x-goog-api-key,
 *      generationConfig.thinkingConfig.thinkingLevel=low, NEVER sending thinking_budget)
 *   2. 429 rate-limit failover from gemini-4-helium -> gemini-3.5-flash-lite
 *   3. Multi-Turn AI Chat & Session History CRUD (with direct Hydrogen HTTPS fallback)
 *   4. Live Device Model Match (deeperSearch, isAppliance, isRubbish, dynamic deviceType)
 *   5. Banglish / Bengali / English Auto Issue Classification (+ offline Banglish fallback)
 *   6. Cached DB-Backed AI Problem Summary (zero duplicate calls when cached)
 *   7. Vendor AI Service Suggestions Lifecycle (generate, dedupe, accept -> ShopService, reject, toggle)
 */
class GeminiHydrogenAiSuiteTest extends TestCase
{
    use RefreshDatabase;

    private function enableHydrogenKey(): void
    {
        Config::set('services.gemini.api_key', 'AIzaSyTestHydrogenKey1234567890');
        Config::set('services.gemini.model', 'gemini-4-helium');
        Config::set('services.gemini.fallback_model', 'gemini-3.5-flash-lite');
        Config::set('services.gemini.api_version', 'v1beta');
        Config::set('services.gemini.thinking_level', 'low');
        Config::set('services.gemini.enable_ai_chat', true);
    }

    /** @test */
    public function multi_turn_chat_falls_back_to_gemini_hydrogen_and_persists_session_history()
    {
        $this->enableHydrogenKey();

        Http::fake([
            'http://127.0.0.1:5000/*' => Http::response([], 503),
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-4-helium:generateContent' => Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                [
                                    'text' => "1. **Likely issue:** Display backlight or flex cable fault.\n2. **What you can try now:**\n- Connect an external monitor via HDMI.\n3. **When to seek repair:** Post a Repair Request on Meramot.",
                                ],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $user = User::factory()->create(['role' => 'customer']);

        // 1. Create persistent session
        $createRes = $this->actingAs($user)->postJson('/ai-consultant/sessions', [
            'title' => 'New Chat',
            'device_category' => 'Laptop',
        ]);
        $createRes->assertStatus(201);
        $sessionId = $createRes->json('id');

        // 2. Send multi-turn message (FastAPI fails -> falls back to direct Gemini 4 Helium HTTPS)
        $msgRes = $this->actingAs($user)->postJson('/api/ai-consultant/message', [
            'device_category' => 'Laptop',
            'user_message' => 'My MacBook powers on but the display stays completely black',
            'session_id' => $sessionId,
            'history' => [
                ['role' => 'assistant', 'text' => 'Hi, I am Meramot AI.'],
                ['role' => 'user', 'text' => 'My MacBook powers on but the display stays completely black'],
            ],
        ]);

        $msgRes->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'provider' => 'gemini-helium',
                'model_name' => 'gemini-4-helium',
                'session_id' => $sessionId,
            ]);

        // Verify strict Gemini 4 Helium request format (no thinking_budget!)
        Http::assertSent(function ($request) {
            if (!str_contains($request->url(), 'gemini-4-helium:generateContent')) {
                return false;
            }
            $body = $request->data();
            $hasHeader = $request->hasHeader('x-goog-api-key', 'AIzaSyTestHydrogenKey1234567890');
            $level = $body['generationConfig']['thinkingConfig']['thinkingLevel'] ?? null;
            $hasBudget = isset($body['generationConfig']['thinkingConfig']['thinking_budget'])
                || isset($body['generationConfig']['thinkingConfig']['thinkingBudget']);

            return $hasHeader && $level === 'low' && !$hasBudget;
        });

        // Session auto-titled from first user prompt and messages saved
        $session = AIChatSession::findOrFail($sessionId);
        $this->assertStringStartsWith('My MacBook powers on', $session->title);
        $this->assertEquals(2, AIChatMessage::where('ai_chat_session_id', $sessionId)->count());

        // 3. List and delete session
        $this->actingAs($user)->getJson('/ai-consultant/sessions')
            ->assertStatus(200)
            ->assertJsonFragment(['id' => $sessionId]);

        $this->actingAs($user)->deleteJson("/ai-consultant/sessions/{$sessionId}")
            ->assertStatus(200);
        $this->assertDatabaseMissing('ai_chat_sessions', ['id' => $sessionId]);
    }

    /** @test */
    public function gemini_hydrogen_429_rate_limit_fails_over_cleanly_to_flash_lite()
    {
        $this->enableHydrogenKey();

        Http::fake([
            'http://127.0.0.1:5000/*' => Http::response([], 503),
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-4-helium:generateContent' => Http::response([
                'error' => ['code' => 429, 'message' => 'Resource exhausted'],
            ], 429),
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent' => Http::response([
                'candidates' => [
                    ['content' => ['parts' => [['text' => '1. **Likely issue:** Thermal throttling.']]]],
                ],
            ], 200),
        ]);

        $res = $this->postJson('/api/ai-consultant/message', [
            'device_category' => 'Laptop',
            'user_message' => 'Fan runs loudly and laptop shuts down',
        ]);

        $res->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'model_name' => 'gemini-3.5-flash-lite',
            ]);
    }

    /** @test */
    public function suggest_model_endpoint_supports_specs_deeper_search_appliance_and_rubbish_guards()
    {
        $this->enableHydrogenKey();

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-4-helium:generateContent' => Http::sequence()
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [[
                            'text' => json_encode([
                                'isAppliance' => false,
                                'isRubbish' => false,
                                'suggestions' => [
                                    [
                                        'brand' => 'Apple',
                                        'model' => 'MacBook Pro 14 M3 Pro 18GB (2023)',
                                        'deviceType' => 'Laptop',
                                        'specs' => 'Laptop • 2023 • M3 Pro 18GB Mini-LED',
                                    ],
                                ],
                            ]),
                        ]]],
                    ]],
                ], 200)
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [[
                            'text' => json_encode([
                                'isAppliance' => true,
                                'isRubbish' => false,
                                'suggestions' => [],
                            ]),
                        ]]],
                    ]],
                ], 200)
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [[
                            'text' => json_encode([
                                'isAppliance' => false,
                                'isRubbish' => true,
                                'suggestions' => [],
                            ]),
                        ]]],
                    ]],
                ], 200),
        ]);

        $this->postJson('/api/ai/suggest-model', [
            'brand' => 'Aple',
            'model' => 'macbok pro m3',
            'deeperSearch' => false,
        ])->assertStatus(200)
            ->assertJson([
                'ok' => true,
                'isAppliance' => false,
                'isRubbish' => false,
            ])
            ->assertJsonFragment(['brand' => 'APPLE']);

        $this->postJson('/api/ai/suggest-model', [
            'brand' => 'LG',
            'model' => 'Refrigerator Inverter',
        ])->assertStatus(200)
            ->assertJson(['ok' => true, 'isAppliance' => true]);

        $this->postJson('/api/ai/suggest-model', [
            'brand' => 'asdfgh',
            'model' => 'zzzzxx',
        ])->assertStatus(200)
            ->assertJson(['ok' => true, 'isRubbish' => true]);
    }

    /** @test */
    public function classify_issue_supports_banglish_via_gemini_and_offline_fallback()
    {
        // Offline Banglish keyword fallback when GEMINI_API_KEY is not configured
        Config::set('services.gemini.api_key', '');
        $offline = $this->postJson('/api/ai/classify-issue', [
            'problem' => 'Amar phone er screen ta bhengeche ar touch kaj kore na',
        ]);
        $offline->assertStatus(200)
            ->assertJson([
                'ok' => true,
                'issueCategory' => 'Screen or display',
                'isNew' => false,
            ]);

        // Live Gemini Helium classification including dynamic category creation
        $this->enableHydrogenKey();
        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-4-helium:generateContent' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'issueCategory' => 'Hinge or body damage',
                            'isNew' => true,
                        ]),
                    ]]],
                ]],
            ], 200),
        ]);

        $live = $this->postJson('/api/ai/classify-issue', [
            'problem' => 'Laptop er left hinge ta bhenge geche kholte parchi na',
        ]);
        $live->assertStatus(200)
            ->assertJson([
                'ok' => true,
                'issueCategory' => 'Hinge or body damage',
                'isNew' => true,
            ]);
    }

    /** @test */
    public function summarize_issue_uses_gemini_hydrogen_and_caches_in_database()
    {
        $this->enableHydrogenKey();

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-4-helium:generateContent' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'summary' => "**Device:** Samsung Galaxy S23 (Mobile Phone)\n**Category:** Screen or display\n**Reported Problem:** Display glass is cracked and green vertical lines appear after impact.",
                            'suspected_faults' => ['Damaged AMOLED Panel', 'Loose Display Flex Ribbon'],
                            'suggested_parts' => ['OEM AMOLED Display Assembly'],
                            'risk_level' => 'MEDIUM',
                            'estimated_bench_time_hours' => 2.0,
                            'estimated_cost_min' => 4500,
                            'estimated_cost_max' => 9500,
                        ]),
                    ]]],
                ]],
            ], 200),
        ]);

        $customer = User::factory()->create(['role' => 'customer']);
        $req = RepairRequest::factory()->create([
            'customer_id' => $customer->id,
            'device_type' => 'Mobile Phone',
            'brand' => 'Samsung',
            'model_name' => 'Galaxy S23',
            'issue_category' => 'Screen or display',
            'title' => 'Screen problem',
            'problem' => 'Phone haat theke pore screen e green line ashche',
            'description' => 'Phone haat theke pore screen e green line ashche',
            'ai_summary' => null,
            'ai_triage_json' => null,
        ]);

        // First call generates & saves to DB
        $first = $this->actingAs($customer)->postJson('/ai/summarize-issue', [
            'request_id' => $req->id,
        ]);
        $first->assertStatus(200)
            ->assertJson([
                'ok' => true,
                'cached' => false,
                'provider' => 'gemini-helium',
            ]);

        $req->refresh();
        $this->assertStringContainsString('Samsung Galaxy S23', (string) $req->ai_summary);

        // Second call returns cached DB summary without triggering another Gemini request
        $second = $this->actingAs($customer)->postJson('/ai/summarize-issue', [
            'request_id' => $req->id,
        ]);
        $second->assertStatus(200)
            ->assertJson([
                'ok' => true,
                'cached' => true,
            ]);

        Http::assertSentCount(1);
    }

    /** @test */
    public function vendor_ai_service_suggestions_full_lifecycle_works()
    {
        $this->enableHydrogenKey();

        $vendorUser = User::factory()->create(['role' => 'vendor']);
        $vp = VendorProfile::create([
            'user_id' => $vendorUser->id,
            'shop_name' => 'Dhaka Micro Lab',
            'brand_name' => 'Dhaka Micro Lab',
            'business_license_no' => 'TRAD/DNCC/991122',
            'nid_number' => '1994112233445',
            'verification_status' => 'approved',
            'shop_address' => 'Road 11, Banani, Dhaka',
            'gps_address' => 'Banani, Dhaka',
            'city' => 'Dhaka',
            'area' => 'Banani',
            'shop_latitude' => 23.7937,
            'shop_longitude' => 90.4066,
            'categories' => ['Mobile Phone', 'Laptop'],
            'specialties' => ['Mobile Phone', 'Laptop'],
        ]);
        $shop = RepairShop::factory()->create([
            'vendor_profile_id' => $vp->id,
            'name' => 'Dhaka Micro Lab',
            'slug' => 'dhaka-micro-lab',
            'specialties' => ['Mobile Phone', 'Laptop'],
            'ai_suggestions_enabled' => true,
        ]);

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-4-helium:generateContent' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'suggestions' => [
                                [
                                    'suggestedName' => 'MacBook Logic Board Ultrasonic Cleaning',
                                    'deviceType' => 'Laptop',
                                    'issueCategory' => 'Water damage',
                                    'suggestedDesc' => 'Full motherboard ultrasonic bath and corrosion removal.',
                                    'suggestedPrice' => 3200,
                                ],
                                [
                                    'suggestedName' => 'iPhone OLED TrueTone Transfer',
                                    'deviceType' => 'Mobile Phone',
                                    'issueCategory' => 'Screen or display',
                                    'suggestedDesc' => 'OEM screen swap with TrueTone IC programming.',
                                    'suggestedPrice' => 4500,
                                ],
                            ],
                        ]),
                    ]]],
                ]],
            ], 200),
        ]);

        // 1. Generate suggestions
        $gen = $this->actingAs($vendorUser)->postJson('/vendor/ai-suggestions/generate', [
            'shop_id' => $shop->id,
        ]);
        $gen->assertStatus(200)->assertJson(['ok' => true]);
        $this->assertEquals(2, AiServiceSuggestion::where('repair_shop_id', $shop->id)->where('status', 'PENDING')->count());

        // 2. Calling generate again deduplicates existing pending suggestions
        $this->actingAs($vendorUser)->postJson('/vendor/ai-suggestions/generate', ['shop_id' => $shop->id])
            ->assertStatus(200);
        $this->assertEquals(2, AiServiceSuggestion::where('repair_shop_id', $shop->id)->count());

        $suggestions = AiServiceSuggestion::where('repair_shop_id', $shop->id)->orderBy('id')->get();
        $firstSug = $suggestions[0];
        $secondSug = $suggestions[1];

        // 3. Accept first suggestion with custom price -> creates ShopService
        $this->actingAs($vendorUser)->postJson("/vendor/ai-suggestions/{$firstSug->id}/accept", [
            'shop_id' => $shop->id,
            'price' => 3500,
        ])->assertStatus(200)->assertJson(['ok' => true]);

        $this->assertEquals('ACCEPTED', $firstSug->fresh()->status);
        $this->assertTrue(ShopService::where('shop_id', $shop->id)->where('name', 'MacBook Logic Board Ultrasonic Cleaning')->where('base_price', 3500)->exists());

        // 4. Reject second suggestion
        $this->actingAs($vendorUser)->postJson("/vendor/ai-suggestions/{$secondSug->id}/reject", [
            'shop_id' => $shop->id,
        ])->assertStatus(200)->assertJson(['ok' => true]);
        $this->assertEquals('REJECTED', $secondSug->fresh()->status);

        // 5. Disable AI suggestions blocks further generation
        $this->actingAs($vendorUser)->patchJson('/vendor/ai-suggestions/preferences', [
            'shop_id' => $shop->id,
            'ai_suggestions_enabled' => false,
        ])->assertStatus(200)->assertJson(['ai_suggestions_enabled' => false]);

        $this->actingAs($vendorUser)->postJson('/vendor/ai-suggestions/generate', ['shop_id' => $shop->id])
            ->assertStatus(422);
    }

    /** @test */
    public function all_ai_endpoints_return_clear_quota_exceeded_signal_when_both_models_hit_429()
    {
        Cache::flush();
        $this->enableHydrogenKey();

        $quotaBody = [
            'error' => [
                'code' => 429,
                'message' => 'Resource has been exhausted (e.g. check quota).',
                'status' => 'RESOURCE_EXHAUSTED',
            ],
        ];

        Http::fake([
            'http://127.0.0.1:5000/*' => Http::response(['detail' => 'offline'], 503),
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-4-helium:generateContent' => Http::response($quotaBody, 429),
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent' => Http::response($quotaBody, 429),
        ]);

        // 1. AI Consultant chat returns HTTP 429 + clear quota payload
        $chatRes = $this->postJson('/api/ai-consultant/message', [
            'device_category' => 'Laptop',
            'user_message' => 'My laptop screen flickers when plugged in.',
        ]);
        $chatRes->assertStatus(429)
            ->assertJson([
                'status' => 'error',
                'error_code' => 'AI_QUOTA_EXCEEDED',
                'quota_exceeded' => true,
            ]);
        $this->assertStringContainsString('HTTP 429', (string) $chatRes->json('quota_message'));

        // 2. Live Device Model Match propagates quota_exceeded
        $suggestRes = $this->postJson('/api/ai/suggest-model', [
            'brand' => 'Aple',
            'model' => 'Macbok Pro',
        ]);
        $suggestRes->assertStatus(200)
            ->assertJson([
                'quota_exceeded' => true,
            ]);
        $this->assertNotEmpty($suggestRes->json('quota_message'));

        // 3. Issue Classifier keeps local Banglish fallback AND signals quota_exceeded for modal alert
        $classifyRes = $this->postJson('/api/ai/classify-issue', [
            'problem' => 'Phone haat theke pore screen fete geche',
        ]);
        $classifyRes->assertStatus(200)
            ->assertJson([
                'ok' => true,
                'issueCategory' => 'Screen or display',
                'quota_exceeded' => true,
            ]);
        $this->assertNotEmpty($classifyRes->json('quota_message'));

        // 4. AI Problem Summary keeps local triage fallback, signals quota_exceeded, and skips DB caching
        $customer = User::factory()->create(['role' => 'customer']);
        $req = RepairRequest::factory()->create([
            'customer_id' => $customer->id,
            'device_type' => 'Laptop',
            'brand' => 'Lenovo',
            'model_name' => 'ThinkPad T14',
            'issue_category' => 'Battery or charging',
            'title' => 'Charging port loose',
            'problem' => 'USB-C charging port is loose and disconnects',
            'description' => 'USB-C charging port is loose and disconnects',
            'ai_summary' => null,
            'ai_triage_json' => null,
        ]);

        $summaryRes = $this->actingAs($customer)->postJson('/ai/summarize-issue', [
            'request_id' => $req->id,
        ]);
        $summaryRes->assertStatus(200)
            ->assertJson([
                'ok' => true,
                'quota_exceeded' => true,
            ]);
        $this->assertNotEmpty($summaryRes->json('summary'));
        $this->assertNotEmpty($summaryRes->json('quota_message'));
        $this->assertNull($req->fresh()->ai_summary);

        // 5. Vendor AI Service Suggestions flashes ai_quota_exceeded on form POST & modal renders open
        $vendorUser = User::factory()->create(['role' => 'vendor']);
        $vp = VendorProfile::create([
            'user_id' => $vendorUser->id,
            'shop_name' => 'Banani Tech Clinic',
            'brand_name' => 'Banani Tech Clinic',
            'business_license_no' => 'TRAD/DNCC/551100',
            'nid_number' => '1995112233446',
            'verification_status' => 'approved',
            'shop_address' => 'Road 12, Banani, Dhaka',
            'gps_address' => 'Banani, Dhaka',
            'city' => 'Dhaka',
            'area' => 'Banani',
            'shop_latitude' => 23.7937,
            'shop_longitude' => 90.4066,
            'categories' => ['Laptop'],
            'specialties' => ['Laptop'],
        ]);
        $shop = RepairShop::factory()->create([
            'vendor_profile_id' => $vp->id,
            'name' => 'Banani Tech Clinic',
            'slug' => 'banani-tech-clinic',
            'specialties' => ['Laptop'],
            'ai_suggestions_enabled' => true,
        ]);

        $vendorPost = $this->actingAs($vendorUser)->post('/vendor/ai-suggestions/generate', [
            'shop_id' => $shop->id,
        ]);
        $vendorPost->assertRedirect();
        $vendorPost->assertSessionHas('ai_quota_exceeded');

        $home = $this->withSession([
            'ai_quota_exceeded' => 'Daily AI quota limit reached (HTTP 429) on Google Gemini Free Tier.',
        ])->get('/');
        $home->assertStatus(200);
        $home->assertSee('meramot-ai-quota-modal', false);
        $home->assertSee('Daily AI Quota Reached', false);
        $home->assertSee('window.__MISTRI_AI_QUOTA_OPEN__ = true;', false);
    }

    /** @test */
    public function suggest_model_uses_zero_token_guards_and_server_cache_to_save_tokens()
    {
        $this->enableHydrogenKey();
        \Illuminate\Support\Facades\Cache::flush();

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-4-helium:generateContent' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => json_encode([
                            'isAppliance' => false,
                            'isRubbish' => false,
                            'suggestions' => [[
                                'brand' => 'Apple',
                                'model' => 'MacBook Pro 14 M3 Pro 18GB (2023)',
                                'deviceType' => 'Laptop',
                                'specs' => 'Laptop • 2023 • M3 Pro 18GB',
                            ]],
                        ]),
                    ]]],
                ]],
            ], 200),
        ]);

        // 1. Appliance & gibberish consume ZERO Gemini tokens (Http::assertNothingSent)
        $this->postJson('/api/ai/suggest-model', [
            'brand' => 'LG',
            'model' => 'Refrigerator Inverter',
        ])->assertStatus(200)->assertJson(['ok' => true, 'isAppliance' => true, 'provider' => 'zero-token-guard']);

        $this->postJson('/api/ai/suggest-model', [
            'brand' => 'asdfgh',
            'model' => 'rubbish',
        ])->assertStatus(200)->assertJson(['ok' => true, 'isRubbish' => true, 'provider' => 'zero-token-guard']);

        Http::assertNothingSent();

        // 2. Repeating the same shorthand lookup hits Gemini ONCE and returns cached=true on second call
        $first = $this->postJson('/api/ai/suggest-model', [
            'brand' => 'Aple',
            'model' => 'mbp m3',
        ])->assertStatus(200)->assertJson(['ok' => true, 'provider' => 'gemini-helium']);
        $first->assertJsonMissing(['cached' => true]);

        $second = $this->postJson('/api/ai/suggest-model', [
            'brand' => 'aple',
            'model' => '  mbp   m3 ',
        ])->assertStatus(200)->assertJson(['ok' => true, 'cached' => true]);

        Http::assertSentCount(1);
        Http::assertSent(function ($request) {
            $body = $request->data();
            $cfg = $body['generationConfig'] ?? [];
            return ($cfg['maxOutputTokens'] ?? null) === 650
                && ($cfg['thinkingConfig']['thinkingLevel'] ?? null) === 'low'
                && !isset($cfg['thinkingConfig']['thinkingBudget'])
                && !isset($cfg['thinking_budget']);
        });
    }

    /** @test */
    public function mistri_ai_chat_recommends_real_db_shops_by_distance_and_returns_prefilled_draft()
    {
        $this->enableHydrogenKey();
        \Illuminate\Support\Facades\Cache::flush();

        // Seed 3 active storefronts: (A) nearby Laptop specialist, (B) distant Laptop shop, (C) nearby pure parts store
        $nearbyShop = RepairShop::factory()->create([
            'name' => 'Banani Mac Clinic',
            'slug' => 'banani-mac-clinic',
            'city' => 'Dhaka',
            'area' => 'Banani',
            'latitude' => 23.7945,
            'longitude' => 90.4072,
            'rating' => 4.9,
            'review_count' => 35,
            'is_active' => true,
            'is_public' => true,
            'categories' => ['COURIER_PICKUP', 'IN_SHOP_REPAIR', 'DEVICE_REPAIR'],
            'specialties' => ['Laptop', 'Apple MacBook', 'Screen Replacement'],
        ]);
        ShopService::create([
            'shop_id' => $nearbyShop->id,
            'slug' => 'macbook-display-flex',
            'name' => 'MacBook Retina Display & Flex Repair',
            'device_type' => 'Laptop',
            'issue_category' => 'Screen or display',
            'base_price' => 4500,
            'is_active' => true,
        ]);

        $distantShop = RepairShop::factory()->create([
            'name' => 'Agrabad Laptop Care',
            'slug' => 'agrabad-laptop-care',
            'city' => 'Chattogram',
            'area' => 'Agrabad',
            'latitude' => 22.3260,
            'longitude' => 91.8120,
            'rating' => 4.7,
            'is_active' => true,
            'is_public' => true,
            'categories' => ['COURIER_PICKUP', 'IN_SHOP_REPAIR', 'DEVICE_REPAIR'],
            'specialties' => ['Laptop', 'Screen Replacement'],
        ]);

        $wholesaler = RepairShop::factory()->create([
            'name' => 'Banani Parts Warehouse',
            'slug' => 'banani-parts-warehouse',
            'city' => 'Dhaka',
            'area' => 'Banani',
            'latitude' => 23.7938,
            'longitude' => 90.4067,
            'rating' => 4.8,
            'is_active' => true,
            'is_public' => true,
            'categories' => ['SPARE_PARTS'],
            'supports_pickup' => false,
            'supports_onsite_repair' => false,
            'specialties' => ['Spare Parts'],
        ]);

        Http::fake([
            'http://127.0.0.1:5000/*' => Http::response([], 503),
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-4-helium:generateContent' => Http::sequence()
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [[
                            'text' => "1. **Likely issue:** Display flex cable wear on your MacBook Pro.\n2. **What you can try now:**\n- Avoid opening the lid repeatedly.\n3. **Recommended next step:** Banani Mac Clinic is ~0.1 km away.\n<MISTRI_DRAFT>{\"ready\":true,\"device_type\":\"Laptop\",\"brand\":\"Apple\",\"model_name\":\"MacBook Pro 14 M3 (2023)\",\"year\":\"2023\",\"specs\":\"Laptop • 2023 • M3\",\"issue_category\":\"Screen or display\",\"issue_title\":\"MacBook Pro screen flickers when tilting lid\",\"issue_description\":\"Screen flickers and goes black when adjusting the display hinge angle.\"}</MISTRI_DRAFT>",
                        ]]],
                    ]],
                ], 200)
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [[
                            'text' => json_encode([
                                'isAppliance' => false,
                                'isRubbish' => false,
                                'suggestions' => [[
                                    'brand' => 'Samsung',
                                    'model' => 'Galaxy S24 Ultra 12GB 256GB (2024)',
                                    'deviceType' => 'Mobile Phone',
                                    'specs' => 'Mobile Phone • 2024 • 6.8" AMOLED',
                                ]],
                            ]),
                        ]]],
                    ]],
                ], 200),
        ]);

        // 1. Mistri AI chat recommends nearest matching workshop & strips draft JSON from visible reply without saving DB record
        $chatRes = $this->postJson('/api/ai-consultant/message', [
            'device_category' => 'Laptop',
            'user_message' => 'My Apple MacBook Pro 14 screen flickers when I tilt the lid.',
            'latitude' => 23.7940,
            'longitude' => 90.4070,
        ]);

        $chatRes->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'repair_draft' => [
                    'ready' => true,
                    'device_type' => 'Laptop',
                    'brand' => 'APPLE',
                    'model_name' => 'MACBOOK PRO 14 M3 (2023)',
                    'issue_category' => 'Screen or display',
                ],
            ]);

        $this->assertStringNotContainsString('<MISTRI_DRAFT>', (string) $chatRes->json('reply'));
        $this->assertEquals(0, RepairRequest::count());

        $shops = $chatRes->json('recommended_shops');
        $this->assertNotEmpty($shops);
        $this->assertSame($nearbyShop->id, $shops[0]['id']);
        $this->assertNotContains($wholesaler->id, array_column($shops, 'id'));
        $this->assertLessThan(1.0, (float) $shops[0]['distance_km']);
        $this->assertNotSame($distantShop->id, $shops[0]['id']);

        // 2. Following the draft link pre-fills /requests/create cleanly for user review with Mistri AI branding
        $customer = User::factory()->create(['role' => 'customer']);
        $draft = $chatRes->json('repair_draft');
        $query = http_build_query([
            'from' => 'mistri_ai',
            'shop_id' => $nearbyShop->id,
            'device_type' => $draft['device_type'],
            'brand' => $draft['brand'],
            'model_name' => $draft['model_name'],
            'year' => $draft['year'],
            'specs' => $draft['specs'],
            'issue_category' => $draft['issue_category'],
            'issue' => $draft['issue_title'],
            'issue_description' => $draft['issue_description'],
        ]);

        $page = $this->actingAs($customer)->get('/requests/create?' . $query);
        $page->assertStatus(200);
        $page->assertSee('Draft prepared by', false);
        $page->assertSee('Mistri AI', false);
        $page->assertSee('Banani Mac Clinic', false);
        $page->assertSee('MACBOOK PRO 14 M3 (2023)', false);
        $page->assertDontSee('Gemini Hydrogen', false);
        $page->assertDontSee('Match with AI', false);

        // 3. Partial tech prefix "samsu" returns Google-style suggestions and never triggers rubbish guard
        $this->postJson('/api/ai/suggest-model', [
            'brand' => '',
            'model' => 'samsu',
            'deviceType' => 'Mobile Phone',
        ])->assertStatus(200)
            ->assertJson([
                'ok' => true,
                'isRubbish' => false,
            ])
            ->assertJsonFragment(['brand' => 'SAMSUNG']);
    }

    /** @test */
    public function mistri_ai_status_turns_offline_with_exact_countdown_and_auto_restores_when_reset_passes()
    {
        Cache::flush();
        $this->enableHydrogenKey();

        // 1. Starts online
        $this->getJson('/api/ai/status')
            ->assertStatus(200)
            ->assertJson([
                'online' => true,
            ]);

        // 2. Per-minute RetryInfo 429 switches Mistri AI offline with exact countdown & playful break reply
        $retryBody = [
            'error' => [
                'code' => 429,
                'message' => 'Rate limit exceeded. Please retry in 45s.',
                'status' => 'RESOURCE_EXHAUSTED',
                'details' => [
                    [
                        '@type' => 'type.googleapis.com/google.rpc.RetryInfo',
                        'retryDelay' => '45s',
                    ],
                ],
            ],
        ];

        Http::fake([
            'http://127.0.0.1:5000/*' => Http::response(['detail' => 'offline'], 503),
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-4-helium:generateContent' => Http::response($retryBody, 429),
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent' => Http::response($retryBody, 429),
        ]);

        $chatRes = $this->postJson('/api/ai-consultant/message', [
            'device_category' => 'Phone',
            'user_message' => 'My phone battery drains super fast.',
        ]);
        $chatRes->assertStatus(429)
            ->assertJson([
                'status' => 'error',
                'error_code' => 'AI_QUOTA_EXCEEDED',
                'quota_exceeded' => true,
            ]);

        $this->assertNotEmpty($chatRes->json('reset_at'));
        $retrySeconds = (int) $chatRes->json('retry_after_seconds');
        $this->assertGreaterThanOrEqual(40, $retrySeconds);
        $this->assertLessThanOrEqual(46, $retrySeconds);
        $this->assertNotEmpty($chatRes->json('eta_text'));
        $this->assertStringContainsString('HTTP 429', (string) $chatRes->json('quota_message'));
        $this->assertStringContainsString('Mistri AI', (string) $chatRes->json('reply'));

        $offlineStatus = $this->getJson('/api/ai/status')
            ->assertStatus(200)
            ->assertJson([
                'online' => false,
                'reason' => 'rate_limit',
            ]);
        $this->assertGreaterThan(0, (int) $offlineStatus->json('retry_after_seconds'));

        // 3. Traveling past the reset timestamp automatically restores Mistri AI online
        $this->travel(46)->seconds();

        $this->getJson('/api/ai/status')
            ->assertStatus(200)
            ->assertJson([
                'online' => true,
            ]);
    }

    /** @test */
    public function mistri_ai_daily_quota_computes_pacific_midnight_reset()
    {
        Cache::flush();
        $this->enableHydrogenKey();

        $dailyBody = [
            'error' => [
                'code' => 429,
                'message' => 'Quota exceeded for quota metric GenerateRequestsPerDayPerProjectPerModel.',
                'status' => 'RESOURCE_EXHAUSTED',
                'details' => [
                    [
                        '@type' => 'type.googleapis.com/google.rpc.QuotaFailure',
                        'violations' => [
                            [
                                'quotaId' => 'GenerateRequestsPerDayPerProjectPerModel-FreeTier',
                            ],
                        ],
                    ],
                ],
            ],
        ];

        Http::fake([
            'http://127.0.0.1:5000/*' => Http::response(['detail' => 'offline'], 503),
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-4-helium:generateContent' => Http::response($dailyBody, 429),
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent' => Http::response($dailyBody, 429),
        ]);

        $this->postJson('/api/ai-consultant/message', [
            'device_category' => 'Laptop',
            'user_message' => 'My laptop does not boot.',
        ])->assertStatus(429);

        $expectedMidnightUtc = Carbon::now('America/Los_Angeles')->addDay()->startOfDay()->utc()->toIso8601String();

        $this->getJson('/api/ai/status')
            ->assertStatus(200)
            ->assertJson([
                'online' => false,
                'reason' => 'daily_quota',
                'reset_at' => $expectedMidnightUtc,
            ]);
    }

    /** @test */
    public function auto_detects_device_category_from_chat_and_updates_session_and_draft(): void
    {
        $this->enableHydrogenKey();

        Http::fake([
            'http://127.0.0.1:5000/*' => Http::response([], 503),
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-4-helium:generateContent' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => "1. **Likely issue:** Cracked smartphone display assembly.\n2. **What you can try now:**\n- Avoid pressing on damaged glass.\n3. **Recommended next step:** Post a Repair Request on Meramot.\n<MISTRI_DRAFT>{\"ready\":true,\"device_type\":\"Mobile Phone\",\"brand\":\"\",\"model_name\":\"\",\"year\":\"\",\"specs\":\"\",\"issue_category\":\"Screen or display\",\"issue_title\":\"Cracked display\",\"issue_description\":\"Phone screen is broken.\"}</MISTRI_DRAFT>",
                    ]]],
                ]],
            ], 200),
        ]);

        $user = User::factory()->create(['role' => 'customer']);
        $createRes = $this->actingAs($user)->postJson('/ai-consultant/sessions', [
            'title' => 'New Chat',
        ])->assertStatus(201);
        $sessionId = (int) $createRes->json('id');

        $msgRes = $this->actingAs($user)->postJson('/api/ai-consultant/message', [
            'device_category' => 'Auto',
            'user_message' => 'Amr phone venge gese',
            'session_id' => $sessionId,
            'history' => [
                ['role' => 'assistant', 'text' => 'Describe your device and the issue you\'re facing'],
                ['role' => 'user', 'text' => 'Amr phone venge gese'],
            ],
        ])->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'detected_device_category' => 'Phone',
                'session_id' => $sessionId,
            ]);

        $this->assertSame('Mobile Phone', $msgRes->json('repair_draft.device_type'));
        $this->assertSame('Phone', AIChatSession::findOrFail($sessionId)->device_category);
    }

    /** @test */
    public function deprecated_fallback_model_is_remapped_to_live_model_on_hydrogen_503(): void
    {
        $this->enableHydrogenKey();
        Config::set('services.gemini.fallback_model', 'gemini-2.5-flash-lite');

        Http::fake([
            'http://127.0.0.1:5000/*' => Http::response([], 503),
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-4-helium:generateContent' => Http::response([
                'error' => ['code' => 503, 'message' => 'This model is currently experiencing high demand.'],
            ], 503),
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => '1. **Likely issue:** Cracked phone display.']]],
                ]],
            ], 200),
        ]);

        $res = $this->postJson('/api/ai-consultant/message', [
            'device_category' => 'Auto',
            'user_message' => 'Amr phone venge gese',
        ]);

        $res->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'model_name' => 'gemini-3.5-flash-lite',
                'detected_device_category' => 'Phone',
            ]);
    }

    /** @test */
    public function mistri_ai_chat_view_renders_auto_detect_default_and_polished_greeting(): void
    {
        $html = $this->get('/ai-consultant/chat')->assertOk()->getContent();

        $this->assertStringContainsString('<option value="Auto">Auto-detect</option>', $html);
        $this->assertStringContainsString('Describe your device and issue, or attach photos of the damage', $html);
        $this->assertStringContainsString('handleImageSelect', $html);
        $this->assertStringContainsString('handlePaste', $html);
        $this->assertStringContainsString('handleDrop', $html);
        $this->assertStringContainsString('Repairability Notice', $html);
        $this->assertStringNotContainsString("Hi, I’m Mistri AI. Tell me your device model and what’s wrong with it", $html);
    }

    private function fakePngUpload(string $name = 'device.png'): UploadedFile
    {
        $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
        return UploadedFile::fake()->createWithContent($name, (string) $pngBytes);
    }

    /** @test */
    public function ai_chat_accepts_device_image_upload_sends_inline_data_to_gemini_and_persists_attachments(): void
    {
        $this->enableHydrogenKey();

        Http::fake([
            'http://127.0.0.1:5000/*' => Http::response([], 503),
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-4-helium:generateContent' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => "1. **Likely issue:** Shattered OLED display with visible frame warp.\n2. **What you can try now:**\n- Do not bend the frame back; if the motherboard beneath is hairline-cracked, repair may be uneconomical.\n3. **Recommended next step:** Get a bench inspection or data recovery quote.\n<MISTRI_DRAFT>{\"ready\":true,\"device_type\":\"Mobile Phone\",\"brand\":\"Samsung\",\"model_name\":\"Galaxy S22\",\"year\":\"\",\"specs\":\"\",\"issue_category\":\"Screen or display\",\"issue_title\":\"Shattered OLED & bent frame\",\"issue_description\":\"Deep impact shatter with warped chassis.\",\"repairability_status\":\"possibly_unfixable\",\"repairability_note\":\"A bent logic board or damaged SoC under the shattered OLED may make repair uneconomical.\",\"safety_warning\":false}</MISTRI_DRAFT>",
                    ]]],
                ]],
            ], 200),
        ]);

        $user = User::factory()->create(['role' => 'customer']);
        $photo = $this->fakePngUpload('cracked-phone.png');

        $res = $this->actingAs($user)->post('/api/ai-consultant/message', [
            'device_category' => 'Auto',
            'user_message' => 'Dropped my Galaxy S22 and frame looks bent',
            'images' => [$photo],
        ], ['Accept' => 'application/json']);

        $res->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'detected_device_category' => 'Phone',
                'repairability' => [
                    'status' => 'possibly_unfixable',
                    'label' => 'May Be Beyond Repair',
                    'safety_warning' => false,
                ],
            ]);

        $attachments = $res->json('user_attachments');
        $this->assertIsArray($attachments);
        $this->assertCount(1, $attachments);
        $this->assertStringStartsWith('data:image/', (string) $attachments[0]);

        Http::assertSent(function ($request) {
            if (!str_contains($request->url(), 'gemini-4-helium:generateContent')) {
                return false;
            }
            $data = $request->data();
            $parts = $data['contents'][0]['parts'] ?? [];
            foreach ($parts as $part) {
                if (isset($part['inlineData']['mimeType'], $part['inlineData']['data']) && $part['inlineData']['data'] !== '') {
                    return true;
                }
            }
            return false;
        });

        // Verify attachments and repairability persist into GET /ai-consultant/sessions
        $sessionsRes = $this->actingAs($user)->getJson('/ai-consultant/sessions')->assertOk();
        $messages = $sessionsRes->json('0.messages') ?? [];
        $this->assertCount(2, $messages);
        $this->assertCount(1, $messages[0]['attachments'] ?? []);
        $this->assertSame('possibly_unfixable', $messages[1]['repairability']['status'] ?? null);
    }

    /** @test */
    public function ai_chat_allows_image_only_message_without_text_and_rejects_more_than_three_images(): void
    {
        $this->enableHydrogenKey();

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-4-helium:generateContent' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => "1. **Likely issue:** Cracked laptop hinge.\n2. **What you can try now:**\n- Avoid forcing the lid shut.\n3. **Recommended next step:** Request hinge chassis repair.\n<MISTRI_DRAFT>{\"ready\":true,\"device_type\":\"Laptop\",\"brand\":\"HP\",\"model_name\":\"Pavilion\",\"year\":\"\",\"specs\":\"\",\"issue_category\":\"Other\",\"issue_title\":\"Broken hinge\",\"issue_description\":\"Visible cracked laptop hinge.\",\"repairability_status\":\"repairable\",\"repairability_note\":\"\",\"safety_warning\":false}</MISTRI_DRAFT>",
                    ]]],
                ]],
            ], 200),
        ]);

        $photo = $this->fakePngUpload('hinge.png');
        $res = $this->post('/api/ai-consultant/message', [
            'device_category' => 'Auto',
            'user_message' => '',
            'images' => [$photo],
        ], ['Accept' => 'application/json']);

        $res->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'detected_device_category' => 'Laptop',
            ]);
        $this->assertCount(1, $res->json('user_attachments') ?? []);

        // Exceeding 3 images fails validation cleanly
        $tooMany = $this->post('/api/ai-consultant/message', [
            'device_category' => 'Auto',
            'user_message' => 'Too many photos',
            'images' => [
                $this->fakePngUpload('p1.png'),
                $this->fakePngUpload('p2.png'),
                $this->fakePngUpload('p3.png'),
                $this->fakePngUpload('p4.png'),
            ],
        ], ['Accept' => 'application/json']);
        $tooMany->assertStatus(422)->assertJsonValidationErrors(['images']);

        // Non-image upload fails validation
        $badFile = UploadedFile::fake()->create('notes.txt', 10, 'text/plain');
        $this->post('/api/ai-consultant/message', [
            'device_category' => 'Auto',
            'user_message' => 'Bad attachment',
            'images' => [$badFile],
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors(['images.0']);
    }

    /** @test */
    public function ai_chat_flags_beyond_repair_and_safety_warning_for_severe_damage(): void
    {
        $this->enableHydrogenKey();

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-4-helium:generateContent' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => "1. **Likely issue:** Catastrophic snapped motherboard and swollen punctured lithium battery.\n2. **What you can try now:**\n- Do NOT power on or plug in a charger due to fire risk. This device is likely beyond economical repair if the mainboard layers and SoC are severed.\n3. **Recommended next step:** Bring to a workshop only to check whether storage/data recovery is possible.",
                    ]]],
                ]],
            ], 200),
        ]);

        $res = $this->post('/api/ai-consultant/message', [
            'device_category' => 'Phone',
            'user_message' => 'Phone motherboard snapped in half and swollen battery is smoking',
            'images' => [$this->fakePngUpload('burnt-board.png')],
        ], ['Accept' => 'application/json']);

        $res->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'repairability' => [
                    'status' => 'beyond_repair',
                    'label' => 'Likely Beyond Repair',
                    'safety_warning' => true,
                ],
            ]);
    }

    /** @test */
    public function ai_chat_waits_for_clarification_on_incomplete_first_message_and_catches_banglish_split_in_half(): void
    {
        $this->enableHydrogenKey();

        // Seed a real nearby phone shop to confirm it is NOT prematurely recommended during intake Phase 1
        RepairShop::factory()->create([
            'name' => 'Dhanmondi Phone Fix',
            'slug' => 'dhanmondi-phone-fix',
            'city' => 'Dhaka',
            'area' => 'Dhanmondi',
            'is_active' => true,
            'is_public' => true,
            'categories' => ['COURIER_PICKUP', 'IN_SHOP_REPAIR', 'DEVICE_REPAIR'],
            'specialties' => ['Phone', 'Mobile Phone'],
        ]);

        Http::fake([
            'http://127.0.0.1:5000/*' => Http::response([], 503),
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-4-helium:generateContent' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => "That sounds serious — if your phone is completely split into two halves, the mainboard and display stack may be severed, which often makes it beyond economical repair.\n\nBefore I suggest next steps, could you clarify:\n- What brand and model is the phone?\n- Did only the outer screen/shell separate, or did the middle frame snap too?\n- Can you attach a photo of the damage?\n<MISTRI_DRAFT>{\"ready\":false,\"needs_more_info\":true,\"device_type\":\"Mobile Phone\",\"brand\":\"\",\"model_name\":\"\",\"year\":\"\",\"specs\":\"\",\"issue_category\":\"Other\",\"issue_title\":\"Phone split into two halves\",\"issue_description\":\"Phone broken into two halves from the middle.\",\"repairability_status\":\"beyond_repair\",\"repairability_note\":\"A phone split into two halves likely has a severed mainboard and display stack.\",\"safety_warning\":true}</MISTRI_DRAFT>",
                    ]]],
                ]],
            ], 200),
        ]);

        $res = $this->postJson('/api/ai-consultant/message', [
            'device_category' => 'Auto',
            'user_message' => 'Phone ekebare dui vag hoye gese',
        ]);

        $res->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'needs_more_info' => true,
                'repair_draft' => null,
                'recommended_shops' => [],
                'detected_device_category' => 'Phone',
                'reply_language' => 'bn',
                'repairability' => [
                    'status' => 'beyond_repair',
                    'label' => 'সম্ভবত মেরামতযোগ্য নয়',
                    'safety_warning' => true,
                ],
            ]);

        Http::assertSent(function ($request) {
            if (!str_contains($request->url(), 'gemini-4-helium:generateContent')) {
                return false;
            }
            $prompt = (string) ($request->data()['contents'][0]['parts'][0]['text'] ?? '');
            return str_contains($prompt, '[Response Language: Bengali');
        });
    }

    /** @test */
    public function detects_banglish_and_bengali_and_instructs_gemini_to_reply_in_bengali_script(): void
    {
        $this->enableHydrogenKey();

        Http::fake([
            'http://127.0.0.1:5000/*' => Http::response([], 503),
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-4-helium:generateContent' => Http::sequence()
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [[
                            'text' => "আপনার ল্যাপটপটি চালু না হওয়ার কারণ বোঝার জন্য অনুগ্রহ করে ব্র্যান্ড ও মডেল এবং চার্জার লাগালে কোনো লাইট জ্বলে কি না জানান।\n<MISTRI_DRAFT>{\"ready\":false,\"needs_more_info\":true,\"device_type\":\"Laptop\",\"brand\":\"\",\"model_name\":\"\",\"year\":\"\",\"specs\":\"\",\"issue_category\":\"Battery or charging\",\"issue_title\":\"\",\"issue_description\":\"\",\"repairability_status\":\"repairable\",\"repairability_note\":\"\",\"safety_warning\":false}</MISTRI_DRAFT>",
                        ]]],
                    ]],
                ], 200)
                ->push([
                    'candidates' => [[
                        'content' => ['parts' => [[
                            'text' => "Could you tell me the laptop brand/model and whether any charging LED lights up?\n<MISTRI_DRAFT>{\"ready\":false,\"needs_more_info\":true,\"device_type\":\"Laptop\",\"brand\":\"\",\"model_name\":\"\",\"year\":\"\",\"specs\":\"\",\"issue_category\":\"Battery or charging\",\"issue_title\":\"\",\"issue_description\":\"\",\"repairability_status\":\"repairable\",\"repairability_note\":\"\",\"safety_warning\":false}</MISTRI_DRAFT>",
                        ]]],
                    ]],
                ], 200),
        ]);

        // 1. Banglish input triggers reply_language=bn & Bengali prompt directive
        $bnRes = $this->postJson('/api/ai-consultant/message', [
            'device_category' => 'Auto',
            'user_message' => 'Amr laptop chalu hocche na',
        ]);
        $bnRes->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'reply_language' => 'bn',
                'detected_device_category' => 'Laptop',
                'needs_more_info' => true,
            ]);

        // 2. Pure English input keeps reply_language=en
        $enRes = $this->postJson('/api/ai-consultant/message', [
            'device_category' => 'Auto',
            'user_message' => 'My laptop does not turn on',
        ]);
        $enRes->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'reply_language' => 'en',
                'detected_device_category' => 'Laptop',
                'needs_more_info' => true,
            ]);

        $svc = app(\App\Services\GeminiHydrogenService::class);
        $this->assertTrue($svc->isBanglaOrBanglish('Amr laptop chalu hocche na'));
        $this->assertTrue($svc->isBanglaOrBanglish('ফোনটা চালু হচ্ছে না'));
        $this->assertFalse($svc->isBanglaOrBanglish('My laptop does not turn on'));
    }

    /** @test */
    public function assess_repairability_from_text_detects_english_banglish_and_bengali_split_in_half(): void
    {
        $svc = app(\App\Services\GeminiHydrogenService::class);

        $samples = [
            'Phone ekebare dui vag hoye gese',
            'My phone is split into half from the middle',
            'ফোনটা মাঝখান থেকে দুই ভাগ হয়ে গেছে',
        ];

        foreach ($samples as $sample) {
            $result = $svc->assessRepairabilityFromText($sample);
            $this->assertNotNull($result, "Failed to flag severe damage for: {$sample}");
            $this->assertSame('beyond_repair', $result['status'], "Expected beyond_repair for: {$sample}");
            $this->assertTrue($result['safety_warning'], "Expected safety_warning=true for: {$sample}");
        }
    }

    /** @test */
    public function ambiguous_prompts_trigger_clarifying_questions_even_on_later_turns(): void
    {
        $svc = app(\App\Services\GeminiHydrogenService::class);

        $this->assertTrue($svc->isDiagnosticMessageAmbiguous('Amr phone venge gese', 'Amr phone venge gese'));
        $this->assertTrue($svc->isDiagnosticMessageAmbiguous('Amr phone venge gese', "Amr laptop chalu hocche na\nAmr phone venge gese"));
        $this->assertTrue($svc->isDiagnosticMessageAmbiguous('My phone broke', 'My phone broke'));
        $this->assertTrue($svc->isDiagnosticMessageAmbiguous('Laptop kaj korche na', 'Laptop kaj korche na'));

        $this->assertFalse($svc->isDiagnosticMessageAmbiguous(
            'My Apple MacBook Pro 14 screen flickers when I tilt the lid.',
            'My Apple MacBook Pro 14 screen flickers when I tilt the lid.'
        ));
        $this->assertFalse($svc->isDiagnosticMessageAmbiguous(
            'iPhone 13 front glass cracked, display and touch still work fine',
            'iPhone 13 front glass cracked, display and touch still work fine'
        ));

        $html = $this->get('/ai-consultant/chat')->assertOk()->getContent();
        $this->assertStringContainsString('isAmbiguousIssue', $html);
        $this->assertStringContainsString('buildClarifyingResponse', $html);
        $this->assertStringNotContainsString('Reddit', $html);
        $this->assertStringNotContainsString('reddit_insights', $html);
    }

    /** @test */
    public function ai_chat_uses_reddit_silently_for_diagnosis_without_exposing_reddit_to_frontend(): void
    {
        $this->enableHydrogenKey();
        Config::set('services.reddit.enabled', true);
        Config::set('services.reddit.allow_in_testing', true);
        Config::set('services.reddit.client_id', '');
        Config::set('services.reddit.client_secret', '');

        Http::fake([
            'http://127.0.0.1:5000/*' => Http::response([], 503),
            'https://api.pullpush.io/reddit/search/submission/*' => Http::response([
                'data' => [
                    [
                        'title' => '[Selling] OnePlus 8 green line 128GB',
                        'subreddit' => 'delhi_marketplace',
                        'permalink' => '/r/delhi_marketplace/comments/abc/selling_oneplus/',
                        'score' => 10,
                        'num_comments' => 2,
                        'selftext' => 'Selling phone cheap',
                    ],
                    [
                        'title' => 'OnePlus 8 green line appeared right after OxygenOS software update',
                        'subreddit' => 'oneplus',
                        'permalink' => '/r/oneplus/comments/101/oneplus_8_green_line/',
                        'score' => 84,
                        'num_comments' => 32,
                        'selftext' => 'No drop or crack at all, line showed up during OS update heat.',
                    ],
                    [
                        'title' => 'OnePlus 8 green line appeared right after OxygenOS software update',
                        'subreddit' => 'mobilerepair',
                        'permalink' => '/r/mobilerepair/comments/102/oneplus_8_green_line_dup/',
                        'score' => 5,
                        'num_comments' => 1,
                        'selftext' => '',
                    ],
                    [
                        'title' => 'OnePlus 8 AMOLED green vertical line repair vs free replacement voucher',
                        'subreddit' => 'mobilerepair',
                        'permalink' => '/r/mobilerepair/comments/103/oneplus_8_amoled_green_line/',
                        'score' => 21,
                        'num_comments' => 9,
                        'selftext' => 'Very common OLED flex bonding issue triggered during update thermal spike.',
                    ],
                ],
            ], 200),
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-4-helium:generateContent' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => "১. **সম্ভাব্য সমস্যা:** আপনার OnePlus 8 ফোনে সফটওয়্যার আপডেটের পর সবুজ দাগ আসা অত্যন্ত পরিচিত একটি AMOLED ডিসপ্লে ফ্লেক্স-বন্ডিং ত্রুটি — এটি কাঁচ ফাটার সমস্যা নয়।\n২. **এখন করণীয়:**\n- রিসেট করলে এটি ঠিক হবে না; অফিসিয়াল ফ্রি রিপ্লেসমেন্ট বা ভাউচার প্রোগ্রাম প্রযোজ্য কি না আগে যাচাই করুন।\n৩. **পরবর্তী ধাপ:** Meramot-এ কোটেশন নিন।\n<MISTRI_DRAFT>{\"ready\":true,\"needs_more_info\":false,\"device_type\":\"Mobile Phone\",\"brand\":\"OnePlus\",\"model_name\":\"OnePlus 8\",\"year\":\"\",\"specs\":\"\",\"issue_category\":\"Screen or display\",\"issue_title\":\"OnePlus 8 green line after update\",\"issue_description\":\"AMOLED green vertical line after software update without physical crack.\",\"repairability_status\":\"repairable\",\"repairability_note\":\"\",\"safety_warning\":false}</MISTRI_DRAFT>",
                    ]]],
                ]],
            ], 200),
        ]);

        $user = User::factory()->create(['role' => 'customer']);
        $res = $this->actingAs($user)->postJson('/api/ai-consultant/message', [
            'device_category' => 'Auto',
            'user_message' => 'OnePlus 8 green line screen er upar, fate nai software update er karone hoisee',
        ]);

        $res->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'detected_device_category' => 'Phone',
                'reply_language' => 'bn',
            ])
            ->assertJsonMissingPath('reddit_insights');

        $this->assertStringNotContainsString('reddit', strtolower((string) $res->getContent()));

        Http::assertSent(function ($request) {
            if (!str_contains($request->url(), 'gemini-4-helium:generateContent')) {
                return false;
            }
            $sysPrompt = (string) ($request->data()['systemInstruction']['parts'][0]['text'] ?? '');
            return str_contains($sysPrompt, '[Reddit Community Issue Context]')
                && str_contains($sysPrompt, 'OnePlus 8 green line appeared right after OxygenOS software update')
                && str_contains($sysPrompt, 'NEVER mention Reddit')
                && !str_contains($sysPrompt, 'delhi_marketplace');
        });

        // Sessions response also stays completely free of reddit_insights
        $sessionsRes = $this->actingAs($user)->getJson('/ai-consultant/sessions')->assertOk();
        $this->assertNull($sessionsRes->json('0.messages.1.reddit_insights'));
    }

    /** @test */
    public function reddit_lookup_supports_oauth2_when_credentials_are_configured(): void
    {
        Config::set('services.reddit.enabled', true);
        Config::set('services.reddit.allow_in_testing', true);
        Config::set('services.reddit.client_id', 'test-client-id');
        Config::set('services.reddit.client_secret', 'test-client-secret');

        Http::fake([
            'https://www.reddit.com/api/v1/access_token' => Http::response([
                'access_token' => 'fake-reddit-bearer',
                'expires_in' => 3600,
            ], 200),
            'https://oauth.reddit.com/search*' => Http::response([
                'data' => [
                    'children' => [
                        [
                            'data' => [
                                'title' => 'ThinkPad X1 Carbon fan making loud rattling noise',
                                'subreddit' => 'thinkpad',
                                'permalink' => '/r/thinkpad/comments/xyz/x1_fan_noise/',
                                'score' => 42,
                                'num_comments' => 18,
                                'selftext' => 'Bearing wore out after 2 years; easy fan module swap.',
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $svc = app(\App\Services\RedditIssueLookupService::class);
        $result = $svc->lookup('Laptop', 'ThinkPad X1 fan makes noise and shuts down overheating', false);

        $this->assertNotNull($result);
        $this->assertSame('reddit_oauth2', $result['source']);
        $this->assertSame('common', $result['commonality']);
        $this->assertSame('thinkpad', $result['posts'][0]['subreddit'] ?? null);
    }

    /** @test */
    public function prepare_draft_asks_for_model_number_first_when_model_is_missing_and_returns_db_cost_estimate(): void
    {
        $this->enableHydrogenKey();

        $shop = RepairShop::factory()->create([
            'name' => 'Mirpur Display Lab',
            'slug' => 'mirpur-display-lab',
            'city' => 'Dhaka',
            'area' => 'Mirpur',
            'is_active' => true,
            'is_public' => true,
            'categories' => ['COURIER_PICKUP', 'IN_SHOP_REPAIR', 'DEVICE_REPAIR'],
            'specialties' => ['Phone', 'Mobile Phone', 'Samsung'],
        ]);
        $vp = VendorProfile::create([
            'user_id' => User::factory()->create(['role' => 'vendor'])->id,
            'shop_name' => 'Mirpur Display Lab',
            'brand_name' => 'Mirpur Display Lab',
            'business_license_no' => 'TRAD/DNCC/110022',
            'nid_number' => '1991112233445',
            'verification_status' => 'approved',
            'shop_address' => 'Mirpur 10, Dhaka',
            'gps_address' => 'Mirpur 10, Dhaka',
            'city' => 'Dhaka',
            'area' => 'Mirpur',
            'shop_latitude' => 23.8069,
            'shop_longitude' => 90.3687,
            'categories' => ['Mobile Phone'],
            'specialties' => ['Mobile Phone'],
        ]);
        SparePartListing::create([
            'shop_id' => $shop->id,
            'vendor_profile_id' => $vp->id,
            'slug' => 'samsung-amoled-display-assembly',
            'product_group_key' => 'grp-samsung-amoled-disp',
            'sku' => 'SKU-SAM-DISP-01',
            'title' => 'Samsung AMOLED Display & Touch Assembly',
            'part_category' => 'Display & Touch',
            'brand' => 'Samsung',
            'compatible_model' => 'Galaxy A54 / S23',
            'base_price' => 4200,
            'assembly_fee' => 800,
            'stock_quantity' => 5,
            'is_active' => true,
        ]);

        // Even if upstream AI returns HTTP 400 (e.g. unsupported region on Render),
        // Mistri AI gracefully enforces the model gate and includes DB cost estimate.
        Http::fake([
            'http://127.0.0.1:5000/*' => Http::response([], 503),
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'error' => ['code' => 400, 'message' => 'User location is not supported for the API use.'],
            ], 400),
        ]);

        $res = $this->postJson('/api/ai-consultant/message', [
            'device_category' => 'Auto',
            'user_message' => 'Prepare a repair request draft for this issue and recommend the best nearby workshop.',
            'history' => [
                ['role' => 'user', 'text' => 'My Samsung phone screen is flickering and blacking out'],
            ],
        ]);

        $res->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'needs_more_info' => true,
                'repair_draft' => null,
                'model_gate' => 'ask_model',
                'detected_device_category' => 'Phone',
            ]);

        $this->assertStringContainsString('model number', strtolower((string) $res->json('reply')));
        $this->assertNotEmpty($res->json('cost_estimate.formatted'));
        $this->assertGreaterThanOrEqual(500, (int) $res->json('cost_estimate.min'));
    }

    /** @test */
    public function unknown_model_prompts_photo_upload_then_matches_sibling_device_with_inspection_note(): void
    {
        $this->enableHydrogenKey();

        Http::fake([
            'http://127.0.0.1:5000/*' => Http::response([], 503),
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'error' => ['code' => 400, 'message' => 'User location is not supported for the API use.'],
            ], 400),
        ]);

        $user = User::factory()->create(['role' => 'customer']);

        // 1. User says they don't know the exact model number & no photo uploaded yet -> asks for photo
        $askPhotoRes = $this->actingAs($user)->postJson('/api/ai-consultant/message', [
            'device_category' => 'Phone',
            'user_message' => "I don't know the exact model number.",
            'history' => [
                ['role' => 'user', 'text' => 'My Samsung phone screen is flickering'],
                ['role' => 'assistant', 'text' => 'Please share the exact model number before drafting.'],
                ['role' => 'user', 'text' => "I don't know the exact model number."],
            ],
        ]);

        $askPhotoRes->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'needs_more_info' => true,
                'repair_draft' => null,
                'model_gate' => 'ask_photo_for_model',
            ]);
        $this->assertStringContainsString('photo', strtolower((string) $askPhotoRes->json('reply')));

        // 2. Photo is uploaded, still model cannot be pinpointed -> falls back to closest sibling device + inspection note
        $photo = $this->fakePngUpload('unidentified-phone.png');
        $siblingRes = $this->actingAs($user)->post('/api/ai-consultant/message', [
            'device_category' => 'Phone',
            'user_message' => 'Here is a photo of my phone, still not sure of the model number',
            'images' => [$photo],
            'history' => json_encode([
                ['role' => 'user', 'text' => 'My Samsung phone screen is flickering'],
                ['role' => 'assistant', 'text' => 'Please upload 1-2 clear photos of the device so I can try to identify the model.'],
                ['role' => 'user', 'text' => "I don't know the exact model number."],
            ]),
        ], ['Accept' => 'application/json']);

        $siblingRes->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'needs_more_info' => false,
                'model_gate' => 'sibling_fallback',
                'repair_draft' => [
                    'ready' => true,
                    'device_type' => 'Mobile Phone',
                    'brand' => 'SAMSUNG',
                    'model_uncertain' => true,
                    'issue_category' => 'Screen or display',
                ],
            ]);

        $modelName = (string) $siblingRes->json('repair_draft.model_name');
        $desc = (string) $siblingRes->json('repair_draft.issue_description');
        $this->assertNotEmpty($modelName);
        $this->assertStringNotContainsString('Sibling Match', $modelName);
        $this->assertSame('', (string) $siblingRes->json('repair_draft.specs'));
        $this->assertStringNotContainsString('Reported Issue (', $desc);
        $this->assertStringNotContainsString('AI Estimated Benchmark Range', $desc);
        $this->assertStringContainsString('Exact model number is unknown', $desc);
        $this->assertStringContainsString('inspection is needed', $desc);
    }

    /** @test */
    public function known_model_generates_complete_draft_persists_in_sessions_and_prefills_all_request_form_fields(): void
    {
        $this->enableHydrogenKey();

        $shop = RepairShop::factory()->create([
            'name' => 'Banani OLED Fixers',
            'slug' => 'banani-oled-fixers',
            'city' => 'Dhaka',
            'area' => 'Banani',
            'is_active' => true,
            'is_public' => true,
            'categories' => ['COURIER_PICKUP', 'IN_SHOP_REPAIR', 'DEVICE_REPAIR'],
            'specialties' => ['Phone', 'Mobile Phone', 'OnePlus'],
        ]);
        ShopService::create([
            'shop_id' => $shop->id,
            'slug' => 'oneplus-amoled-laser-fix',
            'name' => 'OnePlus AMOLED Laser Flex-Bonding & Display Replacement',
            'device_type' => 'Mobile Phone',
            'issue_category' => 'Screen or display',
            'base_price' => 3500,
            'price_max' => 11500,
            'is_active' => true,
        ]);

        Http::fake([
            'http://127.0.0.1:5000/*' => Http::response([], 503),
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'error' => ['code' => 400, 'message' => 'User location is not supported for the API use.'],
            ], 400),
        ]);

        $user = User::factory()->create(['role' => 'customer']);
        $sessionRes = $this->actingAs($user)->postJson('/ai-consultant/sessions', [
            'title' => 'New Chat',
            'device_category' => 'Auto',
        ])->assertStatus(201);
        $sessionId = (int) $sessionRes->json('id');

        $draftRes = $this->actingAs($user)->postJson('/api/ai-consultant/message', [
            'device_category' => 'Auto',
            'session_id' => $sessionId,
            'user_message' => 'Prepare a repair request draft for this issue and recommend the best nearby workshop.',
            'history' => [
                ['role' => 'user', 'text' => 'OnePlus 8 green line screen er upar, fate nai software update er karone hoisee'],
            ],
        ]);

        $draftRes->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'needs_more_info' => false,
                'detected_device_category' => 'Phone',
                'reply_language' => 'bn',
                'repair_draft' => [
                    'ready' => true,
                    'device_type' => 'Mobile Phone',
                    'brand' => 'ONEPLUS',
                    'model_name' => 'ONEPLUS 8',
                    'year' => '2020',
                    'issue_category' => 'Screen or display',
                    'model_uncertain' => false,
                ],
            ]);

        $draft = $draftRes->json('repair_draft');
        $this->assertNotEmpty($draft['issue_title']);
        $this->assertNotEmpty($draft['issue_description']);
        $this->assertStringNotContainsString('Prepare a repair request draft', (string) $draft['issue_title']);
        $this->assertNotEmpty($draftRes->json('cost_estimate.formatted'));
        $this->assertNotEmpty($draftRes->json('recommended_shops'));

        // Persisted draft & cost estimate reload cleanly from /ai-consultant/sessions
        $sessions = $this->actingAs($user)->getJson('/ai-consultant/sessions')->assertOk();
        $this->assertSame('ONEPLUS 8', $sessions->json('0.messages.1.repair_draft.model_name'));
        $this->assertNotEmpty($sessions->json('0.messages.1.cost_estimate.formatted'));

        // Request creation form normalizes device_type and renders every pre-filled field
        $query = http_build_query([
            'from' => 'mistri_ai',
            'device_type' => 'Phone',
            'brand' => $draft['brand'],
            'model_name' => $draft['model_name'],
            'issue_category' => $draft['issue_category'],
            'issue' => $draft['issue_title'],
            'issue_description' => $draft['issue_description'],
        ]);

        $formHtml = $this->actingAs($user)->get('/requests/create?' . $query)->assertOk()->getContent();
        $this->assertStringContainsString('Mobile Phone', $formHtml);
        $this->assertStringContainsString('ONEPLUS 8', $formHtml);
        $this->assertStringContainsString('2020', $formHtml);
        $this->assertStringContainsString($draft['issue_title'], $formHtml);
        $this->assertStringContainsString('Draft prepared by', $formHtml);
        $this->assertStringNotContainsString('Expected workshop quote:', $formHtml);
        $this->assertStringNotContainsString('Exact model number is unconfirmed', $formHtml);
    }

    /** @test */
    public function cost_estimator_uses_database_parts_services_and_reddit_silently_without_exposing_reddit(): void
    {
        Config::set('services.reddit.enabled', true);
        Config::set('services.reddit.allow_in_testing', true);
        Config::set('services.reddit.client_id', '');
        Config::set('services.reddit.client_secret', '');

        $shop = RepairShop::factory()->create([
            'name' => 'Gulshan Micro Tech',
            'slug' => 'gulshan-micro-tech',
            'city' => 'Dhaka',
            'area' => 'Gulshan',
            'is_active' => true,
            'is_public' => true,
            'categories' => ['COURIER_PICKUP', 'IN_SHOP_REPAIR', 'DEVICE_REPAIR'],
            'specialties' => ['Laptop', 'Apple'],
        ]);
        $vp = VendorProfile::create([
            'user_id' => User::factory()->create(['role' => 'vendor'])->id,
            'shop_name' => 'Gulshan Micro Tech',
            'brand_name' => 'Gulshan Micro Tech',
            'business_license_no' => 'TRAD/DNCC/223344',
            'nid_number' => '1992112233445',
            'verification_status' => 'approved',
            'shop_address' => 'Gulshan 1, Dhaka',
            'gps_address' => 'Gulshan 1, Dhaka',
            'city' => 'Dhaka',
            'area' => 'Gulshan',
            'shop_latitude' => 23.7925,
            'shop_longitude' => 90.4078,
            'categories' => ['Laptop'],
            'specialties' => ['Laptop'],
        ]);

        SparePartListing::create([
            'shop_id' => $shop->id,
            'vendor_profile_id' => $vp->id,
            'slug' => 'macbook-pro-14-display-lvds',
            'product_group_key' => 'grp-mbp14-disp-lvds',
            'sku' => 'SKU-MBP14-DISP',
            'title' => 'MacBook Pro 14 Retina Display Flex & LCD Assembly',
            'part_category' => 'Display & Touch',
            'brand' => 'Apple',
            'compatible_model' => 'MacBook Pro 14 M3',
            'base_price' => 14000,
            'assembly_fee' => 1500,
            'stock_quantity' => 3,
            'is_active' => true,
        ]);
        ShopService::create([
            'shop_id' => $shop->id,
            'slug' => 'macbook-flexgate-service',
            'name' => 'MacBook Display Flex Micro-Soldering',
            'device_type' => 'Laptop',
            'issue_category' => 'Screen or display',
            'base_price' => 5500,
            'price_max' => 8500,
            'is_active' => true,
        ]);

        Http::fake([
            'https://api.pullpush.io/reddit/search/submission/*' => Http::response([
                'data' => [
                    [
                        'title' => 'MacBook Pro display backlight flexgate repair cost around $120',
                        'subreddit' => 'macbookpro',
                        'permalink' => '/r/macbookpro/comments/999/flexgate/',
                        'score' => 30,
                        'num_comments' => 12,
                        'selftext' => 'Flex repair saved me from replacing the full $600 lid.',
                    ],
                ],
            ], 200),
        ]);

        $redditSvc = app(\App\Services\RedditIssueLookupService::class);
        $insights = $redditSvc->lookup('Laptop', 'MacBook Pro 14 screen flickers when lid tilts backlight', false);

        $costSvc = app(\App\Services\MistriDraftAndCostService::class);
        $estimate = $costSvc->estimateRepairCost(
            'Laptop',
            'Apple',
            'MacBook Pro 14',
            'Screen or display',
            'MacBook Pro 14 screen flickers when I tilt the lid backlight',
            $insights,
            false
        );

        $this->assertNotNull($estimate);
        $this->assertGreaterThan(0, $estimate['matched_parts_count']);
        $this->assertGreaterThan(0, $estimate['matched_services_count']);
        $this->assertGreaterThanOrEqual(4000, $estimate['min']);
        $this->assertGreaterThan($estimate['min'], $estimate['max']);
        $this->assertStringStartsWith('৳', $estimate['formatted']);
        $this->assertStringNotContainsString('reddit', strtolower($estimate['breakdown_note']));
        $this->assertStringNotContainsString('reddit', strtolower($estimate['formatted']));
    }

    /** @test */
    public function chat_uploaded_photo_carries_over_to_request_form_and_about_page_shows_ai_hover_button(): void
    {
        $this->enableHydrogenKey();

        Http::fake([
            'http://127.0.0.1:5000/*' => Http::response([], 503),
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'error' => ['code' => 400, 'message' => 'User location is not supported for the API use.'],
            ], 400),
        ]);

        $user = User::factory()->create(['role' => 'customer']);
        $sessionRes = $this->actingAs($user)->postJson('/ai-consultant/sessions', [
            'title' => 'New Chat',
            'device_category' => 'Phone',
        ])->assertStatus(201);
        $sessionId = (int) $sessionRes->json('id');

        $photo1 = $this->fakePngUpload('chat-crack.png');
        $draftRes = $this->actingAs($user)->post('/api/ai-consultant/message', [
            'device_category' => 'Phone',
            'session_id' => $sessionId,
            'user_message' => 'Samsung Galaxy S23 screen cracked after drop, prepare a repair request draft',
            'images' => [$photo1],
        ], ['Accept' => 'application/json']);

        $draftRes->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'repair_draft' => [
                    'ready' => true,
                    'brand' => 'SAMSUNG',
                    'model_name' => 'GALAXY S23',
                    'year' => '2023',
                ],
            ]);

        $this->assertStringStartsWith('data:image/png;base64,', (string) $draftRes->json('user_attachments.0'));

        $formHtml = $this->actingAs($user)->get('/requests/create?' . http_build_query([
            'from' => 'mistri_ai',
            'chat_session_id' => $sessionId,
            'device_type' => 'Mobile Phone',
            'brand' => 'Samsung',
            'model_name' => 'Galaxy S23',
        ]))->assertOk()->getContent();

        $this->assertStringContainsString('serverPhotos: JSON.parse', $formHtml);
        $this->assertStringContainsString('iVBORw0KGgo', $formHtml);
        $this->assertStringContainsString('Add more', $formHtml);

        $postRes = $this->actingAs($user)->post('/requests', [
            'device_type' => 'Mobile Phone',
            'brand' => 'Samsung',
            'model_name' => 'Galaxy S23',
            'issue_category' => 'Screen or display',
            'issue_title' => 'Cracked OLED display after drop',
            'issue_description' => 'Screen cracked after drop and touch flickers.',
            'preferred_service_type' => 'walk_in',
            'city' => 'Dhaka',
            'area' => 'Mirpur',
            'contact_phone' => '01711223344',
            'photos' => [
                $this->fakePngUpload('carried-photo.png'),
                $this->fakePngUpload('extra-angle.png'),
            ],
        ]);
        $postRes->assertRedirect();

        $repairRequest = \App\Models\RepairRequest::latest('id')->first();
        $this->assertNotNull($repairRequest);
        $this->assertCount(2, $repairRequest->photos ?? []);

        $aboutHtml = $this->get('/about')->assertOk()->getContent();
        $this->assertStringContainsString('meramotFloatingLauncher()', $aboutHtml);
        $this->assertStringContainsString('aria-label="Mistri AI Repair Assistant"', $aboutHtml);

        $chatHtml = $this->get('/ai-consultant/chat')->assertOk()->getContent();
        $this->assertStringNotContainsString('x-data="meramotFloatingLauncher()"', $chatHtml);

        auth()->logout();
        $loginHtml = $this->get('/login')->assertOk()->getContent();
        $this->assertStringNotContainsString('x-data="meramotFloatingLauncher()"', $loginHtml);
    }

    /** @test */
    public function galaxy_s21_fe_draft_formats_brand_and_model_uppercase_and_fills_release_year_and_specs(): void
    {
        $this->enableHydrogenKey();
        \Illuminate\Support\Facades\Cache::flush();

        Http::fake([
            'http://127.0.0.1:5000/*' => Http::response([], 503),
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'error' => ['code' => 400, 'message' => 'User location is not supported for the API use.'],
            ], 400),
        ]);

        $user = User::factory()->create(['role' => 'customer']);
        $res = $this->actingAs($user)->postJson('/api/ai-consultant/message', [
            'device_category' => 'Phone',
            'user_message' => 'Prepare a repair request draft',
            'history' => [
                ['role' => 'user', 'text' => 'Samsung galaxy s21 FE te green line pore gecche'],
            ],
        ]);

        $res->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'repair_draft' => [
                    'ready' => true,
                    'device_type' => 'Mobile Phone',
                    'brand' => 'SAMSUNG',
                    'model_name' => 'GALAXY S21 FE',
                    'year' => '2022',
                ],
            ]);

        $specs = (string) $res->json('repair_draft.specs');
        $this->assertStringContainsString('AMOLED', $specs);
        $this->assertStringContainsString('Snapdragon 888', $specs);

        $formHtml = $this->actingAs($user)->get('/requests/create?' . http_build_query([
            'from' => 'mistri_ai',
            'brand' => 'Samsung',
            'model_name' => 'galaxy s21 FE',
        ]))->assertOk()->getContent();

        $this->assertStringContainsString('SAMSUNG', $formHtml);
        $this->assertStringContainsString('GALAXY S21 FE', $formHtml);
        $this->assertStringContainsString('2022', $formHtml);

        $resolveRes = $this->postJson('/api/ai/resolve-device-specs', [
            'brand' => 'samsung',
            'model' => 'galaxy s21 fe',
            'deviceType' => 'Mobile Phone',
        ]);
        $resolveRes->assertOk()
            ->assertJson([
                'ok' => true,
                'brand' => 'SAMSUNG',
                'model_name' => 'GALAXY S21 FE',
                'year' => '2022',
            ]);
        $this->assertNotEmpty($resolveRes->json('specs'));
    }

    /** @test */
    public function gadget_spec_lookup_enriches_from_live_ifixit_wikipedia_wikidata_and_open_rss_sources(): void
    {
        \Illuminate\Support\Facades\Cache::flush();
        Config::set('services.gadget_specs.enabled', true);
        Config::set('services.gadget_specs.allow_in_testing', true);

        Http::fake([
            'https://www.ifixit.com/api/2.0/search/*' => Http::response([
                'results' => [[
                    'title' => 'Fairphone 5',
                    'summary' => 'Modular smartphone released in August 2023.',
                ]],
            ], 200),
            'https://www.ifixit.com/api/2.0/wikis/CATEGORY/*' => Http::response([
                'info' => [
                    ['name' => 'model_year', 'value' => '2023'],
                    ['name' => 'Device Brand', 'value' => 'Fairphone'],
                ],
                'parts' => [
                    ['title' => 'Fairphone 5 OLED Display Module'],
                    ['title' => 'Fairphone 5 Replacement Battery'],
                ],
            ], 200),
            'https://en.wikipedia.org/w/api.php*' => Http::sequence()
                ->push([
                    'query' => [
                        'search' => [['title' => 'Fairphone 5']],
                    ],
                ], 200)
                ->push([
                    'query' => [
                        'pages' => [
                            '991122' => [
                                'extract' => 'The Fairphone 5 is a modular Android smartphone released in 2023.',
                                'revisions' => [[
                                    'slots' => [
                                        'main' => [
                                            '*' => "| released = {{Start date|2023|08|30}}\n| display = {{convert|6.46|in|mm}} OLED 90 Hz\n| soc = Qualcomm QCM6490\n",
                                        ],
                                    ],
                                ]],
                            ],
                        ],
                    ],
                ], 200),
            'https://www.wikidata.org/*' => Http::response(['search' => []], 200),
            'https://www.gsmarena.com/*' => Http::response('', 403),
            'https://www.notebookcheck.net/*' => Http::response('', 403),
        ]);

        $svc = app(\App\Services\GadgetSpecLookupService::class);
        $res = $svc->lookup('Fairphone', 'fairphone 5', 'Mobile Phone');

        $this->assertNotNull($res);
        $this->assertSame('FAIRPHONE', $res['brand']);
        $this->assertSame('FAIRPHONE 5', $res['model_name']);
        $this->assertSame('2023', $res['year']);
        $this->assertStringContainsString('OLED', $res['specs']);
        $this->assertStringContainsString('Fairphone 5 OLED Display Module', $res['part_info']);
        $this->assertContains('ifixit_api', $res['sources']);
        $this->assertContains('wikipedia_api', $res['sources']);
    }

    /** @test */
    public function multi_part_prompt_answers_full_display_cost_cleans_draft_description_and_followup_never_repeats_reply(): void
    {
        $this->enableHydrogenKey();
        \Illuminate\Support\Facades\Cache::flush();

        // Simulate Render EU upstream HTTP 400 region lock
        Http::fake([
            'http://127.0.0.1:5000/*' => Http::response([], 503),
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'error' => ['code' => 400, 'message' => 'User location is not supported for the API use.'],
            ], 400),
        ]);

        $user = User::factory()->create(['role' => 'customer']);
        $turn1Msg = 'Samsung galaxy s21 fe te green line issue hoisee, ekta repair request banay deo taratari,, ar jodi display full replace kora lagee, tahole koto lagtee pare etao janao';

        // Turn 1: Mixed symptom + draft command + replacement pricing question
        $turn1 = $this->actingAs($user)->postJson('/api/ai-consultant/message', [
            'device_category' => 'Phone',
            'user_message' => $turn1Msg,
            'history' => [
                ['role' => 'user', 'text' => $turn1Msg],
            ],
        ])->assertStatus(200);

        $turn1->assertJson([
            'status' => 'success',
            'needs_more_info' => false,
            'reply_language' => 'bn',
            'repair_draft' => [
                'ready' => true,
                'device_type' => 'Mobile Phone',
                'brand' => 'SAMSUNG',
                'model_name' => 'GALAXY S21 FE',
                'year' => '2022',
            ],
        ]);

        $turn1Reply = (string) $turn1->json('reply');
        $draftDesc = (string) $turn1->json('repair_draft.issue_description');
        $this->assertStringContainsString('১২,৫০০', $turn1Reply);
        $this->assertStringContainsString('২,৮০০', $turn1Reply);
        $this->assertStringNotContainsString('banay deo', strtolower($draftDesc));
        $this->assertStringNotContainsString('koto lagtee pare', strtolower($draftDesc));

        // Turn 2: Follow-up specifically asking original display price
        $turn2Msg = 'Full original display er dam kemon hotee pare?';
        $turn2 = $this->actingAs($user)->postJson('/api/ai-consultant/message', [
            'device_category' => 'Phone',
            'user_message' => $turn2Msg,
            'history' => [
                ['role' => 'user', 'text' => $turn1Msg],
                ['role' => 'assistant', 'text' => $turn1Reply, 'has_draft' => true],
                ['role' => 'user', 'text' => $turn2Msg],
            ],
        ])->assertStatus(200);

        $turn2Reply = (string) $turn2->json('reply');
        $this->assertNull($turn2->json('repair_draft'));
        $this->assertStringNotContainsString('১. **সম্ভাব্য সমস্যা:**', $turn2Reply);
        $this->assertNotSame($turn1Reply, $turn2Reply);
        $this->assertStringContainsString('১২,৫০০', $turn2Reply);

        // Turn 3: Follow-up asking turnaround time & data safety -> distinct natural reply
        $turn3Msg = 'Ar koto somoy lagbe ebong amar phone er data ki muche jabe?';
        $turn3 = $this->actingAs($user)->postJson('/api/ai-consultant/message', [
            'device_category' => 'Phone',
            'user_message' => $turn3Msg,
            'history' => [
                ['role' => 'user', 'text' => $turn1Msg],
                ['role' => 'assistant', 'text' => $turn1Reply, 'has_draft' => true],
                ['role' => 'user', 'text' => $turn2Msg],
                ['role' => 'assistant', 'text' => $turn2Reply, 'has_draft' => false],
                ['role' => 'user', 'text' => $turn3Msg],
            ],
        ])->assertStatus(200);

        $turn3Reply = (string) $turn3->json('reply');
        $this->assertNotSame($turn1Reply, $turn3Reply);
        $this->assertNotSame($turn2Reply, $turn3Reply);
        $this->assertStringContainsString('ঘণ্টা', $turn3Reply);
        $this->assertStringContainsString('ডেটা', $turn3Reply);
    }

    /** @test */
    public function live_gemini_chat_uses_expanded_output_token_headroom_for_bengali_and_draft_tags(): void
    {
        $this->enableHydrogenKey();
        \Illuminate\Support\Facades\Cache::flush();

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-4-helium:generateContent' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [[
                        'text' => "পূর্ণ উত্তর এখানে দেওয়া হলো।\n<MISTRI_DRAFT>{\"ready\":true,\"needs_more_info\":false,\"model_uncertain\":false,\"device_type\":\"Mobile Phone\",\"brand\":\"SAMSUNG\",\"model_name\":\"GALAXY S21 FE\",\"year\":\"2022\",\"specs\":\"6.4\\\" Dynamic AMOLED 2X 120Hz, Snapdragon 888\",\"issue_category\":\"Screen or display\",\"issue_title\":\"SAMSUNG GALAXY S21 FE green line\",\"issue_description\":\"AMOLED green vertical line.\",\"repairability_status\":\"repairable\",\"repairability_note\":\"\",\"safety_warning\":false}</MISTRI_DRAFT>",
                    ]]],
                ]],
            ], 200),
        ]);

        $svc = app(\App\Services\GeminiHydrogenService::class);
        $res = $svc->chat('Phone', 'Samsung galaxy s21 fe te green line issue hoisee');

        $this->assertIsArray($res);
        $this->assertTrue($res['ok']);
        $this->assertSame('GALAXY S21 FE', $res['repair_draft']['model_name'] ?? null);

        Http::assertSent(function ($request) {
            $body = $request->data();
            $maxOut = $body['generationConfig']['maxOutputTokens'] ?? 0;
            return $maxOut >= 2000;
        });
    }

    /** @test */
    public function straightforward_price_and_unreleased_model_questions_return_direct_answers_without_draft_or_banani(): void
    {
        $this->enableHydrogenKey();
        \Illuminate\Support\Facades\Cache::flush();

        Http::fake([
            'http://127.0.0.1:5000/*' => Http::response([], 503),
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'error' => ['message' => 'User location is not supported for the API use.'],
            ], 400),
        ]);

        // Seed a Banani workshop to ensure straightforward pricing questions never drag Banani into the answer
        RepairShop::factory()->create([
            'name' => 'ProTech Solutions',
            'slug' => 'protech-solutions-banani-test',
            'city' => 'Dhaka',
            'area' => 'Banani',
            'latitude' => 23.7937,
            'longitude' => 90.4066,
            'rating' => 4.8,
            'is_active' => true,
            'is_public' => true,
            'specialties' => ['Phone', 'Apple iPhone', 'Screen Replacement'],
        ]);

        $user = User::factory()->create(['role' => 'customer', 'area' => 'Banani']);

        // 1. Genuinely unreleased future model pricing question ("Iphone 21 er display er price koto?")
        $unreleasedRes = $this->actingAs($user)->postJson('/api/ai-consultant/message', [
            'device_category' => 'Auto',
            'user_message' => 'Iphone 21 er display er price koto?',
        ])->assertStatus(200);

        $unreleasedRes->assertJson([
            'status' => 'success',
            'repair_draft' => null,
            'cost_estimate' => null,
            'recommended_shops' => [],
            'needs_more_info' => false,
            'needs_location_permission' => false,
            'reply_language' => 'bn',
        ]);

        $unreleasedReply = (string) $unreleasedRes->json('reply');
        $this->assertStringContainsString('iPhone 21', $unreleasedReply);
        $this->assertStringContainsString('রিলিজ হয়নি', $unreleasedReply);
        $this->assertStringNotContainsString('১. **সম্ভাব্য সমস্যা:**', $unreleasedReply);
        $this->assertStringNotContainsString('Screen or display', $unreleasedReply);
        $this->assertStringNotContainsString('ক্ষতিগ্রস্ত অংশে', $unreleasedReply);
        $this->assertStringNotContainsString('Banani', $unreleasedReply);

        // 2. Commercially released 2026 model with 0 store stock ("Iphone 18 er display er price koto?") must NOT lie that it isn't released
        $released18Res = $this->actingAs($user)->postJson('/api/ai-consultant/message', [
            'device_category' => 'Auto',
            'user_message' => 'Iphone 18 er display er price koto?',
        ])->assertStatus(200);

        $released18Res->assertJson([
            'status' => 'success',
            'repair_draft' => null,
            'cost_estimate' => null,
            'recommended_shops' => [],
            'needs_more_info' => false,
            'needs_location_permission' => false,
            'reply_language' => 'bn',
        ]);

        $released18Reply = (string) $released18Res->json('reply');
        $this->assertStringContainsString('স্টকে নেই', $released18Reply);
        $this->assertStringContainsString('৳', $released18Reply);
        $this->assertStringNotContainsString('রিলিজ হয়নি', $released18Reply);
        $this->assertStringNotContainsString('Banani', $released18Reply);

        // 3. Released model direct pricing question ("iPhone 15 er display er price koto?")
        $releasedRes = $this->actingAs($user)->postJson('/api/ai-consultant/message', [
            'device_category' => 'Auto',
            'user_message' => 'iPhone 15 er display er price koto?',
        ])->assertStatus(200);

        $releasedRes->assertJson([
            'status' => 'success',
            'repair_draft' => null,
            'recommended_shops' => [],
            'needs_more_info' => false,
            'needs_location_permission' => false,
            'reply_language' => 'bn',
        ]);

        $releasedReply = (string) $releasedRes->json('reply');
        $this->assertStringContainsString('৳', $releasedReply);
        $this->assertStringNotContainsString('১. **সম্ভাব্য সমস্যা:**', $releasedReply);
        $this->assertStringNotContainsString('Screen or display', $releasedReply);
        $this->assertStringNotContainsString('ক্ষতিগ্রস্ত অংশে', $releasedReply);
        $this->assertStringNotContainsString('Banani', $releasedReply);
    }

    /** @test */
    public function mistri_ai_never_defaults_to_banani_without_location_and_resolves_nearby_shops_after_permission(): void
    {
        $this->enableHydrogenKey();
        \Illuminate\Support\Facades\Cache::flush();

        Http::fake([
            'http://127.0.0.1:5000/*' => Http::response([], 503),
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'error' => ['message' => 'User location is not supported for the API use.'],
            ], 400),
        ]);

        $bananiShop = RepairShop::factory()->create([
            'name' => 'Banani Basic Fix',
            'slug' => 'banani-basic-fix-no-bias',
            'city' => 'Dhaka',
            'area' => 'Banani',
            'latitude' => 23.7937,
            'longitude' => 90.4066,
            'rating' => 4.0,
            'review_count' => 3,
            'is_active' => true,
            'is_public' => true,
            'categories' => ['IN_SHOP_REPAIR', 'DEVICE_REPAIR'],
            'specialties' => ['Phone'],
        ]);

        $uttaraShop = RepairShop::factory()->create([
            'name' => 'Uttara OLED Lab',
            'slug' => 'uttara-oled-lab-specialist',
            'city' => 'Dhaka',
            'area' => 'Uttara',
            'latitude' => 23.8759,
            'longitude' => 90.3795,
            'rating' => 4.9,
            'review_count' => 45,
            'is_active' => true,
            'is_public' => true,
            'categories' => ['COURIER_PICKUP', 'IN_SHOP_REPAIR', 'DEVICE_REPAIR'],
            'specialties' => ['Phone', 'Samsung', 'Screen Replacement', 'OLED'],
        ]);
        ShopService::create([
            'shop_id' => $uttaraShop->id,
            'slug' => 'galaxy-s23-oled-swap',
            'name' => 'Samsung Galaxy OLED Screen Replacement',
            'device_type' => 'Mobile Phone',
            'issue_category' => 'Screen or display',
            'base_price' => 14500,
            'is_active' => true,
        ]);

        // Even if the user profile happens to have a seeded area, chat should NOT silently assume Banani without coordinates or chat mention
        $user = User::factory()->create(['role' => 'customer', 'area' => 'Banani', 'city' => 'Dhaka']);

        $res = $this->actingAs($user)->postJson('/api/ai-consultant/message', [
            'device_category' => 'Auto',
            'user_message' => 'My Samsung Galaxy S23 screen cracked, prepare a repair request draft and recommend a workshop.',
        ])->assertStatus(200);

        $res->assertJson([
            'status' => 'success',
            'needs_location_permission' => true,
            'repair_draft' => [
                'ready' => true,
                'brand' => 'SAMSUNG',
                'model_name' => 'GALAXY S23',
            ],
        ]);

        $shops = $res->json('recommended_shops');
        $this->assertNotEmpty($shops);
        $this->assertSame($uttaraShop->id, $shops[0]['id']);
        $this->assertNull($shops[0]['distance_km']);
        $this->assertFalse($shops[0]['distance_estimated']);
        $this->assertStringNotContainsString('Banani', (string) $res->json('reply'));
        $this->assertStringContainsString('Allow Location', (string) $res->json('reply'));

        // Once user clicks Allow Location and grants coordinates near Uttara, nearby-shops resolves accurate distance
        $nearbyRes = $this->actingAs($user)->postJson('/api/ai-consultant/nearby-shops', [
            'latitude' => 23.8750,
            'longitude' => 90.3790,
            'device_category' => 'Phone',
            'issue_category' => 'Screen or display',
            'query' => 'Samsung Galaxy S23 screen cracked',
        ])->assertStatus(200);

        $nearbyShops = $nearbyRes->json('recommended_shops');
        $this->assertNotEmpty($nearbyShops);
        $this->assertSame($uttaraShop->id, $nearbyShops[0]['id']);
        $this->assertNotNull($nearbyShops[0]['distance_km']);
        $this->assertLessThan(1.0, (float) $nearbyShops[0]['distance_km']);
    }

    /** @test */
    public function multi_scenario_store_stock_device_switching_and_cutoff_guard_work_across_all_gadgets(): void
    {
        $this->enableHydrogenKey();
        \Illuminate\Support\Facades\Cache::flush();

        // Seed 1 stocked part for iPhone 18 Display (while iPhone 18 Camera Module is out of stock)
        $shop = RepairShop::factory()->create([
            'name' => 'Dhaka Parts Hub',
            'slug' => 'dhaka-parts-hub-test',
            'city' => 'Dhaka',
            'area' => 'Banani',
            'is_active' => true,
            'is_public' => true,
        ]);
        $vendorUser = User::factory()->create(['role' => 'vendor']);
        $vendor = VendorProfile::create([
            'user_id' => $vendorUser->id,
            'shop_name' => 'Dhaka Parts Hub',
            'brand_name' => 'Dhaka Parts Hub',
            'business_license_no' => 'TRAD/DNCC/556677',
            'nid_number' => '1993112233446',
            'verification_status' => 'approved',
            'shop_address' => 'Banani, Dhaka',
            'gps_address' => 'Banani, Dhaka',
            'city' => 'Dhaka',
            'area' => 'Banani',
            'shop_latitude' => 23.7937,
            'shop_longitude' => 90.4066,
            'categories' => ['Mobile Phone'],
            'specialties' => ['Mobile Phone', 'Apple'],
        ]);
        SparePartListing::create([
            'shop_id' => $shop->id,
            'vendor_profile_id' => $vendor->id,
            'title' => 'Apple iPhone 18 Original OLED Display Assembly',
            'slug' => 'iphone-18-original-oled-display-' . uniqid(),
            'product_group_key' => 'grp-ip18-disp-' . uniqid(),
            'sku' => 'SKU-IP18-DISP',
            'part_category' => 'Display',
            'brand' => 'Apple',
            'compatible_model' => 'iPhone 18',
            'base_price' => 24500,
            'stock_quantity' => 4,
            'is_active' => true,
        ]);

        $user = User::factory()->create(['role' => 'customer']);

        // Scenario A: Cutoff-hallucination guard intercepts an outdated LLM claiming iPhone 18 Pro Max isn't released
        Http::fake([
            'http://127.0.0.1:5000/*' => Http::sequence()
                ->push([
                    'status' => 'success',
                    'provider' => 'gemini-helium',
                    'model_name' => 'gemini-4-helium',
                    'reply' => 'The iPhone 18 Pro Max has not been officially released yet as of my knowledge cutoff. <MISTRI_DRAFT>{"ready":false,"needs_more_info":false,"brand":"APPLE","model_name":"IPHONE 18 PRO MAX","year":"2026"}</MISTRI_DRAFT>',
                ], 200)
                ->push([], 503)
                ->push([], 503)
                ->push([], 503)
                ->push([], 503)
                ->push([], 503),
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'error' => ['message' => 'User location is not supported for the API use.'],
            ], 400),
        ]);

        // 1. Turn 1: "iPhone 18 Pro Max display" (0 store stock, officially released 2026)
        $turn1 = $this->actingAs($user)->postJson('/api/ai-consultant/message', [
            'device_category' => 'Auto',
            'user_message' => 'iPhone 18 Pro Max display',
        ])->assertStatus(200);

        $t1Reply = (string) $turn1->json('reply');
        $this->assertNull($turn1->json('repair_draft'));
        $this->assertSame('info', $turn1->json('model_gate'));
        $this->assertStringContainsString('not currently in stock', strtolower($t1Reply));
        $this->assertStringNotContainsString('not been officially released', strtolower($t1Reply));
        $this->assertStringContainsString('৳', $t1Reply);

        // 2. Turn 2: Elliptical switch to another model & part ("then iphone 18 camera module")
        $turn2 = $this->actingAs($user)->postJson('/api/ai-consultant/message', [
            'device_category' => 'Phone',
            'user_message' => 'then iphone 18 camera module',
            'history' => [
                ['role' => 'user', 'text' => 'iPhone 18 Pro Max display'],
                ['role' => 'assistant', 'text' => $t1Reply],
                ['role' => 'user', 'text' => 'then iphone 18 camera module'],
            ],
        ])->assertStatus(200);

        $t2Reply = (string) $turn2->json('reply');
        $this->assertNull($turn2->json('repair_draft'));
        $this->assertSame('info', $turn2->json('model_gate'));
        $this->assertStringContainsString('IPHONE 18', $t2Reply);
        $this->assertStringContainsString('camera module', strtolower($t2Reply));
        $this->assertStringContainsString('not currently in stock', strtolower($t2Reply));
        $this->assertStringNotContainsString('iPhone 18 Pro Max', $t2Reply);
        $this->assertStringNotContainsString('display assembly', strtolower($t2Reply));
        $this->assertStringNotContainsString('not been officially released', strtolower($t2Reply));

        // 3. Turn 3: Elliptical cross-brand switch ("what about Galaxy S26 Ultra?") inherits camera module topic
        $turn3 = $this->actingAs($user)->postJson('/api/ai-consultant/message', [
            'device_category' => 'Phone',
            'user_message' => 'what about Galaxy S26 Ultra?',
            'history' => [
                ['role' => 'user', 'text' => 'iPhone 18 Pro Max display'],
                ['role' => 'assistant', 'text' => $t1Reply],
                ['role' => 'user', 'text' => 'then iphone 18 camera module'],
                ['role' => 'assistant', 'text' => $t2Reply],
                ['role' => 'user', 'text' => 'what about Galaxy S26 Ultra?'],
            ],
        ])->assertStatus(200);

        $t3Reply = (string) $turn3->json('reply');
        $this->assertNull($turn3->json('repair_draft'));
        $this->assertSame('info', $turn3->json('model_gate'));
        $this->assertStringContainsString('GALAXY S26 ULTRA', $t3Reply);
        $this->assertStringContainsString('camera module', strtolower($t3Reply));
        $this->assertStringNotContainsString('not been officially released', strtolower($t3Reply));

        // 4. Stocked exact-model match ("iPhone 18 display price?") cites exact store stock & price
        $stockedRes = $this->actingAs($user)->postJson('/api/ai-consultant/message', [
            'device_category' => 'Auto',
            'user_message' => 'iPhone 18 display price?',
        ])->assertStatus(200);

        $stockedReply = (string) $stockedRes->json('reply');
        $this->assertNull($stockedRes->json('repair_draft'));
        $this->assertStringContainsString('in stock', strtolower($stockedReply));
        $this->assertStringContainsString('24,500', $stockedReply);

        // 5. Arbitrary non-phone console/drone queries handled cleanly without broken-device assumptions
        $ps5Res = $this->actingAs($user)->postJson('/api/ai-consultant/message', [
            'device_category' => 'Auto',
            'user_message' => 'PS5 HDMI port replacement price?',
        ])->assertStatus(200);
        $ps5Res->assertJson([
            'status' => 'success',
            'repair_draft' => null,
            'model_gate' => 'info',
            'detected_device_category' => 'Console',
        ]);
        $this->assertStringContainsString('PS5', (string) $ps5Res->json('reply'));
        $this->assertStringContainsString('hdmi', strtolower((string) $ps5Res->json('reply')));

        // 6. Switching from Turn 1 straightforward PS5 price question to Turn 2 real broken iPhone repair draft cleanly scopes draft
        $draftTurn = $this->actingAs($user)->postJson('/api/ai-consultant/message', [
            'device_category' => 'Auto',
            'user_message' => 'My iPhone 15 screen cracked, prepare a repair request draft.',
            'history' => [
                ['role' => 'user', 'text' => 'PS5 HDMI port replacement price?'],
                ['role' => 'assistant', 'text' => (string) $ps5Res->json('reply')],
                ['role' => 'user', 'text' => 'My iPhone 15 screen cracked, prepare a repair request draft.'],
            ],
        ])->assertStatus(200);

        $draftTurn->assertJson([
            'status' => 'success',
            'detected_device_category' => 'Phone',
            'repair_draft' => [
                'ready' => true,
                'device_type' => 'Mobile Phone',
                'brand' => 'APPLE',
                'model_name' => 'IPHONE 15',
            ],
        ]);
        $this->assertStringNotContainsString('PS5', (string) $draftTurn->json('repair_draft.issue_description'));
    }

    /** @test */
    public function speculative_hedging_in_english_banglish_and_bangla_activates_calm_non_alarmist_triage_prompt()
    {
        $this->enableHydrogenKey();

        $service = app(\App\Services\GeminiHydrogenService::class);
        $this->assertTrue($service->hasSpeculativeHedging('My display seems cracked'));
        $this->assertTrue($service->hasSpeculativeHedging('Display dekhe mone hoy fete gese'));
        $this->assertTrue($service->hasSpeculativeHedging('Hoyto battery problem hocche'));
        $this->assertTrue($service->hasSpeculativeHedging('ডিসপ্লে দেখে মনে হয় ভেঙে গেছে'));
        $this->assertTrue($service->hasSpeculativeHedging('হয়তো চার্জিং পোর্টে সমস্যা'));
        $this->assertFalse($service->hasSpeculativeHedging('My iPhone 14 screen shattered into pieces after dropping it'));

        Http::fake([
            'http://127.0.0.1:5000/*' => Http::response([], 503),
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-4-helium:generateContent' => Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                [
                                    'text' => "No need to worry yet — before assuming the actual display is cracked, let's check if it's just your tempered glass screen protector.\n\n<MISTRI_DRAFT>{\"ready\":false,\"needs_more_info\":true,\"device_type\":\"Mobile Phone\",\"brand\":\"\",\"model_name\":\"\",\"year\":\"\",\"issue_category\":\"Screen or display\",\"issue_title\":\"Possible screen mark or crack\",\"issue_description\":\"User suspects display might be cracked; needs confirmation of screen protector vs display glass.\",\"repairability_status\":\"repairable\",\"repairability_note\":\"\",\"safety_warning\":false}</MISTRI_DRAFT>",
                                ],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $user = User::factory()->create(['role' => 'customer']);

        foreach (['My display seems cracked', 'Display dekhe mone hoy fete gese'] as $promptText) {
            $this->actingAs($user)->postJson('/api/ai-consultant/message', [
                'device_category' => 'Phone',
                'user_message' => $promptText,
            ])->assertStatus(200);
        }

        Http::assertSent(function ($request) {
            if (!str_contains($request->url(), 'gemini-4-helium:generateContent')) {
                return false;
            }
            $sys = (string) ($request->data()['systemInstruction']['parts'][0]['text'] ?? '');
            return str_contains($sys, '[Speculative / Uncertain User Phrasing Active]')
                && str_contains($sys, 'screen protector');
        });
    }
}
