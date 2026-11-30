<?php

declare(strict_types=1);

namespace app\common\util;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\template\DynamicTemplatePackRegistry;
use app\common\service\template\TemplatePackageKeys;
use app\common\service\TemplateListService;
use Aws\Exception\AwsException;
use think\facade\Filesystem;
use Throwable;

/**
 * Page Builder 主题判定：内建包只读磁盘 `theme/{dir}/info.ini` 的 `pb_enabled`；
 * 动态包另可在 `info.ini` 缺标时，用 manifest 是否含 PB 产物目录兜底（不影响内建 kanju 等）。
 */
final class TemplatePackPbMeta
{
    private function __construct()
    {
    }

    public static function isPageBuilderTheme(
        string $dir,
        TemplateListService $templateListService,
        DynamicTemplatePackRegistry $registry,
    ): bool {
        if (!TemplateListService::isValidName($dir)) {
            return false;
        }

        if ($templateListService->builtinPackRoot($dir) !== null) {
            // 内建包只认磁盘 `theme/{dir}/info.ini`：磁盘缺失/读不到即 false，
            // 绝不因为对象存储里有同名包或残留文件而把内建主题判成 PB。
            return self::builtinPbEnabled($dir, $templateListService);
        }

        $raw = self::readDynamicInfoIni($dir, $registry);
        if ($raw !== null) {
            $state = self::pbEnabledState($raw);
            if ($state !== null) {
                // 显式 pb_enabled=0/1 都是最终答案，不能再被 manifest 启发式覆盖。
                return $state;
            }
        }

        return self::dynamicPackManifestLooksLikePb($dir, $registry);
    }

    public static function assertPageBuilderTheme(
        string $dir,
        TemplateListService $templateListService,
        DynamicTemplatePackRegistry $registry,
        ErrorCode $errorCode = ErrorCode::ThemeDesignRequiresPbTheme,
    ): void {
        if (!self::isPageBuilderTheme($dir, $templateListService, $registry)) {
            throw new ApiException($errorCode);
        }
    }

    private static function builtinPbEnabled(string $dir, TemplateListService $templateListService): bool
    {
        $builtinPath = $templateListService->basePath() . '/' . $dir . '/info.ini';
        if (!is_file($builtinPath)) {
            return false;
        }

        return self::pbEnabledState((string) file_get_contents($builtinPath)) === true;
    }

    private static function readDynamicInfoIni(string $dir, DynamicTemplatePackRegistry $registry): ?string
    {
        if (!$registry->exists($dir)) {
            return null;
        }
        $version = $registry->currentVersion($dir);
        if ($version === null) {
            return null;
        }
        try {
            return (string) Filesystem::disk('s3')->read(TemplatePackageKeys::fileKey($dir, $version, 'info.ini'));
        } catch (Throwable $e) {
            if (self::isMissingObject($e)) {
                return null;
            }

            // 读不到 ≠ 没有写 pb_enabled：超时、5xx、鉴权失败时若继续走 manifest 兜底，
            // 会把显式 pb_enabled=0 的动态包误判成 PB，进而放行主题设计写入口。
            throw new ApiException(ErrorCode::DependencyUnavailable);
        }
    }

    /** 只有对象存储明确回答“这个 key 不存在”时，才允许把 info.ini 当作缺省。 */
    private static function isMissingObject(Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if (!$cause instanceof AwsException) {
                continue;
            }

            $code = (string) $cause->getAwsErrorCode();
            if ($code === 'NoSuchBucket') {
                return false;
            }
            if ($cause->getStatusCode() === 404 || in_array($code, ['NoSuchKey', 'NotFound'], true)) {
                return true;
            }
        }

        return false;
    }

    /** `pb_enabled` 的三态：true / false（显式关闭）/ null（该键缺省，允许动态包走 manifest 兜底）。 */
    private static function pbEnabledState(string $raw): ?bool
    {
        foreach (preg_split("/\r\n|\n|\r/", $raw) ?: [] as $line) {
            if (!str_contains($line, '=')) {
                continue;
            }
            [$k, $v] = explode('=', $line, 2);
            if (trim($k) !== 'pb_enabled') {
                continue;
            }

            return in_array(strtolower(trim($v)), ['1', 'true', 'yes', 'on'], true);
        }

        return null;
    }

    /**
     * 仅非内建动态包：`e2e-pb-*` 等 starter 复制出来但 info.ini 未写 pb_enabled 的历史包。
     */
    private static function dynamicPackManifestLooksLikePb(string $dir, DynamicTemplatePackRegistry $registry): bool
    {
        if (!$registry->exists($dir)) {
            return false;
        }
        $version = $registry->currentVersion($dir);
        if ($version === null) {
            return false;
        }
        $manifest = $registry->readManifest($dir, $version);
        if ($manifest === null || $manifest === []) {
            return false;
        }
        foreach (array_keys($manifest) as $path) {
            if (str_starts_with($path, 'page-builder-components/')) {
                return true;
            }
        }

        return false;
    }
}
