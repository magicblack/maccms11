<?php

declare(strict_types=1);

namespace app\common\util;

use think\Response;

/**
 * v10 顶踩 Cookie（`vod-digg-<id>` 等），供详情 SSR `user_has_up` /
 * `mac_user_like_id()` 与 30 秒窗口提示一致；REST digg 与 legacy 共用同一键。
 */
final class ContentVoteHttpCookies
{
    /** @var array<string, true> */
    private const DIGG_KINDS = [
        'vod'     => true,
        'art'     => true,
        'manga'   => true,
        'topic'   => true,
        'actor'   => true,
        'role'    => true,
        'website' => true,
        'comment' => true,
    ];

    public static function attachDiggCookie(Response $response, string $contentType, int $id): Response
    {
        if ($id < 1 || !isset(self::DIGG_KINDS[$contentType])) {
            return $response;
        }

        return $response->cookie($contentType . '-digg-' . $id, 't', 30);
    }
}
