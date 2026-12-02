<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sales_goals') && ! Schema::hasColumn('sales_goals', 'achieved_notified_at')) {
            Schema::table('sales_goals', function (Blueprint $table) {
                $table->timestamp('achieved_notified_at')->nullable()->after('notes');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('sales_goals') && Schema::hasColumn('sales_goals', 'achieved_notified_at')) {
            Schema::table('sales_goals', function (Blueprint $table) {
                $table->dropColumn('achieved_notified_at');
            });
        }
    }
};
