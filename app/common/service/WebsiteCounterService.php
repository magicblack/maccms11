<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\buffer\CounterBuffer;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\util\CacheKey;
use app\common\util\HitsRoller;
use think\facade\Db;

/**
 * 前台网址点击/带回流量计数接入（阶段 4D「前台与计数」计划）：
 * `POST /api/websites/{id}/hit` 与 `POST /api/websites/{id}/visit`。
 * 业务逻辑只到「校验可见性 → 调用 `CounterBuffer::incr()`」为止，具体累加
 * 与落库延后到缓冲刷写（`WebsiteHitsFlusher`/`WebsiteRefererFlusher`）。
 *
 * `visit` 服务端不做 302 跳转，返回体不含目标 URL 以外的内容（目标 URL 由
 * 详情接口的 `jump_url` 已给出，前端自行跳转，4D 计划正文明确要求）。
 *
 * `visit` 是 v11 里唯一会累加来路计数 `website_referer` 的入口，对应 v10 `ajax/referer`（`application/index/controller/Ajax.php:376`）：
 * 先过 v10 `Website::visit()`（`application/common/model/Website.php:645-672`）——同一 IP 当日只记 1 次、写一行 `visit`
 * （`user_id=0`，`referer` = 来访网址），不通过就**不累加**计数。v10 的上限读 `website.refer_visit_num`，
 * 但出厂配置与后台都没有这个键，恒为空 → 1，所以这里固定为 1。
 * 可见性口径同 `WebsitePublicService`：`status=1 AND recycled_at IS NULL`，
 * 不看所属分类是否隐藏。
 */
final class WebsiteCounterService
{
    private const CACHE_TTL = 300;

    /** v10 `website.refer_visit_num` 恒为空，`empty()` 按 1（见类文档）。 */
    private const REFER_VISIT_DAILY_LIMIT = 1;

    public function __construct(
        private readonly CounterBuffer $counterBuffer,
        private readonly CacheKey $cacheKey,
        private readonly VisitRecordService $visitRecordService,
    ) {
    }

    /**
     * 只有可见网址才计数，不可见（含不存在）一律 404，不区分「存在但不可见」。
     *
     * @return array{hits: int, hits_day: int, hits_week: int, hits_month: int} 计数后的四个点击数（落库快照 + 本次）
     */
    public function hit(int $id): array
    {
        if (!$this->isVisible($id)) {
            throw new ApiException(ErrorCode::NotFound);
        }

        // ：回显计数（v10 `ajax/hits`），快照必须在 incr 之前读，见 HitsRoller。
        $snapshot = HitsRoller::snapshot('website', $id);
        $pending  = $this->counterBuffer->peek('website_hits', (string) $id, 'hits');
        $this->counterBuffer->incr('website_hits', (string) $id, 'hits');

        return HitsRoller::roll($snapshot, $snapshot['hits_at'], time(), $pending);
    }

    /**
     * @param string $url   来访网址（v10 `document.referrer`）；为空时记该网址的 `jump_url`
     * @param bool   $count 是否累加来路计数（v10 `ajax/referer` 只在 `type=update` 时累加，来访记录照写，）
     *
     * @return bool 是否记下了这次来访（同一 IP 当日超出上限或写入失败为 false，此时也不累加计数）
     */
    public function visit(int $id, string $ip, string $url = '', bool $count = true): bool
    {
        if (!$this->isVisible($id)) {
            throw new ApiException(ErrorCode::NotFound);
        }

        if ($url === '') {
            $url = (string) Db::name('website')->where('id', $id)->value('jump_url');
        }

        if ($this->visitRecordService->record('website_referer_visit', 0, $ip, $url, self::REFER_VISIT_DAILY_LIMIT) === 0) {
            return false;
        }

        if ($count) {
            $this->counterBuffer->incr('website_referer', (string) $id, 'referer');
        }

        return true;
    }

    /**
     * v10 `ajax/referer` 按来路域名找网址（`Ajax.php:366-368`）：`jump_url LIKE 'http://<domain>%' OR LIKE 'https://<domain>%'`，
     * 取第一条（不看状态，同 v10 `infoData()`；可见性由 {@see visit()} 判）。`domain` 里的 `%`、`_`、`\` 按字面量匹配
     * （v10 直接拼进 LIKE，偏离类别 2）。
     */
    public function findIdByJumpDomain(string $domain): ?int
    {
        $literal = addcslashes($domain, '%_\\');
        $id      = Db::name('website')
            ->whereNull('recycled_at')
            ->where(function ($query) use ($literal): void {
                $query->whereLike('jump_url', 'http://' . $literal . '%')->whereOr('jump_url', 'like', 'https://' . $literal . '%');
            })
            ->order('id', 'asc')
            ->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * 来路计数快照 + 本次，按 v10 日/周/月滚动（`Ajax.php:381-418`）；`$count=false` 时原样返回快照。
     *
     * @return array{referer: int, referer_day: int, referer_week: int, referer_month: int}
     */
    public function refererCounts(int $id, bool $count): array
    {
        /** @var array<string, mixed>|null $row */
        $row     = Db::name('website')->where('id', $id)->field(['referer', 'referer_day', 'referer_week', 'referer_month', 'referer_at'])->find();
        $hits    = ['hits' => (int) ($row['referer'] ?? 0), 'hits_day' => (int) ($row['referer_day'] ?? 0), 'hits_week' => (int) ($row['referer_week'] ?? 0), 'hits_month' => (int) ($row['referer_month'] ?? 0)];
        $pending = $this->counterBuffer->peek('website_referer', (string) $id, 'referer');
        if ($count) {
            $at   = is_string($row['referer_at'] ?? null) ? strtotime((string) $row['referer_at']) : false;
            $hits = HitsRoller::roll($hits, $at === false ? 0 : $at, time(), $pending);
        } elseif ($pending > 0) {
            $hits = array_map(static fn (int $v): int => $v + $pending, $hits);
        }

        return ['referer' => $hits['hits'], 'referer_day' => $hits['hits_day'], 'referer_week' => $hits['hits_week'], 'referer_month' => $hits['hits_month']];
    }

    private function isVisible(int $id): bool
    {
        $key    = $this->cacheKey->make('website', '_', 'hit-visible:' . $id);
        $cached = $this->cacheKey->get($key);
        if ($cached !== null) {
            return (bool) $cached;
        }

        $row = Db::name('website')->where('id', $id)->field(['status', 'recycled_at'])->find();

        $visible = $row !== null
            && (int) $row['status'] === 1
            && $row['recycled_at']  === null;

        $this->cacheKey->put($key, $visible, self::CACHE_TTL);

        return $visible;
    }
}
