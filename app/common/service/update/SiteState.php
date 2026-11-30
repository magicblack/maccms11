<?php

declare(strict_types=1);

namespace app\common\service\update;

/**
 * 站点侧验签门控需要的当前事实（协议 §5.2–§5.3、§7.3）。全部由调用方从
 * 共享存储/运行环境读取后传入；本服务不读配置、不读本地文件、不建任何状态。
 */
final class SiteState
{
    /**
     * @param int|null $highestSequence 站点该通道已记录的最高 sequence（防重放）
     * @param int      $schemaVersion   站点当前迁移版本上限
     */
    public function __construct(
        public readonly string $currentVersion,
        public readonly ?int $highestSequence = null,
        public readonly int $schemaVersion = 0,
        public readonly string $phpVersion = PHP_VERSION,
        public readonly string $db = 'mysql',
        public readonly string $web = 'frankenphp',
    ) {
    }
}
