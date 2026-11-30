<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\social\CommentService;
use app\common\service\user\LegacyUserPortrait;
use app\common\util\ClientIp;
use app\common\util\GbookText;
use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\facade\Db;
use think\Response;

/**
 * v10 `api.php/comment/<action>` 兼容层（阶段 19L「v10 旧入口兼容」计划批次六，
 * G2 互动社交，设计文档第 16 节新增控制器）：v10 `application/api/controller/
 * Comment.php`，`mac_comment` 表。五个公开动作 `index`/`get_list`/`submit`/
 * `report`/`digg`，逐列映射见 {@see LegacyContentRows::COLUMNS}['comment']。
 * 业务落库/去重/校验复用既有 {@see CommentService}
 * （`app/common/service/social/CommentService.php`），本类只做「v10 参数形状
 * ↔ v11 Service 调用」与「v11 异常 ↔ v10 错误码/文案」两层转换。
 *
 * **偏离表（D37 起，均已按作者 2026-10-08 裁定处理；D35/D36 已在
 * {@see LegacyGbookApiService} 登记）**：
 *
 * - **D37（已改回 v10，作者 2026-10-08 裁定，）**：v10 `commentRowForApi()` 用
 *   `mac_get_user_portrait($uid)`，游客/无头像时回退到默认头像图；本类用
 *   {@see LegacyUserPortrait::forUserIds()} 批量取头像，同样回退 v10 默认图。
 * - **D38（已改回 v10，任务包 PS）**：写入 `htmlentities` + `mac_filter_xss`（{@see CommentService}，
 *   与留言板共用 {@see GbookText}），输出按 v10 `commentRowForApi()`（:114）
 *   `mac_em_replace(mac_restore_htmlfilter($raw))`：先还原一层实体、再把 `[em:N]` 转
 *   `<img>`（{@see GbookText::emReplace()}）。
 * - **D39（已改回 v10，任务包 P1）**：v10 `digg()` 累加计数、用 30 秒
 *   Cookie 挡重复；现由 {@see ContentVoteService::digg()} 默认累加，
 *   同身份同评论 30 秒窗口内再次提交返回 `1002 您已参与过了！`，过窗口
 *   后可再次累加。
 * - **D40**：`CommentDisabled`/`CommentVoteWindowClosed`/
 *   `CommentParentInvalid` 三个 v11 专属异常（对应"评论总开关关闭"/"顶踩
 *   时间窗关闭"/"回复的父评论不存在或已是二级回复"）在 v10 里没有对应
 *   错误码，本类各自分配全新数字码（`submit`：1007/1008；`digg`：
 *   1003/1004），不复用任何 v10 既有码位的语义。
 * - **D41（已改回 v10，任务包 P1）**：v10 `digg()` 的 30 秒 Cookie 去重
 *   （`comment-digg-<id>`）由 Service 里的 30 秒窗口承担，兼容层不再另
 *   叠一层 Cookie。
 * - **D42（已改回 v10，任务包 P1）**：`digg()` 目标评论不存在时照 v10
 *   `$info['comment_up']??0`：不报错，回显 `{up:0,down:0}`，不写任何计数。
 * - **D43（已改回 v10，任务包 P2a）**：`report()` 对不存在或未审核的评论照 v10
 *   `setInc('comment_report')` 空操作、仍返回 `{code:1,msg:'ok'}`；去重是按 (身份, 评论 id)
 *   的 86400 秒窗口（{@see CommentService::report()}，v10 `comment-report-<id>` Cookie 的
 *   无状态等价物），命中回 `1002 您已参与过了！`。
 */
final class LegacyCommentApiService extends AbstractLegacyApiService
{
    /** v10 `lang('index/haved')`。 */
    private const MSG_HAVED = 'index/haved';

    /** v10 `Comment::submit()` 的 `comment_mid` 白名单，同 {@see CommentService::MID_LIST}。 */
    private const SUBMIT_ALLOWED_MID = ['1', '2', '3', '8', '9', '11', '12'];

    /**
     * v10 `application/api/validate/Comment.php`。`offset` 原始规则是
     * `number|egt:0`；{@see LegacyTp5Validator} 只实现 `require`/`number`/
     * `between`/`max`/`in` 五种规则，没有 `egt`，改写成语义等价的
     * `between:0,<PHP_INT_MAX>`（同 `rid` 同一写法：字面量上限值，
     * 校验结果与原规则逐值一致，不是口径偏离）。
     */
    private const RULES = [
        'offset'  => 'number|between:0,9223372036854775807',
        'limit'   => 'number|between:1,100',
        'rid'     => 'number|between:1,9223372036854775807',
        'mid'     => 'number|between:1,99',
        'orderby' => 'in:time,up,down,id',
    ];

    private const SCENE_LIST = ['offset', 'limit', 'rid', 'mid', 'orderby'];

    public function __construct(
        LegacyApiSupport $support,
        private readonly LegacyContentRows $rows,
        private readonly CommentService $commentService,
    ) {
        parent::__construct($support);
    }

    protected function dispatch(string $action, Request $request): ?Response
    {
        return match ($action) {
            'index'    => self::emptyIndex(),
            'get_list' => $this->getList($request),
            'submit'   => $this->submit($request),
            'report'   => $this->report($request),
            'digg'     => $this->digg($request),
            default    => null,
        };
    }

    /**
     * v10 `Comment::get_list()`：`rid`/`mid` 精确匹配（缺省视为 0，v10
     * `array_merge` 只给 `offset`/`limit`/`orderby` 默认值，`rid`/`mid`
     * 缺省时 `(int)null` 落到 0，同一套语义）；顶层评论固定
     * `comment_pid=0`/`comment_status=1`；`orderby` 拼 `comment_` 前缀映射，
     * 默认 `comment_time DESC` 外加 `comment_id DESC` 兜底；每条顶层行下
     * 再按同一排序取 `sub`（一级回复，`comment_pid=<顶层id>`）。响应信封
     * 是 v10 独有的 `page`/`pagecount` 形状（非 Gbook/Link 的
     * `offset/limit/total/rows`），字段与公式逐一照抄
     * `Comment::get_list()`。
     */
    private function getList(Request $request): Response
    {
        $params = self::params($request);
        if (($fail = self::validate(self::RULES, self::SCENE_LIST, $params)) !== null) {
            return $fail;
        }

        $offset = self::intParam($params, 'offset', 0);
        $limit  = self::intParam($params, 'limit', 20);
        $rid    = self::intParam($params, 'rid', 0);
        $mid    = self::intParam($params, 'mid', 0);

        $orderbyKey = self::strParam($params, 'orderby', 'time');
        if (!in_array($orderbyKey, ['time', 'up', 'down', 'id'], true)) {
            $orderbyKey = 'time';
        }
        $column = LegacyContentRows::column('comment', 'comment_' . $orderbyKey) ?? 'created_at';

        $where = ['status' => 1, 'pid' => 0, 'rid' => $rid, 'mid' => $mid];
        $query = LegacyContentFilter::table('comment')->where($where);

        $total = (clone $query)->count();
        $list  = [];
        if ($total > 0) {
            $query->order($column, 'desc');
            if ($column !== 'id') {
                $query->order('id', 'desc');
            }
            $rows = $query->limit(max(0, $offset), max(1, $limit))->select()->toArray();
            $list = $this->decorateRows($rows, false);

            foreach ($list as $k => $row) {
                $subQuery = LegacyContentFilter::table('comment')
                    ->where(['pid' => $row['comment_id'], 'status' => 1])
                    ->order($column, 'desc');
                if ($column !== 'id') {
                    $subQuery->order('id', 'desc');
                }
                $subRows         = $subQuery->select()->toArray();
                $list[$k]['sub'] = $this->decorateRows($subRows, true);
            }
        }

        $page      = $limit > 0 ? (int) floor($offset / $limit) + 1 : 1;
        $pagecount = $limit > 0 ? (int) ceil($total / $limit) : 0;

        return LegacyApiEnvelope::raw([
            'code' => 1,
            'msg'  => LegacyLang::t('obtain_ok'),
            'info' => [
                'offset'    => $offset,
                'limit'     => $limit,
                'total'     => $total,
                'page'      => $page,
                'pagecount' => $pagecount,
                'rows'      => $list,
            ],
        ]);
    }

    /**
     * v10 `commentRowForApi()`：批量映射 v10 列（{@see LegacyContentRows}），
     * 批量查头像（D37：无头像回退 v10 默认图），追加 `comment_time_iso`/
     * `comment_time_title`/`comment_time_label` 三个时间展示字段——
     * `comment_time_label` 是顶层行与一级回复行唯一的格式差异（回复用
     * `H:i`，顶层用 `Y-m-d H:i:s`，同 `comment_time_title`）。`comment_content` 按 v10
     * `mac_em_replace(mac_restore_htmlfilter())` 输出（D38）。
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<string, mixed>>
     */
    private function decorateRows(array $rows, bool $isReply): array
    {
        if ($rows === []) {
            return [];
        }

        $decorated = $this->rows->rows('comment', $rows, ['*']);

        $portraits = LegacyUserPortrait::forUserIds(array_column($decorated, 'user_id'));

        foreach ($decorated as $k => $row) {
            $uid                                 = (int) $row['user_id'];
            $decorated[$k]['user_portrait']      = $portraits[$uid];
            $decorated[$k]['comment_content']    = GbookText::emReplace(GbookText::restore((string) $row['comment_content']));
            $ts                                  = (int) $row['comment_time'];
            $decorated[$k]['comment_time_iso']   = $ts > 0 ? date('c', $ts) : '';
            $decorated[$k]['comment_time_title'] = $ts > 0 ? date('Y-m-d H:i:s', $ts) : '';
            $decorated[$k]['comment_time_label'] = $ts > 0
                ? ($isReply ? date('H:i', $ts) : date('Y-m-d H:i:s', $ts))
                : '';
        }

        return $decorated;
    }

    /**
     * v10 `Comment::submit()`：`comment_mid` 白名单校验（不在名单内 →
     * 1006「模型mid错误」）在最前面；内容为空 → 1004；鉴权/限流/敏感词/
     * 二级回复合法性均委托 {@see CommentService::create()}，按其抛出的
     * {@see ApiException} 映射回 v10 错误码与文案；`comment_pid` 原样转发为
     * `pid`；成功即 v10 `Comment::saveData()` 成功文案「保存成功!」。
     */
    private function submit(Request $request): Response
    {
        $params = self::normalizeIndexSaveDataParams(self::params($request));
        $cmid   = self::strParam($params, 'comment_mid', '');
        if (!in_array($cmid, self::SUBMIT_ALLOWED_MID, true)) {
            return LegacyApiEnvelope::fail(1006, LegacyLang::t('index/mid_err'));
        }

        $content = self::strParam($params, 'comment_content', '');
        if ($content === '') {
            return LegacyApiEnvelope::fail(1004, LegacyLang::t('index/require_content'));
        }

        $user = $this->support->currentUser($request);
        $data = [
            'mid'     => self::intParam($params, 'comment_mid', 0),
            'rid'     => self::intParam($params, 'comment_rid', 0),
            'pid'     => self::intParam($params, 'comment_pid', 0),
            'content' => $content,
        ];
        $captchaId   = trim((string) ($params['captcha_id'] ?? ''));
        $captchaCode = trim((string) ($params['captcha_code'] ?? ($params['verify'] ?? '')));
        if ($captchaId !== '' || $captchaCode !== '') {
            $data['captcha_id']   = $captchaId;
            $data['captcha_code'] = $captchaCode;
        }
        // U6：v10 `trim($param['comment_name'] ?? 游客)`——只有请求里没有该字段才缺省。
        if (isset($params['comment_name'])) {
            $data['name'] = self::strParam($params, 'comment_name', '');
        }

        try {
            // v10 `api/controller/Comment.php` 的 submit 不查 `black_keyword_list`（只有 index 入口查），。
            $this->commentService->create($user, ClientIp::resolve($request), $data, false);
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::Unauthenticated                                 => LegacyApiEnvelope::fail(1003, LegacyLang::t('index/require_login')),
                ErrorCode::TooManyRequests                                 => LegacyApiEnvelope::fail(1005, LegacyLang::t('frequently')),
                ErrorCode::ValidationFailed, ErrorCode::WordFilterRejected => LegacyApiEnvelope::fail(1004, LegacyLang::t('index/require_content')),
                ErrorCode::CommentParentInvalid                            => LegacyApiEnvelope::fail(1007, LegacyLang::t('legacy/parent_comment_not_found')),
                ErrorCode::CommentDisabled                                 => LegacyApiEnvelope::fail(1008, LegacyLang::t('legacy/comment_closed')),
                default                                                    => LegacyApiEnvelope::fail(1002, LegacyLang::t('save_err')),
            };
        }

        return LegacyApiEnvelope::ok(null, LegacyLang::t('save_ok'));
    }

    /**
     * v10 `Comment::report()`：`id<1` → 1001；86400 秒去重与举报计数委托
     * {@see CommentService::report()}（D43：不存在/未审核的评论照 v10 静默成功）；
     * 成功即 v10 原始 `{code:1,msg:'ok'}`。
     */
    private function report(Request $request): Response
    {
        $params = self::params($request);
        $id     = self::intParam($params, 'id', 0);
        if ($id < 1) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        try {
            $this->commentService->report($id, ClientIp::resolve($request), $this->support->identity($request));
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::TooManyRequests => LegacyApiEnvelope::fail(1002, LegacyLang::t(self::MSG_HAVED)),
                ErrorCode::CommentDisabled => LegacyApiEnvelope::fail(1003, LegacyLang::t('legacy/comment_closed')),
                default                    => LegacyApiEnvelope::fail(1002, LegacyLang::t(self::MSG_HAVED)),
            };
        }

        return LegacyApiEnvelope::ok(null, 'ok');
    }

    /**
     * v10 `Comment::digg()`：`id<1` → 1001；`type` 非 `up`/`down` 时只
     * 查询、不投票（v10 同一行为）；目标评论不存在时回显默认值 0，不报错
     * （D42）；投票委托 {@see CommentService::vote()}（内部即
     * {@see ContentVoteService::digg()}，默认累加 + 30 秒窗口，D39/D41）；
     * 回显 = 落库快照 + 本次实际生效的增量，不编造票数（同
     * {@see LegacyContentInteraction::digg()} 的既有口径）。
     */
    private function digg(Request $request): Response
    {
        $params = self::params($request);
        $id     = self::intParam($params, 'id', 0);
        if ($id < 1) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        $row = Db::name('comment')->where('id', $id)->field(['up', 'down'])->find() ?? ['up' => 0, 'down' => 0];

        $type  = self::strParam($params, 'type', '');
        $delta = ['up' => 0, 'down' => 0];
        if ($type === 'up' || $type === 'down') {
            try {
                $delta = $this->commentService->vote($id, $type, $this->support->currentUser($request), $this->support->identity($request));
            } catch (ApiException $e) {
                return match ($e->code()) {
                    ErrorCode::CommentDisabled         => LegacyApiEnvelope::fail(1003, LegacyLang::t('legacy/comment_closed')),
                    ErrorCode::CommentVoteWindowClosed => LegacyApiEnvelope::fail(1004, LegacyLang::t('legacy/vote_out_of_time')),
                    ErrorCode::TooManyRequests         => LegacyApiEnvelope::fail(1002, LegacyLang::t(self::MSG_HAVED)),
                    default                            => LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err')),
                };
            }
        }

        return LegacyApiEnvelope::dataEnvelope(1, 'ok', [
            'up'   => (int) $row['up']   + $delta['up'],
            'down' => (int) $row['down'] + $delta['down'],
        ]);
    }

    /**
     * v10 `index\Comment::saveData()` 参数别名：`mid`/`rid`、模块字符串 mid。
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private static function normalizeIndexSaveDataParams(array $params): array
    {
        if (self::paramEmpty($params['comment_mid'] ?? null) && !self::paramEmpty($params['mid'] ?? null)) {
            $params['comment_mid'] = $params['mid'];
        }
        if (self::paramEmpty($params['comment_rid'] ?? null) && !self::paramEmpty($params['rid'] ?? null)) {
            $params['comment_rid'] = $params['rid'];
        }

        $cmid = $params['comment_mid'] ?? '';
        if ($cmid !== '' && !is_numeric($cmid)) {
            $midMap = [
                'vod'     => '1',
                'art'     => '2',
                'topic'   => '3',
                'actor'   => '8',
                'role'    => '9',
                'website' => '11',
                'manga'   => '12',
            ];
            $key = strtolower(trim((string) $cmid));
            if (isset($midMap[$key])) {
                $params['comment_mid'] = $midMap[$key];
            }
        }

        if (isset($params['comment_mid']) && (string) $params['comment_mid'] === '4'
                                          && isset($params['mid']) && in_array((string) $params['mid'], self::SUBMIT_ALLOWED_MID, true)) {
            $params['comment_mid'] = (string) $params['mid'];
        }

        return $params;
    }

    private static function paramEmpty(mixed $value): bool
    {
        return $value === null || $value === '' || $value === 0 || $value === '0';
    }
}
