<?php

declare(strict_types=1);

namespace app\common\service\seo;

use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\util\LegacyRewriteRoute;
use app\common\util\UrlRuleTemplate;

/**
 * v10 自定义伪静态规则（`legacy.rewrite_routes`）派生的 `url_rule` 模板。
 *
 * ThinkPHP `url()` 的反向生成：对每个 v11 页型取第一条目标相同、必填变量都给得出的规则，`<id>` 按 `<type>_id_mode` 换成 `{id}`（0）
 * 或 `{en}`（1/2，分类页恒为 `{en}`），可选变量连同它前面的一个分隔符去掉（v10 `mac_url` 末尾 `-.`→`.` 的效果）；分类页必填的
 * `<page>` 同样去掉（v10 第 1 页 `page=''`，`list-1-.html` 经同一替换成 `list-1.html`）。补 `.html`，`suffix_hide` 时改为以 `/` 结尾。
 *
 * **开关**（`legacy.rewrite_route_status`，照 v10 `rewrite.route_status`）：{@see sync()} 在开关或规则变化后调整 `url_rule`——
 * 打开、规则改动时，等于出厂值或等于旧规则派生值的页型改写成新派生值；关闭时等于派生值的页型改回出厂值。站长手工改过的页型不动，
 * 规则本身一直保留。写 `url_rule` 照常记 `url_rule_history`，旧形态 301 到新形态。
 */
final class LegacyRewriteTemplateService
{
    /** v11 页型 => [v10 目标, 可用变量, id_mode 页型]。 */
    public const PAGES = [
        'vod'           => ['vod/detail', ['id'], 'vod'],
        'art'           => ['art/detail', ['id'], 'art'],
        'manga'         => ['manga/detail', ['id'], 'manga'],
        'actor'         => ['actor/detail', ['id'], 'actor'],
        'role'          => ['role/detail', ['id'], 'role'],
        'topic'         => ['topic/detail', ['id'], 'topic'],
        'website'       => ['website/detail', ['id'], 'website'],
        'type'          => ['vod/type', ['id', 'page'], 'type'],
        'play'          => ['vod/play', ['id', 'sid', 'nid'], 'vod'],
        'down'          => ['vod/down', ['id', 'sid', 'nid'], 'vod'],
        'manga_chapter' => ['manga/play', ['id', 'sid', 'nid'], 'manga'],
    ];

    public function __construct(private readonly ConfigService $configService)
    {
    }

    /**
     * 规则派生的模板（纯函数）。
     *
     * @param list<string>       $lines   规则原文
     * @param array<string, int> $idModes id_mode 页型 => 0/1/2
     *
     * @return array<string, string> v11 页型 => 模板
     */
    public static function templates(array $lines, array $idModes, bool $suffixHide): array
    {
        $out = [];
        foreach (self::PAGES as $type => [$model, $available, $modeType]) {
            $template = self::templateFor($type, $model, $available, $lines, (int) ($idModes[$modeType] ?? 0), $suffixHide);
            if ($template !== null) {
                $out[$type] = $template;
            }
        }

        return $out;
    }

    /** 改动后要重新派生 `url_rule` 的 `legacy` 键。 */
    public const SYNC_KEYS = ['rewrite_route_status', 'rewrite_routes', 'rewrite_suffix_hide'];

    /**
     * 后台保存 `legacy` scope（`PUT /admin/config/legacy`）：先写 `legacy`，涉及 {@see SYNC_KEYS} 时再 {@see sync()}。派生的模板与
     * 现有模板冲突（`url_rule` 422）时把这次改动的 `legacy` 键还原，整体不生效。
     *
     * @param array<int|string, mixed> $data
     *
     * @return array<string, mixed> `ConfigService::update()` 的返回
     */
    public function updateLegacy(array $data): array
    {
        $before  = $this->configService->get('legacy');
        $updated = $this->configService->update('legacy', $data);
        if (array_intersect(self::SYNC_KEYS, array_keys($data)) === []) {
            return $updated;
        }

        try {
            $this->sync($before, $this->configService->get('legacy'));
        } catch (ApiException $e) {
            $this->configService->update('legacy', array_intersect_key($before, array_flip(self::SYNC_KEYS)), true);

            throw $e;
        }

        return $updated;
    }

    /**
     * 开关或规则变化后调整 `url_rule`。`$before`/`$after` 是 `legacy` scope 保存前后的生效值。
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     *
     * @return list<string> 改动的页型
     */
    public function sync(array $before, array $after): array
    {
        $urlRule  = $this->configService->get('url_rule');
        $defaults = $this->configService->factoryDefaults('url_rule');
        $idModes  = [];
        foreach (self::PAGES as [, , $modeType]) {
            $idModes[$modeType] = (int) ($urlRule[$modeType . '_id_mode'] ?? 0);
        }

        $old = self::derived($before, $idModes);
        $new = self::derived($after, $idModes);

        $patch = [];
        foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $type) {
            $current = (string) ($urlRule[$type] ?? '');
            $owned   = $current === (string) $defaults[$type] || (isset($old[$type]) && $current === $old[$type]);
            $target  = $new[$type] ?? (string) $defaults[$type];
            if ($owned && $target !== $current) {
                $patch[$type] = $target;
            }
        }
        if ($patch !== []) {
            $this->configService->update('url_rule', $patch, true);
        }

        return array_keys($patch);
    }

    /**
     * @param array<string, mixed> $legacy
     * @param array<string, int>   $idModes
     *
     * @return array<string, string>
     */
    private static function derived(array $legacy, array $idModes): array
    {
        if (!(bool) ($legacy['rewrite_route_status'] ?? false)) {
            return [];
        }
        $lines = array_values(array_filter((array) ($legacy['rewrite_routes'] ?? []), 'is_string'));

        return self::templates($lines, $idModes, (bool) ($legacy['rewrite_suffix_hide'] ?? false));
    }

    /**
     * @param list<string> $available
     * @param list<string> $lines
     */
    private static function templateFor(string $type, string $model, array $available, array $lines, int $idMode, bool $suffixHide): ?string
    {
        foreach ($lines as $line) {
            $parsed = LegacyRewriteRoute::parse($line);
            if ($parsed === null || $parsed['target'] !== $model) {
                continue;
            }
            $rule = $parsed['rule'];
            if (preg_match_all('/<([a-z_]+)>/', $rule, $required) > 0 && array_diff($required[1], $available) !== []) {
                continue;
            }

            // 可选变量（以及分类页必填的 <page>）连同它前面的一个分隔符去掉；必填变量换成 v11 占位符。
            $template = (string) preg_replace(['/[\-_]?<[a-z_]+\?>/', '/[\-_]?<page>/'], '', $rule);
            $idHolder = $type === 'type' || $idMode !== 0 ? '{en}' : '{id}';
            $template = strtr($template, ['<id>' => $idHolder, '<sid>' => '{sid}', '<nid>' => '{nid}']);
            $template = '/' . rtrim($template, '/') . ($suffixHide ? '/' : '.html');

            if (UrlRuleTemplate::isValidTemplate($template)) {
                return $template;
            }
        }

        return null;
    }
}
