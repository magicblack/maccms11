<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\buffer\CounterBuffer;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use think\facade\Db;

/**
 * 影片自动审核规则命中的可观测性（阶段 17「监控与安全」计划任务包 17F
 * 「审核规则命中可观测性」，补足 `VodAuditRuleService`/`VodAuditService`
 * 已交付的规则引擎，不重做匹配逻辑本身）。
 *
 * 写入端 `record()` 由 `VodService::save()` 在命中规则时调用，member 编码
 * 见 `VodAuditRuleHitFlusher` 类文档；读取端 `hitsForRule()`/`listHits()`
 * 直接查 `vod_audit_rule_hit`（异步缓冲刷写落库后的数据），不做任何即席
 * 重算。
 */
final class VodAuditRuleHitService
{
    /** `GET /admin/vod-audit-rules/:id/hits` 未显式传 limit 时的默认样本数。 */
    private const DEFAULT_SAMPLE_LIMIT = 20;

    public function __construct(private readonly CounterBuffer $counterBuffer)
    {
    }

    public function record(int $ruleId, string $ruleName, int $action, int $vodId, string $vodName, string $remark): void
    {
        $member = sprintf(
            '%d|%d|%d|%s|%s|%s',
            $ruleId,
            $vodId,
            $action,
            base64_encode($ruleName),
            base64_encode($vodName),
            base64_encode($remark),
        );

        $this->counterBuffer->incr('vod_audit_rule_hit', $member, 'count', 1);
    }

    /**
     * `GET /admin/vod-audit-rules/:id/hits`：某一条规则的命中次数（对
     * `vod_audit_rule_hit` 按 `rule_id` `COUNT(*)`，不额外维护计数列，见
     * 迁移文件类文档「为什么新建表」）与最近命中样本（按 `id DESC` 取前
     * `$limit` 条）。规则不存在时 404——与其它 `:id` 子资源端点同一口径。
     *
     * @return array{hits: int, samples: array<int, array<string, mixed>>}
     */
    public function hitsForRule(int $ruleId, ?int $limit = null): array
    {
        if (Db::name('vod_audit_rule')->where('id', $ruleId)->count() === 0) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $limit = $limit ?? self::DEFAULT_SAMPLE_LIMIT;

        $query = Db::name('vod_audit_rule_hit')->where('rule_id', $ruleId);

        $hits = (clone $query)->count();

        $rows = $query->order('id', 'desc')->limit($limit)->select()->toArray();

        return ['hits' => $hits, 'samples' => array_map($this->format(...), $rows)];
    }

    /**
     * `GET /admin/audit-hits`：跨规则的命中记录分页列表，可选按 `rule_id` 过滤。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function listHits(int $page, int $perPage, ?int $ruleId): array
    {
        $query = Db::name('vod_audit_rule_hit');
        if ($ruleId !== null) {
            $query = $query->where('rule_id', $ruleId);
        }
        $query = $query->order('id', 'desc');

        $total = (clone $query)->count();
        $rows  = $query->page($page, $perPage)->select()->toArray();

        return ['items' => array_map($this->format(...), $rows), 'total' => $total];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function format(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'rule_id'    => (int) $row['rule_id'],
            'rule_name'  => (string) $row['rule_name'],
            'action'     => (int) $row['action'],
            'vod_id'     => (int) $row['vod_id'],
            'vod_name'   => (string) $row['vod_name'],
            'remark'     => (string) $row['remark'],
            'created_at' => $row['created_at'],
        ];
    }
}
