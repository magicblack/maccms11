<?php

declare(strict_types=1);

namespace app\common\util;

use Closure;
use think\Lang;

/**
 * 主题 404、站点关闭、跳转页的固定文案。
 *
 * v10 这三页的文案靠主题 JS 语言包（只有中英两种）在浏览器里替换；v11 按当前请求语言在服务端取 `app/lang` 的 `web.*` 键，
 * 以模板变量 `texts` 交给模板（`NotFoundPageService`、`MaintenanceMode` 共用）。
 *
 * ：这几页都在控制器切语言之前（关站中间件）或之外（异常渲染）产出，进程语言仍是默认语言；带语言前缀的请求
 * 用 {@see pathLang()} 从 URL 首段取语言、{@see inLang()} 临时切过去取文案（规范 11.2：只认 URL，不看 Cookie/Accept-Language）。
 */
final class StatusPageText
{
    /** 模板里的变量名 => 语言包键。 */
    private const KEYS = [
        'not_found_title' => 'web.page_not_found', // ：404 页 <title>
        'not_found_tip'   => 'web.page_404_tip',
        'back_home'       => 'web.page_back_home',
        'closed_title'    => 'web.site_closed_title',
        'closed_heading'  => 'web.site_closed_heading',
        'closed_greeting' => 'web.site_closed_greeting',
        'jump_title'      => 'web.jump_title',
        'jump_dear'       => 'web.jump_dear',
        'jump_auto'       => 'web.jump_auto',
        'jump_link'       => 'web.jump_link',
        'jump_wait'       => 'web.jump_wait',
    ];

    /** @return array<string, string> */
    public static function texts(): array
    {
        $texts = [];
        foreach (self::KEYS as $name => $key) {
            $texts[$name] = (string) lang($key);
        }

        return $texts;
    }

    /**
     * 路径首段是已启用的语言码时返回它，否则 null（未启用的前缀、无前缀都按现状用当前语言）。
     *
     * @param array<mixed> $enabled 后台 `lang.enabled`
     */
    public static function pathLang(string $path, array $enabled): ?string
    {
        $first = explode('/', trim($path, '/'), 2)[0];

        return in_array($first, array_map('strval', $enabled), true) ? $first : null;
    }

    /**
     * 在 `$langSet` 下执行 `$fn`，结束后把进程语言设回原值（不影响同进程后续逻辑）；`$langSet` 为 null 时原样执行。
     *
     * @template T
     * @param Closure(): T $fn
     * @return T
     */
    public static function inLang(Lang $lang, ?string $langSet, Closure $fn): mixed
    {
        if ($langSet === null) {
            return $fn();
        }

        $previous = $lang->getLangSet();
        $lang->switchLangSet($langSet);
        try {
            return $fn();
        } finally {
            $lang->setLangSet($previous);
        }
    }
}
