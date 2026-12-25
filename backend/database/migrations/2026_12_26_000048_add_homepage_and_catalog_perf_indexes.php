<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('CREATE INDEX IF NOT EXISTS idx_sp_home_featured ON spare_part_listings (is_active, stock_quantity, offer_enabled DESC, sold_count DESC, id DESC)');
        DB::statement('CREATE INDEX IF NOT EXISTS idx_shops_home_featured ON repair_shops (is_active, is_public, is_featured, id DESC)');
        DB::statement('CREATE INDEX IF NOT EXISTS idx_pkg_home_popular ON service_packages (is_active, is_popular, fixed_price, order_count DESC, id ASC)');
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP INDEX IF EXISTS idx_sp_home_featured');
        DB::statement('DROP INDEX IF EXISTS idx_shops_home_featured');
        DB::statement('DROP INDEX IF EXISTS idx_pkg_home_popular');
    }
};
