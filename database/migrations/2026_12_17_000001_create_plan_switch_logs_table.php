<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('v2_plan_switch_logs')) {
            return;
        }

        Schema::create('v2_plan_switch_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->comment('用户ID');
            $table->unsignedBigInteger('from_plan_id')->comment('原套餐ID');
            $table->unsignedBigInteger('to_plan_id')->comment('新套餐ID');
            $table->unsignedInteger('created_at')->comment('切换时间戳');

            $table->index(['user_id', 'created_at'], 'idx_plan_switch_user_time');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_plan_switch_logs');
    }
};
