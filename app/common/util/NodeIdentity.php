<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 可注入的节点标识（独立审核 P1-2 返工新增）。
 *
 * `app\common\service\sse\SseConnectionLimiter` 的并发连接上限是**单节点**
 * 限制（ 第五章、`docs/contracts/sse.md` 第 5
 * 节）：保护目的是不让某一个节点的进程池被打满，负载均衡把连接压到不同
 * 节点时，各节点应各自独立计数、互不挤占。直接调用 `gethostname()` 会让
 * 这条按节点隔离的行为只能在多台真机/多个容器上才能测到——测试改为绑定
 * 假的 `NodeIdentity` 实现（见 tests 目录 `SseFakeNodeIdentity`），由测试
 * 代码显式指定两个不同的节点标识来验证互不挤占。
 *
 * 节点标识只能来自服务端自身的运行环境，不得受任何客户端输入影响——
 * 这是 `SseConnectionLimiter` 用它拼 Valkey key 的前提（否则客户端可以
 * 伪造节点标识来绕过或污染别的节点的计数）。
 *
 * 生产环境的默认绑定见 `app\AppService::register()`，指向 `SystemNodeIdentity`。
 */
interface NodeIdentity
{
    /**
     * 当前节点的标识（生产环境即主机名）。
     */
    public function id(): string;
}
