<?php

declare(strict_types=1);

namespace migration\step;

use app\common\service\v10\DownloaderPayloadConverter;
use app\common\service\v10\V10DictSort;
use app\common\util\CacheKey;
use app\common\util\DefaultDownloaderSeed;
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
 * v10 `application/extra/voddowner.php` → `downloader`（阶段 2E1 计划）。
 * 字段换算复用 `DownloaderPayloadConverter::convert()`（与 HTTP 导入同一段
 * 代码），迁移额外做 `sort` 降序转升序。没有 JS。
 *
 * 业务键改用 `code`，道理同 `migration\step\PlayerStep`。
 *
 * 全新安装后 `downloader` 表里有出厂的 `http`/`xunlei`（迁移 `20261010080101_seed_default_downloader`，
 * ）。账本为空、表里只有未改动的出厂行时：预检视同空表；正式迁移在同一事务里先删掉出厂行再迁入，
 * 结果等于 v10 源文件（做法同 #741 `LiveFactorySeed`）。站长动过任何一行就不算，维持 `target_not_empty` 保护。
 */
final class DownloaderStep implements Step
{
    private const CONFIG_FILE = 'application/extra/voddowner.php';

    /** 本次 v10 文件的 `max(sort)`，即升序换算 `v11 = max - v10` 的基准。 */
    private int $sortBase = 0;

    public function __construct(
        private readonly string $v10Root,
        private readonly CacheKey $cacheKey,
    ) {
    }

    public function name(): string
    {
        return 'downloader';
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

        if (!$this->guardTarget($prepared, $report)) {
            return;
        }

        Db::transaction(function () use ($prepared): void {
            if ($this->onlyFactoryRows()) {
                Db::name('downloader')->where('id', '>', 0)->delete();
            }

            $hashes = [];
            foreach ($prepared as $row) {
                $this->upsert($row['attributes']);
                $hashes[$row['id']] = RowHash::compute($row['attributes']);
            }
            (new Ledger())->markFinished($this->name(), $hashes, [V10DictSort::BASE_KEY => $this->sortBase]);
        });

        $this->cacheKey->bumpDomain('downloader');
        $this->cacheKey->bumpDomain('vod');
    }

    /**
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

        $prepared = [];
        /** @var array<string, array<int, int|string>> $sourceIdsByCode */
        $sourceIdsByCode = [];
        foreach ($raw as $key => $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $converted = DownloaderPayloadConverter::convert($entry);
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
            $description = DictionaryField::text($report, $this->name(), self::CONFIG_FILE, $code, 'options.description', (string) ($converted['options']['description'] ?? ''), 255);

            $tip      = DictionaryField::text($report, $this->name(), self::CONFIG_FILE, $code, 'options.tip', (string) ($converted['options']['tip'] ?? ''), 255);
            $parseUrl = DictionaryField::text($report, $this->name(), self::CONFIG_FILE, $code, 'options.parse_url', is_string($converted['options']['parse_url'] ?? null) ? $converted['options']['parse_url'] : '', 255);
            $i18n     = DictionaryField::i18n($report, $this->name(), self::CONFIG_FILE, $code, (array) ($converted['options']['i18n'] ?? []), ['show_name' => 60, 'description' => 255, 'tip' => 255]);

            if ($name === null || $showName === null || $description === null || $tip === null || $parseUrl === null || $i18n === null) {
                continue;
            }

            $status = ((int) $converted['status']) === 1 ? 1 : 0;
            $sort   = DictionaryField::ascendingSortReported($report, $this->name(), self::CONFIG_FILE, $code, $maxSort, (int) ($entry['sort'] ?? 0));

            $options = [
                'description' => $description,
                'tip'         => $tip,
                'target'      => ((int) $converted['options']['target'])   === 1 ? 1 : 0,
                'is_parse'    => ((int) $converted['options']['is_parse']) === 1 ? 1 : 0,
                'parse_url'   => $parseUrl,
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
                    'options'   => json_encode($options, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
                ],
            ];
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
        $existing = $this->onlyFactoryRows() ? [] : Db::name('downloader')->select()->toArray();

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
     * 账本为空且表里只有未改动的出厂行（见类注释）。
     */
    private function onlyFactoryRows(): bool
    {
        if ((new Ledger())->get($this->name()) !== null) {
            return false;
        }

        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::name('downloader')->limit(count(DefaultDownloaderSeed::rows()) + 1)->select()->toArray();

        return DefaultDownloaderSeed::isPristine($rows);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function attributesForHash(array $row): array
    {
        return array_intersect_key($row, array_flip(['code', 'name', 'show_name', 'status', 'sort', 'options']));
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function upsert(array $attributes): void
    {
        /** @var \think\db\Query $query */
        $query = Db::name('downloader');
        $query->duplicate(array_diff(array_keys($attributes), ['code']))->insert($attributes);
    }
}
