<?php

declare(strict_types=1);

namespace app\common\service\seo;

use think\facade\Filesystem;

/**
 * 单个域名的 sitemap 分片累积/落盘（阶段 14「SEO、静态化、多域名」计划
 * 任务包 14C，取舍 4）。从 `SitemapBuildService` 抽成独立的有状态小对象
 * （而不是在方法内用按引用捕获的闭包维护可变状态）——PHPStan 对"多个
 * 闭包共享同一组 `use (&$x)` 引用变量"这种写法的类型收窄支持很差，会把
 * 后续闭包里的赋值当作"不可能发生"从而报一串连锁的假阳性（严格比较恒真/
 * 死代码/恒假比较），改成一个有明确属性类型的对象后这类假阳性自然消失，
 * 顺带也更容易读。
 */
final class SitemapShardBuffer
{
    /** @var array<int, string> */
    private array $urls = [];

    private int $bytes = 0;

    private int $shardNumber = 0;

    private int $totalUrls = 0;

    public function __construct(
        private readonly string $domain,
        private readonly int $urlLimit,
        private readonly int $byteLimit,
    ) {
    }

    public function append(string $loc): void
    {
        $entryBytes = self::entryByteSize($loc);

        if ($this->urls !== [] && (count($this->urls) >= $this->urlLimit || $this->bytes + $entryBytes > $this->byteLimit)) {
            $this->flush();
        }

        $this->urls[] = $loc;
        $this->bytes += $entryBytes;
        $this->totalUrls++;
    }

    /**
     * 把当前缓冲区写成一个新分片文件；缓冲区为空时不产生空分片。
     */
    public function flush(): void
    {
        if ($this->urls === []) {
            return;
        }

        $this->shardNumber++;
        Filesystem::disk('s3')->write(SitemapObjectKeys::shardKey($this->domain, $this->shardNumber), self::renderUrlset($this->urls));

        $this->urls  = [];
        $this->bytes = 0;
    }

    public function shardNumber(): int
    {
        return $this->shardNumber;
    }

    public function totalUrls(): int
    {
        return $this->totalUrls;
    }

    /**
     * @return array<int, string> 已写入的分片 key 列表（升序）
     */
    public function shardKeys(): array
    {
        $keys = [];
        for ($i = 1; $i <= $this->shardNumber; $i++) {
            $keys[] = SitemapObjectKeys::shardKey($this->domain, $i);
        }

        return $keys;
    }

    private static function entryByteSize(string $loc): int
    {
        return strlen(self::urlEntryXml($loc));
    }

    /**
     * @param array<int, string> $locs
     */
    private static function renderUrlset(array $locs): string
    {
        $body = '';
        foreach ($locs as $loc) {
            $body .= self::urlEntryXml($loc);
        }

        return '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . $body . '</urlset>';
    }

    private static function urlEntryXml(string $loc): string
    {
        return '<url><loc>' . htmlspecialchars($loc, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</loc></url>';
    }
}
