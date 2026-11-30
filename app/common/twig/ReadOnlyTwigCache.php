<?php

declare(strict_types=1);

namespace app\common\twig;

use Twig\Cache\FilesystemCache;

/**
 * 运行期只读的 Twig 编译缓存。
 *
 * 产物由构建期的 `php think theme:compile` 写入；运行期只读取。目录里没有、或产物比模板源文件旧（`auto_reload` 判新）时，
 * Twig 在内存里编译并 `eval`，`write()` 不往节点本地磁盘落任何东西。
 *
 * `Environment::loadTemplate()` 编译完会先 `write()` 再 `load()` 同一个键，指望读回刚写的新产物；这里没写，
 * 那次 `load()` 读到的就是判新没通过的旧产物，类一旦定义就不会再 `eval` 新代码，页面会是旧内容。
 * 所以 `write()` 过的键在本实例里记下，之后 `load()` 跳过它。
 */
final class ReadOnlyTwigCache extends FilesystemCache
{
    /** @var array<string, true> 本实例里判新没通过、不得再加载的产物 */
    private array $stale = [];

    public function load(string $key): void
    {
        if (!isset($this->stale[$key])) {
            parent::load($key);
        }
    }

    public function write(string $key, string $content): void
    {
        $this->stale[$key] = true;
    }
}
