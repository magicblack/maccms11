<?php

declare(strict_types=1);

namespace app\common\service\user;

use app\common\service\themedesign\ThemeDefaultAvatarService;
use think\facade\Db;

/**
 * 旧入口兼容层的会员头像输出，语义照 v10 `mac_get_user_portrait()`
 * （`application/common.php:1922-1935`）：有头像输出头像，否则输出 v10 默认图
 * `/static_new/images/touxiang.png`（`public/static_new/images/touxiang.png`，与 v10
 * 同名文件逐字节相同）。，作者 2026-10-08 裁定 D37、D51 照 v10。
 *
 * 偏离（类 1 架构强制）：v10 按 `upload/user/<id%10>/<id>.jpg` 是否存在于本地磁盘判断；
 * v11 无状态，头像在对象存储，以 `user.portrait` 是否为空为准，非空原样输出。
 *
 * 只用于旧入口（D37/D51 只登记在兼容层），原生 `/api/*` 端点不走这里。
 *
 * ：默认图不再固定为 `static_new/images/touxiang.png`，改为读
 * {@see ThemeDefaultAvatarService::current()}（已发布设计的 `default_avatar`，无则回落本类 `DEFAULT`）。
 * v10 转换模板的 `mac_get_user_portrait()`、会员中心、评论列表、legacy API 三处的回退共用这一处。
 */
final class LegacyUserPortrait
{
    public const DEFAULT = '/static_new/images/touxiang.png';

    public static function of(?string $portrait): string
    {
        return $portrait === null || $portrait === '' ? self::fallback() : $portrait;
    }

    /**
     * 按会员 id 批量取头像：一次 `whereIn` 查询，不逐行查库。`user_id <= 0`（游客）不查库，
     * 会员不存在或头像为空都输出默认图。返回值覆盖传入的每个 id。
     *
     * 默认图惰性解析且整批只解析一次（`ThemeDefaultAvatarService` 自身另有容器级 memo）。
     *
     * @param array<int, int|string> $userIds
     *
     * @return array<int, string>
     */
    public static function forUserIds(array $userIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $id): bool => $id > 0)));

        /** @var array<int|string, mixed> $portraits */
        $portraits = $ids === [] ? [] : Db::name('user')->whereIn('id', $ids)->column('portrait', 'id');

        $fallback = null;
        $result   = [];
        foreach ($userIds as $id) {
            $id          = (int) $id;
            $portrait    = $id > 0 && isset($portraits[$id]) ? (string) $portraits[$id] : '';
            $result[$id] = $portrait !== '' ? $portrait : ($fallback ??= self::fallback());
        }

        return $result;
    }

    /** 无头像时的回退地址：已发布设计的 `default_avatar`，无则原默认图。 */
    private static function fallback(): string
    {
        return app(ThemeDefaultAvatarService::class)->current();
    }
}
