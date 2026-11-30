<?php

declare(strict_types=1);

namespace app\common\service\ext;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\collect\CollectService;
use app\common\util\DeadlockRetry;
use app\common\util\FormatCharGuard;
use app\common\util\SecretMask;
use app\common\util\UrlSchemeGuard;
use app\common\validate\ConcernsStrictIntegers;
use think\db\exception\DuplicateException;
use think\facade\Db;

/**
 * 后台外部数据源提供方 CRUD（阶段 8「采集与数据交换」计划任务包 8E「外部
 * 数据源与资源中心 + 定时调度」，权限点 `ext.read`/`ext.create`/
 * `ext.update`/`ext.delete`）。
 *
 * `type` 首批只实现 `api`（v11 取舍 11：maccms 协议资源站即 provider）——
 * `scrape`/`federation` 保存时直接 422 `ext_provider_type_unsupported`，
 * 不落库。`conf` 是字段白名单（见 `assertConf()`）：`url`/`mid` 必填，
 * `appid`/`appkey`/`param`/`collect_type` 可选；结构照抄
 * `app\common\service\collect\CollectService` 里 `collect` 表同名字段的
 * 校验口径（`url` 必须是 `http(s)://` 绝对地址，真正的内网/私网拦截在
 * 请求发出时由 `SafeHttpClient` 兜底，见类文档），这样
 * `ResourceCenterService::addToCollect()`/`app\common\job\Ext\SyncJob` 才能
 * 把 `conf` 直接拼成 `CollectSourceClient::fetchPage()` 期望的行形状。
 */
final class ExtProviderService
{
    use ConcernsStrictIntegers;

    /** `type` 首批只支持 `api`（v11 取舍 11），其余合法取值仅用于校验/提示。 */
    public const TYPE_API      = 'api';
    public const ALLOWED_TYPES = ['api', 'scrape', 'federation'];
    /** 自定义资源站可含 actor/role/website，与 collect 的 mid 取值一致。 */
    public const CONF_ALLOWED_MID = CollectService::ALLOWED_MID;

    private const ALLOWED_TOP_LEVEL_KEYS = ['code', 'name', 'enabled', 'type', 'conf'];
    private const CONF_ALLOWED_KEYS      = ['url', 'appid', 'appkey', 'param', 'mid', 'collect_type', 'remark'];

    private const CODE_MAX_LENGTH   = 32;
    private const NAME_MAX_LENGTH   = 80;
    private const APP_FIELD_MAX     = 60;
    private const PARAM_MAX_LENGTH  = 255;
    private const REMARK_MAX_LENGTH = 255;
    private const URL_MAX_LENGTH    = 255;

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function list(int $page, int $perPage): array
    {
        $query = Db::name('ext_provider');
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
     * @return array<string, mixed>
     */
    public function findRaw(int $id): array
    {
        return $this->findOrFail($id);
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
                $row = Db::name('ext_provider')->where('id', $id)->lock(true)->find();
                if ($row === null) {
                    throw new ApiException(ErrorCode::NotFound);
                }

                Db::name('ext_provider')->where('id', $id)->delete();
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
        $this->assertNoUnknownKeys($data, self::ALLOWED_TOP_LEVEL_KEYS);

        $providerId = DeadlockRetry::run(function () use ($id, $data): int {
            return Db::transaction(function () use ($id, $data): int {
                return $this->persist($id, $data);
            });
        });

        return $this->detail($providerId);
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
            $existing = Db::name('ext_provider')->where('id', $id)->lock(true)->find();
            if ($existing === null) {
                throw new ApiException(ErrorCode::NotFound);
            }
        }

        $attributes = [];

        if (array_key_exists('code', $data)) {
            $code = $this->assertCode($data['code']);
            // code 是主键语义，创建后不可修改（同 PlayerCode 等码字典的既定
            // 口径，见 docs/contracts/conventions.md「阶段 2A」）；更新时提交
            // 了与当前值不同的 code 视为非法请求。
            if (!$isNew && $code !== (string) $existing['code']) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['code'] = $code;
        } elseif ($isNew) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (array_key_exists('name', $data)) {
            $attributes['name'] = $this->assertGuardedString($data['name'], self::NAME_MAX_LENGTH, true);
        } elseif ($isNew) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if (array_key_exists('enabled', $data)) {
            if (!$this->strictUint($data['enabled']) || (int) $data['enabled'] > 1) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $attributes['enabled'] = (int) $data['enabled'];
        } elseif ($isNew) {
            $attributes['enabled'] = 1;
        }

        if (array_key_exists('type', $data)) {
            if (!is_string($data['type']) || !in_array($data['type'], self::ALLOWED_TYPES, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            if ($data['type'] !== self::TYPE_API) {
                throw new ApiException(ErrorCode::ExtProviderTypeUnsupported);
            }
            $attributes['type'] = $data['type'];
        } elseif ($isNew) {
            $attributes['type'] = self::TYPE_API;
        }

        if (array_key_exists('conf', $data)) {
            $conf = $this->assertConf($data['conf']);
            // `format()` 把 `appkey` 掩码回显，后台表单原样提交回来时要按"未修改"
            // 处理：从锁行读到的旧 conf 里取回真实值，而不是把占位串写进库。
            if (SecretMask::isMask($conf['appkey']) && $existing !== null) {
                $oldConf        = (array) json_decode((string) $existing['conf'], true);
                $conf['appkey'] = (string) ($oldConf['appkey'] ?? '');
            }
            $attributes['conf'] = json_encode($conf, JSON_UNESCAPED_UNICODE);
        } elseif ($isNew) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        if ($isNew) {
            $attributes['created_at'] = $now;
            $attributes['updated_at'] = $now;

            try {
                return (int) Db::name('ext_provider')->insertGetId($attributes);
            } catch (DuplicateException) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }

        $attributes['updated_at'] = $now;

        try {
            Db::name('ext_provider')->where('id', $id)->update($attributes);
        } catch (DuplicateException) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return (int) $id;
    }

    /**
     * @return array<string, mixed>
     */
    private function assertConf(mixed $value): array
    {
        if (!is_array($value) || array_is_list($value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $this->assertNoUnknownKeys($value, self::CONF_ALLOWED_KEYS);

        if (!array_key_exists('url', $value)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $url = $this->assertUrl($value['url']);

        if (!array_key_exists('mid', $value) || !$this->strictUint($value['mid']) || !in_array((int) $value['mid'], self::CONF_ALLOWED_MID, true)) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $mid = (int) $value['mid'];

        $collectType = 1;
        if (array_key_exists('collect_type', $value)) {
            if (!$this->strictUint($value['collect_type']) || !in_array((int) $value['collect_type'], [1, 2], true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
            $collectType = (int) $value['collect_type'];
        }

        $appid  = array_key_exists('appid', $value) ? $this->assertGuardedString($value['appid'], self::APP_FIELD_MAX) : '';
        $appkey = array_key_exists('appkey', $value) ? $this->assertGuardedString($value['appkey'], self::APP_FIELD_MAX) : '';
        $param  = array_key_exists('param', $value) ? $this->assertGuardedString($value['param'], self::PARAM_MAX_LENGTH) : '';
        // ：自定义资源站的备注（v10 `desc`），资源站中心卡片显示用。
        $remark = array_key_exists('remark', $value) ? $this->assertGuardedString($value['remark'], self::REMARK_MAX_LENGTH) : '';

        return [
            'url'          => $url,
            'mid'          => $mid,
            'collect_type' => $collectType,
            'appid'        => $appid,
            'appkey'       => $appkey,
            'param'        => $param,
            'remark'       => $remark,
        ];
    }

    private function assertCode(mixed $value): string
    {
        if (!is_string($value) || preg_match('/^[A-Za-z0-9_-]{1,' . self::CODE_MAX_LENGTH . '}$/', $value) !== 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $value;
    }

    /**
     * 同 `CollectService::assertUrl()`（阶段 8B）——必须是带协议头的
     * `http(s)://` 绝对地址；字面量内网/私网 IP 与运行期解析出的私网地址
     * 一律由 `SafeHttpClient` 在真正发起请求时兜底拦截（v11 取舍 4），本处
     * 只做格式与协议白名单校验。
     */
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

        if (preg_match('#^https?://#i', $value) !== 1) {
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
     * @param array<string, mixed> $data
     * @param array<int, string>   $allowedKeys
     */
    private function assertNoUnknownKeys(array $data, array $allowedKeys): void
    {
        foreach (array_keys($data) as $key) {
            if (!in_array($key, $allowedKeys, true)) {
                throw new ApiException(ErrorCode::ValidationFailed);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function findOrFail(int $id): array
    {
        $row = Db::name('ext_provider')->where('id', $id)->find();
        if ($row === null) {
            throw new ApiException(ErrorCode::NotFound);
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $conf
     *
     * @return array<string, mixed>
     */
    private function maskConf(array $conf): array
    {
        $conf['appkey'] = SecretMask::hide((string) ($conf['appkey'] ?? ''));
        // ：`pending_binding` 是 v10 迁移与「加入采集」之间的一次性交接字段，
        // 不属对外契约，不回显（避免后台表单回写时被当成未知键 422）。
        unset($conf['pending_binding']);

        return $conf;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function format(array $row): array
    {
        return [
            'id'      => (int) $row['id'],
            'code'    => (string) $row['code'],
            'name'    => (string) $row['name'],
            'enabled' => (int) $row['enabled'],
            'type'    => (string) $row['type'],
            // 独立审核 8E P2-1：`conf.appkey` 是外部数据源的出站鉴权密钥，
            // 后台读取接口不回显明文（照 8C 对 provide token 的裁定），回写占位串
            // 按未修改处理，见 `app\common\util\SecretMask`。
            'conf'       => $this->maskConf((array) json_decode((string) $row['conf'], true)),
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
        ];
    }
}
