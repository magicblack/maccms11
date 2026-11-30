<?php

declare(strict_types=1);

namespace app\common\service\upload\driver;

use think\App;

/**
 * `upload.mode` → 上传驱动。
 *
 * 内建驱动由各驱动 issue往 {@see self::builtin()} 里加；没有登记的名字返回 null，调用方照 v10「类不存在原样返回」回落对象存储。
 * `local`/`remote` 不是驱动。容器单例，测试可用 {@see register()} 挂替身。
 */
final class UploadDriverRegistry
{
    /** @var array<string, UploadDriverInterface> */
    private array $registered = [];

    public function __construct(private readonly App $app)
    {
    }

    public function register(string $name, UploadDriverInterface $driver): void
    {
        $this->registered[$name] = $driver;
    }

    public function has(string $name): bool
    {
        return isset($this->registered[$name]) || isset(self::builtin()[$name]);
    }

    public function get(string $name): ?UploadDriverInterface
    {
        if (isset($this->registered[$name])) {
            return $this->registered[$name];
        }
        $class = self::builtin()[$name] ?? null;
        if ($class === null) {
            return null;
        }

        return $this->registered[$name] = $this->app->make($class);
    }

    /**
     * @return array<string, class-string<UploadDriverInterface>>
     */
    private static function builtin(): array
    {
        return [
            'ftp'     => FtpDriver::class,
            'qiniu'   => QiniuDriver::class,
            'upyun'   => UpyunDriver::class,
            's3'      => S3UploadDriver::class,
            'weibo'   => WeiboDriver::class,
            'uomg'    => UomgDriver::class,
            'alibaba' => AlibabaDriver::class,
        ];
    }
}
