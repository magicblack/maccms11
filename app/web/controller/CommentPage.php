<?php

declare(strict_types=1);

namespace app\web\controller;

use app\BaseController;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\social\CommentPageService;
use app\common\util\ThemeRenderer;
use app\web\controller\concern\ResolvesPageContext;
use think\App;
use think\exception\HttpException;
use think\Response;

/**
 * 独立评论页。
 * 路由 `/comment?mid=&rid=[&page=]` 与 `/{lang}/comment`。判定与列表在 {@see CommentPageService}；发表由页面上的
 * `widget/comments.twig` 表单打既有 `POST /api/comments`。
 *
 * 与 v10 的差异：(类别 1) 评论关闭时 403（`comment_disabled` 的既定映射），不是 v10 的裸字符串 `comment is close` 200，
 * 同 `/gbook` 关闭时的口径；`mid` 非法或内容不存在/不可见时 404（v10 照样渲染空列表）。页面不进页面缓存（评论随时变）。
 */
final class CommentPage extends BaseController
{
    use ResolvesPageContext;

    public function __construct(
        App $app,
        private readonly CommentPageService $commentPageService,
        private readonly ConfigService $configService,
    ) {
        parent::__construct($app);
    }

    public function index(string $lang = ''): Response
    {
        $activeLang = $this->resolveLang($lang);
        $this->app->lang->switchLangSet($activeLang);

        $mid  = $this->positiveInt($this->request->get('mid'));
        $rid  = $this->positiveInt($this->request->get('rid'));
        $page = $this->request->get('page');
        $page = $page === null || $page === '' ? 1 : $this->positiveInt($page);

        try {
            $result = $this->commentPageService->page($mid, $rid, $page);
        } catch (ApiException $e) {
            throw new HttpException($e->code()->httpStatus());
        }
        if ($result === null) {
            throw new HttpException(404);
        }

        $query = ['mid' => $mid, 'rid' => $rid] + ($page >= 2 ? ['page' => $page] : []);
        ksort($query);
        $path    = '/comment?' . http_build_query($query);
        $context = $this->pageContext($activeLang, $path);

        return ThemeRenderer::render($this->app, 'comment/index', $context + [
            'module'      => 'comment',
            'mid'         => $result['mid'],
            'rid'         => $result['rid'],
            'content_url' => $result['content_url'],
            'items'       => $result['items'],
            'pagination'  => [
                'page'        => $result['page'],
                'per_page'    => $result['per_page'],
                'total'       => $result['total'],
                'total_pages' => (int) ceil($result['total'] / $result['per_page']),
            ],
            'base_url' => ($activeLang === (string) $this->configService->get('lang')['default'] ? '' : '/' . $activeLang)
                . '/comment?' . http_build_query(['mid' => $mid, 'rid' => $rid]),
            'texts' => [
                'title' => (string) lang('web.comment_page_title'),
                'back'  => (string) lang('web.comment_page_back'),
            ],
        ]);
    }

    /** 非正整数（含非数字串、数组）一律 0，交给 Service 判 404。 */
    private function positiveInt(mixed $value): int
    {
        return is_string($value) && preg_match('/\A[1-9]\d{0,9}\z/', $value) === 1 ? (int) $value : 0;
    }
}
