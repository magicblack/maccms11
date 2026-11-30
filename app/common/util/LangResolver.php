<?php

declare(strict_types=1);

namespace app\common\util;

use app\common\model\Admin;
use app\common\service\AdminAuthService;
use app\common\service\ConfigService;
use app\Request;
use Closure;
use think\App;
use think\Lang;
use think\Response;

/**
 * admin / api 应用的语言选择（规范十一章 11.2 末段、计划决策 4；审核 P1 决议
 * 第 4 条）。
 *
 * 注册为对应应用的 app/<name>/middleware.php（think-multi-app 'app' 分组）。
 * `think\middleware\LoadLangPack`（web 应用的 URL-唯一权威语言机制）已挪到
 * app/web/middleware.php，admin/api 不再注册它，因此这里 setLangSet() 之后
 * 不会再被别的中间件按 lang 参数覆盖——不需要额外的 $request->resolvedLang
 * 旁路属性，全局 lang() 与这里的解析结果天然一致。
 *
 * - api：显式 lang 参数 > Accept-Language > 站点默认语言；候选集合改读
 *   `ConfigService::get('lang')`（站长动态维护的已启用语言，独立审核第一轮
 *   P2-5）——跟 web 应用的语言前缀判定、`/api/site.enabled_langs` 三处口径
 *   一致：某语言被站长从 `lang.enabled` 移除后，`GET /api/types?lang=ja`
 *   这类请求不再接受它，回退到（可能取自 Accept-Language 或）站点默认语言，
 *   不 404——跟 web 的 URL 前缀 404 不是同一件事：这里 `lang` 只是个可以
 *   忽略重新选择的普通参数，不是 URL 路径的一部分。
 * - admin：已登录（Bearer token 有效）取 admin.lang，空则站点默认；未登录同
 *   下面这条候选集合规则。admin 自己的候选集合固定用 `config/lang.php` 的
 *   9 语言上限，不受 `lang.enabled` 影响（计划「实施修订」第 3 条「admin 不
 *   受影响」——后台界面语言与前台内容的语言前缀是两回事）。
 *
 * 鉴权结果通过 AdminAuthService::resolveRequestAdmin() 取，同一次请求内与
 * AdminAuth 中间件共享缓存结果，不重复触发 Valkey 查找/续期（审核 P2 决议第 11 条）。
 */
final class LangResolver
{
    public function __construct(
        private readonly App $app,
        private readonly Lang $lang,
        private readonly AdminAuthService $adminAuth,
        private readonly ConfigService $configService,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $this->lang->setLangSet($this->resolve($request));

        return $next($request);
    }

    private function resolve(Request $request): string
    {
        $appName = $this->app->http->getName();

        if ($appName === 'api') {
            $lang    = $this->configService->get('lang');
            $allowed = (array) $lang['enabled'];
            $default = (string) $lang['default'];
        } else {
            $allowed = (array) $this->app->config->get('lang.allow_lang_list', []);
            $default = (string) $this->app->config->get('lang.default_lang', 'zh-Hans');
        }

        if ($appName === 'admin') {
            $admin = $this->adminAuth->resolveRequestAdmin($request);

            if ($admin instanceof Admin && $admin->lang !== '') {
                return $this->pick($admin->lang, $allowed, $default);
            }
        }

        $param = $request->get('lang');

        if (is_string($param) && $param !== '' && in_array($param, $allowed, true)) {
            return $param;
        }

        $accept = $request->header('Accept-Language');

        if (is_string($accept) && $accept !== '') {
            $picked = $this->pickFromAcceptLanguage($accept, $allowed);

            if ($picked !== null) {
                return $picked;
            }
        }

        return $default;
    }

    /**
     * @param array<int, string> $allowed
     */
    private function pick(string $value, array $allowed, string $default): string
    {
        return in_array($value, $allowed, true) ? $value : $default;
    }

    /**
     * @param array<int, string> $allowed
     */
    public function pickFromAcceptLanguage(string $header, array $allowed): ?string
    {
        $map = (array) $this->app->config->get('lang.accept_language', []);

        $candidates = [];

        foreach (explode(',', $header) as $part) {
            $part = trim($part);

            if ($part === '') {
                continue;
            }

            $pieces = explode(';q=', $part, 2);
            $tag    = strtolower(trim($pieces[0]));
            $q      = isset($pieces[1]) ? (float) $pieces[1] : 1.0;

            $candidates[] = ['tag' => $tag, 'q' => $q];
        }

        usort($candidates, static fn (array $a, array $b): int => $b['q'] <=> $a['q']);

        foreach ($candidates as $candidate) {
            $tag = $candidate['tag'];

            if (isset($map[$tag])) {
                $mapped = (string) $map[$tag];
                if (in_array($mapped, $allowed, true)) {
                    return $mapped;
                }
            }

            foreach ($allowed as $lang) {
                if (strcasecmp($lang, $tag) === 0) {
                    return $lang;
                }
            }

            $primary = strstr($tag, '-', true);
            $primary = $primary === false ? $tag : $primary;

            foreach ($allowed as $lang) {
                if (strcasecmp($lang, $primary) === 0) {
                    return $lang;
                }
            }
        }

        return null;
    }
}
