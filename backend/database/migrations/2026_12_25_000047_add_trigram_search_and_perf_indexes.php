<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Disable automatic transaction wrapping so an optional CREATE EXTENSION
     * failure on restricted PostgreSQL roles never aborts subsequent indexes.
     */
    public $withinTransaction = false;

    public function up(): void
    {
        $isPg = DB::getDriverName() === 'pgsql';

        if ($isPg) {
            try {
                DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');
            } catch (\Throwable $e) {
                // Restricted PostgreSQL role or extension unavailable; skip trigram indexes gracefully.
            }

            $hasPgTrgm = false;
            try {
                $hasPgTrgm = DB::selectOne("SELECT 1 FROM pg_extension WHERE extname = 'pg_trgm'") !== null;
            } catch (\Throwable $e) {
                $hasPgTrgm = false;
            }

            if ($hasPgTrgm) {
                $ginIndexes = [
                    'idx_spl_title_trgm' => 'spare_part_listings USING gin (title gin_trgm_ops)',
                    'idx_spl_model_trgm' => 'spare_part_listings USING gin (compatible_model gin_trgm_ops)',
                    'idx_spl_brand_trgm' => 'spare_part_listings USING gin (brand gin_trgm_ops)',
                    'idx_spl_category_trgm' => 'spare_part_listings USING gin (part_category gin_trgm_ops)',
                    'idx_rs_name_trgm' => 'repair_shops USING gin (name gin_trgm_ops)',
                    'idx_rs_area_trgm' => 'repair_shops USING gin (area gin_trgm_ops)',
                    'idx_rs_city_trgm' => 'repair_shops USING gin (city gin_trgm_ops)',
                    'idx_ss_name_trgm' => 'shop_services USING gin (name gin_trgm_ops)',
                    'idx_spkg_title_trgm' => 'service_packages USING gin (title gin_trgm_ops)',
                ];

                foreach ($ginIndexes as $indexName => $definition) {
                    try {
                        DB::statement("CREATE INDEX IF NOT EXISTS {$indexName} ON {$definition}");
                    } catch (\Throwable $e) {
                        // Skip individual GIN index gracefully if operator class or table permissions differ.
                    }
                }
            }

            DB::statement('CREATE INDEX IF NOT EXISTS idx_rr_customer_created ON repair_requests (customer_id, created_at)');
            DB::statement('CREATE INDEX IF NOT EXISTS idx_rr_status_source_shop ON repair_requests (status, source, requested_shop_id)');
            DB::statement('CREATE INDEX IF NOT EXISTS idx_fl_type_dir_shop ON financial_ledgers (entry_type, direction, shop_id)');

            return;
        }

        Schema::table('repair_requests', function (Blueprint $table) {
            $table->index(['customer_id', 'created_at'], 'idx_rr_customer_created');
            $table->index(['status', 'source', 'requested_shop_id'], 'idx_rr_status_source_shop');
        });

        Schema::table('financial_ledgers', function (Blueprint $table) {
            $table->index(['entry_type', 'direction', 'shop_id'], 'idx_fl_type_dir_shop');
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $indexes = [
                'idx_spl_title_trgm',
                'idx_spl_model_trgm',
                'idx_spl_brand_trgm',
                'idx_spl_category_trgm',
                'idx_rs_name_trgm',
                'idx_rs_area_trgm',
                'idx_rs_city_trgm',
                'idx_ss_name_trgm',
                'idx_spkg_title_trgm',
                'idx_rr_customer_created',
                'idx_rr_status_source_shop',
                'idx_fl_type_dir_shop',
            ];

            foreach ($indexes as $indexName) {
                DB::statement("DROP INDEX IF EXISTS {$indexName}");
            }

            return;
        }

        Schema::table('repair_requests', function (Blueprint $table) {
            $table->dropIndex('idx_rr_customer_created');
            $table->dropIndex('idx_rr_status_source_shop');
        });

        Schema::table('financial_ledgers', function (Blueprint $table) {
            $table->dropIndex('idx_fl_type_dir_shop');
        });
    }
};
