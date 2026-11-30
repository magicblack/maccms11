<?php

declare(strict_types=1);

namespace app\common\service\seo;

/**
 * 可选静态产物在对象存储里的 key 命名约定（阶段 14「SEO、静态化、多域名」
 * 计划任务包 14D「可选静态产物」，取舍 1：产物一律落对象存储，不落节点
 * 本地磁盘）。写法照抄 `SitemapObjectKeys`——两者共用"域名必须是
 * `DomainResolver` 产出的规范化值、可以直接安全拼进 key"这条前提，唯一
 * 区别是本类多了一段**站长自己在后台填写的路径前缀**
 * （`config.static.object_prefix`），这段值不是任何白名单归一化过的系统
 * 内部值，必须在这里单独做一次字符集校验，不能直接信任。
 *
 * **`normalizePrefix()` 是本包的防御性单行**（「防御性单行必须
 * 有一条专门用例」一节）：`object_prefix` 是站长通过
 * `PUT /admin/config/static` 自由填写的字符串，`ConfigService` 侧只做了
 * 长度上限与控制字符过滤（`isValidString()`/`FormatCharGuard`），并不
 * 保证它不含 `..`、不以 `/` 开头/结尾、不含空分段——一个类似
 * `../../../etc` 的前缀如果不经处理直接拼进对象 key，虽然大多数 S3
 * 兼容实现会把 key 当成不透明字符串处理（不像本地文件系统那样解释
 * `..`），但把未经校验的自由文本直接拼进持久化路径仍然是不必要的风险
 * 面（依赖"S3 实现凑巧安全"而不是"输入本身就不允许越界"），且
 * 明显偏离站长的实际意图（一个畸形前缀不该让全部产物路径变得不可预期）。
 * 校验失败时**回落到默认前缀 `static`**，不是拒绝写入——静态产物是可选
 * 能力，一个配置失误不应该让 `static:build` 直接罢工，只是不采用这个
 * 不安全的前缀。
 */
final class StaticObjectKeys
{
    public const DEFAULT_PREFIX = 'static';

    /** 前缀按 `/` 分段后，每段必须满足的字符集：字母数字下划线短横线。 */
    private const SEGMENT_PATTERN = '/^[A-Za-z0-9_-]+$/';

    private function __construct()
    {
    }

    /**
     * 归一化 `config.static.object_prefix`：去首尾 `/`，按 `/` 分段后逐段
     * 校验字符集；任一分段为空（连续 `//`、前导/末尾 `/`）或含白名单外
     * 字符（含 `..`、`.`——两者都不满足 `[A-Za-z0-9_-]+`）一律回落默认值
     * `static`，不做任何"尽力修复"式的转义或截断。
     */
    public static function normalizePrefix(string $prefix): string
    {
        $trimmed = trim($prefix, '/');
        if ($trimmed === '') {
            return self::DEFAULT_PREFIX;
        }

        foreach (explode('/', $trimmed) as $segment) {
            if (preg_match(self::SEGMENT_PATTERN, $segment) !== 1) {
                return self::DEFAULT_PREFIX;
            }
        }

        return $trimmed;
    }

    /**
     * 单个产物的 key。`$id` 对 `home` 固定传 `'index'`，`type`/`vod` 传各自
     * 行的主键（转字符串）——用数字主键而不是 slug（`en`），避免 slug
     * 改名后同一实体的产物 key 跟着变化、旧 key 变成孤儿文件。
     */
    public static function artifactKey(string $prefix, string $domain, string $scope, string $id): string
    {
        return self::normalizePrefix($prefix) . "/{$domain}/{$scope}/{$id}.json";
    }

    public static function manifestKey(string $prefix, string $domain, string $scope): string
    {
        return self::normalizePrefix($prefix) . "/{$domain}/{$scope}/manifest.json";
    }
}
