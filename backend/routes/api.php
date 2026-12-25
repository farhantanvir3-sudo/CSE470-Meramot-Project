<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\VendorOnboardingController;
use App\Http\Controllers\VendorBranchController;
use App\Http\Controllers\BiddingEngineController;
use App\Http\Controllers\AISummaryController;
use App\Http\Controllers\VendorNotificationController;
use App\Http\Controllers\VendorAnalyticsController;
use App\Http\Controllers\ShopDiscoveryController;
use App\Http\Controllers\AIChatController;
use App\Http\Controllers\AiFeatureController;
use App\Http\Controllers\DeliveryJobController;
use App\Http\Controllers\TrackingController;

/*
|--------------------------------------------------------------------------
| API Routes — Meramot Digital Marketplace
|--------------------------------------------------------------------------
| CSE470 Software Engineering (Section 06) — Group 6
*/

Route::middleware('auth:sanctum')->get('/user', [AuthController::class, 'currentUser']);

// Feature R2 & R4: Delivery Pool & Live Courier GPS Telemetry API
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/delivery/jobs', [DeliveryJobController::class, 'index']);
    Route::get('/tracking/{jobId}/live', [TrackingController::class, 'liveTelemetry']);
    Route::post('/tracking/ping', [TrackingController::class, 'pingLocation']);
});

// Feature R6: Shop Search with Nationwide Distance & Multi-Branch Filtering
Route::prefix('shops')->group(function () {
    Route::get('/nearby', [ShopDiscoveryController::class, 'getNearbyShops']);
    Route::get('/search', [ShopDiscoveryController::class, 'apiSearch']);
});
Route::get('/geolocation/device-fix', [ShopDiscoveryController::class, 'detectLocalDeviceLocation']);

// Feature R10: AI-Powered Repair Diagnostic Chat & Smart Form Suggestions (Gemini 4 Hydrogen)
Route::prefix('ai-consultant')->group(function () {
    Route::post('/message', [AIChatController::class, 'sendMessage'])->middleware('throttle:20,1,api_ai_chat_msg');
    Route::post('/nearby-shops', [AIChatController::class, 'nearbyShops'])->middleware('throttle:20,1,api_ai_chat_shops');
});
Route::prefix('ai')->middleware('throttle:60,1')->group(function () {
    Route::get('/status', [AiFeatureController::class, 'status']);
    Route::post('/suggest-model', [AiFeatureController::class, 'suggestModel']);
    Route::post('/resolve-device-specs', [AiFeatureController::class, 'resolveDeviceSpecs']);
    Route::post('/classify-issue', [AiFeatureController::class, 'classifyIssue']);
});

// Feature R11 & R15: Vendor Onboarding, Dual-Address & Multi-Branch Expansion
Route::prefix('vendors')->group(function () {
    Route::get('/onboarding', [VendorOnboardingController::class, 'show']);
    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/onboarding', [VendorOnboardingController::class, 'store'])->middleware('throttle:25,1,api_vendor_onboarding');
        Route::post('/branches/toggle', [VendorBranchController::class, 'enableBranching']);
        Route::post('/branches', [VendorBranchController::class, 'storeBranch']);
        Route::patch('/branches/{shopId}', [VendorBranchController::class, 'updateBranchAddresses']);
        Route::post('/{id}/verify', [VendorOnboardingController::class, 'verify'])->middleware('admin.access');
        Route::get('/{id}/analytics', [VendorAnalyticsController::class, 'getPerformanceMetrics'])->whereNumber('id');
        Route::get('/{id}/analytics/export', [VendorAnalyticsController::class, 'exportCsvForVendor'])->whereNumber('id')->name('api.vendors.analytics.export');
    });
});

// Feature R12, R13 & R14: Live Bidding Engine, AI Triage & Multi-Channel Alerts
Route::prefix('requests/{requestId}')->group(function () {
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/bids', [BiddingEngineController::class, 'index']);
        Route::post('/bids', [BiddingEngineController::class, 'store']);
        Route::post('/summarize-ai', [AISummaryController::class, 'generateSummary']); // R13
        Route::post('/ai-summary', [AISummaryController::class, 'generateSummary']);   // R13 Alias
    });
    Route::post('/notify-vendors', [VendorNotificationController::class, 'dispatchBiddingAlert'])->middleware(['auth:sanctum', 'throttle:10,1']); // R14
});

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/bids/{bidId}/accept', [BiddingEngineController::class, 'acceptBid']);
    Route::post('/bids/{bidId}/withdraw', [BiddingEngineController::class, 'withdrawBid']);
});
