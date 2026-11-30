<?php

declare(strict_types=1);

namespace app\common\service\security;

use RuntimeException;
use Throwable;

/**
 * `IntegrityManifestService` 读取对象存储上的完整性清单
 * （`fileExists()`/`read()`）失败时抛出的内部标记异常（阶段 18Q「安全
 * 巡检三页缺陷修复」第 3 条，见
 * ）。
 *
 * 只做类型标记，不携带任何来自对象存储的原始异常消息之外的信息——
 * `getPrevious()` 保留原始异常（通常是 League Flysystem 的
 * `UnableToCheckExistence`/`UnableToReadFile`，链上常见
 * `Aws\Exception\AwsException`/`GuzzleHttp\Exception\ConnectException`）
 * 供日志/排障使用，本类自身的 `getMessage()` 恒为固定的中文描述，不含
 * 对象存储的内部路径/凭据/端点信息，可以安全地直接写进
 * `integrity_scan.error_message`（见 `IntegrityScanService::markFailed()`
 * 消费方 {@see \app\common\job\Integrity\ScanJob}）或转成面向管理员的
 * 错误响应，不需要在上抛前再做一次脱敏。
 *
 * 目的是把"对象存储不可达/瞬时故障"与"清单确实不存在"（后者是
 * `exists()` 正常返回 `false`，不是异常）两种情形从类型层面区分开，
 * 让上层（`IntegrityScanService`）能分别降级：`GET /admin/safety/integrity`
 * 把 `manifest_available` 置为 `false`，`POST /admin/safety/integrity/scan`
 * 返回 422 `integrity_storage_unreachable`（区别于清单确实不存在的
 * `integrity_manifest_missing`），而不是让原始异常冒泡成 500。
 */
final class IntegrityStorageUnreachableException extends RuntimeException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('对象存储当前不可达，无法完成文件完整性清单操作', 0, $previous);
    }
}
