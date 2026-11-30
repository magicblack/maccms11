<?php

declare(strict_types=1);

namespace migration\step;

use app\common\exception\ApiException;
use app\common\plugin\PluginManager;
use app\common\service\ConfigService;
use app\common\service\plugin\adminloginbg\AdminLoginBgImageService;
use migration\Report;
use migration\ReportCode;
use think\facade\Config;
use think\facade\Db;
use think\facade\Filesystem;

/**
 * v10 `addons/adminloginbg`（后台登录背景图）→ v11 `adminloginbg` 插件。启用状态见 {@see V10AddonStep}。
 *
 * v10 配置 `addons/adminloginbg/config.php`（fastadmin 的 `[{name, value, …}]` 数组）只有两项，读取点 `Adminloginbg.php:28-38`：
 *
 * | v10 | v11 |
 * |---|---|
 * | `mode=fixed` + `image`（站点根下的相对路径） | `plugin_adminloginbg_image` 一行（引用该图的 `annex`，启用、`sort=0`）；`plugin.adminloginbg` 图源 `upload`、`mode=random`（只有一张图，随机即固定） |
 * | `mode=random` / `daily` | 不写图片：v10 取外部壁纸站 `img.infinitynewtab.com` 的图，v11 照搬为图源 `wallpaper` + 同名 `mode`，报 info |
 *
 * **图片文件**：`image` 去掉开头的 `/` 作为对象键（与 `upload_files` 步骤同一口径：对象键 = v10 相对路径）。默认磁盘已有同路径的 `annex`
 * （`upload_files` 已搬过的 `upload/…`）直接引用；没有的话从 v10 站点根读文件写进默认磁盘并登记 `annex`——插件自带目录、`static/` 下的图都走这条。
 * 外链、路径含 `..`、文件不在站点根内、不是 jpg/png/gif/webp、超过 20 MiB 都不写，报 warn。图片行经 `AdminLoginBgImageService::create()` 写入（含 MIME 校验与附件引用登记）。
 *
 * 幂等：同一 `annex_id` 已有图片行时不再插入；同路径的 `annex` 与对象只写一次。
 */
final class PluginAdminLoginBgStep extends V10AddonStep
{
    private const MAX_BYTES = 20 * 1024 * 1024;

    /** @var array<string, string> */
    private const MIME_BY_EXT = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp'];

    public function __construct(
        string $v10Root,
        PluginManager $pluginManager,
        private readonly ConfigService $configService,
        private readonly AdminLoginBgImageService $imageService,
    ) {
        parent::__construct($v10Root, $pluginManager);
    }

    protected function slug(): string
    {
        return 'adminloginbg';
    }

    public function precheck(Report $report): void
    {
        $root = $this->resolveRoot($report);
        if ($root === null || ($enabled = $this->v10Enabled($root, $report)) === null) {
            return;
        }
        $config = $this->addonConfig($root, $report);
        $report->info($this->name(), ReportCode::V10_PLUGIN_MIGRATED, 'addons/adminloginbg', 0, sprintf('预检：v10 %s，模式 %s（precheck 不写库）', $enabled ? '已启用' : '未启用', $config['mode'] ?? '未知'));
    }

    public function run(Report $report): void
    {
        $root = $this->resolveRoot($report);
        if ($root === null || ($enabled = $this->v10Enabled($root, $report)) === null) {
            return;
        }

        // 先装插件（建 plugin_adminloginbg_image 表），再写图片；v10 未启用也装，只是不启用。
        $this->applyState($enabled, $report);
        if ((int) (Db::name('plugin')->where('slug', 'adminloginbg')->value('status') ?? 0) === 0) {
            return;
        }

        $config = $this->addonConfig($root, $report);
        if ($config === null) {
            return;
        }

        $mode = (string) ($config['mode'] ?? '');
        if ($mode === 'random' || $mode === 'daily') {
            // ：v10 的 random/daily 取外部壁纸站的图，v11 有同样的图源，照搬。
            $this->configService->update('plugin.adminloginbg', ['source' => 'wallpaper', 'mode' => $mode], true);
            $report->info($this->name(), ReportCode::V10_PLUGIN_MIGRATED, 'addons/adminloginbg/config.php', 'mode', "v10 模式 {$mode}（外部壁纸）已照搬：图源 wallpaper、模式 {$mode}");

            return;
        }
        if ($mode !== 'fixed') {
            $report->warn($this->name(), ReportCode::V10_PLUGIN_NOT_MIGRATED, 'addons/adminloginbg/config.php', 'mode', "v10 模式「{$mode}」无法识别，保持 v11 出厂设置；请在 v11 后台「插件 → 后台登录背景」设置");

            return;
        }

        $annexId = $this->annexFor($root, (string) ($config['image'] ?? ''), $report);
        if ($annexId === null) {
            return;
        }

        if (Db::name('plugin_adminloginbg_image')->where('annex_id', $annexId)->count() === 0) {
            try {
                $this->imageService->create(['annex_id' => $annexId, 'copyright' => '', 'sort' => 0, 'status' => 1]);
            } catch (ApiException $e) {
                $report->warn($this->name(), ReportCode::V10_PLUGIN_VALUE_SKIPPED, 'addons/adminloginbg/config.php', 'image', "背景图登记失败（{$e->getMessage()}），请在 v11 后台重新上传");

                return;
            }
        }
        $this->configService->update('plugin.adminloginbg', ['source' => 'upload', 'mode' => 'random'], true);
        $report->info($this->name(), ReportCode::V10_PLUGIN_MIGRATED, 'addons/adminloginbg/config.php', 'image', 'v10 固定背景图已登记为 v11 背景图');
    }

    /** 已登记或新写入的 annex.id；null = 不迁（已写报告）。 */
    private function annexFor(string $root, string $image, Report $report): ?int
    {
        $relative = ltrim(trim($image), '/');
        $ext      = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
        $problem  = null;
        if ($relative === '') {
            $problem = '没有填写固定背景图';
        } elseif (preg_match('#^[a-z][a-z0-9+.-]*:#i', $relative) === 1) {
            $problem = '是外链地址';
        } elseif (preg_match('#(^|/)\.\.(/|$)|[\x00-\x1f\x7f\\\\]#', $relative) === 1) {
            $problem = '路径含 .. 或非法字符';
        } elseif (!isset(self::MIME_BY_EXT[$ext])) {
            $problem = '不是 jpg/png/gif/webp 图片';
        }
        $source = $root . '/' . $relative;
        $real   = realpath($source);
        $base   = realpath($root);
        if ($problem === null && ($real === false || $base === false || !str_starts_with($real, $base . '/') || !is_file($real) || is_link($source))) {
            $problem = 'v10 站点里找不到这个文件';
        }
        if ($problem === null && (int) filesize((string) $real) > self::MAX_BYTES) {
            $problem = '文件超过 20 MiB';
        }
        if ($problem !== null) {
            $report->warn($this->name(), ReportCode::V10_PLUGIN_VALUE_SKIPPED, 'addons/adminloginbg/config.php', 'image', "固定背景图{$problem}，未迁移；请在 v11 后台「插件 → 后台登录背景」上传");

            return null;
        }

        $disk = (string) Config::get('filesystem.default');
        $size = (int) filesize((string) $real);
        /** @var array<string, mixed>|null $annex */
        $annex   = Db::name('annex')->where('disk', $disk)->where('path', $relative)->find();
        $storage = Filesystem::disk($disk);
        if ($annex !== null && $storage->has($relative) && (int) $storage->fileSize($relative) === $size) {
            return (int) $annex['id'];
        }

        $stream = fopen((string) $real, 'rb');
        if ($stream === false) {
            $report->warn($this->name(), ReportCode::V10_PLUGIN_VALUE_SKIPPED, 'addons/adminloginbg/config.php', 'image', '读不出固定背景图文件，未迁移');

            return null;
        }
        try {
            $storage->writeStream($relative, $stream);
        } finally {
            fclose($stream);
        }

        $data = [
            'disk'          => $disk,
            'path'          => $relative,
            'size'          => $size,
            'mime'          => self::MIME_BY_EXT[$ext],
            'ext'           => $ext,
            'original_name' => substr(basename($relative), 0, 255),
        ];
        if ($annex !== null) {
            Db::name('annex')->where('id', $annex['id'])->update($data);

            return (int) $annex['id'];
        }

        return (int) Db::name('annex')->insertGetId($data + ['created_at' => date('Y-m-d H:i:s')]);
    }
}
