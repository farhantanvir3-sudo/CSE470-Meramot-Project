<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('rider_chat_messages')) {
            return;
        }

        Schema::table('rider_chat_messages', function (Blueprint $table) {
            $table->dropForeign(['delivery_job_id']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE rider_chat_messages ALTER COLUMN delivery_job_id DROP NOT NULL');
        } else {
            Schema::table('rider_chat_messages', function (Blueprint $table) {
                $table->unsignedBigInteger('delivery_job_id')->nullable()->change();
            });
        }

        Schema::table('rider_chat_messages', function (Blueprint $table) {
            $table->foreign('delivery_job_id')
                ->references('id')
                ->on('delivery_jobs')
                ->nullOnDelete();

            $table->index(['delivery_job_id', 'created_at'], 'rider_chat_messages_job_created_idx');
            $table->index(['sender_user_id', 'recipient_user_id'], 'rider_chat_messages_sender_recipient_idx');
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('rider_chat_messages')) {
            return;
        }

        Schema::table('rider_chat_messages', function (Blueprint $table) {
            $table->dropIndex('rider_chat_messages_job_created_idx');
            $table->dropIndex('rider_chat_messages_sender_recipient_idx');
            $table->dropForeign(['delivery_job_id']);
        });

        DB::table('rider_chat_messages')->whereNull('delivery_job_id')->delete();

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE rider_chat_messages ALTER COLUMN delivery_job_id SET NOT NULL');
        } else {
            Schema::table('rider_chat_messages', function (Blueprint $table) {
                $table->unsignedBigInteger('delivery_job_id')->nullable(false)->change();
            });
        }

        Schema::table('rider_chat_messages', function (Blueprint $table) {
            $table->foreign('delivery_job_id')
                ->references('id')
                ->on('delivery_jobs')
                ->cascadeOnDelete();
        });
    }
};
