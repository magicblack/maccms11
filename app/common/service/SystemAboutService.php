<?php

declare(strict_types=1);

namespace app\common\service;

use think\Request;

final class SystemAboutService
{
    public function __construct(private readonly AppVersionService $versionService, private readonly AboutRuntimeReader $runtimeReader)
    {
    }

    /**
     * @return array{app: array{name: string, copyright: string, url: string, license: string, version: string}, runtime: array{php_os: string, server_software: string, http_host: string, max_upload: ?string, server_date: string, php_version: string, thinkphp_version: string}}
     */
    public function about(Request $request): array
    {
        return [
            'app' => [
                'name'      => (string) config('about.name', ''),
                'copyright' => (string) config('about.copyright', ''),
                'url'       => (string) config('about.url', ''),
                'license'   => (string) config('about.license', ''),
                'version'   => $this->versionService->version(),
            ],
            'runtime' => [
                'php_os'           => PHP_OS,
                'server_software'  => (string) $request->server('SERVER_SOFTWARE', ''),
                'http_host'        => $request->host(),
                'max_upload'       => $this->runtimeReader->maxUpload(),
                'server_date'      => date('Y-m-d'),
                'php_version'      => PHP_VERSION,
                'thinkphp_version' => $this->runtimeReader->thinkphpVersion(),
            ],
        ];
    }
}
