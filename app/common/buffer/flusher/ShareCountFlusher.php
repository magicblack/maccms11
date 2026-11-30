<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

/**
 * 影片被分享次数刷写（阶段 9 任务包 9C「留言板 + 分享」计划）：`POST
 * /api/share` 成功写入一条新的 `share_log` 行（按天去重后确实是新行，见
 * `ShareService::store()`）时，`vod.share_count` 的累加走本缓冲，不在
 * 请求内直接 `UPDATE`。只对 `mid=1`（vod）内容生效——`art`/`manga`/
 * `topic`/`actor`/`role`/`website` 均未建过这一列，`ShareService` 对其它
 * `mid` 只写 `share_log`、不调用本缓冲（已知限制，见类注释）。
 */
final class ShareCountFlusher extends AdditiveCounterFlusher
{
    public function __construct()
    {
        parent::__construct('vod_share_count', 'vod', 'share_count');
    }
}
