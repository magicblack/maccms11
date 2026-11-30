<?php

declare(strict_types=1);

namespace app\common\service\plugin\market;

use app\common\filesystem\driver\Aws;
use RuntimeException;
use think\facade\Filesystem;

final class PluginManagementReader
{
    private readonly float $deadline;

    public function __construct()
    {
        $this->deadline = microtime(true) + 30.0;
    }

    public function read(string $key): string
    {
        $remaining = $this->deadline - microtime(true);
        if ($remaining <= 0) {
            throw new RuntimeException('Plugin management read deadline exceeded');
        }
        $disk = Filesystem::disk('s3');
        if (!$disk instanceof Aws) {
            throw new RuntimeException('Plugin management requires S3 storage');
        }
        $result = $disk->s3Client()->getObject([
            'Bucket'   => $disk->bucketName(), 'Key' => $key,
            '@http'    => ['timeout' => min(10.0, $remaining), 'connect_timeout' => min(3.0, $remaining)],
            '@retries' => 0,
        ]);

        return (string) $result['Body'];
    }
}
