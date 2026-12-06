<?php

use Database\Seeders\SparePartSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('vendor_profiles')) {
            Schema::table('vendor_profiles', function (Blueprint $table) {
                if (!Schema::hasColumn('vendor_profiles', 'warranty_agreement_accepted')) {
                    $table->boolean('warranty_agreement_accepted')->default(false)->after('verification_status');
                }
                if (!Schema::hasColumn('vendor_profiles', 'warranty_agreement_accepted_at')) {
                    $table->timestamp('warranty_agreement_accepted_at')->nullable()->after('warranty_agreement_accepted');
                }
            });
        }

        if (!app()->runningUnitTests()) {
            if (Schema::hasTable('vendor_profiles') && DB::table('vendor_profiles')->exists()) {
                DB::table('vendor_profiles')
                    ->where('warranty_agreement_accepted', false)
                    ->update([
                        'warranty_agreement_accepted' => true,
                        'warranty_agreement_accepted_at' => DB::raw('COALESCE(warranty_agreement_accepted_at, created_at, CURRENT_TIMESTAMP)'),
                    ]);
            }

            if (
                Schema::hasTable('spare_part_listings')
                && Schema::hasTable('spare_part_warranties')
                && DB::table('spare_part_listings')->exists()
            ) {
                // Convert a deterministic ~15% slice of listings (plus consumables/ICs) to no vendor warranty
                // so Yellow 7-Day Platform Buyer Protection appears visibly across listings.
                DB::table('spare_part_listings')
                    ->where('warranty_days', '>', 0)
                    ->where(function ($q) {
                        $q->where('part_category', 'Tools, Consumables & Soldering')
                            ->orWhereRaw('MOD(id, 7) = 0');
                    })
                    ->update(['warranty_days' => 0]);

                (new SparePartSeeder())->syncSeededWarrantyTiers();
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('vendor_profiles')) {
            Schema::table('vendor_profiles', function (Blueprint $table) {
                $cols = array_values(array_filter([
                    'warranty_agreement_accepted',
                    'warranty_agreement_accepted_at',
                ], fn ($col) => Schema::hasColumn('vendor_profiles', $col)));

                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
