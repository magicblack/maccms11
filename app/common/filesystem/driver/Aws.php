<?php

declare(strict_types=1);

namespace app\common\filesystem\driver;

use Aws\CommandInterface;
use Aws\S3\S3Client;
use GuzzleHttp\Handler\CurlVersion;
use GuzzleHttp\Handler\StreamHandler;
use GuzzleHttp\Promise\PromiseInterface;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;
use League\Flysystem\AwsS3V3\PortableVisibilityConverter;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\Visibility;
use Psr\Http\Message\RequestInterface;
use think\filesystem\Driver;

/**
 * think-filesystem 的 S3 兼容对象存储驱动（规范第四章：上传入对象存储；
 * 2026-09-10 计划「think-filesystem 的 S3 驱动」）。
 *
 * think-filesystem 内置只有 Local 驱动（vendor/topthink/think-filesystem/src/
 * filesystem/driver/），`type=aws` 会因为 Manager::resolveClass()
 * （vendor/topthink/framework/src/think/Manager.php）找不到
 * `think\filesystem\driver\Aws` 而报 "Driver [aws] not supported"。
 * resolveClass() 对含 `\` 的 type 直接当完整类名使用，config/filesystem.php
 * 把 s3 盘的 `type` 配成本类全限定名即可接入，不需要额外注册点。
 *
 * 只用标准 S3 协议字段（key/secret/region/bucket/endpoint/
 * use_path_style_endpoint/url/visibility），不含任何对象存储厂商专有逻辑——
 * 换成 AWS S3 只改 `.env`，不改代码。
 *
 * **HTTP 超时（2026-09-18 独立审核第 1 轮 P1 排查结论）**：`S3Client`
 * 构造时只配了 `http.connect_timeout`（建连超时），**没有配
 * `http.timeout`（总传输超时）**——这是刻意的取舍，不是遗漏。本驱动是
 * `s3` 磁盘的**唯一**、**共享**适配器：阶段 7 的头像上传、阶段 12D 的
 * 备份上传、后续阶段的通用上传都走同一个 adapter 实例。建连是否快速与
 * 传输量无关，全局配 `connect_timeout` 对所有调用都是净收益；但总传输
 * 超时不能全局配——一个几百 MB 的合法上传可能要跑几分钟，配几秒的
 * `timeout` 会让它稳定失败，而这个后果在开发环境用小测试文件**跑不出
 * 症状**，正是典型的"平时无感、生产爆雷"。真正需要总传输超时兜底的
 * 场景（如仪表板对象存储用量探测，见 `ObjectStorageUsageProbe`）改为
 * 按单次调用通过 `s3Client()` 拿到底层客户端后自行附加 `@http.timeout`
 * command 级选项，不污染这个共享 adapter。
 * 普通 cURL 请求另设低速检测，默认连续低于 1 字节/秒 5 秒后退出；
 * `stream=true` 走 StreamHandler，并配 `http.read_timeout`（默认 15 秒）
 * 作为读停顿边界（StreamHandler 不接受 cURL 低速选项）。
 */
final class Aws extends Driver
{
    /**
     * @var array<string, mixed>
     */
    protected $config = [
        'key'                     => '',
        'secret'                  => '',
        'region'                  => 'us-east-1',
        'bucket'                  => '',
        'endpoint'                => '',
        'use_path_style_endpoint' => false,
        'url'                     => '',
        'visibility'              => Visibility::PUBLIC,
        'read_timeout'            => 15.0,
        'stall_timeout'           => 5,
    ];

    /**
     * 构造时保存的底层 `S3Client`，供 {@see self::s3Client()} 暴露。
     */
    private S3Client $client;

    protected function createAdapter(): FilesystemAdapter
    {
        $curlAvailable = CurlVersion::supportsCurlHandler() && (function_exists('curl_exec') || function_exists('curl_multi_exec'));
        $options       = [
            'credentials' => [
                'key'    => (string) $this->config['key'],
                'secret' => (string) $this->config['secret'],
            ],
            'region'                  => (string) $this->config['region'],
            'version'                 => 'latest',
            'use_path_style_endpoint' => (bool) $this->config['use_path_style_endpoint'],
            // 只配建连超时，不配总传输超时——理由见类文档。
            'http' => [
                'connect_timeout' => 3.0,
                'read_timeout'    => $this->readTimeout(),
            ],
            'http_handler' => self::createHttpHandler(
                \Aws\default_http_handler(),
                $this->stallTimeout(),
                $curlAvailable,
            ),
        ];

        $endpoint = (string) $this->config['endpoint'];

        if ($endpoint !== '') {
            $options['endpoint'] = $endpoint;
        }

        $client = new S3Client($options);
        // #1971：AWS 2023-04 起新建桶默认 BucketOwnerEnforced（禁 ACL）：不指定 ACL 或
        // bucket-owner-full-control 可接受，其它对象级 ACL（含 private）会被
        // AccessControlListNotSupported 拒绝；而 Flysystem 把
        // visibility=private 也映射成显式 ACL，草稿写入因此 500。只在本驱动创建的
        // 客户端上剥掉「恰好是 private」的 ACL，其它命令与其它 ACL 值不动。
        $client->getHandlerList()->appendBuild(self::dropDefaultPrivateAcl(), 'dropDefaultPrivateAcl');
        $this->client = $client;

        $visibility = new PortableVisibilityConverter((string) $this->config['visibility']);

        return new AwsS3V3Adapter($client, (string) $this->config['bucket'], '', $visibility);
    }

    /**
     * 在 SDK 的 build 阶段（请求已序列化、签名之前）把 ACL 恰为 `private` 的写命令
     * 改成「不发送 ACL」：显式 private 与 S3 默认对象 ACL 语义等价，去掉后对允许
     * ACL 的桶（RustFS/普通 S3）行为不变。
     *
     * 只处理 PutObject / CreateMultipartUpload / CopyObject 这三个草稿写入会经过的
     * 命令：`public-read` 等显式权限原样保留（用例 2），`PutObjectAcl` 不在此列——
     * 那是对「显式改权限」的明确请求，禁 ACL 桶上应继续如实报错，不能静默吞掉。
     * 异常、重试预算与对象 key 都不受影响。
     *
     * @return callable
     */
    private static function dropDefaultPrivateAcl(): callable
    {
        return static function (callable $next): callable {
            return static function (CommandInterface $command, ?RequestInterface $request = null) use ($next) {
                $droppable = in_array($command->getName(), ['PutObject', 'CreateMultipartUpload', 'CopyObject'], true);

                if ($droppable && ($command['ACL'] ?? null) === Visibility::PRIVATE) {
                    // Command 是不可变命名的 ArrayAccess（HasDataTrait::offsetUnset）
                    unset($command['ACL']);
                    if ($request instanceof RequestInterface && $request->hasHeader('x-amz-acl')) {
                        $request = $request->withoutHeader('x-amz-acl');
                    }
                }

                return $next($command, $request);
            };
        };
    }

    private function readTimeout(): float
    {
        $value = $this->config['read_timeout'] ?? 15.0;
        if (is_int($value) || is_float($value)) {
            return $value > 0 ? (float) $value : 15.0;
        }
        if (!is_string($value) || preg_match('/\A(?:[1-9][0-9]*|0\.[0-9]+)\z/D', $value) !== 1) {
            return 15.0;
        }

        $parsed = (float) $value;

        return $parsed > 0 && is_finite($parsed) ? $parsed : 15.0;
    }

    private function stallTimeout(): int
    {
        $value = $this->config['stall_timeout'] ?? 5;
        if (is_int($value)) {
            return $value >= 0 ? $value : 5;
        }
        if (!is_string($value) || preg_match('/\A[0-9]+\z/D', $value) !== 1) {
            return 5;
        }

        $digits  = ltrim($value, '0');
        $maximum = (string) PHP_INT_MAX;
        if (strlen($digits) > strlen($maximum) || (strlen($digits) === strlen($maximum) && strcmp($digits, $maximum) > 0)) {
            return 5;
        }

        return (int) $digits;
    }

    /**
     * @param callable(RequestInterface, array<string, mixed>): PromiseInterface<mixed, mixed> $downstream
     * @return callable(RequestInterface, array<string, mixed>): PromiseInterface<mixed, mixed>
     */
    private static function createHttpHandler(callable $downstream, int $stallTimeout, bool $curlAvailable): callable
    {
        $streamHandler = new StreamHandler();

        return static function (RequestInterface $request, array $options) use ($downstream, $stallTimeout, $curlAvailable, $streamHandler): PromiseInterface {
            if (!empty($options['stream'])) {
                unset($options['curl']);

                return $streamHandler($request, $options);
            }

            if ($curlAvailable && $stallTimeout > 0) {
                $options['curl'] = array_replace($options['curl'] ?? [], [
                    CURLOPT_LOW_SPEED_LIMIT => 1,
                    CURLOPT_LOW_SPEED_TIME  => $stallTimeout,
                ]);
            }

            return $downstream($request, $options);
        };
    }

    /**
     * 把底层 `S3Client` 暴露出去的最小出口，**仅供**需要对单次调用追加
     * 只影响那一次调用的 `@http` 选项（例如仪表板对象存储用量探测的总
     * 传输超时，见 `ObjectStorageUsageProbe`）时使用——不要绕过它做通用
     * 文件读写，通用读写一律走 Flysystem 的 `disk()` 接口（`__call()`
     * 转发到 `$this->filesystem`），不经过这个方法。
     */
    public function s3Client(): S3Client
    {
        return $this->client;
    }

    /**
     * 配套 {@see self::s3Client()} 使用：直接调用底层客户端时（不经过
     * `AwsS3V3Adapter`）需要自己传 bucket 名。
     */
    public function bucketName(): string
    {
        return (string) $this->config['bucket'];
    }

    /**
     * 配置了 `url` 时按 `rtrim(url,'/').'/'.ltrim(path,'/')` 拼接
     * （Driver::concatPathToUrl()，与 Local 驱动一致的规则），拼接前按段对
     * `path` 做 `rawurlencode`（'/' 是分隔符，不能被编码，所以要先按 '/' 拆开
     * 再逐段编码）——与 `url` 为空时回退的 adapter 公共 URL
     * （`S3Client::getObjectUrl()` 本身就会编码 key）保持一致的行为，否则空格、
     * 非 ASCII 字符、`?`/`#` 这类 URL 保留字符拼进配置的 `url` 时会产生一个
     * 语法不合法或语义错误的地址（审核第一轮第 1 条）。
     */
    public function url(string $path): string
    {
        $url = (string) $this->config['url'];

        if ($url === '') {
            return $this->filesystem->publicUrl($path);
        }

        $encodedPath = implode('/', array_map('rawurlencode', explode('/', ltrim($path, '/'))));

        return $this->concatPathToUrl($url, $encodedPath);
    }
}
