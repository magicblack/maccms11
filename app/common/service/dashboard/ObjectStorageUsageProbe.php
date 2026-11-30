<?php

declare(strict_types=1);

namespace app\common\service\dashboard;

use app\common\filesystem\driver\Aws;
use RuntimeException;
use think\facade\Filesystem;

/**
 * 对象存储用量的默认实现（阶段 12「后台管理全集」计划任务包 12B，设计要求
 * C）：遍历默认磁盘 `s3`（RustFS，经既有 `Filesystem::disk('s3')` S3 兼容
 * 客户端，同 12D 备份上传复用的同一套接入）下的全部对象，累加对象数与
 * 字节数。
 *
 * **S3 协议没有"直接问用量"的接口**（不像本地文件系统有 `du`），精确用量
 * 只能靠遍历 `ListObjectsV2` 累加——对象数很大时这个遍历本身可能很慢。
 * 因此本类设了两个独立的止损上限，先到先停，并把结果标记为
 * `approximate=true`（不是精确值，只是"扫到这里为止"的累计）：
 *
 * - 对象数上限 {@see self::DEFAULT_MAX_OBJECTS}：避免对象数百万级时把
 *   整个 `dashboard:refresh` 命令拖得很久；
 * - 墙钟时间上限 {@see self::DEFAULT_MAX_SECONDS}：即使对象数不多，单个
 *   对象存储服务响应变慢（网络抖动）时同样要止损，不能让一次刷新命令
 *   无限期挂着。
 *
 * 两个上限都不是"失败"——命中上限只是把 `approximate` 标记为
 * `true`，调用方仍然拿到一个（截止到扫描中止时刻的）有意义的下限估计值，
 * 不是 0 或 null。真正的失败（连不上对象存储、鉴权错误等）以抛异常的
 * 形式交给调用方处理（接口 docblock），这里不做任何 catch。
 *
 * **排查结论（2026-09-18 独立审核第 1 轮 P1）：只有墙钟检查是不够的。**
 * {@see self::DEFAULT_MAX_SECONDS} 只在**每处理完一个 item 之后**才判断
 * 一次；如果单次底层 HTTP 请求（`ListObjectsV2`）本身网络挂起、迟迟不
 * 返回，这个检查根本没有机会被执行到——5 秒止损形同虚设。审核实测确认
 * 了这一点：`app\common\filesystem\driver\Aws` 构造 `S3Client` 时没有
 * 配任何 HTTP 超时，AWS SDK 默认不超时。而 scheduler 是单个 shell 循环
 * 顺序调用，`dashboard:refresh` 一旦卡住会把它后面的
 * `buffer:flush`/`vod:publish-due`/`user:expire-vip`/
 * `collect:dispatch-due`/`push:dispatch-due` 全部拖住。
 *
 * 修复没有给 `Aws` 驱动整体配一个全局总传输超时——那会是共享 adapter
 * （阶段 7 头像上传、12D 备份上传等都走同一个实例）的全局配置，等于给
 * 所有合法的大文件上传也配了一个几秒的超时，让它们稳定失败（这个后果在
 * 开发环境用小测试文件是跑不出症状的）。改为：本类不经过
 * `Filesystem::disk('s3')->listContents()`（那条路径走
 * `AwsS3V3Adapter` 内部共享的 `$options`），而是通过
 * `Aws::s3Client()` 拿到底层 `S3Client`，自己发 `ListObjectsV2`
 * 分页请求，按**这一次调用**附加 `@http.timeout`（AWS SDK 的
 * command 级选项，只影响这一次请求，不影响 adapter 的其它调用）。
 * `Aws::createAdapter()` 仍然全局配了 `http.connect_timeout`（建连
 * 超时，与传输量无关，全局配是安全的）——两层超时分工明确，互不越界。
 *
 * `@http.timeout` 取值与 {@see self::DEFAULT_MAX_SECONDS} 保持同一
 * 量级（构造函数覆盖两者时应当同步覆盖，测试之外不需要关心这一点）：
 * 墙钟检查负责"扫得完但扫太多/扫太久"，HTTP 超时负责"单次请求本身没
 * 响应"，两者合起来才是完整的止损，缺一不可。
 */
final class ObjectStorageUsageProbe implements ObjectStorageUsageProbeInterface
{
    /** 单次扫描最多累计这么多个对象，超过即止损并标记 approximate。 */
    private const DEFAULT_MAX_OBJECTS = 20000;

    /** 单次扫描墙钟时间上限（秒），超过即止损并标记 approximate。 */
    private const DEFAULT_MAX_SECONDS = 5;

    /**
     * 两个上限可通过构造函数覆盖，唯一目的是测试能在不真的灌一万多个对象
     * 的前提下验证"命中上限即止损并标记 approximate"这条分支——生产环境
     * 从不传这两个参数，落到上面两个默认值。
     */
    public function __construct(
        private readonly int $maxObjects = self::DEFAULT_MAX_OBJECTS,
        private readonly float $maxSeconds = self::DEFAULT_MAX_SECONDS,
    ) {
    }

    public function collect(): array
    {
        $disk = Filesystem::disk('s3');

        if (!$disk instanceof Aws) {
            // `config/filesystem.php` 里 's3' 磁盘的 type 恒为
            // \app\common\filesystem\driver\Aws::class，正常情况下这个分支
            // 不会走到；留着是为了不对 disk() 的静态返回类型（基类 Driver）
            // 做未经检查的向下类型假设——s3Client()/bucketName() 只有 Aws
            // 才有。真走到这里说明磁盘配置被改成了别的驱动，这是真正的
            // "探测失败"，交给调用方走旁路降级，不在这里吞掉。
            throw new RuntimeException("s3 磁盘驱动不是预期的 Aws 类型，无法获取 s3Client() 探测对象存储用量，实际类型：" . $disk::class);
        }

        $count       = 0;
        $bytes       = 0;
        $approximate = false;
        $deadline    = microtime(true) + $this->maxSeconds;

        // 不经过 Filesystem::disk('s3')->listContents()（即
        // AwsS3V3Adapter::retrievePaginatedListing()）：那条路径的 $options
        // 是这个磁盘全部调用共享的 adapter 级配置，在那里加超时会变成
        // 全局总传输超时，见 Aws 类文档「HTTP 超时」的踩坑记录。这里改为
        // 直接用底层 S3Client 发 ListObjectsV2 分页请求，按这一次调用附加
        // `@http.timeout`，只影响这一次探测，不影响其它调用（上传等）。
        $paginator = $disk->s3Client()->getPaginator('ListObjectsV2', [
            'Bucket' => $disk->bucketName(),
            '@http'  => ['timeout' => $this->maxSeconds],
        ]);

        foreach ($paginator as $page) {
            /** @var mixed $contentsRaw */
            $contentsRaw = $page->get('Contents');
            $contents    = is_array($contentsRaw) ? $contentsRaw : [];

            foreach ($contents as $item) {
                if (!is_array($item)) {
                    continue;
                }

                $count++;
                $bytes += (int) ($item['Size'] ?? 0);

                if ($count >= $this->maxObjects || microtime(true) >= $deadline) {
                    $approximate = true;

                    break 2;
                }
            }
        }

        return ['object_count' => $count, 'bytes' => $bytes, 'approximate' => $approximate];
    }
}
