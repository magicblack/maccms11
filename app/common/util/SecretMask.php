<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 后台读取接口回显密钥类字段时的固定掩码占位串，以及「客户端把占位串原样提交
 * 回来」时的判定。
 *
 * 由 8C 独立审核的 P2-1 裁定固化：`ConfigService::getForAdmin()` 把非空 `secret`
 * 字段掩码后回显，`update()` 必须把收到的占位串当成"该字段未修改"——否则后台表单
 * 原样回写就会把真实密钥静默写成这八个星号，此后所有带 key 的请求一律鉴权失败，
 * 而故障现象（全是 401）离原因很远。
 *
 * 8E 独立审核的 P2-1 又在 `ext_provider.conf.appkey` 与 `collect.appkey` 上发现
 * 同一问题（后者是 8B 的既有缺口，8B 审核时未挑出），三处共用同一常量与判定，
 * 避免各写一份字面量之后出现"这边掩码那边不掩码"的漂移。
 *
 * 掩码一律是固定长度的占位串，**不透出原始长度**；空值原样返回空串，后台由此
 * 可以区分"已配置"与"未配置"，但看不到明文。
 */
final class SecretMask
{
    public const MASK = '********';

    /** 非空值替换为占位串；空串原样返回（表示未配置）。 */
    public static function hide(string $value): string
    {
        return $value === '' ? '' : self::MASK;
    }

    /** 该值是否就是回显给后台的占位串（即"未修改"）。 */
    public static function isMask(mixed $value): bool
    {
        return $value === self::MASK;
    }
}
