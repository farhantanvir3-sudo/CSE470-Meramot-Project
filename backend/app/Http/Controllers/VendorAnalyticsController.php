<?php

namespace App\Http\Controllers;

use App\Models\RepairShop;
use App\Models\VendorProfile;
use App\Services\VendorAnalyticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Feature R15: Vendor Financial Analytics & Multi-Branch Performance Dashboard
 * Assigned Developer: Farhan Tanvir [22299179] | Sprint 4
 * MVC Layer: Controller
 */
class VendorAnalyticsController extends Controller
{
    public function __construct(
        private readonly VendorAnalyticsService $analyticsService
    ) {
    }

    /**
     * API JSON (or CSV via ?format=csv) analytics endpoint for a vendor profile.
     * Route: GET /api/vendors/{id}/analytics
     */
    public function getPerformanceMetrics(Request $request, $vendorId): Response
    {
        $user = $request->user();
        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthenticated.',
            ], 401);
        }

        if (!ctype_digit((string) $vendorId)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Vendor profile not found.',
            ], 404);
        }

        $vendor = VendorProfile::with('shops')->find((int) $vendorId);
        if (!$vendor) {
            return response()->json([
                'status' => 'error',
                'message' => 'Vendor profile not found.',
            ], 404);
        }

        if ($user->role !== 'admin' && (int) $vendor->user_id !== (int) $user->id) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized to view analytics for this vendor.',
            ], 403);
        }

        $shopId = $request->query('shop_id', 'all');
        if ($guardErr = $this->validateBranchOwnershipJson($vendor, $shopId)) {
            return $guardErr;
        }

        $period = (string) $request->query('period', 'all');
        $analytics = $this->analyticsService->buildAnalytics($vendor, $shopId, $period);

        if (strtolower((string) $request->query('format', '')) === 'csv') {
            return $this->buildCsvDownloadResponse($analytics);
        }

        return response()->json([
            'status' => 'success',
            'data' => $analytics,
        ]);
    }

    /**
     * Web JSON analytics endpoint for the Vendor Dashboard interactive filter & charts.
     * Enforces a JSON-returning 401/403 guard (never an HTML 302 redirect).
     * Route: GET /vendor/analytics
     */
    public function webMetrics(Request $request): JsonResponse
    {
        $resolved = $this->resolveAuthorizedVendorJson($request);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        /** @var VendorProfile $vendor */
        $vendor = $resolved;
        $shopId = $request->query('shop_id', 'all');
        if ($guardErr = $this->validateBranchOwnershipJson($vendor, $shopId)) {
            return $guardErr;
        }

        $period = (string) $request->query('period', 'all');
        $analytics = $this->analyticsService->buildAnalytics($vendor, $shopId, $period);

        return response()->json([
            'status' => 'success',
            'data' => $analytics,
        ]);
    }

    /**
     * Web CSV analytics export for the authenticated vendor (or admin preview).
     * Route: GET /vendor/analytics/export
     */
    public function exportCsv(Request $request): Response
    {
        $resolved = $this->resolveAuthorizedVendorJson($request);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }

        /** @var VendorProfile $vendor */
        $vendor = $resolved;
        $shopId = $request->query('shop_id', 'all');
        if ($guardErr = $this->validateBranchOwnershipJson($vendor, $shopId)) {
            return $guardErr;
        }

        $period = (string) $request->query('period', 'all');
        $analytics = $this->analyticsService->buildAnalytics($vendor, $shopId, $period);

        return $this->buildCsvDownloadResponse($analytics);
    }

    /**
     * API CSV analytics export for a specific vendor profile.
     * Route: GET /api/vendors/{id}/analytics/export
     */
    public function exportCsvForVendor(Request $request, $vendorId): Response
    {
        $user = $request->user();
        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthenticated.',
            ], 401);
        }

        if (!ctype_digit((string) $vendorId)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Vendor profile not found.',
            ], 404);
        }

        $vendor = VendorProfile::with('shops')->find((int) $vendorId);
        if (!$vendor) {
            return response()->json([
                'status' => 'error',
                'message' => 'Vendor profile not found.',
            ], 404);
        }

        if ($user->role !== 'admin' && (int) $vendor->user_id !== (int) $user->id) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized to export analytics for this vendor.',
            ], 403);
        }

        $shopId = $request->query('shop_id', 'all');
        if ($guardErr = $this->validateBranchOwnershipJson($vendor, $shopId)) {
            return $guardErr;
        }

        $period = (string) $request->query('period', 'all');
        $analytics = $this->analyticsService->buildAnalytics($vendor, $shopId, $period);

        return $this->buildCsvDownloadResponse($analytics);
    }

    /**
     * Resolve VendorProfile for web JSON/CSV endpoints with strict JSON 401/403 guards.
     */
    private function resolveAuthorizedVendorJson(Request $request): VendorProfile|JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthenticated.',
            ], 401);
        }

        if ($user->role === 'admin') {
            if ($request->filled('vendor_profile_id')) {
                $requested = VendorProfile::with('shops')->find((int) $request->input('vendor_profile_id'));
                if (!$requested) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Vendor profile not found.',
                    ], 404);
                }

                return $requested;
            }

            $adminOwned = VendorProfile::with('shops')->where('user_id', $user->id)->first();
            if ($adminOwned) {
                return $adminOwned;
            }

            $preview = VendorProfile::with('shops')->where('shop_name', 'ProTech Solutions')->first()
                ?? VendorProfile::with('shops')->where('verification_status', 'approved')->orderBy('id')->first()
                ?? VendorProfile::with('shops')->orderBy('id')->first();

            if (!$preview) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'No vendor profile available.',
                ], 404);
            }

            return $preview;
        }

        if ($user->role !== 'vendor') {
            return response()->json([
                'status' => 'error',
                'message' => 'Approved vendor partner or administrator account required.',
            ], 403);
        }

        $owned = VendorProfile::with('shops')->where('user_id', $user->id)->first();
        if (!$owned) {
            return response()->json([
                'status' => 'error',
                'message' => 'Vendor profile not found.',
            ], 403);
        }

        if ($request->filled('vendor_profile_id') && (int) $request->input('vendor_profile_id') !== (int) $owned->id) {
            return response()->json([
                'status' => 'error',
                'message' => 'You are not authorized to access another vendor profile.',
            ], 403);
        }

        if ($owned->verification_status !== 'approved') {
            return response()->json([
                'status' => 'error',
                'message' => 'Admin approval is required before viewing vendor analytics.',
                'verification_status' => $owned->verification_status,
            ], 403);
        }

        return $owned;
    }

    private function validateBranchOwnershipJson(VendorProfile $vendor, mixed $shopIdParam): ?JsonResponse
    {
        $raw = trim((string) ($shopIdParam ?? 'all'));
        if ($raw === '' || strtolower($raw) === 'all') {
            return null;
        }

        if (!ctype_digit($raw)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invalid branch identifier.',
            ], 404);
        }

        $branchId = (int) $raw;
        $ownsBranch = $vendor->shops->contains(fn ($s) => (int) $s->id === $branchId)
            || RepairShop::where('id', $branchId)->where('vendor_profile_id', $vendor->id)->exists();

        if ($ownsBranch) {
            return null;
        }

        $existsElsewhere = RepairShop::where('id', $branchId)->exists();

        return response()->json([
            'status' => 'error',
            'message' => $existsElsewhere
                ? 'Selected branch does not belong to this vendor.'
                : 'Workshop branch not found.',
        ], $existsElsewhere ? 403 : 404);
    }

    private function buildCsvDownloadResponse(array $analytics): Response
    {
        $rows = $this->analyticsService->buildCsvRows($analytics);
        $handle = fopen('php://temp', 'r+');
        foreach ($rows as $row) {
            fputcsv($handle, $row);
        }
        rewind($handle);
        $csvContent = stream_get_contents($handle) ?: '';
        fclose($handle);

        $scope = $analytics['scope'] ?? [];
        $shopSlug = $scope['selected_shop_id'] ?? 'all';
        $periodSlug = $scope['period'] ?? 'all';
        $filename = sprintf(
            'meramot-vendor-%d-branch-%s-%s-%s.csv',
            (int) ($analytics['vendor_profile_id'] ?? 0),
            $shopSlug,
            $periodSlug,
            now()->format('Ymd-His')
        );

        return response($csvContent, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }
}
