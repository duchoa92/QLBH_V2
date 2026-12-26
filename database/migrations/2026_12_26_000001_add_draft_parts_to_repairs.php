<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('repairs', 'draft_parts')) {
            Schema::table('repairs', function (Blueprint $table): void {
                $table->json('draft_parts')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('repairs', 'draft_parts')) {
            Schema::table('repairs', function (Blueprint $table): void {
                $table->dropColumn('draft_parts');
            });
        }
    }
};
