<?php

declare(strict_types=1);

namespace app\common\service\user;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\legacyapi\LegacyActionHandler;
use app\common\service\legacyapi\LegacyCsrfGuard;
use app\common\service\legacyapi\LegacyLang;
use app\common\service\social\PmService;
use app\common\util\ClientIp;
use app\common\util\GbookText;
use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\facade\Db;
use think\Response;

/**
 * v10 `application/api/controller/UserPm.php`（挂 `PublicApi` trait，5 个
 * 公开动作）兼容层（阶段 19L「v10 旧入口兼容」计划批次四，设计文档
 *  第 4.2 节）。
 *
 * 全部动作要求登录（v10 `_checkLoginForApi()` 逐个动作调用，`UserPm` 没有
 * 游客可访问的分支），业务复用 v11 `app\common\service\social\PmService`
 * （阶段 9「互动与社交」计划任务包 9E），不重复实现防骚扰/敏感词/限频等
 * 规则。
 *
 * ：错误码、`info.pm_id`、`conversation(s)` 的响应形状照 v10（`api/controller/UserPm.php`、
 * `common/model/UserPm.php`）；未读数与会话只算未被后台屏蔽（`status=1`）的私信，口径在 {@see PmService}。
 */
final class LegacyUserPmService implements LegacyActionHandler
{
    public function __construct(
        private readonly LegacyPublicApiGate $gate,
        private readonly LegacyUserAuthResolver $authResolver,
        private readonly PmService $pmService,
    ) {
    }

    public function handle(string $action, Request $request): Response
    {
        $gateResponse = $this->gate->check($request);
        if ($gateResponse !== null) {
            return $gateResponse;
        }

        return match ($action) {
            'index'         => Response::create('', 'html'),
            'send'          => $this->send($request),
            'conversation'  => $this->conversation($request),
            'conversations' => $this->conversations($request),
            'unread'        => $this->unread($request),
            default         => LegacyApiEnvelope::fail(404, LegacyLang::t('legacy/action_not_found')),
        };
    }

    /**
     * v10 `UserPm::send()` + `common/model/UserPm.php::saveData()`：错误码照 v10——自发 1002、限频 1003、
     * 未互关 1004（v11 的拉黑、收件人拒收陌生人同样回 1004：都是「不能给这个人发」）、收件人不存在 1005、敏感词 1006；
     * 成功 `info:{pm_id}`。互关、截断 500 字、通知都在 {@see PmService::send()}。
     */
    private function send(Request $request): Response
    {
        $user = $this->authResolver->resolve($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(1010, LegacyLang::t('pm/login_required'));
        }

        $csrfError = LegacyCsrfGuard::check($request);
        if ($csrfError !== null) {
            return $csrfError;
        }

        $param   = (array) $request->param();
        $toUid   = (int) ($param['to_uid'] ?? 0);
        $content = trim((string) ($param['content'] ?? ''));

        if ($toUid < 1) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }
        if ($content === '') {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('pm/content_empty'));
        }
        if ($toUid === $user->id) {
            return LegacyApiEnvelope::fail(1002, LegacyLang::t('pm/cannot_self'));
        }

        try {
            $result = $this->pmService->send($user, $toUid, $content, ClientIp::resolve($request));
        } catch (ApiException $e) {
            return match ($e->code()) {
                ErrorCode::TooManyRequests => LegacyApiEnvelope::fail(1003, LegacyLang::t('pm/rate_limit')),
                ErrorCode::PmMutualRequired, ErrorCode::PmBlocked, ErrorCode::PmStrangerBlocked
                                              => LegacyApiEnvelope::fail(1004, LegacyLang::t('pm/mutual_required')),
                ErrorCode::NotFound           => LegacyApiEnvelope::fail(1005, LegacyLang::t('pm/user_not_found')),
                ErrorCode::WordFilterRejected => LegacyApiEnvelope::fail(1006, LegacyLang::t('content_contain_sensitive')),
                ErrorCode::PmDisabled         => LegacyApiEnvelope::fail(1007, LegacyLang::t('legacy/pm_closed')),
                default                       => LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err')),
            };
        }

        return LegacyApiEnvelope::ok(['pm_id' => (int) $result['id']], LegacyLang::t('pm/send_ok'));
    }

    /**
     * v10 `UserPm::conversation()`：先标已读，再按 id 倒序取一页、反转成正序；外层
     * `{code,msg:'数据列表',page,pagecount,limit,total,list}`，每条照 v10 列名，`pm_content` 按 v10 入库形态（`mac_filter_xss`）输出。
     */
    private function conversation(Request $request): Response
    {
        $user = $this->authResolver->resolve($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(1010, LegacyLang::t('pm/login_required'));
        }

        $param   = (array) $request->param();
        $peerUid = (int) ($param['peer_uid'] ?? 0);
        if ($peerUid < 1) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        $page  = max(1, (int) ($param['page'] ?? 1));
        $limit = max(1, min(100, (int) ($param['limit'] ?? 50)));

        // v10 先标记已读再取消息列表（同一顺序，见 v10
        // `UserPm::conversation()`）。
        $this->pmService->markRead($user, $peerUid);

        try {
            $result = $this->pmService->messages($user, $peerUid, ['page' => $page, 'per_page' => $limit]);
        } catch (ApiException) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        $rows      = array_reverse($result['items']);
        $portraits = LegacyUserPortrait::forUserIds(array_column($rows, 'from_uid'));
        $list      = [];
        foreach ($rows as $row) {
            $time   = (int) strtotime((string) $row['created_at']);
            $list[] = [
                'pm_id'         => (int) $row['id'],
                'from_uid'      => (int) $row['from_uid'],
                'to_uid'        => (int) $row['to_uid'],
                'pm_content'    => GbookText::filterXss((string) $row['content']),
                'pm_time'       => $time,
                'pm_read'       => $row['is_read'] ? 1 : 0,
                'pm_status'     => 1,
                'from_portrait' => $portraits[(int) $row['from_uid']],
                'pm_time_text'  => date('Y-m-d H:i:s', $time),
            ];
        }

        return self::listEnvelope($page, $limit, $result['total'], $list);
    }

    /**
     * v10 `UserPm::conversations()` → `conversationList()`：每项 `peer_uid/peer_name（昵称优先）/peer_portrait/last_pm_id/
     * last_content（前 100 字）/last_time/unread`。
     */
    private function conversations(Request $request): Response
    {
        $user = $this->authResolver->resolve($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(1010, LegacyLang::t('pm/login_required'));
        }

        $param = (array) $request->param();
        $page  = max(1, (int) ($param['page'] ?? 1));
        $limit = max(1, min(100, (int) ($param['limit'] ?? 20)));

        $result  = $this->pmService->conversationPage($user, $page, $limit);
        $peerIds = array_column($result['items'], 'peer_id');
        /** @var array<int, array{id: int, name: string, nick_name: string}> $users */
        $users     = $peerIds === [] ? [] : Db::name('user')->whereIn('id', $peerIds)->column('id,name,nick_name', 'id');
        $portraits = LegacyUserPortrait::forUserIds($peerIds);

        $list = [];
        foreach ($result['items'] as $item) {
            $peer   = $users[$item['peer_id']] ?? null;
            $last   = $item['last'];
            $list[] = [
                'peer_uid'      => $item['peer_id'],
                'peer_name'     => $peer === null ? '' : ((string) $peer['nick_name'] !== '' ? (string) $peer['nick_name'] : (string) $peer['name']),
                'peer_portrait' => $portraits[$item['peer_id']],
                'last_pm_id'    => $last === null ? 0 : (int) $last['id'],
                'last_content'  => $last === null ? '' : mb_substr(GbookText::filterXss((string) $last['content']), 0, 100),
                'last_time'     => $last === null ? 0 : (int) strtotime((string) $last['created_at']),
                'unread'        => $item['unread'],
            ];
        }

        return self::listEnvelope($page, $limit, $result['total'], $list);
    }

    private function unread(Request $request): Response
    {
        $user = $this->authResolver->resolve($request);
        if ($user === null) {
            return LegacyApiEnvelope::fail(1010, LegacyLang::t('pm/login_required'));
        }

        return LegacyApiEnvelope::ok(['unread' => $this->pmService->unreadCount($user)], 'ok');
    }

    /**
     * @param list<array<string, mixed>> $list
     */
    private static function listEnvelope(int $page, int $limit, int $total, array $list): Response
    {
        return LegacyApiEnvelope::raw([
            'code'      => 1,
            'msg'       => LegacyLang::t('data_list'),
            'page'      => $page,
            'pagecount' => (int) ceil($total / $limit),
            'limit'     => $limit,
            'total'     => $total,
            'list'      => $list,
        ]);
    }
}
