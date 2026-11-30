<?php

declare(strict_types=1);

namespace app\common\util;

use HTMLPurifier;
use HTMLPurifier_Config;
use HTMLPurifier_URIScheme_http;
use HTMLPurifier_URISchemeRegistry;

/**
 * `vod.content`（HTML 详细介绍）入库前净化（阶段 2B「影片核心」计划
 * 「v10 行为与 v11 取舍」表：v10 `formatDataBeforeDb` 的 XSS 过滤，v11 改用
 * `ezyang/htmlpurifier` 按白名单净化，替代 v10 那种正则黑名单式过滤）。
 *
 * `Cache.DefinitionImpl` 显式设为 `null`——完全关闭 HTMLPurifier 的定义缓存，
 * 不落任何本地文件（规范第四章无状态铁律；计划做法「HTMLPurifier 缓存目录
 * 设为 sys_get_temp_dir() 子目录或关闭缓存，不写项目目录」二选一里选择
 * 关闭，避免节点本地磁盘出现权威副本）。
 *
 * 允许的协议除 http/https 外还有 `mac`：v10 正文图片存库时把 `<upload.protocol>:` 换成 `mac:`，输出时再换回
 * （`ImageProtocol::apply()`），迁移来的正文与 v11 反写后的正文都带 `mac://`。不允许的话，后台原样保存一次正文，这些图片就被整段删掉。
 * `mac` 按 http 同形校验（可浏览、分层、丢弃 userinfo），浏览器不会把它当可执行协议。真正起作用的是向 URI 协议注册表登记 `mac`
 * （`URI.OverrideAllowedSchemes` 默认开启，已登记的协议即放行）；`AllowedSchemes` 里的 `mac` 只在有人关掉该开关时才生效。
 */
final class HtmlSanitizer
{
    /**
     * 允许的标签／属性白名单：常见富文本格式（段落、换行、加粗/斜体/下划线、
     * 列表、标题、链接、图片、表格、代码块），不含 `script`/`style`/`iframe`
     * 等可执行或可外联资源的标签，`onerror=` 等事件属性天然不在白名单内
     * （HTMLPurifier 按白名单重建 DOM，不在名单内的标签/属性直接丢弃，不是
     * 黑名单转义）。
     */
    private const ALLOWED_HTML = 'p,br,b,strong,i,em,u,s,strike,ul,ol,li,blockquote,'
        . 'h1,h2,h3,h4,h5,h6,span[style],div[style],'
        . 'a[href|title|target],img[src|alt|title|width|height],'
        . 'table,thead,tbody,tr,td,th,pre,code';

    private const ALLOWED_CSS = 'color,background-color,text-align,font-weight,font-style,text-decoration';

    public static function purify(string $html): string
    {
        $config = HTMLPurifier_Config::createDefault();
        $config->set('Cache.DefinitionImpl', null);
        $config->set('HTML.Doctype', 'HTML 4.01 Transitional');
        $config->set('HTML.Allowed', self::ALLOWED_HTML);
        $config->set('CSS.AllowedProperties', self::ALLOWED_CSS);
        $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mac' => true]);
        HTMLPurifier_URISchemeRegistry::instance()->register('mac', new HTMLPurifier_URIScheme_http());

        return (new HTMLPurifier($config))->purify($html);
    }
}
