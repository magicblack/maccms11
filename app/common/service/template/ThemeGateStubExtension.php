<?php

declare(strict_types=1);

namespace app\common\service\template;

use app\common\service\seo\SeoModuleIndex;
use Twig\Extension\AbstractExtension;
use Twig\Extension\GlobalsInterface;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * `ThemeGate` 沙箱用的「桩」扩展：注册与真实渲染环境的 `app\common\twig\ThemeExtension` 完全同名的全部函数与过滤器，
 * 但实现只返回安全的空值（空串），**不访问数据库、缓存、配置**。
 *
 * 为什么需要：`ThemeGate::checkCompile()` 过去用不带任何扩展的裸 `Twig\Environment`，而出厂主题大量使用 `theme()`、`asset()`、`url_type()` 等
 * `ThemeExtension` 登记的函数——按 Twig 语义未注册的函数在编译期就报 `Unknown "theme" function`，于是任何用到它们的真实模板文件做在线编辑保存都会被拒。
 * 桩让闸门认识这些名字；沙箱 `SecurityPolicy` 的函数 / 过滤器白名单由 {@see functionNames()} / {@see filterNames()} 追加（名单只此一份，不手写第二份）。
 *
 * 名字集合必须与 `ThemeExtension::getFunctions()` / `getFilters()` 一致：`tests/Unit/Template/ThemeGateStubExtensionParityTest.php` 守卫，
 * 将来有人给 `ThemeExtension` 新增函数而忘了桩，该用例变红。
 *
 * 另加 {@see PB_SHARED_FUNCTIONS}：`ThemeRenderer` 对所有主题都挂 `PageBuilderMacTwigExtension`，其中被非 PB 主题（default / kanju）
 * 直接调用的函数也要有桩，否则闸门把出厂主题当未知函数拒掉。
 */
final class ThemeGateStubExtension extends AbstractExtension implements GlobalsInterface
{
    /** @var list<string> */
    private const FUNCTIONS = [
        'theme', 'mac_lazy_placeholder', 'site_config', 'site_host', 'comment_config', 'gbook_config',
        'url_vod', 'url_art', 'url_manga', 'url_actor', 'url_role', 'url_topic', 'url_website', 'url_live',
        'url_play', 'url_down', 'url_manga_chapter', 'url_type', 'url_search', 'asset', 'theme_override_css',
        'mac_theme_override_css_href', 'mac_pb_feed', 'mac_theme_design', 'home_sections',
        'ads_visible', 'ad_slot_rows', 'ad_interleave', 'ad_slot_html', 'ad_code_html', 'ad_double_html', 'ad_hero_html', 'ad_hero_config', 'ad_pic_html', 'front_langs', 'install_dir', 'social_meta', 'theme_lang', 'theme_lang_meta',
    ];

    /** @var list<string> 非 PB 主题也调用的 `PageBuilderMacTwigExtension` 函数（同一测试文件守卫它们在真实扩展里存在）。 */
    private const PB_SHARED_FUNCTIONS = ['mac_type_cover'];

    /** @var list<string> */
    private const FILTERS = ['filter_html', 'substring', 'friendly_date', 'friendly_date_i18n', 'em_replace', 'img_url', 'content_img_url', 'wall_filter', 'install_path', 'rich_text', 'meta_text', 'plain_text'];

    /**
     * 与 `ThemeExtension::getGlobals()` 同名同形的全局变量，取值全是空串／空数组。
     *
     * @return array<string, mixed>
     */
    public function getGlobals(): array
    {
        // ：与 ThemeExtension 同一组全局（AI 搜索开关只给布尔值）
        return [
            'maccms'              => ['seo' => SeoModuleIndex::v10Group([])],
            'extra'               => [],
            'ai_search_enabled'   => false,
            'ai_sessions_enabled' => false,
            // 会员登录/注册验证码开关：沙箱里一律按「关闭」处理。
            'user_auth_flags' => ['reg_open' => true, 'reg_verify' => false, 'login_verify' => false],
            'pay_enabled'     => true,
        ];
    }

    public function getFunctions(): array
    {
        return array_map(static fn (string $name): TwigFunction => new TwigFunction($name, static fn (mixed ...$args): string => ''), self::functionNames());
    }

    public function getFilters(): array
    {
        return array_map(static fn (string $name): TwigFilter => new TwigFilter($name, static fn (mixed ...$args): string => ''), self::FILTERS);
    }

    /** @return list<string> */
    public static function functionNames(): array
    {
        return [...self::FUNCTIONS, ...self::PB_SHARED_FUNCTIONS];
    }

    /** @return list<string> */
    public static function pbSharedFunctionNames(): array
    {
        return self::PB_SHARED_FUNCTIONS;
    }

    /** @return list<string> */
    public static function filterNames(): array
    {
        return self::FILTERS;
    }
}
