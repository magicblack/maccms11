<?php

declare(strict_types=1);

namespace app\common\service\collect;

use app\common\enum\CollectCheckError;
use app\common\enum\CollectCheckStatus;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\util\DeadlockRetry;
use app\common\util\FormatCharGuard;
use app\common\util\SecretMask;
use app\common\util\UrlSchemeGuard;
use app\common\validate\ConcernsStrictIntegers;
use think\facade\Db;

/**
 * 后台资源站采集配置 CRUD（阶段 8「采集与数据交换」计划 8B，权限点
 * `collect.read`/`collect.create`/`collect.update`/`collect.delete`）。
 *
 * 骨架照抄 `UserGroupService`（简单字典 CRUD，键存在才合并、不存在则沿用
 * 现有值或新增默认值）；分类绑定（`binding` 列）不走这里的通用
 * `save()`——单独一组行级事务方法（`bindMany()`/`unbind()`），理由见类内
 * 注释。测试连接/拉取远端分类见 `CollectSourceClient`。
 *
 * `inrule`/`uprule`/`urlrole` 字母含义**按内容类型各一套**（照 v10），合法字母
 * 集合见 `CollectRuleLetters`，含义见 `docs/contracts/admin-collect.md`；字母
 * 不属于该资源站 `mid` 的字母表一律 422。新建时没带 `inrule`/`uprule`，取
 * `provide.ingest_inrule_<t>`/`ingest_uprule_<t>` 的当前值（对应 v10「全站一份
 * 规则」的落点），不再写空数组。
 */
final class CollectService
{
    use ConcernsStrictIntegers;

    /** `mid` 允许值：1=vod 2=art 8=actor 9=role 11=website 12=manga。 */
    public const ALLOWED_MID = [1, 2, 8, 9, 11, 12];

    private const ALLOWED_TOP_LEVEL_KEYS = [
        'name', 'url', 'type', 'mid', 'appid', 'appkey', 'param',
        'filter', 'filter_from', 'filter_year', 'opt', 'sync_pic_opt',
        'inrule', 'uprule', 'urlrole',
    ];

    private const NAME_MAX_LENGTH  = 60;
    private const URL_MAX_LENGTH   = 255;
    private const APP_FIELD_MAX    = 60;
    private const PARAM_MAX_LENGTH = 255;
    // v10 还原（独立审核第二轮返工 P1-A）：`filter_from` 不再是名称过滤词，
    // 是播放/下载源分组 `flag` 的白名单——格式同 `Player.code`
    // （`^[A-Za-z0-9_-]{1,30}$`，见 `PlayerService::normalizeCode()`）。
    private const FILTER_FLAG_MAX_LENGTH = 30;
    private const MAX_FILTER_FLAGS       = 50;
    private const MAX_FILTER_YEARS       = 200;
    private const MIN_YEAR               = 1900;
    private const MAX_YEAR               = 2100;

    public function __construct(private readonly ConfigService $configService)
    {
    }

    /**
     * 新加的在前。
     *
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(int $page, int $perPage): array
    {
        $query = Db::name('collect');
        $total = (clone $query)->count();

        $rows = $query->order('id', 'desc')->page($page, $perPage)->select()->toArray();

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
     * @return array<string, mixed>
     */
    public function findRaw(int $id): array
    {
        return $this->findOrFail($id);
    }

    /**
     * 落库一次健康检测结果（阶段 18M，计划 §3.3/§3.5）：手动检测
     * （`app\admin\controller\Collect::testConnection()`）与自动检测
     * （`app\common\job\Collect\HealthCheckJob`）共用本方法，是本表
     * `check_status`/`checked_at`/`check_latency_ms`/`check_error` 四列
     * 唯一的写入入口——控制器与 Job 均不直接碰 `Db`。
     *
     * `$status` 只能是 `Ok`/`Failed`（`Unknown` 只是历史资源站的初始值，
     * 从不由本方法写入）：`Ok` 时 `$latencyMs` 必须是实测毫秒数、
     * `$errorKind` 必须为 `null`（写入空串）；`Failed` 时 `$latencyMs`
     * 写 `NULL`、`$errorKind` 必须非空——四个固定归类词之一，绝不是原始
     * 异常 message（见 `CollectCheckError` 类文档，防 URL/appkey 泄露的
     * 硬约束）。
     *
     * @return string 本次写入的 `checked_at`（`Y-m-d H:i:s`），供调用方
     *                 原样回显在响应体里，避免控制器再另算一次时间戳
     *                 与落库值产生秒级漂移。
     */
    public function recordCheckResult(int $id, CollectCheckStatus $status, ?int $latencyMs, ?CollectCheckError $errorKind): string
    {
        $checkedAt = date('Y-m-d H:i:s');

        Db::name('collect')->where('id', $id)->update([
            'check_status'     => $status->value,
            'checked_at'       => $checkedAt,
            'check_latency_ms' => $latencyMs,
            'check_error'      => $errorKind === null ? '' : $errorKind->value,
        ]);

        return $checkedAt;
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

    public function delete(int $id): void
    {
        DeadlockRetry::run(function () use ($id): void {
            Db::transaction(function () use ($id): void {
                $row = Db::name('collect')->where('id', $id)->lock(true)->find();
                if ($row === null) {
                    throw new ApiException(ErrorCode::NotFound);
                }

                Db::name('collect')->where('id', $id)->delete();
            });
        });
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function save(?int $id, array $data): array
    {
        $this->assertNoUnknownKeys($data);

        $collectId = DeadlockRetry::run(function () use ($id, $data): int {
            return Db::transaction(function () use ($id, $data): int {
                return $this->persist($id, $data);
            });
        });

        return $this->detail($collectId);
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
            $existing = Db::name('collect')->where('id', $id)->lock(true)->find();
            if ($existing === null) {
                throw new ApiException(ErrorCode::NotFound);
            }
        }

        $attributes = [];

        if (array_key_exists('name', $data)) {
            $attributes['name'] = $this->assertGuardedString($data['name'], self::NAME_MAX_LENGTH, true);
        } elseif ($isNew) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (array_key_exists('url', $data)) {
            $attributes['url'] = $this->assertUrl($data['url']);
        } elseif ($isNew) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (array_key_exists('type', $data)) {
            if (!$this->strictUint($data['type']) || !in_array((int) $data['type'], [1, 2], true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['type'] = (int) $data['type'];
        } elseif ($isNew) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (array_key_exists('mid', $data)) {
            if (!$this->strictUint($data['mid']) || !in_array((int) $data['mid'], self::ALLOWED_MID, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['mid'] = (int) $data['mid'];
        } elseif ($isNew) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $mid        = (int) ($attributes['mid'] ?? $existing['mid']);
        $type       = (int) ($attributes['type'] ?? $existing['type']);
        $isExtended = in_array($mid, [8, 9, 11], true);
        $midChanged = !$isNew && $mid !== (int) $existing['mid'];
        if ($isExtended && $type !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if ($isExtended) {
            $data['filter']      = 0;
            $data['filter_from'] = [];
            $data['filter_year'] = [];
            $data['urlrole']     = 0;
        }

        foreach (['appid', 'appkey'] as $key) {
            if (array_key_exists($key, $data)) {
                // `appkey` 被 `format()` 掩码回显，收到占位串即视为未修改（跳过写入），
                // 否则后台表单原样回写会把真实密钥毁成八个星号。`appid` 不是密钥、不掩码。
                if ($key === 'appkey' && SecretMask::isMask($data[$key])) {
                    continue;
                }
                $attributes[$key] = $this->assertGuardedString($data[$key], self::APP_FIELD_MAX);
            } elseif ($isNew) {
                $attributes[$key] = '';
            }
        }

        if (array_key_exists('param', $data)) {
            $attributes['param'] = $this->assertGuardedString($data['param'], self::PARAM_MAX_LENGTH);
        } elseif ($isNew) {
            $attributes['param'] = '';
        }

        if (array_key_exists('filter', $data)) {
            if (!$this->strictUint($data['filter']) || (int) $data['filter'] > 3) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['filter'] = (int) $data['filter'];
        } elseif ($isNew) {
            $attributes['filter'] = 0;
        }

        if (array_key_exists('filter_from', $data)) {
            $attributes['filter_from'] = json_encode(self::assertFilterFromFlags($data['filter_from']), JSON_UNESCAPED_UNICODE);
        } elseif ($isNew) {
            $attributes['filter_from'] = json_encode([], JSON_UNESCAPED_UNICODE);
        }

        if (array_key_exists('filter_year', $data)) {
            $attributes['filter_year'] = json_encode($this->assertFilterYears($data['filter_year']), JSON_UNESCAPED_UNICODE);
        } elseif ($isNew) {
            $attributes['filter_year'] = json_encode([], JSON_UNESCAPED_UNICODE);
        }

        if (array_key_exists('opt', $data)) {
            if (!$this->strictUint($data['opt']) || (int) $data['opt'] > 2) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['opt'] = (int) $data['opt'];
        } elseif ($isNew) {
            $attributes['opt'] = 0;
        }

        if (array_key_exists('sync_pic_opt', $data)) {
            if (!$this->strictUint($data['sync_pic_opt']) || (int) $data['sync_pic_opt'] > 2) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['sync_pic_opt'] = (int) $data['sync_pic_opt'];
        } elseif ($isNew) {
            $attributes['sync_pic_opt'] = 0;
        }

        // 字母表按资源站的 `mid` 取：请求带了 `mid` 用请求值，否则（更新时）用库中值。
        // mid 变更时必须用新字母表重校验已存规则，否则旧字母会落到不兼容的类型上。
        $effectiveMid = $attributes['mid'] ?? (int) ($existing['mid'] ?? 0);

        if (array_key_exists('inrule', $data) || $midChanged) {
            $inrule               = array_key_exists('inrule', $data) ? $data['inrule'] : json_decode((string) $existing['inrule'], true);
            $attributes['inrule'] = json_encode($this->assertRuleLetters($inrule, CollectRuleLetters::inrule($effectiveMid)), JSON_UNESCAPED_UNICODE);
        } elseif ($isNew) {
            $attributes['inrule'] = json_encode($this->defaultRule($effectiveMid, 'inrule'), JSON_UNESCAPED_UNICODE);
        }

        if (array_key_exists('uprule', $data) || $midChanged) {
            $uprule               = array_key_exists('uprule', $data) ? $data['uprule'] : json_decode((string) $existing['uprule'], true);
            $attributes['uprule'] = json_encode($this->assertRuleLetters($uprule, CollectRuleLetters::uprule($effectiveMid)), JSON_UNESCAPED_UNICODE);
        } elseif ($isNew) {
            $attributes['uprule'] = json_encode($this->defaultRule($effectiveMid, 'uprule'), JSON_UNESCAPED_UNICODE);
        }

        if (array_key_exists('urlrole', $data)) {
            if (!$this->strictUint($data['urlrole']) || (int) $data['urlrole'] > 1) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['urlrole'] = (int) $data['urlrole'];
        } elseif ($isNew) {
            $attributes['urlrole'] = 0;
        }

        if ($isNew) {
            $attributes['binding']    = json_encode(new \stdClass(), JSON_UNESCAPED_UNICODE);
            $attributes['created_at'] = $now;
            $attributes['updated_at'] = $now;

            return (int) Db::name('collect')->insertGetId($attributes);
        }

        $attributes['updated_at'] = $now;
        Db::name('collect')->where('id', $id)->update($attributes);

        return (int) $id;
    }

    /**
     * 单条/批量绑定：把 `{"<远端分类id>": <本站 type_id>, ...}` 合并进现有
     * `binding`（行级事务，v11 取舍 5——不再是 v10 的 `extra/bind*.php` 全局
     * 文件）。目标 `type_id` 必须存在且 `mid` 与本资源站一致，否则
     * `collect_binding_type_invalid`。
     *
     * @param array<string, int> $bindings 远端分类 id（字符串）=> 本站 type_id
     *
     * @return array<string, mixed>
     */
    public function bindMany(int $id, array $bindings): array
    {
        DeadlockRetry::run(function () use ($id, $bindings): void {
            Db::transaction(function () use ($id, $bindings): void {
                $row = Db::name('collect')->where('id', $id)->lock(true)->find();
                if ($row === null) {
                    throw new ApiException(ErrorCode::NotFound);
                }

                $mid     = (int) $row['mid'];
                $binding = (array) json_decode((string) $row['binding'], true);

                foreach ($bindings as $remoteId => $typeId) {
                    $type = Db::name('type')->where('id', $typeId)->find();
                    if ($type === null || (int) $type['mid'] !== $mid) {
                        throw new ApiException(ErrorCode::CollectBindingTypeInvalid);
                    }

                    $binding[(string) $remoteId] = $typeId;
                }

                Db::name('collect')->where('id', $id)->update([
                    'binding'    => json_encode($binding, JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            });
        });

        return $this->detail($id);
    }

    /**
     * 只补全未绑定项（自动绑定用）：行级事务里读到的 `binding` 里已经有正数绑定的远端
     * 分类一律不动，保证并发下的手工绑定不会被自动绑定覆盖（照 v10 `autoBind`
     * 「绝不覆盖用户已设定的绑定」）。调用方保证 `type_id` 存在且 `mid` 与本资源站一致
     * （自动绑定的候选分类本来就是按 `mid` 查出来的），这里不重复校验。
     *
     * @param array<string, int> $bindings 远端分类 id（字符串）=> 本站 type_id
     */
    public function bindMissing(int $id, array $bindings): void
    {
        if ($bindings === []) {
            return;
        }

        DeadlockRetry::run(function () use ($id, $bindings): void {
            Db::transaction(function () use ($id, $bindings): void {
                $row = Db::name('collect')->where('id', $id)->lock(true)->find();
                if ($row === null) {
                    throw new ApiException(ErrorCode::NotFound);
                }

                $binding = (array) json_decode((string) $row['binding'], true);
                $changed = false;
                foreach ($bindings as $remoteId => $typeId) {
                    if ((int) ($binding[(string) $remoteId] ?? 0) > 0) {
                        continue;
                    }
                    $binding[(string) $remoteId] = $typeId;
                    $changed                     = true;
                }

                if ($changed) {
                    Db::name('collect')->where('id', $id)->update([
                        'binding'    => json_encode($binding, JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT),
                        'updated_at' => date('Y-m-d H:i:s'),
                    ]);
                }
            });
        });
    }

    /**
     * 清除绑定：`$remoteIds` 为空数组且 `$all=false` 时不做任何事；
     * `$all=true` 时忽略 `$remoteIds`，清空整个 `binding`。
     *
     * @param array<int, string> $remoteIds
     *
     * @return array<string, mixed>
     */
    public function unbind(int $id, array $remoteIds, bool $all): array
    {
        DeadlockRetry::run(function () use ($id, $remoteIds, $all): void {
            Db::transaction(function () use ($id, $remoteIds, $all): void {
                $row = Db::name('collect')->where('id', $id)->lock(true)->find();
                if ($row === null) {
                    throw new ApiException(ErrorCode::NotFound);
                }

                $binding = $all ? [] : (array) json_decode((string) $row['binding'], true);
                if (!$all) {
                    foreach ($remoteIds as $remoteId) {
                        unset($binding[(string) $remoteId]);
                    }
                }

                Db::name('collect')->where('id', $id)->update([
                    'binding'    => json_encode($binding, JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
            });
        });

        return $this->detail($id);
    }

    /**
     * 测试未保存的资源站：按保存时的同一套规则校验入参，返回可交给
     * `CollectSourceClient` 的临时资源站行（不落库）。给了 `collect_id`（编辑已有资源站）时，没传的 `appid`/`appkey`
     * 以及掩码占位串的 `appkey` 取该资源站存的值——后台表单不回显密钥原文。
     *
     * @param array<string, mixed> $data
     *
     * @return array{url: string, type: ?int, appid: string, appkey: string, param: string, mid: int}
     */
    public function probeInput(array $data): array
    {
        foreach (array_keys($data) as $key) {
            if (!in_array($key, ['url', 'type', 'appid', 'appkey', 'param', 'mid', 'collect_id'], true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
        $type = null;
        if (array_key_exists('type', $data) && $data['type'] !== null && $data['type'] !== '' && $data['type'] !== 0) {
            if (!$this->strictUint($data['type']) || !in_array((int) $data['type'], [1, 2], true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $type = (int) $data['type'];
        }
        $mid = 1;
        if (array_key_exists('mid', $data)) {
            if (!$this->strictUint($data['mid']) || !in_array((int) $data['mid'], self::ALLOWED_MID, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $mid = (int) $data['mid'];
        }
        $stored = null;
        if (array_key_exists('collect_id', $data)) {
            if (!$this->strictPosInt($data['collect_id'])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $stored = $this->findRaw((int) $data['collect_id']);
        }
        $appid  = array_key_exists('appid', $data) ? $data['appid'] : (string) ($stored['appid'] ?? '');
        $appkey = array_key_exists('appkey', $data) ? $data['appkey'] : (string) ($stored['appkey'] ?? '');
        if (SecretMask::isMask($appkey)) {
            if ($stored === null) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $appkey = (string) $stored['appkey'];
        }

        return [
            'url'    => $this->assertUrl($data['url'] ?? null),
            'type'   => $type,
            'appid'  => $this->assertGuardedString($appid, self::APP_FIELD_MAX),
            'appkey' => $this->assertGuardedString($appkey, self::APP_FIELD_MAX),
            'param'  => $this->assertGuardedString($data['param'] ?? '', self::PARAM_MAX_LENGTH),
            'mid'    => $mid,
        ];
    }

    private function assertUrl(mixed $value): string
    {
        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $value = trim($value);
        if ($value === '' || mb_strlen($value) > self::URL_MAX_LENGTH || FormatCharGuard::hasDisallowedChar($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (filter_var($value, FILTER_VALIDATE_URL) === false || !UrlSchemeGuard::isAllowedScheme($value, UrlSchemeGuard::GENERIC_URL_SCHEMES)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        // 必须带协议头（GENERIC_URL_SCHEMES 对不带协议头的相对地址一律放行，
        // 但资源站地址是要直接喂给 SafeHttpClient 的绝对 URL，不能是相对路径）。
        if (!preg_match('#^https?://#i', $value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }

    private function assertGuardedString(mixed $value, int $maxLength, bool $required = false): string
    {
        if (!is_string($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $value = trim($value);
        if ($required && $value === '') {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (mb_strlen($value) > $maxLength || FormatCharGuard::hasDisallowedChar($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }

    /**
     * v10 还原（独立审核第二轮返工 P1-A）：`filter_from` 是播放/下载源分组
     * `flag` 的白名单，格式同 `PlayerCode`——不接受任意文本。
     *
     * @return array<int, string>
     */
    public static function assertFilterFromFlags(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (count($value) > self::MAX_FILTER_FLAGS) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $flags = [];
        foreach ($value as $item) {
            if (!is_string($item) || preg_match('/^[A-Za-z0-9_-]{1,' . self::FILTER_FLAG_MAX_LENGTH . '}$/', $item) !== 1) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $flags[] = $item;
        }

        return $flags;
    }

    /**
     * @return array<int, int>
     */
    private function assertFilterYears(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        if (count($value) > self::MAX_FILTER_YEARS) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $years = [];
        foreach ($value as $item) {
            if (!$this->strictUint($item) || (int) $item < self::MIN_YEAR || (int) $item > self::MAX_YEAR) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $years[] = (int) $item;
        }

        return $years;
    }

    /**
     * 新建资源站时没带 `inrule`/`uprule` 的默认值：该内容类型对应的
     * `provide.ingest_<rule>_<t>` 当前配置值（v10 的规则全站一份，这里是落点）。
     *
     * @return array<int, string>
     */
    private function defaultRule(int $mid, string $rule): array
    {
        if (in_array($mid, [CollectIngestService::MID_ACTOR, CollectIngestService::MID_ROLE, CollectIngestService::MID_WEBSITE], true)) {
            if ($rule === 'inrule') {
                return ['a'];
            }

            return match ($mid) {
                CollectIngestService::MID_ACTOR, CollectIngestService::MID_ROLE => ['a', 'b', 'c'],
                default                                                         => [],
            };
        }

        $type = match ($mid) {
            CollectIngestService::MID_VOD   => 'vod',
            CollectIngestService::MID_ART   => 'art',
            CollectIngestService::MID_MANGA => 'manga',
            default                         => throw new ApiException(ErrorCode::ValidationFailed),
        };
        $value = $this->configService->get('provide')['ingest_' . $rule . '_' . $type];

        return array_values(array_map('strval', (array) $value));
    }

    /**
     * @param array<int, string> $allowedLetters
     *
     * @return array<int, string>
     */
    private function assertRuleLetters(mixed $value, array $allowedLetters): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $letters = [];
        foreach ($value as $item) {
            if (!is_string($item) || !in_array($item, $allowedLetters, true) || isset($letters[$item])) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $letters[$item] = true;
        }

        return array_keys($letters);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function assertNoUnknownKeys(array $data): void
    {
        foreach (array_keys($data) as $key) {
            if (!in_array($key, self::ALLOWED_TOP_LEVEL_KEYS, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function findOrFail(int $id): array
    {
        $row = Db::name('collect')->where('id', $id)->find();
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
        return [
            'id'    => (int) $row['id'],
            'name'  => (string) $row['name'],
            'url'   => (string) $row['url'],
            'type'  => (int) $row['type'],
            'mid'   => (int) $row['mid'],
            'appid' => (string) $row['appid'],
            // 8E 独立审核 P2-1（8B 既有缺口）：`appkey` 是资源站出站鉴权密钥，
            // 后台读取接口不回显明文，照 8C 裁定掩码；回写占位串按未修改处理，见
            // `app\common\util\SecretMask`。
            'appkey'       => SecretMask::hide((string) $row['appkey']),
            'param'        => (string) $row['param'],
            'filter'       => (int) $row['filter'],
            'filter_from'  => array_values((array) json_decode((string) $row['filter_from'], true)),
            'filter_year'  => array_map('intval', (array) json_decode((string) $row['filter_year'], true)),
            'opt'          => (int) $row['opt'],
            'sync_pic_opt' => (int) $row['sync_pic_opt'],
            'binding'      => (object) ((array) json_decode((string) $row['binding'], true)),
            'inrule'       => array_values((array) json_decode((string) ($row['inrule'] ?? '[]'), true)),
            'uprule'       => array_values((array) json_decode((string) ($row['uprule'] ?? '[]'), true)),
            'urlrole'      => (int) ($row['urlrole'] ?? 0),
            // 阶段 18M：健康检测圆点数据源，见 CollectCheckStatus/recordCheckResult()。
            'check_status'     => (int) ($row['check_status'] ?? CollectCheckStatus::Unknown->value),
            'checked_at'       => $row['checked_at'] ?? null,
            'check_latency_ms' => isset($row['check_latency_ms']) ? (int) $row['check_latency_ms'] : null,
            'check_error'      => (string) ($row['check_error'] ?? ''),
            'created_at'       => $row['created_at'],
            'updated_at'       => $row['updated_at'],
        ];
    }
}
