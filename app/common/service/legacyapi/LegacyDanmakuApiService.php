<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\social\DanmakuService;
use app\common\service\social\ReportOutcome;
use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\facade\Db;
use think\Response;

/**
 * v10 `api.php/danmaku/<action>` 兼容层（阶段 19L「v10 旧入口兼容」计划批次六，
 * G2 互动社交，设计文档第 17 节新增控制器）：v10 `application/api/controller/
 * Danmaku.php`，`mac_danmaku` 表。五个公开动作 `index`/`get_list`/`dplayer`/
 * `send`/`report`。业务落库/限流/敏感词过滤复用既有 {@see DanmakuService}
 * （`app/common/service/social/DanmakuService.php`），本类只做「v10 参数形状
 * ↔ v11 Service 调用」与「v11 异常 ↔ v10 错误码/文案」两层转换。
 *
 * `dplayer` 一个动作两种行为（主会话已定性，见派单 §2.1）：`GET` 按
 * `id={vod_id}-{sid}-{nid}` 拉取该集全部弹幕（游客可用，段数不足三段返回
 * `{"code":1,"data":[]}`）；`POST` 是 DPlayer 标准表单发弹幕（要求登录）。
 * `GET` 分支为保留 v10 `getDplayerDanmaku()` 的原始输出形状（颜色仍是
 * `#RRGGBB` 十六进制字符串、作者字段是 `user_name` 而非 `user_id`），复用
 * {@see DanmakuService::list()} 而不是 {@see DanmakuService::dplayer()}——
 * 后者是给 DPlayer 官方约定新写的格式（十进制颜色、`user_id` 字符串作者），
 * 与 v10 `getDplayerDanmaku()` 的字段含义不同，直接复用会引入不必要的偏离。
 *
 * **偏离表（D44 起，均已按作者 2026-10-08 裁定处理；D35 鉴权收紧同 Gbook/Comment 既定
 * 口径，不再重复分配号）**：
 *
 * - **D44**：v10
 *   `_preSendCheck()` 在 `send()`/`dplayer()` POST 发送前先查
 *   `config('blacks')['black_ip_list']`，命中即拒绝（`1005`）。该判定在 v10
 *   里**不可达**：全局行为 `IpBlock`（`app_begin`）先于它把整站请求 403
 *   掉。v11 的 `IpAccessGuard` 全局中间件（含 `api.php` 旧入口）对被封 IP
 *   （`source=manual` 的永久封禁，含 v10 名单迁移而来）在进入本类之前就
 *   返回 403 `ip_blocked`，所以本类不再另加 IP 名单判断（见
 *   ）。
 * - **D45**（v11 新增可关闭开关，不算退化）：v10 弹幕功能没有总开关，也不能
 *   配置成"游客免登录发送"——恒要求登录。v11 `config.danmaku.status`（总
 *   开关）与 `config.danmaku.login`（登录要求开关）两个默认值分别是
 *   `true`/`true`，与 v10 恒定行为逐值一致；只有管理员主动改动配置后才会
 *   出现 v10 没有的分支（关闭弹幕 / 允许游客发送）。`DanmakuDisabled` 异常
 *   在各动作分配未被 v10 占用的字面量码：`get_list`=1002，`dplayer` GET
 *   等同"段数不足"分支返回 `{code:1,data:[]}`（DPlayer 客户端只认
 *   `code!=0`，不解析 `msg`），`dplayer` POST=`{code:1,msg:'弹幕功能已关闭'}`，
 *   `send`=1007，`report`=1004。
 * - **D46**（已改回 v10，P2b）：v10 `report()` 要求登录，并用 24 小时 Cache
 *   做「同一登录用户对同一条弹幕只能举报一次」的去重，命中时返回
 *   `{code:1,msg:'您已举报过该弹幕'}`（`code=1` 与成功码相同）。现 {@see DanmakuService::report()}
 *   （原生与本类共用）照此实现：`(用户, 弹幕 id)` 24 小时去重，命中返回
 *   {@see ReportOutcome::Duplicate}，本类照抄 v10 的 `code=1` + 文案；v11 原有的
 *   「同 IP 窗口限流」降为可选配置（`config.danmaku.report_max` 出厂 0 = 关闭），
 *   打开后命中分配码 1005（v10 无此限流，无原码可抄）。
 * - **D47**（已改回 v10，P2b）：v10 `get_list` 的 `limit` 缺省 1000、显式传值
 *   `min(limit,2000)`，`dplayer` GET 恒 1000，两者互不联动；`limit=0` 时 TP5
 *   `limit(0)` 省略 LIMIT 子句、返回全集。本类走 {@see DanmakuService::listLegacy()}
 *   复刻这套语义，不读 `config.danmaku.pull_limit_*`（那两项只作用于原生端点，
 *   出厂 1000/2000 = v10）。负数 v10 拼出非法 SQL 抛 500（v10 明显 bug，类别 3），
 *   本实现按 1 处理。
 * - **D48**（已改回 v10，P2b）：v10 `report()` 对「弹幕不存在」（1002）与
 *   「该弹幕已被处理，无需再举报」（行存在但 `status!=1`，1003）给出不同文案；
 *   {@see DanmakuService::report()} 现在先按 id 查行（不带状态过滤）再判状态，
 *   返回 {@see ReportOutcome::Closed}，本类映射为 1003；原生端点两种情形仍同为 404。
 * - **D49**（已照 v10 补回，原判定作废）：v10 `Danmaku` 模型 `saveData()`
 *   对调用方传入的 `color` 值做白名单校验（正则 `^#[0-9a-fA-F]{3,8}$`），
 *   校验失败时静默替换成 `#FFFFFF`，防止把任意字符串写进弹幕颜色字段
 *   （消费端 DPlayer 前端会把该值直接拼进行内 CSS）。19L-5 批次六追加派单
 *   已把这层校验补回 {@see DanmakuService::send()}（`normalizeColor()`），
 *   原生与本兼容层共用同一落点，不合法值静默回落 `#FFFFFF`、不拒绝请求，
 *   与 v10 逐字一致，原判定作废。
 * - **`ErrorCode::ValidationFailed` 分支**（`send()`/`dplayerPost()`）：
 *   {@see DanmakuService::send()} 在游客名不合法或文本超过
 *   `config.danmaku.max_length` 时抛出该异常；本类的 `send()`/
 *   `dplayerPost()` 在调用该方法前已经用
 *   `$this->support->currentUser($request) === null` 强制要求登录（同
 *   v10 恒定行为），因此走到这里的 `$user` 必然非空，游客名分支在本兼容层
 *   下不可达，实际能触发的只有文本超长这一支。v10 没有等价的硬性拒绝——
 *   超长文本 v10 是静默截断到 200 字符而不是拒绝，是纯 v11 新增能力，没有
 *   v10 原始 code/文案可抄。本类分配未被 v10 占用的字面量码
 *   `send()`=1008、`dplayerPost()` 沿用 v10 dplayer 分支统一的 `code:1`，
 *   文案均为 `参数错误`。
 */
final class LegacyDanmakuApiService extends AbstractLegacyApiService
{
    /**
     * v10 `application/api/validate/Danmaku.php`。`type`/`color`
     * 两条规则在 v10 三个真实场景（`get_list`/`send`/`report`）里从未被
     * 引用（`send` 场景只有 `vod_id,sid,nid,time,text`，`dplayer` 场景是
     * 空数组且从未被 `dplayer()` 调用过——它手动解析 `id` 参数，不走校验
     * 类），本类不复刻这两条永远不会生效的规则。`time` 原始规则是
     * `require|float`；{@see LegacyTp5Validator} 没有 `float` 规则，改写成
     * `number`——`float` 底层是 `FILTER_VALIDATE_FLOAT`，`number` 底层是
     * `is_numeric()`，对合法的数字型输入两者判定结果一致，不是口径偏离。
     */
    private const RULES = [
        'vod_id'     => 'require|number',
        'sid'        => 'require|number',
        'nid'        => 'require|number',
        'time'       => 'require|number',
        'text'       => 'require|max:200',
        'danmaku_id' => 'require|number',
    ];

    /** v10 `application/lang/zh-cn.php` 的 `validate/danmaku_*` 译文，逐条照抄。 */
    private const MESSAGES = [
        'vod_id.require'     => 'validate/danmaku_vod_require',
        'vod_id.number'      => 'validate/danmaku_vod_number',
        'sid.require'        => 'validate/danmaku_sid_require',
        'sid.number'         => 'validate/danmaku_sid_number',
        'nid.require'        => 'validate/danmaku_nid_require',
        'nid.number'         => 'validate/danmaku_nid_number',
        'time.require'       => 'validate/danmaku_time_require',
        'time.number'        => 'validate/danmaku_time_float',
        'text.require'       => 'danmaku/content_empty',
        'text.max'           => 'validate/danmaku_text_max',
        'danmaku_id.require' => 'validate/danmaku_id_require',
        'danmaku_id.number'  => 'validate/danmaku_id_number',
    ];

    private const SCENE_GET_LIST = ['vod_id', 'sid', 'nid'];
    private const SCENE_SEND     = ['vod_id', 'sid', 'nid', 'time', 'text'];
    private const SCENE_REPORT   = ['danmaku_id'];

    public function __construct(
        LegacyApiSupport $support,
        private readonly DanmakuService $danmakuService,
    ) {
        parent::__construct($support);
    }

    protected function dispatch(string $action, Request $request): ?Response
    {
        return match ($action) {
            'index'    => self::emptyIndex(),
            'get_list' => $this->getList($request),
            'dplayer'  => $this->dplayer($request),
            'send'     => $this->send($request),
            'report'   => $this->report($request),
            default    => null,
        };
    }

    /**
     * v10 `Danmaku::get_list()`：`vod_id`/`sid`/`nid` 精确匹配 + `status=1`，
     * 按 `play_time` 升序一次性拉取整集；`limit` 未传默认 1000，传了按
     * `min(limit,2000)` 钳制，`limit=0` 返回全集（{@see DanmakuService::listLegacy()}，
     * D47）。响应信封是 v10 独有的
     * `{code,msg,info:{total,rows}}`（`total`=实际返回行数，不是另一次
     * 不受限的全量 count——v10 `getEpisodeDanmaku()` 本身就是这样算的）。
     */
    private function getList(Request $request): Response
    {
        $params = self::params($request);
        if (($fail = self::validate(self::RULES, self::SCENE_GET_LIST, $params, self::MESSAGES)) !== null) {
            return $fail;
        }

        $query = [
            'vod_id' => self::intParam($params, 'vod_id', 0),
            'sid'    => self::intParam($params, 'sid', 0),
            'nid'    => self::intParam($params, 'nid', 0),
        ];
        if (isset($params['limit'])) {
            $query['limit'] = self::intParam($params, 'limit', 0);
        }

        try {
            $rows = $this->danmakuService->listLegacy($query);
        } catch (ApiException) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('legacy/danmaku_closed'));
        }

        $list = array_map(static function (array $row): array {
            return [
                'danmaku_id'        => (int) $row['id'],
                'danmaku_time'      => (float) $row['play_time'],
                'danmaku_type'      => (int) $row['type'],
                'danmaku_color'     => (string) $row['color'],
                'danmaku_text'      => (string) $row['text'],
                'user_name'         => (string) $row['user_name'],
                'danmaku_send_time' => strtotime((string) $row['created_at']) ?: 0,
            ];
        }, $rows);

        return LegacyApiEnvelope::raw([
            'code' => 1,
            'msg'  => 'ok',
            'info' => [
                'total' => count($list),
                'rows'  => $list,
            ],
        ]);
    }

    /**
     * v10 `Danmaku::dplayer()`：GET 按 `id` 三段式拉取，POST 是 DPlayer 表单
     * 发弹幕（要求登录），其余方法一律 `{code:1,msg:参数错误}`。
     */
    private function dplayer(Request $request): Response
    {
        if ($request->isGet()) {
            return $this->dplayerGet($request);
        }
        if ($request->isPost()) {
            return $this->dplayerPost($request);
        }

        return LegacyApiEnvelope::raw(['code' => 1, 'msg' => LegacyLang::t('param_err')]);
    }

    /**
     * v10 `getDplayerDanmaku()`：DPlayer 标准格式
     * `[play_time,type,color,author,text]`，`color` 原样是 `#RRGGBB` 字符串、
     * `author` 是 `user_name`（复用 {@see DanmakuService::list()}，见类文档
     * 顶部说明为何不用 {@see DanmakuService::dplayer()}）。`id` 段数不足三段
     * 或功能已关闭（D45）统一 `{code:1,data:[]}`——v10 原始行为对"段数不足"
     * 就是这个形状，"功能关闭"是 v11 新增分支，复用同一空形状（GET 端 DPlayer
     * 客户端只认 `code!=0`，不解析 `msg`）。
     */
    private function dplayerGet(Request $request): Response
    {
        $params = self::params($request);
        $id     = self::strParam($params, 'id', '');
        $parts  = explode('-', $id);
        if (count($parts) < 3) {
            return LegacyApiEnvelope::raw(['code' => 1, 'data' => []]);
        }

        $query = [
            'vod_id' => (int) $parts[0],
            'sid'    => (int) $parts[1],
            'nid'    => (int) $parts[2],
        ];

        try {
            $rows = $this->danmakuService->listLegacy($query);
        } catch (ApiException) {
            return LegacyApiEnvelope::raw(['code' => 1, 'data' => []]);
        }

        $data = array_map(static function (array $row): array {
            return [
                (float) $row['play_time'],
                (int) $row['type'],
                (string) $row['color'],
                (string) $row['user_name'],
                (string) $row['text'],
            ];
        }, $rows);

        return LegacyApiEnvelope::raw(['code' => 0, 'data' => $data]);
    }

    /**
     * v10 `dplayer()` POST 分支：未登录 → `{code:1,msg:danmaku/login_required}`；
     * `id` 段数不足 → `{code:1,msg:danmaku/param_err}`；影片不存在/不可用 →
     * `{code:1,msg:<对应文案>}`（丢弃 v10 `send()` 场景专属的 1004/1006 码，
     * 与 v10 `dplayer()` 原始实现一致：它本就只回 `code:1` + `msg`，不带
     * `vod_check` 内部的具体数字码）；内容为空 →
     * `{code:1,msg:danmaku/content_empty}`；其余委托
     * {@see DanmakuService::send()}，成功 `{code:0,msg:保存成功!}`
     * （DPlayer 约定：POST 成功码是 0，与 GET 的"成功码是 0"巧合一致，
     * 失败码都是 1，同 v10 原始 `($res['code']==1)?0:1` 转换）。
     */
    private function dplayerPost(Request $request): Response
    {
        $user = $this->support->currentUser($request);
        if ($user === null) {
            return LegacyApiEnvelope::raw(['code' => 1, 'msg' => LegacyLang::t('danmaku/login_required')]);
        }

        $params = self::params($request);
        $id     = self::strParam($params, 'id', '');
        $parts  = explode('-', $id);
        if (count($parts) < 3) {
            return LegacyApiEnvelope::raw(['code' => 1, 'msg' => LegacyLang::t('param_err')]);
        }

        $vodId = (int) $parts[0];
        $sid   = (int) $parts[1];
        $nid   = (int) $parts[2];

        $vodError = $this->vodUnavailable($vodId);
        if ($vodError !== null) {
            return LegacyApiEnvelope::raw(['code' => 1, 'msg' => $vodError[1]]);
        }

        $text = self::strParam($params, 'text', '');
        if ($text === '') {
            return LegacyApiEnvelope::raw(['code' => 1, 'msg' => LegacyLang::t('danmaku/content_empty')]);
        }

        $data = [
            'vod_id'    => $vodId,
            'sid'       => $sid,
            'nid'       => $nid,
            'play_time' => isset($params['time']) ? (float) $params['time'] : 0.0,
            'type'      => self::intParam($params, 'type', 0),
            'color'     => self::hasText($params, 'color') ? self::strParam($params, 'color') : '#FFFFFF',
            'text'      => $text,
        ];

        try {
            $this->danmakuService->send($user, $request->ip(), $this->support->identity($request), $data);
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::TooManyRequests    => LegacyApiEnvelope::raw(['code' => 1, 'msg' => LegacyLang::t('danmaku/rate_limit')]),
                ErrorCode::WordFilterRejected => LegacyApiEnvelope::raw(['code' => 1, 'msg' => LegacyLang::t('content_contain_sensitive')]),
                ErrorCode::ValidationFailed   => LegacyApiEnvelope::raw(['code' => 1, 'msg' => LegacyLang::t('param_err')]),
                ErrorCode::DanmakuDisabled    => LegacyApiEnvelope::raw(['code' => 1, 'msg' => LegacyLang::t('legacy/danmaku_closed')]),
                default                       => LegacyApiEnvelope::raw(['code' => 1, 'msg' => LegacyLang::t('save_err')]),
            };
        }

        return LegacyApiEnvelope::raw(['code' => 0, 'msg' => LegacyLang::t('save_ok')]);
    }

    /**
     * v10 `Danmaku::send()`：先登录（1010），再校验参数（1001），再影片可用性
     * （1004/1006），再内容非空（1002），`type` 不在 `[0,1,2]` 时静默改 0（不
     * 报错，v10 原始行为），其余（限流/敏感词/`config.danmaku.login`）委托
     * {@see DanmakuService::send()}。不复刻 v10 `_preSendCheck()` 的 IP 黑名单
     * 层（D44：被封 IP 已在 `IpAccessGuard` 全局中间件处 403，到不了这里）。
     */
    private function send(Request $request): Response
    {
        $user = $this->support->currentUser($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(1010, LegacyLang::t('danmaku/login_required'));
        }

        $params = self::params($request);
        if (($fail = self::validate(self::RULES, self::SCENE_SEND, $params, self::MESSAGES)) !== null) {
            return $fail;
        }

        $vodId    = self::intParam($params, 'vod_id', 0);
        $vodError = $this->vodUnavailable($vodId);
        if ($vodError !== null) {
            return LegacyApiEnvelope::fail($vodError[0], $vodError[1]);
        }

        $text = self::strParam($params, 'text', '');
        if ($text === '') {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('danmaku/content_empty'));
        }

        $type = self::intParam($params, 'type', 0);
        if (!in_array($type, [0, 1, 2], true)) {
            $type = 0;
        }

        $data = [
            'vod_id'    => $vodId,
            'sid'       => self::intParam($params, 'sid', 0),
            'nid'       => self::intParam($params, 'nid', 0),
            'play_time' => (float) ($params['time'] ?? 0),
            'type'      => $type,
            'color'     => self::hasText($params, 'color') ? self::strParam($params, 'color') : '#FFFFFF',
            'text'      => $text,
        ];

        try {
            $this->danmakuService->send($user, $request->ip(), $this->support->identity($request), $data);
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::Unauthenticated    => LegacyApiEnvelope::fail(1010, LegacyLang::t('danmaku/login_required')),
                ErrorCode::TooManyRequests    => LegacyApiEnvelope::fail(1003, LegacyLang::t('danmaku/rate_limit')),
                ErrorCode::WordFilterRejected => LegacyApiEnvelope::fail(1003, LegacyLang::t('content_contain_sensitive')),
                ErrorCode::ValidationFailed   => LegacyApiEnvelope::fail(1008, LegacyLang::t('param_err')),
                ErrorCode::DanmakuDisabled    => LegacyApiEnvelope::fail(1007, LegacyLang::t('legacy/danmaku_closed')),
                default                       => LegacyApiEnvelope::fail(1002, LegacyLang::t('save_err')),
            };
        }

        return LegacyApiEnvelope::ok(null, LegacyLang::t('save_ok'));
    }

    /**
     * v10 `Danmaku::report()`：先登录（1010），再校验 `danmaku_id`（1001），
     * 存在性/审核状态校验与举报计数委托 {@see DanmakuService::report()}
     * （D46：`(用户, 弹幕 id)` 24 小时去重，重复举报照 v10 回 `{code:1,msg:'您已
     * 举报过该弹幕'}`；D48：不存在 → 1002，`status!=1` → 1003）；成功即 v10 原始
     * `{code:1,msg:'举报成功'}`。
     */
    private function report(Request $request): Response
    {
        $user = $this->support->currentUser($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(1010, LegacyLang::t('danmaku/login_required'));
        }

        $params = self::params($request);
        if (($fail = self::validate(self::RULES, self::SCENE_REPORT, $params, self::MESSAGES)) !== null) {
            return $fail;
        }

        $id = self::intParam($params, 'danmaku_id', 0);

        try {
            $outcome = $this->danmakuService->report($id, $user, $request->ip());
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::NotFound        => LegacyApiEnvelope::fail(1002, LegacyLang::t('danmaku/not_found')),
                ErrorCode::TooManyRequests => LegacyApiEnvelope::fail(1005, LegacyLang::t('follow/rate_limit')),
                ErrorCode::DanmakuDisabled => LegacyApiEnvelope::fail(1004, LegacyLang::t('legacy/danmaku_closed')),
                default                    => LegacyApiEnvelope::fail(1002, LegacyLang::t('danmaku/not_found')),
            };
        }

        return match ($outcome) {
            ReportOutcome::Counted => LegacyApiEnvelope::ok(null, LegacyLang::t('danmaku/report_ok')),
            // v10 `already_reported`：`code=1` 与成功码相同，客户端只能靠文案区分，逐字照抄。
            ReportOutcome::Duplicate => LegacyApiEnvelope::ok(null, LegacyLang::t('danmaku/already_reported')),
            ReportOutcome::Closed    => LegacyApiEnvelope::fail(1003, LegacyLang::t('danmaku/disabled')),
        };
    }

    /**
     * v10 `_checkVodAvailable()`：轻量查 `vod` 表 `id`/`status`，不走完整的
     * `Vod::infoData()`。返回 `null`=可用，否则 `[v10码, v10文案]`（`send()`
     * 直接用该码；`dplayer()` POST 按 v10 原始行为丢弃该码，统一
     * `code:1`，见 {@see self::dplayerPost()}）。
     *
     * @return array{0: int, 1: string}|null
     */
    private function vodUnavailable(int $vodId): ?array
    {
        $vod = Db::name('vod')->where('id', $vodId)->field(['id', 'status'])->find();
        if ($vod === null) {
            return [1004, LegacyLang::t('danmaku/vod_not_found')];
        }
        if ((int) $vod['status'] !== 1) {
            return [1006, LegacyLang::t('danmaku/vod_not_available')];
        }

        return null;
    }
}
