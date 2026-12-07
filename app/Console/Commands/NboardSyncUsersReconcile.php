<?php

namespace App\Console\Commands;

use App\Models\Server;
use App\Services\NodeSyncService;
use App\Services\ServerService;
use Illuminate\Console\Command;

class NboardSyncUsersReconcile extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'nboard:sync-users-reconcile';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '节点用户全量对账任务';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        $success = 0;
        $failed = 0;

        $servers = Server::where('show', true)
            ->where('enabled', true)
            ->get();

        foreach ($servers as $server) {
            if (!NodeSyncService::isNodeOnline($server->id)) {
                continue;
            }
            try {
                $users = ServerService::getAvailableUsers($server)->toArray();
                NodeSyncService::push($server->id, 'sync.users', ['users' => $users]);
                $success++;
            } catch (\Throwable $e) {
                $failed++;
                $this->error(sprintf('节点 %s(%d) 同步失败: %s', $server->name, $server->id, $e->getMessage()));
            }
        }

        $this->info(sprintf('节点用户对账完成：成功 %d 个，失败 %d 个', $success, $failed));
    }
}
