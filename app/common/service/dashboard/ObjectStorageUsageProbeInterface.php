<?php

declare(strict_types=1);

namespace app\common\service\dashboard;

/**
 * 对象存储用量探测的抽象（阶段 12「后台管理全集」计划任务包 12B，设计要求
 * C）。只定义一个方法：成功时返回用量数据，失败时抛任意 `\Throwable`——
 * 是否吞异常、吞了之后怎么降级，由调用方 `DashboardSummaryService` 决定，
 * 与 `MeiliClient`「只做传输层，失败交调用方」的既有分工一致。
 *
 * 接口存在唯一目的是让测试能换上一个总是抛异常的假实现来做故障注入
 * （`app()->bind(self::class, fn () => $fake)`），不需要真的搞坏一个 S3
 * 兼容服务的网络连通性——同 `app\common\service\database\DbDumpWriterInterface`
 * 的既定写法（`DashboardSummaryService` 构造函数给它一个默认值
 * `new ObjectStorageUsageProbe()`，容器未显式 bind 这个接口时直接落到
 * 默认值，不会尝试 autowire 接口）。
 */
interface ObjectStorageUsageProbeInterface
{
    /**
     * @return array{object_count: int, bytes: int, approximate: bool}
     */
    public function collect(): array;
}
