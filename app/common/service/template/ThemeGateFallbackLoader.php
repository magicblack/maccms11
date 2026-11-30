<?php

declare(strict_types=1);

namespace app\common\service\template;

use Twig\Loader\LoaderInterface;
use Twig\Source;

/**
 * 供 {@see ThemeGate::checkCompile()} 使用的隔离 Loader：`GATE_TEMPLATE_NAME`
 * 这一个名字返回被编辑文件的真实内容，其它任何名字（`{% extends %}`/
 * `{% include %}` 引用的同一模板包内其它文件，本次调用天然拿不到）一律
 * 返回空字符串——只要这些占位目标本身不含任何标签/过滤器/函数（空字符串
 * 显然不含），沙箱策略检查对它们必然通过，不会掩盖被编辑文件本身的
 * 违规，也不会因为"目标模板不存在"而在渲染阶段直接 `LoaderError`（那不是
 * 本类要检测的问题，见 `ThemeGate::checkCompile()` 方法文档）。
 */
final class ThemeGateFallbackLoader implements LoaderInterface
{
    public const GATE_TEMPLATE_NAME = '__gate__';

    public function __construct(private readonly string $gateContent)
    {
    }

    public function getSourceContext(string $name): Source
    {
        return new Source($name === self::GATE_TEMPLATE_NAME ? $this->gateContent : '', $name);
    }

    public function exists(string $name): bool
    {
        return true;
    }

    public function getCacheKey(string $name): string
    {
        return $name === self::GATE_TEMPLATE_NAME ? self::GATE_TEMPLATE_NAME . ':' . $this->gateContent : $name;
    }

    public function isFresh(string $name, int $time): bool
    {
        return true;
    }
}
