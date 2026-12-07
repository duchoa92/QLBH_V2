<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            // Mã PIN đăng nhập cổng khách hàng (chỉ lưu băm). Khóa tạm khi nhập sai nhiều lần.
            $table->string('portal_pin_hash')->nullable();
            $table->unsignedSmallInteger('portal_failed_attempts')->default(0);
            $table->timestamp('portal_locked_until')->nullable();
        });

        Schema::create('promotions', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            // multiplier: nhân điểm khi tích điểm hóa đơn | redeem: chương trình đổi quà (các quà gắn vào chỉ đổi được khi chương trình đang chạy)
            $table->string('type', 16)->default('redeem');
            $table->json('config')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->string('status', 12)->default('draft')->index(); // draft | active | ended
            $table->timestamps();
        });

        Schema::create('reward_gifts', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->text('description')->nullable();
            $table->unsignedInteger('points_cost');
            $table->integer('stock')->nullable(); // null = không giới hạn
            $table->unsignedInteger('per_customer_limit')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('promotion_id')->nullable()->constrained('promotions')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('gift_redemptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('gift_id')->constrained('reward_gifts')->cascadeOnDelete();
            $table->unsignedInteger('points');
            $table->string('code', 12)->unique();
            // reserved: khách đã giữ quà (điểm chưa trừ) | fulfilled: đã nhận tại quầy, điểm đã trừ | cancelled | expired
            $table->string('status', 12)->default('reserved')->index();
            $table->string('channel', 8)->default('lan');
            $table->timestamp('reserved_at');
            $table->timestamp('expires_at');
            $table->timestamp('fulfilled_at')->nullable();
            $table->foreignId('fulfilled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('verify_method', 16)->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason')->nullable();
            $table->timestamps();
            $table->index(['customer_id', 'status']);
        });

        Schema::create('portal_registrations', function (Blueprint $table): void {
            $table->id();
            $table->string('full_name');
            $table->string('phone')->index();
            $table->date('birthday')->nullable();
            $table->string('pin_hash');
            $table->json('descriptors')->nullable();
            $table->json('photo_paths')->nullable(); // ảnh trên đĩa riêng tư, chỉ nhân viên đã đăng nhập xem được để đối chiếu
            $table->string('engine', 16)->nullable();
            $table->timestamp('consented_at')->nullable();
            $table->string('status', 12)->default('pending')->index(); // pending | approved | rejected
            $table->foreignId('matched_customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('reject_reason')->nullable();
            $table->string('channel', 8)->default('lan');
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('portal_access_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('channel', 8)->default('lan');
            $table->string('ip', 45)->nullable()->index();
            $table->string('user_agent', 255)->nullable();
            $table->string('action', 32)->index();
            $table->string('result', 16);
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_access_logs');
        Schema::dropIfExists('portal_registrations');
        Schema::dropIfExists('gift_redemptions');
        Schema::dropIfExists('reward_gifts');
        Schema::dropIfExists('promotions');
        Schema::table('customers', function (Blueprint $table): void {
            $table->dropColumn(['portal_pin_hash', 'portal_failed_attempts', 'portal_locked_until']);
        });
    }
};
