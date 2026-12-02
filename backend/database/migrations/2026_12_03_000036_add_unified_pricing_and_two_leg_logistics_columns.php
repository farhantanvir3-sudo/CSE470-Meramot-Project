<?php

use App\Models\Order;
use App\Models\RepairRequest;
use App\Services\VoucherService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('repair_requests')) {
            Schema::table('repair_requests', function (Blueprint $table) {
                if (!Schema::hasColumn('repair_requests', 'pickup_method')) {
                    $table->string('pickup_method', 20)->nullable()->after('preferred_service_type');
                }
                if (!Schema::hasColumn('repair_requests', 'return_method')) {
                    $table->string('return_method', 20)->nullable()->after('pickup_method');
                }
                if (!Schema::hasColumn('repair_requests', 'pickup_fee')) {
                    $table->decimal('pickup_fee', 10, 2)->nullable()->after('return_method');
                }
                if (!Schema::hasColumn('repair_requests', 'return_fee')) {
                    $table->decimal('return_fee', 10, 2)->nullable()->after('pickup_fee');
                }
            });
        }

        if (Schema::hasTable('orders')) {
            Schema::table('orders', function (Blueprint $table) {
                if (!Schema::hasColumn('orders', 'order_source_type')) {
                    $table->string('order_source_type', 40)->nullable()->after('order_type')->index();
                }
                if (!Schema::hasColumn('orders', 'pickup_method')) {
                    $table->string('pickup_method', 20)->default('NONE')->after('fulfillment_mode');
                }
                if (!Schema::hasColumn('orders', 'pickup_fee')) {
                    $table->decimal('pickup_fee', 10, 2)->default(0)->after('pickup_method');
                }
                if (!Schema::hasColumn('orders', 'return_method')) {
                    $table->string('return_method', 20)->default('IN_SHOP')->after('pickup_fee');
                }
                if (!Schema::hasColumn('orders', 'return_fee')) {
                    $table->decimal('return_fee', 10, 2)->default(0)->after('return_method');
                }
                if (!Schema::hasColumn('orders', 'logistics_total')) {
                    $table->decimal('logistics_total', 10, 2)->default(0)->after('return_fee');
                }
                if (!Schema::hasColumn('orders', 'items_subtotal')) {
                    $table->decimal('items_subtotal', 12, 2)->default(0)->after('logistics_total');
                }
                if (!Schema::hasColumn('orders', 'platform_fee_rate_pct')) {
                    $table->decimal('platform_fee_rate_pct', 5, 2)->default(8.00)->after('items_subtotal');
                }
                if (!Schema::hasColumn('orders', 'platform_fee')) {
                    $table->decimal('platform_fee', 10, 2)->default(0)->after('platform_fee_rate_pct');
                }
                if (!Schema::hasColumn('orders', 'subtotal_amount')) {
                    $table->decimal('subtotal_amount', 12, 2)->default(0)->after('platform_fee');
                }
                if (!Schema::hasColumn('orders', 'voucher_code')) {
                    $table->string('voucher_code', 40)->nullable()->after('subtotal_amount');
                }
                if (!Schema::hasColumn('orders', 'discount_amount')) {
                    $table->decimal('discount_amount', 10, 2)->default(0)->after('voucher_code');
                }
            });
        }

        // Backfill repair_requests 2-leg columns and sync Orders
        if (Schema::hasTable('repair_requests')) {
            RepairRequest::with(['requestedShop.vendorProfile', 'repairJob.shop.vendorProfile'])
                ->whereNull('pickup_method')
                ->chunkById(100, function ($requests) {
                    foreach ($requests as $req) {
                        $pickup = $req->resolvedPickupMethod();
                        $return = $req->resolvedReturnMethod();
                        $isExpress = strtoupper((string) ($req->delivery_type ?? 'REGULAR')) === 'EXPRESS';
                        $legFee = $isExpress ? 75.00 : 40.00;
                        $pickupFee = $pickup === 'COURIER' ? $legFee : 0.00;
                        $returnFee = $return === 'COURIER' ? $legFee : 0.00;

                        DB::table('repair_requests')
                            ->where('id', $req->id)
                            ->update([
                                'pickup_method' => $pickup,
                                'return_method' => $return,
                                'pickup_fee' => $pickupFee,
                                'return_fee' => $returnFee,
                            ]);

                        $req->pickup_method = $pickup;
                        $req->return_method = $return;
                        $req->pickup_fee = $pickupFee;
                        $req->return_fee = $returnFee;
                        Order::syncFromRepairRequest($req);
                    }
                });
        }

        // Re-sync shop voucher flags so has_voucher / free_delivery reflect shop-specific offers cleanly
        try {
            app(VoucherService::class)->syncShopVoucherFlags();
        } catch (\Throwable $e) {
            // Skip silently if voucher tables are not yet seeded in isolated schema tests
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('orders')) {
            Schema::table('orders', function (Blueprint $table) {
                $cols = [
                    'order_source_type',
                    'pickup_method',
                    'pickup_fee',
                    'return_method',
                    'return_fee',
                    'logistics_total',
                    'items_subtotal',
                    'platform_fee_rate_pct',
                    'platform_fee',
                    'subtotal_amount',
                    'voucher_code',
                    'discount_amount',
                ];
                foreach ($cols as $col) {
                    if (Schema::hasColumn('orders', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('repair_requests')) {
            Schema::table('repair_requests', function (Blueprint $table) {
                foreach (['pickup_method', 'return_method', 'pickup_fee', 'return_fee'] as $col) {
                    if (Schema::hasColumn('repair_requests', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
