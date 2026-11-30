<?php

declare(strict_types=1);

namespace app\common\service;

use Closure;
use think\facade\Log;

final class AppVersionService
{
    /** @var Closure(): mixed */
    private readonly Closure $environmentReader;

    /** @var Closure(string): void */
    private readonly Closure $warningLogger;

    private readonly string $versionFile;

    /**
     * @param (Closure(): mixed)|null     $environmentReader
     * @param (Closure(string): void)|null $warningLogger
     */
    public function __construct(?string $versionFile = null, ?Closure $environmentReader = null, ?Closure $warningLogger = null)
    {
        $this->versionFile       = $versionFile       ?? app()->getRootPath() . 'VERSION';
        $this->environmentReader = $environmentReader ?? static function (): mixed {
            foreach (['APP_VERSION', 'PHP_APP_VERSION'] as $key) {
                $value = getenv($key);
                if ($value !== false) {
                    return $value;
                }
            }

            $values = app()->env->get();

            return $values['APP_VERSION'] ?? null;
        };
        $this->warningLogger = $warningLogger ?? static function (string $message): void {
            Log::record($message, 'warning');
        };
    }

    public function version(): string
    {
        $environment = ($this->environmentReader)();
        if ($environment !== null) {
            if ($this->isValid($environment)) {
                return (string) $environment;
            }
            ($this->warningLogger)('程序版本环境值无效');
        }

        if (!file_exists($this->versionFile)) {
            return 'dev';
        }
        if (!is_file($this->versionFile) || !is_readable($this->versionFile)) {
            ($this->warningLogger)('版本文件不可读');

            return 'dev';
        }

        $handle = @fopen($this->versionFile, 'rb');
        if ($handle === false) {
            ($this->warningLogger)('版本文件不可读');

            return 'dev';
        }
        try {
            $line = @fgets($handle);
        } finally {
            fclose($handle);
        }

        $version = $line === false ? '' : trim($line);
        if ($this->isValid($version)) {
            return $version;
        }
        ($this->warningLogger)('版本文件值无效');

        return 'dev';
    }

    private function isValid(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9A-Za-z._+-]{1,64}\z/', $value) === 1;
    }
}
