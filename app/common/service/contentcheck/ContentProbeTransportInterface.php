<?php

declare(strict_types=1);

namespace app\common\service\contentcheck;

/**
 * 资源检测的批量探测。生产实现 {@see CurlContentProbeTransport}；测试替换成按 URL 返回固定结果的夹具。
 */
interface ContentProbeTransportInterface
{
    /**
     * @param array<string, 'play'|'image'> $jobs 地址 => 检测类型
     *
     * @return array<string, array{ok: bool, msg: string, net?: bool, skip?: bool}> 地址 => 结果：`ok` 可用；`net` 网络层失败（解析 / 连接 / 超时，
     *                                                                         断路器据此判断）；`skip` 内网 / 保留地址，不可检测（既不算可用也不算失效）
     */
    public function probeMany(array $jobs): array;
}
