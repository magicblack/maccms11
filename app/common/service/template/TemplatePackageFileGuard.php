<?php

declare(strict_types=1);

namespace app\common\service\template;

/**
 * 模板市场整包安装的文件级校验（，TPL-2；v10 对应 `TemplateCloudService::extractZipSafely()` 与 `installPackage()` 里的
 * php 系扩展名拒绝、`html/` 必须存在，`application/common/util/TemplateCloudService.php:483-573`，v11 在其上收紧成**白名单**）。
 *
 * 与在线编辑的 {@see TemplateFilePathGuard::isEditable()} 是两套口径：在线编辑只允许 `.twig`、`.xml` 与 `asset/**` 下的 `.css`/`.js`，
 * 整包安装还要容纳图片、字体与 `info.ini` / `config.defaults.json`。路径安全（`..`、绝对路径、反斜杠、空字节）复用
 * `TemplateFilePathGuard::isSafeRelpath()`，不另写第二份。
 *
 * 白名单（其余一律拒绝）：
 * - `.twig`：`asset/` 之外的任意路径；
 * - `asset/**`：`.css`、`.js`、`.png`、`.jpg`、`.jpeg`、`.gif`、`.webp`、`.ico`、`.svg`、`.woff`、`.woff2`、`.ttf`、`.otf`、`.eot`、`.json`、
 *   `.properties`。`asset/**` 下 `.js` 放行（照 v10，作者 2026-10-08 裁定，：v10 默认模板自带 98 个 `asset/js/*.js`）；
 *   `.eot`、`.json`、`.properties` 同样是 v10 默认模板自带的字体、lottie 动画与语言文件。发给浏览器时由网关加 `nosniff`（见
 *   `docs/contracts/admin-template.md`「整包文件白名单」）；
 * - `.xml`：任意路径；
 * - 包根的 `info.ini`（v10 主题元信息，只做展示、不解析执行）、`config.defaults.json` 与 `config.defaults.json.example`（v10 默认模板自带的示例）。
 *
 * 以下是 v10 没有的拒绝规则（类 2 安全，正常模板包不受影响）：任一路径段含 php 系扩展名（`.php`、`.phtml`、`.phar`、`.inc`，含双重扩展名
 * `x.php.png`）、隐藏文件（`.` 开头）、`web.config` 一律拒绝；`.svg` 内容含 `<script`、`on*=` 事件属性、`javascript:` 拒绝；
 * `asset/` 之外只放行 `.twig` 与 `.xml`；整包必须含 `html/` 且其中至少一个 `.twig`。
 */
final class TemplatePackageFileGuard
{
    private const ASSET_EXTENSIONS = ['css', 'js', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'ico', 'svg', 'woff', 'woff2', 'ttf', 'otf', 'eot', 'json', 'properties'];

    private const ROOT_FILES = ['info.ini', 'config.defaults.json', 'config.defaults.json.example'];

    private function __construct()
    {
    }

    /**
     * 单个文件是否允许进包；返回 null 表示允许，否则返回拒绝原因（给日志用，不回显给调用方）。
     */
    public static function reject(string $relpath, string $content): ?string
    {
        if (!TemplateFilePathGuard::isSafeRelpath($relpath)) {
            return 'unsafe_path';
        }

        foreach (explode('/', $relpath) as $segment) {
            if (str_starts_with($segment, '.')) {
                return 'hidden_file';
            }
            if (strtolower($segment) === 'web.config') {
                return 'server_config_file';
            }
            // 任一段里出现 `.php` / `.phtml` / `.phar` / `.inc`（后面跟 `.` 或结尾）：含双重扩展名 `x.php.png`。
            if (preg_match('/\.(?:php\d?|phtml|phar|inc)(?:\.|\z)/i', $segment) === 1) {
                return 'dangerous_extension';
            }
        }

        $ext = strtolower(pathinfo($relpath, PATHINFO_EXTENSION));

        if (in_array($relpath, self::ROOT_FILES, true)) {
            return null;
        }

        if ($ext === 'xml') {
            return TemplateEditContentGuard::hasServerCode($content) ? 'xml_server_code' : null;
        }

        if (str_starts_with($relpath, 'asset/')) {
            if (!in_array($ext, self::ASSET_EXTENSIONS, true)) {
                return 'extension_not_allowed';
            }
            if ($ext === 'svg' && preg_match('/<script|[\s\/"\']on[a-z]+\s*=|javascript:/i', $content) === 1) {
                return 'svg_active_content';
            }

            return null;
        }

        return $ext === 'twig' ? null : 'extension_not_allowed';
    }

    /**
     * 整包校验：每个文件过 {@see reject()}，且必须含 `html/` 下至少一个 `.twig`。
     *
     * @param array<string, string> $files relpath => 内容
     *
     * @return string|null null 通过；否则第一个拒绝原因（形如 `<relpath>: <原因>` 或 `missing_html`）
     */
    public static function rejectPackage(array $files): ?string
    {
        $hasHtml = false;
        foreach ($files as $relpath => $content) {
            $reason = self::reject((string) $relpath, $content);
            if ($reason !== null) {
                return $relpath . ': ' . $reason;
            }
            // `html/` 下通过 reject() 的文件只可能是 `.twig`（asset/ 之外只放行 twig），所以不必再单独判扩展名。
            if (str_starts_with((string) $relpath, 'html/')) {
                $hasHtml = true;
            }
        }

        return $hasHtml ? null : 'missing_html';
    }

    /**
     * zip 顶层恰好多包一层目录时剥掉（v10 `resolvePackageRoot()` 同样容忍）：所有文件都在同一个顶层目录下、没有顶层文件，
     * 且该目录不是 `html` / `asset`（那是包自己的结构）。
     *
     * @param array<string, string> $files
     *
     * @return array<string, string>
     */
    public static function unwrap(array $files): array
    {
        $top = null;
        foreach (array_keys($files) as $relpath) {
            $slash = strpos((string) $relpath, '/');
            if ($slash === false) {
                return $files;
            }
            $segment = substr((string) $relpath, 0, $slash);
            if ($top !== null && $top !== $segment) {
                return $files;
            }
            $top = $segment;
        }
        if ($top === null || $top === 'html' || $top === 'asset') {
            return $files;
        }

        $result = [];
        foreach ($files as $relpath => $content) {
            $result[substr((string) $relpath, strlen($top) + 1)] = $content;
        }

        return $result;
    }
}
