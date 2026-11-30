<?php

declare(strict_types=1);

namespace app\common\service\themedesign;

use app\common\service\ConfigService;
use app\common\service\template\DynamicTemplatePackRegistry;
use app\common\service\template\TemplatePackageKeys;
use app\common\service\user\LegacyUserPortrait;
use app\common\util\CacheKey;
use think\App;
use think\facade\Filesystem;
use Throwable;

/**
 * 全站默认头像的读取点。
 *
 * v10 `ThemeDesign::applyDefaultAvatar():531` 在发布设计时把 `attributes.default_avatar` 复制成全局
 * `static_new/images/touxiang.png`，所有「用户没有头像」的回退都指向那个文件。v11 无状态，不能写节点
 * 本地磁盘，改为**动态读取**：无头像时的回退地址 = 当前渲染包已发布设计的 `attributes.default_avatar`，
 * 没有发布过、没配头像、对象存储不可达时回落 {@see LegacyUserPortrait::DEFAULT}。
 *
 * 「当前渲染包」的判定与 `ThemeRenderer` 一致：请求上下文里 `PcWapSwitch` 解析出的
 * `request.activeTemplatePack` 优先（可能因手机模板/站群域名与全局配置不同），没有请求上下文
 * （CLI、legacy API 等）时读 `config.template.active`，仍为空则 `default`。
 *
 * 读的是当前版本包里的 {@see ThemeDesignArtifactBuilder::JSON_PATH}（发布、AI 写回、v10 迁移三条路径都经
 * `publishFiles()` 写它），不是 `design/published.json`：版本不可变，结果按「包 + 版本」缓存进 Valkey
 * （`template_pack` 域，发布即换版本、天然失效），评论列表、登录写 cookie 这类前台热路径不再每请求触达对象存储。
 * 没有动态版本（内建包从没发布过设计）直接回落默认图，只读注册表索引（本身有 Valkey 缓存）。
 * 同一个容器实例内另有 memo（容器默认缓存实例，见 `think\Container::make()`）；读取失败一律回落默认图、
 * 不写缓存，不让头像回退把请求拖垮。
 *
 * 读取值再过一遍 {@see ThemeDesignSanitizer::sanitizeGlobalLogo()}：已发布对象可能来自 v10 迁移或被
 * 污染的存储，不能把任意字符串直接拼进 `<img src>`。
 */
final class ThemeDefaultAvatarService
{
    private ?string $resolved = null;

    private const CACHE_TTL = 3600;

    public function __construct(
        private readonly App $app,
        private readonly ConfigService $configService,
        private readonly DynamicTemplatePackRegistry $registry,
        private readonly CacheKey $cacheKey,
    ) {
    }

    public function current(): string
    {
        return $this->resolved ??= $this->resolve();
    }

    private function resolve(): string
    {
        $pack    = $this->activePack();
        $version = $this->registry->currentVersion($pack);
        if ($version === null) {
            return LegacyUserPortrait::DEFAULT;
        }

        $key    = $this->cacheKey->make('template_pack', '_', 'default_avatar:' . $pack . ':' . $version);
        $cached = $this->cacheKey->get($key);
        if (is_string($cached)) {
            return $cached !== '' ? $cached : LegacyUserPortrait::DEFAULT;
        }

        try {
            $disk = Filesystem::disk('s3');
            $file = TemplatePackageKeys::fileKey($pack, $version, ThemeDesignArtifactBuilder::JSON_PATH);
            /** @var mixed $design */
            $design = $disk->fileExists($file) ? json_decode((string) $disk->read($file), true) : null;
        } catch (Throwable) {
            return LegacyUserPortrait::DEFAULT;
        }

        $avatar = is_array($design) && isset($design['default_avatar']) && is_scalar($design['default_avatar'])
            ? ThemeDesignSanitizer::sanitizeGlobalLogo((string) $design['default_avatar'])
            : '';
        $this->cacheKey->put($key, $avatar, self::CACHE_TTL);

        return $avatar !== '' ? $avatar : LegacyUserPortrait::DEFAULT;
    }

    private function activePack(): string
    {
        $pack = $this->app->request->activeTemplatePack ?? null;
        if (is_string($pack) && $pack !== '') {
            return $pack;
        }

        $active = $this->configService->get('template')['active'] ?? '';
        $active = is_scalar($active) ? (string) $active : '';

        return $active !== '' ? $active : 'default';
    }
}
