<?php

declare(strict_types=1);

namespace app\common\service\plugin\aivideo;

use app\common\service\PageCacheInvalidator;
use app\common\service\search\MeiliMid;
use app\common\service\search\MeiliSyncService;
use app\common\util\CacheKey;
use think\facade\Db;
use think\facade\Log;

/**
 * 成片写回影片播放组，照 v10 `addons/mpt/service/TaskRunner.php::writeBackPlaySource()`（:861-985）。
 *
 * v10 的四列 `vod_play_from/url/server/note` 在 v11 是 `vod_play_source`（线路：flag/server/note）+ `vod_play_url`（集），口径对应：
 * - **组名匹配**按「小写 + 去空白」比对 `flag`（v10 同：站长手写的 `AiVideo `、采集来的大小写不一都要认成同一组，否则会再追加一组）。
 * - **没有这一组** → 追加线路（`sid` = 现有最大值 + 1），一集，集名为当前语言的 `play_label`。
 * - **有这一组且是本插件产物**（组内每一集的地址都在 `upload/mpt/` 下，空组也算）→ 整组替换成新成片这一集，集名沿用原组第一集的名字
 *   （站长中途换过语言，重新生成也不会从「宣传片」变成 "Promo"）；被顶掉的旧成片在写库成功后回收（无引用才删）。
 * - **有这一组但不是本插件产物**（站长把 `play_from` 填成了 `dplayer` 这类装满正片的组）→ `err_play_from_occupied`，影片不动——
 *   直接替换会把采集来的几十集全部换成一条宣传片，而且没有任何提示。
 * - **四列不等长**（v10 url/server/note 列比 from 列多）在 v11 的对应是集行挂错线路：该片有 `vod_play_url` 的 `source_id` 不是本片的线路、
 *   或 `sid` 与所属线路不一致 → `err_play_columns_mismatch`，影片不动（v10「宁可不写，也不替站长决定丢掉哪一列」）。
 * - 不改 `vod.updated_at`（v10 不动 `vod_time`：生成一条宣传片不是内容更新，不该把这部片顶到「最近更新」最前面）。
 * - 写库后影片详情缓存失效、页面缓存失效、搜索索引同步（v10 `bustVodDetailCache()` + `MeilisearchSync::afterVodSave()`）。
 *
 * 播放地址存成片的对象存储键（`upload/mpt/...`，与 v10 的站点相对路径同形），播放页按 v10 `All.php:864` 把 `upload` 开头的地址换成可访问地址。
 */
final class AivideoWriteBackService
{
    public const PREFIX = 'upload/mpt/';

    public function __construct(
        private readonly AivideoPlayerSetup $playerSetup,
        private readonly CacheKey $cacheKey,
        private readonly MeiliSyncService $meiliSyncService,
        private readonly PageCacheInvalidator $pageCacheInvalidator,
    ) {
    }

    /**
     * @return array{ok: bool, msg: string, replaced: list<string>} `replaced` 是被新成片顶掉的旧地址（由调用方做引用判定后回收）
     */
    public function writeBack(int $vodId, string $key, string $playFrom): array
    {
        if ($playFrom === '') {
            return self::fail(AivideoText::t('err_bad_play_from'));
        }
        if (Db::name('vod')->where('id', $vodId)->count() === 0) {
            return self::fail(AivideoText::t('err_vod_not_found'));
        }
        $ready = $this->playerSetup->ensure($playFrom);
        if (!$ready['ok']) {
            return self::fail($ready['msg']);
        }

        /** @var array{ok: bool, msg: string, replaced: list<string>, type_id: int} $res */
        $res = Db::transaction(function () use ($vodId, $key, $playFrom): array {
            /** @var array<string, mixed>|null $vod */
            $vod = Db::name('vod')->where('id', $vodId)->lock(true)->field('id,type_id')->find();
            if ($vod === null) {
                return self::fail(AivideoText::t('err_vod_not_found')) + ['type_id' => 0];
            }
            $sources = Db::name('vod_play_source')->where('vod_id', $vodId)->order('sid', 'asc')->select()->toArray();
            $urls    = Db::name('vod_play_url')->where('vod_id', $vodId)->order('nid', 'asc')->select()->toArray();

            $sidById = [];
            foreach ($sources as $s) {
                $sidById[(int) $s['id']] = (int) $s['sid'];
            }
            foreach ($urls as $u) {
                // ★ 集行挂错线路时宁可不写（v10 四列不等长）：按线路重写会把这些集当场丢掉 ★
                if (!isset($sidById[(int) $u['source_id']]) || $sidById[(int) $u['source_id']] !== (int) $u['sid']) {
                    return self::fail(AivideoText::t('err_play_columns_mismatch')) + ['type_id' => 0];
                }
            }

            $target = null;
            foreach ($sources as $s) {
                if (strtolower(trim((string) $s['flag'])) === $playFrom) {
                    $target = $s;
                    break;
                }
            }

            if ($target === null) {
                $sid      = $sources === [] ? 1 : max(array_column($sources, 'sid')) + 1;
                $sourceId = (int) Db::name('vod_play_source')->insertGetId([
                    'vod_id' => $vodId, 'sid' => $sid, 'flag' => $playFrom, 'server' => '', 'note' => '', 'episode_num' => 1,
                ]);
                Db::name('vod_play_url')->insert([
                    'vod_id' => $vodId, 'source_id' => $sourceId, 'sid' => $sid, 'nid' => 1, 'name' => AivideoText::t('play_label'), 'url' => $key,
                ]);

                return ['ok' => true, 'msg' => '', 'replaced' => [], 'type_id' => (int) $vod['type_id']];
            }

            $group = array_values(array_filter($urls, static fn (array $u): bool => (int) $u['source_id'] === (int) $target['id']));
            // ★ 覆盖前确认这一组确实是本插件的产物，否则就是在替换站长的正片 ★
            if (!self::groupIsOurs($group)) {
                return self::fail(AivideoText::t('err_play_from_occupied')) + ['type_id' => 0];
            }
            $label = $group !== [] && trim((string) $group[0]['name']) !== '' ? trim((string) $group[0]['name']) : AivideoText::t('play_label');
            Db::name('vod_play_url')->where('source_id', (int) $target['id'])->delete();
            Db::name('vod_play_url')->insert([
                'vod_id' => $vodId, 'source_id' => (int) $target['id'], 'sid' => (int) $target['sid'], 'nid' => 1, 'name' => $label, 'url' => $key,
            ]);
            Db::name('vod_play_source')->where('id', (int) $target['id'])->update(['episode_num' => 1]);

            return ['ok' => true, 'msg' => '', 'replaced' => array_map(static fn (array $u): string => (string) $u['url'], $group), 'type_id' => (int) $vod['type_id']];
        });

        if ($res['ok']) {
            $this->cacheKey->bumpDomain('vod');
            $this->pageCacheInvalidator->invalidateContent('vod', $vodId, $res['type_id']);
            try {
                $this->meiliSyncService->syncOne(MeiliMid::VOD, $vodId);
            } catch (\Throwable $e) {
                Log::error('aivideo 写回后搜索同步失败：' . AivideoSafety::safeMessage($e->getMessage()));
            }
        }

        return ['ok' => $res['ok'], 'msg' => $res['msg'], 'replaced' => $res['replaced']];
    }

    /**
     * 一个播放组是不是全部由本插件产出（v10 `groupIsOurs()`）：每一集的地址（去前导 `/`）都在 `upload/mpt/` 下；空组也算。
     *
     * @param array<int, array<string, mixed>> $group
     */
    public static function groupIsOurs(array $group): bool
    {
        foreach ($group as $u) {
            $url = trim((string) $u['url']);
            if ($url !== '' && !str_starts_with(ltrim($url, '/'), self::PREFIX)) {
                return false;
            }
        }

        return true;
    }

    /** @return array{ok: false, msg: string, replaced: list<string>} */
    private static function fail(string $msg): array
    {
        return ['ok' => false, 'msg' => $msg, 'replaced' => []];
    }
}
