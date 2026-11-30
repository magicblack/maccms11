<?php

declare(strict_types=1);

namespace app\web\controller;

use app\BaseController;
use app\common\service\ConfigService;
use app\common\service\social\LegacyIndexSocialService;
use app\common\util\ThemeRenderer;
use app\web\controller\concern\ResolvesPageContext;
use think\App;
use think\Response;

/**
 * v10 前台评论、留言板旧接口 `index.php/comment/<动作>`、`index.php/gbook/<动作>`，由
 * {@see \app\web\middleware\LegacyIndexSocial} 认领后转到这里。
 *
 * v10 `application/index/controller/Comment.php`、`Gbook.php`：
 * - 功能关闭时构造函数 `echo 'comment is close'`／`'gbook is close'` 后 `exit`——每个动作都是 200 纯文本；
 * - `ajax` 渲染当前模板的 `comment/ajax`、`gbook/ajax`（`label_fetch(..., 'json')`），`gbook/report` 渲染 `gbook/report`。
 *   ThinkPHP 5 的 `default_ajax_return=json`：带 `X-Requested-With: XMLHttpRequest` 的请求，控制器返回的字符串被 JSON
 *   编码（`home.js` 以 `dataType:'json'` 取回后 `.html(r)`），普通请求是 HTML。模板由 {@see ThemeRenderer} 渲染，
 *   v10 转换包按 v10 变量供数（`param` 取请求参数并转义）；主题没有该模板 404。`content_list.ajax_page` 不作用于这几个
 *   动作（v10 `label_fetch()` 不看它，只有内容模块的 `ajax_*` 看）；
 * - 写操作（`saveData`、`report`、`digg`，以及 POST `index`）在 {@see LegacyIndexSocialService}，返回 v10 `{code,msg}` JSON。
 */
final class LegacyIndexSocial extends BaseController
{
    use ResolvesPageContext;

    public function __construct(
        App $app,
        private readonly ConfigService $configService,
        private readonly LegacyIndexSocialService $socialService,
    ) {
        parent::__construct($app);
    }

    /**
     * @param string $controller `comment` 或 `gbook`
     * @param string $action     小写动作名（中间件已按 v10 `url_convert` 转小写）
     */
    public function dispatch(string $controller, string $action): Response
    {
        if (!(bool) $this->configService->get($controller)['status']) {
            return Response::create($controller . ' is close', 'html');
        }

        if ($action === 'ajax') {
            $response = $this->render($controller . '/ajax');

            return $this->request->isAjax() ? json((string) $response->getContent()) : $response;
        }
        if ($controller === 'gbook' && $action === 'report') {
            return $this->render('gbook/report');
        }

        return json(match ($controller . '/' . $action) {
            'comment/report'                => $this->socialService->commentReport($this->request),
            'comment/digg'                  => $this->socialService->commentDigg($this->request),
            'gbook/savedata', 'gbook/index' => $this->socialService->gbookSave($this->request),
            default                         => $this->socialService->commentSave($this->request),
        });
    }

    private function render(string $template): Response
    {
        $lang = (string) $this->configService->get('lang')['default'];

        return ThemeRenderer::render($this->app, $template, $this->pageContext($lang, '/' . $template), true);
    }
}
