<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

use app\common\buffer\FlusherInterface;
use think\facade\Db;

/**
 * 埋点自定义事件明细刷写（阶段 16「AI 与数据分析」计划任务包 16A）。
 *
 * 与 `StatPvFlusher`/`PaymentCallbackLogFlusher` 同一模型：`stat_event`
 * 是逐条追加的日志表，借道既有 counter 哈希，member 编码全部维度，`count`
 * 记出现次数，刷写时按次数展开成对应行数 `INSERT`。
 *
 * **member 编码**（4 段，`|` 分隔，`explode('|', $member, 4)` 限制段数）：
 * `"<session_id>|<event_time微秒时间戳>|<base64(event_name)>|<base64(properties_json)>"`。
 * `event_name` 已在 `AnalyticsIngestService` 校验过白名单（`config.
 * analytics.events`），理论上不含 `|`，但仍单独 base64 编码——白名单是
 * 站长可改的配置值，不是编译期常量，不能假设永远不含 `|`；
 * `properties_json` 是已校验过键白名单/字节数上限的属性 JSON，同样可能
 * 包含任意字符，一并 base64 编码。
 *
 * `created_at` 写的是事件发生时刻（编码进 member 的微秒时间戳），不是
 * 刷写时刻，同 `StatPvFlusher`。
 *
 * ：可选第 5 段 `base64(json)`（{@see StatMemberExt}）带 v10 列 `visitor_id`/`user_id`/`device_type`/`region_code`/
 * `mid`/`rid`，以及离开页事件的 `path`；没有第 5 段的旧 member 这些列取默认值。`page_leave` 落库后回填浏览停留，见 {@see backfillStayMs()}。
 */
final class StatEventFlusher implements FlusherInterface
{
    /** `stat_event.event_name` 列宽度，见迁移。 */
    private const EVENT_NAME_MAX_LEN = 60;

    /** v10 `Analytics::MAX_STAY_MS`：离开页上报的停留超过 24 小时视为异常值，钳到上限而不是丢弃。 */
    public const MAX_STAY_MS = 86400000;

    /** v10 `backfillStayMs()`：只回填离开页事件之前 30 分钟内的浏览。 */
    private const STAY_MATCH_WINDOW_SEC = 1800;

    public function name(): string
    {
        return 'stat_event';
    }

    public function upsertChunk(array $rows): void
    {
        $data = [];
        /** @var array<int, array{0: array{session_id: string, visitor_id: string, created_at: string}, 1: string, 2: string|null}> $leaves */
        $leaves = [];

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

            [$sessionId, $eventTimeRaw, $eventNameEncoded, $propertiesEncoded] = $parts;
            $ext                                                               = StatMemberExt::decode($parts[4] ?? null);

            $eventName = base64_decode($eventNameEncoded, true);
            $eventName = is_string($eventName) ? $eventName : '';

            $propertiesJson = base64_decode($propertiesEncoded, true);
            $propertiesJson = is_string($propertiesJson) && $propertiesJson !== '' ? $propertiesJson : null;

            $eventTime = (float) $eventTimeRaw;
            $createdAt = $eventTime > 0
                ? date('Y-m-d H:i:s', (int) floor($eventTime))
                : date('Y-m-d H:i:s');

            $row = [
                'session_id'  => mb_substr($sessionId, 0, 32),
                'event_name'  => mb_substr($eventName, 0, self::EVENT_NAME_MAX_LEN),
                'properties'  => $propertiesJson,
                'created_at'  => $createdAt,
                'visitor_id'  => StatMemberExt::str($ext, 'visitor_id', 64),
                'user_id'     => StatMemberExt::int($ext, 'user_id', 4294967295),
                'device_type' => StatMemberExt::str($ext, 'device_type', 16),
                'region_code' => StatMemberExt::str($ext, 'region_code', 16),
                'mid'         => StatMemberExt::int($ext, 'mid', 65535),
                'rid'         => StatMemberExt::int($ext, 'rid', 4294967295),
            ];

            for ($i = 0; $i < $count; $i++) {
                $data[] = $row;
            }

            if ($row['event_name'] === 'page_leave') {
                $leaves[] = [$row, StatMemberExt::str($ext, 'path', 255), $propertiesJson];
            }
        }

        if ($data === []) {
            return;
        }

        Db::name('stat_event')->insertAll($data);

        foreach ($leaves as [$row, $path, $propertiesJson]) {
            $this->backfillStayMs($row['session_id'], $row['visitor_id'], $path, $propertiesJson, $row['created_at']);
        }
    }

    /**
     * v10 `Analytics::backfillStayMs()`（`application/api/controller/Analytics.php:259-297`）：把离开页事件带回的停留毫秒数回填到
     * 已经落库的那条浏览——同会话、同访客、同路由、事件前 30 分钟内最新的一行。访客为空、停留 <= 0、匹配不到一律丢弃，**绝不新建浏览行**
     * （否则同一次浏览记两条，PV 翻倍）；超过 24 小时钳到上限。绑定访客是为了不让别人借会话 id 改写他人浏览的停留（v10 同）。
     *
     * 浏览行必须先落库：`buffer:flush-all` 按 `config/buffer.php` 顺序先刷 `stat_pv` 再刷 `stat_event`，同一刷写窗口内的浏览与离开页事件
     * 也能对上；浏览若因故晚一轮落库，这次回填就丢弃（与 v10「匹配不到就丢弃」同）。
     */
    private function backfillStayMs(string $sessionId, string $visitorId, string $path, ?string $propertiesJson, string $eventAt): void
    {
        if ($sessionId === '' || $visitorId === '' || $path === '' || $propertiesJson === null) {
            return;
        }
        $props = json_decode($propertiesJson, true);
        $stay  = is_array($props) && is_numeric($props['stay_ms'] ?? null) ? (int) $props['stay_ms'] : 0;
        if ($stay <= 0) {
            return;
        }
        $stay = min($stay, self::MAX_STAY_MS);

        $id = Db::name('stat_pv')
            ->where('session_id', $sessionId)
            ->where('visitor_id', $visitorId)
            ->where('route', $path)
            ->where('created_at', '>=', date('Y-m-d H:i:s', (int) strtotime($eventAt) - self::STAY_MATCH_WINDOW_SEC))
            ->order(['created_at' => 'desc', 'id' => 'desc'])
            ->value('id');
        if ($id === null) {
            return;
        }

        Db::name('stat_pv')->where('id', (int) $id)->update(['stay_ms' => $stay]);
    }
}
