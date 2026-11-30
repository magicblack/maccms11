<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

use app\common\buffer\FlusherInterface;
use think\facade\Db;

/**
 * 埋点页面浏览明细刷写（阶段 16「AI 与数据分析」计划任务包 16A）。
 *
 * 与 `SearchQueryLogFlusher`/`OpenAppLogFlusher`/`PaymentCallbackLogFlusher`
 * 同一模型：`stat_pv` 是逐条追加的日志表，不是累加计数，借道既有 counter
 * 哈希——把一次浏览的全部维度编码进 `member`，`field` 固定用 `count` 记
 * 这个维度组合在本次刷写窗口内出现了多少次，刷写时按次数展开成对应行数
 * `INSERT`。
 *
 * **member 编码**（4 段，`|` 分隔，`explode('|', $member, 4)` 限制段数）：
 * `"<session_id>|<event_time微秒时间戳>|<base64(route)>|<base64(content_ref)>"`。
 * `session_id` 是 `SessionIdGenerator` 生成的定长十六进制串、`event_time`
 * 恒为数字，两者不可能出现 `|`；`route`/`content_ref` 是前台自由传入的
 * 字符串，理论上可能包含任意字符（含 `|`），各自单独 base64 编码，同
 * `PaymentCallbackLogFlusher` 对 `raw_body` 的处理方式。
 *
 * `created_at` 写的是事件发生时刻（编码进 member 的微秒时间戳，同
 * `PaymentCallbackLogFlusher` 的做法），不是刷写时刻——埋点分析对时间线
 * 准确性的要求比一般点击计数更高。
 *
 * ：可选第 5 段 `base64(json)`（{@see StatMemberExt}）带 v10 列 `visitor_id`/`user_id`/`type_id`/`referer_host`，
 * 调用方显式给了上一页时另带 `prev_path`；没有第 5 段的旧 member 这些列取默认值。`prev_path` 没显式给时按同会话上一条浏览补：
 * 本批内同会话按事件时刻排序，每会话第一条取库里该会话最新一行的路由（之前的刷写窗口已经落库的那条）。`BufferFlushService`
 * 按 member 字符串排序切块，`session_id` 是公共前缀，同会话的浏览按时间先后落在同一块或相邻的先后两块，先落库的块先被查到。
 */
final class StatPvFlusher implements FlusherInterface
{
    /** 防御性长度上限：`stat_pv.route`/`stat_pv.content_ref` 列宽度，见迁移。 */
    private const ROUTE_MAX_LEN       = 255;
    private const CONTENT_REF_MAX_LEN = 100;

    public function name(): string
    {
        return 'stat_pv';
    }

    public function upsertChunk(array $rows): void
    {
        /** @var array<int, array{time: float, prev: string|null, row: array<string, int|string>}> $data */
        $data = [];

        foreach ($rows as $member => $fields) {
            $count = (int) ($fields['count'] ?? 0);
            if ($count <= 0) {
                continue;
            }

            $parts = explode('|', (string) $member, 5);
            if (count($parts) < 4) {
                // 不认识的 member 格式（理论不可达，只有本类自己会生成
                // member）：防御性丢弃，不落脏数据、不中断整个 chunk。
                continue;
            }

            [$sessionId, $eventTimeRaw, $routeEncoded, $contentRefEncoded] = $parts;
            $ext                                                           = StatMemberExt::decode($parts[4] ?? null);

            $route = base64_decode($routeEncoded, true);
            $route = is_string($route) ? $route : '';

            $contentRef = base64_decode($contentRefEncoded, true);
            $contentRef = is_string($contentRef) ? $contentRef : '';

            $eventTime = (float) $eventTimeRaw;
            $createdAt = $eventTime > 0
                ? date('Y-m-d H:i:s', (int) floor($eventTime))
                : date('Y-m-d H:i:s');

            $row = [
                'session_id'   => mb_substr($sessionId, 0, 32),
                'route'        => mb_substr($route, 0, self::ROUTE_MAX_LEN),
                'content_ref'  => mb_substr($contentRef, 0, self::CONTENT_REF_MAX_LEN),
                'created_at'   => $createdAt,
                'visitor_id'   => StatMemberExt::str($ext, 'visitor_id', 64),
                'user_id'      => StatMemberExt::int($ext, 'user_id', 4294967295),
                'type_id'      => StatMemberExt::int($ext, 'type_id', 4294967295),
                'referer_host' => StatMemberExt::str($ext, 'referer_host', 255),
                'request_host' => StatMemberExt::str($ext, 'request_host', 255),
            ];
            $prev = isset($ext['prev_path']) ? StatMemberExt::str($ext, 'prev_path', 512) : null;

            for ($i = 0; $i < $count; $i++) {
                $data[] = ['time' => $eventTime, 'prev' => $prev, 'row' => $row];
            }
        }

        if ($data === []) {
            return;
        }

        // 稳定排序（PHP 8 起 usort 稳定）：同一时刻的多条保持原顺序。
        usort($data, static fn (array $a, array $b): int => $a['time'] <=> $b['time']);
        $previous = $this->latestRoutes(array_values(array_unique(array_map(static fn (array $item): string => (string) $item['row']['session_id'], $data))));

        $insert = [];
        foreach ($data as $item) {
            $row                  = $item['row'];
            $sessionId            = (string) $row['session_id'];
            $row['prev_path']     = $item['prev'] ?? ($previous[$sessionId] ?? '');
            $previous[$sessionId] = (string) $row['route'];
            $insert[]             = $row;
        }

        Db::name('stat_pv')->insertAll($insert);
    }

    /**
     * 每个会话库里最新一条浏览的路由（按自增 id，即落库先后）。
     *
     * @param array<int, string> $sessionIds
     *
     * @return array<string, string>
     */
    private function latestRoutes(array $sessionIds): array
    {
        $sessionIds = array_values(array_filter($sessionIds, static fn (string $id): bool => $id !== ''));
        if ($sessionIds === []) {
            return [];
        }
        /** @var \think\db\Query $query */
        $query = Db::name('stat_pv');
        $ids   = $query->whereIn('session_id', $sessionIds)->group('session_id')->column('MAX(id)');
        if ($ids === []) {
            return [];
        }

        /** @var array<string, string> */
        return Db::name('stat_pv')->whereIn('id', $ids)->column('route', 'session_id');
    }
}
