<?php

declare(strict_types=1);

namespace plugin\aivideo;

use app\common\plugin\PluginInterface;
use app\common\plugin\PluginLifecycleInterface;
use app\common\service\plugin\aivideo\AivideoPlayerSetup;
use app\common\service\plugin\aivideo\AivideoTaskService;
use app\common\service\plugin\aivideo\AivideoText;

/**
 * AI 短视频插件：照 v10 自带插件 `addons/mpt`「AI短视频（MPT）」重写——接入 MoneyPrinterTurbo 服务，为影片合成宣传短视频。
 *
 * **slug 是 `aivideo` 而不是 `mpt`**：v11 的 `mpt` 已经是「会员付费点播」（`plugin/mpt`），两者毫无关系。v10 的 `addons/mpt` 由迁移步骤
 * `plugin_mpt`（{@see \migration\step\PluginMptStep}）迁到本插件：启用状态、配置、任务表 `mac_mpt_task` → `plugin_aivideo_task`；
 * `mpt` 付费点播的状态不动。迁移来源记在 {@see self::V10_ADDON}。
 *
 * 后端核心：配置、任务表、MoneyPrinterTurbo 客户端、任务推进（`php think aivideo:advance`，scheduler 每分钟）；后台任务台与脚本预览；
 * 成片写回播放组与播放器、启用/卸载语义（#750，见 {@see self::afterEnable()}、{@see self::beforeUninstall()}）。不监听钩子。
 *
 * 配置 19 个键与出厂值照 v10 `addons/mpt/config.php`；取值区间照 v10 `TaskRunner::config()` 的钳制。`api_key`、`cron_token` 为 secret。
 */
final class AivideoPlugin implements PluginInterface, PluginLifecycleInterface
{
    /** v10 插件目录名（`addons/mpt`），迁移来源。 */
    public const V10_ADDON = 'mpt';

    public function slug(): string
    {
        return 'aivideo';
    }

    public function name(): string
    {
        return AivideoText::all('name')[self::adminLang()] ?? AivideoText::all('name')['zh-Hans'];
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function author(): string
    {
        return 'MagicBlack';
    }

    public function hooks(): array
    {
        return [];
    }

    /** v10 `Mpt::enable()` → `setup()`：启用时确保写回目标的播放器条目存在（失败不阻断启用，写回时还会再确保一次并把原因记到任务上）。 */
    public function afterEnable(): void
    {
        $from = (string) app(AivideoTaskService::class)->config()['play_from'];
        if ($from !== '') {
            app(AivideoPlayerSetup::class)->ensure($from);
        }
    }

    /**
     * v10 `Mpt::uninstall()`：删表前回收从未被影片引用的成片（表一没就再也认不出它们）；仍被影片播放地址引用的成片保留。
     * 播放器条目一律保留（v10 保留 `vodplayer.php` 条目；v11 的 shim 存在条目里，随条目保留）。只卸载不删数据时任务表还在，一个成片都不动。
     */
    public function beforeUninstall(bool $dropData): void
    {
        if ($dropData) {
            app(AivideoTaskService::class)->purgeOrphanResults();
        }
    }

    public function configFields(): array
    {
        $text = static fn (string $key): array => ['label' => AivideoText::all($key), 'help' => AivideoText::all($key . '_tip')];

        return [
            'api_base' => ['type' => 'url', 'default' => '', 'public' => false, 'max' => 255]                      + $text('cfg_api_base'),
            'api_key'  => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 255, 'secret' => true] + $text('cfg_api_key'),
            'timeout'  => ['type' => 'int', 'default' => 20, 'public' => false, 'min' => 5, 'max' => 60]           + $text('cfg_timeout'),
            // 默认开；关闭是站长连自签证书的自建服务时的显式动作（v10 `ConfigSchema` 同）。
            'verify_ssl'  => ['type' => 'bool', 'default' => true, 'public' => false] + $text('cfg_verify_ssl'),
            'script_mode' => ['type' => 'enum', 'default' => 'template', 'public' => false, 'options' => ['template', 'llm', 'remote'], 'option_labels' => [
                'template' => AivideoText::all('cfg_script_mode_template'),
                'llm'      => AivideoText::all('cfg_script_mode_llm'),
                'remote'   => AivideoText::all('cfg_script_mode_remote'),
            ]] + $text('cfg_script_mode'),
            // 合法性（小写字母开头，2-20 位小写字母/数字/下划线）在建任务时校验，同 v10 `PlayerSetup::sanitizeFrom()`。
            'play_from'      => ['type' => 'string', 'default' => 'aivideo', 'public' => false, 'max' => 20] + $text('cfg_play_from'),
            'auto_writeback' => ['type' => 'bool', 'default' => true, 'public' => false]                     + $text('cfg_auto_writeback'),
            'video_aspect'   => ['type' => 'enum', 'default' => '9:16', 'public' => false, 'options' => ['9:16', '16:9', '1:1'], 'label' => AivideoText::all('cfg_video_aspect')],
            'video_source'   => ['type' => 'enum', 'default' => 'pexels', 'public' => false, 'options' => ['pexels', 'pixabay', 'coverr', 'local']] + $text('cfg_video_source'),
            // v10 是逗号/换行分隔的一段文本，v11 存成列表；合法文件名的判定在使用处（同 v10 `Safety::parseMaterialList()`）。
            'local_materials'     => ['type' => 'string_list', 'default' => [], 'public' => false]                + $text('cfg_local_materials'),
            'video_count'         => ['type' => 'int', 'default' => 1, 'public' => false, 'min' => 1, 'max' => 3] + $text('cfg_video_count'),
            'video_clip_duration' => ['type' => 'int', 'default' => 4, 'public' => false, 'min' => 2, 'max' => 10, 'label' => AivideoText::all('cfg_clip_duration')],
            'video_concat_mode'   => ['type' => 'enum', 'default' => 'random', 'public' => false, 'options' => ['random', 'sequential'], 'option_labels' => [
                'random'     => AivideoText::all('cfg_video_concat_mode_random'),
                'sequential' => AivideoText::all('cfg_video_concat_mode_sequential'),
            ]] + $text('cfg_video_concat_mode'),
            // 留空 = 按站点语言取默认音色（v10 `TaskRunner::defaultVoice()`）。
            'voice_name'       => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 100] + $text('cfg_voice'),
            'subtitle_enabled' => ['type' => 'bool', 'default' => true, 'public' => false, 'label' => AivideoText::all('cfg_subtitle')],
            // 空串 = 不加背景音乐（v10 同值）。
            'bgm_type' => ['type' => 'enum', 'default' => 'random', 'public' => false, 'options' => ['random', ''], 'label' => AivideoText::all('cfg_bgm'), 'option_labels' => [
                '' => AivideoText::all('cfg_bgm_none'),
            ]],
            'poll_limit'            => ['type' => 'int', 'default' => 5, 'public' => false, 'min' => 1, 'max' => 20]            + $text('cfg_poll_limit'),
            'poll_fallback_enabled' => ['type' => 'bool', 'default' => true, 'public' => false]                                 + $text('cfg_poll_fallback'),
            'cron_token'            => ['type' => 'string', 'default' => '', 'public' => false, 'max' => 128, 'secret' => true] + $text('cfg_cron_token'),
        ];
    }

    public function migrationsPath(): string
    {
        return __DIR__ . '/migrations';
    }

    public function handle(string $hookPoint, array $payload): array|null
    {
        return null;
    }

    private static function adminLang(): string
    {
        try {
            return (string) app('lang')->getLangSet();
        } catch (\Throwable) {
            return 'zh-Hans';
        }
    }
}
