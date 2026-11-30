<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\social\GbookService;
use app\common\util\ClientIp;
use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\db\Query;
use think\Response;

/**
 * v10 `api.php/gbook/<action>` 兼容层（阶段 19L「v10 旧入口兼容」计划批次六，
 * G2 互动社交，设计文档第 16 节新增控制器）：v10 `application/api/controller/
 * Gbook.php`，`mac_gbook` 表。三个公开动作 `get_list`/`submit`/`report`，
 * 逐列映射见 {@see LegacyContentRows::COLUMNS}['gbook']。业务落库/去重/校验
 * 复用既有 {@see GbookService}（`app/common/service/social/GbookService.php`），
 * 本类只做「v10 参数形状 ↔ v11 Service 调用」与「v11 异常 ↔ v10 错误码/文案」
 * 两层转换。
 *
 * **偏离表 D35**（鉴权收紧，保留（作者 2026-10-08 裁定：安全例外））：v10 `Gbook::submit()`
 * 判断是否已登录只信任裸 `user_id` Cookie（`model('User')->checkLogin()`），
 * 任何人伪造该 Cookie 即可冒充任意会员发帖。v10 信任未签名 Cookie，可冒充
 * 任意会员；统一走 LegacyUserAuthResolver，与 Comment::submit 同口径；
 * 作者 2026-10-08 裁定保留（安全例外）。
 *
 * **D36（已改回 v10，任务包 P2a）**：`submit` 的 `gbook_timespan` 冷却窗口（v10
 * `api\Gbook::submit()` 固定 30 秒）与 `report` 的 `gbook-report-<id>` 窗口（86400
 * 秒）由 {@see GbookService} 按身份放在 Valkey 里承担（v11 无状态，Cookie 的等价物），
 * 命中回 `1005 请不要频繁操作` / `1002 您已参与过了！`。v10 `report()` 的
 * `setInc('gbook_up')` 目标列在 v10 库里不存在，必然报错，无可照搬的结果；v11 对不存在
 * 的 `id` 仍回 `1001 参数错误`。
 */
final class LegacyGbookApiService extends AbstractLegacyApiService
{
    /** v10 `api\Gbook::submit()` 的 `cookie('gbook_timespan', 't', 30)`。 */
    private const SUBMIT_WINDOW_SECONDS = 30;

    private const RULES = [
        'offset'     => 'number|between:0,9223372036854775807',
        'limit'      => 'number|between:1,500',
        'id'         => 'number|between:1,9223372036854775807',
        'rid'        => 'number|between:1,9223372036854775807',
        'user_id'    => 'number|between:1,9223372036854775807',
        'status'     => 'number|between:0,10',
        'name'       => 'max:20',
        'content'    => 'max:20',
        'orderby'    => 'in:id,time,reply_time',
        'time_start' => 'number|between:0,9223372036854775807',
        'time_end'   => 'number|between:0,9223372036854775807',
    ];

    private const SCENE_LIST = ['offset', 'limit', 'id', 'rid', 'user_id', 'status', 'name', 'orderby'];

    public function __construct(
        LegacyApiSupport $support,
        private readonly LegacyContentRows $rows,
        private readonly GbookService $gbookService,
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
            default    => null,
        };
    }

    /**
     * v10 `Gbook::get_list()`：`id`/`rid`/`status` 精确匹配，`user_id`
     * 精确匹配（无 `gbook_` 前缀，即 v11 物理列名本身），`name`/`content`
     * 模糊（`content` 不在 v10 校验场景 `get_list` 里，未受规则约束但仍参与
     * 过滤，同 Link 的 offset/limit 先例），时间范围见 {@see self::timeRange()}
     * （严格边界，与 Link 的闭区间不同），默认 `gbook_time DESC`（v11
     * `created_at`），`orderby` 拼 `gbook_` 前缀后映射；不做输出转义
     * （v10 `Gbook::get_list()` 从未对输出行做 `htmlspecialchars()`）。
     *
     * 偏离：固定只列 `status=1`；v10 不加这一条时，开启审核后待审 /
     * 已屏蔽的留言仍可由游客经旧入口读到，审核对游客失效。
     */
    private function getList(Request $request): Response
    {
        $params = self::params($request);
        if (($fail = self::validate(self::RULES, self::SCENE_LIST, $params)) !== null) {
            return $fail;
        }

        $offset = self::intParam($params, 'offset', 0);
        $limit  = self::intParam($params, 'limit', 20);

        // ：只对外列出已审核的留言（同原生列表与 v10 兼容标签）。`status` 参数照旧参与过滤，
        // 取 1 以外的值时与这一条叠加为空集，待审 / 已屏蔽的留言不会经旧入口公开。
        $query = LegacyContentFilter::table('gbook')->where('status', 1);

        if (isset($params['id'])) {
            $query->where('id', self::intParam($params, 'id', 0));
        }
        if (isset($params['rid'])) {
            $query->where('rid', self::intParam($params, 'rid', 0));
        }
        if (isset($params['user_id'])) {
            $query->where('user_id', self::intParam($params, 'user_id', 0));
        }
        if (isset($params['status'])) {
            $query->where('status', self::intParam($params, 'status', 0));
        }
        if (self::hasText($params, 'name')) {
            $query->whereLike('name', '%' . LegacyApiSupport::formatSqlString($params['name']) . '%');
        }
        if (self::hasText($params, 'content')) {
            $query->whereLike('content', '%' . LegacyApiSupport::formatSqlString($params['content']) . '%');
        }
        $this->timeRange($query, $params);

        $total = (clone $query)->count();
        $list  = [];
        if ($total > 0) {
            $orderby = self::strParam($params, 'orderby');
            $column  = $orderby !== '' ? (LegacyContentRows::column('gbook', 'gbook_' . $orderby) ?? 'created_at') : 'created_at';
            $query->order($column, 'desc');
            if ($column !== 'id') {
                $query->order('id', 'desc');
            }
            $rows = $query->limit(max(0, $offset), max(1, $limit))->select()->toArray();
            $list = $this->rows->rows('gbook', $rows, ['*']);
        }

        return LegacyApiEnvelope::paginated($offset, $limit, $total, $list, LegacyLang::t('obtain_ok'));
    }

    /**
     * v10 `gbook_time` 严格边界过滤：都给 → `between`（闭区间）；只给
     * `time_end` → `<`（严格）；只给 `time_start` → `>`（严格）——与 Link
     * 的闭区间语义不同，不能复用 {@see AbstractLegacyApiService::
     * strictTimeRange()}（该方法硬编码 `updated_at` 列）。
     *
     * @param array<string, mixed> $params
     */
    private function timeRange(Query $query, array $params): void
    {
        $start = isset($params['time_start']) ? date('Y-m-d H:i:s', self::intParam($params, 'time_start', 0)) : null;
        $end   = isset($params['time_end']) ? date('Y-m-d H:i:s', self::intParam($params, 'time_end', 0)) : null;

        if ($start !== null && $end !== null) {
            $query->whereBetween('created_at', [$start, $end]);
        } elseif ($end !== null) {
            $query->where('created_at', '<', $end);
        } elseif ($start !== null) {
            $query->where('created_at', '>', $start);
        }
    }

    /**
     * v10 `Gbook::submit()`：内容为空 → 1004；不看 `gbook.status`、不校验验证码（`legacy: true`，）；鉴权按 D35 走
     * {@see LegacyApiSupport::currentUser()}（内部即 `LegacyUserAuthResolver::
     * resolve()`，与 v10 裸 Cookie 判断不同口径）；去重/限流、必填登录、
     * 敏感词过滤均委托 {@see GbookService::store()}，按其抛出的
     * {@see ApiException} 映射回 v10 错误码与文案；成功即 v10
     * `Gbook::saveData()` 成功文案「保存成功!」。
     */
    private function submit(Request $request): Response
    {
        $params  = self::params($request);
        $content = self::strParam($params, 'gbook_content', '');
        if ($content === '') {
            return LegacyApiEnvelope::fail(1004, LegacyLang::t('index/require_content'));
        }

        $user = $this->support->currentUser($request);
        $name = self::strParam($params, 'gbook_name', '');

        $data = [
            'content' => $content,
            'name'    => $name,
            'rid'     => max(0, (int) self::strParam($params, 'gbook_rid', '')),
        ];
        $captchaId   = trim((string) ($params['captcha_id'] ?? ''));
        $captchaCode = trim((string) ($params['captcha_code'] ?? ($params['verify'] ?? '')));
        if ($captchaId !== '' || $captchaCode !== '') {
            $data['captcha_id']   = $captchaId;
            $data['captcha_code'] = $captchaCode;
        }

        try {
            // ：旧入口原先直接 `$request->ip()`（只读连接层 REMOTE_ADDR），
            // 站点在 CDN/反向代理之后时落库的是代理地址。改走与新入口
            // `app/api/controller/Gbook.php` 相同的 `ClientIp::resolve()`（可信代理
            // 列表内才采信 X-Forwarded-For），认证/限频/错误码均不变。
            $this->gbookService->store($user, ClientIp::resolve($request), $data, self::SUBMIT_WINDOW_SECONDS, legacy: true);
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::Unauthenticated => LegacyApiEnvelope::fail(1003, LegacyLang::t('index/require_login')),
                ErrorCode::TooManyRequests => LegacyApiEnvelope::fail(1005, LegacyLang::t('frequently')),
                // ：`gbook.legacy_submit=false`（旧入口不看 `gbook.status`，GbookDisabled 只会来自这个开关）。
                ErrorCode::GbookDisabled => LegacyApiEnvelope::fail(1006, LegacyLang::t('legacy/gbook_closed')),
                ErrorCode::ValidationFailed,
                ErrorCode::WordFilterRejected => LegacyApiEnvelope::fail(1004, LegacyLang::t('index/require_content')),
                default                       => LegacyApiEnvelope::fail(1002, LegacyLang::t('save_err')),
            };
        }

        return LegacyApiEnvelope::ok(null, LegacyLang::t('save_ok'));
    }

    /**
     * v10 `Gbook::report()`：`id<1` → 1001；去重/限流与存在性校验委托
     * {@see GbookService::report()}（D36：(身份, id) 86400 秒窗口；对不存在的
     * `id` 返回 1001，v10 因 `gbook_up` 列缺失在这一步必然报错）；成功即 v10
     * 原始 `{code:1,msg:'ok'}`。
     */
    private function report(Request $request): Response
    {
        $params = self::params($request);
        $id     = self::intParam($params, 'id', 0);
        if ($id < 1) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        try {
            // ：举报限流桶同样按项目解析出的真实客户端 IP 计，避免代理
            // 地址让全站访客共享同一个 `gbook_report` 桶。
            $this->gbookService->report($id, ClientIp::resolve($request), $this->support->identity($request));
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::TooManyRequests => LegacyApiEnvelope::fail(1002, LegacyLang::t('index/haved')),
                ErrorCode::NotFound        => LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err')),
                default                    => LegacyApiEnvelope::fail(1002, LegacyLang::t('index/haved')),
            };
        }

        return LegacyApiEnvelope::ok(null, 'ok');
    }
}
