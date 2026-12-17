<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('v2_user', 'telegram_daily_report')) {
            Schema::table('v2_user', function (Blueprint $table) {
                $table->boolean('telegram_daily_report')->default(true)->after('telegram_id')->comment('Telegram 每日流量日报');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('v2_user', 'telegram_daily_report')) {
            Schema::table('v2_user', function (Blueprint $table) {
                $table->dropColumn('telegram_daily_report');
            });
        }
    }
};
