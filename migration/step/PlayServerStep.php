<?php

declare(strict_types=1);

namespace migration\step;

use app\common\service\v10\PlayServerPayloadConverter;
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
 * v10 `application/extra/vodserver.php` → `play_server`（阶段 2E1 计划）。
 * 字段换算复用 `PlayServerPayloadConverter::convert()`（与 HTTP 导入同一段
 * 代码），迁移额外做 `sort` 降序转升序。没有 JS、没有解析相关字段。
 * `tip` 与 `content_lang` 译文迁入 `options.tip`/`options.i18n`。
 *
 * 业务键改用 `code`（v10 `extra/vodserver.php` 只有 `from` 这个字符串标识，
 * 没有数字 id），道理同 `migration\step\PlayerStep`。
 */
final class PlayServerStep implements Step
{
    private const CONFIG_FILE = 'application/extra/vodserver.php';

    /** 本次 v10 文件的 `max(sort)`，即升序换算 `v11 = max - v10` 的基准。 */
    private int $sortBase = 0;

    public function __construct(
        private readonly string $v10Root,
        private readonly CacheKey $cacheKey,
    ) {
    }

    public function name(): string
    {
        return 'play_server';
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
                Db::name('play_server')->where('id', '>', 0)->delete();
            }

            $hashes = [];
            foreach ($prepared as $row) {
                $this->upsert($row['attributes']);
                $hashes[$row['id']] = RowHash::compute($row['attributes']);
            }
            (new Ledger())->markFinished($this->name(), $hashes, [V10DictSort::BASE_KEY => $this->sortBase]);
        });

        $this->cacheKey->bumpDomain('play_server');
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

            $converted = PlayServerPayloadConverter::convert($entry);
            $rawCode   = (string) $converted['code'];
            $sourceId  = $rawCode !== '' ? $rawCode : (is_string($key) ? $key : (string) $key);

            $code = DictionaryCode::normalizeLenient($rawCode);
            if (!DictionaryCode::isValid($code)) {
                $report->error($this->name(), ReportCode::DICT_CODE_INVALID, self::CONFIG_FILE, $sourceId, "code 不合规（原值 '{$rawCode}'），已跳过、不写入");

                continue;
            }

            $sourceIdsByCode[$code][] = $sourceId;

            $name        = DictionaryField::text($report, $this->name(), self::CONFIG_FILE, $code, 'name', (string) $converted['name'], 60);
            $description = DictionaryField::text($report, $this->name(), self::CONFIG_FILE, $code, 'options.description', (string) ($converted['options']['description'] ?? ''), 255);

            $tip  = DictionaryField::text($report, $this->name(), self::CONFIG_FILE, $code, 'options.tip', (string) ($converted['options']['tip'] ?? ''), 255);
            $i18n = DictionaryField::i18n($report, $this->name(), self::CONFIG_FILE, $code, (array) ($converted['options']['i18n'] ?? []), ['name' => 60, 'description' => 255, 'tip' => 255]);

            if ($name === null || $description === null || $tip === null || $i18n === null) {
                continue;
            }

            $status = ((int) $converted['status']) === 1 ? 1 : 0;
            $sort   = DictionaryField::ascendingSortReported($report, $this->name(), self::CONFIG_FILE, $code, $maxSort, (int) ($entry['sort'] ?? 0));

            $options = ['description' => $description, 'tip' => $tip, 'i18n' => $i18n];

            $prepared[] = [
                'id'         => $code,
                'attributes' => [
                    'code'    => $code,
                    'name'    => $name,
                    'status'  => $status,
                    'sort'    => $sort,
                    'options' => json_encode($options, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES),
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
        $existing = $this->onlyFactoryRows() ? [] : Db::name('play_server')->select()->toArray();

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
     * 账本为空且表里只有全新安装时播种的出厂服务器组：预检视同空表，正式迁移在同一事务里
     * 先删掉出厂行再迁入，结果等于 v10 源文件（同 `DownloaderStep`）。站长动过任何一行就不算，维持 `target_not_empty` 保护。
     */
    private function onlyFactoryRows(): bool
    {
        return (new Ledger())->get($this->name()) === null && V10FactorySeed::isPristine('play_server');
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function attributesForHash(array $row): array
    {
        return array_intersect_key($row, array_flip(['code', 'name', 'status', 'sort', 'options']));
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function upsert(array $attributes): void
    {
        /** @var \think\db\Query $query */
        $query = Db::name('play_server');
        $query->duplicate(array_diff(array_keys($attributes), ['code']))->insert($attributes);
    }
}
