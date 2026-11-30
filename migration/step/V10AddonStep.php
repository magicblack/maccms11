<?php

declare(strict_types=1);

namespace migration\step;

use app\common\exception\ApiException;
use app\common\plugin\PluginManager;
use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\PhpArrayFileReader;
use migration\support\UnsafePhpArrayFileException;
use migration\support\V10SiteRoot;
use think\facade\Db;

/**
 * v10 自带插件（`addons/<slug>/`）迁移步骤的公共部分：站点根解析、`info.ini` 启用状态读取、照 v10 设置 v11 插件状态。
 *
 * **启用状态**：v10 的唯一来源是 `addons/<slug>/info.ini` 的 `state`（fastadmin `addons\Service::enable()` 写 1、`disable()` 写 0，
 * 目录存在即已安装；`application/extra/addons.php` 只是钩子缓存）。v10 读取处按 `$info['state'] == 1` 判断（`addons/adminloginbg/Adminloginbg.php:28`）。
 * v11 落点 `plugin.status`（0 未安装 / 1 已安装 / 2 已启用），一律经 `PluginManager` 的 install/enable/disable，不手写 `plugin` 表：
 *
 * | v10 | v11 |
 * |---|---|
 * | 目录不存在 | 不动 |
 * | `state == 1` | 安装（跑插件迁移）并启用 → 2 |
 * | 其它 | 安装、不启用 → 1；v11 已启用的停用回 1（以 v10 为准，v11 尚未发布，作者 2026-10-08） |
 *
 * `info.ini` 用 `parse_ini_file(…, INI_SCANNER_RAW)` 读，不执行任何代码。
 *
 * **插件配置** `addons/<slug>/config.php` 是 fastadmin 的 `[{name, title, value, …}, …]` 数组，v10 运行时取 `name => value`
 * （`think\Addons::getConfig()`）。出厂文件的 `title`/`tip` 写成 `lang('…')`，后台保存后被 `var_export()` 成纯字面量；
 * 读取时只把「`lang` + 单个字符串字面量」这一种调用换成那个字面量，其余照 `PhpArrayFileReader` 的 token 白名单，不 include。
 */
abstract class V10AddonStep implements Step
{
    public function __construct(
        protected readonly string $v10Root,
        protected readonly PluginManager $pluginManager,
    ) {
    }

    /** v10 `addons/` 下的目录名，也是 v11 的插件 slug（两者不同时覆写 {@see v11Slug()}）。 */
    abstract protected function slug(): string;

    /**
     * 承接这个 v10 插件的 v11 插件 slug。默认与 v10 目录名相同；v10 `addons/mpt`（AI 短视频）在 v11 是 `aivideo`
     * （v11 的 `mpt` 是会员付费点播，），由 {@see PluginMptStep} 覆写。
     */
    protected function v11Slug(): string
    {
        return $this->slug();
    }

    public function name(): string
    {
        return 'plugin_' . $this->slug();
    }

    protected function addonDir(string $root): string
    {
        return $root . '/addons/' . $this->slug();
    }

    protected function resolveRoot(Report $report): ?string
    {
        return V10SiteRoot::resolve($this->v10Root, $this->name(), $report);
    }

    /**
     * @return bool|null v10 是否启用；null = 插件目录不存在或 `info.ini` 读不出 `state`（已写报告）
     */
    protected function v10Enabled(string $root, Report $report): ?bool
    {
        $dir = $this->addonDir($root);
        if (!is_dir($dir)) {
            $report->info($this->name(), ReportCode::V10_PLUGIN_MIGRATED, 'addons/' . $this->slug(), 0, 'v10 站点没有安装这个插件，v11 插件状态不动');

            return null;
        }

        $ini   = is_file($dir . '/info.ini') ? @parse_ini_file($dir . '/info.ini', false, INI_SCANNER_RAW) : false;
        $state = is_array($ini) ? ($ini['state'] ?? null) : null;
        if (!is_string($state)) {
            $report->warn($this->name(), ReportCode::V10_PLUGIN_VALUE_SKIPPED, 'addons/' . $this->slug() . '/info.ini', 'state', '读不出 info.ini 的 state，v11 插件状态不动；请在 v11 后台「插件」按 v10 的状态启用或停用');

            return null;
        }

        // v10 `$info['state'] == 1`：数字串按数值比，非数字串不等于 1（PHP 8）。
        $state = trim($state);

        return is_numeric($state) && (float) $state === 1.0;
    }

    /**
     * @return array<string, mixed>|null `name => value`；null = 文件缺失或不安全（已写报告）
     */
    protected function addonConfig(string $root, Report $report): ?array
    {
        $source = 'addons/' . $this->slug() . '/config.php';
        $path   = $this->addonDir($root) . '/config.php';
        if (!is_file($path)) {
            $report->warn($this->name(), ReportCode::V10_PLUGIN_VALUE_SKIPPED, $source, 0, '缺少 config.php，插件配置不迁');

            return null;
        }

        try {
            $size = filesize($path);
            $code = $size !== false && $size <= 2 * 1024 * 1024 ? file_get_contents($path) : false;
            if ($code === false) {
                throw new UnsafePhpArrayFileException('文件无法读取或超过 2 MiB');
            }
            $items = PhpArrayFileReader::parse(self::inlineLangCalls($code));
        } catch (UnsafePhpArrayFileException $e) {
            $report->error($this->name(), ReportCode::V10_CONFIG_FILE_UNSAFE, $source, 0, $e->getMessage());

            return null;
        }

        $config = [];
        foreach ($items as $item) {
            if (is_array($item) && is_string($item['name'] ?? null) && array_key_exists('value', $item)) {
                $config[$item['name']] = $item['value'];
            }
        }

        return $config;
    }

    /** 把 `lang('字面量')` 换成 `'字面量'`；别的调用原样保留，交给白名单拒绝。 */
    private static function inlineLangCalls(string $code): string
    {
        $tokens = token_get_all($code);
        $out    = '';
        $count  = count($tokens);
        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];
            if (is_array($token) && $token[0] === \T_STRING && strtolower($token[1]) === 'lang') {
                $next = [];
                for ($j = $i + 1; $j < $count && count($next) < 3; ++$j) {
                    if (!is_array($tokens[$j]) || $tokens[$j][0] !== \T_WHITESPACE) {
                        $next[] = $j;
                    }
                }
                if (count($next) === 3 && $tokens[$next[0]] === '(' && is_array($tokens[$next[1]]) && $tokens[$next[1]][0] === \T_CONSTANT_ENCAPSED_STRING && $tokens[$next[2]] === ')') {
                    $out .= $tokens[$next[1]][1];
                    $i = $next[2];

                    continue;
                }
            }
            $out .= is_array($token) ? $token[1] : $token;
        }

        return $out;
    }

    /**
     * 照 v10 设置 v11 插件状态；必要时先安装（建插件自己的表）。
     */
    protected function applyState(bool $enabled, Report $report): void
    {
        $slug   = $this->v11Slug();
        $status = (int) (Db::name('plugin')->where('slug', $slug)->value('status') ?? 0);

        try {
            if ($status === 0) {
                $this->pluginManager->install($slug);
                $status = 1;
            }
            if ($enabled && $status !== 2) {
                $this->pluginManager->enable($slug);
            } elseif (!$enabled && $status === 2) {
                $this->pluginManager->disable($slug);
            }
        } catch (ApiException $e) {
            $report->warn($this->name(), ReportCode::V10_PLUGIN_VALUE_SKIPPED, 'addons/' . $this->slug() . '/info.ini', 'state', "设置 v11 插件 {$slug} 的状态失败（{$e->getMessage()}），请在 v11 后台「插件」手工处理");

            return;
        }

        $report->info($this->name(), ReportCode::V10_PLUGIN_MIGRATED, 'addons/' . $this->slug() . '/info.ini', 'state', $enabled ? "v10 已启用，v11 插件 {$slug} 已安装并启用" : "v10 未启用，v11 插件 {$slug} 已安装、未启用");
    }
}
