<?php

declare(strict_types=1);

namespace app\common\service\plugin\market;

/**
 * 市场插件包内文件路径的安全校验（阶段 19「插件在线安装」计划任务包
 * PLG-1，设计文档第 3.3 节）。
 *
 * **不复用 `app\common\service\template\TemplateFilePathGuard`**：那个类
 * 专属模板域（扩展名白名单是 `.twig`/`asset/**\/*.css`，明确排除
 * `.php`），语义上和插件域（必须**允许** `.php`，因为插件代码本身就是
 * PHP）相反，跨域直接调用一个以"模板"命名空间命名的类会造成语义混淆。
 * 核心的"相对路径安全性"判断（不含 `..`、空字节、反斜杠、绝对路径、
 * 空分段）逻辑与 `TemplateFilePathGuard::isSafeRelpath()` 一致，属于
 * ~20 行的通用文件系统安全常识，直接复制一份，不引入跨域耦合。
 *
 * **本类比 `TemplateFilePathGuard` 多两层检查**，对应设计文档 3.3 节
 * 明确要求的"路径穿越（`../`、绝对路径、符号链接）一律拒绝"：
 * - {@see isSafeRelpath()}：manifest 里的 relpath 字符串本身的静态校验
 *   （拼本地文件系统路径之前，即 `DynamicTemplatePackCache` 现有的纵深
 *   防御做法）。
 * - {@see isContainedRealpath()}：文件**已经**落盘之后，对"最终解析出的
 *   真实路径是否仍在预期的版本根目录之内"做一次运行时复核——覆盖
 *   `isSafeRelpath()` 无法覆盖的场景：relpath 字符串本身不含 `..`，但
 *   落盘后是一个指向版本根目录之外的**符号链接**（例如插件包内某个
 *   文件本身就是一个提前布置好的 symlink，`is_link()` 会先命中；即便
 *   将来 relpath 校验有疏漏，这一层复核也能兜底）。这一层是运行时自
 *   动加载器 require 前的最后一道防线，不是写入侧一次性校验就够。
 */
final class PluginFilePathGuard
{
    private function __construct()
    {
    }

    /**
     * 纯路径安全性判断：不含 `..` 分段、空字节、反斜杠，不以 `/` 开头/
     * 结尾，不含空分段。供 manifest 校验器与本地缓存物化逐条复用。
     */
    public static function isSafeRelpath(string $relpath): bool
    {
        if ($relpath === '') {
            return false;
        }

        if (str_contains($relpath, "\0")) {
            return false;
        }

        if (str_contains($relpath, '\\')) {
            return false;
        }

        if (str_starts_with($relpath, '/') || str_ends_with($relpath, '/')) {
            return false;
        }

        foreach (explode('/', $relpath) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    /**
     * 运行时加载最后一道防线：`$file` 不是符号链接，且其真实路径确实
     * 落在 `$root`（版本根目录，已 `realpath()` 规范化）之内。`$file`
     * 不存在、`$root` 不存在，或真实路径逃逸出 `$root`，一律返回
     * `false`——由调用方（自动加载器）据此拒绝 `require`。
     */
    public static function isContainedRealpath(string $file, string $root): bool
    {
        if (is_link($file)) {
            return false;
        }

        $realRoot = realpath($root);
        if ($realRoot === false) {
            return false;
        }

        $realFile = realpath($file);
        if ($realFile === false) {
            return false;
        }

        return $realFile === $realRoot || str_starts_with($realFile, $realRoot . DIRECTORY_SEPARATOR);
    }
}
