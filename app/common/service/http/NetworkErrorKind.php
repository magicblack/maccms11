<?php

declare(strict_types=1);

namespace app\common\service\http;

/**
 * SafeHttpClient 网络错误分类（阶段 8「采集与数据交换」计划 8A，v11 取舍 3/4）：
 * 供调用方（8B 的采集 Job）据此决定是否重试、写入 `collect_run.last_error`——
 * `ClientError`（4xx）不重试，`Timeout`/`ServerError`/`ConnectionFailed` 允许重试。
 */
enum NetworkErrorKind: string
{
    case Timeout     = 'timeout';
    case ClientError = 'client_error';
    case ServerError = 'server_error';
    // 超时之外的连接层失败（DNS 解析失败、连接被拒、TLS 握手失败等）与
    // 重定向次数超限，统一归入本类——从调用方视角都是"这次请求没能拿到
    // 响应"，具体原因文本仍保留在异常 message 里。
    case ConnectionFailed = 'connection_failed';
}
