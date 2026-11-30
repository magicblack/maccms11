<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\util\LegacyApiEnvelope;
use app\Request;
use think\Response;

/**
 * v10 `app\common\util\CsrfGuard::checkCsrf()` 的 v11 落点（阶段 19L「v10
 * 旧入口兼容」计划批次六 G2 互动社交，追加派单）。v10 该 trait 两条放行分支
 * 满足其一即放行：
 *
 * 1. `post.__token__`（取不到再看 `X-CSRF-Token` 头）非空、session
 *    `csrf_token` 非空，且 `hash_equals()` 相等；
 * 2. `X-Requested-With` 恰为 `XMLHttpRequest`，且 `Origin` 为空，或
 *    `parse_url(Origin, PHP_URL_HOST)` 等于去掉端口后的 `Host`。
 *
 * v11 无状态、没有 PHP session（铁律），分支 1 里的 `session('csrf_token')`
 * 恒为空，因此分支 1 恒不成立——这与 v10 自身对「拿不到 session 的调用方」
 * 的处理一致，不是本次额外收紧；本类只落地分支 2（登记为偏离，理由见设计
 * 文档第 17 节：v11 无 session，token 路径恒不成立）。
 *
 * 两条都不满足时返回 v10 原样的 `{"code":1001,"msg":"参数错误"}`。
 */
final class LegacyCsrfGuard
{
    public static function check(Request $request): ?Response
    {
        $xhr = $request->header('x-requested-with') === 'XMLHttpRequest';
        if (!$xhr) {
            return LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
        }

        $originHeader = $request->header('origin', '');
        $origin       = is_string($originHeader) ? $originHeader : '';
        if ($origin === '') {
            return null;
        }

        $originHost = parse_url($origin, PHP_URL_HOST);
        $host       = preg_replace('/:\d+$/', '', (string) $request->host());

        return $originHost === $host ? null : LegacyApiEnvelope::fail(1001, LegacyLang::t('param_err'));
    }
}
