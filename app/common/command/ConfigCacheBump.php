<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\util\CacheKey;
use think\console\Command;
use think\console\Input;
use think\console\Output;

/**
 * `php think config:cache-bump`（阶段 19A-2「配置缓存随定义失效」计划）：让
 * `config` 域缓存版本号 +1，立即失效当前全部配置缓存（`ConfigService::get()`
 * 的 scope 缓存 key 都落在这个域下）。
 *
 * 背景：19A 发布时 `security` scope 新增了 `csp_mode` 字段，发布本身不触发
 * 缓存失效，线上继续命中发布前缓存下来的旧形状值（没有 `csp_mode` 这个
 * 键），`SecurityHeaders` 中间件对返回值做下标访问触发
 * `Undefined array key`，前台与存活探针全部 500 约 7 分钟，止血手段是手工
 * 执行 `CacheKey::bumpDomain('config')`。`ConfigService::get()` 本身已经加
 * 了两道防线（缓存 key 带字段定义指纹、命中缓存后按当前定义兜底合并，见
 * 该类 `scopeCacheKey()`/`reconcileWithDefinition()` 文档），本命令把当时
 * 手工执行的止血动作固化成一条可重复调用的命令，供发布脚本（在仓库外的
 * 部署编排里，见 `README.md`「服务器布局」）在迁移执行完毕后调用一次，
 * 不必再手工敲 `bumpDomain`。
 *
 * 无入参，幂等（重复执行只是把版本号继续 +1，不会有副作用）。
 */
final class ConfigCacheBump extends Command
{
    protected function configure(): void
    {
        $this->setName('config:cache-bump')
            ->setDescription('让 config 域缓存版本号 +1，立即失效全部配置缓存');
    }

    protected function execute(Input $input, Output $output): int
    {
        /** @var CacheKey $cacheKey */
        $cacheKey   = app(CacheKey::class);
        $newVersion = $cacheKey->bumpDomain('config');

        $output->writeln(sprintf('<info>config 域缓存版本号已提升至 v%d</info>', $newVersion));

        return 0;
    }
}
