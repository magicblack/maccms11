<?php

declare(strict_types=1);

namespace app\common\service\captcha;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;

/**
 * 演员/角色/网址列表页与分类页内容列表的"先验证后使用"门闸（阶段 19
 * 「前台内容列表页」计划任务包 19T，v10 事实：`app.show`/`app.show_verify`，
 * `Base::check_show()` 消费）。
 *
 * **只覆盖 v10 实际会挂 `check_show()` 的那几处（照 v10 v11 验收返工，
 * 2026-09-25）**：v10 `mac_label_type()` 分发到 actor/role/website 等
 * 落在 `show()` 分支的列表/分类页才调用 `check_show()`，`topic`/`live`
 * 各自独立的 `index()` 源码里没有这行调用——19T 首版曾对五个新增列表页
 * 统一施加本门闸，验收返工按 v10 原样改回。现在供
 * `app\web\controller\Actor::index()`/`Role::index()`/`Website::index()`/
 * `Type::show()`（分类页内容列表部分）四处消费方共用，`Topic::index()`/
 * `Live::index()` 不再注入本类、不解析 `verify_token`，与 v10 一致。
 * 逻辑同 `SearchService::assertEnabled()`/`assertVerified()`，不各自维护
 * 一份判断——避免 18V/18W 系列文档反复强调的"业务规则散在各处，行为悄悄
 * 漂移"。
 *
 * **调用时机（关键）**：调用方必须在进入 `PageCacheGate::remember()` 的
 * 缓存查找/写入之前完成本检查，同 `SearchService` 在真正查库之前就
 * `assertVerified()` 的既定顺序——本方法命中拒绝时直接抛异常，调用方据此
 * 在缓存逻辑之外就终止请求，不会把"未通过验证"的 403 或"通过验证"的
 * 列表内容混进同一个缓存 key（列表内容本身不因是否验证过而不同，验证
 * 门闸与内容缓存是两件独立的事，顺序颠倒会让已验证用户的请求也退化成
 * 每次都要重新判定，或者更糟——让门闸判断被缓存绕过）。
 */
final class ContentListGateService
{
    public function __construct(
        private readonly ConfigService $configService,
        private readonly VerifyChallengeService $verifyChallengeService,
    ) {
    }

    /**
     * `$skipVerify`：v10 片段接口 `ajax_show` 调 `check_show(1)`，只查开关、不要求验证。
     *
     * @throws ApiException content_list_disabled / content_list_verification_required
     */
    public function assertAccessible(?string $verifyToken, bool $skipVerify = false): void
    {
        /** @var array{enabled: bool, verify: bool} $cfg */
        $cfg = $this->configService->get('content_list');

        if (!$cfg['enabled']) {
            throw new ApiException(ErrorCode::ContentListDisabled);
        }

        if (!$cfg['verify'] || $skipVerify) {
            return;
        }

        if (!$this->verifyChallengeService->check('show', $verifyToken)) {
            throw new ApiException(ErrorCode::ContentListVerificationRequired);
        }
    }
}
