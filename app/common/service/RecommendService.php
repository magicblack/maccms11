<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\search\MeiliMid;
use app\common\service\social\SocialRateLimiter;
use app\common\util\CacheKey;
use think\facade\Db;

/**
 * 个性化推荐（阶段 19「运维支撑与合规收尾」计划任务包 19M，v10 对照
 * `application/api/controller/Recommend.php::list()`）：登录会员按
 * `user_profile.prefer_types`（`UserProfileCalcService` 定时计算）×
 * `content_quality_score.total_score`（`ContentQualityService`/
 * `quality:rebuild` 定时计算）取 Top-N；未登录/无画像/画像候选为空时
 * 降级为全站按质量分降序的热门榜兜底，保证任何情况下都有结果（除非
 * `content_quality_score` 整表为空）。**缺省只覆盖 `vod`（`mid=1`）**，与
 * v10 完全一致（v10 `Recommend.php` 的两条查询固定 `join
 * mac_content_quality q on q.mid = 1`，从未涉及 art/manga）。
 *
 * **`mid` 参数**：可选 `mid` ∈ {1, 2, 12}（vod / art /
 * manga），缺省 1 = v10 行为，`mid=1` 的响应字段、排序、缓存键、限流、降级逐项不变。art、
 * manga 的字段按各自表输出（没有 `year`/`area`/`duration`，不用空值硬凑）；缓存域按 `mid`
 * 取 `vod`/`art`/`manga`（内容变更的 `bumpDomain` 能让对应推荐缓存失效），`mid=1` 的缓存键
 * 保持原字符串，art/manga 的键多一个 `<mid>` 分量；`mid` 不参与限流键（换 `mid` 不能绕过
 * 同 IP 的 30 次 / 60 秒）。偏好分类直接用画像的全部 `prefer_types`（`type.id` 全库唯一），
 * 偏好里没有对应模块的分类时候选为空，走降级热门榜。
 *
 * **IDOR 防护架构性达成，不需要额外代码**：v10 显式拒绝请求体/查询串里
 * 携带他人 `user_id` 参数（`Recommend.php::list()` 的 IDOR 防护小节）；
 * v11 前台鉴权本就只认 `Authorization: Bearer` 头解析出的当前登录用户
 * （`UserAuthService::resolveRequestUser()`），任何公开端点从设计上就不
 * 接受调用方指定"以谁的身份查画像"这个参数，v10 要防的那类输入在 v11 里
 * 根本不存在，因此本类不需要重复实现一遍参数黑名单校验。
 *
 * **限流**：v10 用 `SlidingWindowIpLimiter` 按 IP 60 秒最多 30 次；v11
 * 复用既有 `SocialRateLimiter`（`AdminLoginBgQueryService` 同款先例），
 * 阈值/窗口原样照抄 v10（60 秒 / 30 次）。
 *
 * **缓存**：v10 用固定 300 秒 TTL 的裸 `Cache::get/set`（key 前缀
 * `rec_types_`/`rec_popular_`）；v11 复用已登记的 `vod` 缓存域
 * （`CacheShapeDomainRegistry`，与 `VodPublicService` 共用同一个域，不
 * 新增域），任何 vod 内容变更触发的 `bumpDomain('vod')` 会顺带让本类
 * 缓存整体失效——比 v10 纯 TTL 兜底更及时（`content_quality_score` 重算
 * 不会触发 `bumpDomain('vod')`，因此质量分变化到反映到本端点仍然只能
 * 靠 TTL 过期，这一点与 v10 一致，不是新缺陷）。语言无关（不做 i18n），
 * 缓存 key 的语言段固定写 `_`（`CacheKey` 类文档「语言无关数据 <lang>
 * 段写 _」）。
 */
final class RecommendService
{
    private const RATE_LIMIT_DOMAIN = 'recommend';

    private const RATE_LIMIT_MAX = 30;

    private const RATE_LIMIT_WINDOW = 60;

    private const DEFAULT_LIMIT = 12;

    private const LIMIT_MIN = 1;

    private const LIMIT_MAX = 30;

    private const CACHE_TTL = 300;

    /** 支持的 `mid` => [主表, 输出字段（主表列，带别名前缀 v.）]；缓存域见 `cacheKeyFor()`。 */
    private const MODULES = [
        MeiliMid::VOD   => ['table' => 'vod', 'fields' => ['v.id', 'v.name', 'v.pic', 'v.score', 'v.year', 'v.area', 'v.remarks', 'v.duration', 'v.type_id']],
        MeiliMid::ART   => ['table' => 'art', 'fields' => ['v.id', 'v.name', 'v.pic', 'v.score', 'v.remarks', 'v.author', 'v.type_id']],
        MeiliMid::MANGA => ['table' => 'manga', 'fields' => ['v.id', 'v.name', 'v.pic', 'v.score', 'v.remarks', 'v.author', 'v.serial', 'v.type_id']],
    ];

    public function __construct(
        private readonly SocialRateLimiter $rateLimiter,
        private readonly CacheKey $cacheKey,
    ) {
    }

    /**
     * @return array{items: array<int, array<string, mixed>>}
     *
     * @throws \app\common\exception\ApiException too_many_requests
     */
    public function list(string $ipBucket, ?int $userId, int $limit, int $mid = MeiliMid::VOD): array
    {
        // 先于限流：非法 `mid` 与控制器的形状校验同一位置（422，不消耗限流计数）。
        if (!isset(self::MODULES[$mid])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $this->rateLimiter->assert(self::RATE_LIMIT_DOMAIN, $ipBucket, self::RATE_LIMIT_MAX, self::RATE_LIMIT_WINDOW);

        $limit = self::resolveLimit($limit);

        $preferTypeIds = $userId !== null ? $this->preferTypeIds($userId) : [];

        $items = $preferTypeIds !== [] ? $this->fetchByTypeIds($mid, $preferTypeIds, $limit) : [];
        if ($items === []) {
            $items = $this->fetchPopular($mid, $limit);
        }

        return ['items' => $items];
    }

    /**
     * `limit` 归一化（v10 `Recommend::list()` 原样口径）：`< 1` 回退
     * **默认值** {@see self::DEFAULT_LIMIT}（12），不是钳到下限 1；
     * `> 30` 才钳到上限 {@see self::LIMIT_MAX}。两次判断相互独立，不是
     * `max(min())` 那种对称钳制——照抄是为了在 `limit=0` 这类输入下与
     * v10 产生同样的结果（返回默认 12 条候选），而不是意外只返回 1 条。
     * `public static`：不依赖任何依赖注入，独立于 `list()` 直接单元测试。
     */
    public static function resolveLimit(int $limit): int
    {
        if ($limit < self::LIMIT_MIN) {
            return self::DEFAULT_LIMIT;
        }

        return min(self::LIMIT_MAX, $limit);
    }

    /**
     * 读取该会员画像里的偏好分类 id 列表（`user_profile.prefer_types`，
     * `[{type_id, w}, ...]`，见 `UserProfileCalcService::calcPreferTypes()`），
     * 无画像行/JSON 非数组/无正整数 `type_id` 时返回空数组（触发降级）。
     *
     * @return array<int, int>
     */
    private function preferTypeIds(int $userId): array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('user_profile')->where('user_id', $userId)->find();
        if ($row === null) {
            return [];
        }

        $decoded = json_decode((string) $row['prefer_types'], true);
        if (!is_array($decoded)) {
            return [];
        }

        $ids = [];
        foreach ($decoded as $entry) {
            if (!is_array($entry) || !isset($entry['type_id'])) {
                continue;
            }
            $typeId = (int) $entry['type_id'];
            if ($typeId > 0) {
                $ids[] = $typeId;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * 个性化候选：按偏好分类过滤，`total_score` 降序取 Top-N（v10
     * `fetchByTypeIds()`）。
     *
     * @param array<int, int> $typeIds
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchByTypeIds(int $mid, array $typeIds, int $limit): array
    {
        $keyIds = $typeIds;
        sort($keyIds);
        $key = $this->cacheKeyFor($mid, self::cacheScope($mid) . 'types:' . md5(implode(',', $keyIds)) . ':' . $limit);

        /** @var array<int, array<string, mixed>>|null $cached */
        $cached = $this->cacheKey->get($key);
        if ($cached !== null) {
            return $cached;
        }

        // Db::name() 的声明返回类型是 think\db\BaseQuery（无 join()），实际运行时
        // 是 think\db\Query，同 AiSuggestionService 既有的处理方式，用 @var 显式
        // 标注给 PHPStan，不改变运行时行为。
        /** @var \think\db\Query $query */
        $query = Db::name(self::MODULES[$mid]['table']);
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $query->alias('v')
            ->join('content_quality_score q', 'q.mid = ' . $mid . ' AND q.rid = v.id', 'inner')
            ->where('v.status', 1)->whereNull('v.recycled_at')
            ->whereIn('v.type_id', $typeIds)
            ->order('q.total_score', 'desc')->order('v.id', 'desc')
            ->limit($limit)
            ->field(self::MODULES[$mid]['fields'])
            ->select()->toArray();

        $items = array_map(static fn (array $row): array => self::formatItem($mid, $row), $rows);
        $this->cacheKey->put($key, $items, self::CACHE_TTL);

        return $items;
    }

    /**
     * 降级兜底：全站按 `total_score` 降序取 Top-N（v10 `fetchPopular()`）。
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchPopular(int $mid, int $limit): array
    {
        $key = $this->cacheKeyFor($mid, self::cacheScope($mid) . 'popular:' . $limit);

        /** @var array<int, array<string, mixed>>|null $cached */
        $cached = $this->cacheKey->get($key);
        if ($cached !== null) {
            return $cached;
        }

        /** @var \think\db\Query $query */
        $query = Db::name(self::MODULES[$mid]['table']);
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $query->alias('v')
            ->join('content_quality_score q', 'q.mid = ' . $mid . ' AND q.rid = v.id', 'inner')
            ->where('v.status', 1)->whereNull('v.recycled_at')
            ->order('q.total_score', 'desc')->order('v.id', 'desc')
            ->limit($limit)
            ->field(self::MODULES[$mid]['fields'])
            ->select()->toArray();

        $items = array_map(static fn (array $row): array => self::formatItem($mid, $row), $rows);
        $this->cacheKey->put($key, $items, self::CACHE_TTL);

        return $items;
    }

    /**
     * 按 `mid` 取对应内容缓存域（vod/art/manga）的键。域名必须是字面量（`CacheShapeDomainRegistryScanTest`
     * 的全仓扫描禁止动态域），所以这里写成三条字面量调用，而不是 `make(MODULES[$mid]['domain'], ...)`。
     */
    private function cacheKeyFor(int $mid, string $suffix): string
    {
        return match ($mid) {
            MeiliMid::ART   => $this->cacheKey->make('art', '_', $suffix),
            MeiliMid::MANGA => $this->cacheKey->make('manga', '_', $suffix),
            default         => $this->cacheKey->make('vod', '_', $suffix),
        };
    }

    /**
     * 缓存键前缀：`mid=1` 保持升级前的原字符串（不让旧缓存白白失效），art / manga 多一个 `<mid>` 分量。
     */
    private static function cacheScope(int $mid): string
    {
        return $mid === MeiliMid::VOD ? 'recommend:' : 'recommend:' . $mid . ':';
    }

    /**
     * 只保留公开字段（v10 `formatVodRows()`），字段命名沿用 v11
     * `VodPublicService` 既定的无前缀风格（`id`/`name`/`pic`…），不照抄
     * v10 的 `vod_id`/`vod_name` 前缀命名——本端点是 v11 新增端点，没有
     * 需要兼容的既有客户端。
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function formatItem(int $mid, array $row): array
    {
        if ($mid === MeiliMid::ART || $mid === MeiliMid::MANGA) {
            $item = [
                'id'      => (int) $row['id'],
                'name'    => (string) $row['name'],
                'pic'     => (string) $row['pic'],
                'score'   => (float) $row['score'],
                'remarks' => (string) $row['remarks'],
                'author'  => (string) $row['author'],
            ];
            if ($mid === MeiliMid::MANGA) {
                $item['serial'] = (string) $row['serial'];
            }
            $item['type_id'] = (int) $row['type_id'];

            return $item;
        }

        return [
            'id'       => (int) $row['id'],
            'name'     => (string) $row['name'],
            'pic'      => (string) $row['pic'],
            'score'    => (float) $row['score'],
            'year'     => (int) $row['year'],
            'area'     => (string) $row['area'],
            'remarks'  => (string) $row['remarks'],
            'duration' => (string) $row['duration'],
            'type_id'  => (int) $row['type_id'],
        ];
    }
}
