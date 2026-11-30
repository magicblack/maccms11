<?php

declare(strict_types=1);

namespace migration\step;

use app\common\service\collect\CollectIngestService;
use app\common\service\collect\CollectRuleLetters;
use app\common\util\CacheKey;
use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\JsonColumn;
use migration\support\Ledger;
use migration\support\PhpArrayFileReader;
use migration\support\RowHash;
use migration\support\TargetGuard;
use migration\support\UnsafePhpArrayFileException;
use migration\support\V10SiteRoot;
use think\facade\Db;

/**
 * v10 `application/extra/maccms.php` 的 `collect.<vod|art|manga>.inrule/uprule`
 * → `provide.ingest_inrule_<t>`/`ingest_uprule_<t>`。
 *
 * v10 的采集入库规则全站一份（采集与接收入口读同一份，`Collect.php`、`api/controller/Receive.php`），
 * 存储形态是带前导逗号的字母串（如 `,f,g`）。v11 的落点是 `provide` scope 的两组键（新建采集节点时
 * 也以它们为默认值）。拆分：按逗号拆成字母数组；不属于该类型字母表（`CollectRuleLetters`）的字母
 * 丢弃并写 `collect_rule_letter_dropped` 警告；`,` 或空串迁成空数组。源文件里没有该键则不写
 * （v11 出厂值本身就是 v10 出厂值）。actor/role/website/comment 的同类映射由 #7 登记，复用
 * `splitRules()`。
 *
 * 幂等与保护同 `LegacyConfigStep`：账本（`config` 表 `scope=migration`）记录写入内容的哈希，重跑时
 * 目标值被改过则整步拒绝（`target_modified`）；没有账本时，与出厂默认值不同的既有行视为站长已有配置
 * （`target_not_empty`）。
 */
final class CollectRuleConfigStep implements Step
{
    private const CONFIG_FILE = 'application/extra/maccms.php';

    /** v10 `collect.<key>` 子数组名 => v11 `provide` 键后缀 / 内容类型 mid。 */
    private const TYPES = [
        'vod'   => CollectIngestService::MID_VOD,
        'art'   => CollectIngestService::MID_ART,
        'manga' => CollectIngestService::MID_MANGA,
    ];

    /**
     * 本步骤读取并写入 v11 的 `maccms.php` 键。
     *
     * @return list<string>
     */
    public static function maccmsKeys(): array
    {
        $keys = [];
        foreach (array_keys(self::TYPES) as $type) {
            $keys[] = 'collect.' . $type . '.inrule';
            $keys[] = 'collect.' . $type . '.uprule';
        }

        return $keys;
    }

    public function __construct(
        private readonly string $v10Root,
        private readonly CacheKey $cacheKey,
    ) {
    }

    public function name(): string
    {
        return 'collect_rule_config';
    }

    public function precheck(Report $report): void
    {
        $prepared = $this->prepare($report);
        if ($prepared !== null) {
            $this->guard($prepared, $report);
        }
    }

    public function run(Report $report): void
    {
        $prepared = $this->prepare($report);
        if ($prepared === null || !$this->guard($prepared, $report)) {
            return;
        }

        Db::transaction(function () use ($prepared): void {
            $hashes = [];
            foreach ($prepared as $row) {
                $current = Db::name('config')->where('scope', $row['scope'])->where('name', $row['name'])->value('value');
                if ($current === null) {
                    Db::name('config')->insert($row);
                } elseif (!JsonColumn::same($current, $row['value'])) {
                    // JSON 列读出值已被 MySQL 规范化（`, ` 分隔），不能与 json_encode 文本直接比字符串。
                    Db::name('config')->where('scope', $row['scope'])->where('name', $row['name'])->update([
                        'value'      => $row['value'],
                        'updated_at' => $row['updated_at'],
                    ]);
                }
                $hashes['provide:' . $row['name']] = RowHash::compute(['value' => $row['value']]);
            }
            (new Ledger())->markFinished($this->name(), $hashes);
        });

        $this->cacheKey->bumpDomain('config');
    }

    /**
     * 把 v10 带前导逗号的规则串拆成字母数组，丢掉不属于 `$allowed` 的字母（去重、保序）。
     * 公开静态方法，供 #4（`config` 步骤）、#7（actor/role/website 的同类映射）复用。
     *
     * @param array<int, string> $allowed
     *
     * @return array{letters: array<int, string>, dropped: array<int, string>}
     */
    public static function splitRules(string $raw, array $allowed): array
    {
        $letters = [];
        $dropped = [];
        foreach (explode(',', $raw) as $letter) {
            $letter = trim($letter);
            if ($letter === '') {
                continue;
            }
            if (in_array($letter, $allowed, true)) {
                $letters[$letter] = $letter;
            } else {
                $dropped[$letter] = $letter;
            }
        }

        return ['letters' => array_values($letters), 'dropped' => array_values($dropped)];
    }

    /**
     * @return array<int, array{scope: string, name: string, value: string, updated_at: string}>|null
     */
    private function prepare(Report $report): ?array
    {
        $root = V10SiteRoot::resolve($this->v10Root, $this->name(), $report);
        if ($root === null) {
            return null;
        }

        $path = $root . '/' . self::CONFIG_FILE;
        if (!is_file($path)) {
            $report->error($this->name(), ReportCode::V10_SITE_ROOT_MISSING, 'v10', 0, "v10 配置文件不存在：{$path}，本步骤已跳过");

            return null;
        }

        try {
            $source = PhpArrayFileReader::read($path);
        } catch (UnsafePhpArrayFileException $e) {
            $report->error($this->name(), ReportCode::V10_CONFIG_FILE_UNSAFE, self::CONFIG_FILE, 0, $e->getMessage());

            return null;
        }

        $collect = is_array($source['collect'] ?? null) ? $source['collect'] : [];
        $rows    = [];
        foreach (self::TYPES as $type => $mid) {
            $section = is_array($collect[$type] ?? null) ? $collect[$type] : [];
            foreach (['inrule' => CollectRuleLetters::inrule($mid), 'uprule' => CollectRuleLetters::uprule($mid)] as $rule => $allowed) {
                if (!array_key_exists($rule, $section)) {
                    continue;
                }

                $split = self::splitRules((string) $section[$rule], $allowed);
                if ($split['dropped'] !== []) {
                    $report->warn(
                        $this->name(),
                        ReportCode::COLLECT_RULE_LETTER_DROPPED,
                        self::CONFIG_FILE,
                        'collect.' . $type . '.' . $rule,
                        "v10 字母 [" . implode(',', $split['dropped']) . "] 不在 v11 {$type} 的 {$rule} 字母表内，已丢弃；原值='" . (string) $section[$rule] . "'",
                    );
                }

                $rows[] = [
                    'scope'      => 'provide',
                    'name'       => 'ingest_' . $rule . '_' . $type,
                    'value'      => (string) json_encode($split['letters'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'updated_at' => date('Y-m-d H:i:s'),
                ];
            }
        }

        return $rows;
    }

    /**
     * @param array<int, array{scope: string, name: string, value: string, updated_at: string}> $rows
     */
    private function guard(array $rows, Report $report): bool
    {
        $names = [];
        foreach (array_keys(self::TYPES) as $type) {
            $names[] = 'ingest_inrule_' . $type;
            $names[] = 'ingest_uprule_' . $type;
        }

        /** @var array<int, array<string, mixed>> $existing */
        $existing = Db::name('config')->where('scope', 'provide')->whereIn('name', $names)->select()->toArray();

        // 没有账本时，「站长在 v11 里保存过出厂值」这类与出厂默认值相同的行不算站长的配置，不拦截。
        if ((new Ledger())->get($this->name()) === null) {
            $defaults = [
                'ingest_inrule_vod'   => ['f', 'g'], 'ingest_uprule_vod' => ['a'],
                'ingest_inrule_art'   => ['b'], 'ingest_uprule_art' => ['a', 'd'],
                'ingest_inrule_manga' => ['a'], 'ingest_uprule_manga' => ['a'],
            ];
            $existing = array_values(array_filter($existing, static function (array $row) use ($defaults): bool {
                return !JsonColumn::same($row['value'], (string) json_encode($defaults[(string) $row['name']] ?? null, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }));
        }

        $targets = array_map(static fn (array $r): array => [
            'id'         => 'provide:' . $r['name'],
            'key'        => null,
            'attributes' => ['value' => $r['value']],
        ], $existing);
        $incoming = array_map(static fn (array $r): array => ['id' => 'provide:' . $r['name'], 'key' => null], $rows);

        return (new TargetGuard())->check($report, $this->name(), 'config', array_column($incoming, 'id'), $targets, $incoming);
    }
}
