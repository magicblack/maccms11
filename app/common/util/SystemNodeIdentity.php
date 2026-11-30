<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * `NodeIdentity` 的生产实现，读运行本进程的主机名（见该接口文档）。
 *
 * classic 模式下同一节点的所有请求进程共享同一个 `gethostname()` 返回值
 * （容器/宿主机维度，不是进程维度），因此可以拿它当「单节点并发连接上限」
 * 的隔离键：同一节点的不同请求进程算同一个节点，不同节点天然不同。
 */
final class SystemNodeIdentity implements NodeIdentity
{
    public function id(): string
    {
        $hostname = gethostname();

        return $hostname !== false ? $hostname : 'unknown';
    }
}
