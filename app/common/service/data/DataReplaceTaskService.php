<?php

declare(strict_types=1);

namespace app\common\service\data;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\job\Data\DataReplaceJob;
use app\common\service\database\ClaimOutcome;
use app\common\service\database\DatabaseTablesService;
use app\common\util\LegacyDataFilterParser;
use think\db\PDOConnection;
use think\db\Query;
use think\facade\Db;
use think\facade\Queue;

/**
 * 批量数据操作任务登记 + 状态机（阶段 12「后台管理全集」计划任务包 12E
 * 「批量数据操作」，v11 取舍 5）。真正的替换由
 * `app\common\job\Data\DataReplaceJob`（队列 `data.replace`）执行，本类
 * 只做：白名单校验、预览（只读，不改数据）、登记任务行、投递队列、状态机
 * 的条件更新——写法仿 12D `app\common\service\database\BackupTaskService`，
 * 三态裁决直接复用它的 `ClaimOutcome` 枚举（语义完全通用，不为同一个
 * "queued/running/done-or-failed"三态判定再造一个同构类型）。
 *
 * **独立审核第一轮返工项 1（锁范围重设计）**：`execute()` 分两阶段。
 * 阶段一（{@see scanPage()}，普通 SELECT，不加锁）现查命中的
 * id + 当时的字段值；阶段二把 id 列表按 {@see CHUNK_SIZE} 分块，每块
 * 各自一个事务，用 `WHERE id IN (<本块 id>) FOR UPDATE`
 * （{@see executeChunk()}）——这是纯主键查找，只锁这一块要动的行，不做
 * 任何谓词扫描，不会像"直接对匹配谓词加 FOR UPDATE"那样在无索引字段上
 * 全表扫描并锁住扫描到的每一行（哪怕它们根本不匹配替换条件）。每块内
 * 逐行复核当前值是否仍等于阶段一读到的值：一致才写原值快照 + 执行替换，
 * 不一致则跳过（`status=skipped`），原值与复核时的当前值都记进快照，
 * 不会用陈旧值静默覆盖别人已经改过的数据。**因此不再保证整体回滚**：
 * 某一块失败时，之前已提交的块保留其真实结果，任务标记 `failed`，
 * 结果集里的 `replaced`/`skipped` 数字反映"已经真正落地"的部分——这与
 * 取舍 5「记录原值供人工回溯、不做自动回滚」是同一哲学的延伸，"部分
 * 执行 + 每行结果准确"比"全有或全无"对批量工具更有用。
 *
 * **（照 v10 `Database::rep()`/`DataReplace::doReplace()` 不设上限）**：取消 10000 行上限。命中行改为按主键游标
 * 分页扫描（{@see scanPage()}，`id > 上一页最后 id ORDER BY id LIMIT CHUNK_SIZE`）：预览流式计数、增量算指纹，执行时每页先不加锁
 * 读出再按主键加锁复核（即上面的阶段一/阶段二，按页交替进行），内存只与页大小有关。另加过滤条件（id 范围、分类、仅超级管理员可用的
 * 附加 WHERE，见 {@see normalizeFilters()}）与超级管理员的任意表任意文本列（{@see assertTarget()}）。
 *
 * **取舍 5 的可验证判据（预览指纹）**：`preview()` 对匹配到的每一行按
 * `id + 当前字段内容` 算一份 sha256 指纹（{@see fingerprintPart()}），
 * 不是只覆盖行数或 id 集合——只覆盖 id 集合的话，预览之后有人改了某一行
 * 的内容（id 集合不变）指纹却不会变，就挡不住"数据已经变了还带着旧指纹
 * 提交执行"这个场景。`submitGeneric()`/`submitPlayer()` 按相同条件重新
 * 计算一次指纹，`hash_equals()` 比对不一致直接 409
 * `data_replace_fingerprint_stale`，不创建任何任务行、不改动任何数据。
 *
 * **任务重投绝不自动重跑**（`DataReplaceJob` 对 `ClaimOutcome::
 * RecoveredFromCrash` 的处理见该类文档）：批量替换不是"从零重新导出，
 * 天然幂等覆盖写"的操作（12D `BackupJob` 那种），`contains` 匹配模式下
 * 重跑有可能把 `replace_value` 已经写进去的行再匹配一次（若
 * `replace_value` 本身包含 `search_value` 子串）导致数据被二次污染；
 * 即使匹配模式是幂等的，"原值记录只在第一次真正执行时写入"这条也要求
 * 绝不重复执行——否则 {@see execute()} 第二次跑会把 `data_replace_task_row`
 * 里已经记录的原值覆盖成"第一次替换后的值"，人工回溯这个取舍就彻底
 * 失效了。因此裁定与 12D `RestoreJob` 完全一致：`RecoveredFromCrash`
 * 直接标记失败，交给人工重新预览、重新提交（会拿到全新的指纹校验）。
 */
final class DataReplaceTaskService
{
    public const KIND_DATA_REPLACE = 0;
    public const KIND_BATCH_PLAYER = 1;

    public const STATUS_QUEUED  = 0;
    public const STATUS_RUNNING = 1;
    public const STATUS_DONE    = 2;
    public const STATUS_FAILED  = 3;

    public const MATCH_EXACT    = 0;
    public const MATCH_CONTAINS = 1;

    /**
     * 单次批量操作命中行数上限，与阶段 2C `vod_batch_too_many` 等既有
     * 批量操作上限同一数量级——超过这个规模应该拆分成多次操作或走迁移，
     * 不适合塞进一次同步预览 + 一次队列任务里处理。
     */

    /** 预览响应携带的样本条数（取舍 5 原文："返回命中行数与前 N 条样本"）。 */
    private const SAMPLE_SIZE = 20;

    /** 预览样本里每个原值最多返回的字符数。 */
    private const SAMPLE_VALUE_CHARS = 500;

    /**
     * 独立审核第一轮返工项 1：阶段二分块加锁的块大小。选 500 是在"块越小、
     * 单次持锁时间越短"与"块越小、事务数越多、总耗时越高"之间取的折中，
     * 与 12D 备份分片等既有批量操作的分片量级一致（同一数量级，不是巧合
     * 相同的值，各自独立选定）。
     */
    private const CHUNK_SIZE = 500;

    /**
     * 批量数据操作专用的队列连接（`config/queue.php` 的 `data` 连接）。
     * 不复用 12D 的 `db` 连接、也不复用默认 `redis` 连接——**真实理由是
     * 队首阻塞（head-of-line blocking），不是 `retry_after` 不够用**（独立
     * 审核第一轮返工项 2：早期文档在这里写过"`retry_after` 仍是 600 秒
     * 量级不够用"，审核实测单次上限 10000 行的替换只需约 8.5 秒，对
     * `retry_after=600` 有约 70 倍余量，那条理由在事实上不成立，已改写）。
     *
     * `db.backup`/`db.restore` 是分钟级的全库长任务，如果与批量替换共用
     * 同一个单副本 worker，一次正在跑的全库备份会让排在它后面的批量替换
     * 干等几分钟——批量替换通常几秒到几十秒内跑完，这正是 12D 当初把
     * `db.backup`/`db.restore` 从默认 `redis` 连接分离出去要解决的"长
     * 任务阻塞短任务"问题在这里的镜像重现，只是阻塞的对象换成了批量
     * 替换本身。不复用默认 `redis`（`buffer.flush`/`collect.*` 等）理由
     * 对称：不应该让一次批量替换去挤占采集/缓冲任务的处理时机，反过来
     * 也不应该让高频的采集/缓冲任务排在一次批量替换后面。`retry_after`
     * 取 900 秒只是给最坏情况留的宽松余量，不是隔离的理由。详见
     * `docs/contracts/admin-data-replace.md`「部署清单」节 Q1。
     */
    private const QUEUE_CONNECTION = 'data';
    private const QUEUE_NAME       = 'data.replace';

    private const TASK_TABLE = 'data_replace_task';
    private const ROW_TABLE  = 'data_replace_task_row';

    /** `data_replace_task_row.status`：已替换 / 复核时发现内容已变而跳过。 */
    private const ROW_REPLACED = 0;
    private const ROW_SKIPPED  = 1;

    /** ：超级管理员的任意表替换不能对准任务表自己。 */
    private const SELF_TABLES = [self::TASK_TABLE, self::ROW_TABLE];

    /** ：超级管理员可替换的列类型（v10 `rep` 不限类型，v11 只开放文本列，数值/日期列的子串替换没有意义）。 */
    private const TEXT_TYPES = ['char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext'];

    /** ：附加 WHERE 长度上限（v10 `sanitizeRepWhereClause()` 同值）。 */
    private const WHERE_MAX_BYTES = 500;

    /** ：附加 WHERE 照 v10 必须以 AND 开头，捕获其后的条件。 */
    private const WHERE_PATTERN = '/\A\s*AND\s+(.+)\z/is';

    public function __construct(private readonly DatabaseTablesService $tables)
    {
    }

    /**
     * `POST /admin/data-replace/preview`：只读，不改数据。
     *
     * @param array<string, mixed> $filters 见 {@see normalizeFilters()}
     *
     * @return array<string, mixed>
     */
    public function previewGeneric(string $table, string $field, string $matchMode, string $search, array $filters = [], bool $isSuper = false): array
    {
        $this->assertTarget($table, $field, $isSuper);

        return $this->buildPreview($table, $field, self::parseMatchMode($matchMode), $search, $this->normalizeFilters($filters, $table, $isSuper));
    }

    /**
     * ：替换目标。白名单内的 `(表, 字段)` 持 `data.replace` 即可；其余只有超级管理员能用（v10 `Database::rep()` 对任意表），
     * 且要求表存在、有 `id` 列、字段是文本列、不是任务表自己。
     */
    private function assertTarget(string $table, string $field, bool $isSuper): void
    {
        if (DataFieldWhitelist::isGenericAllowed($table, $field)) {
            return;
        }
        if (!$isSuper) {
            throw new ApiException(ErrorCode::Forbidden);
        }
        if (in_array($table, self::SELF_TABLES, true) || !in_array($table, $this->tables->tableNames(), true)) {
            throw new ApiException(ErrorCode::DataReplaceTargetInvalid);
        }
        $columns = $this->columnTypes($table);
        if (!isset($columns['id'], $columns[$field]) || !in_array($columns[$field]['data_type'], self::TEXT_TYPES, true)) {
            throw new ApiException(ErrorCode::DataReplaceTargetInvalid);
        }
    }

    /**
     * 表的真实列（`information_schema`，按库内顺序）。
     *
     * @return array<string, array{column_type: string, data_type: string}>
     */
    private function columnTypes(string $table): array
    {
        /** @var PDOConnection $connection */
        $connection = Db::connect();
        /** @var list<array{COLUMN_NAME: string, COLUMN_TYPE: string, DATA_TYPE: string}> $rows */
        $rows = $connection->query(
            'SELECT COLUMN_NAME, COLUMN_TYPE, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION',
            [Db::name($table)->getTable()],
        );

        $columns = [];
        foreach ($rows as $row) {
            $columns[(string) $row['COLUMN_NAME']] = ['column_type' => (string) $row['COLUMN_TYPE'], 'data_type' => strtolower((string) $row['DATA_TYPE'])];
        }

        return $columns;
    }

    /**
     * ：过滤条件（预览与提交同一组，任务行存 JSON，执行时按它重建）。
     *
     * - `id_min`/`id_max`：正整数闭区间。
     * - `type_id`：表有 `type_id` 列时按它；有 `vod_id` 列（播放/下载地址与来源子表）时按所属影片的分类；都没有 422。
     * - `where`：仅超级管理员（否则 403）。照 v10 必须以 `AND` 开头、不超过 500 字节；去掉 `AND` 后交给 {@see LegacyDataFilterParser}
     *   （列名限于该表真实列，只接受列/比较/IN/LIKE/AND/OR/括号/字面量），解析成 AST 后用查询构造器参数绑定重建——v10 是关键字黑名单后
     *   原样拼进 SQL，这里原始文本不进 SQL（偏离 (2) 安全），v10 黑名单拦的每一种写法在这套语法里都过不了。
     *
     * @param array<string, mixed> $raw
     *
     * @return array{id_min?: int, id_max?: int, type_id?: int, where?: string}
     */
    private function normalizeFilters(array $raw, string $table, bool $isSuper): array
    {
        if (array_diff_key($raw, ['id_min' => true, 'id_max' => true, 'type_id' => true, 'where' => true]) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $filters = [];
        foreach (['id_min', 'id_max', 'type_id'] as $key) {
            if (!array_key_exists($key, $raw) || $raw[$key] === null || $raw[$key] === '') {
                continue;
            }
            $value = filter_var($raw[$key], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($value === false) {
                throw new ApiException(ErrorCode::ValidationFailed, (string) lang('data_replace.positive_int', ['field' => $key]));
            }
            $filters[$key] = $value;
        }
        if (isset($filters['id_min'], $filters['id_max']) && $filters['id_min'] > $filters['id_max']) {
            throw new ApiException(ErrorCode::ValidationFailed, (string) lang('data_replace.id_range_invalid'));
        }

        $columns = null;
        if (isset($filters['type_id'])) {
            $columns = $this->columnTypes($table);
            if (!isset($columns['type_id']) && !isset($columns['vod_id'])) {
                throw new ApiException(ErrorCode::ValidationFailed, (string) lang('data_replace.no_type_filter'));
            }
        }

        $where = $raw['where'] ?? null;
        if ($where !== null && $where !== '') {
            if (!$isSuper) {
                throw new ApiException(ErrorCode::Forbidden);
            }
            if (!is_string($where) || strlen($where) > self::WHERE_MAX_BYTES || preg_match(self::WHERE_PATTERN, $where, $m) !== 1) {
                throw new ApiException(ErrorCode::ValidationFailed, (string) lang('data_replace.where_invalid'));
            }
            $columns ??= $this->columnTypes($table);
            (new LegacyDataFilterParser(array_keys($columns)))->parse($m[1]);
            $filters['where'] = $where;
        }

        return $filters;
    }

    /**
     * 匹配条件 + 过滤条件（{@see normalizeFilters()} 已校验过的值）。
     *
     * @param array{id_min?: int, id_max?: int, type_id?: int, where?: string} $filters
     */
    private function applyConditions(Query $query, string $table, string $field, int $matchMode, string $search, array $filters): void
    {
        if ($matchMode === self::MATCH_EXACT) {
            $query->where($field, '=', $search);
        } else {
            $query->whereRaw('`' . $field . '` LIKE ?', ['%' . self::escapeLike($search) . '%']);
        }

        if (isset($filters['id_min'])) {
            $query->where('id', '>=', $filters['id_min']);
        }
        if (isset($filters['id_max'])) {
            $query->where('id', '<=', $filters['id_max']);
        }
        if (!isset($filters['type_id']) && !isset($filters['where'])) {
            return;
        }

        $columns = $this->columnTypes($table);
        if (isset($filters['type_id'])) {
            $typeId = $filters['type_id'];
            if (isset($columns['type_id'])) {
                $query->where('type_id', '=', $typeId);
            } else {
                $query->whereIn('vod_id', static function (Query $sub) use ($typeId): void {
                    $sub->name('vod')->where('type_id', '=', $typeId)->field('id');
                });
            }
        }
        if (isset($filters['where']) && preg_match(self::WHERE_PATTERN, $filters['where'], $m) === 1) {
            $parser = new LegacyDataFilterParser(array_keys($columns));
            $parser->applyTo($query, $parser->parse($m[1]));
        }
    }

    /**
     * ：超级管理员可选的全部表（任意表替换的表名下拉）。
     *
     * @return list<string>
     */
    public function allTables(): array
    {
        return array_values(array_diff($this->tables->tableNames(), self::SELF_TABLES));
    }

    /**
     * `GET /admin/data-replace/fields`（v10 `DataReplace::getFields`）：可替换的表与字段，字段类型取自 `information_schema`
     * （表里不存在的登记项——如插件/精简部署缺表——直接略过）。`$table` 非空时只返回该表，未登记的表 422（：超级管理员可查
     * 任意表，返回其文本列；表没有 `id` 列时字段为空，不能替换）。
     *
     * @return list<array{table: string, fields: list<array{field: string, type: string}>}>
     */
    public function listFields(?string $table, bool $isSuper = false): array
    {
        $targets = DataFieldWhitelist::genericTargets();
        if ($table !== null && $table !== '') {
            if (!isset($targets[$table])) {
                // ：超级管理员可替换任意表的文本列（v10 `Database::rep()`）。
                if (!$isSuper || in_array($table, self::SELF_TABLES, true) || !in_array($table, $this->tables->tableNames(), true)) {
                    throw new ApiException(ErrorCode::DataReplaceTargetInvalid);
                }
                $columns = $this->columnTypes($table);
                $fields  = [];
                foreach ($columns as $name => $column) {
                    if (isset($columns['id']) && in_array($column['data_type'], self::TEXT_TYPES, true)) {
                        $fields[] = ['field' => $name, 'type' => $column['column_type']];
                    }
                }

                return [['table' => $table, 'fields' => $fields]];
            }
            $targets = [$table => $targets[$table]];
        }

        $items = [];
        foreach ($targets as $name => $fields) {
            /** @var PDOConnection $connection */
            $connection = Db::connect();
            /** @var list<array{COLUMN_NAME: string, COLUMN_TYPE: string}> $columns */
            $columns = $connection->query(
                'SELECT COLUMN_NAME, COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [Db::name($name)->getTable()],
            );
            $types = array_column($columns, 'COLUMN_TYPE', 'COLUMN_NAME');

            $listed = [];
            foreach ($fields as $field) {
                if (isset($types[$field])) {
                    $listed[] = ['field' => $field, 'type' => (string) $types[$field]];
                }
            }
            $items[] = ['table' => $name, 'fields' => $listed];
        }

        return $items;
    }

    /**
     * `POST /admin/batch-player/preview`：固定表 `vod_play_source`、固定
     * 整值相等匹配，字段限定在 `flag`/`server`。
     *
     * @return array<string, mixed>
     */
    public function previewPlayer(string $field, string $old, string $target = 'all'): array
    {
        $tables = DataFieldWhitelist::playerTargetTables($target);
        if ($tables === null || !DataFieldWhitelist::isPlayerFieldAllowed($field)) {
            throw new ApiException(ErrorCode::DataReplaceTargetInvalid);
        }

        $previews = array_map(fn (string $table): array => $this->buildPreview($table, $field, self::MATCH_EXACT, $old, []), $tables);
        if (count($previews) === 1) {
            return $previews[0];
        }

        // target=all：两张表合并成一份预览。指纹 = 各表指纹按固定顺序拼接再哈希，任一表变化都使其失效；
        // 样本先播放源后下载源（id 分属各自的表）。
        $sample = [];
        foreach ($previews as $preview) {
            $sample = array_merge($sample, $preview['sample']);
        }

        return [
            'table'         => implode(',', $tables),
            'field'         => $field,
            'match_mode'    => 'exact',
            'search'        => $old,
            'matched_count' => array_sum(array_column($previews, 'matched_count')),
            'fingerprint'   => hash('sha256', implode('|', array_column($previews, 'fingerprint'))),
            'sample'        => array_slice($sample, 0, self::SAMPLE_SIZE),
        ];
    }

    /**
     * `POST /admin/data-replace`：校验指纹通过后登记任务并投递队列。
     *
     * @param array<string, mixed> $filters 见 {@see normalizeFilters()}
     *
     * @return array<string, mixed>
     */
    public function submitGeneric(string $table, string $field, string $matchMode, string $search, string $replace, string $fingerprint, ?int $createdBy, array $filters = [], bool $isSuper = false): array
    {
        $this->assertTarget($table, $field, $isSuper);

        return $this->submit(self::KIND_DATA_REPLACE, $table, $field, self::parseMatchMode($matchMode), $search, $replace, $fingerprint, $createdBy, $this->normalizeFilters($filters, $table, $isSuper));
    }

    /**
     * `POST /admin/batch-player`：同上，固定表/匹配方式。
     *
     * @return array<string, mixed>
     */
    public function submitPlayer(string $field, string $old, string $new, string $fingerprint, ?int $createdBy, string $target = 'all'): array
    {
        $tables = DataFieldWhitelist::playerTargetTables($target);
        if ($tables === null || !DataFieldWhitelist::isPlayerFieldAllowed($field)) {
            throw new ApiException(ErrorCode::DataReplaceTargetInvalid);
        }

        if (count($tables) === 1) {
            return $this->submit(self::KIND_BATCH_PLAYER, $tables[0], $field, self::MATCH_EXACT, $old, $new, $fingerprint, $createdBy);
        }

        // target=all：一份合并指纹校验通过后，每张表各登记一个任务；返回播放源任务详情，`task_ids` 列出全部。
        $scans = array_map(fn (string $table): array => $this->scanAll($table, $field, self::MATCH_EXACT, $old, []), $tables);
        if (!hash_equals(hash('sha256', implode('|', array_column($scans, 'fingerprint'))), $fingerprint)) {
            throw new ApiException(ErrorCode::DataReplaceFingerprintStale);
        }

        $ids = [];
        foreach ($tables as $index => $table) {
            $ids[] = $this->register(self::KIND_BATCH_PLAYER, $table, $field, self::MATCH_EXACT, $old, $new, $scans[$index]['fingerprint'], $createdBy, $scans[$index]['count'], []);
        }

        return ['task_ids' => $ids] + $this->detail($ids[0]);
    }

    /**
     * @param array{id_min?: int, id_max?: int, type_id?: int, where?: string} $filters
     *
     * @return array<string, mixed>
     */
    private function submit(int $kind, string $table, string $field, int $matchMode, string $search, string $replace, string $fingerprint, ?int $createdBy, array $filters = []): array
    {
        $scan = $this->scanAll($table, $field, $matchMode, $search, $filters);

        if (!hash_equals($scan['fingerprint'], $fingerprint)) {
            throw new ApiException(ErrorCode::DataReplaceFingerprintStale);
        }

        return $this->detail($this->register($kind, $table, $field, $matchMode, $search, $replace, $scan['fingerprint'], $createdBy, $scan['count'], $filters));
    }

    /**
     * 登记一个任务行并投递队列，返回任务 id。
     */
    /**
     * @param array{id_min?: int, id_max?: int, type_id?: int, where?: string} $filters
     */
    private function register(int $kind, string $table, string $field, int $matchMode, string $search, string $replace, string $fingerprint, ?int $createdBy, int $matched, array $filters): int
    {
        $now = date('Y-m-d H:i:s');
        $id  = (int) Db::name(self::TASK_TABLE)->insertGetId([
            'kind'          => $kind,
            'status'        => self::STATUS_QUEUED,
            'table_name'    => $table,
            'field_name'    => $field,
            'match_mode'    => $matchMode,
            'search_value'  => $search,
            'replace_value' => $replace,
            'filters'       => $filters === [] ? null : json_encode($filters, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'fingerprint'   => $fingerprint,
            'matched_count' => $matched,
            'created_by'    => $createdBy,
            'created_at'    => $now,
            'updated_at'    => $now,
        ]);

        Queue::connection(self::QUEUE_CONNECTION)->push(DataReplaceJob::class, ['task_id' => $id], self::QUEUE_NAME);

        return $id;
    }

    /**
     * @param array{id_min?: int, id_max?: int, type_id?: int, where?: string} $filters
     *
     * @return array<string, mixed>
     */
    private function buildPreview(string $table, string $field, int $matchMode, string $search, array $filters): array
    {
        $scan = $this->scanAll($table, $field, $matchMode, $search, $filters);

        // ：字段范围扩到正文等长文本列后，样本里的整段原值可能是几 MB，预览响应只带前 SAMPLE_VALUE_CHARS 个字符。
        $sample = array_map(
            static fn (array $row): array => ['id' => $row['id'], 'value' => mb_substr($row['value'], 0, self::SAMPLE_VALUE_CHARS)],
            $scan['sample']
        );

        return [
            'table'         => $table,
            'field'         => $field,
            'match_mode'    => $matchMode === self::MATCH_EXACT ? 'exact' : 'contains',
            'search'        => $search,
            'matched_count' => $scan['count'],
            'fingerprint'   => $scan['fingerprint'],
            'sample'        => $sample,
        ];
    }

    /**
     * 按匹配条件 + 过滤条件取下一页命中行（`id > $afterId`，按 id 升序，最多 {@see CHUNK_SIZE} 行），返回 `[{id, value, is_null}]`。
     * 预览计数/指纹、提交复核、`execute()` 阶段一都走它，口径一致。**不加锁**——需要加锁的复核在 {@see executeChunk()}，按主键进行。
     *  之前是一次读完全部命中行、超过 10000 行拒绝；现在按页游标扫描，不设上限（照 v10）。
     *
     * `is_null`：独立审核第一轮返工项 3——白名单字段全部 `NOT NULL DEFAULT ''`，但超级管理员的任意表替换可能对准可空列，显式携带
     * 这个标记，避免 `(string)` 强转把 `NULL` 与 `''` 都变成 `''`，见 {@see fingerprintPart()}。
     *
     * @param array{id_min?: int, id_max?: int, type_id?: int, where?: string} $filters
     *
     * @return list<array{id: int, value: string, is_null: bool}>
     */
    private function scanPage(string $table, string $field, int $matchMode, string $search, array $filters, int $afterId): array
    {
        /** @var Query $query */
        $query = Db::name($table)->field(['id', $field])->where('id', '>', $afterId)->order('id', 'asc')->limit(self::CHUNK_SIZE);
        $this->applyConditions($query, $table, $field, $matchMode, $search, $filters);

        /** @var list<array<string, mixed>> $found */
        $found = $query->select()->toArray();

        return array_map(
            static function (array $row) use ($field): array {
                $raw = $row[$field];

                return ['id' => (int) $row['id'], 'value' => $raw === null ? '' : (string) $raw, 'is_null' => $raw === null];
            },
            $found
        );
    }

    /**
     * 扫完全部命中行：总数、指纹（逐行增量，字节布局与  之前一次算完的相同）、前 {@see SAMPLE_SIZE} 行样本。内存只占一页。
     *
     * @param array{id_min?: int, id_max?: int, type_id?: int, where?: string} $filters
     *
     * @return array{count: int, fingerprint: string, sample: list<array{id: int, value: string, is_null: bool}>}
     */
    private function scanAll(string $table, string $field, int $matchMode, string $search, array $filters): array
    {
        $context = hash_init('sha256');
        $count   = 0;
        $sample  = [];
        $afterId = 0;
        do {
            $page = $this->scanPage($table, $field, $matchMode, $search, $filters, $afterId);
            foreach ($page as $row) {
                hash_update($context, self::fingerprintPart($row));
                if (count($sample) < self::SAMPLE_SIZE) {
                    $sample[] = $row;
                }
                $afterId = $row['id'];
            }
            $count += count($page);
        } while (count($page) === self::CHUNK_SIZE);

        return ['count' => $count, 'fingerprint' => hash_final($context), 'sample' => $sample];
    }

    /**
     * 指纹里一行的字节：id 与值都带长度前缀，避免「id=1,value=23」与「id=12,value=3」拼出同一串。
     *
     * 独立审核第一轮返工项 3：NULL 与空串显式区分（'N' / 'S' 前缀），不能都走 strlen('')===0——否则「NULL 变成了 ''」或反过来会被
     * 指纹判定成内容没变，该拦的 409 拦不住。
     *
     * @param array{id: int, value: string, is_null: bool} $row
     */
    private static function fingerprintPart(array $row): string
    {
        $idPart = (string) $row['id'];

        return strlen($idPart) . ':' . $idPart . ($row['is_null'] ? 'N' : 'S' . strlen($row['value']) . ':' . $row['value']);
    }

    /**
     * `LIKE` 通配符转义（`\`/`%`/`_`），配合 MySQL 默认转义字符 `\`——
     * 与 `MangaService::escapeLike()`/`ArtService::escapeLike()` 同一
     * 做法，各自私有不复用同一个静态方法，理由同它们彼此之间的关系
     * （小到不值得为它单独抽一个共享 trait/工具类）。
     */
    private static function escapeLike(string $value): string
    {
        return strtr($value, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
    }

    private static function parseMatchMode(string $matchMode): int
    {
        return $matchMode === 'exact' ? self::MATCH_EXACT : self::MATCH_CONTAINS;
    }

    /**
     * 队列消费前的三态裁决，写法与 `BackupTaskService::claim()` 完全
     * 一致（详见该方法文档）：`queued` -> `running` 的条件更新未生效时，
     * 区分"已经结束/不存在"与"上一次执行异常终止"。
     */
    public function claim(int $id): ClaimOutcome
    {
        $now = date('Y-m-d H:i:s');

        $affected = Db::name(self::TASK_TABLE)
            ->where('id', $id)
            ->where('status', self::STATUS_QUEUED)
            ->update(['status' => self::STATUS_RUNNING, 'started_at' => $now, 'updated_at' => $now]);
        if ($affected > 0) {
            return ClaimOutcome::ClaimedFresh;
        }

        $row = Db::name(self::TASK_TABLE)->where('id', $id)->find();
        if ($row === null || (int) $row['status'] !== self::STATUS_RUNNING) {
            return ClaimOutcome::AlreadyFinished;
        }

        return ClaimOutcome::RecoveredFromCrash;
    }

    /**
     * 真正执行替换，`DataReplaceJob` 在 `claim()` 返回 `ClaimedFresh` 时
     * 调用。独立审核第一轮返工项 1 重设计：**不再是一个大事务**。
     *
     * 阶段一：{@see scanPage()}（普通 SELECT，不加锁）按页现查命中的
     * id + 当时的字段值，与提交时指纹校验用的是同一条查询逻辑，口径一致。
     * 命中行数超限在这里直接抛异常中止——此时还没有任何写入，失败即
     * "什么都没执行"。
     *
     * 阶段二：把命中的行按 {@see CHUNK_SIZE} 分块，每块 {@see executeChunk()}
     * 各自一个事务：`WHERE id IN (<本块 id>)` 是纯主键查找，`FOR UPDATE`
     * 只锁这一块要动的行，不做任何谓词扫描，不会像"直接对匹配谓词加
     * FOR UPDATE"那样在无索引字段上全表扫描并锁住扫描到的每一行（哪怕
     * 它们根本不匹配替换条件、只是恰好被扫描器经过）。每块提交后立即
     * 把累计的 `replaced`/`skipped` 写回任务行——某一块处理到一半
     * worker 被杀，之前已提交的块保留其真实结果（不会回滚），任务会被
     * 下一次投递判定为 `RecoveredFromCrash` 并标记失败（见
     * `DataReplaceJob` 文档），但已经落地的部分不受影响、原值快照与
     * 实际改动的数据永远在同一个块事务里一起提交，不会出现"快照说改了、
     * 数据没改"或反之。
     *
     * @param (callable(int): void)|null $afterChunkHook 仅供测试使用：某一块
     *        提交并持久化累计进度之后、下一块开始之前调用一次，参数是刚完成
     *        的块在本次 `execute()` 里的序号（从 0 开始）。生产路径永远传
     *        `null`（性能与行为都不受影响，见下方调用处的 `if` 判断——
     *        `null` 时连闭包调用都不会发生）。用途：在两个分块之间注入一次
     *        外部改动，确定性地复现"阶段一读到的值到阶段二复核时已经不同"
     *        这个场景——不依赖任何墙钟时间或外部进程，因为调用发生在
     *        `execute()` 自己的分块循环里、上一块的事务已提交、下一块的
     *        事务还未开始，调用方在这里做的任意写入天然落在两个事务之外，
     *        下一块 `executeChunk()` 的 `FOR UPDATE` 复核必然能读到它。
     *
     * @param (callable(): void)|null $afterLockHook 仅供测试使用：分块持锁后、写入前调用，生产路径传 null。
     * @param (callable(int): void)|null $afterScanHook 仅供测试使用：某一页不加锁读出之后、加锁复核之前调用，参数是页序号。
     *        阶段一/阶段二按页交替后，「读到旧值 → 复核时值已变 → 跳过」的窗口就在这里，用它确定性地复现，生产路径传 null。
     *
     * @return array{matched: int, replaced: int, skipped: int}
     */
    public function execute(int $id, mixed $afterChunkHook = null, mixed $afterLockHook = null, mixed $afterScanHook = null): array
    {
        $task    = $this->findRaw($id);
        $table   = (string) $task['table_name'];
        $field   = (string) $task['field_name'];
        $mode    = (int) $task['match_mode'];
        $search  = (string) $task['search_value'];
        $replace = (string) $task['replace_value'];
        /** @var array{id_min?: int, id_max?: int, type_id?: int, where?: string} $filters */
        $filters = is_string($task['filters'] ?? null) ? (array) json_decode($task['filters'], true) : [];

        $total      = 0;
        $replaced   = 0;
        $skipped    = 0;
        $afterId    = 0;
        $chunkIndex = 0;
        do {
            // 阶段一：不加锁读出下一页命中行（与预览/提交同一条查询）；阶段二：这一页按主键加锁复核并替换。
            $chunk = $this->scanPage($table, $field, $mode, $search, $filters, $afterId);
            if ($chunk === []) {
                break;
            }
            $total += count($chunk);
            $afterId = $chunk[count($chunk) - 1]['id'];
            if (is_callable($afterScanHook)) {
                $afterScanHook($chunkIndex);
            }

            [$chunkReplaced, $chunkSkipped] = $this->executeChunk($id, $table, $field, $mode, $search, $replace, $chunk, $afterLockHook);
            $replaced += $chunkReplaced;
            $skipped  += $chunkSkipped;

            // 每块提交后立即持久化累计进度（独立于块自身的事务，块已经
            // 提交才会走到这一行）——中途失败时结果集反映"已经真正落地"
            // 的部分，不是只有全部完成才写。
            Db::name(self::TASK_TABLE)->where('id', $id)->update([
                'matched_count'  => $total,
                'replaced_count' => $replaced,
                'skipped_count'  => $skipped,
                'updated_at'     => date('Y-m-d H:i:s'),
            ]);

            if (is_callable($afterChunkHook)) {
                $afterChunkHook($chunkIndex);
            }
            ++$chunkIndex;
        } while (count($chunk) === self::CHUNK_SIZE);

        return ['matched' => $total, 'replaced' => $replaced, 'skipped' => $skipped];

    }

    /**
     * 阶段二的一个分块：主键查找加锁 + 复核 + 快照 + 替换，整体一个事务。
     *
     * @param list<array{id: int, value: string, is_null: bool}> $chunk 阶段一读到的这一块行
     * @param (callable(): void)|null $afterLockHook
     *
     * @return array{0: int, 1: int} [本块 replaced 数, 本块 skipped 数]
     */
    private function executeChunk(int $taskId, string $table, string $field, int $mode, string $search, string $replace, array $chunk, mixed $afterLockHook = null): array
    {
        return Db::transaction(function () use ($taskId, $table, $field, $mode, $search, $replace, $chunk, $afterLockHook): array {
            $ids = array_map(static fn (array $row): int => $row['id'], $chunk);

            // 纯主键查找：`WHERE id IN (...) FOR UPDATE`，只锁这一块的行，
            // 不做任何谓词扫描——这是独立审核第一轮返工项 1 的核心。
            /** @var list<array<string, mixed>> $currentRows */
            $currentRows = Db::name($table)->field(['id', $field])->whereIn('id', $ids)->order('id', 'asc')->lock(true)->select()->toArray();

            if (is_callable($afterLockHook)) {
                $afterLockHook();
            }

            $currentById = [];
            foreach ($currentRows as $row) {
                $raw                           = $row[$field];
                $currentById[(int) $row['id']] = ['value' => $raw === null ? '' : (string) $raw, 'is_null' => $raw === null];
            }

            $now      = date('Y-m-d H:i:s');
            $snapshot = [];
            $replaced = 0;
            $skipped  = 0;

            foreach ($chunk as $original) {
                $rowId        = $original['id'];
                $phase1Value  = $original['value'];
                $phase1IsNull = $original['is_null'];
                $current      = $currentById[$rowId] ?? null;

                // 行在阶段一到阶段二之间被删除，或内容已经不再等于阶段一
                // 读到的值：跳过，不用陈旧值覆盖，原值 + 当前值都记进快照
                // 供人工判断。
                if ($current === null || $current['is_null'] !== $phase1IsNull || $current['value'] !== $phase1Value) {
                    $snapshot[] = [
                        'task_id'       => $taskId,
                        'row_id'        => $rowId,
                        'status'        => self::ROW_SKIPPED,
                        'old_value'     => $phase1Value,
                        'current_value' => $current === null ? null : $current['value'],
                        'created_at'    => $now,
                    ];
                    ++$skipped;

                    continue;
                }

                $currentValue = $current['value'];
                $newValue     = $mode === self::MATCH_EXACT ? $replace : str_replace($search, $replace, $currentValue);

                if ($newValue === $currentValue) {
                    // 内容确认未变但替换后与原值恰好相同（如 search===replace
                    // 的边界输入）：不算跳过（不是内容漂移），也不算替换
                    // （没有产生任何实际变化），与旧实现同一口径——不写入
                    // UPDATE，也不计入 replaced。
                    continue;
                }

                Db::name($table)->where('id', $rowId)->update([$field => $newValue]);
                $snapshot[] = [
                    'task_id'       => $taskId,
                    'row_id'        => $rowId,
                    'status'        => self::ROW_REPLACED,
                    'old_value'     => $currentValue,
                    'current_value' => null,
                    'created_at'    => $now,
                ];
                ++$replaced;
            }

            if ($snapshot !== []) {
                Db::name(self::ROW_TABLE)->insertAll($snapshot);
            }

            return [$replaced, $skipped];
        });
    }

    /**
     * @param array{matched: int, replaced: int, skipped: int} $result
     */
    public function markDone(int $id, array $result): void
    {
        // matched_count/replaced_count/skipped_count 在 execute() 分块过程
        // 中已经逐步写入过（独立审核第一轮返工项 1：中途失败时结果集要
        // 准确），这里是全部块都成功后的最终一次覆盖，数值与最后一块写的
        // 应当一致——重复写不是浪费，是让"done"这个状态本身也带着一份
        // 自洽的最终快照，不依赖读者去拼凑分块过程中的中间状态。
        $now = date('Y-m-d H:i:s');
        Db::name(self::TASK_TABLE)
            ->where('id', $id)
            ->where('status', self::STATUS_RUNNING)
            ->update([
                'status'         => self::STATUS_DONE,
                'matched_count'  => $result['matched'],
                'replaced_count' => $result['replaced'],
                'skipped_count'  => $result['skipped'],
                'finished_at'    => $now,
                'updated_at'     => $now,
            ]);
    }

    public function markFailed(int $id, string $message): void
    {
        $now = date('Y-m-d H:i:s');
        Db::name(self::TASK_TABLE)
            ->where('id', $id)
            ->whereIn('status', [self::STATUS_QUEUED, self::STATUS_RUNNING])
            ->update([
                'error_message' => $message,
                'status'        => self::STATUS_FAILED,
                'finished_at'   => $now,
                'updated_at'    => $now,
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(int $id): array
    {
        $task = $this->findRaw($id);

        /** @var list<array<string, mixed>> $rowsRaw */
        $rowsRaw   = Db::name(self::ROW_TABLE)->where('task_id', $id)->order('id', 'asc')->limit(self::SAMPLE_SIZE)->select()->toArray();
        $rowsTotal = (int) Db::name(self::ROW_TABLE)->where('task_id', $id)->count();

        return [
            'id'     => (int) $task['id'],
            'kind'   => (int) $task['kind'] === self::KIND_BATCH_PLAYER ? 'batch_player' : 'data_replace',
            'status' => match ((int) $task['status']) {
                self::STATUS_QUEUED  => 'queued',
                self::STATUS_RUNNING => 'running',
                self::STATUS_DONE    => 'done',
                self::STATUS_FAILED  => 'failed',
                default              => 'unknown',
            },
            'table'      => $task['table_name'],
            'field'      => $task['field_name'],
            'match_mode' => (int) $task['match_mode'] === self::MATCH_EXACT ? 'exact' : 'contains',
            'search'     => $task['search_value'],
            'replace'    => $task['replace_value'],
            'filters'    => is_string($task['filters'] ?? null) ? (object) json_decode($task['filters'], true) : null,
            // 独立审核第一轮返工项 1：`matched_count` 即"total"（阶段一
            // 现查命中的行数）；`replaced_count`/`skipped_count` 之和
            // 可能小于 `matched_count`——差值是"匹配但复核后新旧值恰好
            // 相同、未产生实际变化"的行（如 search===replace 的边界
            // 输入），既不算替换也不算跳过，见 executeChunk() 文档。
            'matched_count'  => (int) $task['matched_count'],
            'replaced_count' => $task['replaced_count'] !== null ? (int) $task['replaced_count'] : null,
            'skipped_count'  => $task['skipped_count']  !== null ? (int) $task['skipped_count'] : null,
            'error_message'  => $task['error_message'],
            'created_by'     => $task['created_by'] !== null ? (int) $task['created_by'] : null,
            'created_at'     => $task['created_at'],
            'started_at'     => $task['started_at'],
            'finished_at'    => $task['finished_at'],
            'rows'           => array_map(
                static fn (array $row): array => [
                    'row_id'        => (int) $row['row_id'],
                    'status'        => (int) $row['status'] === self::ROW_SKIPPED ? 'skipped' : 'replaced',
                    'old_value'     => $row['old_value'],
                    'current_value' => $row['current_value'],
                ],
                $rowsRaw
            ),
            'rows_total'     => $rowsTotal,
            'rows_truncated' => $rowsTotal > self::SAMPLE_SIZE,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function findRaw(int $id): array
    {
        $row = Db::name(self::TASK_TABLE)->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $row;
    }
}
