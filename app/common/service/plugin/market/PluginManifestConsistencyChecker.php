<?php

declare(strict_types=1);

namespace app\common\service\plugin\market;

use app\common\plugin\PluginInterface;
use app\common\plugin\PluginRouteService;

/**
 * manifest 与实际代码行为的一致性复核（阶段 19「插件在线安装」计划
 * 任务包 PLG-1，设计文档第 3.2 节）。
 *
 * **不是安全边界**：本类在入口类第一次成功 `require` 并实例化**之后**
 * 才运行——代码已经执行过一次（构造函数已经跑完），真正的安全把关是
 * {@see PluginManifestValidator}（在此之前、代码尚未执行时的结构性
 * 校验）。本类只用来抓"打包疏漏"：manifest 里声明的 `hooks()`/
 * `configFields()`/`slug()` 与插件类实际返回的值对不上，例如打包脚本
 * 用了旧的 manifest 却塞了新代码。不一致时调用方按设计文档要求在
 * `history/` 标记"清单不一致"并拒绝本次安装/更新，不尝试"以代码为准"
 * 或"以 manifest 为准"二选一继续跑下去。
 *
 * 比较用 `hooks()` 的集合相等（不关心声明顺序）；`configFields()` 只比较
 * 各字段的 `type`（design 里 manifest 示例的 `config_fields` 只声明了
 * `type`/`secret`/`default`/`public` 四个键中的一部分，`default` 值本身
 * 允许运行时代码补充更丰富的默认值，不作为不一致判据，避免过度收紧）。
 *
 * `routes`/`domain`与代码的 `routes()`/`domain()` 用
 * {@see PluginRouteService::declarationsMatch()} 比较：顺序无关、域名大小写
 * 无关；manifest 声明了路由但代码没实现 `PluginRoutesInterface`、或两边集合
 * 不同，都算不一致，防止“路由快照注册了、包内却不会处理”的漂移。
 */
final class PluginManifestConsistencyChecker
{
    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $manifest
     *
     * @return array<int, string> 不一致描述列表，空数组表示一致
     */
    public static function check(array $manifest, PluginInterface $plugin): array
    {
        $mismatches = [];

        $declaredSlug = $manifest['slug'] ?? null;
        if ($declaredSlug !== $plugin->slug()) {
            $mismatches[] = sprintf('slug 不一致：manifest=%s，代码=%s', (string) $declaredSlug, $plugin->slug());
        }

        $declaredHooks = $manifest['hooks'] ?? [];
        $declaredHooks = is_array($declaredHooks) ? array_values($declaredHooks) : [];
        $actualHooks   = $plugin->hooks();
        sort($declaredHooks);
        $sortedActual = $actualHooks;
        sort($sortedActual);
        if ($declaredHooks !== $sortedActual) {
            $mismatches[] = sprintf(
                'hooks 不一致：manifest=[%s]，代码=[%s]',
                implode(',', $declaredHooks),
                implode(',', $sortedActual)
            );
        }

        $declaredFields = $manifest['config_fields'] ?? [];
        $declaredFields = is_array($declaredFields) ? $declaredFields : [];
        $actualFields   = $plugin->configFields();

        $declaredKeys = array_keys($declaredFields);
        $actualKeys   = array_keys($actualFields);
        sort($declaredKeys);
        sort($actualKeys);
        if ($declaredKeys !== $actualKeys) {
            $mismatches[] = sprintf(
                'config_fields 键集合不一致：manifest=[%s]，代码=[%s]',
                implode(',', $declaredKeys),
                implode(',', $actualKeys)
            );
        } else {
            foreach ($declaredKeys as $key) {
                $declaredType = $declaredFields[$key]['type'] ?? null;
                $actualType   = $actualFields[$key]['type']   ?? null;
                if ($declaredType !== $actualType) {
                    $mismatches[] = sprintf(
                        'config_fields.%s 的 type 不一致：manifest=%s，代码=%s',
                        $key,
                        (string) $declaredType,
                        (string) $actualType
                    );
                }
            }
        }

        if (!PluginRouteService::declarationsMatch($manifest['routes'] ?? [], $manifest['domain'] ?? null, $plugin)) {
            $mismatches[] = sprintf(
                'routes/domain 不一致：manifest=%s',
                (string) json_encode([$manifest['routes'] ?? [], $manifest['domain'] ?? null], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            );
        }

        return $mismatches;
    }
}
