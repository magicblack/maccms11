<?php

declare(strict_types=1);

namespace app\web\controller;

use app\BaseController;
use app\common\service\ConfigService;
use app\common\service\rss\ContentRssService;
use app\common\service\UserAuthService;
use app\common\util\ClientIdentity;
use app\common\util\ThemeRenderer;
use app\web\controller\concern\AssertsPopedom;
use think\App;
use think\exception\HttpException;
use think\Response;

/**
 * 单条内容 RSS（`/<module>/rss/<id>`，，v10 `<Module>::rss()`）：取数见 {@see ContentRssService}，
 * 用当前主题的 `<module>/rss` 模板渲染；主题没有该模板时 404（v10 报模板不存在）。
 */
final class ContentRss extends BaseController
{
    use AssertsPopedom;

    /** v10 `rss()` 走 `label_<模块>_detail()`（`view=0`）的模块：查列 2 详情权限；角色、专题不查。 */
    private const DETAIL_POPEDOM_MODULES = ['vod' => 'vod', 'plot' => 'vod', 'art' => 'art', 'actor' => 'actor', 'website' => 'website'];

    public function __construct(
        App $app,
        private readonly ContentRssService $service,
        private readonly ConfigService $configService,
        private readonly UserAuthService $userAuthService,
    ) {
        parent::__construct($app);
    }

    public function show(string $module, int $id, string $lang = ''): Response
    {
        $enabledLangs = (array) $this->configService->get('lang')['enabled'];
        $defaultLang  = (string) $this->configService->get('lang')['default'];
        if ($lang !== '' && !in_array($lang, $enabledLangs, true)) {
            abort(404);
        }
        if (!in_array($module, ContentRssService::MODULES, true)) {
            abort(404);
        }

        $activeLang = $lang === '' ? $defaultLang : $lang;
        $siteId     = $this->request->domainContext['site_id'] ?? null;
        $identity   = ClientIdentity::resolve($this->request, $this->userAuthService);
        $data       = $this->service->page($module, $id, $activeLang, $identity, $siteId);
        if ($data === null) {
            throw new HttpException(404);
        }
        if (isset(self::DETAIL_POPEDOM_MODULES[$module])) {
            /** @var array<string, mixed> $item */
            $item = $data[self::DETAIL_POPEDOM_MODULES[$module]];
            $this->assertPopedom($identity, (int) $item['type_id'], 'detail');
        }

        return ThemeRenderer::render($this->app, $module . '/rss', array_merge([
            'site' => [
                'name'          => (string) $this->configService->get('site')['name'],
                'default_lang'  => $defaultLang,
                'enabled_langs' => $enabledLangs,
            ],
            'lang'     => $activeLang,
            'trace_id' => (string) $this->request->traceId,
        ], $data), true)->contentType('text/xml', 'utf-8');
    }
}
