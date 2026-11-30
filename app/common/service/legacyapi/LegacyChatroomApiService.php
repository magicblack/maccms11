<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\social\ChatroomService;
use app\common\service\social\ReportOutcome;
use app\common\service\user\LegacyUserPortrait;
use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\Response;

/**
 * v10 `api.php/chatroom/<action>` 兼容层（阶段 19L「v10 旧入口兼容」计划批次六，
 * G2 互动社交，设计文档第 17 节新增控制器）：v10 `application/api/controller/
 * Chatroom.php`，`mac_chatroom` 表。四个公开动作 `index`/`get_list`/`send`/
 * `report`。业务落库/限流/敏感词过滤复用既有 {@see ChatroomService}
 * （`app/common/service/social/ChatroomService.php`），本类只做「v10 参数形状
 * ↔ v11 Service 调用」与「v11 异常 ↔ v10 错误码/文案」两层转换。
 *
 * v10 `Chatroom.php` 控制器不做影片可用性校验（不同于 `Danmaku::send()`），
 * 本类同样不查 `vod` 表，与 v10 原始行为一致，非偏离。
 *
 * **开关默认值不算偏离**（同 Danmaku D45 既定口径，不重复分配号）：v10 聊天室
 * 功能没有总开关，也恒要求登录发送。v11 `config.chatroom.status`/
 * `config.chatroom.login` 默认值均为 `true`，与 v10 恒定行为逐值一致，只有
 * 管理员主动改动配置后才会出现 v10 没有的分支。
 *
 * **`get_list` 读取限频（U7，P2b 收进 Service）**：v10 `checkReadRate()` 对
 * `get_list` 做限频——登录用户按 `user_id` 2 秒一次，匿名用户按 IP 3 秒一次，
 * 命中时 `{code:1004,msg:'发送过于频繁，请稍后再试'}`（v10
 * `lang('chatroom/rate_limit')` 原文如此，本类逐字照抄）。限流逻辑只有一份、
 * 落在 {@see ChatroomService::pull()}（原生端点默认不限，`config.chatroom.
 * read_timespan` 可选打开；本类显式传 v10 的 2/3 秒窗口，行为与 v10 一致），
 * 本类不再自带限流实现。
 *
 * **偏离表（D44/D46/D48 沿用 Danmaku 既有编号，同一类差异不重复分配；
 * D50/D51 为聊天室新增）**：
 *
 * - **D44**（ 订正：已由 17D `IpAccessGuard` 承担，不复刻，与 Danmaku
 *   同一登记，不重复分配号）：v10 `_preSendCheck()`（黑名单 IP 检查）与
 *   `Danmaku::send()` 共享同一套 `config('blacks')['black_ip_list']` 机制，
 *   但在 v10 里被全局行为 `IpBlock` 抢先而不可达。v11 被封 IP 在
 *   `IpAccessGuard` 全局中间件处就 403 `ip_blocked`，到不了本类，所以本类
 *   不另加判断。
 * - **D46**（已改回 v10，P2b，与 Danmaku 同一处理）：v10 `report()` 用 24 小时
 *   Cache 做「同一用户对同一条消息只能举报一次」去重，命中回 `{code:1,msg:'您已
 *   举报过该消息'}`；{@see ChatroomService::report()} 现照此实现（原生与本类共用），
 *   v11 原有的同 IP 窗口限流降为可选配置（`config.chatroom.report_max` 出厂 0）。
 * - **D48**（已改回 v10，P2b）：v10 区分「消息不存在」（1002）与「该消息已被处理，
 *   无需再举报」（1003）；Service 返回 {@see ReportOutcome::Closed}，本类映射 1003；
 *   原生端点两种情形仍同为 404。
 * - **D50**（已随 P2b 收进 Service）：v10 `Chatroom::report()` 要求登录（未登录
 *   `1010 请先登录`）；{@see ChatroomService::report()} 现接收 `?User`、未登录抛
 *   `unauthenticated`（原生端点同样要求登录）。本类仍先做登录判断以返回 v10 的
 *   `1010`，两处结论一致。
 * - **D51**（已改回 v10，作者 2026-10-08 裁定，）：v10 `getNewMessages()` 每行附带
 *   `user_portrait`（`mac_get_user_portrait($user_id)`，`common/model/Chatroom.php:101`）；
 *   本类 `get_list` 用 {@see LegacyUserPortrait::forUserIds()} 一次批量查出头像补上，
 *   无头像输出 v10 默认图。v10 `:177` 的 `user_portrait` 在 `social_broadcast` 钩子载荷里，
 *   不是 `send` 的 HTTP 回显（v10 `send` 成功只回 `{code:1,msg:'保存成功'}`，本类相同）。
 * - **`ErrorCode::ValidationFailed` 分支**（`send()`）：
 *   {@see ChatroomService::send()} 在游客名不合法或内容超过
 *   `config.chatroom.max_length` 时抛出该异常；本类 `send()` 在调用该方法
 *   前已经用 `$this->support->currentUser($request) === null` 强制要求
 *   登录（同 v10 恒定行为），因此走到这里的 `$user` 必然非空，游客名分支
 *   在本兼容层下不可达，实际能触发的只有内容超长这一支（同 Danmaku 既定
 *   推理，不重复展开）。本类分配未被 v10 占用的字面量码 1008，文案
 *   `参数错误`。
 * - **`ErrorCode::ChatroomMuted` 分支**（`send()`）：v11 新增的禁言能力，
 *   v10 无等价概念、无原始 code/文案可抄。本类分配未被 v10 占用的字面量码
 *   1006，文案 `您已被禁言`。
 */
final class LegacyChatroomApiService extends AbstractLegacyApiService
{
    /**
     * v10 `application/api/validate/Chatroom.php`。字段名对应 v10 lang 包
     * `validate/chatroom_vod_*`、`validate/chatroom_content_*`、
     * `validate/chatroom_id_*` 三组译文（`chat_id` 而非泛用的 `id`，避免与
     * `get_list` 场景的 `after_id` 混淆）。
     */
    private const RULES = [
        'vod_id'  => 'require|number',
        'content' => 'require|max:500',
        'chat_id' => 'require|number',
    ];

    /** v10 `application/lang/zh-cn.php` 的 `validate/chatroom_*` 译文，逐条照抄。 */
    private const MESSAGES = [
        'vod_id.require'  => 'validate/chatroom_vod_require',
        'vod_id.number'   => 'validate/chatroom_vod_number',
        'content.require' => 'chatroom/content_empty',
        'content.max'     => 'validate/chatroom_content_max',
        'chat_id.require' => 'validate/chatroom_id_require',
        'chat_id.number'  => 'validate/chatroom_id_number',
    ];

    /** v10 `get_list` 读取限流窗口（`api/Chatroom.php:47`）：登录用户 2 秒，匿名用户 3 秒。 */
    private const V10_READ_WINDOW_USER  = 2;
    private const V10_READ_WINDOW_GUEST = 3;

    private const SCENE_GET_LIST = ['vod_id'];
    private const SCENE_SEND     = ['vod_id', 'content'];
    private const SCENE_REPORT   = ['chat_id'];

    public function __construct(
        LegacyApiSupport $support,
        private readonly ChatroomService $chatroomService,
    ) {
        parent::__construct($support);
    }

    protected function dispatch(string $action, Request $request): ?Response
    {
        return match ($action) {
            'index'    => self::emptyIndex(),
            'get_list' => $this->getList($request),
            'send'     => $this->send($request),
            'report'   => $this->report($request),
            default    => null,
        };
    }

    /**
     * v10 `Chatroom::get_list()` → 模型 `getNewMessages()`：`vod_id` 精确
     * 匹配 + `status=1`，`after_id>0` 时按 `chat_id ASC` 增量拉取，否则按
     * `chat_id DESC` 拉最新一页再反转为升序（{@see ChatroomService::pull()}
     * 内部统一按 `id ASC` + `id > after_id` 实现，两种模式合并成一条查询，
     * 效果一致）。响应信封是 v10 独有的
     * `{code,msg,info:{rows,last_id,total}}`，`last_id` 是本页最后一行的
     * `chat_id`（无数据时为 0），供客户端下次轮询传入 `after_id`。读取限频见类文档（U7），每行带 `user_portrait`
     * （D51 已改回 v10）。
     */
    private function getList(Request $request): Response
    {
        $params = self::params($request);
        if (($fail = self::validate(self::RULES, self::SCENE_GET_LIST, $params, self::MESSAGES)) !== null) {
            return $fail;
        }

        $query = [
            'vod_id' => self::intParam($params, 'vod_id', 0),
        ];
        if (isset($params['after_id'])) {
            $query['after_id'] = self::intParam($params, 'after_id', 0);
        }
        if (isset($params['limit'])) {
            $query['limit'] = self::intParam($params, 'limit', 0);
        }

        // U7：v10 `get_list` 轮询限流（登录 2 秒 / 匿名 3 秒，`api/Chatroom.php:44-50`）
        // 的实现收在 {@see ChatroomService::pull()}，本类只传 v10 的窗口秒数。
        $windowSeconds = $this->support->currentUser($request) !== null ? self::V10_READ_WINDOW_USER : self::V10_READ_WINDOW_GUEST;

        try {
            $rows = $this->chatroomService->pull($query, $this->support->identity($request), $windowSeconds);
        } catch (ApiException $e) {
            if ($e->code() === ErrorCode::TooManyRequests) {
                return LegacyApiEnvelope::fail(1004, LegacyLang::t('chatroom/rate_limit'));
            }

            return LegacyApiEnvelope::fail(1002, LegacyLang::t('legacy/chatroom_closed'));
        }

        $portraits = LegacyUserPortrait::forUserIds(array_column($rows, 'user_id'));
        $list      = array_map(static function (array $row) use ($portraits): array {
            $time = strtotime((string) $row['created_at']) ?: 0;

            return [
                'chat_id'        => (int) $row['id'],
                'vod_id'         => (int) $row['vod_id'],
                'user_id'        => (int) $row['user_id'],
                'user_name'      => (string) $row['user_name'],
                'chat_content'   => (string) $row['content'],
                'chat_time'      => $time,
                'user_portrait'  => $portraits[(int) $row['user_id']],
                'chat_time_text' => date('H:i:s', $time),
            ];
        }, $rows);

        $lastId = $list === [] ? 0 : $list[count($list) - 1]['chat_id'];

        return LegacyApiEnvelope::raw([
            'code' => 1,
            'msg'  => 'ok',
            'info' => [
                'rows'    => $list,
                'last_id' => $lastId,
                'total'   => count($list),
            ],
        ]);
    }

    /**
     * v10 `Chatroom::send()`：先登录（1010），再校验参数（1001），再内容
     * 非空（1002），其余（敏感词过滤/内容长度上限/限流/`config.chatroom.
     * login`/`config.chatroom.status`）委托 {@see ChatroomService::send()}。
     * 不复刻 v10 `_preSendCheck()` 的 IP 黑名单层（D44：被封 IP 已在
     * `IpAccessGuard` 全局中间件处 403，到不了这里）。成功即
     * v10 原始 `{code:1,msg:'保存成功'}`（无数据负载，v10 model
     * `saveData()` 成功分支本就不带任何字段）。
     */
    private function send(Request $request): Response
    {
        $user = $this->support->currentUser($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(1010, LegacyLang::t('chatroom/login_required'));
        }

        $params = self::params($request);
        if (($fail = self::validate(self::RULES, self::SCENE_SEND, $params, self::MESSAGES)) !== null) {
            return $fail;
        }

        $content = self::strParam($params, 'content', '');
        if ($content === '') {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('chatroom/content_empty'));
        }

        $data = [
            'vod_id'  => self::intParam($params, 'vod_id', 0),
            'content' => $content,
        ];

        try {
            $this->chatroomService->send($user, $request->ip(), $this->support->identity($request), $data);
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::Unauthenticated    => LegacyApiEnvelope::fail(1010, LegacyLang::t('chatroom/login_required')),
                ErrorCode::ChatroomMuted      => LegacyApiEnvelope::fail(1006, LegacyLang::t('legacy/chatroom_muted')),
                ErrorCode::TooManyRequests    => LegacyApiEnvelope::fail(1003, LegacyLang::t('chatroom/rate_limit')),
                ErrorCode::WordFilterRejected => LegacyApiEnvelope::fail(1003, LegacyLang::t('content_contain_sensitive')),
                ErrorCode::ValidationFailed   => LegacyApiEnvelope::fail(1008, LegacyLang::t('param_err')),
                ErrorCode::ChatroomDisabled   => LegacyApiEnvelope::fail(1007, LegacyLang::t('legacy/chatroom_closed')),
                default                       => LegacyApiEnvelope::fail(1002, LegacyLang::t('save_err')),
            };
        }

        return LegacyApiEnvelope::ok(null, LegacyLang::t('save_ok'));
    }

    /**
     * v10 `Chatroom::report()`：先登录（1010，D50——v10 要求登录而
     * {@see ChatroomService::report()} 本身不做登录判断，本类手动复刻该
     * 门禁），再校验 `chat_id`（1001），存在性/举报计数委托
     * {@see ChatroomService::report()}（D46：`(用户, 消息 id)` 24 小时去重，重复
     * 回 `{code:1,msg:'您已举报过该消息'}`；D48：不存在 1002、`status!=1` 1003）；
     * 成功即 v10 原始 `{code:1,msg:'举报成功'}`。
     */
    private function report(Request $request): Response
    {
        $user = $this->support->currentUser($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(1010, LegacyLang::t('chatroom/login_required'));
        }

        $params = self::params($request);
        if (($fail = self::validate(self::RULES, self::SCENE_REPORT, $params, self::MESSAGES)) !== null) {
            return $fail;
        }

        $id = self::intParam($params, 'chat_id', 0);

        try {
            $outcome = $this->chatroomService->report($id, $user, $request->ip());
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::NotFound         => LegacyApiEnvelope::fail(1002, LegacyLang::t('chatroom/msg_not_found')),
                ErrorCode::TooManyRequests  => LegacyApiEnvelope::fail(1005, LegacyLang::t('follow/rate_limit')),
                ErrorCode::ChatroomDisabled => LegacyApiEnvelope::fail(1004, LegacyLang::t('legacy/chatroom_closed')),
                default                     => LegacyApiEnvelope::fail(1002, LegacyLang::t('chatroom/msg_not_found')),
            };
        }

        return match ($outcome) {
            ReportOutcome::Counted => LegacyApiEnvelope::ok(null, LegacyLang::t('chatroom/report_ok')),
            // v10 `already_reported`：`code=1` 与成功码相同，客户端只能靠文案区分，逐字照抄。
            ReportOutcome::Duplicate => LegacyApiEnvelope::ok(null, LegacyLang::t('chatroom/already_reported')),
            ReportOutcome::Closed    => LegacyApiEnvelope::fail(1003, LegacyLang::t('chatroom/disabled')),
        };
    }
}
