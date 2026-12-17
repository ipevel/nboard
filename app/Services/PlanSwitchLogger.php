<?php

namespace App\Services;

use App\Models\Plan;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * 套餐变更审计：记录谁在什么时间把哪个用户的套餐从 A 改为 B，
 * 并保存变更前后的流量、到期时间快照，便于后续随时核对。
 */
class PlanSwitchLogger
{
    public const SOURCE_TELEGRAM = 'telegram';
    public const SOURCE_ADMIN = 'admin';
    public const SOURCE_ORDER = 'order';
    public const SOURCE_OTHER = 'other';

    public function snapshot(User $user): array
    {
        return [
            'u' => (int) $user->u,
            'd' => (int) $user->d,
            'transfer_enable' => (int) $user->transfer_enable,
            'expired_at' => $user->expired_at === null ? null : (int) $user->expired_at,
        ];
    }

    public function record(
        User $user,
        ?int $fromPlanId,
        ?int $toPlanId,
        string $source,
        ?int $operatorId,
        array $before,
        array $after
    ): void {
        $from = $fromPlanId ? Plan::find($fromPlanId) : null;
        $to = $toPlanId ? Plan::find($toPlanId) : null;

        DB::table('v2_plan_switch_logs')->insert([
            'user_id' => $user->id,
            'from_plan_id' => $fromPlanId,
            'to_plan_id' => $toPlanId,
            'source' => $source,
            'operator_id' => $operatorId,
            'from_plan_name' => $from?->name,
            'to_plan_name' => $to?->name,
            'before_u' => $before['u'] ?? 0,
            'before_d' => $before['d'] ?? 0,
            'before_transfer_enable' => $before['transfer_enable'] ?? 0,
            'before_expired_at' => $before['expired_at'] ?? null,
            'after_u' => $after['u'] ?? 0,
            'after_d' => $after['d'] ?? 0,
            'after_transfer_enable' => $after['transfer_enable'] ?? 0,
            'after_expired_at' => $after['expired_at'] ?? null,
            'created_at' => time(),
        ]);
    }
}
