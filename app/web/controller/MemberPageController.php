<?php

declare(strict_types=1);

namespace app\web\controller;

use app\BaseController;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\ConfigService;
use app\common\service\UserAuthService;
use app\common\util\MemberPageGuard;
use think\App;
use think\Response;

/**
 * 前台会员中心页面控制器公共基类（阶段 19「运维支撑与合规收尾」计划
 * 任务包 19U「前台会员中心」，对齐总表 P1-1）。每个会员页控制器共同的
 * 两件事收在这里：
 *
 * 1. **登录门闸**：{@see self::requireLogin()}，未登录一律跳转
 *    `/user/login`（v10 同款行为），见 `MemberPageGuard` 类文档。
 * 2. **基础数据信封**：{@see self::baseEnvelope()}，与其它 `app/web`
 *    控制器（`Vod`/`Down` 等）同一份 `site`/`trace_id` 顶层字段——但
 *    **不含 `page.canonical`/`alternates`**：会员中心页不接入 `url_rule`
 *    （任务描述"地址形状照 v10……不接入 url_rule"），这两个字段在这里
 *    没有意义，见 「地址形状」一节。
 *    `lang` 由 `baseEnvelope()` 读 `content_lang` cookie（切语言的全局语言键）
 *    注入，用于主题静态文案 `T.t(key, lang)` 服务端渲染；
 *    仍是同一套语言集合与回落口径，不引入 URL 语言前缀。
 *
 * **不进入页面缓存**：本基类与其任何子类都不调用
 * `app\common\util\PageCacheGate`/`app\common\service\PageCacheService`
 * ——会员中心是逐用户个性化内容，`app/web` 的页面缓存完全是 opt-in
 * （只有显式调用 `PageCacheGate::remember()` 的控制器才会被缓存，见该类
 * 文档），本基类的子类从不调用它，因此结构上不可能被写入页面缓存。
 * `tests/Feature/WebUserPageCacheHttpTest.php` 用真实请求验证这一点。
 */
abstract class MemberPageController extends BaseController
{
    public function __construct(
        App $app,
        protected readonly UserAuthService $userAuthService,
        protected readonly ConfigService $configService,
    ) {
        parent::__construct($app);
    }

    /**
     * @return User|Response `Response` 时调用方必须直接 `return` 它（跳转到登录页）
     */
    protected function requireLogin(): User|Response
    {
        return MemberPageGuard::resolve($this->request, $this->userAuthService);
    }

    /**
     * 游客也能打开的会员页（，v10 `User.php:22-24` `guestAllowedGetActions` 的 `buy`/`plays`/`upgrade`/`checkin`）：
     * 已登录（含主题设计器预览替身）返回会员，游客返回 null，调用方渲染游客分支而不是跳登录页。
     */
    protected function optionalLogin(): ?User
    {
        $guard = $this->requireLogin();

        return $guard instanceof User ? $guard : null;
    }

    /**
     * 写操作的登录门闸：只认真实的页面登录态，未登录同样 302 `/user/login`。不用 {@see self::requireLogin()}——
     * 主题设计器预览态下它给的是预览替身（库里第一个启用会员），写操作会落到那个会员头上。
     *
     * @return User|Response `Response` 时调用方必须直接 `return` 它（跳转到登录页）
     */
    protected function requireWriteLogin(): User|Response
    {
        return $this->userAuthService->resolvePageUser($this->request) ?? redirect(MemberPageGuard::LOGIN_PATH);
    }

    /**
     * `app\ExceptionHandle::render()` 只把 `admin`/`api`/`openapi` 三个
     * 应用的异常渲染成 JSON 失败信封，`web` 应用**不在这份名单内**——
     * `ApiException` 若直接从会员页控制器冒泡出去，会落到框架默认的
     * 异常渲染（`ApiException extends \RuntimeException`，不是
     * `think\exception\HttpException`），既不是这里想要的 404/422，也
     * 不是别的 `app/web` 控制器统一使用的 `abort()` 语义。任何会调用
     * Service 层、且该 Service 方法可能因为"资源不存在/模块已关闭"这类
     * 面向访客的正常业务状态而抛 `ApiException` 的地方，都要包一层本
     * 方法，转换成同一套 `abort($status)`——与内容页 404 语义一致。
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    protected function callServiceOrAbort(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (ApiException $e) {
            abort($e->code()->httpStatus());

            // `abort()` 内部 `throw new HttpException(...)`，运行时到不了这里；
            // 这一行只是给 phpstan 一个 `never` 出口，证明本方法的返回类型
            // `T` 在全部代码路径上都被满足（catch 分支不会"正常返回 null"）。
            throw new \RuntimeException('unreachable: abort() always throws');
        }
    }

    /**
     * @return array{site: array{name: string, default_lang: string, enabled_langs: array<int, string>}, lang: string, trace_id: string}
     */
    protected function baseEnvelope(): array
    {
        $langCfg      = $this->configService->get('lang');
        $enabledLangs = (array) $langCfg['enabled'];
        $defaultLang  = (string) $langCfg['default'];

        // ：会员中心页不参与语言前缀路由，静态文案由主题宏 T.t(key, lang) 服务端渲染。
        // 切语言时 Index::switchLang() 写下的 content_lang cookie 是全站唯一语言键，这里读它注入
        // lang，让会员页静态文案与 <html lang>/JS 文案同语言；cookie 缺失或不在已启用集合内则
        // 回落默认语言（同 T.t() 宏与  的回落口径，无 cookie 时行为不变）。
        $cookieLang = $this->request->cookie('content_lang');
        $lang       = is_string($cookieLang) && in_array($cookieLang, $enabledLangs, true)
            ? $cookieLang
            : $defaultLang;

        return [
            'site' => [
                'name'          => (string) $this->configService->get('site')['name'],
                'default_lang'  => $defaultLang,
                'enabled_langs' => $enabledLangs,
            ],
            'lang'     => $lang,
            'trace_id' => (string) $this->request->traceId,
        ];
    }
}
