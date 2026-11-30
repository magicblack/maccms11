<?php

declare(strict_types=1);

namespace app\common\service\social;

/**
 * 弹幕/聊天室举报结果（P2b，v10 `Danmaku::report()`/`Chatroom::report()` 的三种
 * 非异常出口）：原生端点把 `Duplicate` 当作幂等成功（204）、把 `Closed` 当
 * 404；v10 旧入口按 v10 原文区分：`Duplicate` 回 `{code:1,msg:已举报}`、
 * `Closed` 回 1003「已被处理，无需再举报」。目标不存在仍抛 `ApiException(NotFound)`。
 */
enum ReportOutcome
{
    /** 本次举报已计数。 */
    case Counted;

    /** 同一用户对同一目标 24 小时内已举报过，本次不计数（v10 去重）。 */
    case Duplicate;

    /** 目标存在但 `status!=1`（已被处理），无需再举报。 */
    case Closed;
}
