<?php

declare(strict_types=1);

namespace app\common\service\http;

/**
 * SafeHttpClient 的 DNS 解析步骤（阶段 8「采集与数据交换」计划 8A，v11 取舍
 * 4）。可构造器注入，供测试用固定夹具模拟"域名解析到私网 IP"这类场景，不
 * 依赖真实网络（验收标准 2）。
 */
interface DnsResolverInterface
{
    /**
     * @return list<string> 该主机解析到的全部 IP（v4/v6 混合，可能为多个）；
     *                       主机本身就是字面量 IP 时 SafeHttpClient 不会调用
     *                       本方法，直接使用该 IP。解析失败返回空数组，不
     *                       抛异常——由调用方决定如何处理。
     */
    public function resolve(string $host): array;
}
