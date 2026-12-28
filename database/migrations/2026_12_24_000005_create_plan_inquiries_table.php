<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('v2_plan_inquiries')) {
            return;
        }

        Schema::create('v2_plan_inquiries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->comment('用户ID');
            $table->unsignedBigInteger('plan_id')->comment('套餐ID');
            $table->string('plan_name', 128)->default('')->comment('套餐名称');
            $table->string('email', 128)->default('')->comment('用户邮箱');
            $table->unsignedInteger('created_at')->comment('时间戳');

            $table->index('user_id', 'idx_plan_inquiries_user');
            $table->index('plan_id', 'idx_plan_inquiries_plan');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_plan_inquiries');
    }
};
