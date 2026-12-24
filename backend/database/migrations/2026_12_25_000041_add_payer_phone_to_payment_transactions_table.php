<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payment_transactions') && !Schema::hasColumn('payment_transactions', 'payer_phone')) {
            Schema::table('payment_transactions', function (Blueprint $table) {
                $table->string('payer_phone', 25)->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('payment_transactions') && Schema::hasColumn('payment_transactions', 'payer_phone')) {
            Schema::table('payment_transactions', function (Blueprint $table) {
                $table->dropIndex(['payer_phone']);
                $table->dropColumn('payer_phone');
            });
        }
    }
};
