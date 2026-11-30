<?php

declare(strict_types=1);

namespace migration\step;

use app\common\service\v10\PlayerPayloadConverter;
use app\common\service\v10\V10DictSort;
use app\common\util\CacheKey;
use app\common\util\V10FactorySeed;
use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\DictionaryCode;
use migration\support\DictionaryField;
use migration\support\Ledger;
use migration\support\PhpArrayFileReader;
use migration\support\RowHash;
use migration\support\TargetGuard;
use migration\support\UnsafePhpArrayFileException;
use migration\support\V10SiteRoot;
use think\facade\Db;

/**
 * v10 `application/extra/vodplayer.php` → `player`（阶段 2E1 计划「2E1 配置
 * 文件源 + 字典 + 审核规则」第 3 条）。字段换算复用 2A 的
 * `PlayerPayloadConverter::convert()`（与 HTTP 导入同一段代码），迁移额外做
 * `sort` 降序转升序、JS 文件读取（`static/player/<from>.js`）两件事。
 *
 * `player` 没有从 v10 带过来的数字 id（v10 `extra/vodplayer.php` 只有 `from`
 * 这个字符串标识），业务键（`Ledger`/`TargetGuard` 的 "id"）改用 `code`。
 */
final class PlayerStep implements Step
{
    private const CONFIG_FILE = 'application/extra/vodplayer.php';

    private const JS_MAX_BYTES = 262144; // 256KB，与 ConcernsCodeDictionary::assertJs() 同口径

    /** 本次 v10 文件的 `max(sort)`，即升序换算 `v11 = max - v10` 的基准。 */
    private int $sortBase = 0;

    public function __construct(
        private readonly string $v10Root,
        private readonly CacheKey $cacheKey,
    ) {
    }

    public function name(): string
    {
        return 'player';
    }

    public function precheck(Report $report): void
    {
        $prepared = $this->transform($report);
        if ($prepared === null) {
            return;
        }

        $this->guardTarget($prepared, $report);
    }

    public function run(Report $report): void
    {
        $prepared = $this->transform($report);
        if ($prepared === null) {
            return;
        }

        // 独立审核第四轮 P3-4（地基计划）：互斥锁的粒度是整次 v10:migrate 运行，
        // 在 app\common\command\V10Migrate::execute() 里持锁，这里不再调用
        // MigrationLock::run()。
        if (!$this->guardTarget($prepared, $report)) {
            return;
        }

        Db::transaction(function () use ($prepared): void {
            if ($this->onlyFactoryRows()) {
                Db::name('player')->where('id', '>', 0)->delete();
            }

            $hashes = [];
            foreach ($prepared as $row) {
                $this->upsert($row['attributes']);
                $hashes[$row['id']] = RowHash::compute($row['attributes']);
            }
            (new Ledger())->markFinished($this->name(), $hashes, [V10DictSort::BASE_KEY => $this->sortBase]);
        });

        // 2E1 计划「做法」第 3 条：写完 bump 自身域，并 bump 'vod'（与 2D2 取舍
        // 一致——播放器变化影响影片详情缓存）。
        $this->cacheKey->bumpDomain('player');
        $this->cacheKey->bumpDomain('vod');
    }

    /**
     * 校验 + 转换，precheck/run 共用；返回 `null` 表示本次运行整体跳过（站点
     * 根目录未配置/不存在，或配置文件本身不安全），调用方不应该继续调用
     * `guardTarget()`/写入。
     *
     * @return array<int, array{id: string, attributes: array<string, mixed>}>|null
     */
    private function transform(Report $report): ?array
    {
        $root = V10SiteRoot::resolve($this->v10Root, $this->name(), $report);
        if ($root === null) {
            return null;
        }

        $configPath = $root . '/' . self::CONFIG_FILE;
        if (!is_file($configPath)) {
            $report->error($this->name(), ReportCode::V10_SITE_ROOT_MISSING, 'v10', 0, "v10 配置文件不存在：{$configPath}，本步骤已跳过");

            return null;
        }

        try {
            $raw = PhpArrayFileReader::read($configPath);
        } catch (UnsafePhpArrayFileException $e) {
            $report->error($this->name(), ReportCode::V10_CONFIG_FILE_UNSAFE, self::CONFIG_FILE, 0, $e->getMessage());

            return null;
        }

        $maxSort = 0;
        foreach ($raw as $entry) {
            if (is_array($entry)) {
                $maxSort = max($maxSort, (int) ($entry['sort'] ?? 0));
            }
        }

        $this->sortBase = $maxSort;

        $prepared       = [];
        $missingJsCount = 0;
        /** @var array<string, array<int, int|string>> $sourceIdsByCode */
        $sourceIdsByCode = [];
        foreach ($raw as $key => $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $converted = PlayerPayloadConverter::convert($entry);
            $rawCode   = (string) $converted['code'];
            $sourceId  = $rawCode !== '' ? $rawCode : (is_string($key) ? $key : (string) $key);

            $code = DictionaryCode::normalizeLenient($rawCode);
            if (!DictionaryCode::isValid($code)) {
                $report->error($this->name(), ReportCode::DICT_CODE_INVALID, self::CONFIG_FILE, $sourceId, "code 不合规（原值 '{$rawCode}'），已跳过、不写入");

                continue;
            }

            $sourceIdsByCode[$code][] = $sourceId;

            $name        = DictionaryField::text($report, $this->name(), self::CONFIG_FILE, $code, 'name', (string) $converted['name'], 60);
            $showName    = DictionaryField::text($report, $this->name(), self::CONFIG_FILE, $code, 'show_name', (string) $converted['show_name'], 60);
            $tip         = DictionaryField::text($report, $this->name(), self::CONFIG_FILE, $code, 'tip', (string) $converted['tip'], 255);
            $description = DictionaryField::text($report, $this->name(), self::CONFIG_FILE, $code, 'options.description', (string) ($converted['options']['description'] ?? ''), 255);

            $i18n = DictionaryField::i18n($report, $this->name(), self::CONFIG_FILE, $code, (array) ($converted['options']['i18n'] ?? []), ['show_name' => 60, 'tip' => 255, 'description' => 255]);

            if ($name === null || $showName === null || $tip === null || $description === null || $i18n === null) {
                continue;
            }

            // 独立审核 P3：这里故意用 $rawCode（未规范化的原始 from），不是
            // 上面校验过的 $code——已核实 v10 源码（application/admin/controller/
            // Vodplayer.php 的 save()/edit()，ResourceHub.php 同理）保存/读取
            // js 一律用 `./static/player/' . $from . '.js'`，从未对 from 做过
            // "纯数字补 `_`" 这类规范化，磁盘上的文件名就是原始 from，不是
            // 规范化后的 code——用 $code 去拼路径反而找不到真实存在的文件。
            // 这里用原始值是安全的：上面 `DictionaryCode::isValid($code)` 已经
            // 校验通过，而 `normalizeLenient()` 只在 $rawCode 全为数字时追加
            // 一个 `_` 后缀（其余字符原样保留、不做任何替换/删除），所以
            // $rawCode 要么与校验过的 $code 完全相同，要么只是 $code 去掉了
            // 结尾这一个允许字符（`_` 本身也在白名单字符集内）——$rawCode 必然
            // 是 `[A-Za-z0-9_-]` 字符集的子串，不含 `/`、`..`、空字节等路径
            // 穿越字符；`V10SiteRoot::resolvePlayerJsPath()` 内部另有一道独立
            // 的 realpath 越界检查（纵深防御，不假设这里的推理不会被后续改动
            // 破坏）。
            $js     = '';
            $jsPath = V10SiteRoot::resolvePlayerJsPath($root, $rawCode);
            if ($jsPath === null) {
                ++$missingJsCount;
            } else {
                $size = filesize($jsPath);
                if ($size !== false && $size > self::JS_MAX_BYTES) {
                    $report->warn($this->name(), ReportCode::PLAYER_JS_TOO_LARGE, self::CONFIG_FILE, $code, "static/player/{$rawCode}.js 超过 256KB（{$size} 字节），已跳过写入 js");
                } else {
                    $js = (string) file_get_contents($jsPath);
                }
            }

            $status   = ((int) $converted['status'])   === 1 ? 1 : 0;
            $target   = ((int) $converted['target'])   === 1 ? 1 : 0;
            $isParse  = ((int) $converted['is_parse']) === 1 ? 1 : 0;
            $parseUrl = trim((string) $converted['parse_url']);
            $sort     = DictionaryField::ascendingSortReported($report, $this->name(), self::CONFIG_FILE, $code, $maxSort, (int) ($entry['sort'] ?? 0));

            $options = [
                'description' => $description,
                'js'          => $js,
                'i18n'        => $i18n,
            ];

            $prepared[] = [
                'id'         => $code,
                'attributes' => [
                    'code'      => $code,
                    'name'      => $name,
                    'show_name' => $showName,
                    'status'    => $status,
                    'sort'      => $sort,
                    'target'    => $target,
                    'parse_url' => $parseUrl,
                    'is_parse'  => $isParse,
                    'tip'       => $tip,
                    'options'   => json_encode($options, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
                ],
            ];
        }

        if ($missingJsCount > 0) {
            $report->info($this->name(), ReportCode::PLAYER_JS_MISSING, 'static/player', 0, "缺失 js 文件的播放器条目数：{$missingJsCount}（v10 自带播放器多数有 js，缺失属常态）");
        }

        // 独立审核 P1-1：批内规范化 code 冲突，整步不写入任何行（详见
        // DictionaryCode::guardNoCollisions() 类文档）。
        if (!DictionaryCode::guardNoCollisions($report, $this->name(), self::CONFIG_FILE, $sourceIdsByCode)) {
            return null;
        }

        return $prepared;
    }

    /**
     * @param array<int, array{id: string, attributes: array<string, mixed>}> $prepared
     */
    private function guardTarget(array $prepared, Report $report): bool
    {
        /** @var array<int, array<string, mixed>> $existing */
        $existing = $this->onlyFactoryRows() ? [] : Db::name('player')->select()->toArray();

        $targetRows = array_map(
            static fn (array $row): array => [
                'id'         => (string) $row['code'],
                'key'        => null,
                'attributes' => self::attributesForHash($row),
            ],
            $existing,
        );

        $incomingRows = array_map(
            static fn (array $row): array => ['id' => $row['id'], 'key' => null],
            $prepared,
        );

        return (new TargetGuard())->check(
            $report,
            $this->name(),
            self::CONFIG_FILE,
            array_column($prepared, 'id'),
            $targetRows,
            $incomingRows,
        );
    }

    /**
     * 账本为空且表里只有全新安装时播种的出厂播放器：预检视同空表，正式迁移在同一事务里
     * 先删掉出厂行再迁入，结果等于 v10 源文件（同 `DownloaderStep`）。站长动过任何一行就不算，维持 `target_not_empty` 保护。
     */
    private function onlyFactoryRows(): bool
    {
        return (new Ledger())->get($this->name()) === null && V10FactorySeed::isPristine('player');
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function attributesForHash(array $row): array
    {
        return array_intersect_key($row, array_flip([
            'code', 'name', 'show_name', 'status', 'sort', 'target', 'parse_url', 'is_parse', 'tip', 'options',
        ]));
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function upsert(array $attributes): void
    {
        /** @var \think\db\Query $query */
        $query = Db::name('player');
        $query->duplicate(array_diff(array_keys($attributes), ['code']))->insert($attributes);
    }
}
