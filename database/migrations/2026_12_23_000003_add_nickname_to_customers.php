<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Biệt hiệu / thông tin gợi nhớ của khách: hiện trong phần mềm, không in lên hóa đơn. */
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            if (! Schema::hasColumn('customers', 'nickname')) {
                $table->string('nickname', 100)->nullable()->after('full_name');
            }
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            if (Schema::hasColumn('customers', 'nickname')) {
                $table->dropColumn('nickname');
            }
        });
    }
};
