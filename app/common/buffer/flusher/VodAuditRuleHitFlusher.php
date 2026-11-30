<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

use app\common\buffer\FlusherInterface;
use think\facade\Db;

/**
 * 审核规则命中记录刷写（阶段 17「监控与安全」计划任务包 17F）。
 *
 * `vod_audit_rule_hit` 是逐条追加的日志表，不是累加计数，与
 * `search_query_log`/`user_access_log`/`open_app_log` 同一模型（借道既有
 * counter 哈希）：把一次命中的全部维度编码进 `member`，`field` 固定用
 * `count` 记这个维度组合在本次刷写窗口内出现了多少次，刷写时按次数展开
 * 成对应行数 `INSERT`（不是 upsert，每一次命中都是独立一行）。写入端见
 * `VodAuditRuleHitService::record()`。
 *
 * **member 编码**：`"<rule_id>|<vod_id>|<action>|<base64(rule_name)>|
 * <base64(vod_name)>|<base64(remark)>"`。`rule_id`/`vod_id`/`action` 恒为
 * 数字，不可能出现 `|`；`rule_name`/`vod_name`/`remark` 都是自由文本
 * （规则名/影片名可含任意字符，`remark` 甚至可能是规则自带的驳回文案），
 * 三者全部 base64 编码——与 `UserAccessLogFlusher` 处理单个自由文本字段的
 * 做法一致，只是这里有三个自由文本字段，直接全部编码比"挑一个放最后 +
 * 限制 explode 段数"（`SearchQueryLogFlusher` 的做法，只适用于恰好只有
 * 一个自由文本字段的场景）更简单也更不容易在字段顺序调整时踩坑。
 *
 * `created_at` 写的是刷写发生的时刻，不是真实命中发生的时刻——同
 * `search_query_log`/`user_access_log` 已知的 `CounterBuffer` hIncrBy
 * 计数模型偏差，最大偏差约等于 `config.buffer.interval`（默认 60 秒）
 * 加队列排队延迟。
 */
final class VodAuditRuleHitFlusher implements FlusherInterface
{
    public function name(): string
    {
        return 'vod_audit_rule_hit';
    }

    public function upsertChunk(array $rows): void
    {
        $now  = date('Y-m-d H:i:s');
        $data = [];

        foreach ($rows as $member => $fields) {
            $count = (int) ($fields['count'] ?? 0);
            if ($count <= 0) {
                continue;
            }

            $parts = explode('|', (string) $member, 6);
            if (count($parts) !== 6) {
                // 不认识的 member 格式（理论不可达，只有本类自己会生成
                // member）：防御性丢弃，不落脏数据、不中断整个 chunk。
                continue;
            }

            [$ruleIdRaw, $vodIdRaw, $actionRaw, $ruleNameEncoded, $vodNameEncoded, $remarkEncoded] = $parts;

            $ruleName = base64_decode($ruleNameEncoded, true);
            $vodName  = base64_decode($vodNameEncoded, true);
            $remark   = base64_decode($remarkEncoded, true);

            $row = [
                'rule_id'    => (int) $ruleIdRaw,
                'rule_name'  => mb_substr(is_string($ruleName) ? $ruleName : '', 0, 100),
                'action'     => (int) $actionRaw,
                'vod_id'     => (int) $vodIdRaw,
                'vod_name'   => mb_substr(is_string($vodName) ? $vodName : '', 0, 255),
                'remark'     => mb_substr(is_string($remark) ? $remark : '', 0, 255),
                'created_at' => $now,
            ];

            for ($i = 0; $i < $count; $i++) {
                $data[] = $row;
            }
        }

        if ($data === []) {
            return;
        }

        Db::name('vod_audit_rule_hit')->insertAll($data);
    }
}
