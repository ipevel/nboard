<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\TelegramNotifyService;
use Illuminate\Console\Command;

class SendTelegramRemind extends Command
{
    protected $signature = 'send:telegramRemind
                            {--user= : 仅处理指定用户ID}
                            {--chunk-size=500 : 每批处理的用户数量}
                            {--dry-run : 仅统计，不实际发送}';

    protected $description = '发送 Telegram 到期/流量提醒';

    public function handle(): int
    {
        $service = new TelegramNotifyService();
        $chunkSize = max(100, min(2000, (int) $this->option('chunk-size')));
        $userId = $this->option('user');
        $dryRun = (bool) $this->option('dry-run');

        $stats = ['users' => 0, 'expire' => 0, 'traffic' => 0, 'errors' => 0];

        $query = User::query()
            ->whereNotNull('telegram_id')
            ->where('telegram_id', '!=', 0)
            ->where('banned', false)
            ->where(function ($q) {
                $q->where('remind_expire', true)->orWhere('remind_traffic', true);
            })
            ->when($userId, fn ($q) => $q->where('id', (int) $userId));

        $query->chunkById($chunkSize, function ($users) use ($service, $dryRun, &$stats) {
            foreach ($users as $user) {
                $stats['users']++;
                try {
                    if ($dryRun) {
                        if ($user->remind_expire && $service->shouldSendExpireRemind($user)) {
                            $stats['expire']++;
                        }
                        if ($user->remind_traffic && $service->shouldSendTrafficRemind($user)) {
                            $stats['traffic']++;
                        }
                        continue;
                    }
                    $sent = $service->sendRemindForUser($user);
                    $stats['expire'] += $sent['expire'];
                    $stats['traffic'] += $sent['traffic'];
                } catch (\Throwable $e) {
                    $stats['errors']++;
                    report($e);
                }
            }
        });

        $this->table(['项目', '值'], [
            ['扫描用户数', $stats['users']],
            ['到期提醒', $stats['expire']],
            ['流量提醒', $stats['traffic']],
            ['异常', $stats['errors']],
            ['模式', $dryRun ? '仅统计' : '实际发送'],
        ]);

        return 0;
    }
}
