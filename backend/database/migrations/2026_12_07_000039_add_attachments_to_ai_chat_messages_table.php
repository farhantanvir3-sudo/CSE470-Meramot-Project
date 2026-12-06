<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ai_chat_messages')) {
            Schema::table('ai_chat_messages', function (Blueprint $table) {
                if (!Schema::hasColumn('ai_chat_messages', 'attachments')) {
                    $table->json('attachments')->nullable()->after('text');
                }
                if (!Schema::hasColumn('ai_chat_messages', 'metadata')) {
                    $table->json('metadata')->nullable()->after('attachments');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('ai_chat_messages')) {
            Schema::table('ai_chat_messages', function (Blueprint $table) {
                $cols = array_values(array_filter([
                    'attachments',
                    'metadata',
                ], fn ($col) => Schema::hasColumn('ai_chat_messages', $col)));

                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
