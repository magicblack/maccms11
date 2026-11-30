<?php

declare(strict_types=1);

namespace app\common\service\database;

use app\common\service\http\NetworkErrorKind;
use Aws\Exception\AwsException;
use GuzzleHttp\Exception\ConnectException;
use Throwable;

/**
 * 备份/还原任务里对象存储读写失败的分类（阶段 12「后台管理全集」计划
 * 任务包 12D，v11 取舍 3）：沿用阶段 8 `NetworkErrorKind` 的分类范式——
 * 连接层失败/服务端 5xx 判定为可重试的网络抖动，其余（含 4xx、校验和
 * 不符等数据类错误）判定为不可重试。
 *
 * ：远程 S3 的「请求到达但没按时跑完」以 `RequestTimeout`
 * （HTTP 400）返回，限流类以 `Throttling`/`SlowDown` 返回——这两类码先从
 * 状态码判定里摘出来按可重试处理，4xx 业务拒绝（鉴权、桶不存在）仍不重试。
 *
 * `Filesystem::disk('s3')` 底层是 `League\Flysystem\AwsS3V3Adapter`，
 * 失败时抛 `UnableToWriteFile`/`UnableToReadFile` 等，`getPrevious()`
 * 链上通常能找到 `Aws\Exception\AwsException`（S3 返回过响应，
 * `getStatusCode()` 可读）或 `GuzzleHttp\Exception\ConnectException`
 * （请求根本没拿到响应）。沿 `getPrevious()` 链查找，找不到已知类型时
 * 返回 `null`（不重试，交给调用方判定为失败）。
 */
final class ObjectStorageErrorClassifier
{
    /**
     * ：S3 在「请求已到达服务端但没在服务端时限内跑完」时回 `RequestTimeout`（HTTP 400），
     * 与 cURL 28 低速/超时同级，属于重发一次就可能成功的抖动，不是业务拒绝。
     */
    private const TIMEOUT_CODES = ['RequestTimeout', 'RequestTimeoutException'];

    /** 服务端主动限流或短暂不可用的错误码（多为 503/500，也可能是 400 的 `Throttling`），退避重试可恢复。 */
    private const THROTTLE_CODES = [
        'SlowDown',
        'Throttling',
        'ThrottlingException',
        'RequestLimitExceeded',
        'TooManyRequestsException',
        'InternalError',
        'ServiceUnavailable',
    ];

    public static function classify(Throwable $e): ?NetworkErrorKind
    {
        $cause = $e;
        while ($cause !== null) {
            if ($cause instanceof ConnectException) {
                return NetworkErrorKind::ConnectionFailed;
            }

            if ($cause instanceof AwsException) {
                $code   = (string) $cause->getAwsErrorCode();
                $status = $cause->getStatusCode();

                // ：这两类错误码优先按「可重试」判定——`RequestTimeout` 是 HTTP 400，
                // 只看状态码会被当成业务拒绝以致一次抖动就把失败抛给站长；限流码同理。
                if (in_array($code, self::TIMEOUT_CODES, true)) {
                    return NetworkErrorKind::Timeout;
                }
                if (in_array($code, self::THROTTLE_CODES, true)) {
                    return NetworkErrorKind::ServerError;
                }

                if ($status === null) {
                    return NetworkErrorKind::ConnectionFailed;
                }

                if ($status >= 500 || $status === 408 || $status === 429) {
                    return NetworkErrorKind::ServerError;
                }

                // 其余 4xx（AccessDenied、NoSuchBucket、InvalidArgument…）是业务拒绝，重试也不会变好。
                return null;
            }

            $cause = $cause->getPrevious();
        }

        return null;
    }
}
