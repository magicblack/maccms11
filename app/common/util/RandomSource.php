<?php

declare(strict_types=1);

namespace app\common\util;

/**
 * 可注入的密码学安全随机源（阶段 15「API 平台」计划任务包 15A「应用
 * 凭据」返工，独立审核指出：`OpenAppService` 生成 `app_key`/`app_secret`
 * 时若把 CSPRNG（`random_bytes()`）换成 `mt_rand()` 拼接，全量套件不会
 * 有任何反应——`app_secret` 可预测意味着整个签名体系（15B）形同虚设，
 * 属于安全风险而非普通覆盖缺口）。
 *
 * 照抄 `app\common\util\Clock`/`SystemClock` 的既定写法：接口 + 唯一职责
 * 的生产实现，测试对 `SystemRandomSource` 做源码级断言（同
 * `ConfigScopeConsistencyTest` 读取 `tests/Pest.php` 源码做正则核对的
 * 既有手法），确保"生产实现调用的是 `random_bytes()`"这件事本身能被
 * 套件捕捉，而不是依赖统计分布这类脆弱且慢的断言。
 *
 * 生产环境的默认绑定见 `app\AppService::register()`，指向
 * `SystemRandomSource`。
 */
interface RandomSource
{
    /**
     * 返回 `$length` 字节的随机二进制串。
     *
     * @param positive-int $length
     */
    public function bytes(int $length): string;
}
