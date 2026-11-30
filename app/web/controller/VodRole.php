<?php

declare(strict_types=1);

namespace app\web\controller;

use app\BaseController;
use app\common\service\ConfigService;
use app\common\service\PageCacheInvalidator;
use app\common\service\PageCacheService;
use app\common\service\RolePublicService;
use app\common\service\UserAuthService;
use app\common\service\VodPublicService;
use app\common\util\ClientIdentity;
use app\common\util\PageCacheGate;
use app\common\util\ThemeRenderer;
use app\web\controller\concern\ResolvesPageContext;
use think\App;
use think\Response;

/**
 * 影片角色页 `/vod/role/{id}`：
 * 该影片的全部角色（`sort DESC, id DESC`、最多 999 个， 照 v10），影片不存在 404。
 *
 * 走页面缓存：标签含影片与页上每个角色，角色保存/删除时
 * （`RoleService` 失效 `content:role:{id}`）一并失效。新增角色不会命中已有角色的标签，靠 `HOME_TAG`（角色保存同样失效 home）。
 */
final class VodRole extends BaseController
{
    use ResolvesPageContext;

    public function __construct(
        App $app,
        private readonly VodPublicService $vodPublicService,
        private readonly RolePublicService $rolePublicService,
        private readonly ConfigService $configService,
        private readonly UserAuthService $userAuthService,
        private readonly PageCacheService $pageCacheService,
    ) {
        parent::__construct($app);
    }

    public function show(int $id, string $lang = ''): Response
    {
        $activeLang = $this->resolveLang($lang);
        $identity   = ClientIdentity::resolve($this->request, $this->userAuthService);

        return PageCacheGate::remember(
            $this->app,
            $this->pageCacheService,
            $activeLang,
            '/vod/role/' . $id,
            'detail',
            [],
            ClientIdentity::parseUserId($identity) !== 0,
            function () use ($id, $activeLang, $identity): array {
                $page = $this->vodPublicService->webVodPage($id, $activeLang, $identity);
                if ($page === null) {
                    abort(404);
                }

                /** @var array{vod: array<string, mixed>, type: array<string, mixed>} $page */

                // ：v10 `mac_label_vod_role()` 的 `role_sort desc, role_id desc`、最多 999 个。
                $roles = $this->rolePublicService->listForVod($id, $activeLang);

                $tags = [
                    PageCacheInvalidator::contentTag('vod', $id),
                    PageCacheInvalidator::categoryTag('vod', (int) $page['type']['id']),
                    PageCacheInvalidator::HOME_TAG,
                ];
                foreach ($roles['items'] as $role) {
                    $tags[] = PageCacheInvalidator::contentTag('role', (int) $role['id']);
                }

                return [
                    'response' => ThemeRenderer::render($this->app, 'vod/role', $this->pageContext($activeLang, '/vod/role/' . $id) + [
                        'module' => 'vod',
                        'vod'    => $page['vod'],
                        'type'   => $page['type'],
                        'roles'  => $roles['items'],
                        'total'  => $roles['total'],
                    ]),
                    'tags' => $tags,
                ];
            },
        );
    }
}
