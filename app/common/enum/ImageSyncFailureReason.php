<?php

declare(strict_types=1);

namespace app\common\enum;

use app\common\service\collect\InvalidImageException;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkException;
use app\common\service\http\ResponseTooLargeException;
use Throwable;

/**
 * 图片同步（本地化）失败归类（阶段 18T「图片本地化与附件台账工具」计划
 * §1.1，与 `app\common\enum\CollectCheckError` 同一取舍）：
 * `image_sync_failure.reason` 只允许写下面固定归类词之一，绝不写异常
 * message——远程地址常带 query 串，异常 message 里可能原样带出，写进一个
 * 会被列表/详情接口回显的列等于泄露信息。
 *
 * `classify()` 是 `app\common\job\Collect\ImageJob`（既有）与
 * `app\common\job\Image\LocalizeJob`（本包新增）共用的唯一分类入口，两条
 * 路径调用的都是同一个 `RemoteImageFetcher::fetch()`，异常类型集合完全
 * 一致；未落在这四类里的异常（理论上不应出现，`fetch()` 只抛这四种加上
 * 底层 Filesystem 写入异常）归为 `Unknown`，不抛出、不中断任务——本枚举
 * 服务的是后台任务的容错分类，不是像 `CollectCheckError` 那样服务于一次
 * 手工连通性检测，遇到未预期的异常类型时让任务继续处理下一条记录，比
 * 中断整个任务更符合"最佳努力的后台补充下载"这个定位（同 `ImageJob`
 * 类文档）。
 */
enum ImageSyncFailureReason: string
{
    /** 出站安全拦截：目标地址被 SafeHttpClient 判定落在私网/回环/保留地址段。 */
    case Blocked = 'blocked';
    /** 网络层错误：超时、连接失败、5xx。 */
    case Network = 'network';
    /** 响应体超过大小上限。 */
    case TooLarge = 'too_large';
    /** 响应内容不是受支持的真实图片类型。 */
    case InvalidImage = 'invalid_image';
    /** 未落在以上四类里的异常（含底层存储写入失败等），兜底归类。 */
    case Unknown = 'unknown';

    public static function classify(Throwable $e): self
    {
        return match (true) {
            $e instanceof BlockedUrlException       => self::Blocked,
            $e instanceof NetworkException          => self::Network,
            $e instanceof ResponseTooLargeException => self::TooLarge,
            $e instanceof InvalidImageException     => self::InvalidImage,
            default                                 => self::Unknown,
        };
    }
}
