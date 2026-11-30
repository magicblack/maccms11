<?php

declare(strict_types=1);

namespace app\common\service\tools;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;

final class SiteShortcutService
{
    public function __construct(private readonly ConfigService $configService)
    {
    }

    /** @return array{content: string, filename: string, disposition: string} */
    public function download(string $name, string $url, string $host): array
    {
        $this->assertName($name);
        $this->assertUrl($url);
        if (empty($name)) {
            $site = $this->configService->get('site');
            $name = (string) $site['name'];
            $url  = (string) $site['url'];
            if ($url === '') {
                $url = 'https://' . $host;
            }
            $this->assertName($name);
            $this->assertUrl($url);
        }
        if (substr($url, 0, 4) !== 'http') {
            $url = 'http://' . $url;
        }

        $name     = str_replace(['"', '/', '\\'], '', $name);
        $filename = ($name === '' ? 'download' : $name) . '.url';
        $content  = "[InternetShortcut]\r\nURL=" . $url . "\r\nIDList=\r\nIconIndex=1\r\n[{000214A0-0000-0000-C000-000000000046}]\r\nProp3=19,2\r\n";

        return [
            'content'     => $content,
            'filename'    => $filename,
            'disposition' => 'attachment; filename="download.url"; filename*=UTF-8\'\'' . rawurlencode($filename),
        ];
    }

    private function assertName(string $name): void
    {
        if (preg_match('/[\x00-\x1f\x7f]/', $name) === 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }

    private function assertUrl(string $url): void
    {
        if (preg_match('/[\x00-\x1f\x7f]/', $url) === 1) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
    }
}
