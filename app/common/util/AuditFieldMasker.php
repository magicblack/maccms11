<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 管理员审计请求摘要的脱敏（阶段 17「监控与安全」计划任务包 17A，取舍 2）。
 *
 * **白名单之外全脱敏**：只有明确列在 {@see SAFE_FIELDS}（原样记录，超长
 * 截断）或 {@see SECRET_FIELDS}（记录为 {@see SecretMask::MASK}）里的字段名
 * 才会被记录，其余字段名一律替换成 {@see OMITTED} 标记——**不透出该字段
 * 是否存在敏感信息，也不透出原始值的任何特征**（不是"已省略但保留长度"
 * 之类的半脱敏）。
 *
 * 反向的黑名单策略（"除了password/secret/token 都记"）必然漏掉将来新增
 * 的敏感字段名，这是本类存在的理由——新字段默认不可记录，需要显式加进
 * {@see SAFE_FIELDS}/{@see SECRET_FIELDS} 才会出现在审计里，把"要不要记
 * 这个字段"这个决定强制留给未来改动的作者，而不是靠遗忘。
 *
 * 只处理顶层标量字段：值是数组/对象（嵌套结构）一律按"未登记类型"处理，
 * 记为已省略——嵌套结构可能夹带敏感字段名之外的信息（如某个 key 本身
 * 就是用户输入），不做递归白名单判断，保持策略本身足够简单可审计。
 */
final class AuditFieldMasker
{
    /** 字段不在白名单内时的占位串。 */
    public const OMITTED = '[已省略]';

    /** 单个字段值记录长度上限，超出截断（避免大文本字段把审计行撑爆）。 */
    private const MAX_VALUE_LENGTH = 200;

    /**
     * 可原样记录（截断后）的非敏感字段名。
     *
     * @var array<int, string>
     */
    private const SAFE_FIELDS = [
        'id', 'mid', 'rid', 'tid', 'pid', 'uid',
        'name', 'title', 'en', 'en_name',
        'status', 'sort', 'type', 'lang', 'level', 'weight',
        'remark', 'note', 'description', 'url', 'code', 'scope', 'class', 'sub',
        'page', 'per_page', 'days', 'enabled', 'driver',
        // ：`POST /admin/template-market/activate` 的 `dir`（`[A-Za-z0-9_-]{1,60}`）与 `version`（`YmdHis[-8 位十六进制]`），
        // 都经格式白名单校验，不是自由文本；记录它们才能在审计里看清启用了哪个模板包的哪个版本。
        'dir', 'version',
        // 18K-A 新增：一键修复的 `action` 字段值是登记在
        // `SecurityCheckupService` 白名单里的固定字符串（如
        // `enable_anomaly_auto_block`），不是自由文本，记录它才能在审计
        // 里看清"到底修了哪一项"。同一白名单机制也覆盖了既有
        // `POST /admin/database/maintain` 的 `action`（`optimize`/
        // `repair`/`analyze`），此前一直被记成"[已省略]"，属于顺带修复，
        // 不是本包引入的新字段语义。
        'action',
        // 18K-B 新增：`POST /admin/safety/malware/clean` 的 `scan_id`
        // 是数字任务 id（不是自由文本），与既有 `id`/`mid`/`rid` 等 id
        // 类字段同一性质——记录它才能在审计里直接看到"这次清洗依据的是
        // 哪一次扫描"（计划文档铁律「清洗要记录：依据的扫描 id」）。
        'scan_id',
        // 阶段 19W「后台运营补齐（二）」返工第 1 项：`DELETE /admin/cards`
        // 的 `all` 是布尔标志，区分"按 id 批量删"与"全量清空整张表"两种
        // 完全不同风险等级的操作——同 `action`/`scan_id` 的既定理由，
        // 记录它才能在审计里看清一次删除到底是不是那种不可逆的全量清空，
        // 不记录 `confirm`（固定字符串常量，没有信息量，已经由 `all` 的
        // 布尔值传达了同样的事实）。
        'all',
    ];

    /**
     * 明确已知的敏感字段名：记录其"存在"，但值一律替换为
     * {@see SecretMask::MASK}，不记录明文。
     *
     * @var array<int, string>
     */
    private const SECRET_FIELDS = [
        'password', 'new_password', 'old_password', 'confirm_password',
        'secret', 'secret_key', 'client_secret', 'app_secret',
        'token', 'access_token', 'refresh_token',
        'appkey', 'app_key', 'api_key', 'apikey', 'access_key', 'access_key_secret',
        'private_key', 'vapid_private_key',
        'sign', 'signature', 'authorization', 'credential',
    ];

    /**
     * @param array<int|string, mixed> $data
     * @param array<int, string>       $extraContains ：站长追加的脱敏片段（小写，v10 `admin_audit_extra_redact`）；
     *                                                参数名转小写后包含任一片段即遮蔽，白名单字段也不例外
     *
     * @return array<string, string>
     */
    public static function mask(array $data, array $extraContains = []): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            $key = (string) $key;

            if (in_array($key, self::SECRET_FIELDS, true) || self::containsAny(strtolower($key), $extraContains)) {
                $result[$key] = SecretMask::MASK;
                continue;
            }

            if (in_array($key, self::SAFE_FIELDS, true)) {
                $result[$key] = self::stringifySafeValue($value);
                continue;
            }

            $result[$key] = self::OMITTED;
        }

        return $result;
    }

    /**
     * ：审计 `uri` 列的查询串脱敏。v10 原样存完整 URL（`audit_uri`），v11 照存，但查询参数名命中
     * {@see mask()} 同一套密钥判定（内置密钥字段 + 站长追加片段）时，把它的值换成掩码；路径与其它参数原样保留。
     *
     * @param array<int, string> $extraContains 同 {@see mask()}
     */
    public static function maskUri(string $uri, array $extraContains = []): string
    {
        $pos = strpos($uri, '?');
        if ($pos === false) {
            return $uri;
        }

        $fragment = '';
        $query    = substr($uri, $pos + 1);
        $hash     = strpos($query, '#');
        if ($hash !== false) {
            $fragment = substr($query, $hash);
            $query    = substr($query, 0, $hash);
        }

        $pairs = [];
        foreach (explode('&', $query) as $pair) {
            $eq  = strpos($pair, '=');
            $key = strtolower(rawurldecode(str_replace('+', ' ', $eq === false ? $pair : substr($pair, 0, $eq))));
            // `a[b]=` 这类数组参数按方括号前的名字判定。
            $base    = ($bracket = strpos($key, '[')) === false ? $key : substr($key, 0, $bracket);
            $pairs[] = $eq !== false && (in_array($base, self::SECRET_FIELDS, true) || self::containsAny($base, $extraContains))
                ? substr($pair, 0, $eq) . '=' . rawurlencode(SecretMask::MASK)
                : $pair;
        }

        return substr($uri, 0, $pos) . '?' . implode('&', $pairs) . $fragment;
    }

    /**
     * @param array<int, string> $needles
     */
    private static function containsAny(string $key, array $needles): bool
    {
        foreach ($needles as $needle) {
            if ($needle !== '' && str_contains($key, $needle)) {
                return true;
            }
        }

        return false;
    }

    private static function stringifySafeValue(mixed $value): string
    {
        if (is_array($value)) {
            // 白名单字段本身出现数组值（超出预期形状）：不逐项判断，直接
            // 按"未登记类型"处理，避免把数组里可能夹带的敏感内容记下来。
            return self::OMITTED;
        }

        $string = is_bool($value) ? ($value ? '1' : '0') : (string) $value;

        if (mb_strlen($string) > self::MAX_VALUE_LENGTH) {
            return mb_substr($string, 0, self::MAX_VALUE_LENGTH) . '...';
        }

        return $string;
    }
}
