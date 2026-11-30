<?php

declare(strict_types=1);

namespace app\common\service\template;

/**
 * 在线编辑非 Twig 文件（`.js`/`.xml`/`.css`，含广告脚本）保存前的内容检查。
 *
 * 只拦服务端代码：PHP 开始标记 `<?`（含 `<?php`、`<?=`；XML 声明 `<?xml ` 与 `<?xml-stylesheet` 处理指令除外——
 * 否则任何 sitemap 都存不了）、ASP 风格 `<%`、`<script language="php">`、ThinkPHP 的 `{php}`。
 * v10 黑名单里的 `{:`/`{$`/`{~` 等是 ThinkPHP 模板标签——v10 同一入口也编辑 `.html` 模板才需要；v11 的这些文件只作静态资源
 * 下发、从不经过模板引擎，而 `{$` 在普通 jQuery 代码（`function(){$(…)}`）里随处可见，照搬会让正常脚本无法保存
 * （`eval`/`get`/`post` 等普通词同理，计划「与 v10 的差异」）。`.twig` 不在这里检查，走 {@see ThemeGate}。
 */
final class TemplateEditContentGuard
{
    private const SERVER_CODE = '/<\?(?!xml[\s-])|<%|<script[^>]*language\s*=\s*["\']?php|\{php\}/i';

    private function __construct()
    {
    }

    public static function hasServerCode(string $content): bool
    {
        return preg_match(self::SERVER_CODE, $content) === 1;
    }
}
