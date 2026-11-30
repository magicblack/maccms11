<?php

declare(strict_types=1);

namespace app\common\service\collect;

use app\common\service\ConfigService;
use app\common\util\GbookText;
use think\facade\Db;

/**
 * 评论外部入库：照 v10 `application/common/model/Collect.php` 的 `comment_data()`（`:2637-2828`）。
 *
 * **v10 事实**（读源码核实）：「采集资源站评论」的拉取半边 `comment_json()` 没有任何调用方——`Collect::api()`（`admin/controller/Collect.php:167-195`）
 * 只分发 vod/art/actor/role/website/manga，资源站的 `Provide::comment()`（`api/controller/Provide.php:960`）是空方法，没有站点会提供评论。
 * 唯一在用的入口是推送：`api.php/receive/comment`（`api/controller/Receive.php:172-196`）→ `comment_data([], $data, 0)`。所以本类只做入库核心，
 * 调用方是 `LegacyReceiveService::receiveComment()`；不实现拉取（没有数据源可拉）。
 *
 * 返回 `{code, msg}`：成功 1、跳过 1001，`msg` 是 `<评论内容> <提示>`（v10 `:2800`），提示文案取 v10 `application/lang/zh-cn.php:725-735`
 * （外部机器解析的协议常量，不进 v11 多语言包）。顺序照 v10：必填 → 过滤词 → 清洗/加工 → 关联内容 → 去重 → 新增 / 更新。
 *
 * - 必填 `comment_name`、`comment_content`、`rel_name`（PHP `empty()`：空串与 `'0'` 都算空；注意入口只要求 `rel_name` 或 `douban_id` 其一，
 *   只给 `douban_id` 会在这里被拒，v10 同）。
 * - 过滤词取 `collect.filter_comment`（内容里含任一词即跳过）；除含 `_content` 的键外所有字段先 `mac_strip_tags`。
 * - 审核状态取 `collect.status_comment`（出厂 0 = v10 出厂）；`updown_start_comment > 0 && updown_end_comment` 为真时顶踩各取区间随机数（出厂 1..100），
 *   否则取请求值；`psernd`/`psesyn` 随机词/同义词替换只作用于内容。
 * - 关联内容：给了 `rel_id` 直接用；否则按 `comment_mid` 查（影片优先 `douban_id`，其余按名称）。
 * - 去重（`provide.ingest_inrule_comment`）：含 `b` 按内容、含 `c` 按昵称，且限同一内容；不含 b/c 则不判重、恒新增。命中后 `ingest_uprule_comment` 含 `a`
 *   且时间不同才更新（v10 只刷新时间，`created_at`）；`uprule` 为空 -> 「没有设置任何二次更新项目，跳过。」。
 *
 * **与 v10 的偏离**：(类别 3，v10 明显缺陷) 判重只按 `rid` 不看 `mid`，会把不同模块、同 id 的评论判成重复，这里加上 `mid`；`rel_id` 由请求直接给时 v10 不核实存在，
 * 会写出悬空评论，这里核实（并排除已回收内容）；v10 不认漫画（`mid=12`），v11 评论支持，补上。(类别 2，安全) 不信任请求里的 `user_id`/`comment_pid` 等任意列
 * （v10 把整个请求数组 `insert` 进表），只写固定的列，会员 id 恒 0；内容按 v11 评论存储口径转义（`GbookText::forStorage`）并按列宽截断。
 * (类别 1，架构强制) 评论 IP 以字符串存（v10 存整数）：数字形态按 `long2ip`、其它按合法 IP 校验，不合法存空串。顶踩计数列直接写初值，不走计数缓冲（新行没有并发累加）。
 */
final class CommentIngestService
{
    private const MSG_ADD_OK          = '新加入库，成功ok。';
    private const MSG_REQUIRE         = '数据不完整comment_content,comment_name,rel_name必须，跳过err。';
    private const MSG_IN_FILTER       = '数据在过滤单中，跳过err';
    private const MSG_REL_MISSING     = '未找到相关数据无法关联，跳过。';
    private const MSG_UPRULE_EMPTY    = '没有设置任何二次更新项目，跳过。';
    private const MSG_NOT_NEED_UPDATE = '无需更新。';

    /** 评论可挂载的模块 => [内容表, 名称列]（v10 `:2705-2735` 加漫画）。 */
    private const REL = [
        1  => ['vod', 'name'],
        2  => ['art', 'name'],
        3  => ['topic', 'name'],
        8  => ['actor', 'name'],
        9  => ['role', 'name'],
        11 => ['website', 'name'],
        12 => ['manga', 'name'],
    ];

    private const CONTENT_COL_LEN = 1000;
    private const NAME_COL_LEN    = 60;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly CollectRandomizer $randomizer,
    ) {
    }

    /**
     * @param array<string, mixed> $raw 请求参数（`comment_*`、`rel_name`、`rel_id`、`douban_id`）
     *
     * @return array{code: int, msg: string}
     */
    public function ingest(array $raw): array
    {
        $content = $this->scalarString($raw['comment_content'] ?? null);
        if ($this->isEmpty($this->scalarString($raw['comment_name'] ?? null)) || $this->isEmpty($content) || $this->isEmpty($this->scalarString($raw['rel_name'] ?? null))) {
            return $this->fail($content, self::MSG_REQUIRE);
        }

        $collect = $this->configService->get('collect');
        $provide = $this->configService->get('provide');

        $filter = array_values(array_filter(array_map('strval', (array) $collect['filter_comment']), static fn (string $w): bool => $w !== ''));
        if ($filter !== [] && str_replace($filter, '*', $content) !== $content) {
            return $this->fail($content, self::MSG_IN_FILTER);
        }

        $v = [];
        foreach ($raw as $key => $value) {
            $v[$key] = is_scalar($value) ? (string) $value : '';
            if (!str_contains((string) $key, '_content')) {
                $v[$key] = $this->stripTags($v[$key]);
            }
        }

        $up    = max(0, (int) ($v['comment_up'] ?? 0));
        $down  = max(0, (int) ($v['comment_down'] ?? 0));
        $start = (int) $collect['updown_start_comment'];
        $end   = (int) $collect['updown_end_comment'];
        if ($start > 0 && $end !== 0) {
            $up   = $this->randomizer->between($start, $end);
            $down = $this->randomizer->between($start, $end);
        }

        $text = $v['comment_content'];
        if ((bool) $collect['psernd_comment']) {
            $text = PseudoOriginalFilter::insertRandom(
                PseudoOriginalFilter::explainWords((string) $collect['words_comment']),
                $text,
                fn (int $min, int $max): int => $this->randomizer->between($min, $max),
            );
        }
        if ((bool) $collect['psesyn_comment']) {
            $text = PseudoOriginalFilter::replace(PseudoOriginalFilter::explainPairs((string) $collect['thesaurus_comment']), $text);
        }

        $mid   = (int) ($v['comment_mid'] ?? 0);
        $relId = $this->resolveRelId($mid, $v);
        if ($relId === 0) {
            return $this->fail($text, self::MSG_REL_MISSING);
        }

        $name    = $v['comment_name'];
        $inrule  = (array) $provide['ingest_inrule_comment'];
        $uprule  = (array) $provide['ingest_uprule_comment'];
        $where   = [];
        $storedC = $this->fit($text, self::CONTENT_COL_LEN);
        if (in_array('b', $inrule, true)) {
            $where['content'] = $storedC;
        }
        if (in_array('c', $inrule, true)) {
            $where['name'] = $this->fit($name, self::NAME_COL_LEN);
        }

        $existing = null;
        if ($where !== []) {
            $existing = Db::name('comment')->where($where)->where('mid', $mid)->where('rid', $relId)->find();
        }

        $now = date('Y-m-d H:i:s');
        if ($existing === null) {
            Db::name('comment')->insert([
                'mid'         => $mid,
                'rid'         => $relId,
                'pid'         => 0,
                'user_id'     => 0,
                'status'      => (int) $collect['status_comment'],
                'name'        => $this->fit($name, self::NAME_COL_LEN),
                'ip'          => $this->normalizeIp((string) ($v['comment_ip'] ?? '')),
                'content'     => $storedC,
                'up'          => $up,
                'down'        => $down,
                'reply_count' => 0,
                'report'      => 0,
                'created_at'  => $now,
            ]);

            return $this->ok($text, self::MSG_ADD_OK);
        }

        if ($uprule === []) {
            return $this->fail($text, self::MSG_UPRULE_EMPTY);
        }
        if (in_array('a', $uprule, true) && (string) $existing['created_at'] !== $now) {
            Db::name('comment')->where('id', $existing['id'])->update(['created_at' => $now]);

            return $this->ok($text, '');
        }

        return $this->fail($text, self::MSG_NOT_NEED_UPDATE);
    }

    /**
     * @param array<string, string> $v
     */
    private function resolveRelId(int $mid, array $v): int
    {
        if (!isset(self::REL[$mid])) {
            return 0;
        }
        [$table, $nameCol] = self::REL[$mid];
        $query             = Db::name($table)->whereNull('recycled_at');

        if (!$this->isEmpty($v['rel_id'] ?? null)) {
            $id = $query->where('id', (int) $v['rel_id'])->value('id');

            return $id === null ? 0 : (int) $id;
        }
        if ($mid === 1 && !$this->isEmpty($v['douban_id'] ?? null)) {
            $query->where('douban_id', $v['douban_id']);
        } else {
            $query->where($nameCol, $v['rel_name']);
        }
        $id = $query->value('id');

        return $id === null ? 0 : (int) $id;
    }

    /** 转义后按列宽截断（转义会让文本变长，逐步缩短原文直到放得下）。 */
    private function fit(string $raw, int $maxLen): string
    {
        $raw = mb_substr($raw, 0, $maxLen);
        $out = GbookText::forStorage($raw);
        while (mb_strlen($out) > $maxLen && $raw !== '') {
            $raw = mb_substr($raw, 0, max(0, (int) (mb_strlen($raw) * 0.9)));
            $out = GbookText::forStorage($raw);
        }

        return $out;
    }

    private function normalizeIp(string $ip): string
    {
        if ($ip !== '' && ctype_digit($ip)) {
            $ip = long2ip((int) $ip) ?: '';
        }

        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '';
    }

    /** v10 `mac_strip_tags`：先把转义的 `&lt; &gt; &nbsp; &amp;` 还原再 `strip_tags`。 */
    private function stripTags(string $value): string
    {
        return strip_tags(str_replace(['&lt;', '&gt;', '&nbsp;', '&amp;'], ['<', '>', ' ', '&'], $value));
    }

    private function isEmpty(mixed $value): bool
    {
        if (!is_scalar($value)) {
            return $value === null || $value === [];
        }

        $value = trim((string) $value);

        return $value === '' || $value === '0';
    }

    /**
     * 请求参数按字符串安全读取：非标量（数组/对象）一律视为未提供（空串），
     * 避免 `(string) $array` 触发 "Array to string conversion"。
     */
    private function scalarString(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /** @return array{code: int, msg: string} */
    private function ok(string $content, string $tip): array
    {
        return ['code' => 1, 'msg' => $content . ' ' . $tip];
    }

    /** @return array{code: int, msg: string} */
    private function fail(string $content, string $tip): array
    {
        return ['code' => 1001, 'msg' => $content . ' ' . $tip];
    }
}
