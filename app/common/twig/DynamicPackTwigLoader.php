<?php

declare(strict_types=1);

namespace app\common\twig;

use InvalidArgumentException;
use Twig\Loader\FilesystemLoader;
use Twig\Loader\LoaderInterface;
use Twig\Source;

/**
 * 动态模板包专用 Twig loader：把「内建包写法」的包名前缀映射回扁平缓存根。
 *
 * 内建包：`FilesystemLoader` 根是 `theme/`，模板写
 * `{% extends 'default/_layout.twig' %}` → 落盘 `theme/default/_layout.twig`。
 *
 * 动态包：物化缓存根是 `runtime/.../theme_packages/{active}/{version}/`，
 * 文件扁平落在包根（`_layout.twig`），包名已体现在目录路径里。若仍用裸
 * `FilesystemLoader($versionRoot)`，`extends 'default/_layout.twig'` 会去找
 * `{versionRoot}/default/_layout.twig` 而失败。
 *
 * 本 loader 在查找名前若以 `{packName}/` 开头则剥掉该前缀，再交给内部
 * `FilesystemLoader`——提升为动态包时 1:1 拷贝、不改写 Twig 源码的既定
 * 口径（见阶段 19 设计文档订正 2）才能真正成立。
 */
final class DynamicPackTwigLoader implements LoaderInterface
{
    private readonly string $prefix;

    public function __construct(
        private readonly FilesystemLoader $inner,
        string $packName,
    ) {
        if ($packName === '' || str_contains($packName, '/') || str_contains($packName, '\\') || str_contains($packName, "\0")) {
            throw new InvalidArgumentException('DynamicPackTwigLoader 的包名非法：' . $packName);
        }

        $this->prefix = $packName . '/';
    }

    public function getSourceContext(string $name): Source
    {
        $resolved = $this->resolve($name);
        $inner    = $this->inner->getSourceContext($resolved);

        // 保留调用方传入的逻辑名（含包名前缀），错误栈与调试更可读。
        return new Source($inner->getCode(), $name, $inner->getPath());
    }

    public function getCacheKey(string $name): string
    {
        return $this->inner->getCacheKey($this->resolve($name));
    }

    public function isFresh(string $name, int $time): bool
    {
        return $this->inner->isFresh($this->resolve($name), $time);
    }

    public function exists(string $name): bool
    {
        return $this->inner->exists($this->resolve($name));
    }

    private function resolve(string $name): string
    {
        if (str_starts_with($name, $this->prefix)) {
            return substr($name, strlen($this->prefix));
        }

        return $name;
    }
}
