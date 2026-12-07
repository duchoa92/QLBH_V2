<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Thiết bị đã truy cập cổng khách hàng (nhận biết bằng mã ngẫu nhiên lưu trên chính thiết bị, không phải vân tay trình duyệt).
        Schema::create('portal_devices', function (Blueprint $table): void {
            $table->id();
            $table->string('device_id', 40)->unique();
            $table->string('channel', 8)->default('lan');
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->json('info')->nullable();
            $table->unsignedInteger('visits')->default(1);
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at')->index();
        });

        Schema::table('portal_access_logs', function (Blueprint $table): void {
            $table->string('device_id', 40)->nullable()->index();
        });

        Schema::table('promotions', function (Blueprint $table): void {
            $table->text('description')->nullable();            // nội dung hiển thị cho khách
            $table->boolean('show_on_portal')->default(true);   // có thông báo trên cổng khách hàng hay không
        });
    }

    public function down(): void
    {
        Schema::table('promotions', function (Blueprint $table): void {
            $table->dropColumn(['description', 'show_on_portal']);
        });
        Schema::table('portal_access_logs', function (Blueprint $table): void {
            $table->dropColumn('device_id');
        });
        Schema::dropIfExists('portal_devices');
    }
};
