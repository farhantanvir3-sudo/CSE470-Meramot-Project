<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('vendor_profiles')) {
            Schema::table('vendor_profiles', function (Blueprint $table) {
                if (!Schema::hasColumn('vendor_profiles', 'sms_lead_subscription_expires_at')) {
                    $table->timestamp('sms_lead_subscription_expires_at')->nullable();
                }
                if (!Schema::hasColumn('vendor_profiles', 'sms_lead_plan_code')) {
                    $table->string('sms_lead_plan_code', 60)->nullable();
                }
            });
        }

        if (!Schema::hasTable('vendor_subscription_requests')) {
            Schema::create('vendor_subscription_requests', function (Blueprint $table) {
                $table->id();
                $table->foreignId('vendor_profile_id')->constrained('vendor_profiles')->cascadeOnDelete();
                $table->string('plan_code', 60)->default('SMS_LEAD_PRO_MONTHLY');
                $table->decimal('amount_bdt', 10, 2)->default(499.00);
                $table->integer('duration_days')->default(30);
                $table->string('payment_channel', 32)->default('BKASH_MANUAL');
                $table->string('merchant_number', 32)->nullable();
                $table->string('sender_phone', 32)->nullable();
                $table->string('transaction_id', 80)->nullable()->index();
                $table->string('status', 24)->default('PENDING')->index();
                $table->timestamp('starts_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->foreignId('reviewed_by_admin_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->text('admin_note')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_subscription_requests');

        if (Schema::hasTable('vendor_profiles')) {
            Schema::table('vendor_profiles', function (Blueprint $table) {
                $cols = [];
                if (Schema::hasColumn('vendor_profiles', 'sms_lead_subscription_expires_at')) {
                    $cols[] = 'sms_lead_subscription_expires_at';
                }
                if (Schema::hasColumn('vendor_profiles', 'sms_lead_plan_code')) {
                    $cols[] = 'sms_lead_plan_code';
                }
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
