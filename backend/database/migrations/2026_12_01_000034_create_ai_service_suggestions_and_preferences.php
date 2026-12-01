<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('repair_shops') && !Schema::hasColumn('repair_shops', 'ai_suggestions_enabled')) {
            Schema::table('repair_shops', function (Blueprint $table) {
                $table->boolean('ai_suggestions_enabled')->default(true);
            });
        }

        if (!Schema::hasTable('ai_service_suggestions')) {
            Schema::create('ai_service_suggestions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('repair_shop_id')->constrained('repair_shops')->cascadeOnDelete();
                $table->string('suggested_name', 160);
                $table->string('device_type', 80)->nullable();
                $table->string('issue_category', 100)->nullable();
                $table->text('suggested_desc')->nullable();
                $table->decimal('suggested_price', 10, 2)->nullable();
                $table->string('status', 20)->default('PENDING');
                $table->timestamps();

                $table->index(['repair_shop_id', 'status']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_service_suggestions');

        if (Schema::hasTable('repair_shops') && Schema::hasColumn('repair_shops', 'ai_suggestions_enabled')) {
            Schema::table('repair_shops', function (Blueprint $table) {
                $table->dropColumn('ai_suggestions_enabled');
            });
        }
    }
};
