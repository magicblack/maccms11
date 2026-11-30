<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\util\CacheKey;
use app\common\util\FormatCharGuard;
use app\common\validate\ConcernsStrictIntegers;
use think\facade\Db;

/**
 * 影片自动审核规则字典 CRUD（阶段 2B「影片核心」计划做法第 1 条）：
 * `vod_audit_rule`，`type` 限定 `title_keyword`/`pic_empty`/`pic_invalid`。
 * 启用规则的读取（供 `VodService::save()` 按 `sort ASC, id ASC` 逐条匹配）
 * 走缓存，域 `vod_audit_rule`。
 */
final class VodAuditRuleService
{
    use ConcernsStrictIntegers;

    private const TYPES = ['title_keyword', 'pic_empty', 'pic_invalid'];

    private const ALLOWED_KEYS = ['name', 'type', 'pattern', 'action', 'remark', 'status', 'sort'];

    private const CACHE_TTL = 300;

    public function __construct(private readonly CacheKey $cacheKey)
    {
    }

    /**
     * 筛选与排序照 v10 `VodAuditRule::index()`：`status` 0/1、`type` 三选一、`wd` 对
     * name/pattern/remark 模糊（`%`/`_`/`\` 按字面量），`sort asc, id desc`。
     *
     * @param array{status?: int, type?: string, wd?: string} $filter 已由 Controller 校验
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(int $page, int $perPage, array $filter = []): array
    {
        $query = Db::name('vod_audit_rule');
        if (isset($filter['status'])) {
            $query->where('status', $filter['status']);
        }
        if (isset($filter['type'])) {
            $query->where('type', $filter['type']);
        }
        if (isset($filter['wd']) && $filter['wd'] !== '') {
            $like = '%' . strtr($filter['wd'], ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']) . '%';
            $query->whereRaw('(name LIKE ? OR pattern LIKE ? OR remark LIKE ?)', [$like, $like, $like]);
        }

        $total = (clone $query)->count();
        $rows  = $query->order('sort', 'asc')->order('id', 'desc')->page($page, $perPage)->select()->toArray();

        return ['items' => array_map($this->format(...), $rows), 'total' => $total];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function create(array $data): array
    {
        $attributes               = $this->buildAttributes($data, null);
        $attributes['created_at'] = date('Y-m-d H:i:s');
        $attributes['updated_at'] = date('Y-m-d H:i:s');

        $id = Db::name('vod_audit_rule')->insertGetId($attributes);
        $this->cacheKey->bumpDomain('vod_audit_rule');

        return $this->findOrFail((int) $id);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function update(int $id, array $data): array
    {
        $existing = Db::name('vod_audit_rule')->where('id', $id)->find();
        if ($existing === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        $attributes               = $this->buildAttributes($data, $existing);
        $attributes['updated_at'] = date('Y-m-d H:i:s');

        Db::name('vod_audit_rule')->where('id', $id)->update($attributes);
        $this->cacheKey->bumpDomain('vod_audit_rule');

        return $this->findOrFail($id);
    }

    public function delete(int $id): void
    {
        $this->findOrFail($id);

        Db::name('vod_audit_rule')->where('id', $id)->delete();
        $this->cacheKey->bumpDomain('vod_audit_rule');
    }

    /**
     * 供 `VodService::save()` 用：启用规则，按 `sort ASC, id ASC` 排好序，读走
     * 缓存（写路径已 `bumpDomain('vod_audit_rule')`，天然不读到旧内容）。
     *
     * 阶段 17 任务包 17F「审核规则命中可观测性」新增 `id`/`name` 两个字段：
     * `VodAuditService::applyAudit()` 命中规则时只知道数组下标，不知道
     * 具体是哪一条规则，需要 `id` 才能落 `vod_audit_rule_hit`；`name` 供
     * `VodService::save()` 直接取用作命中记录的规则名快照，不必为此再单独
     * 查一次库。
     *
     * 独立审核 P1-1（部署时序回归）：部署时如果 Valkey 里还留着 17F 之前
     * 写入的旧形状缓存（缺 `id`/`name`，TTL 300 秒内未过期），`isFreshShape()`
     * 会判定它是陈旧形状、当作缓存未命中处理、强制回源查库——不依赖任何
     * 部署步骤去显式 `bumpDomain('vod_audit_rule')`。没有这层防御时，命中
     * 规则的请求会在 `VodAuditService::applyAudit()` 里访问不存在的
     * `$rule['id']` 抛异常，且抛出时机在 `Db::transaction()` 内部、影片行
     * 插入之前，导致整个事务回滚——不是"自愈、不影响主流程"，是部署后
     * 最多 300 秒内命中规则的内容提交全部失败的真实回归。
     *
     * @return array<int, array{id: int, name: string, type: string, pattern: string, action: int, remark: string}>
     */
    public function enabledRules(): array
    {
        $key = $this->cacheKey->make('vod_audit_rule', '_', 'enabled');

        /** @var array<int, array{id: int, name: string, type: string, pattern: string, action: int, remark: string}>|null $cached */
        $cached = $this->cacheKey->get($key);
        if ($cached !== null && self::isFreshShape($cached)) {
            return $cached;
        }

        $rows = Db::name('vod_audit_rule')
            ->where('status', 1)
            ->order('sort', 'asc')->order('id', 'asc')
            ->field('id, name, type, pattern, action, remark')
            ->select()->toArray();

        $rules = [];
        foreach ($rows as $row) {
            $rules[] = [
                'id'      => (int) $row['id'],
                'name'    => (string) $row['name'],
                'type'    => (string) $row['type'],
                'pattern' => (string) $row['pattern'],
                'action'  => (int) $row['action'],
                'remark'  => (string) $row['remark'],
            ];
        }

        $this->cacheKey->put($key, $rules, self::CACHE_TTL);

        return $rules;
    }

    /**
     * 独立审核 P1-1：判断 `enabledRules()` 从缓存读到的内容是不是当前形状
     * （每一行都带 `id`/`name`）。空数组（没有任何启用规则）视为新鲜——
     * `foreach` 在空数组上天然不进入循环体，直接返回 `true`。
     *
     * @param array<int, mixed> $cached
     */
    private static function isFreshShape(array $cached): bool
    {
        foreach ($cached as $rule) {
            if (!is_array($rule) || !array_key_exists('id', $rule) || !array_key_exists('name', $rule)) {
                return false;
            }
        }

        return true;
    }

    /**
     * `$existing` 为 `null`（新建）时未提交的键落到硬编码默认值；非 `null`
     * （编辑）时未提交的键沿用库里原值——控制器文档注释承诺的"只需提交要
     * 修改的字段，未提交的字段保持库里原值不变"就靠这里落实，不能無論创建
     * 编辑都套同一套默认值（那样每次 PUT 局部字段都会把其余字段静默重置）。
     * 键存在但显式传 `null` 一律 422（与 `VodService` 同口径的"存在性 ≠ 值"）。
     *
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     *
     * @return array<string, mixed>
     */
    private function buildAttributes(array $data, ?array $existing): array
    {
        foreach (array_keys($data) as $key) {
            if (!in_array($key, self::ALLOWED_KEYS, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            if ($data[$key] === null) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $name = $this->assertText((string) $this->fieldOrDefault($data, $existing, 'name', ''), 100);
        // ：v10 `validate/VodAuditRule` `rule_name` 必填。
        if ($name === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $type = (string) $this->fieldOrDefault($data, $existing, 'type', 'title_keyword');
        if (!in_array($type, self::TYPES, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        // `pattern` 是关键词列表（每行或 `|` 分隔），本来就允许换行——不能套
        // 面向单行展示文本的 FormatCharGuard（会把换行本身当违规字符拦掉），
        // 只做长度与类型校验。
        $pattern = $this->fieldOrDefault($data, $existing, 'pattern', '');
        if (!is_string($pattern) || mb_strlen($pattern) > 500) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        // ：v10 `model/VodAuditRule::saveData()`，标题关键词规则的 pattern 去空白后不能为空（合并旧值后判）。
        if ($type === 'title_keyword' && trim($pattern) === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $action = $this->assertEnumInt($this->fieldOrDefault($data, $existing, 'action', 2), [0, 1, 2]);
        $remark = $this->assertText((string) $this->fieldOrDefault($data, $existing, 'remark', ''), 255);
        $status = $this->assertEnumInt($this->fieldOrDefault($data, $existing, 'status', 1), [0, 1]);
        $sort   = $this->assertSort($this->fieldOrDefault($data, $existing, 'sort', 0));

        return [
            'name'    => $name,
            'type'    => $type,
            'pattern' => $pattern,
            'action'  => $action,
            'remark'  => $remark,
            'status'  => $status,
            'sort'    => $sort,
        ];
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<string, mixed>|null $existing
     */
    private function fieldOrDefault(array $data, ?array $existing, string $key, mixed $default): mixed
    {
        if (array_key_exists($key, $data)) {
            return $data[$key];
        }

        return $existing[$key] ?? $default;
    }

    private function assertText(string $value, int $maxLength): string
    {
        $value = trim($value);
        if (mb_strlen($value) > $maxLength) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (FormatCharGuard::hasDisallowedChar($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }

    /**
     * 独立审核第一轮 P3-2：`action`/`status` 都是非负整数枚举，改用
     * `ConcernsStrictIntegers::strictUint()` 的严格口径——拒绝带前导零的
     * `"02"`（此前的 `ctype_digit(ltrim($value, '-'))` 判定会把它当成合法的
     * `2` 放行），与 `VodService`/`TagService` 等其它字段的严格整数校验口径
     * 保持一致。
     *
     * @param array<int, int> $allowed
     */
    private function assertEnumInt(mixed $value, array $allowed): int
    {
        if (!$this->strictUint($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $int = (int) $value;

        if (!in_array($int, $allowed, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $int;
    }

    /**
     * `sort` 是有符号 INT（唯一允许负数的排序字段，迁移已如此声明），只做
     * 严格整数与范围校验，不借用只接受非负数的 `ConcernsStrictIntegers`。
     */
    private function assertSort(mixed $value): int
    {
        if (is_int($value)) {
            $int = $value;
        } elseif (is_string($value) && preg_match('/^-?(0|[1-9]\d*)$/', $value) === 1) {
            $int = (int) $value;
        } else {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if ($int < -2147483648 || $int > 2147483647) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $int;
    }

    /**
     * @return array<string, mixed>
     */
    private function findOrFail(int $id): array
    {
        $row = Db::name('vod_audit_rule')->where('id', $id)->find();

        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $this->format($row);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function format(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'name'       => (string) $row['name'],
            'type'       => (string) $row['type'],
            'pattern'    => (string) $row['pattern'],
            'action'     => (int) $row['action'],
            'remark'     => (string) $row['remark'],
            'status'     => (int) $row['status'],
            'sort'       => (int) $row['sort'],
            'updated_at' => $row['updated_at'] !== null ? (string) $row['updated_at'] : null,
        ];
    }
}
