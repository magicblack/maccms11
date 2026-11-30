<?php

declare(strict_types=1);

namespace app\common\plugin;

/**
 * 插件声明自己服务于哪一个主题目录（与 template.active、模板市场 dir 相同）。
 */
interface PluginThemeBinding
{
    public function themeDir(): string;
}
