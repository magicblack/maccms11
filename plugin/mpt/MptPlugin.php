<?php

declare(strict_types=1);

namespace plugin\mpt;

use app\common\plugin\PluginInterface;
use app\common\plugin\PluginRegistry;
use app\common\service\plugin\mpt\MptRuleService;
use app\common\util\ClientIdentity;
use think\facade\Log;

/**
 * `mpt`（会员付费点播）插件（阶段 18「插件体系」计划任务包 18D）。
 *
 * 阶段 11C 的 `ContentUnlockService` 已完整实现"按单个内容付费解锁"，本
 * 插件只补"按分类/专题批量定价"的规则维度——真正的规则匹配、解锁判定、
 * 扣费全部在核心 Service `app\common\service\plugin\mpt\MptRuleService`（供本
 * 插件与 `VodPublicService::isPlayBlocked()`/`isDownBlocked()` 共同
 * 调用，一次解锁对播放与下载两个维度同时生效，见该 Service 类文档），
 * 本类只做"钩子入参 → 调用 Service → 组装钩子出参/日志"的编排，不直接
 * 碰任何数据表（取舍 6：本文件不含任何 `Db::` 调用，逐条说明见交付
 * 报告）。
 *
 * **`PluginRegistry::get()` 用 `new $class()` 构造插件实例，没有走容器
 * 自动注入**（`app\common\plugin\PluginRegistry` 源码已核实），所以本类
 * 不能像普通 Service 那样在构造函数里声明依赖，`handle()` 内用 `app()`
 * 助手函数现取 `MptRuleService`（与 `app\common\command\*` 系列命令类
 * 同一惯用法，那些类同样没有容器自动构造）。
 *
 * 监听两个钩子点：
 *
 * 1. `HOOK_VOD_DETAIL_OUTPUT`（filter）：标注当前影片是否命中某条批量
 *    定价规则、当前身份是否已解锁——契约入参形状是
 *    `{id: int|null, identity: string, ext: []}`（`docs/contracts/
 *    plugin.md` §4 锁定，不含 `type_id`），本类经
 *    `MptRuleService::findApplicableRuleForVod()` 自行按 `id` 反查
 *    分类/命中的规则。没有命中任何规则时不贡献任何 `ext` 键（无事可
 *    报，不产生"mpt_required=false"这类噪音键）。
 * 2. `HOOK_ORDER_AFTER_PAY`（notify）：**有意的最小实现**——该钩子的
 *    payload（`{order_code, user_id, points}`）只描述"一笔储值订单支付
 *    成功、加了多少积分"，不携带任何与 mpt 规则/影片相关联的信息（mpt
 *    的解锁走的是 `unlock()` 直接花费积分余额，不经过订单系统，两条链路
 *    在本仓库里本就是独立的——见 `PointsBizTypeRegistry::RECHARGE` 与
 *    `MPT_RULE_UNLOCK` 两个常量各自的注释）。因此本类在这个钩子点上没有
 *    任何可执行的规则维度业务逻辑，只记一条审计日志证明钩子确实按契约
 *    触发（幂等命中的重复回调不触发，见 `OrderService::processNotify()`
 *    埋点注释），这是有意的范围裁定，写进计划文档「范围外」一节。
 */
final class MptPlugin implements PluginInterface
{
    public function slug(): string
    {
        return 'mpt';
    }

    public function name(): string
    {
        return '会员付费点播（mpt）';
    }

    public function version(): string
    {
        return '1.0.0';
    }

    public function author(): string
    {
        return 'cmsai';
    }

    public function hooks(): array
    {
        return [
            PluginRegistry::HOOK_VOD_DETAIL_OUTPUT,
            PluginRegistry::HOOK_ORDER_AFTER_PAY,
        ];
    }

    public function configFields(): array
    {
        // 定价来自 plugin_mpt_rule 各行自身，本插件没有需要站长配置的
        // 全局参数——同 `plugin\demo_second\DemoSecondPlugin` 的既定写法
        // （空配置字段集合是合法形状，`ConfigService`/`PluginRegistry`
        // 均已支持）。
        return [];
    }

    public function migrationsPath(): string
    {
        return __DIR__ . '/migrations';
    }

    public function handle(string $hookPoint, array $payload): array|null
    {
        return match ($hookPoint) {
            PluginRegistry::HOOK_VOD_DETAIL_OUTPUT => $this->handleDetailOutput($payload),
            PluginRegistry::HOOK_ORDER_AFTER_PAY   => $this->handleOrderAfterPay($payload),
            default                                => null,
        };
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>|null
     */
    private function handleDetailOutput(array $payload): ?array
    {
        $vodId = $payload['id'] ?? null;
        if (!is_int($vodId)) {
            return null;
        }

        /** @var MptRuleService $mptRuleService */
        $mptRuleService = app(MptRuleService::class);

        $rule = $mptRuleService->findApplicableRuleForVod($vodId);
        if ($rule === null) {
            return null;
        }

        $identity = $payload['identity'] ?? '';
        $userId   = is_string($identity) ? ClientIdentity::parseUserId($identity) : 0;
        $unlocked = $mptRuleService->isUnlockedByScope($userId, $rule['scope_type'], $rule['scope_id']);

        return [
            'ext' => [
                'mpt_required' => true,
                'mpt_unlocked' => $unlocked,
                'mpt_rule_id'  => $rule['id'],
                'mpt_points'   => $rule['points'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function handleOrderAfterPay(array $payload): null
    {
        Log::info(sprintf(
            'mpt.order_after_pay observed: order_code=%s user_id=%s points=%s',
            (string) ($payload['order_code'] ?? ''),
            (string) ($payload['user_id'] ?? ''),
            (string) ($payload['points'] ?? ''),
        ));

        return null;
    }
}
