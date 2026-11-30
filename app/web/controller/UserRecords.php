<?php

declare(strict_types=1);

namespace app\web\controller;

use app\common\model\User;
use app\common\service\ConfigService;
use app\common\service\UserAuthService;
use app\common\service\UserRecordMemberTwigService;
use app\common\service\UserRecordService;
use app\common\util\ThemeRenderer;
use think\App;
use think\Response;

/**
 * 前台会员中心「我的收藏」「播放历史」「下载历史」（阶段 19「运维支撑与
 * 合规收尾」计划任务包 19U「前台会员中心」，对齐总表 P1-1 + P2-14，
 * v10 事实：`User::favs()`/`plays()`/`downs()`）。均只读聚合
 * `UserRecordService::list()`，不重复实现分页/查询逻辑。
 *
 * `mid` 查询参数按 v10 同款白名单透传（`favs`/`plays` 支持按模块筛选，
 * `downs` 不支持——v10 `downs()` 恒 `ulog_mid=1`，下载历史目前只有影片
 * 一种来源，见 `Down::show()`/`UserRecordService::recordDownload()`）。
 */
final class UserRecords extends MemberPageController
{
    private const DEFAULT_PER_PAGE = 20;
    private const MAX_PER_PAGE     = 100;

    /** v10 记录页认的 `mid`（`in_array($param['mid'], [1, 2, 3, 8, 12])`）。 */
    private const LIST_MIDS = [1, 2, 3, 8, 12];

    private const MID_VOD = 1;

    public function __construct(
        App $app,
        UserAuthService $userAuthService,
        ConfigService $configService,
        private readonly UserRecordService $userRecordService,
        private readonly UserRecordMemberTwigService $memberTwigVars,
    ) {
        parent::__construct($app, $userAuthService, $configService);
    }

    /** `GET /user/favs`：收藏（`type=2`）。 */
    public function favs(): Response
    {
        return $this->list('user/favs', 2, allowMidFilter: true);
    }

    /** `GET /user/plays`：播放历史/续播（`type=4`）。 */
    public function plays(): Response
    {
        return $this->list('user/plays', 4, allowMidFilter: true);
    }

    /** `GET /user/downs`：下载历史（`type=5`，阶段 19U 新增数据能力）。 */
    public function downs(): Response
    {
        return $this->list('user/downs', 5, allowMidFilter: false);
    }

    private function list(string $template, int $type, bool $allowMidFilter): Response
    {
        if ($type === 4) {
            // ：观看记录游客可进（v10 `guestAllowedGetActions` 含 `plays`）：不查库，列表由 guest-play-history.js 读本机 `guest_play_history`
            $user = $this->optionalLogin();
            if ($user === null) {
                $mid  = (int) $this->request->get('mid', 0);
                $data = $this->baseEnvelope() + ['guest' => true, 'mid' => in_array($mid, self::LIST_MIDS, true) ? $mid : 0];

                return ThemeRenderer::render($this->app, $template, $data);
            }
        } else {
            $guard = $this->requireLogin();
            if ($guard instanceof Response) {
                return $guard;
            }
            $user = $guard;
        }

        // ：v10 `User::favs()/plays()/downs()`——`limit<20 → 20`；`mid` 只在 `[1,2,3,8,12]` 内才筛选，其它值（含 0）
        // 显示全部；`downs` 固定 `mid=1`。
        $mid   = (int) $this->request->get('mid', 0);
        $query = ['type' => $type, 'page' => $this->page(), 'per_page' => $this->perPage()];
        if (!$allowMidFilter) {
            $query['mid'] = self::MID_VOD;
        } elseif (in_array($mid, self::LIST_MIDS, true)) {
            $query['mid'] = $mid;
        }

        $data = $this->baseEnvelope();
        // ：kanju 收藏页改 Bearer API 拉取，SSR 只出空壳，避免 CDN 把个性化 HTML 串号。
        // 其它主题仍 SSR。
        if ($type === 2 && $this->isKanjuPack()) {
            $data['fav_api'] = true;
            $data['records'] = [
                'items'    => [],
                'total'    => 0,
                'page'     => $this->page(),
                'per_page' => $this->perPage(),
            ];
            $data['list'] = [];
            $data['mid']  = $query['mid'] ?? 0;

            return ThemeRenderer::render($this->app, $template, $data);
        }
        if ($type === 4) {
            // ：仅 kanju 主题的 HTML 走 Bearer API 空壳，避免 CDN 把个性化 HTML 串号；
            // 无主题 JSON 回退 / default 等其它主题仍保留 records/list 契约。
            $pack = (string) ($this->request->activeTemplatePack
                ?? ($this->configService->get('template')['active'] ?? ''));
            if ($pack === 'kanju') {
                $data['hist_api'] = true;
                $data['records']  = [
                    'items'    => [],
                    'total'    => 0,
                    'page'     => $this->page(),
                    'per_page' => $this->perPage(),
                ];
                $data['list'] = [];
                $data['mid']  = $query['mid'] ?? 0;

                return ThemeRenderer::render($this->app, $template, $data);
            }
        }
        if ($type === 4) {
            // ：播放记录页按片合并；非 kanju/无主题仍保留旧 SSR 契约。
            $data['records'] = $this->userRecordService->listPlayMerged(
                $user,
                isset($query['mid']) ? (int) $query['mid'] : null,
                $this->page(),
                $this->perPage(),
            );
        } else {
            $data['records'] = $this->userRecordService->list($user, $query);
        }
        $data['mid'] = $query['mid'] ?? 0;
        $data        = $this->memberTwigVars->mergeListTwigVars($this->request, $data, $data['records'], $template);

        return ThemeRenderer::render($this->app, $template, $data);
    }

    /** 同 Index::activeTemplatePack：PC/WAP 中间件优先，否则 template.active。 */
    private function isKanjuPack(): bool
    {
        $pack = $this->request->activeTemplatePack ?? (string) ($this->configService->get('template')['active'] ?? '');

        return ($pack !== '' ? $pack : 'default') === 'kanju';
    }

    private function page(): int
    {
        return max(1, (int) $this->request->get('page', 1));
    }

    private function perPage(): int
    {
        return min(self::MAX_PER_PAGE, max(self::DEFAULT_PER_PAGE, (int) $this->request->get('limit', self::DEFAULT_PER_PAGE)));
    }
}
