<?php

declare(strict_types=1);

namespace app\common\service\openapi;

/**
 * 应用 scope 白名单（阶段 15「API 平台」计划任务包 15A「应用凭据」，
 * v11 取舍 6）。
 *
 * **scope 与后台权限点（`AdminPermission` 中间件的 `open_app.read` 等）是
 * 两套完全不同的东西，不要混用**：权限点回答「哪个后台账号能管理应用
 * 凭据」，scope 回答「一个第三方应用凭据本身能调用哪些对外端点」——前者
 * 是后台鉴权维度，后者是 15B/15D 的对外 API 鉴权维度。一个后台账号可以
 * 有 `open_app.update` 权限去创建/编辑应用，但这与该应用被授予了什么
 * scope 完全独立。
 *
 * 首批只登记两个 scope（15D 编排对外端点时按此清单挂载中间件）：
 * - `content:read`：只读内容检索/详情（阶段 8 `provide` 供应接口的只读
 *   部分）。新建应用的默认值（取舍 6：默认最小）。
 * - `content:ingest`：写入（阶段 8 `ingest` 接收接口）。必须由站长在
 *   创建/更新应用时显式勾选，服务层默认不给。
 *
 * 未来新增 scope 只需要在这里加一个 case，不需要改表结构（`open_app.scope`
 * 是 JSON 数组，见迁移文件）。
 */
final class OpenAppScope
{
    public const CONTENT_READ   = 'content:read';
    public const CONTENT_INGEST = 'content:ingest';

    /** @var array<int, string> */
    public const ALL = [
        self::CONTENT_READ,
        self::CONTENT_INGEST,
    ];

    /** @var array<int, string> 取舍 6：新建应用默认只有读 scope。 */
    public const DEFAULT_SCOPES = [
        self::CONTENT_READ,
    ];

    public static function isKnown(string $scope): bool
    {
        return in_array($scope, self::ALL, true);
    }
}
