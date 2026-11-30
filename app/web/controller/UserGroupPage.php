<?php

declare(strict_types=1);

namespace app\web\controller;

use app\common\model\User;
use app\common\service\ConfigService;
use app\common\service\trade\GroupUpgradeService;
use app\common\service\TypeService;
use app\common\service\UserAccessService;
use app\common\service\UserAuthService;
use app\common\service\UserProfileService;
use app\common\util\ThemeRenderer;
use think\App;
use think\Response;

/**
 * 前台会员中心「会员组权限」「会员权益」「升级会员」三个页面（阶段 19
 * 「运维支撑与合规收尾」计划任务包 19U「前台会员中心」，对齐总表 P1-1，
 * v10 事实：`User::popedom()`/`benefits()`/`upgrade()`）。
 *
 * `benefits()` 文案区块仍无业务聚合；英雄区需区分 VIP / 普通会员，
 * 因此注入与资料页同源的 `user` 摘要（`UserProfileService::summary()`）。
 */
final class UserGroupPage extends MemberPageController
{
    /** 每类内容支持的最高动作序号（1=list 2=detail 3=play 4=down 5=trysee），同 v10 `popedom()` 的 `$max_a` 判定。 */
    private const MAX_ACTION_BY_MID = [
        1  => 5, // 影片：list/detail/play/down/trysee 全支持
        2  => 3, // 文章：list/detail/play（无 down/trysee 概念，同 v10 mid∈[2,12] 分支）
        12 => 3, // 漫画：同上
    ];

    private const ACTIONS = ['list', 'detail', 'play', 'down', 'trysee'];

    public function __construct(
        App $app,
        UserAuthService $userAuthService,
        ConfigService $configService,
        private readonly TypeService $typeService,
        private readonly UserAccessService $userAccessService,
        private readonly GroupUpgradeService $groupUpgradeService,
        private readonly UserProfileService $profileService,
    ) {
        parent::__construct($app, $userAuthService, $configService);
    }

    /**
     * `GET /user/popedom`：分类树 + 当前会员对每个分类各动作的放行结果
     * （逐个调用 `UserAccessService::groupAllows()`，与内容页判断权限的
     * 会员组依据完全同源，不重新实现一套判定；不看会员系统总开关，照 v10
     * `User::popedom()`，）。
     */
    public function popedom(): Response
    {
        $guard = $this->requireLogin();
        if ($guard instanceof Response) {
            return $guard;
        }

        /** @var User $user */
        $user = $guard;

        $lang = (string) $this->configService->get('lang')['default'];
        $tree = $this->typeService->publicTree(null, $lang);

        foreach ($tree as &$topType) {
            $topType['popedom'] = $this->popedomFor($user->id, (int) $topType['id'], (int) $topType['mid']);
            foreach ($topType['children'] as &$childType) {
                $childType['popedom'] = $this->popedomFor($user->id, (int) $childType['id'], (int) $childType['mid']);
            }
            unset($childType);
        }
        unset($topType);

        $data          = $this->baseEnvelope();
        $data['types'] = $tree;

        return ThemeRenderer::render($this->app, 'user/popedom', $data);
    }

    /**
     * `GET /user/benefits`：会员权益说明页。文案区块仍无业务聚合，
     */
    public function benefits(): Response
    {
        $guard = $this->requireLogin();
        if ($guard instanceof Response) {
            return $guard;
        }

        /** @var User $user */
        $user = $guard;

        $data         = $this->baseEnvelope();
        $data['user'] = array_merge([
            'id'        => $user->id,
            'name'      => $user->name,
            'nick_name' => $user->nick_name,
            'email'     => $user->email,
            'phone'     => $user->phone,
        ], $this->profileService->summary($user));

        return ThemeRenderer::render($this->app, 'user/benefits', $data);
    }

    /**
     * `GET /user/upgrade`：可购买的付费会员组（`id>2`，排除游客/默认会员），
     * 定价与 `GroupUpgradeService::listPurchasableGroupPricing()` /
     * `POST /api/trade/groups/upgrade` 同源；实际升级仍走该 POST。
     */
    public function upgrade(): Response
    {
        // ：游客可进（v10 `guestAllowedGetActions` 含 `upgrade`），先看套餐；开通时由 trade-upgrade-api.js 引导登录
        $data           = $this->baseEnvelope();
        $data['groups'] = $this->upgradeGroups();

        return ThemeRenderer::render($this->app, 'user/upgrade', $data);
    }

    /**
     * `index.php/user/ajax_upgrade`：权限门「升级会员」弹窗用的套餐片段，游客可进；
     * 响应体是渲染结果的 JSON 字符串（v10 `return json($html)`）。主题没有 `user/ajax_upgrade` 时 404。
     */
    public function ajaxUpgrade(): Response
    {
        $data           = $this->baseEnvelope();
        $data['groups'] = $this->upgradeGroups();
        $user           = $this->userAuthService->resolvePageUser($this->request);
        if ($user !== null) {
            $data['user'] = ['id' => $user->id, 'name' => $user->name];
        }

        return json((string) ThemeRenderer::render($this->app, 'user/ajax_upgrade', $data, true)->getContent());
    }

    /**
     * 可购买的付费会员组，`/user/upgrade` 与 `ajax_upgrade` 共用。
     *
     * @return array<int, array<string, mixed>>
     */
    private function upgradeGroups(): array
    {
        return array_map(static function (array $g): array {
            $month = (int) ($g['prices']['month']['points'] ?? 0);
            // ：price 按页面语言取文案（会员页不带语言前缀，进程语言就是 LangResolver 定下的语言）

            return [
                'id'           => $g['group_id'],
                'name'         => $g['group_name'],
                'group_id'     => $g['group_id'],
                'group_name'   => $g['group_name'],
                'points_day'   => (int) ($g['prices']['day']['points'] ?? 0),
                'points_week'  => (int) ($g['prices']['week']['points'] ?? 0),
                'points_month' => $month,
                'points_year'  => (int) ($g['prices']['year']['points'] ?? 0),
                'price'        => $month > 0 ? (string) lang('web.group_price_month', ['n' => $month]) : (string) lang('web.group_price_free'),
                'prices'       => $g['prices'],
            ];
        }, $this->groupUpgradeService->listPurchasableGroupPricing());
    }

    /**
     * @return array<string, bool>
     */
    private function popedomFor(int $userId, int $typeId, int $mid): array
    {
        $maxAction = self::MAX_ACTION_BY_MID[$mid] ?? 2;

        $result = [];
        foreach (self::ACTIONS as $index => $action) {
            if ($index + 1 > $maxAction) {
                break;
            }
            $result[$action] = $this->userAccessService->groupAllows($userId, $typeId, $action);
        }

        return $result;
    }
}
