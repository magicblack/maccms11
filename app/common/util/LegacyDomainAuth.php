<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * v10 `PublicApi::checkDomainAuth()` / `Provide` 家族共用的 IP 白名单判断
 * （阶段 19L「v10 旧入口兼容」计划批次四，设计文档
 *  第 4.2 节「IP 白名单
 * ……与已有 provide 的 IP 白名单逻辑抽成共用」）。
 *
 * 从 `app\common\service\provide\LegacyProvideService::isDomainAuthorized()`
 * 抽出（批次二遗留的私有静态方法，逻辑原样保留，行为不变——批次二既有的
 * `LegacyProvideHttpTest` 回归全部覆盖这条路径，抽取后继续通过即证明等价）。
 * `127.0.0.1` 恒在白名单内（v10 `checkDomainAuth()` 硬编码本机放行，方便
 * 站长自己用 curl 从本机探测）；`$auth` 为空时白名单只剩这一条本机地址。
 * 域名解析失败（`gethostbyname()` 原样返回输入域名）时不额外收窄，同 v10。
 */
final class LegacyDomainAuth
{
    public static function isAuthorized(string $ip, string $auth): bool
    {
        $authList = ['127.0.0.1'];
        if (trim($auth) !== '') {
            foreach (explode('#', $auth) as $domain) {
                $domain = trim($domain);
                if ($domain === '') {
                    continue;
                }
                $authList[] = $domain;
                if (filter_var($domain, FILTER_VALIDATE_IP) === false) {
                    $resolved = @gethostbyname($domain);
                    if ($resolved !== $domain) {
                        $authList[] = $resolved;
                    }
                }
            }
        }

        return in_array($ip, array_unique($authList), true);
    }
}
