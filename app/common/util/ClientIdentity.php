<?php

declare(strict_types=1);

namespace app\common\util;

use app\common\service\UserAuthService;
use app\Request;

/**
 * 密码解锁等「登录用会员、游客用 IP」类去重/状态维度的统一身份标识
 * （阶段 6A「播放/阅读/下载流程」计划：密码校验取舍第 3 条，与阶段 6
 * 总计划 v11 取舍第 3 条「登录态用 user_record 去重，游客用 Valkey 键
 * （IP+内容，TTL 24h）」同一身份判定口径，本类只负责"算出身份标识"这一步，
 * 不涉及去重/TTL 本身）。
 *
 * 不要求调用方先过 `UserAuth` 中间件——`UserAuthService::resolveRequestUser()`
 * 在没有/无效 `Authorization` 头时天然返回 `null`，据此区分登录会员与游客，
 * 让密码校验这类"登录、游客都能用"的端点无需登录也能正常工作。
 */
final class ClientIdentity
{
    public static function resolve(Request $request, UserAuthService $userAuthService): string
    {
        $user = $userAuthService->resolveRequestUser($request);

        if ($user !== null) {
            return 'u:' . $user->id;
        }

        return 'ip:' . ClientIp::rateLimitBucket(ClientIp::resolve($request));
    }

    /**
     * 从 `resolve()` 产出的身份串里取回登录会员 `user_id`（阶段 7「用户与
     * 账号」计划任务包 7A：`UserAccessService` 的组权限判定需要真实
     * `user_id`，游客固定为 0）。字符串格式恒为本类 `resolve()` 产出，
     * 不接受任意外部输入。
     */
    public static function parseUserId(string $identity): int
    {
        if (str_starts_with($identity, 'u:')) {
            return (int) substr($identity, 2);
        }

        return 0;
    }
}
