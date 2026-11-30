<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\util\CacheKey;
use app\common\util\DeadlockRetry;
use app\common\util\FormatCharGuard;
use app\common\validate\ConcernsStrictIntegers;
use DateTimeImmutable;
use Exception;
use think\facade\Db;

/**
 * 后台会员组管理（阶段 7「用户与账号」计划任务包 7A，`/admin/user-groups`，
 * 权限点 `user_group.read`/`user_group.manage`）。
 *
 * 骨架照抄 `LiveCategoryService`（简单 CRUD，无 i18n、无树形结构）。开放
 * 的字段：`name`/`status`/`type_rules`/`popedom`/`points_exempt`
 * （`points_exempt` 为阶段 19N 返工新增，见下方该字段说明）、以及
 * `points_day/week/month/year`/`points_free`/`activity_points`/
 * `activity_start_at`/`activity_end_at`（阶段 19「运维支撑与合规收尾」
 * 计划任务包 19S 补开，见下方「积分定价与促销」一节）——本类文档此前
 * 写着这后七个字段"归阶段 11 实现时一并定案与补开"，阶段 11 已经定案并
 * 落地在 `app\common\service\trade\GroupUpgradeService::resolvePrice()`
 * （购买/续费时如何生效的计费逻辑），只是没人回来把这里的写入口打开；
 * 19S 补的只是这一层写入口，`GroupUpgradeService` 一行未改。
 *
 * `points_exempt`（阶段 19「运维支撑与合规收尾」计划任务包 19N「积分购买
 * 单条内容」返工新增）：该组会员是否豁免全部积分内容购买——v10
 * `check_user_popedom()` 把这一行为焊死在 `group_id>=3` 上，v11 会员组是
 * 数据驱动的任意组，改成组自己的布尔属性，见迁移
 * `20260924002201_add_points_exempt_to_user_group_table.php`、
 * `UserAccessService::isPointsExempt()` 类文档。新建组未显式指定时默认
 * `false`（不豁免——与「新组默认最严格，站长按需放开」的既有口径一致，
 * 不能让新建的组悄悄免单）。**不要与 `points_free` 混淆**——`points_free`
 * 是该组升级/续费本身是否免费（`GroupUpgradeService::resolvePrice()`
 * 命中即 0 积分），`points_exempt` 是该组是否豁免*内容*购买，两个历史上
 * 独立的字段，语义完全不同。
 *
 * **积分定价与促销**（19S 补开）：`points_day/week/month/year`（各时长
 * 升级/续费所需积分，非负整数）、`points_free`（0/1，为免费组）、
 * `activity_points`/`activity_start_at`/`activity_end_at`（各为对象，
 * 键限定 `day`/`week`/`month`/`year` 的子集）三组促销字段——形状与
 * `GroupUpgradeService::resolvePrice()`/`decodeJsonMap()` 期望的存储
 * 格式一致（JSON 对象）。**整字段替换语义**：与既有 `type_rules`/
 * `popedom` 完全一致，请求体出现该键时整个 JSON 对象被替换成本次提交的
 * 内容，不与库里旧值合并；未出现该键时保持原值，新建组未提供时落 schema
 * 默认值（`points_day/week/month/year`/`points_free` 均 `0`，三个 JSON
 * 字段为空对象）。
 *
 * `type_rules`/`popedom` 的形状与语义见 `UserAccessService` 类文档；两者均
 * 支持通配键 `*`（表示"全部分类"，`database/migrations/
 * 20260913000002_seed_default_user_groups.php` 播种的出厂默认三组即用它
 * 表达"安装即全部开放"）。
 */
final class UserGroupService
{
    use ConcernsStrictIntegers;

    private const ALLOWED_TOP_LEVEL_KEYS = [
        'name', 'status', 'type_rules', 'popedom', 'points_exempt',
        'points_day', 'points_week', 'points_month', 'points_year', 'points_free',
        'activity_points', 'activity_start_at', 'activity_end_at',
    ];

    private const NAME_MAX_LENGTH = 30;

    /** `type_rules` 元素范围，对应 `type.id`（smallint unsigned）合法区间。 */
    private const MAX_TYPE_ID = 65535;

    /** `popedom` 内层允许的列序（`UserAccessService::ACTION_COLUMNS` 的取值集合）。 */
    private const POPEDOM_COLUMNS = ['1', '2', '3', '4', '5'];

    /** `activity_points`/`activity_start_at`/`activity_end_at` 允许的键集合，对应 `GroupUpgradeService::DURATIONS` 的档位。 */
    private const DURATION_KEYS = ['day', 'week', 'month', 'year'];

    /** 与 `points_day/week/month/year`（`integer unsigned`）列宽一致。 */
    private const MAX_POINTS_PRICE = 4294967295;

    /**
     * `type_rules`/`popedom` 里表示"全部分类"的通配键（阶段 7A 协调者裁定，
     * 语义见 `UserAccessService` 类文档），与该类的同名常量保持一致取值。
     */
    private const WILDCARD = '*';

    /**
     * 游客（1）与登录会员默认组（2）——`UserAccessService`/`user.status`
     * 三态判定等多处硬编码依赖这两个 ID 恒存在，删除会让游客/未加入任何组的
     * 会员在权限判定里直接查无所得（等价于"该组不存在"，全部动作拒绝），
     * 属破坏性变更，保护起来（v11 取舍 1）。
     *
     * 独立审核 P1：`status=0`（停用）与物理删除是同一破坏——
     * `UserAccessService::effectiveGroups()` 只认 `status===1` 的组定义，
     * 停用即等价于"该组不存在"，`persist()` 与 `delete()` 一样对这两个 id
     * 挡住、复用同一个 `user_group_protected` 错误码。
     *
     * @var array<int, int>
     */
    private const PROTECTED_IDS = [1, 2];

    public function __construct(private readonly CacheKey $cacheKey)
    {
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(int $page, int $perPage): array
    {
        $query = Db::name('user_group');
        $total = (clone $query)->count();

        $rows = $query->order('id', 'asc')->page($page, $perPage)->select()->toArray();

        return ['items' => array_map($this->format(...), $rows), 'total' => $total];
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(int $id): array
    {
        return $this->format($this->findOrFail($id));
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function create(array $data): array
    {
        return $this->save(null, $data);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function update(int $id, array $data): array
    {
        return $this->save($id, $data);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function save(?int $id, array $data): array
    {
        $this->assertNoUnknownKeys($data);

        $groupId = DeadlockRetry::run(function () use ($id, $data): int {
            return Db::transaction(function () use ($id, $data): int {
                return $this->persist($id, $data);
            });
        });

        $this->cacheKey->bumpDomain('user_group');

        return $this->detail($groupId);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function persist(?int $id, array $data): int
    {
        $isNew = $id === null;
        $now   = date('Y-m-d H:i:s');

        $existing = null;
        if (!$isNew) {
            $existing = Db::name('user_group')->where('id', $id)->lock(true)->find();
            if ($existing === null) {
                throw new ApiException(ErrorCode::NotFound);
            }
        }

        $attributes = [];

        if (array_key_exists('name', $data)) {
            $attributes['name'] = $this->assertGuardedName($data['name']);
        } elseif ($isNew) {
            $this->failValidation('name', 'user_group.name_required');
        }

        if (array_key_exists('status', $data)) {
            if (!$this->strictUint($data['status']) || (int) $data['status'] > 1) {
                $this->failValidation('status', 'user_group.status_invalid');
            }
            $statusValue = (int) $data['status'];

            // 独立审核 P1：id∈{1,2}（游客/默认会员）停用等同于删除——
            // `UserAccessService::effectiveGroups()` 只认 `status === 1` 的
            // 组定义，停用后这两个恒存在的兜底组会跟"被删除"表现完全一样
            // （游客/无映射会员的一切内容访问全部零权限恒拒），必须跟
            // `delete()` 同一保护、同一错误码，不能只挡物理删除。
            if ($statusValue === 0 && !$isNew && in_array($id, self::PROTECTED_IDS, true)) {
                throw new ApiException(ErrorCode::UserGroupProtected);
            }

            $attributes['status'] = $statusValue;
        } elseif ($isNew) {
            $attributes['status'] = 1;
        }

        if (array_key_exists('type_rules', $data)) {
            $attributes['type_rules'] = json_encode($this->assertValidTypeRules($data['type_rules']), JSON_UNESCAPED_UNICODE);
        } elseif ($isNew) {
            $attributes['type_rules'] = json_encode([], JSON_UNESCAPED_UNICODE);
        }

        if (array_key_exists('popedom', $data)) {
            $attributes['popedom'] = json_encode($this->assertValidPopedom($data['popedom']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_FORCE_OBJECT);
        } elseif ($isNew) {
            $attributes['popedom'] = json_encode(new \stdClass(), JSON_UNESCAPED_UNICODE);
        }

        if (array_key_exists('points_exempt', $data)) {
            if (!is_bool($data['points_exempt'])) {
                $this->failValidation('points_exempt', 'user_group.points_exempt_invalid');
            }
            $attributes['points_exempt'] = $data['points_exempt'];
        } elseif ($isNew) {
            // 新建组默认不豁免——见类文档「points_exempt」一节，新组默认
            // 最严格，站长按需显式放开，不能悄悄免单。
            $attributes['points_exempt'] = false;
        }

        foreach (['points_day', 'points_week', 'points_month', 'points_year'] as $priceKey) {
            if (array_key_exists($priceKey, $data)) {
                $attributes[$priceKey] = $this->assertPointsPrice($data[$priceKey], $priceKey);
            } elseif ($isNew) {
                $attributes[$priceKey] = 0;
            }
        }

        if (array_key_exists('points_free', $data)) {
            if (!$this->strictUint($data['points_free']) || (int) $data['points_free'] > 1) {
                $this->failValidation('points_free', 'user_group.points_free_invalid');
            }
            $attributes['points_free'] = (int) $data['points_free'];
        } elseif ($isNew) {
            $attributes['points_free'] = 0;
        }

        if (array_key_exists('activity_points', $data)) {
            $attributes['activity_points'] = json_encode($this->assertActivityPoints($data['activity_points']), JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT);
        } elseif ($isNew) {
            $attributes['activity_points'] = json_encode(new \stdClass(), JSON_UNESCAPED_UNICODE);
        }

        if (array_key_exists('activity_start_at', $data)) {
            $attributes['activity_start_at'] = json_encode($this->assertActivityDates($data['activity_start_at'], 'activity_start_at'), JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT);
        } elseif ($isNew) {
            $attributes['activity_start_at'] = json_encode(new \stdClass(), JSON_UNESCAPED_UNICODE);
        }

        if (array_key_exists('activity_end_at', $data)) {
            $attributes['activity_end_at'] = json_encode($this->assertActivityDates($data['activity_end_at'], 'activity_end_at'), JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT);
        } elseif ($isNew) {
            $attributes['activity_end_at'] = json_encode(new \stdClass(), JSON_UNESCAPED_UNICODE);
        }

        if ($isNew) {
            $attributes['created_at'] = $now;
            $attributes['updated_at'] = $now;

            return (int) Db::name('user_group')->insertGetId($attributes);
        }

        $attributes['updated_at'] = $now;
        Db::name('user_group')->where('id', $id)->update($attributes);

        return (int) $id;
    }

    /**
     * 删除保护：`id` ∈ {1,2}（`user_group_protected`）或仍被
     * `user_group_map` 引用（`user_group_in_use`）一律拒绝，不存在 404。
     */
    public function delete(int $id): void
    {
        DeadlockRetry::run(function () use ($id): void {
            Db::transaction(function () use ($id): void {
                $row = Db::name('user_group')->where('id', $id)->lock(true)->find();
                if ($row === null) {
                    throw new ApiException(ErrorCode::NotFound);
                }

                if (in_array($id, self::PROTECTED_IDS, true)) {
                    throw new ApiException(ErrorCode::UserGroupProtected);
                }

                $inUse = Db::name('user_group_map')->where('group_id', $id)->count();
                if ($inUse > 0) {
                    throw new ApiException(ErrorCode::UserGroupInUse);
                }

                Db::name('user_group')->where('id', $id)->delete();
            });
        });

        $this->cacheKey->bumpDomain('user_group');
    }


    /**
     * 校验失败：带字段路径 + 可读文案。信封可选键 `field` 见
     * `ApiException`/`ApiResponse::error()`；文案走九语 `user_group.*`。
     *
     * @param array<string, string|int> $replace
     */
    private function failValidation(string $field, string $langKey, array $replace = []): never
    {
        throw new ApiException(
            ErrorCode::ValidationFailed,
            (string) lang($langKey, $replace),
            [],
            $field,
        );
    }

    private function assertGuardedName(mixed $value): string
    {
        if (!is_string($value)) {
            $this->failValidation('name', 'user_group.name_invalid');
        }

        $value = trim($value);
        if ($value === '' || mb_strlen($value) > self::NAME_MAX_LENGTH || FormatCharGuard::hasDisallowedChar($value)) {
            $this->failValidation('name', 'user_group.name_invalid');
        }

        return $value;
    }

    /**
     * @return array<int, int|string>
     */
    private function assertValidTypeRules(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            $this->failValidation('type_rules', 'user_group.type_rules_invalid');
        }

        $result = [];
        foreach ($value as $item) {
            if ($item === self::WILDCARD) {
                $result[self::WILDCARD] = true;

                continue;
            }
            if (!$this->strictUint($item) || (int) $item < 1 || (int) $item > self::MAX_TYPE_ID) {
                $this->failValidation('type_rules', 'user_group.type_rules_invalid');
            }
            $result[(int) $item] = true;
        }

        return array_keys($result);
    }

    /**
     * @return array<int|string, array<int, bool>>
     */
    private function assertValidPopedom(mixed $value): array
    {
        if (!is_array($value)) {
            $this->failValidation('popedom', 'user_group.popedom_invalid');
        }

        $result = [];
        foreach ($value as $typeIdKey => $columns) {
            $typeIdKey  = (string) $typeIdKey;
            $isWildcard = $typeIdKey === self::WILDCARD;
            if (!$isWildcard && (!ctype_digit($typeIdKey) || (int) $typeIdKey < 1 || (int) $typeIdKey > self::MAX_TYPE_ID)) {
                $this->failValidation('popedom', 'user_group.popedom_invalid');
            }
            if (!is_array($columns)) {
                $this->failValidation('popedom', 'user_group.popedom_invalid');
            }

            $columnsOut = [];
            foreach ($columns as $columnKey => $columnValue) {
                $columnKey = (string) $columnKey;
                if (!in_array($columnKey, self::POPEDOM_COLUMNS, true)) {
                    $this->failValidation('popedom', 'user_group.popedom_invalid');
                }
                // ：v10 迁入的列值是字符串列号（"1"～"5"），归一成 bool。
                $bool = $this->coercePopedomBool($columnValue);
                if ($bool === null) {
                    $this->failValidation('popedom', 'user_group.popedom_invalid');
                }
                $columnsOut[$columnKey] = $bool;
            }

            $result[$typeIdKey] = $columnsOut;
        }

        return $result;
    }

    /**
     * popedom 列值归一成 bool。除 true/false 外，接受 v10 迁入的原样值：v10 表单复选框的 value 就是列号
     * （`group_popedom[tid][3]` 的值是 `"3"`，见 v10 `admin/view_new/group/info.html`），`json_encode` 后库里是
     * 字符串 `"1"`～`"5"`；v10 判权用 `!empty()`，所以 `""`/`"0"`/`0` 为假。其它形态（`"yes"`、数组、越界数）返回 null。
     */
    private function coercePopedomBool(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) && $value >= 0 && $value <= 5) {
            return $value !== 0;
        }
        if (is_string($value) && preg_match('/^[0-5]?$/', $value) === 1) {
            return $value !== '' && $value !== '0';
        }

        return null;
    }

    /**
     * `points_day/week/month/year`：非负整数，上限对齐列宽（19S）。
     */
    private function assertPointsPrice(mixed $value, string $field = 'points_day'): int
    {
        if (!$this->strictUint($value) || (int) $value > self::MAX_POINTS_PRICE) {
            $this->failValidation($field, 'user_group.points_price_invalid', ['field' => $field]);
        }

        return (int) $value;
    }

    /**
     * `activity_points`：对象，键限定 `day`/`week`/`month`/`year` 的子集，
     * 值为非负整数（19S）。整字段替换语义，未出现的键在结果里也不出现
     * （不是"补 0"），与 `assertValidPopedom()` 同款处理。
     *
     * @return array<string, int>
     */
    private function assertActivityPoints(mixed $value): array
    {
        if (!is_array($value)) {
            $this->failValidation('activity_points', 'user_group.activity_points_invalid');
        }

        $result = [];
        foreach ($value as $key => $price) {
            $key = (string) $key;
            if (!in_array($key, self::DURATION_KEYS, true)) {
                $this->failValidation('activity_points', 'user_group.activity_points_invalid');
            }
            $result[$key] = $this->assertPointsPrice($price, 'activity_points');
        }

        return $result;
    }

    /**
     * `activity_start_at`/`activity_end_at`：对象，键限定 `day`/`week`/
     * `month`/`year` 的子集，值为 `null`（无边界）或可解析日期时间字符串
     * （归一化为 `Y-m-d H:i:s`，同 `AdminUserService::parseFilterDateTime()`
     * 写法）（19S）。
     *
     * @return array<string, string|null>
     */
    private function assertActivityDates(mixed $value, string $field): array
    {
        if (!is_array($value)) {
            $this->failValidation($field, 'user_group.activity_dates_invalid', ['field' => $field]);
        }

        $result = [];
        foreach ($value as $key => $dateTime) {
            $key = (string) $key;
            if (!in_array($key, self::DURATION_KEYS, true)) {
                $this->failValidation($field, 'user_group.activity_dates_invalid', ['field' => $field]);
            }

            if ($dateTime === null) {
                $result[$key] = null;

                continue;
            }

            if (!is_string($dateTime) || trim($dateTime) === '') {
                $this->failValidation($field, 'user_group.activity_dates_invalid', ['field' => $field]);
            }

            try {
                $parsed = new DateTimeImmutable($dateTime);
            } catch (Exception) {
                $this->failValidation($field, 'user_group.activity_dates_invalid', ['field' => $field]);
            }

            $result[$key] = $parsed->format('Y-m-d H:i:s');
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function assertNoUnknownKeys(array $data): void
    {
        foreach (array_keys($data) as $key) {
            $field = (string) $key;
            if ($field === '' || !in_array($field, self::ALLOWED_TOP_LEVEL_KEYS, true)) {
                $this->failValidation($field !== '' ? $field : 'body', 'user_group.unknown_field', ['field' => $field !== '' ? $field : 'body']);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function findOrFail(int $id): array
    {
        $row = Db::name('user_group')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function format(array $row): array
    {
        $typeRules = json_decode((string) $row['type_rules'], true);
        $popedom   = json_decode((string) $row['popedom'], true);

        return [
            'id'     => (int) $row['id'],
            'name'   => (string) $row['name'],
            'status' => (int) $row['status'],
            // 通配 `*` 元素原样保留，不能被 intval() 强转成 0（同
            // `UserAccessService::groupDefinitions()` 的既有处理）。
            'type_rules' => is_array($typeRules)
                ? array_values(array_map(static fn (mixed $v): int|string => $v === self::WILDCARD ? self::WILDCARD : (int) $v, $typeRules))
                : [],
            'popedom'           => is_array($popedom) ? $popedom : (object) [],
            'points_exempt'     => (bool) $row['points_exempt'],
            'points_day'        => (int) $row['points_day'],
            'points_week'       => (int) $row['points_week'],
            'points_month'      => (int) $row['points_month'],
            'points_year'       => (int) $row['points_year'],
            'points_free'       => (int) $row['points_free'],
            'activity_points'   => $this->decodeJsonObject($row['activity_points'] ?? null),
            'activity_start_at' => $this->decodeJsonObject($row['activity_start_at'] ?? null),
            'activity_end_at'   => $this->decodeJsonObject($row['activity_end_at'] ?? null),
            'created_at'        => $row['created_at'],
            'updated_at'        => $row['updated_at'],
        ];
    }

    /**
     * JSON 对象列读出：空/`{}` 在 `json_decode(..., true)` 下会变成 `[]`，响应再
     * `json_encode` 就变成 JSON 数组——契约与前端都按对象消费。空则返回
     * `(object) []`（编码为 `{}`）；非空关联数组原样返回（编码为对象）。
     *
     * @return array<string, mixed>|\stdClass
     */
    private function decodeJsonObject(mixed $raw): array|\stdClass
    {
        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded) || $decoded === []) {
            return (object) [];
        }

        return $decoded;
    }
}
