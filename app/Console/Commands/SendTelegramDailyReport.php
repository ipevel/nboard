<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\TelegramNotifyService;
use Illuminate\Console\Command;

class SendTelegramDailyReport extends Command
{
    protected $signature = 'send:telegramDailyReport
                            {--user= : 仅处理指定用户ID}
                            {--date= : 指定日报日期（Y-m-d），默认昨天}
                            {--chunk-size=500 : 每批处理的用户数量}
                            {--dry-run : 仅统计，不实际发送}';

    protected $description = '发送 Telegram 每日流量日报';

    public function handle(): int
    {
        $service = new TelegramNotifyService();
        $chunkSize = max(100, min(2000, (int) $this->option('chunk-size')));
        $userId = $this->option('user');
        $dryRun = (bool) $this->option('dry-run');
        $dateOption = $this->option('date');
        $statDate = $dateOption ? strtotime($dateOption) : null;

        $stats = ['users' => 0, 'sent' => 0, 'errors' => 0];

        $query = User::query()
            ->whereNotNull('telegram_id')
            ->where('telegram_id', '!=', 0)
            ->where('banned', false)
            ->where('telegram_daily_report', true)
            ->when($userId, fn ($q) => $q->where('id', (int) $userId));

        $query->chunkById($chunkSize, function ($users) use ($service, $dryRun, $statDate, &$stats) {
            foreach ($users as $user) {
                $stats['users']++;
                try {
                    if ($dryRun) {
                        if ($user->telegram_id && $user->telegram_daily_report) {
                            $stats['sent']++;
                        }
                        continue;
                    }
                    if ($service->sendDailyReportForUser($user, $statDate)) {
                        $stats['sent']++;
                    }
                } catch (\Exception $e) {
                    $stats['errors']++;
                    report($e);
                }
            }
        });

        $this->table(['项目', '值'], [
            ['符合条件用户', $stats['users']],
            ['生成/发送日报', $stats['sent']],
            ['失败', $stats['errors']],
            ['模式', $dryRun ? 'dry-run' : '正式'],
        ]);

        return 0;
    }
}
