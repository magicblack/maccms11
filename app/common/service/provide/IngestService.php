<?php

declare(strict_types=1);

namespace app\common\service\provide;

use app\common\cache\RawRedis;
use app\common\cache\RedisCommandException;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\collect\CollectImageDispatcher;
use app\common\service\collect\CollectIngestService;
use app\common\service\ConfigService;
use RedisException;
use think\cache\Driver;
use think\facade\Cache;
use think\facade\Db;

/**
 * 外部接收入库（阶段 8「采集与数据交换」计划任务包 8C「对外供应 +
 * 外部接收」，v11 取舍第 10 条）：`POST /api/ingest/{vod|art|manga}`，
 * payload 字段名同 `ProvideService` 对应类型的供应字段（`vod_name`/
 * `art_name`/`manga_name` 等），单次最多 50 条，逐条同步返回结果。
 *
 * 入库走 `CollectIngestService::ingestItem()`——与后台资源站采集
 * （阶段 8B）共用同一条管线，不复制过滤/去重/更新规则（计划要求）。
 * 该管线的入参是"资源站原始 `collect` 行 + 标准化条目"，本类只负责：
 *
 * 1. 从 `config.provide` 读取 `ingest_opt_<type>`/`ingest_inrule_<type>`/
 *    `ingest_uprule_<type>`，拼成一份合成的 `collect` 行（`id=0`，不落库，
 *    `filter`/`filter_from`/`filter_year` 恒不限定，`urlrole` 取全站
 *    `collect.urlrole`，漫画仍按共用管线的来源追加规则处理）。
 * 2. 校验 payload 携带的 `type_id`（本站分类 id，直接给出，不走远端 id
 *    绑定——计划原文"接收端需要分类 ID 直接给本地 type_id"）存在且模块
 *    与目标内容类型一致；校验通过才把它放进合成行的 `binding` 里，
 *    否则整条按 `CollectIngestService` 既有的"未绑定分类"语义自然落
 *    `skipped`（`binding` 里没有这个 key），不用另开错误码。
 * 3. 把 `vod_*`/`art_*`/`manga_*` 字段映射成 `CollectIngestService` 要求的
 *    标准化条目（`name`/`year`/`area`/…），字段字典与
 *    `CollectSourceClient::normalizeJsonItem()` 一致但键名前缀按类型区分
 *    （计划"payload 同 provide 字段"，provide 本身对三种类型分别用
 *    `vod_*`/`art_*`/`manga_*` 前缀，见 `ProvideService` 类文档）。
 *
 * 漫画接受 manga_play_from/url 并复用共用管线的来源追加规则。
 */
final class IngestService
{
    private const MID = ['vod' => 1, 'art' => 2, 'manga' => 12];

    /** 单次请求最多接受的条目数（计划验收标准 8）。 */
    public const MAX_ITEMS = 50;

    /** 接收端点限流：60 秒窗口内每个来源 IP 最多 30 次（写入路径，收紧于供应）。 */
    private const RATE_LIMIT_WINDOW = 60;
    private const RATE_LIMIT_MAX    = 30;

    private const INCR_FIXED_WINDOW_LUA = <<<'LUA'
        local count = redis.call('INCR', KEYS[1])
        if count == 1 then
            redis.call('EXPIRE', KEYS[1], ARGV[1])
        end
        return count
        LUA;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly CollectIngestService $collectIngestService,
        private readonly CollectImageDispatcher $imageDispatcher,
    ) {
    }

    /**
     * @param array<mixed> $body 请求体解码后的原始数组
     *
     * @return array<int, array{index: int, outcome: string, id: ?int, message: ?string}>
     *
     * @throws ApiException unauthenticated / too_many_requests / validation_failed
     */
    public function ingest(string $type, array $body, string $providedKey, string $clientIp): array
    {
        $mid = self::MID[$type] ?? throw new \InvalidArgumentException('不支持的类型：' . $type);

        $cfg = $this->configService->get('provide');
        $this->assertAuthorized($cfg, $type, $providedKey);
        $this->assertRateLimit($type, $clientIp);

        $items = $this->assertValidItems($body);

        $collectRow = $this->buildCollectRow($mid, $cfg, $type);

        $results = [];
        foreach ($items as $index => $raw) {
            if (!is_array($raw)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }

            $typeId = (int) ($raw['type_id'] ?? 0);
            $row    = $collectRow;
            if ($typeId > 0 && $this->typeIdValid($typeId, $mid)) {
                $row['binding'] = json_encode([(string) $typeId => $typeId]);
            }

            $item = $this->mapItem($type, $typeId, $raw);

            $outcome = $this->collectIngestService->ingestItem($row, $item);
            // ：照 v10 receive 按全站 `collect.sync_pic_<类型>` 下载封面（没有资源站行，跟随全站）。
            $this->imageDispatcher->dispatchIngestResult(0, $outcome);

            $results[] = [
                'index'   => $index,
                'outcome' => $outcome['outcome'],
                'id'      => $outcome['id'],
                'message' => $outcome['message'],
            ];
        }

        return $results;
    }

    /**
     * @param array<string, mixed> $cfg
     */
    private function assertAuthorized(array $cfg, string $type, string $providedKey): void
    {
        // 接收必须鉴权，没有"关闭"开关（计划原文）：token 未配置时任何 key
        // 都无法通过，等价于关闭，见 `config.provide` 定义处的说明。
        $token = (string) $cfg['ingest_token_' . $type];

        if ($token === '' || !hash_equals($token, $providedKey)) {
            throw new ApiException(ErrorCode::Unauthenticated);
        }
    }

    /**
     * Lua 脚本与 `ttl()` 的写法同
     * `UserRecordService::incrementFixedWindow()`/`ttl()` 逐字一致（该类
     * 类文档已解释过为什么不抽公共基类），本类是又一处独立实现。
     *
     * @throws ApiException too_many_requests
     */
    private function assertRateLimit(string $type, string $clientIp): void
    {
        try {
            $key   = 'ratelimit:ingest:' . $type . ':' . $clientIp;
            $count = $this->incrementFixedWindow($key, self::RATE_LIMIT_WINDOW);

            if ($count > self::RATE_LIMIT_MAX) {
                $retryAfter = $this->ttl($key);

                throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) max(1, $retryAfter)]);
            }
        } catch (RedisException|RedisCommandException) {
            throw new ApiException(ErrorCode::TooManyRequests, null, ['Retry-After' => (string) self::RATE_LIMIT_WINDOW]);
        }
    }

    private function incrementFixedWindow(string $key, int $window): int
    {
        $prefixedKey = $this->store()->getCacheKey($key);

        $store = $this->store();
        /** @var int|false $count */
        $count = RawRedis::run($store, function (\Redis $handler) use ($prefixedKey, $window) {
            $result = $handler->eval(self::INCR_FIXED_WINDOW_LUA, [$prefixedKey, (string) $window], 1);
            if ($result === false) {
                throw new RedisCommandException('接收限流计数失败');
            }

            return $result;
        });

        return (int) $count;
    }

    private function ttl(string $key): int
    {
        $prefixedKey = $this->store()->getCacheKey($key);
        $store       = $this->store();
        $ttl         = RawRedis::run($store, function (\Redis $handler) use ($prefixedKey) {
            $result = $handler->ttl($prefixedKey);
            if ($result === false) {
                throw new RedisCommandException('接收限流 TTL 读取失败');
            }

            return $result;
        });

        return $ttl > 0 ? $ttl : self::RATE_LIMIT_WINDOW;
    }

    private function store(): Driver
    {
        return Cache::store('redis');
    }


    /**
     * @param array<mixed> $body
     *
     * @return array<int, mixed>
     */
    private function assertValidItems(array $body): array
    {
        $items = $body['items'] ?? null;

        if (!is_array($items) || !array_is_list($items) || $items === [] || count($items) > self::MAX_ITEMS) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $items;
    }

    private function typeIdValid(int $typeId, int $mid): bool
    {
        $row = Db::name('type')->where('id', $typeId)->find();

        return $row !== null && (int) $row['mid'] === $mid;
    }

    /**
     * 合成一份 `CollectIngestService::ingestItem()` 期望的 `collect` 行
     * （见类文档第 1 点）。`id=0` 是哨兵值——`CollectIngestService` 本身
     * 不会把这份合成行落库，只读取其中的规则字段。
     *
     * @param array<string, mixed> $cfg
     *
     * @return array<string, mixed>
     */
    private function buildCollectRow(int $mid, array $cfg, string $type): array
    {
        return [
            'id'          => 0,
            'mid'         => $mid,
            'filter'      => 0,
            'filter_from' => json_encode([]),
            'filter_year' => json_encode([]),
            'opt'         => (int) $cfg['ingest_opt_' . $type],
            'binding'     => json_encode([]),
            'inrule'      => json_encode((array) $cfg['ingest_inrule_' . $type]),
            'uprule'      => json_encode((array) $cfg['ingest_uprule_' . $type]),
            // ：v10 receive 走全站 `collect.vod.urlrole`（`Collect.php:1030`），v11 落在 `collect.urlrole`。
            'urlrole' => $mid === CollectIngestService::MID_VOD ? (int) $this->configService->get('collect')['urlrole'] : 0,
        ];
    }

    /**
     * 把 `vod_*`/`art_*`/`manga_*` payload 映射成 `CollectIngestService`
     * 标准化条目（字段字典同 `CollectSourceClient::normalizeJsonItem()`）。
     *
     * @param array<string, mixed> $raw
     *
     * @return array<string, string>
     */
    private function mapItem(string $type, int $typeId, array $raw): array
    {
        $prefix = $type . '_';

        $get = static fn (string $field): string => (string) ($raw[$prefix . $field] ?? '');

        return [
            'remote_type_id' => (string) $typeId,
            'name'           => $get('name'),
            'pic'            => $get('pic'),
            'year'           => $type === 'vod' ? $get('year') : '',
            'area'           => $type === 'vod' ? $get('area') : '',
            'lang'           => $type === 'vod' ? $get('lang') : '',
            'remarks'        => $get('remarks'),
            'actor'          => $type === 'vod' ? $get('actor') : '',
            'director'       => $type === 'vod' ? $get('director') : '',
            'content'        => $get('content'),
            'play_from'      => in_array($type, ['vod', 'manga'], true) ? $get('play_from') : '',
            'play_url'       => in_array($type, ['vod', 'manga'], true) ? $get('play_url') : '',
        ];
    }
}
