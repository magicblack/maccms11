<?php

declare(strict_types=1);

namespace app\common\service\audit;

use InvalidArgumentException;
use think\facade\Db;

/**
 * `php think audit:prune` 的业务逻辑（阶段 17「监控与安全」计划任务包
 * 17A，取舍 1/8）。
 *
 * **`--days` 下限是 {@see MIN_DAYS}（180），不是 0**：取舍 8「保留期下限
 * 不可为 0，且审计日志的保留期下限显著高于访问日志」——本仓库其它
 * `xxx:prune` 命令里已有的最高下限是 `StatPruneService::MIN_DAYS`（1，见
 * 该类文档「取舍 7」），本类的下限（180）比它高出两个数量级，理由是
 * 审计是给事后追责用的，保留窗口太短等于追责时什么都没有；`--days=0`
 * 与负数、超上界同一处理方式——一律拒绝，返回非 0 退出码，不删除任何行
 * （同 `StatPruneService` 既定写法，见该类文档）。
 *
 * **清理动作本身要写一条审计记录**（取舍 1）：`prune()` 成功删除后，
 * 立即往 `admin_audit` 表本身追加一条 `action=audit:prune` 的记录，
 * 管理员身份用固定的系统标识（`admin_id=0`/`admin_username='system'`）——
 * 本命令走 CLI/scheduler，没有真实的 HTTP 请求上下文可供
 * `AdminAuditRecorder` 复用，这条记录直接由本类写入，不经过中间件。
 *
 * 这条自留的清理记录本身也会随着保留期滚动被后续某一次 `prune()` 删掉
 * （它的 `created_at` 一旦早于新的阈值就和其它行一视同仁）——这是保留期
 * 语义的自然结果，不是 bug：审计链条上任何一条记录，包括记录"清理动作
 * 发生过"这件事本身，都不例外于同一条保留策略。
 */
final class AdminAuditPruneService
{
    public const DEFAULT_DAYS = 365;
    public const MIN_DAYS     = 180;
    public const MAX_DAYS     = 3650;

    /** @throws InvalidArgumentException 保留天数越界（见类文档：下限 180，不是 0） */
    public function prune(int $days): int
    {
        if ($days < self::MIN_DAYS || $days > self::MAX_DAYS) {
            throw new InvalidArgumentException(sprintf(
                '--days 必须是 %d-%d 之间的整数（取舍 8：审计日志保留期下限不可为 0，且显著高于访问日志）',
                self::MIN_DAYS,
                self::MAX_DAYS,
            ));
        }

        $threshold = date('Y-m-d H:i:s', time() - $days * 86400);

        $deleted = Db::name('admin_audit')->where('created_at', '<', $threshold)->delete();

        Db::name('admin_audit')->insert([
            'admin_id'        => 0,
            'admin_username'  => 'system',
            'action'          => 'audit:prune',
            'target_mid'      => null,
            'target_rid'      => null,
            'target_resource' => 'admin_audit',
            'target_id'       => null,
            'request_summary' => json_encode(['days' => $days, 'deleted' => $deleted], JSON_UNESCAPED_UNICODE),
            'success'         => 1,
            'error_code'      => null,
            'ip_truncated'    => '',
            'ua_category'     => 'unknown',
            'created_at'      => date('Y-m-d H:i:s'),
        ]);

        return $deleted;
    }
}
