<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 直播出厂数据：照 v10 `application/install/sql/install.sql`
 * `:1934-1938`（`mac_live_category` 4 个分类）与 `:1979-1996`（`mac_live`
 * 17 个 CCTV 频道）。
 *
 * 供两处复用同一份定义：
 *   - `database/migrations/20261009074101_seed_default_live.php`（全新安装落库，
 *     `down()` 判断哪些行仍是出厂原值）；
 *   - `migration\support\LiveFactorySeed`（`v10:migrate` 判断直播表里是不是
 *     只有出厂行，是则先清掉再迁入 v10 数据）。
 *
 * v10 的 `live_url='HD$<地址>'` + `live_play_from='hls'` 在 v11 拆成 `live_url`
 * 表一行 `sort=1, quality=HD, protocol=hls, url=<地址>`——与 `LiveStep::parseLines()`
 * 迁移同一串得到的结果一致。频道都挂在 `cctv` 分类下（v10 写死 `cate_id=1`，
 * 即第一个插入的分类）。
 *
 * 比对口径：分类比 `CATEGORY_COMPARABLE_COLUMNS`，频道比 `LIVE_COMPARABLE_COLUMNS`，
 * 均不含 id、点击数与时间戳——点击数随访问自然变化，不代表站长改过这一行。
 */
final class DefaultLiveSeed
{
    public const CHANNEL_CATEGORY_EN = 'cctv';

    public const URL_QUALITY  = 'HD';
    public const URL_PROTOCOL = 'hls';

    /** @var array<int, string> */
    public const CATEGORY_COMPARABLE_COLUMNS = ['name', 'en', 'pic', 'sort', 'status'];

    /** @var array<int, string> */
    public const LIVE_COMPARABLE_COLUMNS = ['name', 'sub', 'en', 'pic', 'status', 'is_locked', 'sort', 'level', 'blurb', 'content'];

    /**
     * @return array<int, array{name: string, en: string, pic: string, sort: int, status: int}>
     */
    public static function categories(): array
    {
        return [
            ['name' => '央视频道', 'en' => 'cctv', 'pic' => '', 'sort' => 0, 'status' => 1],
            ['name' => '卫视频道', 'en' => 'wstv', 'pic' => '', 'sort' => 1, 'status' => 1],
            ['name' => '地方频道', 'en' => 'local', 'pic' => '', 'sort' => 2, 'status' => 1],
            ['name' => '港澳台', 'en' => 'hktw', 'pic' => '', 'sort' => 3, 'status' => 1],
        ];
    }

    /**
     * 17 个频道的 `live` 行（不含 `cate_id`，由调用方填 `cctv` 分类的 id）。
     *
     * @return array<int, array{name: string, sub: string, en: string, pic: string, status: int, is_locked: int, sort: int, level: int, blurb: string, content: null}>
     */
    public static function channels(): array
    {
        $names = [
            'cctv1'  => ['CCTV-1 综合', 'CCTV-1 综合频道'],
            'cctv2'  => ['CCTV-2 财经', 'CCTV-2 财经频道'],
            'cctv3'  => ['CCTV-3 综艺', 'CCTV-3 综艺频道'],
            'cctv4'  => ['CCTV-4 中文国际', 'CCTV-4 中文国际频道'],
            'cctv5'  => ['CCTV-5 体育', 'CCTV-5 体育频道'],
            'cctv5p' => ['CCTV-5+ 体育赛事', 'CCTV-5+ 体育赛事频道'],
            'cctv6'  => ['CCTV-6 电影', 'CCTV-6 电影频道'],
            'cctv7'  => ['CCTV-7 国防军事', 'CCTV-7 国防军事频道'],
            'cctv8'  => ['CCTV-8 电视剧', 'CCTV-8 电视剧频道'],
            'cctv9'  => ['CCTV-9 纪录', 'CCTV-9 纪录频道'],
            'cctv10' => ['CCTV-10 科教', 'CCTV-10 科教频道'],
            'cctv11' => ['CCTV-11 戏曲', 'CCTV-11 戏曲频道'],
            'cctv12' => ['CCTV-12 社会与法', 'CCTV-12 社会与法频道'],
            'cctv13' => ['CCTV-13 新闻', 'CCTV-13 新闻频道'],
            'cctv14' => ['CCTV-14 少儿', 'CCTV-14 少儿频道'],
            'cctv15' => ['CCTV-15 音乐', 'CCTV-15 音乐频道'],
            'cctv17' => ['CCTV-17 农业农村', 'CCTV-17 农业农村频道'],
        ];

        $rows = [];
        $sort = 120;
        foreach ($names as $en => [$name, $blurbPrefix]) {
            $rows[] = [
                'name'      => $name,
                'sub'       => '',
                'en'        => $en,
                'pic'       => '',
                'status'    => 1,
                'is_locked' => 0,
                'sort'      => $sort--,
                'level'     => 0,
                'blurb'     => $blurbPrefix . ' 中央电视台官方直播',
                'content'   => null,
            ];
        }

        return $rows;
    }

    /** 频道 `en` 对应的出厂线路地址（v10 `live_url` 的 `$` 右半）。 */
    public static function urlFor(string $en): string
    {
        return 'https://pili-live-hls.cntv.myqcloud.com/live/' . $en . 'hd.m3u8';
    }

    /**
     * 分类行（键至少覆盖 `CATEGORY_COMPARABLE_COLUMNS`）是否仍是某个出厂分类的原值。
     *
     * @param array<string, mixed> $row
     */
    public static function matchesCategory(array $row): bool
    {
        foreach (self::categories() as $seed) {
            if ((string) ($row['en'] ?? '') === $seed['en']) {
                return self::columnsEqual($row, $seed, self::CATEGORY_COMPARABLE_COLUMNS);
            }
        }

        return false;
    }

    /**
     * 频道行（键至少覆盖 `LIVE_COMPARABLE_COLUMNS`）及其全部 `live_url` 行是否仍是
     * 某个出厂频道的原值：内容逐列一致，且线路恰好是出厂那一行。
     *
     * @param array<string, mixed>             $row
     * @param array<int, array<string, mixed>> $urlRows 该频道的全部 `live_url` 行
     */
    public static function matchesChannel(array $row, array $urlRows): bool
    {
        foreach (self::channels() as $seed) {
            if ((string) ($row['en'] ?? '') !== $seed['en']) {
                continue;
            }

            if (!self::columnsEqual($row, $seed, self::LIVE_COMPARABLE_COLUMNS) || count($urlRows) !== 1) {
                return false;
            }

            $url = $urlRows[array_key_first($urlRows)];

            return (int) $url['sort']        === 1
                && (string) $url['quality']  === self::URL_QUALITY
                && (string) $url['protocol'] === self::URL_PROTOCOL
                && (string) $url['url']      === self::urlFor($seed['en']);
        }

        return false;
    }

    /**
     * 直播表现状是不是「只有出厂行」——`v10:migrate` 据此决定能否先清掉再迁入。
     * 四个条件同时成立才算：至少有一行；每个分类都是出厂原值；每个频道都是
     * 出厂原值、挂在出厂 `cctv` 分类下且线路未改；没有任何频道带译文。
     * 任一条件不成立（站长在 v11 新装后动过直播数据）→ false，调用方维持
     * 原有的 `target_not_empty` 保护，不静默覆盖。
     *
     * @param array<int, array<string, mixed>> $categoryRows `live_category` 全部行
     * @param array<int, array<string, mixed>> $liveRows     `live` 全部行
     * @param array<int, array<string, mixed>> $urlRows      `live_url` 全部行
     * @param array<int, int>                  $i18nLiveIds  `live_i18n` 里出现过的 live_id
     */
    public static function isPristine(array $categoryRows, array $liveRows, array $urlRows, array $i18nLiveIds): bool
    {
        if ($categoryRows === [] && $liveRows === []) {
            return false;
        }

        $cctvId = null;
        foreach ($categoryRows as $category) {
            if (!self::matchesCategory($category)) {
                return false;
            }
            if ((string) $category['en'] === self::CHANNEL_CATEGORY_EN) {
                $cctvId = (int) $category['id'];
            }
        }

        $urlsByLive = [];
        foreach ($urlRows as $url) {
            $urlsByLive[(int) $url['live_id']][] = $url;
        }

        $liveIds = [];
        foreach ($liveRows as $live) {
            $id = (int) $live['id'];
            if ($cctvId === null || (int) $live['cate_id'] !== $cctvId || !self::matchesChannel($live, $urlsByLive[$id] ?? [])) {
                return false;
            }
            $liveIds[$id] = true;
        }

        foreach (array_keys($urlsByLive) as $liveId) {
            if (!isset($liveIds[$liveId])) {
                return false;
            }
        }

        return $i18nLiveIds === [];
    }

    /**
     * @param array<string, mixed>  $row
     * @param array<string, mixed>  $seed
     * @param array<int, string>    $columns
     */
    private static function columnsEqual(array $row, array $seed, array $columns): bool
    {
        foreach ($columns as $column) {
            if (!array_key_exists($column, $row) || (string) $row[$column] !== (string) $seed[$column]) {
                return false;
            }
        }

        return true;
    }
}
