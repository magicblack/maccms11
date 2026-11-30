<?php

declare(strict_types=1);

namespace app\common\service\ai;

use RuntimeException;

/**
 * `CurlAiTransport`（生产实现）在测试环境下被直接调用（未通过容器注入
 * 假实现替换）时抛出——阶段 16「AI 与数据分析」计划任务包 16C 硬性要求：
 * 「测试不得真调外部 AI……要有一条测试证明未注入假实现时测试环境拒绝
 * 出站」，同 `app\common\service\mail\MailTestEnvironmentBlockedException`
 * 的既定思路（AI 出站调用是真金白银的成本，比一般 HTTP 采集更需要这道
 * 最后防线）。
 *
 * 不归入 `app\common\service\http\NetworkErrorKind` 任何一类——这不是一次
 * 网络失败，是一个安全护栏主动拦截，语义上更接近
 * `app\common\service\http\BlockedUrlException`（请求根本不会发出）。
 * `app\common\job\Ai\TaskJob::fire()` 会显式捕获它并标记任务失败（同
 * `app\common\job\Mail\SendJob` 对 `MailTestEnvironmentBlockedException`
 * 的既定处理），不会让 worker 反复原样重投。
 */
final class AiTestEnvironmentBlockedException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('测试环境（app_env=testing）禁止 AiClient 发起真实 AI 出站请求，请通过容器注入 AiDriverInterface 假实现');
    }
}
