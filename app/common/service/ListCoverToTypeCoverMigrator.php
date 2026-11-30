<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\util\CacheKey;
use app\common\util\TypeCover;
use migration\step\TypeStep;
use migration\support\Ledger;
use think\facade\Db;

/**
 * 主题 `list_cover`（仅 h/v）→ 分类 `type.extend.cover`（比例 token）迁移（方案 F / TASK-cover-F3）。
 *
 * 规则：
 * - `h`/`v` → 站点 `theme.cover_ratio` 的横版 `h_w:h_h` / 竖版 `v_w:v_h`（约分成 token）。v10 默认模板
 *   就是按这两组数给横竖槽定比例的（`module/poster_cover_vars.html`），出厂 69:40 / 20:29；
 *   约分后单边超出 TypeCover 的 1..100 时回落出厂值。
 * - 已有合法 cover（预设或自定义 token）**不覆盖**
 * - **禁止写入 `cover_orient`**（误有该键也不主动删除；读路径本就不依赖）
 * - merge extend：保留 class/area 等原键，只增/改 `cover`
 * - `vod`：按 `list_cover.vod[]` 的 `{id,cover}` 逐条；缺 type → missing
 * - `manga`/`art`：对该 mid 下顶级（pid=0）且尚无合法 cover 的分类写入默认 ratio
 * - `live_default`：type 表无 live mid，记 live_skipped，不写库
 *
 * Step（v10→v11）与 Phinx（活站升级）共用本类，避免两套口径漂移。
 */
final class ListCoverToTypeCoverMigrator
{
    /** 出厂比例（v10 `cover_ratio` 缺省 69/40、20/29）。 */
    public const ORIENT_TO_RATIO = [
        'h' => '69-40',
        'v' => '20-29',
    ];

    public const MID_ART   = 2;
    public const MID_MANGA = 12;

    /**
     * @param array<string, mixed> $listCover theme.list_cover 形状（可缺键）
     * @param array<int, array{id: int, mid: int, pid: int, extend: mixed}> $typesById
     * @param array{h: string, v: string}                                   $orientToRatio 横/竖对应的比例 token
     *
     * @return array{
     *     updates: array<int, array{id: int, cover: string, extend: array<string, mixed>}>,
     *     updated: int,
     *     skipped_existing: int,
     *     missing_type: int,
     *     missing_ids: list<int>,
     *     live_skipped: bool,
     * }
     */
    public static function plan(array $listCover, array $typesById, array $orientToRatio = self::ORIENT_TO_RATIO): array
    {
        $updates         = [];
        $skippedExisting = 0;
        $missingIds      = [];

        $vod = $listCover['vod'] ?? null;
        if (is_array($vod)) {
            foreach ($vod as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $id     = (int) ($row['id'] ?? 0);
                $orient = is_string($row['cover'] ?? null) ? (string) $row['cover'] : '';
                if ($id < 1 || !isset($orientToRatio[$orient])) {
                    continue;
                }
                if (!isset($typesById[$id])) {
                    $missingIds[] = $id;

                    continue;
                }
                $outcome = self::planOne($typesById[$id], $orientToRatio[$orient]);
                if ($outcome === null) {
                    ++$skippedExisting;
                } else {
                    $updates[$outcome['id']] = $outcome;
                }
            }
        }

        foreach (['manga' => self::MID_MANGA, 'art' => self::MID_ART] as $key => $mid) {
            $orient = is_string($listCover[$key] ?? null) ? (string) $listCover[$key] : '';
            if (!isset($orientToRatio[$orient])) {
                continue;
            }
            $ratio = $orientToRatio[$orient];
            foreach ($typesById as $type) {
                if ((int) $type['mid'] !== $mid || (int) $type['pid'] !== 0) {
                    continue;
                }
                $id = (int) $type['id'];
                if (isset($updates[$id])) {
                    continue;
                }
                $outcome = self::planOne($type, $ratio);
                if ($outcome === null) {
                    ++$skippedExisting;
                } else {
                    $updates[$id] = $outcome;
                }
            }
        }

        $liveSkipped = false;
        if (array_key_exists('live_default', $listCover) || array_key_exists('live', $listCover)) {
            // type.mid 无 live（直播走 live / live_category），无法落到分类 extend。
            $liveSkipped = true;
        }

        $missingIds = array_values(array_unique($missingIds));

        return [
            'updates'          => array_values($updates),
            'updated'          => count($updates),
            'skipped_existing' => $skippedExisting,
            'missing_type'     => count($missingIds),
            'missing_ids'      => $missingIds,
            'live_skipped'     => $liveSkipped,
        ];
    }

    /**
     * 从目标库读 list_cover + type，按 plan 写回 type.extend；幂等。
     *
     * @return array{
     *     updates: array<int, array{id: int, cover: string, extend: array<string, mixed>}>,
     *     updated: int,
     *     skipped_existing: int,
     *     missing_type: int,
     *     missing_ids: list<int>,
     *     live_skipped: bool,
     * }
     */
    public static function migrateFromDb(?CacheKey $cacheKey = null): array
    {
        $listCover = self::loadListCoverFromDb();
        $typesById = self::loadTypesById();
        $plan      = self::plan($listCover, $typesById, self::loadOrientRatiosFromDb());
        self::apply($plan['updates'], $cacheKey);

        return $plan;
    }

    /**
     * @param array<int, array{id: int, cover: string, extend: array<string, mixed>}> $updates
     */
    public static function apply(array $updates, ?CacheKey $cacheKey = null): void
    {
        if ($updates === []) {
            return;
        }

        Db::transaction(static function () use ($updates): void {
            $ids    = array_map(static fn (array $item): int => (int) $item['id'], $updates);
            $before = self::ledgerHashes($ids);
            foreach ($updates as $item) {
                $extend = $item['extend'];
                // 显式保证不写入 cover_orient：即便 plan 里误带也不落库。
                unset($extend['cover_orient']);
                $extend['cover'] = $item['cover'];
                // cover 已写入，extend 非空；JSON 对象即可（勿再判 []，phpstan identical.alwaysFalse）。
                $json = json_encode($extend, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                // 不动 updated_at：与 TypeStep 迁入分类时一致，迁移写入不算站长编辑。动了的话，v10:migrate 重跑时
                // TypeStep 先把 extend 写回 v10 原值、这里再写回同一个 cover，内容不变却每次换一个 updated_at，重跑就不再是幂等的。
                Db::name('type')->where('id', $item['id'])->update(['extend' => $json]);
            }
            self::refreshTypeLedger($before, self::ledgerHashes($ids));
        });

        $cacheKey ??= app(CacheKey::class);
        $cacheKey->bumpDomain('type');
    }

    /**
     * ：v10 迁移的 `type` 步骤在账本里记了每个迁入分类的行哈希，重跑时据此判断站长有没有改过。这里写入 cover 是迁移自己的改动，
     * 账本哈希仍等于写入前的（站长没动过）就刷新成写入后的；已经对不上的（站长改过）不动，`target_modified` 保护照常生效。
     * 没跑过 v10 迁移的活站账本不存在，什么也不做。
     *
     * @param array<int, string> $before id => 写入前哈希
     * @param array<int, string> $after  id => 写入后哈希
     */
    private static function refreshTypeLedger(array $before, array $after): void
    {
        $ledger = new Ledger();
        $rows   = $ledger->get('type')['rows'] ?? null;
        if ($rows === null) {
            return;
        }
        $refresh = [];
        foreach ($after as $id => $hash) {
            if (isset($before[$id], $rows[$id]) && $rows[$id] === $before[$id]) {
                $refresh[$id] = $hash;
            }
        }
        $ledger->refreshRows('type', $refresh);
    }

    /**
     * @param array<int, int> $ids
     *
     * @return array<int, string> id => {@see TypeStep::ledgerHash()}
     */
    private static function ledgerHashes(array $ids): array
    {
        $hashes = [];
        foreach (Db::name('type')->whereIn('id', $ids)->select()->toArray() as $row) {
            $hashes[(int) $row['id']] = TypeStep::ledgerHash($row);
        }

        return $hashes;
    }

    /**
     * @return array<string, mixed>
     */
    public static function loadListCoverFromDb(): array
    {
        // 不把 live_default 塞进默认：type 无 live mid，缺省不应每次迁移都 warn。
        $defaults = ['manga' => 'h', 'art' => 'h', 'vod' => []];
        $row      = Db::name('theme_display_config')->where('id', 1)->field('list_cover_json')->find();
        if (!is_array($row) || $row['list_cover_json'] === null || $row['list_cover_json'] === '') {
            return $defaults;
        }
        $decoded = is_string($row['list_cover_json'])
            ? json_decode($row['list_cover_json'], true)
            : $row['list_cover_json'];
        if (!is_array($decoded)) {
            return $defaults;
        }

        // 与 ThemeDisplayConfigService::resolveLiveDefault 对齐：旧 live 数组折成 live_default（仅当源里有 live 相关键时）。
        if (!array_key_exists('live_default', $decoded) && is_array($decoded['live'] ?? null)) {
            $decoded['live_default'] = ThemeDisplayConfigService::resolveLiveDefault($decoded);
        }

        return array_merge($defaults, $decoded);
    }

    /**
     * 站点 `theme.cover_ratio`（`theme_display_config.cover_ratio_json`）→ 横/竖比例 token。
     *
     * @return array{h: string, v: string}
     */
    public static function loadOrientRatiosFromDb(): array
    {
        $row = Db::name('theme_display_config')->where('id', 1)->field('cover_ratio_json')->find();
        $raw = is_array($row) ? ($row['cover_ratio_json'] ?? null) : null;
        $cr  = is_string($raw) ? json_decode($raw, true) : $raw;

        return self::orientRatiosFromCoverRatio(is_array($cr) ? $cr : []);
    }

    /**
     * @param array<string, mixed> $coverRatio `{h_w,h_h,v_w,v_h}`，缺省/非正数取出厂值
     *
     * @return array{h: string, v: string}
     */
    public static function orientRatiosFromCoverRatio(array $coverRatio): array
    {
        $side = static function (string $key, int $fallback) use ($coverRatio): int {
            $v = $coverRatio[$key] ?? null;

            return is_numeric($v) && (int) $v > 0 ? (int) $v : $fallback;
        };
        $token = static function (int $w, int $h, string $fallback): string {
            // 先约分再校验 1..100（cover_ratio 允许到 999，300:450 约分后是合法的 2-3）。
            for ($a = $w, $b = $h; $b !== 0;) {
                [$a, $b] = [$b, $a % $b];
            }

            return TypeCover::parseRatioToken(intdiv($w, $a) . '-' . intdiv($h, $a))['token'] ?? $fallback;
        };

        return [
            'h' => $token($side('h_w', 69), $side('h_h', 40), self::ORIENT_TO_RATIO['h']),
            'v' => $token($side('v_w', 20), $side('v_h', 29), self::ORIENT_TO_RATIO['v']),
        ];
    }

    /**
     * @return array<int, array{id: int, mid: int, pid: int, extend: mixed}>
     */
    public static function loadTypesById(): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows      = Db::name('type')->field(['id', 'mid', 'pid', 'extend'])->select()->toArray();
        $typesById = [];
        foreach ($rows as $row) {
            $id             = (int) $row['id'];
            $typesById[$id] = [
                'id'     => $id,
                'mid'    => (int) $row['mid'],
                'pid'    => (int) $row['pid'],
                'extend' => $row['extend'],
            ];
        }

        return $typesById;
    }

    /**
     * @param array{id: int, mid: int, pid: int, extend: mixed} $type
     *
     * @return array{id: int, cover: string, extend: array<string, mixed>}|null null = 已有合法 cover，跳过
     */
    private static function planOne(array $type, string $ratio): ?array
    {
        $extend = self::normalizeExtend($type['extend'] ?? null);
        // 预设与自定义 token 都算已设置（后台可手输 w-h），不覆盖。
        if (TypeCover::parseRatioToken($extend['cover'] ?? null) !== null) {
            return null;
        }
        // 不把 cover_orient 带进待写 extend（禁止写入）。
        unset($extend['cover_orient']);
        $extend['cover'] = $ratio;

        return [
            'id'     => (int) $type['id'],
            'cover'  => $ratio,
            'extend' => $extend,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function normalizeExtend(mixed $ext): array
    {
        if (is_string($ext)) {
            $decoded = json_decode($ext, true);
            $ext     = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($ext)) {
            return [];
        }

        return $ext;
    }
}
