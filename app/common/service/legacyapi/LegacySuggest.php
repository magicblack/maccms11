<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\enum\SearchMatchProfile;
use app\common\service\ConfigService;
use app\common\service\SearchService;
use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\facade\Db;
use think\Response;

/**
 * v10 `application/api/controller/Base.php::jsonSuggestByKind()` 与
 * `application/common/util/ApiMeilisearchSuggest::suggestListDataRes()`
 * 的 v11 落点（阶段 19L「v10 旧入口兼容」计划批次五）：`Vod`/`Art`/`Manga`/
 * `Actor`/`Role`/`Topic`/`Website` 七个控制器的 `suggest` 动作共用，
 * `Search::suggest`（跨模块）也经 {@see slimItems()} 取同一份单模块结果。
 *
 * 命中与排序复用 v11 `SearchService::locate()`（Meili 主路径 + MySQL 降级、
 * 已发布且未回收二次校验，同 v10 "Meili + filterPublishedKind + refine，
 * 失败回退 LIKE" 的两段式）；输出照抄 v10 `listData()` 形状
 * `{code,msg,page,pagecount,limit,total,list,url}`，`list` 每项是
 * `toSlimItem()` 的 `id/name/en/pic/<kind>_link`。
 */
final class LegacySuggest
{
    /** v10 `ApiMeilisearchSuggest::$kindMeta[<kind>]['table']` 对应的 v11 表。 */
    private const TABLES = ['vod' => 'vod', 'art' => 'art', 'actor' => 'actor', 'topic' => 'topic', 'role' => 'role', 'website' => 'website', 'manga' => 'manga'];

    public function __construct(
        private readonly LegacyApiSupport $support,
        private readonly SearchService $searchService,
        private readonly ConfigService $configService,
    ) {
    }

    public function handle(string $kind, Request $request): Response
    {
        if (!(bool) $this->configService->get('search')['enabled']) {
            return LegacyApiEnvelope::fail(999, LegacyLang::t('suggest_close'));
        }

        /** @var array<string, mixed> $params */
        $params    = (array) $request->param();
        $raw       = trim(is_scalar($params['wd'] ?? null) ? (string) $params['wd'] : '');
        $wd        = $this->searchService->normalizeKeyword(LegacyApiSupport::filterXss($raw));
        $maxLength = (int) ($this->configService->get('search')['max_length'] ?? 50);
        $maxLength = $maxLength < 1 ? 50 : $maxLength;
        $wd        = mb_substr($wd, 0, $maxLength);
        if ($wd === '') {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        $limit = max(1, min(20, (int) (is_scalar($params['limit'] ?? null) ? $params['limit'] : 10)));

        ['list' => $list, 'total' => $total, 'via' => $via] = $this->slimItems($kind, $wd, $limit);

        // v10 `suggestListDataRes()`：Meili 有行时 `total=count(list)`、
        // `pagecount=1`；回退 MySQL LIKE 时是全量总数 + `ceil(total/limit)`。
        $pagecount = (int) ceil($total / $limit);
        if ($via === 'meili') {
            $total     = count($list);
            $pagecount = 1;
        }

        $payload = [
            'code'      => 1,
            'msg'       => LegacyLang::t('data_list'),
            'page'      => 1,
            'pagecount' => $pagecount,
            'limit'     => $limit,
            'total'     => $total,
            'list'      => $list,
            'url'       => self::searchUrl($wd, $kind),
        ];
        return LegacyApiEnvelope::raw($payload);
    }

    /**
     * @return array{list: array<int, array<string, mixed>>, total: int, via: 'meili'|'mysql'}
     */
    public function slimItems(string $kind, string $wd, int $limit): array
    {
        ['ids' => $ids, 'total' => $total, 'via' => $via] = $this->searchService->locate($wd, $kind, 0, $limit, true, SearchMatchProfile::LegacySuggest);
        if ($ids === []) {
            return ['list' => [], 'total' => $total, 'via' => $via];
        }

        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::name(self::TABLES[$kind])->whereIn('id', $ids)->field(['id', 'name', 'en', 'pic'] + (in_array($kind, ['vod', 'art', 'manga', 'actor', 'website'], true) ? [4 => 'type_id'] : []))->select()->toArray();
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row['id']] = $row;
        }

        $list = [];
        foreach ($ids as $id) {
            $row = $byId[$id] ?? null;
            if ($row === null) {
                continue;
            }
            $list[] = [
                'id'            => $id,
                'name'          => (string) $row['name'],
                'en'            => (string) $row['en'],
                'pic'           => LegacyApiSupport::imageUrl($row['pic']),
                $kind . '_link' => $this->support->contentLink($kind, $id, (string) $row['en'], (int) ($row['type_id'] ?? 0)),
            ];
        }

        return ['list' => $list, 'total' => $total, 'via' => $via];
    }

    /**
     * v10 `mac_url_search(['wd' => urlencode($wd)], $flag)` 的 v11 对应：
     * 前台搜索页 `/search`（跨模块，`module` 选模块）。
     */
    public static function searchUrl(string $wd, string $kind): string
    {
        return '/search?wd=' . urlencode($wd) . '&module=' . $kind;
    }
}
