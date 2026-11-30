<?php

declare(strict_types=1);

namespace app\common\service\upload;

use RuntimeException;
use Throwable;

/**
 * `AnnexStorageProbeInterface` 的实现读取对象存储失败时抛出的内部标记
 * 异常（阶段 18T「图片本地化与附件台账工具」计划 §2，同
 * `app\common\service\security\IntegrityStorageUnreachableException`
 * 的既定写法：只做类型标记，`getMessage()` 恒为固定中文描述，不含对象
 * 存储内部路径/凭据/端点信息，可以安全地直接写进任务表的
 * `error_message` 或转成错误响应）。
 *
 * `AnnexToolService` 捕获后统一转成 422
 * `ErrorCode::IntegrityStorageUnreachable`——复用 18Q 新增的错误码，
 * 语义完全一致（"对象存储当前不可达"），不新开一个同义的错误码。
 */
final class AnnexStorageUnreachableException extends RuntimeException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('对象存储当前不可达，无法完成附件台账工具操作', 0, $previous);
    }
}
