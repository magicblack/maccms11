<?php

declare(strict_types=1);

namespace app\common\buffer;

use InvalidArgumentException;
use think\facade\Config;

/**
 * `config/buffer.php` 静态注册表的只读访问（2026-09-11 计划「阶段 2D」2D1）。
 *
 * 只认注册表里出现过的 name/field；命令与队列任务遇到未登记的 name 直接
 * 抛异常报错退出，不做动态拼接（计划「组件」第 2 条）。
 */
final class BufferRegistry
{
    /**
     * @return array<int, string>
     */
    public function names(): array
    {
        return array_keys($this->all());
    }

    public function assertKnown(string $name): void
    {
        if (!array_key_exists($name, $this->all())) {
            throw new InvalidArgumentException("未登记的缓冲名：{$name}");
        }
    }

    /**
     * @return array<int, string>
     */
    public function fields(string $name): array
    {
        $this->assertKnown($name);

        /** @var array<int, string> */
        return $this->all()[$name]['fields'];
    }

    public function assertKnownField(string $name, string $field): void
    {
        if (!in_array($field, $this->fields($name), true)) {
            throw new InvalidArgumentException("缓冲 {$name} 未登记字段：{$field}");
        }
    }

    public function flusher(string $name): FlusherInterface
    {
        $this->assertKnown($name);

        /** @var class-string<FlusherInterface> $class */
        $class = $this->all()[$name]['flusher'];

        /** @var FlusherInterface */
        return app($class);
    }

    /**
     * @return array<string, array{fields: array<int, string>, flusher: class-string<FlusherInterface>}>
     */
    private function all(): array
    {
        /** @var array<string, array{fields: array<int, string>, flusher: class-string<FlusherInterface>}> */
        return (array) Config::get('buffer', []);
    }
}
