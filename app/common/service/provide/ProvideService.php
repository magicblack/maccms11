<?php

declare(strict_types=1);

namespace app\common\service\provide;

use app\common\cache\RawRedis;
use app\common\cache\RedisCommandException;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\collect\PlayListCodec;
use app\common\service\ConfigService;
use app\common\util\CacheKey;
use app\common\util\ImageProtocol;
use RedisException;
use think\cache\Driver;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

/**
 * 对外供应（阶段 8「采集与数据交换」计划任务包 8C「对外供应 + 外部接收」）：
 * `GET /api/provide/{vod|art|manga}`，v10 legacy 资源站协议
 * （`ac=list|videolist|detail`，参数 `t`/`h`/`ids`/`wd`/`pg`/`pagesize`），
 * 字段名按内容类型分别兼容 v10 `Provide.php` 的 `vod_*`/`art_*` 前缀（v10
 * 没有 manga 供应协议，`manga_*` 前缀是本仓库按同一模式类比新增，非移植）。
 *
 * 与 `VodPublicService`/`ArtPublicService`/`MangaPublicService`（面向本站
 * 前台/主题，字段名与鉴权/受限判定均是 v11 自己的一套契约）是两个不同的
 * 数据面：本类专门服务"把内容喂给别的 maccms 站点采集"这一外部协议，只按
 * `status=1 AND recycled_at IS NULL` 过滤已发布内容，不叠加密码/积分/
 * 会员组限制（那是本站访客维度的限制，不适用于站点对站点的供应关系）。
 *
 * 响应信封仍走本仓库统一的 `SuccessEnvelope`/`ErrorEnvelope`
 * （`data.items`/`data.pagination`）——"字段名兼容 maccms 协议"只体现在
 * `items` 内部各条目的字段命名与 `$$$/#/$` 编码上，不改写顶层信封结构；
 * `at=xml` 时顶层直接是合法 XML（该格式没有信封的概念）。这是本任务包的
 * 一处明确设计取舍：错误响应（401/403/429/422）复用全站统一的失败信封与
 * 异常渲染，不必为这一个端点family 单独维护一套 v10 裸文本错误格式
 * （`echo 'closed'`），从而免费获得 `trace_id`/`X-Trace-Id`/多语言
 * `message` 与 `ExceptionHandle` 的一致处理。
 *
 * 缓存复用 `VodService`/`ArtService`/`MangaService` 已有的 `vod`/`art`/
 * `manga` 缓存域（`CacheKey`）——内容创建/更新已经会 `bumpDomain()`，供应
 * 缓存 key 挂在同一个域下即可自动跟随失效，不需要新开一个缓存域、也不需要
 * 改动三个内容 Service。
 */
final class ProvideService
{
    private const MID = ['vod' => 1, 'art' => 2, 'manga' => 12];

    private const DEFAULT_PAGE_SIZE = 20;
    private const MAX_PAGE_SIZE     = 100;

    /** 供应端点限流：60 秒窗口内每个来源 IP 最多 120 次（与内容接口一致的量级）。 */
    private const RATE_LIMIT_WINDOW = 60;
    private const RATE_LIMIT_MAX    = 120;

    private const INCR_FIXED_WINDOW_LUA = <<<'LUA'
        local count = redis.call('INCR', KEYS[1])
        if count == 1 then
            redis.call('EXPIRE', KEYS[1], ARGV[1])
        end
        return count
        LUA;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly CacheKey $cacheKey,
    ) {
    }

    /**
     * @param array<string, mixed> $query 原始查询参数（`ac`/`t`/`h`/`ids`/`wd`/`pg`/`pagesize`/`key`）
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     *
     * @throws ApiException provide_disabled / unauthenticated / too_many_requests
     */
    public function query(string $type, array $query, string $clientIp): array
    {
        $mid = self::MID[$type] ?? throw new \InvalidArgumentException('不支持的类型：' . $type);

        $cfg = $this->configService->get('provide');

        if (!$cfg['enabled_' . $type]) {
            throw new ApiException(ErrorCode::ProvideDisabled);
        }

        $this->assertAuthorized($cfg, $type, (string) ($query['key'] ?? ''));
        $this->assertRateLimit('provide', $type, $clientIp);

        $ac      = in_array($query['ac'] ?? '', ['videolist', 'detail'], true) ? (string) $query['ac'] : 'list';
        $rich    = $ac !== 'list';
        $page    = max(1, (int) ($query['pg'] ?? 1));
        $perPage = self::normalizePageSize($query['pagesize'] ?? null);

        $filters = $this->normalizeFilters($cfg, $type, $query);

        $cacheMinutes = (int) $cfg['cache_minutes_' . $type];
        if ($cacheMinutes <= 0) {
            return $this->build($type, $mid, $rich, $filters, $page, $perPage);
        }

        $rest = 'provide:' . $ac . ':' . $this->filterCacheRest($filters, $page, $perPage);
        $key  = $this->cacheKey->make($type, '_', $rest);

        /** @var array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}|null $cached */
        $cached = $this->cacheKey->get($key);
        if ($cached !== null) {
            return $cached;
        }

        $result = $this->build($type, $mid, $rich, $filters, $page, $perPage);
        $this->cacheKey->put($key, $result, $cacheMinutes * 60);

        return $result;
    }

    /**
     * @param array<string, mixed> $cfg
     */
    private function assertAuthorized(array $cfg, string $type, string $providedKey): void
    {
        if (!$cfg['auth_' . $type]) {
            return;
        }

        $token = (string) $cfg['token_' . $type];

        // token 未配置时按"任何 key 都不匹配"处理，不能因为空串而意外放行
        // （`hash_equals('', '')` 恒真，必须显式排除）。
        if ($token === '' || !hash_equals($token, $providedKey)) {
            throw new ApiException(ErrorCode::Unauthenticated);
        }
    }

    /**
     * 固定窗口限流，供应/接收各自独立 key 前缀（计划要求"各自独立限流键"）。
     * Lua 脚本与 `ttl()` 的写法同
     * `UserRecordService::incrementFixedWindow()`/`ttl()`
     * 逐字一致（该类类文档已解释过为什么不抽公共基类：诉求会分叉，各自
     * 独立实现），本类是又一处独立实现。
     *
     * @throws ApiException too_many_requests
     */
    private function assertRateLimit(string $family, string $type, string $clientIp): void
    {
        $key   = 'ratelimit:' . $family . ':' . $type . ':' . $clientIp;
        $count = $this->incrementFixedWindow($key, self::RATE_LIMIT_WINDOW);

        if ($count > self::RATE_LIMIT_MAX) {
            $retryAfter = $this->ttl($key);

            throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) max(1, $retryAfter)]);
        }
    }

    /**
     * 阶段 19V-3：Valkey 不可用时 fail-closed（作者裁定 2026-09-25，见
     * `SocialRateLimiter` 类文档「阶段 19V-3」一节同一裁定的完整论证）——
     * 供应端点限流在 Valkey 挂起时判定为"已超限"，返回既有 429，不再让
     * `RedisException` 冒泡成 500。统一入口负责请求内短路，命令级失败同样判定超限。
     *
     * @throws ApiException too_many_requests
     */
    private function incrementFixedWindow(string $key, int $window): int
    {
        $store       = $this->store();
        $prefixedKey = $store->getCacheKey($key);

        try {
            /** @var int $count */
            $count = RawRedis::run($store, static function (\Redis $redis) use ($prefixedKey, $window): int {
                $result = $redis->eval(self::INCR_FIXED_WINDOW_LUA, [$prefixedKey, (string) $window], 1);
                if ($result === false) {
                    throw new RedisCommandException('供应限流计数失败');
                }

                return (int) $result;
            });
        } catch (RedisException|RedisCommandException $e) {
            self::logFailClosed($key, $e->getMessage());

            throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) $window]);
        }

        return (int) $count;
    }

    private static function logFailClosed(string $key, string $reason): void
    {
        Log::record(
            sprintf('ProvideService 限流计数在 Valkey 不可用时判定为已超限（fail-closed）key=%s：%s', $key, $reason),
            'warning',
        );
    }

    private function ttl(string $key): int
    {
        $prefixedKey = $this->store()->getCacheKey($key);
        try {
            $ttl = RawRedis::run($this->store(), static function (\Redis $redis) use ($prefixedKey): int {
                /** @var int|false $result */
                $result = $redis->ttl($prefixedKey);
                if ($result === false) {
                    throw new RedisCommandException('读取供应限流过期时间失败');
                }

                return $result;
            });
        } catch (RedisException|RedisCommandException) {
            return self::RATE_LIMIT_WINDOW;
        }

        return $ttl > 0 ? $ttl : self::RATE_LIMIT_WINDOW;
    }

    private function store(): Driver
    {
        return Cache::store('redis');
    }

    private static function normalizePageSize(mixed $raw): int
    {
        $size = (int) ($raw ?? self::DEFAULT_PAGE_SIZE);
        if ($size <= 0) {
            $size = self::DEFAULT_PAGE_SIZE;
        }

        return min($size, self::MAX_PAGE_SIZE);
    }

    /**
     * @param array<string, mixed> $cfg
     * @param array<string, mixed> $query
     *
     * @return array{type_ids: array<int, int>, t: ?int, ids: array<int, int>, h: ?int, wd: ?string}
     */
    private function normalizeFilters(array $cfg, string $type, array $query): array
    {
        /** @var array<int, string> $whitelistRaw */
        $whitelistRaw = (array) $cfg['type_ids_' . $type];
        $whitelist    = array_values(array_map('intval', $whitelistRaw));

        $t = null;
        if (!empty($query['t'])) {
            $candidate = (int) $query['t'];
            // 同 v10 语义：`t` 只有落在白名单内（或白名单为空即不限定）才
            // 生效，否则整个 `t` 筛选被忽略（不是 422，供应协议对非法/越权
            // 的筛选参数一律"当作没传"，与内部 API 的严格 422 校验是两套
            // 口径——外部协议不能假设调用方完全遵循本仓库的参数约定）。
            if ($whitelist === [] || in_array($candidate, $whitelist, true)) {
                $t = $candidate;
            }
        }

        $ids = [];
        if (!empty($query['ids']) && is_string($query['ids'])) {
            foreach (explode(',', $query['ids']) as $id) {
                if (ctype_digit(trim($id))) {
                    $ids[] = (int) trim($id);
                }
            }
        }

        $h = null;
        if (!empty($query['h']) && ctype_digit((string) $query['h'])) {
            $h = (int) $query['h'];
        }

        $wd = null;
        if (!empty($query['wd']) && is_string($query['wd'])) {
            $wd = $query['wd'];
        }

        return ['type_ids' => $whitelist, 't' => $t, 'ids' => $ids, 'h' => $h, 'wd' => $wd];
    }

    /**
     * @param array<string, mixed> $filters
     */
    private function filterCacheRest(array $filters, int $page, int $perPage): string
    {
        $normalized             = $filters;
        $normalized['page']     = $page;
        $normalized['per_page'] = $perPage;
        ksort($normalized);

        return hash('sha256', (string) json_encode($normalized));
    }

    /**
     * @param array{type_ids: array<int, int>, t: ?int, ids: array<int, int>, h: ?int, wd: ?string} $filters
     *
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}
     */
    private function build(string $type, int $mid, bool $rich, array $filters, int $page, int $perPage): array
    {
        $table = $type;

        /** @var \think\db\Query $query */
        $query = Db::name($table)->where('status', 1)->whereNull('recycled_at');

        if ($filters['type_ids'] !== []) {
            $query->whereIn('type_id', $filters['type_ids']);
        }
        if ($filters['t'] !== null) {
            $query->where('type_id', $filters['t']);
        }
        if ($filters['ids'] !== []) {
            $query->whereIn('id', $filters['ids']);
        }
        if ($filters['h'] !== null) {
            $query->whereTime('updated_at', '>=', date('Y-m-d H:i:s', time() - $filters['h'] * 3600));
        }
        if ($filters['wd'] !== null) {
            $query->where('name', 'like', '%' . $filters['wd'] . '%');
        }

        $query->order('updated_at', 'desc')->order('id', 'desc');

        $total = (clone $query)->count();
        $rows  = $query->page($page, $perPage)->select()->toArray();

        $siteUrl  = (string) $this->configService->get('site')['url'];
        $typeMap  = $this->typeNames($mid);
        $protocol = ImageProtocol::fromConfig($this->configService);

        $items = array_map(
            fn (array $row): array => match ($type) {
                'vod'   => $this->formatVod(self::macPic($row, $protocol), $rich, $typeMap, $siteUrl),
                'art'   => $this->formatArt(self::macPic($row, $protocol), $rich, $typeMap, $siteUrl),
                'manga' => $this->formatManga(self::macPic($row, $protocol), $rich, $typeMap, $siteUrl),
                default => throw new \InvalidArgumentException('不支持的类型：' . $type),
            },
            $rows,
        );

        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }

    /**
     * @return array<int, string>
     */
    private function typeNames(int $mid): array
    {
        return Db::name('type')->where('mid', $mid)->column('name', 'id');
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, string>   $typeMap
     *
     * @return array<string, mixed>
     */
    private function formatVod(array $row, bool $rich, array $typeMap, string $siteUrl): array
    {
        $id = (int) $row['id'];

        $item = [
            'vod_id'        => $id,
            'type_id'       => (int) $row['type_id'],
            'type_name'     => $typeMap[(int) $row['type_id']] ?? '',
            'vod_name'      => (string) $row['name'],
            'vod_en'        => (string) $row['en'],
            'vod_time'      => (string) $row['updated_at'],
            'vod_remarks'   => (string) $row['remarks'],
            'vod_play_from' => '',
        ];

        [$flags, $playUrl]     = $this->buildPlayList($id);
        $item['vod_play_from'] = implode(',', $flags);

        if (!$rich) {
            return $item;
        }

        $item['vod_pic']      = self::absoluteUrl((string) $row['pic'], $siteUrl);
        $item['vod_lang']     = (string) $row['lang'];
        $item['vod_area']     = (string) $row['area'];
        $item['vod_year']     = (int) $row['year'];
        $item['vod_state']    = (string) $row['state'];
        $item['vod_actor']    = implode(',', $this->personNames($id, 1));
        $item['vod_director'] = implode(',', $this->personNames($id, 2));
        $item['vod_content']  = (string) $row['content'];
        $item['vod_play_url'] = $playUrl;

        return $item;
    }

    /**
     * @return array{0: array<int, string>, 1: string}
     */
    private function buildPlayList(int $vodId): array
    {
        $sources = Db::name('vod_play_source')->where('vod_id', $vodId)->order('sid', 'asc')->select()->toArray();
        if ($sources === []) {
            return [[], ''];
        }

        $sourceIds = array_map(static fn (array $s): int => (int) $s['id'], $sources);
        $urls      = Db::name('vod_play_url')->whereIn('source_id', $sourceIds)->order('sid', 'asc')->order('nid', 'asc')->select()->toArray();

        $urlsBySource = [];
        foreach ($urls as $url) {
            $urlsBySource[(int) $url['source_id']][] = ['name' => (string) $url['name'], 'url' => (string) $url['url']];
        }

        $flags  = [];
        $groups = [];
        foreach ($sources as $source) {
            $flags[]  = (string) $source['flag'];
            $groups[] = PlayListCodec::encodeEpisodes($urlsBySource[(int) $source['id']] ?? []);
        }

        return [$flags, PlayListCodec::joinGroups($groups)];
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, string>   $typeMap
     *
     * @return array<string, mixed>
     */
    private function formatArt(array $row, bool $rich, array $typeMap, string $siteUrl): array
    {
        $item = [
            'art_id'      => (int) $row['id'],
            'type_id'     => (int) $row['type_id'],
            'type_name'   => $typeMap[(int) $row['type_id']] ?? '',
            'art_name'    => (string) $row['name'],
            'art_en'      => (string) $row['en'],
            'art_time'    => (string) $row['updated_at'],
            'art_author'  => (string) $row['author'],
            'art_remarks' => (string) $row['remarks'],
            'art_pic'     => self::absoluteUrl((string) $row['pic'], $siteUrl),
        ];

        if ($rich) {
            $item['art_content'] = (string) ($row['content'] ?? '');
        }

        return $item;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, string>   $typeMap
     *
     * @return array<string, mixed>
     */
    private function formatManga(array $row, bool $rich, array $typeMap, string $siteUrl): array
    {
        $id = (int) $row['id'];

        $item = [
            'manga_id'      => $id,
            'type_id'       => (int) $row['type_id'],
            'type_name'     => $typeMap[(int) $row['type_id']] ?? '',
            'manga_name'    => (string) $row['name'],
            'manga_en'      => (string) $row['en'],
            'manga_time'    => (string) $row['updated_at'],
            'manga_author'  => (string) $row['author'],
            'manga_remarks' => (string) $row['remarks'],
            'manga_pic'     => self::absoluteUrl((string) $row['pic'], $siteUrl),
        ];

        if (!$rich) {
            return $item;
        }

        $item['manga_content'] = (string) ($row['content'] ?? '');

        [$froms, $chapterUrl]       = $this->buildChapterList($id);
        $item['manga_chapter_from'] = implode(',', $froms);
        $item['manga_chapter_url']  = $chapterUrl;

        return $item;
    }

    /**
     * `manga_chapter` 一行即"一条来源线路的一章"，没有像 `vod_play_source`
     * 那样独立的 `flag` 字典列——按 `sid` 分组，组标签直接用 `sid` 的十进制
     * 字符串（本仓库范围内自洽即可，manga 供应协议本就是类比新增，没有
     * v10 原文可对照，见类文档）。
     *
     * @return array{0: array<int, string>, 1: string}
     */
    private function buildChapterList(int $mangaId): array
    {
        $rows = Db::name('manga_chapter')->where('manga_id', $mangaId)->order('sid', 'asc')->order('nid', 'asc')->select()->toArray();
        if ($rows === []) {
            return [[], ''];
        }

        $bySid = [];
        foreach ($rows as $row) {
            $bySid[(int) $row['sid']][] = ['name' => (string) $row['name'], 'url' => (string) $row['url']];
        }

        $froms  = [];
        $groups = [];
        foreach ($bySid as $sid => $episodes) {
            $froms[]  = (string) $sid;
            $groups[] = PlayListCodec::encodeEpisodes($episodes);
        }

        return [$froms, PlayListCodec::joinGroups($groups)];
    }

    /**
     * @return array<int, string>
     */
    private function personNames(int $vodId, int $role): array
    {
        // 仅 vod 使用（`vod_person.role`：1=演员 2=导演）。
        return Db::name('vod_person')->where('vod_id', $vodId)->where('role', $role)->order('sort', 'asc')->column('name');
    }

    /**
     * ：`mac:` 开头的封面换成 `upload.protocol`（同 v10 `mac_url_img()`），之后按绝对地址原样输出。
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function macPic(array $row, string $protocol): array
    {
        if (is_string($row['pic'] ?? null) && str_starts_with($row['pic'], 'mac:')) {
            $row['pic'] = ImageProtocol::apply($row['pic'], $protocol);
        }

        return $row;
    }

    private static function absoluteUrl(string $pic, string $siteUrl): string
    {
        if ($pic === '' || preg_match('#^https?://#i', $pic) === 1 || str_starts_with($pic, '//')) {
            return $pic;
        }

        // ：v10 `upload/` 相对路径输出对象存储公开地址（站点地址上没有这些文件）。
        $legacy = \app\common\util\LegacyUploadUrl::resolve($pic) ?? \app\common\util\LegacyUploadUrl::resolveRooted($pic, \app\common\util\InstallDir::current());
        if ($legacy !== null) {
            return $legacy;
        }

        if ($siteUrl === '') {
            return $pic;
        }

        return rtrim($siteUrl, '/') . '/' . ltrim($pic, '/');
    }
}
