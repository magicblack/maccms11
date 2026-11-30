<?php

declare(strict_types=1);

namespace app\common\service\plugin\kanjutheme;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\PopedomFilterService;
use app\common\service\search\MeiliMid;
use app\common\service\search\MeiliSearchGateway;
use app\common\service\TypeVisibilityService;
use app\Request;
use think\db\Query;
use think\facade\Db;

/**
 * 午夜剧场「伦理」片库：只查插件配置的午夜分类，不走全站 /api/vods。
 */
final class MidnightCatalogService
{
    private const PER_PAGE_DEFAULT = 24;

    /** 请求参数 `per_page` 的上限；未传时默认 {@see PER_PAGE_DEFAULT}。 */
    private const PER_PAGE_MAX = 60;

    /** @var list<string> */
    private const AREAS = [
        '中国大陆', '中国香港', '中国台湾', '日本', '韩国', '美国', '英国', '法国', '德国', '泰国', '印度', '其他',
    ];

    public function __construct(
        private readonly KanjuThemeConfig $themeConfig,
        private readonly MidnightAccess $midnightAccess,
        private readonly PopedomFilterService $popedomFilter,
        private readonly MeiliSearchGateway $meiliGateway,
        private readonly TypeVisibilityService $typeVisibility,
    ) {
    }

    /**
     * @return array{items: list<array<string, mixed>>, page: int, per_page: int, total: int, type_ids: list<int>}
     */
    public function catalog(Request $request): array
    {
        $this->midnightAccess->assertAllowed($request);

        // 伦理 tab 可用 `midnight_eth_type_ids` 单独圈分类；未配置时沿用午夜主分类。
        $typeIds = $this->themeConfig->ethicsTypeIds();
        $page    = max(1, (int) $request->param('page', 1));
        $perPage = (int) $request->param('per_page', 0);
        if ($perPage <= 0) {
            $perPage = self::PER_PAGE_DEFAULT;
        }
        $perPage = max(1, min(self::PER_PAGE_MAX, $perPage));
        $order   = (string) $request->param('order', 'hits') === 'time' ? 'time' : 'hits';
        $area    = trim((string) $request->param('area', ''));
        $year    = (int) $request->param('year', 0);
        $anime   = (string) $request->param('anime', '');
        $wd      = mb_substr(trim((string) $request->param('wd', '')), 0, 80);

        if ($area !== '' && !in_array($area, self::AREAS, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if ($year !== 0 && ($year < 1900 || $year > 2100)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (!in_array($anime, ['', 'only', 'exclude'], true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if ($typeIds === []) {
            return [
                'items'    => [],
                'page'     => $page,
                'per_page' => $perPage,
                'total'    => 0,
                'type_ids' => [],
            ];
        }

        /** @var Query $query */
        $query = Db::name('vod');
        $query->where('status', 1)->whereNull('recycled_at');
        // ：禁用分类（含父分类禁用的子分类）下的影片不出现（同 #1700）。
        $this->typeVisibility->excludeDisabled($query);
        $query->where(function (Query $q) use ($typeIds): void {
            $q->whereIn('type_id', $typeIds)->whereOr(function (Query $q2) use ($typeIds): void {
                $q2->whereIn('type_id_1', $typeIds);
            });
        });

        $hidden = $this->popedomFilter->hiddenTypeIds();
        if ($hidden !== []) {
            $query->whereNotIn('type_id', $hidden);
        }

        if ($area === '其他') {
            $known   = array_filter(self::AREAS, static fn (string $name): bool => $name !== '其他');
            $known[] = '大陆';
            $query->whereNotIn('area', $known);
        } elseif ($area === '中国大陆') {
            $query->whereIn('area', ['中国大陆', '大陆']);
        } elseif ($area !== '') {
            $query->where('area', $area);
        }

        if ($year > 0) {
            $query->where('year', $year);
        }

        $animeIds = $this->animeTypeIds();
        if ($anime === 'only') {
            if ($animeIds === []) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where(function (Query $q) use ($animeIds): void {
                    $q->whereIn('type_id', $animeIds)->whereOr(function (Query $q2) use ($animeIds): void {
                        $q2->whereIn('type_id_1', $animeIds);
                    });
                });
            }
        } elseif ($anime === 'exclude' && $animeIds !== []) {
            $query->whereNotIn('type_id', $animeIds)->whereNotIn('type_id_1', $animeIds);
        }

        if ($wd !== '') {
            $this->meiliGateway->applyListKeyword($query, MeiliMid::VOD, $wd, ['name', 'en'], [
                'tags'      => [],
                'classes'   => [],
                'actors'    => [],
                'directors' => [],
            ], false);
        }

        $total = (int) (clone $query)->count();
        $rows  = $query
            ->field('id,type_id,type_id_1,name,sub,pic,pic_thumb,remarks,year,area,hits')
            ->order($order === 'time' ? 'updated_at' : 'hits', 'desc')
            ->order('id', 'desc')
            ->page($page, $perPage)
            ->select()
            ->toArray();

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id'        => (int) $row['id'],
                'type_id'   => (int) $row['type_id'],
                'type_id_1' => (int) $row['type_id_1'],
                'name'      => (string) $row['name'],
                'sub'       => (string) ($row['sub'] ?? ''),
                'pic'       => (string) $row['pic'],
                'pic_thumb' => (string) ($row['pic_thumb'] ?? ''),
                'remarks'   => (string) ($row['remarks'] ?? ''),
                'year'      => (int) $row['year'],
                'area'      => (string) ($row['area'] ?? ''),
                'hits'      => (int) ($row['hits'] ?? 0),
            ];
        }

        return [
            'items'    => $items,
            'page'     => $page,
            'per_page' => $perPage,
            'total'    => $total,
            'type_ids' => $typeIds,
        ];
    }

    /**
     * @return list<int>
     */
    private function animeTypeIds(): array
    {
        $named = array_map('intval', Db::name('type')
            ->where('mid', 1)
            ->where('status', 1)
            ->where(function (Query $q): void {
                $q->whereLike('name', '%动漫%')->whereOr('name', 'like', '%动画%');
            })
            ->column('id'));
        if ($named === []) {
            return [];
        }
        $children = array_map('intval', Db::name('type')
            ->where('mid', 1)
            ->where('status', 1)
            ->whereIn('pid', $named)
            ->column('id'));

        return array_values(array_unique(array_merge($named, $children)));
    }
}
