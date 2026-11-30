<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

use app\common\buffer\FlusherInterface;
use app\common\service\IpRegionService;
use think\facade\Db;

/**
 * 埋点会话台账刷写（阶段 16「AI 与数据分析」计划任务包 16A）。
 *
 * 与同目录其它 log 型 flusher（`StatPvFlusher`/`PaymentCallbackLogFlusher`
 * 等）借道 counter 哈希这一点相同，但**落库方式不同**：`stat_session` 是
 * 「同一 session_id 多次触达要合并成一行」的台账语义，不是逐条追加，因此
 * 不用 `insertAll()` 展开成多行，而是按 `session_id` 分组后
 * `INSERT ... ON DUPLICATE KEY UPDATE`（同 `ShareService::store()` 的按天
 * 去重写法一个思路，但这里更新的是 `ended_at`，不是"什么都不改"）：
 *
 * - 首次落库（该 session_id 此前不存在）：写入
 *   `first_source`/`device_category`/`ip_truncated`/`started_at`/`ended_at`
 *   全部字段。
 * - 之后同一 session_id 的重复触达：只有 `ended_at =
 *   GREATEST(ended_at, new_row.ended_at)` 生效，`first_source`/
 *   `device_category`/`ip_truncated`/`started_at` 保持首次落库时的值不变
 *   ——同一会话中途更换设备/来源是理论上可能但极罕见的场景，本类选择
 *   "以第一次触达为准"而不是"以最后一次为准"，与 `started_at` 语义
 *   （会话开始时刻）保持一致。
 *
 * **近似语义（已知偏差，可接受）**：一次刷写窗口内，同一 session_id 可能
 * 有多条触达记录（编码成多个不同的 member，因为 member 里嵌入了微秒
 * 时间戳）。本类先在本次 chunk 内按 `session_id` 分组，取组内最早时间戳
 * 对应的 `first_source`/`device_category`/`ip_truncated` 作为候选首次值、
 * 组内最晚时间戳作为候选 `ended_at`，再整体做一次
 * `INSERT ... ON DUPLICATE KEY UPDATE`。如果同一 session 的触达跨越了
 * 两次不同的 flush（例如第一次触达因为哈希 `HSCAN` 顺序恰好没有进入这一轮
 * 被刷写的 chunk），后一次 flush 里"组内最早"其实不是全局意义上的
 * "会话最早"，但由于 `BufferFlushService` 按 member 字符串排序切块、且
 * `session_id` 是每个 member 的公共前缀，同一 session 的全部触达在正常
 * 刷写节奏（默认 60 秒一轮、chunk 500）下几乎总是落在同一个 chunk 内，
 * 跨 chunk 只会发生在极端高频场景——即便发生，`ON DUPLICATE KEY UPDATE`
 * 分支本来就不会覆盖已经落库的 `started_at`/`first_source`，真正受影响的
 * 只是"这一轮如果恰好是首次落库，选中的 first_source 未必是全局最早"这一
 * 个边缘情况，不影响 `ended_at` 的正确性（`GREATEST` 保证只增不减）。
 *
 * **member 编码**（5 或 6 段，`|` 分隔，`explode('|', $member, 6)` 限制段数）：
 * `"<session_id>|<event_time微秒时间戳>|<base64(source)>|<device_category>|<ip_truncated>[|<region_code>]"`。
 * 第 6 段省份简码只在 `analytics.track_region` 打开且解析出省份时才有，缺省按空串；
 * 简码必须是 `IpRegionService::PROVINCES` 的键，否则落空串（不落脏数据）。与 `source` 等字段一样以首次触达为准。
 * `session_id`/`event_time` 恒不含 `|`（同 `StatPvFlusher`）；`source` 是
 * 前台自由传入的字符串，单独 base64 编码；`device_category` 恒为
 * `DeviceCategoryClassifier` 输出的固定枚举值、`ip_truncated` 恒为
 * `IpTruncator::truncate()` 输出的合法 IP 字符串，两者均为本类调用方自己
 * 生成的受控值，不可能出现 `|`。
 *
 * **v10 会话字段**：可选第 7 段 `base64(json)`（{@see StatMemberExt}，此时第 6 段地区恒写出、可为空串）带
 * `visitor_id`/`user_id`/`device_type`/`os`/`browser`/`app_version`，浏览触达另带 `path`。组内取值照 v10
 * `AnalyticsServerTracker::upsertSession()`：
 * - 访客取组内最早非空值；设备/OS/浏览器/版本以组内最早一次带扩展段的触达为准；`user_id` 取组内非 0 的值（会话中途登录）；
 * - 浏览触达计入 `page_count`，组内最早一次浏览的路径为 `entry_path`、最晚一次为 `exit_path`；
 * - 首次落库 `is_bounce = page_count <= 1`、`duration_sec = ended_at - started_at`；
 * - 已存在时：访客/设备/OS/浏览器/版本/落地路径为空才补，`user_id` 为 0 才补，`exit_path` 有新浏览才换，`page_count` 累加，
 *   `is_bounce` 按累加后的浏览数、`duration_sec` 按新的 `ended_at` 重算。
 * 没有扩展段的旧 member 不贡献这些字段（取默认值 / 不覆盖）。
 */
final class StatSessionFlusher implements FlusherInterface
{
    private const SOURCE_MAX_LEN          = 100;
    private const DEVICE_CATEGORY_MAX_LEN = 20;
    private const IP_MAX_LEN              = 45;
    private const MEMBER_MIN_PARTS        = 5;
    private const MEMBER_MAX_PARTS        = 7;

    /** `page_count` 是 smallint unsigned：累加前钳到上限，严格模式下越界会让整批 upsert 失败。 */
    private const PAGE_COUNT_MAX = 65535;

    /** 扩展段里以「最早一次触达」为准的字符串字段及其列宽。 */
    private const FIRST_FIELDS = ['visitor_id' => 64, 'device_type' => 16, 'os' => 32, 'browser' => 32, 'app_version' => 32];

    public function name(): string
    {
        return 'stat_session';
    }

    public function upsertChunk(array $rows): void
    {
        /** @var array<string, array<string, mixed>> $sessions */
        $sessions = [];

        foreach ($rows as $member => $fields) {
            $count = (int) ($fields['count'] ?? 0);
            if ($count <= 0) {
                continue;
            }

            $parts = explode('|', (string) $member, self::MEMBER_MAX_PARTS);
            if (count($parts) < self::MEMBER_MIN_PARTS) {
                // 不认识的 member 格式（理论不可达，只有本类自己会生成
                // member）：防御性丢弃，不落脏数据、不中断整个 chunk。
                continue;
            }

            [$sessionId, $eventTimeRaw, $sourceEncoded, $deviceCategory, $ipTruncated] = $parts;

            $regionRaw  = $parts[5] ?? '';
            $regionCode = array_key_exists($regionRaw, IpRegionService::PROVINCES) ? $regionRaw : '';
            $ext        = StatMemberExt::decode($parts[6] ?? null);

            $sessionId = mb_substr($sessionId, 0, 32);
            if ($sessionId === '') {
                continue;
            }

            $source = base64_decode($sourceEncoded, true);
            $source = is_string($source) ? mb_substr($source, 0, self::SOURCE_MAX_LEN) : '';

            $deviceCategory = mb_substr($deviceCategory, 0, self::DEVICE_CATEGORY_MAX_LEN);
            $ipTruncated    = mb_substr($ipTruncated, 0, self::IP_MAX_LEN);

            $eventTime = (float) $eventTimeRaw;
            if ($eventTime <= 0) {
                $eventTime = microtime(true);
            }

            $session = $sessions[$sessionId] ?? [
                'source'          => $source,
                'device_category' => $deviceCategory,
                'ip_truncated'    => $ipTruncated,
                'region_code'     => $regionCode,
                'min_time'        => $eventTime,
                'max_time'        => $eventTime,
                'ext_time'        => null,
                'visitor_time'    => null,
                'user_id'         => 0,
                'page_count'      => 0,
                'entry_time'      => null,
                'entry_path'      => '',
                'exit_time'       => null,
                'exit_path'       => '',
            ] + array_fill_keys(array_keys(self::FIRST_FIELDS), '');

            if ($eventTime < $session['min_time']) {
                $session['min_time']        = $eventTime;
                $session['source']          = $source;
                $session['device_category'] = $deviceCategory;
                $session['ip_truncated']    = $ipTruncated;
                $session['region_code']     = $regionCode;
            }
            if ($eventTime > $session['max_time']) {
                $session['max_time'] = $eventTime;
            }

            if ($ext !== []) {
                if ($session['ext_time'] === null || $eventTime < $session['ext_time']) {
                    $session['ext_time'] = $eventTime;
                    foreach (self::FIRST_FIELDS as $field => $max) {
                        if ($field !== 'visitor_id') {
                            $session[$field] = StatMemberExt::str($ext, $field, $max);
                        }
                    }
                }
                // Cookie 可能在首次触达后才返回；空扩展不能遮住同批后续有效身份。
                $visitorId = StatMemberExt::str($ext, 'visitor_id', self::FIRST_FIELDS['visitor_id']);
                if ($visitorId !== '' && ($session['visitor_time'] === null || $eventTime < $session['visitor_time'])) {
                    $session['visitor_time'] = $eventTime;
                    $session['visitor_id']   = $visitorId;
                }
                $userId = StatMemberExt::int($ext, 'user_id', 4294967295);
                if ($userId > 0) {
                    $session['user_id'] = $userId;
                }
                $path = StatMemberExt::str($ext, 'path', 512);
                if ($path !== '') {
                    $session['page_count'] += $count;
                    if ($session['entry_time'] === null || $eventTime < $session['entry_time']) {
                        $session['entry_time'] = $eventTime;
                        $session['entry_path'] = $path;
                    }
                    if ($session['exit_time'] === null || $eventTime >= $session['exit_time']) {
                        $session['exit_time'] = $eventTime;
                        $session['exit_path'] = $path;
                    }
                }
            }

            $sessions[$sessionId] = $session;
        }

        if ($sessions === []) {
            return;
        }

        $this->upsert($sessions);
    }

    /**
     * @param array<string, array<string, mixed>> $sessions
     */
    private function upsert(array $sessions): void
    {
        $columns  = ['session_id', 'first_source', 'device_category', 'ip_truncated', 'region_code', 'started_at', 'ended_at', 'visitor_id', 'user_id', 'device_type', 'os', 'browser', 'app_version', 'entry_path', 'exit_path', 'page_count', 'duration_sec', 'is_bounce'];
        $rowExprs = [];
        $bind     = [];
        $i        = 0;

        foreach ($sessions as $sessionId => $info) {
            $start     = (int) floor((float) $info['min_time']);
            $end       = (int) floor((float) $info['max_time']);
            $pageCount = min((int) $info['page_count'], self::PAGE_COUNT_MAX);
            $values    = [
                $sessionId, $info['source'], $info['device_category'], $info['ip_truncated'], $info['region_code'],
                date('Y-m-d H:i:s', $start), date('Y-m-d H:i:s', $end),
                $info['visitor_id'], $info['user_id'], $info['device_type'], $info['os'], $info['browser'], $info['app_version'],
                $info['entry_path'], $info['exit_path'], $pageCount, max(0, $end - $start), $pageCount <= 1 ? 1 : 0,
            ];
            $placeholders = [];
            foreach ($values as $k => $value) {
                $placeholders[]     = ":v{$i}_{$k}";
                $bind["v{$i}_{$k}"] = $value;
            }
            $rowExprs[] = '(' . implode(', ', $placeholders) . ')';
            $i++;
        }

        $columnList   = implode(', ', array_map(static fn (string $c): string => "`{$c}`", $columns));
        $valuesClause = implode(', ', $rowExprs);

        // MySQL 8.0.19+ 的 VALUES 行别名写法（取代已废弃的“VALUES 函数式
        // 写法”，即 `col = VALUES` 加圆括号取旧值那种已弃用形式）：
        // `AS new_row` 给这一批待插入的行起别名，
        // `ON DUPLICATE KEY UPDATE` 里可以像访问普通表一样引用
        // `new_row.<列名>` 拿到"本次试图插入的值"。
        //
        // 赋值按书写顺序从左到右执行，后面的表达式读到的 `stat_session.<列>` 是**前面已经改过的新值**（MySQL 单表 UPDATE 语义）：
        // `is_bounce` 必须写在 `page_count` 之后（按累加后的浏览数判），`duration_sec` 必须写在 `ended_at` 之后（按新的结束时刻算）。
        $sql = <<<SQL
            INSERT INTO `stat_session` ({$columnList})
            VALUES {$valuesClause}
            AS `new_row`
            ON DUPLICATE KEY UPDATE
                `stat_session`.`visitor_id` = IF(`stat_session`.`visitor_id` = '', `new_row`.`visitor_id`, `stat_session`.`visitor_id`),
                `stat_session`.`user_id` = IF(`stat_session`.`user_id` = 0, `new_row`.`user_id`, `stat_session`.`user_id`),
                `stat_session`.`device_type` = IF(`stat_session`.`device_type` = '', `new_row`.`device_type`, `stat_session`.`device_type`),
                `stat_session`.`os` = IF(`stat_session`.`os` = '', `new_row`.`os`, `stat_session`.`os`),
                `stat_session`.`browser` = IF(`stat_session`.`browser` = '', `new_row`.`browser`, `stat_session`.`browser`),
                `stat_session`.`app_version` = IF(`stat_session`.`app_version` = '', `new_row`.`app_version`, `stat_session`.`app_version`),
                `stat_session`.`entry_path` = IF(`stat_session`.`entry_path` = '', `new_row`.`entry_path`, `stat_session`.`entry_path`),
                `stat_session`.`exit_path` = IF(`new_row`.`exit_path` <> '', `new_row`.`exit_path`, `stat_session`.`exit_path`),
                `stat_session`.`page_count` = LEAST(`stat_session`.`page_count` + `new_row`.`page_count`, 65535),
                `stat_session`.`is_bounce` = IF(`stat_session`.`page_count` <= 1, 1, 0),
                `stat_session`.`ended_at` = GREATEST(`stat_session`.`ended_at`, `new_row`.`ended_at`),
                `stat_session`.`duration_sec` = GREATEST(TIMESTAMPDIFF(SECOND, `stat_session`.`started_at`, `stat_session`.`ended_at`), 0)
            SQL;

        /** @var \think\db\PDOConnection $connection */
        $connection = Db::connect();
        $connection->execute($sql, $bind);
    }
}
