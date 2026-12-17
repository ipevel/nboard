<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('v2_plan_switch_logs')) {
            return;
        }

        Schema::table('v2_plan_switch_logs', function (Blueprint $table) {
            if (!Schema::hasColumn('v2_plan_switch_logs', 'source')) {
                $table->string('source', 20)->default('telegram')->after('to_plan_id')->comment('来源: telegram/admin/other');
            }
            if (!Schema::hasColumn('v2_plan_switch_logs', 'operator_id')) {
                $table->unsignedBigInteger('operator_id')->nullable()->after('source')->comment('操作者ID(管理员ID或TG chat_id)');
            }
            if (!Schema::hasColumn('v2_plan_switch_logs', 'from_plan_name')) {
                $table->string('from_plan_name', 128)->nullable()->after('operator_id')->comment('原套餐名称');
            }
            if (!Schema::hasColumn('v2_plan_switch_logs', 'to_plan_name')) {
                $table->string('to_plan_name', 128)->nullable()->after('from_plan_name')->comment('新套餐名称');
            }
            if (!Schema::hasColumn('v2_plan_switch_logs', 'before_u')) {
                $table->unsignedBigInteger('before_u')->default(0)->comment('修改前上传');
                $table->unsignedBigInteger('before_d')->default(0)->comment('修改前下载');
                $table->unsignedBigInteger('before_transfer_enable')->default(0)->comment('修改前总流量');
                $table->unsignedInteger('before_expired_at')->nullable()->comment('修改前到期时间');
            }
            if (!Schema::hasColumn('v2_plan_switch_logs', 'after_u')) {
                $table->unsignedBigInteger('after_u')->default(0)->comment('修改后上传');
                $table->unsignedBigInteger('after_d')->default(0)->comment('修改后下载');
                $table->unsignedBigInteger('after_transfer_enable')->default(0)->comment('修改后总流量');
                $table->unsignedInteger('after_expired_at')->nullable()->comment('修改后到期时间');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('v2_plan_switch_logs')) {
            return;
        }

        Schema::table('v2_plan_switch_logs', function (Blueprint $table) {
            foreach ([
                'source', 'operator_id', 'from_plan_name', 'to_plan_name',
                'before_u', 'before_d', 'before_transfer_enable', 'before_expired_at',
                'after_u', 'after_d', 'after_transfer_enable', 'after_expired_at',
            ] as $col) {
                if (Schema::hasColumn('v2_plan_switch_logs', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
