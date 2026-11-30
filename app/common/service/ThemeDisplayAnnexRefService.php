<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\AnnexMid;
use app\common\service\content\DiskImageCleaner;
use app\common\service\upload\AnnexService;
use RuntimeException;
use think\facade\Config;
use think\facade\Db;

/**
 * Issue #41：按当前完整呈现配置对齐附件引用。一个附件只记一处域引用，
 * 已被其它域持有的行不抢占；外链、相对路径、自由 HTML 不登记。
 * v10 TplConfig::theme() 保存图片 URL，本服务保证上传图片免于孤儿清理。
 */
final class ThemeDisplayAnnexRefService
{
    private const MAX_REFERENCES = 512;

    private const IMAGE_PATHS = [
        'logo.bpic', 'logo.wpic', 'logo.foot_bpic', 'logo.foot_wpic', 'logo.icon', 'logo.webapp', 'lazy',
        'app_dl.applogo_light', 'app_dl.applogo_dark', 'app_dl.applogo',
        'type.hom.*.icon_l', 'type.hom.*.icon_b', 'hotvod.tabs.*.icon_l', 'hotvod.tabs.*.icon_b',
        'allmenu.*.icon', 'bnav.*.icon_light_nor', 'bnav.*.icon_light_sel', 'bnav.*.icon_dark_nor', 'bnav.*.icon_dark_sel',
        'ads.play.pic', 'ads.play.pic_mobile', 'ads.search_v.pic', 'ads.search_v.pic_mobile',
        'ads.artlist.pic', 'ads.artlist.pic_mobile',
        'ads.all.pic', 'ads.all.pic_mobile', 'ads.vod_w.pic', 'ads.vod_w.pic_mobile',
        'ads.vod_r.pic', 'ads.vod_r.pic_mobile', 'ads.art_w.pic', 'ads.art_w.pic_mobile',
        'ads.art_r.pic', 'ads.art_r.pic_mobile',
        'ads.double.pic', 'ads.double.pic_mobile',
        'ads.double.pic_left', 'ads.double.pic_left_mobile',
        'ads.double.pic_right', 'ads.double.pic_right_mobile',
        // ：首页搜索框两侧广告位
        'ads.hero.pic', 'ads.hero.pic_mobile',
        'ads.hero.pic_left', 'ads.hero.pic_left_mobile',
        'ads.hero.pic_right', 'ads.hero.pic_right_mobile',
        //  / #1794
        'ad_slots.*.ad_data.*.image', 'ad_slots.*.ad_data.*.image_mobile', 'homemenu.*.icon',
    ];

    public function __construct(private readonly DiskImageCleaner $cleaner, private readonly AnnexService $annexService)
    {
    }

    /** @param array<string, mixed> $config */
    public function reconcile(array $config): void
    {
        $disk  = (string) Config::get('filesystem.default');
        $paths = [];
        foreach (self::IMAGE_PATHS as $field) {
            foreach ($this->valuesAt($config, explode('.', $field)) as $url) {
                $path = $this->cleaner->ownDiskPath($url);
                if ($path !== null && $path !== '') {
                    $paths[$path] = true;
                }
                if (count($paths) > self::MAX_REFERENCES) {
                    throw new RuntimeException('主题呈现图片引用超过安全上限');
                }
            }
        }
        Db::transaction(function () use ($disk, $paths): void {
            /** @var array<int, array<string, mixed>> $references */
            $references = Db::name('annex')->where('mid', AnnexMid::ThemeDisplay->value)->order('id')->limit(self::MAX_REFERENCES + 1)->lock(true)->select()->toArray();
            if (count($references) > self::MAX_REFERENCES) {
                throw new RuntimeException('主题呈现附件台账超过安全上限');
            }
            foreach (array_keys($paths) as $path) {
                /** @var array<string, mixed>|null $annex */
                $annex = Db::name('annex')->where('disk', $disk)->where('path', $path)->lock(true)->find();
                if ($annex !== null) {
                    $this->annexService->claimReference((int) $annex['id'], AnnexMid::ThemeDisplay, 0);
                }
            }
            foreach ($references as $annex) {
                if ((string) $annex['disk'] !== $disk || !isset($paths[(string) $annex['path']])) {
                    $this->annexService->releaseReference((int) $annex['id'], AnnexMid::ThemeDisplay, (int) $annex['rid']);
                }
            }
        });
    }

    /**
     * @param array<int, string> $parts
     * @return array<int, string>
     */
    private function valuesAt(mixed $value, array $parts): array
    {
        if ($parts === []) {
            return is_string($value) ? [$value] : [];
        }
        if (!is_array($value)) {
            return [];
        }
        $part = array_shift($parts);
        if ($part !== '*') {
            return $this->valuesAt($value[$part] ?? null, $parts);
        }
        if (count($value) > self::MAX_REFERENCES) {
            throw new RuntimeException('主题呈现图片列表超过安全上限');
        }
        $urls = [];
        foreach ($value as $item) {
            array_push($urls, ...$this->valuesAt($item, $parts));
        }
        return $urls;
    }
}
