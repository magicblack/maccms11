<?php

declare(strict_types=1);

namespace plugin\kanjutheme\controller;

use app\common\exception\ApiException;
use app\common\service\aichat\AiSearchEntryService;
use app\common\service\aichat\AiThreadOwner;
use app\common\service\aichat\AiThreadService;
use app\common\service\UserAuthService;
use app\Request;
use think\Response;

/**
 * AI 搜片：旧 `/ai-search` 重定向到 `/ai-chat`；会话详情 `/ai-chat/:id`（核心 thr_ 线程）。
 */
final class AiSearch extends Base
{
    /** 兼容旧链：统一进 `/ai-chat` 建会话（wd/scope/mode 透传）。 */
    public function index(Request $request): Response
    {
        $wd = trim((string) $request->param('wd', ''));
        if ($wd === '午夜剧场') {
            return $this->redirect('/midnight-theater');
        }
        // ：AI 关闭时旧链直接去普通搜索，不再经 /ai-chat 跳两次
        $off = app(AiSearchEntryService::class)->offRedirect($request, '');
        if ($off !== null) {
            return $this->redirect($off);
        }
        $keep = [];
        foreach (['wd', 'scope', 'mode'] as $key) {
            $val = trim((string) $request->param($key, ''));
            if ($val !== '') {
                $keep[$key] = $val;
            }
        }
        $target = '/ai-chat';
        if ($keep !== []) {
            $target .= '?' . http_build_query($keep, '', '&', PHP_QUERY_RFC3986);
        }

        return $this->redirect($target);
    }

    public function session(Request $request): Response
    {
        $id  = (string) $request->param('id', '');
        $bag = [
            'session_id' => $id,
            'session'    => null,
            'messages'   => [],
            'session_ok' => false,
        ];
        if ($id !== '' && preg_match('/^thr_[0-9a-f]{24}$/', $id) === 1) {
            $user     = app()->make(UserAuthService::class)->resolvePageUser($request);
            $clientId = trim((string) $request->cookie('kanju_client_id', ''));
            if ($clientId === '') {
                $clientId = trim((string) $request->param('client_id', ''));
            }
            try {
                $owner = $user !== null
                    ? AiThreadOwner::member((int) $user->id)
                    : AiThreadOwner::guest($clientId);
                /** @var AiThreadService $threadSvc */
                $threadSvc         = app()->make(AiThreadService::class);
                $dto               = $threadSvc->show($owner, $id);
                $bag['session']    = ['id' => $dto['id'], 'title' => $dto['title'] ?? ''];
                $bag['messages']   = $dto['messages'] ?? [];
                $bag['session_ok'] = true;
            } catch (ApiException) {
                // 非主人 / 不存在 → 失效态
            }
        }

        $response = $this->render('ai_chat/session', $bag);
        // ：失效态（id 格式不对、不存在、不属于访客）照常出「这段对话已结束」，但状态码 404——
        // 与 API「不是自己的会话一律 404」一致，不留可被收录的无限软 404 URL 空间。
        if (!$bag['session_ok']) {
            $response->code(404);
        }

        return $response;
    }

    public function today(Request $request): Response
    {
        /** @var \app\common\service\UserAuthService $auth */
        $auth = app(\app\common\service\UserAuthService::class);
        $user = $auth->resolvePageUser($request);
        $uid  = $user !== null ? (int) $user->id : 0;
        /** @var \app\common\service\plugin\kanjutheme\KanjuTodayCollectionService $todaySvc */
        $todaySvc = app(\app\common\service\plugin\kanjutheme\KanjuTodayCollectionService::class);
        $items    = $this->mapCards($todaySvc->items($request, $uid, 24));

        return $this->render('label/rank', [
            'page_title' => '为你推荐',
            'items'      => $items,
            'list'       => $items,
        ]);
    }
}
