<?php

declare(strict_types=1);

namespace plugin\kanjutheme\controller;

use think\Response;

/**
 * 入口回落（/s 短剧分享码）：无码 302 回首页（任务 4.5d，参照实测行为）。
 * 单独建控制器 —— 基类 Base 是 abstract（PluginRegistry 用 new 实例化，抽象类会 500）。
 */
final class Entry extends Base
{
    public function home(): Response
    {
        return $this->redirect('/');
    }

    /** 应用下载页（任务 3.8，参照 /download）。
     * 下载链接取主题呈现 site_card（apk_android_url / apk_ios_url）；没配的平台整卡隐藏。 */
    public function download(): Response
    {
        $bag = $this->buildKCfg();

        return $this->render('public/download', [
            'k_cfg' => $bag,
            'k_apk' => $bag['apk'] ?? ['android' => '', 'ios' => '', 'tv' => ''],
        ]);
    }
}
