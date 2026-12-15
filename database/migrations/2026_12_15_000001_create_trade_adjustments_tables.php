<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('trade_adjustments', function (Blueprint $table): void {
            $table->id();
            $table->string('code')->unique();
            $table->string('kind', 32)->index();
            $table->string('party_type', 20)->nullable();
            $table->unsignedBigInteger('party_id')->nullable();
            $table->string('party_name')->nullable();
            $table->string('status', 20)->default('open')->index();
            $table->decimal('total_amount', 18, 2)->default(0);
            $table->decimal('settled_amount', 18, 2)->default(0);
            $table->date('due_date')->nullable();
            $table->text('note')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->index(['party_type', 'party_id']);
        });

        Schema::create('trade_adjustment_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('trade_adjustment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->decimal('unit_amount', 18, 2)->default(0);
            $table->decimal('line_amount', 18, 2)->default(0);
            $table->string('serial_number')->nullable();
            $table->timestamps();
        });

        Schema::create('trade_adjustment_settlements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('trade_adjustment_id')->constrained()->cascadeOnDelete();
            $table->string('method', 20); // cash, bank, product, debt
            $table->decimal('amount', 18, 2);
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('quantity')->nullable();
            $table->text('note')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trade_adjustment_settlements');
        Schema::dropIfExists('trade_adjustment_items');
        Schema::dropIfExists('trade_adjustments');
    }
};
