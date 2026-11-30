<?php

declare(strict_types=1);

namespace app\web\controller;

use app\common\model\User;
use app\common\service\ConfigService;
use app\common\service\template\v10compat\V10UrlBuilder;
use app\common\service\user\LegacyUserService;
use app\common\service\UserAuthService;
use app\common\service\UserProfileService;
use app\common\service\UserRecordService;
use app\common\twig\PageBuilderMacPaging;
use app\common\util\ThemeRenderer;
use think\App;
use think\Response;

/**
 * 前台会员中心「积分日志」「访问日志」「头像」三页（，v10 `index/controller/User.php::plog()`/`ulog()`/
 * `portrait()`）。取数全部走既有 Service：积分流水 {@see LegacyUserService::plogList()}（与 api.php `get_plog` 共用
 * 同一份 v10 类型映射），访问记录 {@see UserRecordService::legacyUlogList()}，头像上传/删除由页面脚本调既有
 * `POST/DELETE /api/user/portrait`，本类只读 `user.portrait_status` 决定渲不渲上传入口。
 *
 * 分页照 v10：`page<1` 取 1，`limit<20` 取 20；另加上限 100（v10 不设上限，v11 列表的统一防线）。
 */
final class UserCenterPages extends MemberPageController
{
    private const MIN_LIMIT = 20;
    private const MAX_LIMIT = 100;

    public function __construct(
        App $app,
        UserAuthService $userAuthService,
        ConfigService $configService,
        private readonly LegacyUserService $legacyUserService,
        private readonly UserRecordService $userRecordService,
        private readonly UserProfileService $profileService,
        private readonly V10UrlBuilder $urlBuilder,
    ) {
        parent::__construct($app, $userAuthService, $configService);
    }

    /** `GET /user/plog`：本人积分流水，`filter=income|expense`。 */
    public function plog(): Response
    {
        $guard = $this->requireLogin();
        if ($guard instanceof Response) {
            return $guard;
        }

        $filter = trim((string) $this->request->get('filter', ''));
        $filter = in_array($filter, ['income', 'expense'], true) ? $filter : '';

        $data           = $this->baseEnvelope();
        $data['filter'] = $filter;
        $data['plog']   = $this->legacyUserService->plogList($guard->id, $filter, $this->page(), $this->limit(), true);

        // Page Builder `user_plog_panel` 按 v10 读 `list`、`param.filter`、`__PAGING__`
        $data['list']       = $data['plog']['list'];
        $data['param']      = ['filter' => $filter, 'page' => $data['plog']['page'], 'limit' => $data['plog']['limit']];
        $data['__PAGING__'] = PageBuilderMacPaging::pageParam(
            $data['plog']['total'],
            $data['plog']['limit'],
            $data['plog']['page'],
            $this->urlBuilder->model('user/plog', [
                'filter' => $filter !== '' ? $filter : null,
                'page'   => PageBuilderMacPaging::PAGE_PLACEHOLDER,
            ]),
        );

        return ThemeRenderer::render($this->app, 'user/plog', $data);
    }

    /** `GET /user/ulog`：本人访问记录，`mid`、`type` 按 v10 白名单过滤。 */
    public function ulog(): Response
    {
        $guard = $this->requireLogin();
        if ($guard instanceof Response) {
            return $guard;
        }

        $mid  = $this->request->get('mid');
        $type = $this->request->get('type');

        $data            = $this->baseEnvelope();
        $data['records'] = $this->userRecordService->legacyUlogList(
            $guard,
            is_numeric($mid) ? (int) $mid : null,
            is_numeric($type) ? (int) $type : null,
            $this->page(),
            $this->limit(),
        );
        $data['mid']  = is_numeric($mid) ? (int) $mid : 0;
        $data['type'] = is_numeric($type) ? (int) $type : 0;

        return ThemeRenderer::render($this->app, 'user/ulog', $data);
    }

    /**
     * `index.php/user/ulog_del`：删除本人访问记录，未登录跳登录页（v10 构造函数同样跳转）。
     * 业务在 {@see LegacyUserService::indexUlogDel()}。
     */
    public function ulogDel(): Response
    {
        $guard = $this->requireWriteLogin();
        if ($guard instanceof Response) {
            return $guard;
        }

        return json($this->legacyUserService->indexUlogDel($guard, (array) $this->request->param()));
    }

    /** `GET /user/portrait`：头像页；`user.portrait_status` 关闭时不渲上传入口（上传接口同样拒绝）。 */
    public function portrait(): Response
    {
        $guard = $this->requireLogin();
        if ($guard instanceof Response) {
            return $guard;
        }

        /** @var User $user */
        $user = $guard;

        $data                    = $this->baseEnvelope();
        $data['user']            = ['id' => $user->id, 'name' => $user->name] + $this->profileService->summary($user);
        $data['portrait_status'] = (bool) $this->configService->get('user')['portrait_status'];

        return ThemeRenderer::render($this->app, 'user/portrait', $data);
    }

    private function page(): int
    {
        return max(1, (int) $this->request->get('page', 1));
    }

    private function limit(): int
    {
        return min(self::MAX_LIMIT, max(self::MIN_LIMIT, (int) $this->request->get('limit', self::MIN_LIMIT)));
    }
}
