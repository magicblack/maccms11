<?php

declare(strict_types=1);

namespace app\common\service\plugin;

use app\common\service\http\SafeHttpClient;
use think\facade\Cache;
use think\facade\Log;
use Throwable;

/**
 * 旧版插件目录 `api.maccms.com/addon/index` 的只读展示信息（，照 v10 `Addon::fetchLegacyOnlineCatalog()`，
 * `application/admin/controller/Addon.php:163-219`）。只用于给本地插件列表补空的展示字段，不提供任何安装能力。
 *
 * 照 v10：结果缓存 600 秒，拉取失败也缓存空结果（外站不可达时不必每次列表请求都再等一轮超时）；最多取 2000 行，名称须
 * `^[a-z][a-z0-9_]{0,31}$`（v10 `AddonSecureInstaller::isValidName()`），文本去标签、去控制字符并按 v10 长度截断，图片地址只收
 * `http(s)://` 或站内单斜杠路径。
 *
 * 与 v10 不同：缓存走共享缓存（Valkey），不落节点本地；出站经 `SafeHttpClient`（SSRF 防线、不跟随重定向、2 MB 上限），
 * 超时 3 秒 / 5 秒（v10 10 / 20 秒）——列表请求同步等待它，不能被挂住的外站拖住。任何异常都吞掉并返回空数组，列表照常返回。
 */
final class LegacyAddonCatalogService
{
    public const URL = 'https://api.maccms.com/addon/index';

    public const CACHE_KEY = 'plugin:legacy_addon_catalog';

    public const CACHE_TTL = 600;

    private const MAX_ROWS = 2000;

    private const MAX_BYTES = 2097152;

    public function __construct(private readonly SafeHttpClient $http)
    {
    }

    /**
     * @return array<string, array{name: string, title: string, intro: string, author: string, version: string, image: string, price: string}> 名称 => 展示信息
     */
    public function catalog(): array
    {
        try {
            $cached = Cache::get(self::CACHE_KEY);
            if (is_array($cached)) {
                /** @var array<string, array{name: string, title: string, intro: string, author: string, version: string, image: string, price: string}> $cached */
                return $cached;
            }
        } catch (Throwable $exception) {
            Log::warning('旧插件目录缓存读取失败：' . $exception::class);

            return [];
        }

        $catalog = $this->fetch();
        try {
            Cache::set(self::CACHE_KEY, $catalog, self::CACHE_TTL);
        } catch (Throwable $exception) {
            Log::warning('旧插件目录缓存写入失败：' . $exception::class);
        }

        return $catalog;
    }

    /** @return array<string, array{name: string, title: string, intro: string, author: string, version: string, image: string, price: string}> */
    private function fetch(): array
    {
        try {
            $body = $this->http->get(self::URL, self::MAX_BYTES, [], 3.0, 5.0, false)->body;
        } catch (Throwable $exception) {
            // ：文件日志只保留 warning 及以上；远程目录不可用（降级返回空列表）
            // 属于需要留痕的失败，继续用 info 记录会被级别过滤掉。
            Log::warning('旧插件目录不可用：' . $exception::class);

            return [];
        }
        $json = json_decode($body, true);
        if (!is_array($json) || !is_array($json['rows'] ?? null)) {
            return [];
        }

        $catalog = [];
        foreach ($json['rows'] as $row) {
            if (count($catalog) >= self::MAX_ROWS) {
                break;
            }
            if (!is_array($row) || empty($row['name']) || !is_scalar($row['name'])) {
                continue;
            }
            $name = strtolower(trim((string) $row['name']));
            if (preg_match('/^[a-z][a-z0-9_]{0,31}$/', $name) !== 1) {
                continue;
            }
            $catalog[$name] = [
                'name'    => $name,
                'title'   => self::text($row['title'] ?? $name, 120),
                'intro'   => self::text($row['intro'] ?? '', 500),
                'author'  => self::text($row['author'] ?? '', 64),
                'version' => self::text($row['version'] ?? '', 32),
                'image'   => self::image($row['image'] ?? ''),
                'price'   => self::text($row['price'] ?? '0.00', 16),
            ];
        }

        return $catalog;
    }

    /** v10 `sanitizeLegacyText()`：去标签、去 NUL/回车/换行、按字符截断。 */
    private static function text(mixed $value, int $max): string
    {
        if (!is_scalar($value)) {
            return '';
        }
        $text = str_replace(["\0", "\r", "\n"], '', trim(strip_tags((string) $value)));

        return mb_substr($text, 0, $max);
    }

    /** v10 `sanitizeLegacyImageUrl()`：只收 http(s) 绝对地址或站内单斜杠路径（拒绝协议相对 `//`），且不超过 500 字符。 */
    public static function image(mixed $value): string
    {
        if (!is_scalar($value)) {
            return '';
        }
        $url = trim((string) $value);
        if ($url === '' || strlen($url) > 500) {
            return '';
        }
        if (preg_match('#^https?://#i', $url) === 1) {
            return $url;
        }

        return $url[0] === '/' && ($url[1] ?? '') !== '/' ? $url : '';
    }
}
