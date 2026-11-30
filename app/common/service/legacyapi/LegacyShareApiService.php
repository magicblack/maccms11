<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\social\ShareService;
use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\Response;

/**
 * v10 `api.php/share/<action>` 兼容层（阶段 19L「v10 旧入口兼容」计划批次六，
 * G2 互动社交，设计文档第 17.7 节新增控制器）：v10 源码 `application/api/
 * controller/Share.php` + `application/common/model/ShareLog.php`
 * （`mac_share_log` 表）。三个动作 `index`/`record`/`history`。落库、按天
 * 去重、`vod.share_count` 累加全部复用既有 {@see ShareService}（`app/
 * common/service/social/ShareService.php`）。`record` 需要的「v10 内容存在
 * 性校验」与 `history`（v11 原生 `ShareService` 之前没有的能力）新增在
 * {@see ShareService::legacyContentExists()}/`legacyHistoryForUser()`，均
 * **只给本兼容层用**，不接入原生 `POST /api/share`。
 *
 * **对派单原文的一处更正**：派单原文把 `record` 描述成「游客可访问」，与
 * v10 源码不符——v10 `Share::record()` 的第一步就是
 * `if (!$user_id) return json(['code'=>1010,'msg'=>lang('share/login_required')]);`，
 * 与 `follow`/`comment` 等其它写接口同款登录门禁。本类按 v10 源码实现（要求
 * 登录），不采信派单原文的「游客可访问」描述。
 *
 * **偏离表**：
 *
 * - **D54**（已改回 v10，P2c）：v10 `Share::record()` 有独立的 3 秒 `_rateCheck()`
 *   窗口限流（键 `share_rate_<uid>`）；{@see ShareService::store()} 的
 *   `config.share.timespan` 出厂值改为 3 秒（原 5 秒），窗口与 v10 一致，原生与本类
 *   共用。任务进度打点（U3）同样在 Service 内照 v10：分享成功（含当天重复分享）
 *   即触发 `share_vod`。
 * - **D54 附：v10 `_rateCheck()` 与本类参数校验的顺序差异**（非安全相关，
 *   实现者裁定）：v10 顺序是「登录 → CSRF → 限流 → 参数校验 → mid 白名单 →
 *   内容存在性 → 落库」，限流在参数校验之前；本类顺序是「登录 → CSRF →
 *   参数校验（1001）→ mid 白名单（1003）→ 内容存在性（1004）→ 委托
 *   `ShareService::store()`（其内部先校验更宽的 `MID_LIST` 再限流）」——与
 *   Follow 批次 D52 附带的既有先例（`follow_uid` 校验留在调用 Service 之前
 *   完成）同一处理方式：两种触发条件（参数不合法 / 限流命中）极少同时出现，
 *   未拆分改动落点。
 * - **D54 附：`_checkContentExists()` 的模块窄表**：v10 内容存在性校验的
 *   `table_map` 只覆盖 `vod`/`art`/`topic`/`actor`/`manga` 五个模块，比
 *   `share_log.mid` 列注释的 7 个模块窄（不含 `role`(9)/`website`(11)）——
 *   {@see ShareService::legacyContentExists()} 照抄这张窄表，`mid` 传 9/11
 *   一律判定为「内容不存在」（`1004`），逐字对应 v10 行为（v10 窄表本身
 *   也在 `record()` 更早的 mid 白名单校验 `[1,2,3,8,12]` 处就已经把 9/11
 *   挡在外面，`1003 参数错误`，`_checkContentExists()` 事实上永远不会拿到
 *   9/11 作为输入——本类同样先做 mid 白名单再做内容存在性，顺序一致）。
 * - **D54 附（已补齐）：Dynamics 动态流写入**：v10 `ShareLog::saveData()`
 *   分享成功后会额外写一条 `Dynamics::saveData()` 动态流记录（`try/catch`
 *   包裹，失败不影响分享本身）；v11 {@see ShareService::store()} 现已在
 *   同一处 `$affected > 0` 幂等判断内调用
 *   {@see \app\common\service\social\DynamicService::record()} 写一条
 *   `type='share'` 的 `dynamic` 行（经 Service 层写入，本兼容层不直接
 *   操作 `dynamic` 表），重复分享（去重命中）不重复写。
 *
 * `history` 分页信封与 v10 源码 `ShareLog::listData()` 一致：
 * `{code,msg:'数据列表',page,pagecount,limit,total,list}`，每行字段对应
 * v10 原始列名（`share_id`/`share_mid`/`share_rid`/`share_platform`/
 * `share_ip`/`share_day`/`share_time`）与装饰字段（`user_name`/
 * `user_portrait`，D37 沿用：无头像输出 v10 默认图）。
 */
final class LegacyShareApiService extends AbstractLegacyApiService
{
    /** v10 源码 `ShareLog::saveData()` 的 mid 白名单——窄于 v11 `share_log.mid` 列注释的 7 个模块。 */
    private const LEGACY_MID_LIST = [1, 2, 3, 8, 12];

    public function __construct(
        LegacyApiSupport $support,
        private readonly ShareService $shareService,
    ) {
        parent::__construct($support);
    }

    protected function dispatch(string $action, Request $request): ?Response
    {
        return match ($action) {
            'index'   => self::emptyIndex(),
            'record'  => $this->record($request),
            'history' => $this->history($request),
            default   => null,
        };
    }

    /**
     * v10 `Share::record()` → 模型 `saveData()`：登录（1010）→ CSRF →
     * `mid`/`rid`/`platform` 必填（1001）→ `platform` 长度 ≤ 30（v10
     * `ShareLog` 校验器 `share_platform.max:30`，同样落到 `1001 参数错误`）
     * → mid 白名单 `[1,2,3,8,12]`（1003，消息为通用 `参数错误`，**不是**
     * 限流用的「分享过于频繁」文案，两者共用 `1003` 但消息不同，逐字对应
     * v10 源码）→ 内容存在性（1004 `内容不存在`）→ 委托
     * {@see ShareService::store()}（限流命中 `TooManyRequests` 翻译成 v10
     * 原始 `1003 分享过于频繁，请稍后再试`，与 mid 白名单共用错误码、不同
     * 文案，两者互斥不会同时触发）。成功即 v10 原始
     * `{code:1,msg:'分享成功'}`（v10 按天去重命中时返回同一个成功信封，
     * 对调用方而言不可区分，本类同样不区分）。
     */
    private function record(Request $request): Response
    {
        $user = $this->support->currentUser($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(1010, LegacyLang::t('share/login_required'));
        }

        if (($csrfErr = LegacyCsrfGuard::check($request)) !== null) {
            return $csrfErr;
        }

        $params   = self::params($request);
        $mid      = self::intParam($params, 'mid', 0);
        $rid      = self::intParam($params, 'rid', 0);
        $platform = self::strParam($params, 'platform', '');

        if ($mid < 1 || $rid < 1 || $platform === '') {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }
        if (strlen($platform) > 30) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        if (!in_array($mid, self::LEGACY_MID_LIST, true)) {
            return LegacyApiEnvelope::fail(1003, LegacyLang::t('param_err'));
        }

        if (!$this->shareService->legacyContentExists($mid, $rid)) {
            return LegacyApiEnvelope::fail(1004, LegacyLang::t('share/content_not_found'));
        }

        try {
            $this->shareService->store($user, $request->ip(), [
                'mid'      => $mid,
                'rid'      => $rid,
                'platform' => $platform,
            ]);
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::TooManyRequests => LegacyApiEnvelope::fail(1003, LegacyLang::t('share/rate_limit')),
                default                    => LegacyApiEnvelope::fail(1005, LegacyLang::t('save_err')),
            };
        }

        return LegacyApiEnvelope::ok(null, LegacyLang::t('share/ok'));
    }

    /**
     * v10 `Share::history()` → 模型 `listData(['user_id'=>$user_id], ...)`：
     * 登录（1010，v11-missing 能力，见类文档），分页 `page`=
     * `max(1,intval(...))` 默认 1，`limit`=`min(100,max(1,intval(...)))`
     * 默认 20，委托 {@see ShareService::legacyHistoryForUser()}（只返回
     * 调用者自己的记录，不接受外部 `uid`/`user_id` 参数覆盖，同 v10 源码的
     * IDOR 防线）。
     */
    private function history(Request $request): Response
    {
        $user = $this->support->currentUser($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(1010, LegacyLang::t('share/login_required'));
        }

        $params = self::params($request);
        $page   = isset($params['page']) ? max(1, self::intParam($params, 'page', 1)) : 1;
        $limit  = isset($params['limit']) ? min(100, max(1, self::intParam($params, 'limit', 20))) : 20;

        $result = $this->shareService->legacyHistoryForUser($user->id, $page, $limit);

        $total = $result['total'];
        $limit = $result['limit'];

        return LegacyApiEnvelope::raw([
            'code'      => 1,
            'msg'       => LegacyLang::t('data_list'),
            'page'      => $result['page'],
            'pagecount' => (int) ceil($total / $limit),
            'limit'     => $limit,
            'total'     => $total,
            'list'      => $result['list'],
        ]);
    }
}
