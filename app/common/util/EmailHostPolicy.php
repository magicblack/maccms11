<?php

declare(strict_types=1);

namespace app\common\util;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;

/**
 * 邮箱域名黑白名单（阶段 19「运维支撑与合规收尾」计划任务包 19R「注册
 * 短信/邮件验证」验收退回项新增，v10 事实：`UserValidate::validateEmail()`
 * + `formatEmailHostSets()`，`application/common/validate/User.php`，
 * ）。所有消费方共用本类的 `assertAllowed()`，不各自实现一份。
 *
 * 逐字对照 v10 源码复刻的判定顺序与语义：
 *
 * 1. 域名解析：`explode('@', $email, 2)` 取第一个 `@` 之后的全部内容，
 *    不是最后一个——理论上邮箱不该出现第二个 `@`，但对齐 v10 具体写法。
 * 2. 白名单非空时，域名必须**完整匹配**（不是后缀匹配：`mail.qq.com`
 *    不会被白名单里的 `qq.com` 命中）白名单中的某一项，否则拒绝。
 * 3. 通过白名单检查后（或白名单为空，跳过步骤 2），域名命中黑名单中
 *    任意一项即拒绝——与白名单检查独立生效，不是"二选一"（v10 配置项
 *    提示原文："如果黑白名单都填写，策略将同时生效"）。
 * 4. 两者都为空数组时直接放行（默认行为）。
 *
 * **大小写敏感**（已知限制，照抄 v10 而非修正）：v10 全程未对邮箱域名或
 * 配置值调用 `strtolower()`，`QQ.com` 与 `qq.com` 视为不同字符串。邮箱
 * 域名按 RFC 5321 本应大小写不敏感，但这里刻意保持与 v10 逐字节一致的
 * 匹配行为——站长要在白名单里把大小写变体都列全，这是继承的行为而不是
 * v11 引入的新缺陷。
 *
 * **生效范围**（同样照抄 v10，不擅自扩大）：v10 只在 `bind`（绑定邮箱）与
 * `register`（注册）两个场景校验，`findpass`（找回密码）场景明确不在
 * `in_array($param['type'], [1, 3])` 判断内。消费方是
 * `UserAuthService::sendRegisterCode()`/`register()` 的邮箱分支，以及
 * 阶段 19U「前台会员中心」计划新增的 `UserBindService`（绑定邮箱发码 +
 * 校验绑定两处，见该类文档）；`UserFindPasswordService` 仍不接入，见
 * 「与 v10 的差异」。
 */
final class EmailHostPolicy
{
    /**
     * @param array<int, string> $whiteHosts `config.user.email_white_hosts`
     * @param array<int, string> $blackHosts `config.user.email_black_hosts`
     *
     * @throws ApiException email_host_not_allowed
     */
    public static function assertAllowed(string $email, array $whiteHosts, array $blackHosts): void
    {
        $host = self::extractHost($email);

        if ($whiteHosts !== [] && !in_array($host, $whiteHosts, true)) {
            throw new ApiException(ErrorCode::EmailHostNotAllowed);
        }

        if (in_array($host, $blackHosts, true)) {
            throw new ApiException(ErrorCode::EmailHostNotAllowed);
        }
    }

    /**
     * 同 v10 `list(, $email_host) = explode('@', $email, 2);`：取第一个
     * `@` 之后的全部内容；没有 `@` 时返回空字符串（v10 该情形下
     * `$email_host` 是 `null`，`isset()`/严格比较在 v11 用空字符串
     * 表达同等效果，不产生 PHP 8 的未定义数组键告警）。
     */
    private static function extractHost(string $email): string
    {
        $parts = explode('@', $email, 2);

        return $parts[1] ?? '';
    }
}
