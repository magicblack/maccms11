<?php

declare(strict_types=1);

namespace app\common\service\template;

/**
 * 模板包内文件路径的共享白名单校验（阶段 19「模板/主题管理」计划任务包
 * TPL-1，设计文档第 3.1/3.2/3.5 节）。
 *
 * 设计文档明确要求"这条校验必须抽成一个共享函数，在线编辑、市场安装
 * 解压、AI 生成三个入口共用同一份"——本类是那个共享函数的落点。TPL-1
 * 只有"在线编辑"与"广告位"两个入口在用，后续批次（市场安装/AI 生成）
 * 复用本类，不另写一份。
 *
 * **允许编辑的文件类型（与设计文档 3.2 节字面表述的一处偏离，理由见
 * 「实现记录」）**：设计文档 3.2 节原文写"收紧为 `html/**\/*.twig` 与
 * `asset/**\/*.css` 两类，与 `ThemeGenerator::sanitizeFiles()` 一致"——
 * 但 `ThemeGenerator` 那份约定是给 AI **全新生成**的主题用的，本仓库
 * 现有内建包（`theme/default/`）用的是完全不同的**扁平根目录**布局
 * （`vod.twig`/`_layout.twig` 直接落在包根目录，靠
 * `{% extends 'default/_layout.twig' %}` 这类写死的相对路径互相引用，
 * 没有 `html/` 这一层）。3.1 节"在线编辑把内建包提升为动态包"这条路径
 * 要求提升前后 `{relpath}` 逐字节不变（否则包内全部 `extends`/`include`
 * 相对路径引用都要跟着重写，那是一次脆弱的 Twig 源码文本改写，本包不
 * 承担这个风险）。因此改为：`.twig` 允许出现在**除 `asset/` 前缀之外的
 * 任意路径**（与内建包现状的扁平布局兼容，也兼容将来某个模板包自己在
 * 内部分子目录），`.css` 仍然只允许 `asset/**\/*.css`——两者的公共前提
 * 都是先过 {@see isSafeRelpath()} 与双重扩展名黑名单。 照 v10
 * `Template::info()` 的 `html/htm/js/xml` 白名单补上 `asset/**\/*.js` 与任意路径的 `.xml`（v11 没有 `.html` 模板，对应的是
 * `.twig`）；`.js`/`.xml`/`.css` 保存前另过 {@see TemplateEditContentGuard}（拦服务端代码），`.twig` 仍走 ThemeGate。
 * 广告脚本目录跟随配置 `template.ads_dir`（{@see isAdsScript()} 的 `$adsDir`）。
 *
 * **路径穿越防护**：拒绝 `..`、空字节、反斜杠、绝对路径（以 `/` 开头）、
 * 任意空分段（连续 `//`、开头/结尾 `/`）——这一步在任何文件系统/对象
 * 存储调用之前完成，被拒绝的值从未被拼进任何 key（同
 * `TemplateListService`「路径穿越与非法名称防护」一节的既定做法）。
 *
 * **双重扩展名黑名单**：白名单本身已经排除了 `php`/`phtml`/`phar`/`inc`
 * 这类可执行扩展名，这里额外显式复核一遍（同
 * `ThemeGenerator::extractZipSafely()` 的"双重保险"思路），防止将来
 * 白名单被不小心放宽时失去这道最后防线。
 */
final class TemplateFilePathGuard
{
    private const DANGEROUS_EXTENSIONS = ['php', 'phtml', 'phar', 'inc'];

    private function __construct()
    {
    }

    /**
     * 通用在线编辑入口是否接受 `$relpath`：`asset/` 之外任意路径的 `.twig`、`asset/**\/*.css`、`asset/**\/*.js`，以及任意路径的
     * `.xml`。
     */
    public static function isEditable(string $relpath): bool
    {
        if (!self::isSafeRelpath($relpath)) {
            return false;
        }

        if (self::hasDangerousExtension($relpath)) {
            return false;
        }

        if (str_ends_with($relpath, '.xml')) {
            return true;
        }

        if (str_starts_with($relpath, 'asset/')) {
            return str_ends_with($relpath, '.css') || str_ends_with($relpath, '.js');
        }

        return str_ends_with($relpath, '.twig');
    }

    /**
     * 广告位脚本专属通道：仅 `asset/{$adsDir}/{name}.js`（不含子目录；`$adsDir` 是配置 `template.ads_dir`， 照 v10
     * `Template::ads()` 按 `ads_dir` 定位；`$name` 由调用方另按 `^[A-Za-z0-9_-]{1,60}$` 校验）。
     */
    public static function isAdsScript(string $relpath, string $adsDir = 'ads'): bool
    {
        if (!self::isSafeRelpath($relpath)) {
            return false;
        }

        if (self::hasDangerousExtension($relpath)) {
            return false;
        }

        if (!str_starts_with($relpath, 'asset/' . $adsDir . '/') || !str_ends_with($relpath, '.js')) {
            return false;
        }

        // 不允许 asset/ads/ 下还有子目录（`asset/ads/x/y.js`）——广告位是
        // 扁平的文件列表，与 v10 `Template::ads()` 的 UI 语义一致。
        return substr_count($relpath, '/') === 2;
    }

    public static function adsRelpath(string $name, string $adsDir = 'ads'): string
    {
        return "asset/{$adsDir}/{$name}.js";
    }

    /** 广告位文件名白名单（不含扩展名），供控制器/Service 校验 URL 里的 `{name}`。 */
    public static function isValidAdsName(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,60}\z/', $name) === 1;
    }

    /**
     * 纯路径安全性判断（不涉及扩展名/前缀白名单）：不含 `..` 分段、空字节、
     * 反斜杠，不以 `/` 开头/结尾，不含空分段。供 {@see isEditable()}/
     * {@see isAdsScript()} 复用，也供后续批次（市场安装 zip 解压、AI 生成）
     * 直接调用。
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
     * 任一路径段含 php 系扩展名（后面跟 `.` 或结尾）即拒绝：含双重扩展名 `x.php.xml`（ 放开 js/xml 后补齐，
     * 与 {@see TemplatePackageFileGuard::reject()} 同一口径）。
     */
    private static function hasDangerousExtension(string $relpath): bool
    {
        return preg_match('/\.(?:' . implode('|', self::DANGEROUS_EXTENSIONS) . ')\d?(?:\.|\/|\z)/i', $relpath) === 1;
    }
}
