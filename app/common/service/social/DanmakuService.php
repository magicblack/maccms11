<?php

declare(strict_types=1);

namespace app\common\service\social;

use app\common\buffer\CounterBuffer;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\ConfigService;
use app\common\service\sse\SseRegistry;
use app\common\util\BatchDeleteTarget;
use app\common\util\ClientIp;
use app\common\util\FormatCharGuard;
use app\common\util\GbookText;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * 弹幕（阶段 9「互动与社交」计划任务包 9D「弹幕 + 聊天室」）：前台发送/
 * 按集拉取/DPlayer 兼容格式端点/举报，后台列表/审核/屏蔽/删除的业务逻辑
 * 全部在本类，`app\api\controller\Danmaku`/`app\admin\controller\Danmaku`
 * 只做「入参校验 → 调用本类 → 出参」。写法照 9B `CommentService` 的既定
 * 分工（错误码、限频、敏感词、异步计数）。
 *
 * **不走 SSE**：弹幕的下行仍是"按集一次性拉取"（v10 事实第 5 条 + 派单
 * 正文），只有聊天室（`ChatroomService`）经 9A 的 SSE 通道推送。弹幕数量
 * 大、且天然按播放时间点排序展示，不是"新消息立即推给所有在线连接"这种
 * 语义，SSE 在这个场景下不成立。
 *
 * **游客可见性**（9C 独立审核教训——不得重犯）：本类不做"游客能看到自己
 * 提交的待审弹幕"这类功能，`list()`/`dplayer()` 恒只返回 `status=1` 的行，
 * 不区分请求方是谁、来自哪个 IP。同一 IP 下的两个不同游客提交的待审弹幕
 * 互相都看不到（对提交者本人也一样看不到，直到审核通过），从根源上避免了
 * 9C 那种"游客没有可持久化身份，退而用 IP 近似判断'自己的'"的错误设计——
 * 这里根本不需要判断"是不是自己的"，因为待审内容对任何人都不可见。
 *
 * **限频身份**（区别于 `CommentService` 固定按 IP 的口径，实现者裁定）：
 * v10 弹幕恒要求登录，`checkSendRate(user_id, 5)` 天然按会员 id 限频；
 * 本批派单把"游客是否可发"做成可调配置（`config.danmaku.login`），游客
 * 没有会员 id，退而按来源 IP。控制器传入的 `$identity` 用
 * `app\common\util\ClientIdentity::resolve()` 统一算出（登录用户
 * `u:<id>`，游客 `ip:<bucket>`）——保留 v10"按会员维度限频"的原意，同时
 * 覆盖游客场景，而不是像 `CommentService::create()` 那样不区分登录状态
 * 统一按 IP（那是 v10 评论固有语义，本域没有这条历史包袱）。**举报**端点
 * 沿用 `CommentService::report()` 固定按 IP 的口径（举报本身无需登录，
 * 若只按登录用户 id 限频，游客路径完全不受约束）。
 */
final class DanmakuService
{
    private const GUEST_NAME_MAX_LEN = 30;

    /** v10 举报去重窗口：24 小时（`Cache::set($key, 1, 86400)`）。 */
    private const REPORT_DEDUP_TTL = 86400;

    /** v10 `get_list`/`dplayer` 的硬编码默认条数与上限（`api/Danmaku.php:48`、`m/Danmaku.php:91`）。 */
    private const LEGACY_LIMIT_DEFAULT = 1000;

    private const LEGACY_LIMIT_MAX = 2000;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly WordFilterService $wordFilter,
        private readonly SocialRateLimiter $rateLimiter,
        private readonly CounterBuffer $counterBuffer,
        private readonly DynamicService $dynamicService,
        private readonly SocialBroadcaster $broadcaster,
    ) {
    }

    /**
     * `GET /api/danmaku`：按 `vod_id`+`sid`+`nid` 一次性拉取该集全部
     * `status=1` 弹幕（不分页——弹幕按时间轴展示，前端一次性加载后自行按
     * `play_time` 调度渲染，同 v10 事实第 5 条）。
     *
     * @param array<string, mixed> $query 已经过 `DanmakuListValidate` 的查询参数
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws ApiException danmaku_disabled
     */
    public function list(array $query): array
    {
        $cfg = $this->assertEnabled();

        $rows = $this->queryEpisode($query, $cfg);

        return array_map(self::formatPublic(...), $rows);
    }

    /**
     * v10 旧入口 `get_list`/`dplayer` GET 的拉取语义（P2b D47，原生 {@see self::list()}
     * 不变）：不读 `config.danmaku.pull_limit_*`——v10 硬编码 `limit` 缺省 1000、显式
     * 传值 `min(limit, 2000)`，`dplayer` 恒 1000，两个端点互不联动；`limit=0` 时
     * TP5 `limit(0)` 拼成字符串 "0"，`Builder::parseLimit()` 的 `!empty("0")` 为假、
     * 省略 LIMIT 子句，返回全集（`limit(0,0)` 同理）；负数 v10 拼出非法 SQL 抛 500
     * （v10 明显 bug，类别 3），这里按 1 处理。
     *
     * @param array<string, mixed> $query `vod_id`/`sid`/`nid`，可选 `limit`（原样整数）
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws ApiException danmaku_disabled
     */
    public function listLegacy(array $query): array
    {
        $this->assertEnabled();

        if (array_key_exists('limit', $query)) {
            $limit = min((int) $query['limit'], self::LEGACY_LIMIT_MAX);
            $limit = $limit < 0 ? 1 : $limit;
        } else {
            $limit = self::LEGACY_LIMIT_DEFAULT;
        }

        return array_map(self::formatPublic(...), $this->episodeRows($query, $limit));
    }

    /**
     * `GET /api/danmaku/dplayer`：DPlayer 播放器约定的弹幕格式。
     *
     * 每条弹幕是一个定长数组 `[play_time, type, color, author, text]`：
     * - `play_time`：float，出现的影片时间点（秒）。
     * - `type`：int，`0`=滚动 `1`=顶部 `2`=底部（与 `danmaku.type` 列同一
     *   编码，DPlayer 官方约定同样是这三个数字）。
     * - `color`：int，十进制颜色值（`#RRGGBB` 转十进制，如 `#FFFFFF` →
     *   `16777215`），DPlayer 约定颜色是十进制整数而不是十六进制字符串。
     * - `author`：string，登录会员填 `user_id` 的字符串形式，游客固定
     *   `"0"`（DPlayer 约定 author 是任意字符串标识，不强制是数字）。
     * - `text`：string，弹幕正文。
     *
     * @param array<string, mixed> $query 已经过 `DanmakuListValidate` 的查询参数
     *
     * @return array{code: int, data: array<int, array{0: float, 1: int, 2: int, 3: string, 4: string}>}
     *
     * @throws ApiException danmaku_disabled
     */
    public function dplayer(array $query): array
    {
        $cfg = $this->assertEnabled();

        $rows = $this->queryEpisode($query, $cfg);

        $data = array_map(static function (array $row): array {
            return [
                (float) $row['play_time'],
                (int) $row['type'],
                self::hexColorToDecimal((string) $row['color']),
                (int) $row['user_id'] > 0 ? (string) $row['user_id'] : '0',
                (string) $row['text'],
            ];
        }, $rows);

        return ['code' => 1, 'data' => $data];
    }

    /**
     * `POST /api/danmaku`：发送弹幕。
     *
     * @param array<string, mixed> $data 已经过 `DanmakuCreateValidate` 的请求体
     *
     * @return array<string, mixed> 新建弹幕的对外表示
     *
     * @throws ApiException danmaku_disabled / validation_failed / unauthenticated /
     *                       word_filter_rejected / too_many_requests
     */
    public function send(?User $user, string $ip, string $identity, array $data): array
    {
        $cfg = $this->assertEnabled();

        if ($user === null && (bool) $cfg['login']) {
            throw new ApiException(ErrorCode::Unauthenticated);
        }

        $guestName = '';
        if ($user === null) {
            $guestName = trim((string) ($data['name'] ?? ''));
            if ($guestName === '' || mb_strlen($guestName) > self::GUEST_NAME_MAX_LEN || FormatCharGuard::hasDisallowedChar($guestName)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $timespan = (int) $cfg['timespan'];
        if ($timespan > 0) {
            $this->rateLimiter->assert('danmaku_send', $identity, 1, $timespan);
        }

        $text = (string) $data['text'];
        if (mb_strlen($text) > (int) $cfg['max_length']) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $filtered = $this->wordFilter->filter($text);
        if (!$filtered->allowed) {
            throw new ApiException(ErrorCode::WordFilterRejected);
        }
        // ：黑名单关键字，照 v10 `common/model/Danmaku.php:144-153` 查 `mac_filter_xss` 后的正文。
        if ($this->wordFilter->hitsBlackKeyword(GbookText::filterXss($text))) {
            throw new ApiException(ErrorCode::WordFilterRejected);
        }

        $status = (bool) $cfg['audit'] ? 0 : 1;
        $now    = date('Y-m-d H:i:s');

        $displayName = $user !== null
            ? ((string) $user->nick_name !== '' ? (string) $user->nick_name : (string) $user->name)
            : $guestName;

        $row = [
            'vod_id'     => (int) $data['vod_id'],
            'sid'        => (int) $data['sid'],
            'nid'        => (int) $data['nid'],
            'user_id'    => $user !== null ? $user->id : 0,
            'user_name'  => $displayName,
            'play_time'  => (float) $data['play_time'],
            'type'       => array_key_exists('type', $data) ? (int) $data['type'] : 0,
            'color'      => self::normalizeColor($data['color'] ?? null),
            'text'       => $filtered->text,
            'ip'         => $ip,
            'status'     => $status,
            'report'     => 0,
            'created_at' => $now,
        ];

        $id = Db::name('danmaku')->insertGetId($row);

        // ：照 v10 `Danmaku::saveData()` 入库后推到按集房间（`Danmaku.php:172-184`，字段同 v10）。
        // v10 弹幕没有审核；v11 待审的不推，否则等于绕过审核。
        if ($status === 1) {
            $this->broadcaster->publish(SseRegistry::danmakuChannel((int) $data['vod_id'], (int) $data['sid'], (int) $data['nid']), SseRegistry::EVENT_TYPE_DANMAKU_CREATED, [
                'danmaku_id' => (int) $id,
                'time'       => (float) $row['play_time'],
                'type'       => (int) $row['type'],
                'color'      => (string) $row['color'],
                'author'     => (string) $row['user_name'],
                'text'       => (string) $row['text'],
            ]);
        }

        // ：会员发弹幕后写 `danmaku` 动态（v10 `common/model/Danmaku.php:187-198`，游客不写）。
        // 待审也写，读取时由 `DynamicService::isVisible()` 按源行 status 过滤（同 `CommentService`）。
        if ($user !== null) {
            $this->recordDynamic($user->id, 'danmaku', (int) $data['vod_id'], $filtered->text, (int) $id);
        }

        return self::formatPublic(['id' => $id] + $row);
    }

    /**
     * `POST /api/danmaku/{id}/report`：照 v10 `Danmaku::report()`（P2b D46/D48）——
     * 要求登录（未登录 `unauthenticated`）；目标不存在 `not_found`；存在但
     * `status!=1` 返回 {@see ReportOutcome::Closed}（v10 1003「已被处理，无需
     * 再举报」，D48）；同一用户对同一弹幕 24 小时内只计一次，重复返回
     * {@see ReportOutcome::Duplicate}（v10 `Cache` 键 `danmaku_report_<uid>_<id>`
     * TTL 86400）；其余累加举报计数（异步缓冲）。判定顺序同 v10：登录 →
     * 存在性 → 状态 → 去重 → 计数。
     *
     * v11 额外的「按来源 IP 举报限频」保留为可选配置：`config.danmaku.report_max`
     * 出厂 0（= 关闭 = v10 无此限流），>0 时同 IP 在 `report_window` 秒内最多
     * 举报 `report_max` 次，超出 429 `too_many_requests`。
     *
     * @throws ApiException danmaku_disabled / unauthenticated / not_found / too_many_requests
     */
    public function report(int $id, ?User $user, string $ip): ReportOutcome
    {
        $cfg = $this->assertEnabled();

        if ($user === null) {
            throw new ApiException(ErrorCode::Unauthenticated);
        }

        $this->rateLimiter->assert('danmaku_report', 'ip:' . ClientIp::rateLimitBucket($ip), (int) $cfg['report_max'], (int) $cfg['report_window']);

        $row = Db::name('danmaku')->where('id', $id)->field(['id', 'status'])->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }
        if ((int) $row['status'] !== 1) {
            return ReportOutcome::Closed;
        }

        if (!$this->rateLimiter->claimOnce('danmaku_report_once', 'u:' . $user->id . ':' . $id, self::REPORT_DEDUP_TTL)) {
            return ReportOutcome::Duplicate;
        }

        $this->counterBuffer->incr('danmaku_report', (string) $id, 'report', 1);

        return ReportOutcome::Counted;
    }

    /**
     * `GET /admin/danmaku`：不受 `config.danmaku.status` 影响。
     *
     * @param array<string, mixed> $query 已经过 `DanmakuAdminListValidate` 的查询参数
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function adminList(array $query): array
    {
        $page    = array_key_exists('page', $query) ? (int) $query['page'] : 1;
        $perPage = array_key_exists('per_page', $query) ? (int) $query['per_page'] : 20;

        /** @var \think\db\Query $builder */
        $builder = Db::name('danmaku');

        foreach (['vod_id', 'sid', 'nid', 'status', 'user_id'] as $key) {
            if (array_key_exists($key, $query)) {
                $builder->where($key, (int) $query[$key]);
            }
        }

        if (array_key_exists('report', $query)) {
            if ((int) $query['report'] === 0) {
                $builder->where('report', 0);
            } else {
                $builder->where('report', '>', 0);
            }
        }

        if (array_key_exists('keyword', $query) && (string) $query['keyword'] !== '') {
            // ：照 v10 `admin/controller/Danmaku.php:37-47`——关键字截到 30 字；带 `vod_id`/`user_id`
            // 前置条件（非 0）时匹配 `user_name` 或 `text`，否则只匹配 `text`（v10 为减轻无索引 LIKE 的扫描）。
            $like = '%' . mb_substr((string) $query['keyword'], 0, 30) . '%';
            if ((int) ($query['vod_id'] ?? 0) > 0 || (int) ($query['user_id'] ?? 0) > 0) {
                $builder->where(function ($q) use ($like): void {
                    $q->whereLike('user_name', $like)->whereOr('text', 'like', $like);
                });
            } else {
                $builder->where('text', 'like', $like);
            }
        }

        $total = (clone $builder)->count();
        $rows  = $builder->order('created_at', 'desc')->order('id', 'desc')
            ->page($page, $perPage)->select()->toArray();

        return [
            'items'    => array_map(self::formatAdmin(...), $rows),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * `POST /admin/danmaku/audit`：批量把待审（`status=0`）弹幕改为
     * `status=1`。
     *
     * @param array<int, int> $ids
     *
     * @return int 实际生效（此前确实是 status=0）的行数
     */
    public function audit(array $ids): int
    {
        return (int) Db::name('danmaku')->whereIn('id', $ids)->where('status', 0)->update(['status' => 1]);
    }

    /**
     * `POST /admin/danmaku/block`：批量屏蔽（`status=1` -> `0`）。
     *
     * @param array<int, int> $ids
     */
    public function block(array $ids): int
    {
        return (int) Db::name('danmaku')->whereIn('id', $ids)->where('status', 1)->update(['status' => 0]);
    }

    /**
     * `DELETE /admin/danmaku`：物理删除；`$ids === null` 即一键清空整表。
     *
     * @param array<int, int>|null $ids
     */
    public function delete(?array $ids): int
    {
        return BatchDeleteTarget::delete('danmaku', $ids);
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $cfg   `config.danmaku` 生效值
     *
     * @return array<int, array<string, mixed>>
     */
    private function queryEpisode(array $query, array $cfg): array
    {
        $limit = array_key_exists('limit', $query) ? (int) $query['limit'] : (int) $cfg['pull_limit_default'];
        $limit = max(1, min($limit, (int) $cfg['pull_limit_max']));

        return $this->episodeRows($query, $limit);
    }

    /**
     * @param array<string, mixed> $query
     * @param int                  $limit `0` = 不加 LIMIT（仅 {@see self::listLegacy()} 的 v10 语义会传 0）
     *
     * @return array<int, array<string, mixed>>
     */
    private function episodeRows(array $query, int $limit): array
    {
        $vodId = (int) $query['vod_id'];
        $sid   = (int) $query['sid'];
        $nid   = (int) $query['nid'];

        /** @var \think\db\Query $builder */
        $builder = Db::name('danmaku')
            ->where(['vod_id' => $vodId, 'sid' => $sid, 'nid' => $nid, 'status' => 1])
            ->order('play_time', 'asc')->order('id', 'asc');
        if ($limit > 0) {
            $builder->limit($limit);
        }

        /** @var array<int, array<string, mixed>> */
        return $builder->select()->toArray();
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ApiException danmaku_disabled
     */
    private function assertEnabled(): array
    {
        $cfg = $this->configService->get('danmaku');

        if (!(bool) $cfg['status']) {
            throw new ApiException(ErrorCode::DanmakuDisabled);
        }

        return $cfg;
    }

    private static function hexColorToDecimal(string $hex): int
    {
        return (int) hexdec(ltrim($hex, '#'));
    }

    /**
     * v10 `application\common\model\Danmaku::saveData()` 的 `danmaku_color`
     * 白名单校验（阶段 19L-5 批次六 D49，原判定作废，本轮照 v10 补回）：
     * 只允许 `#` 开头、3～8 位十六进制字符的颜色值（`#fff`～`#ffffffff`），
     * 防止把任意字符串写进弹幕颜色字段——消费端 DPlayer 前端会把该值直接
     * 拼进行内 CSS，不校验等于允许 CSS/属性注入。校验失败（含未传值）时
     * v10 静默替换成默认色 `#FFFFFF`，不拒绝请求，这里原样照抄，不收紧成
     * 拒绝式校验。
     */
    private static function normalizeColor(mixed $color): string
    {
        $color = is_string($color) ? trim($color) : '';

        return preg_match('/^#[0-9a-fA-F]{3,8}$/', $color) === 1 ? $color : '#FFFFFF';
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function formatPublic(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'vod_id'     => (int) $row['vod_id'],
            'sid'        => (int) $row['sid'],
            'nid'        => (int) $row['nid'],
            'user_id'    => (int) $row['user_id'],
            'user_name'  => (string) $row['user_name'],
            'play_time'  => (float) $row['play_time'],
            'type'       => (int) $row['type'],
            'color'      => (string) $row['color'],
            'text'       => (string) $row['text'],
            'created_at' => (string) $row['created_at'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function formatAdmin(array $row): array
    {
        $data           = self::formatPublic($row);
        $data['ip']     = (string) $row['ip'];
        $data['status'] = (int) $row['status'];
        $data['report'] = (int) $row['report'];

        return $data;
    }

    /**
     * 写会员动态：正文取前 200 字（v10 `mb_substr(..., 0, 200)`）；写入失败照 v10 吞掉异常
     * （`catch (\Exception $e) {}`），只记日志，不影响发送结果。
     */
    private function recordDynamic(int $userId, string $type, int $vodId, string $text, int $sourceId): void
    {
        try {
            $this->dynamicService->record($userId, $type, 1, $vodId, 0, mb_substr($text, 0, 200), ['source_id' => $sourceId]);
        } catch (Throwable $e) {
            Log::record(sprintf('%s 动态写入失败 user=%d source=%d: %s', $type, $userId, $sourceId, $e->getMessage()), 'error');
        }
    }
}
