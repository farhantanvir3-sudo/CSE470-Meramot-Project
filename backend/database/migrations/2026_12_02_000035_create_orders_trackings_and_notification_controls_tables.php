<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('orders')) {
            Schema::create('orders', function (Blueprint $table) {
                $table->id();
                $table->string('order_number', 40)->unique();
                $table->unsignedBigInteger('repair_request_id')->nullable()->unique();
                $table->foreignId('buyer_user_id')->constrained('users')->cascadeOnDelete();
                $table->string('buyer_role', 30)->default('customer');
                $table->unsignedBigInteger('seller_shop_id')->nullable();
                $table->unsignedBigInteger('seller_vendor_user_id')->nullable();
                $table->string('order_type', 40)->default('REPAIR_REQUEST');
                $table->string('status', 40)->default('PENDING');
                $table->string('fulfillment_mode', 30)->default('COURIER_PICKUP');
                $table->decimal('total_amount', 12, 2)->default(0);
                $table->string('item_summary', 255)->nullable();
                $table->boolean('is_b2b_vendor_order')->default(false)->index();
                $table->timestamp('placed_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();

                $table->foreign('repair_request_id')->references('id')->on('repair_requests')->cascadeOnDelete();
                $table->foreign('seller_shop_id')->references('id')->on('repair_shops')->nullOnDelete();
                $table->foreign('seller_vendor_user_id')->references('id')->on('users')->nullOnDelete();

                $table->index(['buyer_user_id', 'status']);
                $table->index(['seller_vendor_user_id', 'status']);
                $table->index(['seller_shop_id', 'is_b2b_vendor_order']);
            });
        }

        if (!Schema::hasTable('trackings')) {
            Schema::create('trackings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('order_id')->nullable()->index();
                $table->unsignedBigInteger('repair_request_id')->nullable()->index();
                $table->unsignedBigInteger('delivery_job_id')->nullable()->index();
                $table->string('tracking_code', 60)->nullable()->index();
                $table->string('stage', 50)->index();
                $table->string('status_label', 120);
                $table->string('location_text', 255)->nullable();
                $table->decimal('latitude', 10, 7)->nullable();
                $table->decimal('longitude', 10, 7)->nullable();
                $table->unsignedBigInteger('actor_user_id')->nullable();
                $table->text('notes')->nullable();
                $table->timestamp('recorded_at')->nullable()->index();
                $table->timestamps();

                $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
                $table->foreign('repair_request_id')->references('id')->on('repair_requests')->cascadeOnDelete();
                $table->foreign('delivery_job_id')->references('id')->on('delivery_jobs')->nullOnDelete();
                $table->foreign('actor_user_id')->references('id')->on('users')->nullOnDelete();
            });
        }

        if (Schema::hasTable('user_notifications')) {
            Schema::table('user_notifications', function (Blueprint $table) {
                if (!Schema::hasColumn('user_notifications', 'source_key')) {
                    $table->string('source_key', 80)->nullable()->index()->after('type');
                }
                if (!Schema::hasColumn('user_notifications', 'source_label')) {
                    $table->string('source_label', 120)->nullable()->after('source_key');
                }
                if (!Schema::hasColumn('user_notifications', 'source_entity_type')) {
                    $table->string('source_entity_type', 60)->nullable()->after('source_label');
                }
                if (!Schema::hasColumn('user_notifications', 'source_entity_id')) {
                    $table->unsignedBigInteger('source_entity_id')->nullable()->after('source_entity_type');
                }
                if (!Schema::hasColumn('user_notifications', 'order_id')) {
                    $table->unsignedBigInteger('order_id')->nullable()->index()->after('source_entity_id');
                    $table->foreign('order_id')->references('id')->on('orders')->nullOnDelete();
                }
                if (!Schema::hasColumn('user_notifications', 'tracking_id')) {
                    $table->unsignedBigInteger('tracking_id')->nullable()->index()->after('order_id');
                    $table->foreign('tracking_id')->references('id')->on('trackings')->nullOnDelete();
                }
                if (!Schema::hasColumn('user_notifications', 'meta')) {
                    $table->json('meta')->nullable()->after('action_url');
                }
                if (!Schema::hasColumn('user_notifications', 'cleared_at')) {
                    $table->timestamp('cleared_at')->nullable()->index()->after('read_at');
                }
            });
        }

        if (!Schema::hasTable('notification_mutes')) {
            Schema::create('notification_mutes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('source_key', 80);
                $table->string('source_label', 120);
                $table->timestamp('muted_until')->nullable();
                $table->timestamps();

                $table->unique(['user_id', 'source_key']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_mutes');

        if (Schema::hasTable('user_notifications')) {
            Schema::table('user_notifications', function (Blueprint $table) {
                if (Schema::hasColumn('user_notifications', 'order_id')) {
                    $table->dropForeign(['order_id']);
                }
                if (Schema::hasColumn('user_notifications', 'tracking_id')) {
                    $table->dropForeign(['tracking_id']);
                }
                foreach ([
                    'source_key',
                    'source_label',
                    'source_entity_type',
                    'source_entity_id',
                    'order_id',
                    'tracking_id',
                    'meta',
                    'cleared_at',
                ] as $col) {
                    if (Schema::hasColumn('user_notifications', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        Schema::dropIfExists('trackings');
        Schema::dropIfExists('orders');
    }
};
