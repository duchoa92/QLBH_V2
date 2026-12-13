<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sale_histories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sale_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('customer_id')->nullable()->index();
            $table->string('action', 20);
            $table->string('reason', 500)->nullable();
            $table->json('changes')->nullable();
            $table->decimal('old_total', 15, 2)->default(0);
            $table->decimal('new_total', 15, 2)->default(0);
            $table->decimal('old_debt', 15, 2)->default(0);
            $table->decimal('new_debt', 15, 2)->default(0);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_histories');
    }
};
