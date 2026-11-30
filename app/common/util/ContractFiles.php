<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 运行时读取契约文件的定位。
 *
 * 契约的唯一来源是 `docs/contracts/`，但发布脚本 `docker/release/release.sh` 会把 `docs/` 当开发物删掉——
 * 运行时要读契约的端点（`GET /openapi/v1/spec`、`GET /admin/api-doc/openapi`）在线上就读不到文件。发布构建在删开发物
 * 之前把要用的契约复制到 `app/common/resource/contracts/`（该目录已 gitignore，只出现在发布包里）；这里优先读那份，
 * 不存在时读 `docs/contracts/`（开发与测试环境）。
 */
final class ContractFiles
{
    public const BUNDLE_DIR = 'app/common/resource/contracts';

    public const SOURCE_DIR = 'docs/contracts';

    /** 发布构建要复制的契约（`release.sh` 照此清单复制，改这里要同步改那里）。 */
    public const BUNDLED = ['openapi.yaml', 'legacy-entrypoints.md'];

    /**
     * @param string $rootPath 以 `/` 结尾的项目根目录（`App::getRootPath()`）
     */
    public static function path(string $rootPath, string $name): string
    {
        $bundled = $rootPath . self::BUNDLE_DIR . '/' . $name;
        if (is_file($bundled)) {
            return $bundled;
        }

        return $rootPath . self::SOURCE_DIR . '/' . $name;
    }
}
