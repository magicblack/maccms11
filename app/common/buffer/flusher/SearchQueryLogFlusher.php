<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

use app\common\buffer\FlusherInterface;
use think\facade\Db;

/**
 * 关键词搜索日志刷写（阶段 5C「关键词日志与热搜」计划）。
 *
 * `search_query_log` 是逐条追加的日志表，与本目录其它 Flusher 面对的
 * 「累加计数」模型不同（`FlusherInterface` 的 `$rows` 形如
 * `member => [field => 整数增量]`，天生只表达「加了多少」，不表达
 * 「加了哪几条独立的行」）。计划裁定：不给公共缓冲组件（`BufferKeys`/
 * `CounterBuffer`/`BufferFlushService`）新增 stream 形态，仍然走既有的
 * counter 哈希——把一条日志的全部维度编码进 `member`，`field` 固定用
 * `count` 记录「这个维度组合在本次刷写窗口内出现了多少次」，刷写时按
 * 这个次数展开成对应行数 `INSERT` 回 `search_query_log`（不是 upsert，
 * 每次搜索都是独立一行，不会互相覆盖）。
 *
 * **member 编码**：`"<user_id>|<mid>|<lang>|<keyword>"`，`keyword` 固定放在
 * 最后一段，解码用 `explode('|', $member, 4)` 限制成最多 4 段——`keyword`
 * 是用户输入，可能包含任意字符（含 `|` 本身），把它放在最后一段并限制
 * `explode()` 的段数，不管 `keyword` 内部出现多少个 `|`，`explode` 的第
 * 4 段都会把它们原样并回同一段，不会被错误切开。选择这个方案而不是对
 * `keyword` 做 `rawurlencode()`：`user_id`/`mid` 恒为纯数字、`lang` 恒取自
 * `LangCode` 九选一的固定枚举，三者都不可能出现 `|`，"keyword 放最后 +
 * 限制段数" 已经是充分且更省一次编解码开销的方案。
 *
 * `mid` 取值：`SearchService::MID_MAP` 的 1(vod)/2(art)/12(manga) 之外，
 * 额外用 `0` 表示 `module=all`（一次搜索横跨三个模块，记成一行而不是
 * 三行，避免全模块搜索在「热搜词」聚合里被计 3 倍权重）——这是
 * `search_query_log.mid` 迁移注释未列出的一个本阶段扩展值，写在这里与
 * `SearchService::logFromParam()` 两处集中说明，不在别处重复解释。
 *
 * **已知差异**：`created_at` 写的是刷写发生的时刻，不是真实搜索发生的
 * 时刻——`CounterBuffer` 的 hIncrBy 计数模型本身就丢失了"哪一次 incr
 * 具体发生在什么时候"这个信息，只保留"这个 member 在被刷写前一共出现
 * 了几次"。最大偏差约等于 `config.buffer.interval`（默认 60 秒）加队列
 * 排队延迟。热搜词按天级窗口聚合完全不受影响；但「用户搜索历史」的
 * `created_at` 只是近似值，不代表真实点击搜索的那一刻。
 */
final class SearchQueryLogFlusher implements FlusherInterface
{
    public function name(): string
    {
        return 'search_query_log';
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

            $parts = explode('|', (string) $member, 4);
            if (count($parts) !== 4) {
                // 不认识的 member 格式（理论不可达，只有本类自己会生成
                // member）：防御性丢弃，不落脏数据、不中断整个 chunk。
                continue;
            }

            [$userIdRaw, $midRaw, $lang, $keyword] = $parts;

            $row = [
                'user_id' => (int) $userIdRaw,
                'mid'     => (int) $midRaw,
                // 防御性截断到列宽：SearchService 已经把 keyword 限制在 50
                // 字符以内（远小于列宽 128），这里只是双保险，不改变正常
                // 输入的行为。
                'keyword'    => mb_substr($keyword, 0, 128),
                'lang'       => $lang,
                'created_at' => $now,
            ];

            for ($i = 0; $i < $count; $i++) {
                $data[] = $row;
            }
        }

        if ($data === []) {
            return;
        }

        Db::name('search_query_log')->insertAll($data);
    }
}
