<?php

declare(strict_types=1);

namespace migration\step;

use app\common\service\ThemeDisplayAnnexRefService;
use app\common\service\ThemeDisplayConfigService;
use app\common\util\CacheKey;
use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\Ledger;
use migration\support\PhpArrayFileReader;
use migration\support\RowHash;
use migration\support\TargetGuard;
use migration\support\UnsafePhpArrayFileException;
use think\facade\Db;

final class ThemeDisplayConfigStep implements Step
{
    private const JSON_COLUMNS = [
        'logo' => 'logo_json', 'site_card' => 'site_card_json', 'app_dl' => 'app_dl_json',
        'type' => 'home_types_json', 'hotvod' => 'hotvod_json', 'manga' => 'manga_json',
        'art'  => 'art_json', 'topic' => 'topic_json', 'actor' => 'actor_json',
        'rank' => 'rank_json', 'links' => 'links_json', 'banner' => 'banner_json',
        'play' => 'theme_play_json', 'nav' => 'nav_json', 'allmenu' => 'allmenu_json',
        'bnav' => 'bnav_json', 'list_cover' => 'list_cover_json', 'color' => 'color_json',
        'seos' => 'seos_json', 'ads' => 'ads_json',
        // 
        'cover_ratio' => 'cover_ratio_json', 'badge' => 'badge_json', 'ad_slots' => 'ad_slots_json', 'homemenu' => 'homemenu_json',
        // 
        'live' => 'live_json',
    ];

    private const SCALARS = [
        'head'    => ['head_text', 'text'], 'foot' => ['foot_text', 'text'],
        'contact' => ['contact_url', 'url'], 'vod' => ['vod_hnum', 'hnum'],
        'show'    => ['show_filter', 'filter'], 'playlink' => ['playlink_btn', 'btn'],
        'gbook'   => ['gbook_title', 'title'], 'user' => ['user_title', 'title'],
    ];

    private const BOOLEANS = [
        'hotvod' => ['btn'], 'manga' => ['hbtn'], 'art' => ['hbtn'], 'topic' => ['hbtn'],
        'actor'  => ['hbtn'], 'rank' => ['hbtn', 'btn'], 'links' => ['btn'],
        'banner' => ['btn', 'smbg'], 'color' => ['sbtn', 'mbtn'],
    ];

    public function __construct(
        private readonly string $v10Root,
        private readonly CacheKey $cacheKey,
        private readonly ThemeDisplayAnnexRefService $annexRefs,
    ) {
    }

    public function name(): string
    {
        return 'theme_display';
    }

    public function precheck(Report $report): void
    {
        if ($this->prepare($report) !== null) {
            $this->guard($report);
        }
    }

    public function run(Report $report): void
    {
        $prepared = $this->prepare($report);
        if ($prepared === null || !$this->guard($report)) {
            return;
        }
        Db::transaction(function () use ($prepared, $report): void {
            $current = Db::name('theme_display_config')->where('id', 1)->lock(true)->find();
            if (!$this->guard($report)) {
                return;
            }
            $changed = $current === null;
            foreach ($prepared as $column => $value) {
                if ($current === null || RowHash::compute([$column => $current[$column]]) !== RowHash::compute([$column => $value])) {
                    $changed = true;
                }
            }
            if ($changed) {
                $row = $prepared + ['id' => 1, 'updated_at' => date('Y-m-d H:i:s'), 'created_at' => date('Y-m-d H:i:s')];
                /** @var \think\db\Query $query */
                $query = Db::name('theme_display_config');
                $query->duplicate(array_diff(array_keys($row), ['id', 'created_at']))->insert($row);
            }
            $stored = Db::name('theme_display_config')->where('id', 1)->find();
            if (!is_array($stored)) {
                throw new \RuntimeException('主题配置写入后不存在');
            }
            $attributes = $this->attributes($stored);
            $ledger     = new Ledger();
            $hash       = RowHash::compute($attributes);
            if (($ledger->get($this->name())['rows'][1] ?? null) !== $hash) {
                $ledger->markFinished($this->name(), [1 => $hash]);
            }
            $this->annexRefs->reconcile($this->configFromRow($stored));
        });
        $this->cacheKey->bumpDomain('theme_display');
    }

    /** @return array<string, mixed>|null */
    private function prepare(Report $report): ?array
    {
        $path = rtrim($this->v10Root, '/\\') . '/application/extra/mctheme.php';
        if ($this->v10Root === '' || !is_file($path)) {
            $report->error($this->name(), ReportCode::V10_SITE_ROOT_MISSING, 'mctheme', 0, 'v10 mctheme 配置文件不存在');
            return null;
        }
        try {
            $source = PhpArrayFileReader::read($path);
            $theme  = $source['theme'] ?? null;
            if (!is_array($theme) || $theme === []) {
                throw new \UnexpectedValueException('theme 必须为非空配置对象');
            }
            if (is_array($theme['type']['list_cover'] ?? null) && !isset($theme['list_cover']['vod'])) {
                $theme['list_cover']['vod'] = $theme['type']['list_cover'];
                unset($theme['type']['list_cover']);
            }
            // ：v10 `resolveLiveListCoverDefault()`，旧版 `list_cover.live`（按分类）取首个有效值转成 `live_default`
            if (is_array($theme['list_cover'] ?? null)) {
                $theme['list_cover']['live_default'] = ThemeDisplayConfigService::resolveLiveDefault($theme['list_cover']);
                unset($theme['list_cover']['live']);
            }
            foreach (['manga', 'art'] as $coverGroup) {
                if (isset($theme[$coverGroup]['cover']) && !isset($theme['list_cover'][$coverGroup])) {
                    $theme['list_cover'][$coverGroup] = $theme[$coverGroup]['cover'];
                    unset($theme[$coverGroup]['cover']);
                }
            }
            $row = [];
            foreach ($theme as $group => $value) {
                if (isset(self::JSON_COLUMNS[$group])) {
                    if (!is_array($value)) {
                        throw new \UnexpectedValueException('配置分组必须为数组：' . $group);
                    }
                    $row[self::JSON_COLUMNS[$group]] = json_encode($this->normalize((string) $group, $value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                } elseif (isset(self::SCALARS[$group])) {
                    [$column, $key] = self::SCALARS[$group];
                    if (!is_array($value) || !array_key_exists($key, $value) || !is_scalar($value[$key])) {
                        throw new \UnexpectedValueException('配置标量形状非法：' . $group);
                    }
                    $row[$column] = match ($group) {
                        'vod'      => $this->integer($value[$key]),
                        'playlink' => (int) !empty($value[$key]),
                        default    => (string) $value[$key],
                    };
                } elseif ($group === 'lazy' && is_string($value)) {
                    $row['lazy'] = $value;
                } else {
                    $report->warn($this->name(), ReportCode::THEME_CONFIG_UNMAPPED, 'mctheme', (string) $group, '未知配置分组，未写入');
                }
            }
            if ($row === []) {
                throw new \UnexpectedValueException('没有可迁移的配置分组');
            }
            return $row;
        } catch (UnsafePhpArrayFileException $exception) {
            $report->error($this->name(), ReportCode::V10_CONFIG_FILE_UNSAFE, 'mctheme', 0, $exception->getMessage());
        } catch (\Throwable $exception) {
            $report->error($this->name(), ReportCode::THEME_CONFIG_INVALID, 'mctheme', 0, '主题配置无法映射：' . $exception->getMessage());
        }
        return null;
    }

    /** @param array<array-key, mixed> $value
     *  @return array<array-key, mixed>
     */
    private function normalize(string $group, array $value): array
    {
        foreach (self::BOOLEANS[$group] ?? [] as $key) {
            if (array_key_exists($key, $value)) {
                $value[$key] = !empty($value[$key]);
            }
        }
        // ：v10 这几个开关只有 '0' 为关（`TplConfig.php:44-48,124-128`），缺省为开
        if ($group === 'play') {
            $value['chatroom'] = !array_key_exists('chatroom', $value) || (string) $value['chatroom'] !== '0';
        }
        if ($group === 'badge') {
            foreach (['serial_btn', 'cover_sub_btn'] as $key) {
                $value[$key] = !array_key_exists($key, $value) || (string) $value[$key] !== '0';
            }
        }
        if ($group === 'live') {
            // ：v10 `index_theme_vars.html:61-66`——只有 '0' 为关、htitle trim 后为空走语言包、hnum 只有 '12' 为 12
            return [
                'hbtn'   => !array_key_exists('hbtn', $value) || (string) (is_scalar($value['hbtn']) ? $value['hbtn'] : '1') !== '0',
                'htitle' => mb_substr(trim(is_scalar($value['htitle'] ?? null) ? (string) $value['htitle'] : ''), 0, 100),
                'hnum'   => is_scalar($value['hnum'] ?? null) && (string) $value['hnum'] === '12' ? 12 : 6,
            ];
        }
        if ($group === 'cover_ratio') {
            return ThemeDisplayConfigService::normalizeCoverRatio($value);
        }
        if ($group === 'ad_slots') {
            return ThemeDisplayConfigService::normalizeAdSlots($value);
        }
        foreach (match ($group) {
            'manga', 'art' => ['hnum'], 'rank', 'links' => ['num'], default => []
        } as $key) {
            if (array_key_exists($key, $value)) {
                $value[$key] = $this->integer($value[$key]);
            }
        }
        $listKey = match ($group) {
            'type' => 'hom', 'hotvod' => 'tabs', 'topic' => 'cells', 'list_cover' => 'vod', default => null
        };
        if ($listKey !== null && isset($value[$listKey])) {
            $value[$listKey] = $this->normalizeList($value[$listKey], $group === 'topic');
        }
        if (in_array($group, ['allmenu', 'bnav', 'homemenu'], true)) {
            $value = $this->normalizeList($value, false);
        }
        if ($group === 'nav' && array_key_exists('zdybtn', $value)) {
            $enabled = !empty($value['zdybtn']);
            $customs = [];
            for ($slot = 1; $slot <= 4; ++$slot) {
                $customs[] = ['enabled' => $enabled && !empty($value['zdybtn' . $slot]), 'name' => (string) ($value['zdyname' . $slot] ?? ''), 'link' => (string) ($value['zdylink' . $slot] ?? '')];
                unset($value['zdybtn' . $slot], $value['zdyname' . $slot], $value['zdylink' . $slot]);
            }
            unset($value['zdybtn']);
            $value['customs'] = $customs;
        }
        if ($group === 'ads') {
            // ：全站开关是三态（0 关闭、1 开启、2 VIP 会员隐藏），v10 模板只认 1 与 2，其它一律当关闭
            if (array_key_exists('btn', $value)) {
                $value['btn'] = match ((string) (is_scalar($value['btn']) ? $value['btn'] : '')) {
                    '1' => 1, '2' => 2, default => 0,
                };
            }
            foreach ($value as &$ad) {
                if (is_array($ad)) {
                    foreach (['btn', 'tbtn'] as $key) {
                        if (array_key_exists($key, $ad)) {
                            $ad[$key] = !empty($ad[$key]);
                        }
                    }
                }
            }
            unset($ad);
        }
        return $value;
    }

    /** @return array<int, array<array-key, mixed>> */
    private function normalizeList(mixed $list, bool $topic): array
    {
        if (!is_array($list)) {
            throw new \UnexpectedValueException('配置列表形状非法');
        }
        $result = [];
        foreach ($list as $entry) {
            if (!is_array($entry)) {
                throw new \UnexpectedValueException('配置列表项形状非法');
            }
            $entry['id'] = $this->integer($entry[$topic ? 'topic_id' : 'id'] ?? $entry['id'] ?? 0);
            if ($topic) {
                unset($entry['topic_id']);
            }
            $result[] = $entry;
        }
        return $result;
    }

    private function integer(mixed $value): int
    {
        if (!is_int($value) && (!is_string($value) || preg_match('/^\d+$/D', $value) !== 1)) {
            throw new \UnexpectedValueException('配置整数形状非法');
        }
        return (int) $value;
    }

    private function guard(Report $report): bool
    {
        $rows    = Db::name('theme_display_config')->select()->toArray();
        $targets = array_map(fn (array $row): array => ['id' => (int) $row['id'], 'key' => null, 'attributes' => $this->attributes($row)], $rows);
        return (new TargetGuard())->check($report, $this->name(), 'mctheme', [1], $targets, [['id' => 1, 'key' => null]]);
    }

    /** @param array<string, mixed> $row
     *  @return array<string, mixed>
     */
    private function attributes(array $row): array
    {
        unset($row['id'], $row['created_at'], $row['updated_at']);
        $row['vod_hnum']     = (int) $row['vod_hnum'];
        $row['playlink_btn'] = (int) $row['playlink_btn'];
        return $row;
    }

    /** @param array<string, mixed> $row
     *  @return array<string, mixed>
     */
    private function configFromRow(array $row): array
    {
        $config = ['lazy' => $row['lazy']];
        foreach (self::JSON_COLUMNS as $group => $column) {
            $config[$group] = is_string($row[$column]) ? json_decode($row[$column], true) : $row[$column];
        }
        return $config;
    }
}
