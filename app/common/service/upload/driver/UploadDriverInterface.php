<?php

declare(strict_types=1);

namespace app\common\service\upload\driver;

/**
 * v10 上传驱动（`application/common/extend/upload/<Mode>.php::submit()`，）。
 *
 * 调用时机：文件已经写进对象存储并登记 annex（{@see \app\common\service\upload\UploadService::publish()}）。
 * 驱动只拿到内存里的字节与对象键，不碰节点本地磁盘（无状态铁律；要中转只能用 `temp` 盘）。
 */
interface UploadDriverInterface
{
    /**
     * 把 `$bytes` 推到远端，远端相对路径用 `$key`（同 v10 `<驱动 url>/<相对路径>`）。
     *
     * @return string|null 成功返回远端绝对地址（http/https）；失败返回 null（调用方回落对象存储地址，同 v10 驱动失败返回原相对路径）
     */
    public function submit(string $key, string $bytes, string $mime): ?string;
}
