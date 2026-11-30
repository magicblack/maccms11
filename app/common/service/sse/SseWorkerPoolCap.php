<?php

declare(strict_types=1);

namespace app\common\service\sse;

/**
 * 当前 PHP 进程池允许同时挂多少条 SSE 长连接。
 *
 * php-fpm 下一条 SSE 连接从头到尾占住一个 worker（`sse.max_lifetime_sec`，出厂 300 秒），而 `sse.max_connections`
 * （出厂 500）是按节点计的业务上限，远大于池子的 `pm.max_children`——匿名开几十条连接就能把普通页面的 worker 占满。
 * 所以 fpm 一套把 SSE 放进独立的 `sse` 池（`docker/fpm/php-fpm/zz-cmsai.conf`、nginx 把 `/api/sse/stream` 转过去），
 * 两个池各用 `env[PHP_SSE_POOL_MAX_CONNECTIONS]` 声明自己能挂几条：
 * - `www` 池写 0：经 `/?s=api/sse/stream`、`/api.php/sse/stream` 这类 nginx 认不出的地址落到普通池的 SSE 请求直接 503；
 * - `sse` 池写一个比它的 `pm.max_children` 小的数，留出几个 worker 给超限请求即时回 503，不让它们在 fpm 的 backlog 里排队。
 *
 * FrankenPHP 一套同理：一条 SSE 占一个 PHP 线程，`docker/frankenphp/compose.yml` 写一个比 Caddyfile
 * `num_threads` 小的数，剩下的线程留给普通页面。
 *
 * 只取这一个环境变量，不进配置表：它描述的是这台节点的进程池，与站长在后台调的业务上限不是一回事。没设置（测试进程）
 * 或不是非负整数时返回 `null`，`SseHub` 只按 `sse.max_connections` 限制。
 */
final class SseWorkerPoolCap
{
    public const ENV = 'PHP_SSE_POOL_MAX_CONNECTIONS';

    public function limit(): ?int
    {
        $raw = getenv(self::ENV);
        if (!is_string($raw) || preg_match('/^\d{1,6}$/', $raw) !== 1) {
            return null;
        }

        return (int) $raw;
    }
}
