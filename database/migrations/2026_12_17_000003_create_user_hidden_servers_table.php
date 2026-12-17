<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('v2_user_hidden_servers')) {
            return;
        }

        Schema::create('v2_user_hidden_servers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->comment('用户ID');
            $table->unsignedBigInteger('server_id')->comment('节点ID');
            $table->unsignedInteger('created_at')->comment('隐藏时间戳');

            $table->unique(['user_id', 'server_id'], 'uniq_user_hidden_server');
            $table->index('user_id', 'idx_user_hidden_servers_user');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_user_hidden_servers');
    }
};
