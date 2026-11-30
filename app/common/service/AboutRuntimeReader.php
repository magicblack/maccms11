<?php

declare(strict_types=1);

namespace app\common\service;

use Closure;
use Composer\InstalledVersions;
use think\App;
use Throwable;

final class AboutRuntimeReader
{
    /** @var Closure(string): (string|false) */
    private readonly Closure $iniReader;

    /** @var Closure(): ?string */
    private readonly Closure $composerReader;

    /**
     * @param (Closure(string): (string|false))|null $iniReader
     * @param (Closure(): ?string)|null            $composerReader
     */
    public function __construct(?Closure $iniReader = null, ?Closure $composerReader = null)
    {
        $this->iniReader      = $iniReader      ?? static fn (string $key): string|false => ini_get($key);
        $this->composerReader = $composerReader ?? static fn (): ?string => InstalledVersions::getVersion('topthink/framework');
    }

    public function maxUpload(): ?string
    {
        $enabled = ($this->iniReader)('file_uploads');
        if ($enabled === false || !filter_var($enabled, FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }

        $limit = ($this->iniReader)('upload_max_filesize');

        return $limit === false ? '' : $limit;
    }

    public function thinkphpVersion(): string
    {
        try {
            $version = ($this->composerReader)();
        } catch (Throwable) {
            return App::VERSION;
        }

        return $version === null || $version === '' ? App::VERSION : $version;
    }
}
