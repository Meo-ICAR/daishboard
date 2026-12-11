<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('dashboard_widgets') && ! Schema::hasColumn('dashboard_widgets', 'legend')) {
            Schema::table('dashboard_widgets', function (Blueprint $table): void {
                $table->text('legend')->nullable()->after('query');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('dashboard_widgets', 'legend')) {
            Schema::table('dashboard_widgets', function (Blueprint $table): void {
                $table->dropColumn('legend');
            });
        }
    }
};
