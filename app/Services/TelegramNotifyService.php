<?php

namespace App\Services;

use App\Jobs\SendTelegramJob;
use App\Models\User;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class TelegramNotifyService
{
    /**
     * 到期/流量提醒：返回 [expire => 是否发送, traffic => 是否发送]
     */
    public function sendRemindForUser(User $user): array
    {
        $result = ['expire' => 0, 'traffic' => 0];
        if (!$user->telegram_id) {
            return $result;
        }

        if ($user->remind_expire && $this->shouldSendExpireRemind($user)) {
            $key = CacheKey::get('LAST_SEND_TG_REMIND_EXPIRE', $user->id);
            if (!Cache::get($key)) {
                $hours = max(1, (int) ceil(($user->expired_at - time()) / 3600));
                $expires = date('Y-m-d H:i', $user->expired_at);
                $text = "⏰ 到期提醒\n\n"
                    . "您的套餐将于 {$expires} 到期（约 {$hours} 小时后）。\n"
                    . "请及时续费，避免影响使用。\n\n"
                    . "发送 /traffic 查看账号与流量";

                SendTelegramJob::dispatch((int) $user->telegram_id, $text);
                Cache::put($key, 1, 86400);
                $result['expire'] = 1;
            }
        }

        if ($user->remind_traffic && $this->shouldSendTrafficRemind($user)) {
            $key = CacheKey::get('LAST_SEND_TG_REMIND_TRAFFIC', $user->id);
            if (!Cache::get($key)) {
                $used = $user->u + $user->d;
                $percent = $user->transfer_enable > 0
                    ? round($used / $user->transfer_enable * 100, 2)
                    : 0;
                $remaining = max(0, $user->transfer_enable - $used);
                $text = "📡 流量提醒\n\n"
                    . "当前周期已用 {$this->gb($used)}GB / {$this->gb($user->transfer_enable)}GB（{$percent}%）。\n"
                    . "剩余 {$this->gb($remaining)}GB。\n\n"
                    . "发送 /traffic 查看账号与流量";

                SendTelegramJob::dispatch((int) $user->telegram_id, $text);
                Cache::put($key, 1, 86400);
                $result['traffic'] = 1;
            }
        }

        return $result;
    }

    public function shouldSendExpireRemind(User $user): bool
    {
        if (!$user->expired_at) {
            return false;
        }
        $now = time();
        return ($user->expired_at - 86400) < $now && $user->expired_at > $now;
    }

    public function shouldSendTrafficRemind(User $user): bool
    {
        if ($user->transfer_enable <= 0) {
            return false;
        }
        $used = $user->u + $user->d;
        if ($used <= 0) {
            return false;
        }
        $ratio = $used / $user->transfer_enable;
        return $ratio >= 0.8 && $ratio < 1;
    }

    /**
     * 每日流量日报：昨天用量 + 本月累计 + 当前周期
     */
    public function sendDailyReportForUser(User $user, ?int $statDate = null): bool
    {
        if (!$user->telegram_id || !$user->telegram_daily_report) {
            return false;
        }

        $statDate ??= strtotime(date('Y-m-d', strtotime('-1 day')));
        $monthStart = strtotime(date('Y-m-01'));

        $baseQuery = DB::table('v2_stat_user')
            ->where('user_id', $user->id)
            ->where('record_type', 'd');

        $yesterdayUsed = (int) (clone $baseQuery)
            ->where('record_at', $statDate)
            ->sum(DB::raw('u + d'));
        $monthUsed = (int) (clone $baseQuery)
            ->where('record_at', '>=', $monthStart)
            ->sum(DB::raw('u + d'));

        $cycleUsed = $user->u + $user->d;
        $percent = $user->transfer_enable > 0
            ? round($cycleUsed / $user->transfer_enable * 100, 2)
            : 0;
        $remaining = max(0, $user->transfer_enable - $cycleUsed);
        $expireText = $user->expired_at
            ? date('Y-m-d H:i', $user->expired_at)
            : '长期有效';

        $dateLabel = date('m-d', $statDate);
        $text = "📊 每日流量日报（{$dateLabel}）\n\n"
            . "昨日用量：{$this->gb($yesterdayUsed)}GB\n"
            . "本月累计：{$this->gb($monthUsed)}GB\n"
            . "当前周期：{$this->gb($cycleUsed)}GB / {$this->gb($user->transfer_enable)}GB（{$percent}%）\n"
            . "剩余流量：{$this->gb($remaining)}GB\n"
            . "到期时间：{$expireText}\n\n"
            . "发送 /traffic 查看账号与流量";

        SendTelegramJob::dispatch((int) $user->telegram_id, $text);
        return true;
    }

    private function gb(float $bytes): string
    {
        return number_format(Helper::transferToGB($bytes), 2, '.', '');
    }
}
