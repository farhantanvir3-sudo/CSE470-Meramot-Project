<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('repair_shops') && !Schema::hasColumn('repair_shops', 'part_installation_rates')) {
            Schema::table('repair_shops', function (Blueprint $table) {
                $table->json('part_installation_rates')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('repair_shops') && Schema::hasColumn('repair_shops', 'part_installation_rates')) {
            Schema::table('repair_shops', function (Blueprint $table) {
                $table->dropColumn('part_installation_rates');
            });
        }
    }
};
