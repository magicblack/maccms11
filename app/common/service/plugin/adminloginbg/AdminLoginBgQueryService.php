<?php

declare(strict_types=1);

namespace app\common\service\plugin\adminloginbg;

use app\common\service\ConfigService;
use app\common\service\social\SocialRateLimiter;
use app\common\service\upload\AnnexService;
use app\common\util\Clock;
use app\common\util\RandomSource;
use think\facade\Db;
use think\facade\Filesystem;

/**
 * `adminloginbg` 插件的背景图查询（阶段 18「插件体系」计划任务包 18B）：
 * 随机/轮播策略在这里落地，是 `plugin\adminloginbg\AdminLoginBgPlugin::
 * handle()`（喂给 `admin.login_page.data` 钩子的 `ext.adminloginbg`）与
 * `GET /api/admin-login-bg`（免鉴权公开端点）**共用的唯一实现**，不重复
 * 写两份选图逻辑。
 *
 * （照 v10 `addons/adminloginbg`）：图源 `source=wallpaper` 时不查已上传的图片，按 v10 取外部壁纸站的
 * 一张（`random` 随机序号 1-4000、`daily` 取 `date('Ymd') % 4000`）；`source=upload` 加 `daily`，同一天固定第
 * `Ymd % 张数` 张。时钟与随机源可注入（{@see Clock}、{@see RandomSource}）。
 *
 * 响应形状只有 `images: [{url, copyright}]` 一层——不透出 `mode`/
 * `interval_seconds` 等插件配置、不透出 `annex_id`/存储路径等内部字段
 * （计划验收标准 11「不泄露任何站点配置或路径信息」，字段集合由调用方
 * 断言死）。`url` 用 `Filesystem::disk($annex.disk)->url($annex.path)`
 * 现算绝对地址（阶段 13A 的 S3 驱动 `url()` 只做字符串拼接，不发起真实
 * 网络请求，见 `app\common\filesystem\driver\Aws::url()` 类文档）。
 *
 * **插件生命周期状态也会影响输出**：`admin.login_page.data` 钩子只在
 * `plugin.status = 2`（已启用）时才会被 `HookDispatcher::
 * activeListeners()` 调用，天然只在启用时生效；但
 * `GET /api/admin-login-bg` 是独立路由，不经过 `HookDispatcher`，如果
 * `present()` 不主动核对插件生命周期状态，站长禁用/卸载这个插件后公开
 * 端点仍会继续吐数据，与钩子路径的行为不一致。因此本类在两条路径上都
 * 收敛到同一个判断：`plugin` 表里 `slug=adminloginbg` 的行必须存在且
 * `status=2`，否则一律按"没有背景图"处理（`images: []`），不是报错。
 */
final class AdminLoginBgQueryService
{
    /** `GET /api/admin-login-bg` 限频（计划「18B–18E 派单前的范围裁定」：
     *  复用既有 `SocialRateLimiter`，不新造限流器）：每 IP 每 60 秒最多
     *  30 次——登录页每次加载最多请求一次背景图，这个阈值远高于正常使用
     *  频率，只挡脚本化滥用。 */
    private const RATE_LIMIT_DOMAIN = 'admin_login_bg';
    private const RATE_LIMIT_MAX    = 30;
    private const RATE_LIMIT_WINDOW = 60;

    /** v10 `Adminloginbg::adminLoginInit()` 的壁纸地址（主机与路径照 v10，协议改 https：后台是 https 时 http 图片会被浏览器拦截，壁纸站支持 https）。 */
    public const WALLPAPER_URL = 'https://img.infinitynewtab.com/wallpaper/%d.jpg';

    /** v10 壁纸序号范围：random 取 `mt_rand(1, 4000)`，daily 取 `date('Ymd') % 4000`。 */
    public const WALLPAPER_COUNT = 4000;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly SocialRateLimiter $rateLimiter,
        private readonly AnnexService $annexService,
        private readonly Clock $clock,
        private readonly RandomSource $random,
    ) {
    }

    /**
     * @return array{images: array<int, array{url: string, copyright: string}>}
     */
    public function present(): array
    {
        if (!$this->isEnabled()) {
            return ['images' => []];
        }

        $config = $this->configService->get('plugin.adminloginbg');
        $mode   = (string) ($config['mode'] ?? 'random');

        // ：外部壁纸照 v10，只出一张；carousel 对壁纸没有意义（v10 也没有），按 random 处理。
        if ((string) ($config['source'] ?? 'upload') === 'wallpaper') {
            $index = $mode === 'daily' ? $this->today() % self::WALLPAPER_COUNT : 1 + $this->randomInt() % self::WALLPAPER_COUNT;

            return ['images' => [['url' => sprintf(self::WALLPAPER_URL, $index), 'copyright' => '']]];
        }

        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::name('plugin_adminloginbg_image')
            ->where('status', 1)
            ->order('sort', 'asc')
            ->order('id', 'asc')
            ->select()
            ->toArray();

        if ($rows === []) {
            return ['images' => []];
        }

        $selected = match ($mode) {
            'carousel' => $rows,
            // ：照 v10 每日切换，同一天固定一张（按排序第 `Ymd % 张数` 张）。
            'daily' => [$rows[$this->today() % count($rows)]],
            default => [$rows[random_int(0, count($rows) - 1)]],
        };

        $images = [];
        foreach ($selected as $row) {
            $annex = $this->annexService->find((int) $row['annex_id']);
            if ($annex === null) {
                // 引用的 annex 行已不存在（理论上不该发生——delete()/annex:prune
                // 都会先解除引用关系再真正删除，这里按"跳过这一张、不让整个
                // 响应报错"处理，不把内部数据不一致暴露给调用方）。
                continue;
            }

            $images[] = [
                'url'       => Filesystem::disk((string) $annex['disk'])->url((string) $annex['path']),
                'copyright' => (string) $row['copyright'],
            ];
        }

        return ['images' => $images];
    }

    /**
     * `GET /api/admin-login-bg` 专用：先限频，通过后才查询。
     *
     * @return array{images: array<int, array{url: string, copyright: string}>}
     *
     * @throws \app\common\exception\ApiException too_many_requests
     */
    public function presentForPublic(string $ipBucket): array
    {
        $this->rateLimiter->assert(self::RATE_LIMIT_DOMAIN, 'ip:' . $ipBucket, self::RATE_LIMIT_MAX, self::RATE_LIMIT_WINDOW);

        return $this->present();
    }

    /** 站点时区（`app.default_timezone`）下的今天，`Ymd` 整数，同 v10 `date('Ymd')`。 */
    private function today(): int
    {
        return (int) date('Ymd', (int) $this->clock->now());
    }

    /** 非负随机整数（可注入，测试断言具体序号）。 */
    private function randomInt(): int
    {
        $unpacked = unpack('N', $this->random->bytes(4));

        return is_array($unpacked) ? (int) $unpacked[1] : 0;
    }

    private function isEnabled(): bool
    {
        /** @var int|string|null $status */
        $status = Db::name('plugin')->where('slug', 'adminloginbg')->value('status');

        return $status !== null && (int) $status === 2;
    }
}
