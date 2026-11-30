<?php

declare(strict_types=1);

namespace app\common\service\upload;

/**
 * 附件台账工具（verify/init/scan）对存储的最小访问面（阶段 18T「图片
 * 本地化与附件台账工具」计划 §2）。抽成接口供测试注入替身——同计划
 * 文档「用可注入的 fetcher/存储替身，不打真实网络」的要求，不依赖真实
 * S3 兼容服务也能验证三个工具的业务逻辑。
 *
 * 存储不可达（连接失败、鉴权错误等）时三个方法一律抛
 * `AnnexStorageUnreachableException`，由 `AnnexToolService` 收窄成
 * 422 `integrity_storage_unreachable`（复用 18Q 新增的错误码，见该类
 * 文档「已知限制」）。
 */
interface AnnexStorageProbeInterface
{
    /**
     * @throws AnnexStorageUnreachableException
     */
    public function exists(string $disk, string $path): bool;

    /**
     * 分页列举 `$prefix` 前缀下的对象（供 `scan` 工具预览用）。
     *
     * @return array{keys: list<array{path: string, size: int}>, next_token: ?string}
     *
     * @throws AnnexStorageUnreachableException
     */
    public function list(string $disk, string $prefix, ?string $continuationToken, int $maxKeys): array;

    /**
     * 对象的字节数（供 `init`/`scan` 执行阶段补登台账时取 `annex.size`），
     * 对象不存在时返回 `null`，不抛异常——"对象已不存在"是执行阶段
     * 正常的"安全跳过"分支，不是存储故障。
     *
     * @throws AnnexStorageUnreachableException
     */
    public function size(string $disk, string $path): ?int;
}
