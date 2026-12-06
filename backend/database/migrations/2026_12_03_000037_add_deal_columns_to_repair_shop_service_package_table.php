<?php

use Database\Seeders\ServicePackageSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('repair_shop_service_package')) {
            Schema::table('repair_shop_service_package', function (Blueprint $table) {
                if (!Schema::hasColumn('repair_shop_service_package', 'deal_enabled')) {
                    $table->boolean('deal_enabled')->default(false)->index()->after('service_package_id');
                }
                if (!Schema::hasColumn('repair_shop_service_package', 'deal_price')) {
                    $table->decimal('deal_price', 10, 2)->nullable()->after('deal_enabled');
                }
                if (!Schema::hasColumn('repair_shop_service_package', 'deal_discount_pct')) {
                    $table->decimal('deal_discount_pct', 5, 2)->nullable()->after('deal_price');
                }
                if (!Schema::hasColumn('repair_shop_service_package', 'deal_starts_at')) {
                    $table->timestamp('deal_starts_at')->nullable()->after('deal_discount_pct');
                }
                if (!Schema::hasColumn('repair_shop_service_package', 'deal_ends_at')) {
                    $table->timestamp('deal_ends_at')->nullable()->after('deal_starts_at');
                }
            });
        }

        if (
            !app()->runningUnitTests()
            && Schema::hasTable('repair_shops')
            && Schema::hasTable('service_packages')
            && Schema::hasTable('repair_shop_service_package')
            && DB::table('repair_shops')->exists()
            && DB::table('service_packages')->exists()
        ) {
            DB::table('repair_shops')
                ->where('slug', 'protech-solutions')
                ->update(['has_deals' => true]);

            (new ServicePackageSeeder())->seedPromotionalPackageDeals(true);

            if (Schema::hasTable('shop_services')) {
                $now = now();
                $dealShopIds = DB::table('repair_shops')
                    ->where('is_active', true)
                    ->where('slug', '!=', 'protech-solutions-uttara')
                    ->where(function ($q) {
                        $q->where('has_deals', true)->orWhere('slug', 'protech-solutions');
                    })
                    ->pluck('id')
                    ->all();

                if (!empty($dealShopIds)) {
                    $services = DB::table('shop_services')
                        ->whereIn('shop_id', $dealShopIds)
                        ->where('is_active', true)
                        ->where(function ($q) {
                            $q->where('base_price', '>', 0)->orWhere('regular_price', '>', 0);
                        })
                        ->orderBy('shop_id')
                        ->orderBy('sort_order')
                        ->orderBy('id')
                        ->get(['id', 'shop_id', 'sort_order', 'base_price', 'regular_price', 'deal_enabled', 'deal_ends_at']);

                    $perShopCount = [];
                    $discounts = [15, 20, 25];
                    foreach ($services as $svc) {
                        $sid = (int) $svc->shop_id;
                        $idx = $perShopCount[$sid] ?? 0;
                        if ($idx >= 2) {
                            continue;
                        }
                        $perShopCount[$sid] = $idx + 1;

                        $alreadyActive = (bool) $svc->deal_enabled
                            && ($svc->deal_ends_at === null || \Illuminate\Support\Carbon::parse($svc->deal_ends_at)->isFuture());
                        if ($alreadyActive) {
                            continue;
                        }

                        $normal = ($svc->regular_price !== null && (float) $svc->regular_price > 0)
                            ? (float) $svc->regular_price
                            : (float) $svc->base_price;
                        if ($normal <= 1) {
                            continue;
                        }

                        $pct = $discounts[($sid + $idx) % count($discounts)];
                        $dealPrice = round(max(1, $normal * (1 - ($pct / 100))), 2);
                        $isIndefinite = (($sid + $idx) % 2 === 0);

                        DB::table('shop_services')
                            ->where('id', $svc->id)
                            ->update([
                                'base_price' => $normal,
                                'regular_price' => $normal,
                                'deal_enabled' => true,
                                'deal_price' => $dealPrice,
                                'deal_discount_pct' => $pct,
                                'deal_starts_at' => $now->copy()->subDays(2),
                                'deal_ends_at' => $isIndefinite ? null : $now->copy()->addDays(30 + (($sid % 4) * 5)),
                                'updated_at' => $now,
                            ]);
                    }
                }
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('repair_shop_service_package')) {
            Schema::table('repair_shop_service_package', function (Blueprint $table) {
                if (Schema::hasColumn('repair_shop_service_package', 'deal_enabled')) {
                    $table->dropIndex(['deal_enabled']);
                }
                $cols = array_values(array_filter([
                    'deal_enabled',
                    'deal_price',
                    'deal_discount_pct',
                    'deal_starts_at',
                    'deal_ends_at',
                ], fn ($col) => Schema::hasColumn('repair_shop_service_package', $col)));

                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
