<?php

declare(strict_types=1);

namespace app\common\service\pagebuilder;

use app\common\service\legacyapi\LegacyApiSupport;
use app\common\service\TypeVisibilityService;
use app\common\util\DisplayText;
use think\App;
use think\facade\Db;

/**
 * PB 组件 Twig `mac_pb_feed` 取数（对齐 v10 `PageBuilderFeed::fetch`）。
 */
final class PageBuilderPbFeed
{
    /** @var array<string, string> */
    private const ORDER_COLUMNS = [
        'time'       => 'updated_at',
        'hits'       => 'hits',
        'hits_day'   => 'hits_day',
        'hits_week'  => 'hits_week',
        'hits_month' => 'hits_month',
        'score'      => 'score',
    ];

    /** @var list<string> */
    private const BINDS = ['vod', 'manga', 'art'];

    public function __construct(
        private readonly ?LegacyApiSupport $legacyApi = null,
    ) {
    }

    /**
     * @param array<string, mixed> $args bind,num,by,type,level,order
     *
     * @return array{list: list<array<string, mixed>>, bind: string, total?: int}
     */
    public function fetch(array $args): array
    {
        $bind = strtolower(trim((string) ($args['bind'] ?? 'vod')));
        if (!in_array($bind, self::BINDS, true)) {
            $bind = 'vod';
        }

        $num = max(1, min(50, (int) ($args['num'] ?? 6)));
        $by  = (string) ($args['by'] ?? 'hits');
        if (!isset(self::ORDER_COLUMNS[$by])) {
            $by = 'hits';
        }
        $order  = strtolower((string) ($args['order'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        $typeId = $this->resolveTypeId($args['type'] ?? 0);
        $level  = isset($args['level']) ? trim((string) $args['level']) : '';

        $rows = [];
        if ($bind === 'vod' && $level !== '') {
            $rows = $this->fetchVodBannerRows($num, $level);
        } else {
            $rows = $this->fetchEntityRows($bind, $num, $by, $order, $typeId);
            if ($rows === [] && $by !== 'hits') {
                $rows = $this->fetchEntityRows($bind, $num, 'hits', $order, $typeId);
            }
        }

        $list = $this->normalizeList($bind, $rows);

        return [
            'list'  => $list,
            'bind'  => $bind,
            'total' => count($list),
        ];
    }

    private function resolveTypeId(mixed $type): int
    {
        if ($type === 'current') {
            return 0;
        }

        return max(0, (int) $type);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchEntityRows(string $bind, int $num, string $by, string $order, int $typeId): array
    {
        $orderCol = self::ORDER_COLUMNS[$by];
        $q        = Db::name($bind)->where('status', 1)->whereNull('recycled_at');
        // ：禁用分类下的内容不进 PB 区块（同 #1700）。
        app(TypeVisibilityService::class)->excludeDisabledFor($bind, $q);
        if ($typeId > 0) {
            // 对齐 mac_vod：父分类用 type_id / type_id_1（自身或直属父），避免顶级「电影片」等查空
            if (in_array($bind, ['vod', 'art', 'manga'], true)) {
                $q->where(static function ($sub) use ($typeId): void {
                    $sub->where('type_id', $typeId)->whereOr('type_id_1', $typeId);
                });
            } else {
                $q->where('type_id', $typeId);
            }
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = $q->order($orderCol, $order)->order('id', 'desc')->limit($num)->select()->toArray();

        return $rows;
    }

    /**
     * @param list<mixed> $rows 元素按运行期逐个校验，非数组跳过
     *
     * @return list<array<string, mixed>>
     */
    private function normalizeList(string $bind, array $rows): array
    {
        $legacy     = $this->legacyApi ?? $this->resolveLegacyApi();
        $playlinkOn = $bind === 'vod' && $legacy->playlinkOn();
        $list       = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id     = (int) ($row['id'] ?? 0);
            $en     = (string) ($row['en'] ?? '');
            $typeId = (int) ($row['type_id'] ?? 0);

            if ($bind === 'manga') {
                $pic     = (string) ($row['pic'] ?? '');
                $picWide = (string) ($row['pic_slide'] ?? '');
                if ($picWide === '') {
                    $picWide = $pic;
                }
                $blurb = (string) ($row['blurb'] ?? '');
                if ($blurb === '' && isset($row['content'])) {
                    $blurb = (string) $row['content'];
                }
                $class  = $this->classesToString($row['classes'] ?? null);
                $list[] = [
                    'name'     => (string) ($row['name'] ?? ''),
                    'pic'      => $pic,
                    'pic_wide' => $picWide,
                    'type_id'  => $typeId,
                    'url'      => $id > 0 ? $legacy->contentLink('manga', $id, $en, $typeId) : '',
                    'blurb'    => DisplayText::plain($blurb),
                    'class'    => $class,
                    'remarks'  => (string) ($row['remarks'] ?? ''),
                    'bind'     => $bind,
                ];
                continue;
            }
            if ($bind === 'art') {
                $pic   = (string) ($row['pic'] ?? '');
                $blurb = (string) ($row['blurb'] ?? '');
                if ($blurb === '' && isset($row['content'])) {
                    $blurb = (string) $row['content'];
                }
                $list[] = [
                    'name'     => (string) ($row['name'] ?? ''),
                    'pic'      => $pic,
                    'pic_wide' => $pic,
                    'type_id'  => $typeId,
                    'url'      => $id > 0 ? $legacy->contentLink('art', $id, $en, $typeId) : '',
                    'blurb'    => DisplayText::plain($blurb),
                    'class'    => $this->classesToString($row['classes'] ?? null),
                    'remarks'  => (string) ($row['remarks'] ?? ''),
                    'bind'     => $bind,
                ];
                continue;
            }

            $pic     = (string) ($row['pic'] ?? '');
            $picWide = (string) ($row['pic_wide'] ?? $row['pic_slide'] ?? '');
            if ($picWide === '') {
                $picWide = $pic;
            }
            $blurb = (string) ($row['blurb'] ?? '');
            if ($blurb === '' && isset($row['content'])) {
                $blurb = (string) $row['content'];
            }
            $list[] = [
                'name'     => (string) ($row['name'] ?? ''),
                'pic'      => $pic,
                'pic_wide' => $picWide,
                'type_id'  => $typeId,
                'url'      => $this->vodClickUrl($legacy, $id, $en, $typeId, $playlinkOn),
                'blurb'    => DisplayText::plain($blurb),
                'class'    => $this->classesToString($row['classes'] ?? null),
                'remarks'  => (string) ($row['remarks'] ?? ''),
                'bind'     => $bind,
            ];
        }

        return $list;
    }

    /**
     * 与 {@see \app\common\twig\PageBuilderMacBridge::macUrlVodClick()} 同口径：开→首线首集播放页，关→详情页。
     */
    private function vodClickUrl(LegacyApiSupport $legacy, int $id, string $en, int $typeId, bool $playlinkOn): string
    {
        if ($id < 1) {
            return '';
        }

        return $playlinkOn
            ? $legacy->episodeLink('play', $id, $en, $typeId, 1, 1)
            : $legacy->contentLink('vod', $id, $en, $typeId);
    }

    private function classesToString(mixed $classes): string
    {
        if (is_string($classes)) {
            return $classes;
        }
        if (!is_array($classes)) {
            return '';
        }
        $parts = [];
        foreach ($classes as $c) {
            if (is_string($c) && $c !== '') {
                $parts[] = $c;
            }
        }

        return implode(',', $parts);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchVodBannerRows(int $num, string $level): array
    {
        $level = trim($level);
        if ($level === '' || $num < 1) {
            return [];
        }
        if ($level === 'all') {
            $level = '1,2,3,4,5,6,7,8,9';
        }
        $levels = array_filter(array_map('intval', explode(',', $level)), static fn (int $v): bool => $v > 0);
        if ($levels === []) {
            return [];
        }

        /** @var \think\db\Query $query */
        $query = Db::name('vod')->where('status', 1)->whereNull('recycled_at');
        /** @var list<array<string, mixed>> $rows */
        $rows = app(TypeVisibilityService::class)->excludeDisabled($query)
            ->whereIn('level', $levels)
            ->order('updated_at', 'desc')
            ->limit($num)
            ->select()
            ->toArray();

        return $rows;
    }

    private function resolveLegacyApi(): LegacyApiSupport
    {
        /** @var App $app */
        $app = app();

        return $app->make(LegacyApiSupport::class);
    }
}
