<?php

declare(strict_types=1);

namespace migration\support;

/**
 * v10 自带的四个插件（maccms10 `addons/`），v11 已在 `plugin/` 重写；数据、配置与启用状态的迁移由 #538 负责。
 * #540 的 `legacy_addons` 步骤据此把它们排除在「第三方插件不支持」报告之外。两处共用这一份名单。
 */
final class V10BundledAddons
{
    /** @var list<string> */
    public const NAMES = ['aicontent', 'mpt', 'adminloginbg', 'socialws'];
}
