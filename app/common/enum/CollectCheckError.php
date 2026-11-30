<?php

declare(strict_types=1);

namespace app\common\enum;

use app\common\service\collect\CollectParseException;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkException;
use app\common\service\http\ResponseTooLargeException;
use InvalidArgumentException;
use Throwable;

/**
 * 资源站健康检测失败归类（阶段 18M「资源站健康检测」计划 §3.2，硬约束）：
 * `collect.check_error` 只允许写下面四个固定归类词之一，绝不写异常
 * message——资源站 `url` 常带 query 串（含 `appid`/`appkey`），异常
 * message 里极可能原样带出，写进一个会被列表/详情接口回显的列，等于把
 * secret 复制进响应体。四个归类词与
 * `app\admin\controller\Collect::fetchFromSource()` 现有的异常映射同源
 * （均统一映射到 `collect_source_unreachable`，不区分具体原因回给调用
 * 方）——本枚举只是把"具体是哪一类"这层信息单独存一份供健康检测圆点/
 * 列表展示使用，不改变 502 响应本身的信息量。
 *
 * `classify()` 是手动检测（`Collect::testConnection()`）与自动检测
 * （`app\common\job\Collect\HealthCheckJob`）共用的唯一分类入口，两条
 * 路径的异常类型集合必须与 `fetchFromSource()` 捕获的联合类型完全一致，
 * 否则会有异常类型漏分类、直接冒泡成未捕获异常。
 */
enum CollectCheckError: string
{
    /** 出站安全拦截：目标地址被 SafeHttpClient 判定落在私网/回环/保留地址段。 */
    case Blocked = 'blocked';
    /** 网络层错误：超时、连接失败、5xx。 */
    case Network = 'network';
    /** 响应体超过大小上限。 */
    case TooLarge = 'too_large';
    /** 响应无法解析（JSON/XML 均不合法，或缺少必需的 list/page 结构）。 */
    case Parse = 'parse';

    public static function classify(Throwable $e): self
    {
        return match (true) {
            $e instanceof BlockedUrlException       => self::Blocked,
            $e instanceof NetworkException          => self::Network,
            $e instanceof ResponseTooLargeException => self::TooLarge,
            $e instanceof CollectParseException     => self::Parse,
            default                                 => throw new InvalidArgumentException('未知的健康检测异常类型：' . $e::class),
        };
    }
}
