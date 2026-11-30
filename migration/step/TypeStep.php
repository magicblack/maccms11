<?php

declare(strict_types=1);

namespace migration\step;

use app\common\util\CacheKey;
use app\common\util\Pinyin;
use app\common\util\V10FactorySeed;
use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\CollationKey;
use migration\support\Convert;
use migration\support\Dedup;
use migration\support\Ledger;
use migration\support\RowHash;
use migration\support\TargetGuard;
use think\facade\Db;

/**
 * `mac_type` → `type`（+ 分类切片已上线的 en/union_ids/extend 落库口径，见计划
 * 「与已合并切片口径的对齐」）。
 */
final class TypeStep implements Step
{
    private const ALLOWED_MID = [1, 2, 3, 8, 9, 11, 12];

    private const MAX_SMALLINT_UNSIGNED = 65535;

    // type.en varchar(60)（database/migrations/20260910000003_create_taxonomy_tables.php）。
    private const EN_MAX_LENGTH = 60;

    public function __construct(private readonly CacheKey $cacheKey)
    {
    }

    public function name(): string
    {
        return 'type';
    }

    public function precheck(Report $report): void
    {
        $prepared = $this->transformRows($this->sourceRows(), $report);
        $this->guardTarget($prepared, $report);
    }

    /**
     * 预检用：迁移时本步骤会写入的分类 id => pid/mid。与 `run()` 同一个 {@see self::transformRows()}，
     * 诊断信息丢弃（本步骤自己的 `precheck()` 已经报过）。
     *
     * @return array<int, array{pid: int, mid: int}>
     */
    public function plannedTypeInfo(): array
    {
        $result = [];
        foreach ($this->transformRows($this->sourceRows(), new Report()) as $attributes) {
            $result[(int) $attributes['id']] = ['pid' => (int) $attributes['pid'], 'mid' => (int) $attributes['mid']];
        }

        return $result;
    }

    public function run(Report $report): void
    {
        $prepared = $this->transformRows($this->sourceRows(), $report);

        // 独立审核第四轮 P3-4：互斥锁的粒度改为整次 `v10:migrate` 运行一次
        // （在 app\common\command\V10Migrate::execute() 里持锁），不再是每个
        // 步骤各自加锁——这里不再调用 MigrationLock::run()，调用方已经持锁。
        // 独立审核第三轮 P3-7：TargetGuard 的判定仍然放在写入之前，消除"判定"
        // 与"写入"之间的窗口期竞态。
        if (!$this->guardTarget($prepared, $report)) {
            return;
        }

        Db::transaction(function () use ($prepared, $report): void {
            if ($this->onlyFactoryRows()) {
                Db::name('type')->where('id', '>', 0)->delete();
            }

            $hashes = [];
            foreach ($prepared as $attributes) {
                $this->upsertVerified($attributes, $report);
                $hashes[$attributes['id']] = RowHash::compute($attributes);
            }
            (new Ledger())->markFinished($this->name(), $hashes);
        });

        // 独立审核第二轮 P2-5：只有事务成功提交（上面那行不抛异常）才失效缓存；
        // 事务失败时异常会在到达这里之前就已经从这个方法抛出，这一行不会执行。
        $this->cacheKey->bumpDomain('type');
    }

    /**
     * 目标库覆盖保护，语义见 `migration\support\TargetGuard` 类文档
     * （独立审核第二轮 P1-1，第三轮 P1-2/P2-3/P2-4 修订）。
     *
     * 比较键改用 `CollationKey::key()`（独立审核第三轮 P1-1a）：`type.en` 所在
     * `utf8mb4_0900_ai_ci` 大小写/重音/全角不敏感，纯 PHP 的 `mb_strtolower()`
     * 折叠不出这套等价关系。
     *
     * @param array<int, array<string, mixed>> $prepared
     */
    private function guardTarget(array $prepared, Report $report): bool
    {
        /** @var \think\db\Query $query */
        $query = Db::name('type');
        /** @var array<int, array<string, mixed>> $existing */
        $existing = $this->onlyFactoryRows() ? [] : $query->select()->toArray();

        $keys = CollationKey::keys(array_merge(
            array_column($existing, 'en'),
            array_column($prepared, 'en'),
        ));

        $targetRows = array_map(
            static fn (array $row): array => [
                'id'         => (int) $row['id'],
                'key'        => $keys[(string) $row['en']] ?? '',
                'attributes' => self::attributesForHash($row),
            ],
            $existing,
        );

        $incomingRows = array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'key' => $keys[(string) $row['en']] ?? ''],
            $prepared,
        );

        return (new TargetGuard())->check(
            $report,
            $this->name(),
            'mac_type',
            array_column($prepared, 'id'),
            $targetRows,
            $incomingRows,
        );
    }

    /**
     * 账本为空且 `type` 只有全新安装播种的 18 个示例分类、内容表都是空的：预检视同空表，
     * 正式迁移在同一事务里先删掉示例分类再迁入，结果等于 v10 源库（同 `DownloaderStep`）。站长动过任何一行、或已有内容
     * 引用分类，就维持 `target_not_empty` 保护。
     */
    private function onlyFactoryRows(): bool
    {
        return (new Ledger())->get($this->name()) === null && V10FactorySeed::isPristine('type');
    }

    /**
     * 目标表一行（`select()->toArray()` 的结果）在本步骤账本里的哈希，与重跑时 {@see self::guardTarget()} 的比对口径相同。
     * 后续步骤改写了本步骤迁入的分类行时，用它刷新账本。
     *
     * @param array<string, mixed> $row
     */
    public static function ledgerHash(array $row): string
    {
        return RowHash::compute(self::attributesForHash($row));
    }

    /**
     * 从目标表整行（`select()->toArray()` 的结果）里挑出与写入时同一组列，
     * 保证 `RowHash::compute()` 在"写入时"和"重跑校验时"看到的是同一份键集合
     * （否则哈希必然对不上，误判成"被修改过"）。
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function attributesForHash(array $row): array
    {
        return array_intersect_key($row, array_flip([
            'id', 'name', 'en', 'sort', 'mid', 'pid', 'status',
            'tpl', 'tpl_list', 'tpl_detail', 'tpl_play', 'tpl_down',
            'seo_key', 'seo_des', 'seo_title', 'union_ids', 'extend',
            'logo', 'pic', 'jump_url',
        ]));
    }

    /** @return array<int, array<string, mixed>> */
    private function sourceRows(): array
    {
        // `Db::connect()` 声明返回 ConnectionInterface（无 newQuery()/name()），
        // 实际运行时是 think\db\PDOConnection，->name() 走 Connection::__call()
        // 转发到 newQuery()；显式标注真实类型再经 newQuery() 拿到 think\db\Query
        // 给 PHPStan（同 app\common\service\TypeService::countsByType() 的处理方式）。
        /** @var \think\db\Connection $connection */
        $connection = Db::connect('v10');
        /** @var \think\db\Query $query */
        $query = $connection->newQuery();

        return $query->name('type')->order('type_id', 'asc')->select()->toArray();
    }

    /**
     * 校验 + 转换，precheck/run 共用。返回值只在 `run()` 里被实际写入；`precheck()`
     * 调用同一逻辑只为了产出报告，不落库。
     *
     * 特意保留 `public`：`type_id > 65535` 这条边界在真实 v10 库里结构性不可达
     * （`mac_type.type_id` 本身是 `smallint(6) unsigned`，见计划「实施修订」第 4 条），
     * 只能靠构造内存行数组直接单测这个方法来覆盖。
     *
     * en 去重（独立审核第二轮 P1-2/P1-3）：先算出每一行「去重前」应得的 en（大小写/
     * 字符集清洗、拼音兜底），再统一交给 `Dedup::assignUnique()` 一次性分配——
     * 按 id 升序（源表主键序，是源数据本身的纯函数，不依赖运行时扫描顺序）逐个
     * 分配，撞了就在“截断后的原值”后面追加 `-<id>` 直至不冲突，从根上避免
     * 「批内交叉碰撞」（如 movie / movie-3 / movie）产生两个相同的最终值。
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<string, mixed>>
     */
    public function transformRows(array $rows, Report $report): array
    {
        $validIds = [];
        foreach ($rows as $row) {
            $id = (int) $row['type_id'];
            if ($id >= 1 && $id <= self::MAX_SMALLINT_UNSIGNED) {
                $validIds[$id] = true;
            }
        }

        /** @var array<int, array{id: int, attributes: array<string, mixed>, en: string}> $candidates */
        $candidates = [];

        foreach ($rows as $row) {
            $id = (int) $row['type_id'];

            if ($id < 1 || $id > self::MAX_SMALLINT_UNSIGNED) {
                $report->error($this->name(), ReportCode::TYPE_ID_OUT_OF_RANGE, 'mac_type', $id, "type_id={$id} 超出 smallint unsigned 范围（1-65535），已跳过、不写入");

                continue;
            }

            $mid = (int) $row['type_mid'];
            if (!in_array($mid, self::ALLOWED_MID, true)) {
                $report->error($this->name(), ReportCode::TYPE_MID_INVALID, 'mac_type', $id, "type_mid={$mid} 不在允许集合 {1,2,3,8,9,11,12} 内，已跳过、不写入");

                continue;
            }

            $pid = (int) $row['type_pid'];
            if ($pid !== 0 && !isset($validIds[$pid])) {
                $report->warn($this->name(), ReportCode::TYPE_PID_ORPHAN, 'mac_type', $id, "type_pid={$pid} 指向的分类不存在，已置 0");
                $pid = 0;
            }

            $en = $this->resolveEn($id, (string) $row['type_en'], (string) $row['type_name'], $report);

            $unionIds = $this->resolveUnionIds((string) $row['type_union'], $id, $report);

            $extend = Convert::unserializeToJson((string) $row['type_extend']);
            if ($extend === null) {
                $report->warn($this->name(), ReportCode::TYPE_EXTEND_DECODE_FAILED, 'mac_type', $id, 'type_extend 反序列化失败，已置为空对象');
                $extend = [];
            }

            $candidates[] = [
                'id'         => $id,
                'en'         => $en,
                'attributes' => [
                    'id'         => $id,
                    'name'       => (string) $row['type_name'],
                    'sort'       => min((int) $row['type_sort'], self::MAX_SMALLINT_UNSIGNED),
                    'mid'        => $mid,
                    'pid'        => $pid,
                    'status'     => (int) $row['type_status'],
                    'tpl'        => (string) $row['type_tpl'],
                    'tpl_list'   => (string) $row['type_tpl_list'],
                    'tpl_detail' => (string) $row['type_tpl_detail'],
                    'tpl_play'   => (string) $row['type_tpl_play'],
                    'tpl_down'   => (string) $row['type_tpl_down'],
                    'seo_key'    => (string) $row['type_key'],
                    'seo_des'    => (string) $row['type_des'],
                    'seo_title'  => (string) $row['type_title'],
                    'union_ids'  => json_encode(array_values($unionIds), JSON_UNESCAPED_UNICODE),
                    'extend'     => json_encode($extend === [] ? new \stdClass() : $extend, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'logo'       => (string) $row['type_logo'],
                    'pic'        => (string) $row['type_pic'],
                    'jump_url'   => (string) $row['type_jumpurl'],
                ],
            ];
        }

        $dedupInput = array_map(
            static fn (array $c): array => ['id' => $c['id'], 'value' => $c['en']],
            $candidates,
        );
        $finalEn = Dedup::assignUnique($dedupInput, self::EN_MAX_LENGTH, [], CollationKey::key(...));

        $prepared = [];
        foreach ($candidates as $candidate) {
            $id       = $candidate['id'];
            $original = $candidate['en'];
            $final    = $finalEn[$id];

            if ($final !== $original) {
                $report->warn($this->name(), ReportCode::TYPE_EN_DEDUPLICATED, 'mac_type', $id, "en '{$original}' 与已迁移的其它分类重复，已改为 '{$final}'");
            }

            $attributes       = $candidate['attributes'];
            $attributes['en'] = $final;
            $prepared[]       = $attributes;
        }

        return $prepared;
    }

    /**
     * `en` 规范化：非空按小写 + 字符集清洗；清洗后为空或原值本就为空时用拼音兜底；
     * 拼音结果仍为空则退回 `type-<id>`。
     *
     * 独立审核第二轮 P3-13：拼音兜底「成功」与「失败退回 type-<id>」拆成两个
     * 不同 level 的 code——TYPE_EN_GENERATED 固定 info，TYPE_EN_FALLBACK 固定
     * warn，不再出现同一个 code 在不同分支报不同 level 的情况。
     */
    private function resolveEn(int $id, string $original, string $name, Report $report): string
    {
        if ($original === '') {
            $slug = strtolower(Pinyin::slug($name));
            if ($slug === '') {
                $en = 'type-' . $id;
                $report->warn($this->name(), ReportCode::TYPE_EN_FALLBACK, 'mac_type', $id, "type_en 原值为空且拼音结果也为空，已生成为 '{$en}'");

                return $en;
            }

            $report->info($this->name(), ReportCode::TYPE_EN_GENERATED, 'mac_type', $id, "type_en 原值为空，已用拼音生成为 '{$slug}'");

            return $slug;
        }

        $lower     = strtolower($original);
        $sanitized = trim((string) preg_replace('/[^a-z0-9-]+/', '-', $lower), '-');

        if ($sanitized === '') {
            $slug = strtolower(Pinyin::slug($name));
            if ($slug === '') {
                $en = 'type-' . $id;
                $report->warn($this->name(), ReportCode::TYPE_EN_FALLBACK, 'mac_type', $id, "type_en 原值 '{$original}' 不含合法字符，拼音结果也为空，已生成为 '{$en}'");

                return $en;
            }

            $report->info($this->name(), ReportCode::TYPE_EN_GENERATED, 'mac_type', $id, "type_en 原值 '{$original}' 不含合法字符，已用拼音生成为 '{$slug}'");

            return $slug;
        }

        if ($sanitized !== $original) {
            $report->info($this->name(), ReportCode::TYPE_EN_NORMALIZED, 'mac_type', $id, "type_en 原值 '{$original}' 规范化为 '{$sanitized}'");
        }

        return $sanitized;
    }

    /**
     * 独立审核第二轮 P3-12：`type_union` 逗号串中非整数、或超出 1-65535 范围的
     * 元素不再默默丢弃，改为报 warn 并在 detail 里列出被丢弃的原始值。
     *
     * @return array<int, int>
     */
    private function resolveUnionIds(string $raw, int $id, Report $report): array
    {
        $tokens = Convert::csvToJsonArray($raw);

        $valid   = [];
        $invalid = [];
        foreach ($tokens as $token) {
            if (ctype_digit($token) && (int) $token >= 1 && (int) $token <= self::MAX_SMALLINT_UNSIGNED) {
                $valid[] = (int) $token;
            } else {
                $invalid[] = $token;
            }
        }

        if ($invalid !== []) {
            $report->warn($this->name(), ReportCode::TYPE_UNION_INVALID, 'mac_type', $id, 'type_union 中以下元素非法（非整数或超出 1-65535），已丢弃：' . implode(',', $invalid));
        }

        return array_values(array_unique($valid));
    }

    /**
     * 独立审核第三轮 P1-1b：写入后立刻核对——按 id 查回来的 `en` 必须等于本次
     * 打算写入的 `en`。如果 `ON DUPLICATE KEY UPDATE` 因为唯一键（`en`）冲突
     * 顶替了"另一个 id"的行，本次这个 id 底下就查不到我们刚写的值，说明批内
     * 去重/TargetGuard 的比较键判断出了问题（P1-1a 的兜底防线）——报 error 并
     * 抛异常触发整步事务回滚。
     *
     * 独立审核第四轮跟进：`type.en` 目前只有普通索引 `idx_en`（见
     * `database/migrations/20260910000003_create_taxonomy_tables.php`），不是
     * 唯一索引——上面说的"ON DUPLICATE KEY UPDATE 因为唯一键冲突顶替另一行"
     * 在当前表结构下不会被真实的 MySQL 唯一键冲突触发，这段核对逻辑暂时是
     * 保留但不会生效的兜底，等 `uk_en` 唯一索引上线后才会真正起作用（见计划
     * 文档「已知限制」）。
     *
     * @param array<string, mixed> $attributes
     */
    private function upsertVerified(array $attributes, Report $report): void
    {
        /** @var \think\db\Query $query */
        $query = Db::name('type');
        // `id` 故意不放进 ON DUPLICATE KEY UPDATE 的列表：如果放进去，遇到「唯一键
        // （en）冲突但 id 不同」时，MySQL 会把冲突的那一行的主键也顺带改成本次
        // 打算写入的 id（因为它也在 UPDATE 列表里），下面按 id 回查会"碰巧"查到
        // 刚被顶替的那一行，核对形同虚设。不更新 id，冲突时那一行的 id 保持不变，
        // 下面按本次 id 回查自然查不到期望的 en，才能真的抓出顶替
        // （独立审核第三轮 P1-1b）。
        $query->duplicate(array_diff(array_keys($attributes), ['id']))->insert($attributes);

        /** @var \think\db\Query $verify */
        $verify = Db::name('type');
        $actual = $verify->where('id', $attributes['id'])->value('en');

        if ($actual !== $attributes['en']) {
            $report->error(
                $this->name(),
                ReportCode::UNIQUE_KEY_COLLISION,
                'mac_type',
                $attributes['id'],
                "写入 id={$attributes['id']}（en='{$attributes['en']}'）后核对发现该 id 下的 en 不是刚写入的值，"
                . 'ON DUPLICATE KEY UPDATE 疑似顶替了另一行，已整步回滚',
            );

            throw new \RuntimeException('unique key collision on type id=' . $attributes['id']);
        }
    }
}
