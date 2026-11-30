<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\util\CacheKey;
use app\common\util\CacheShapeDomainRegistry;
use think\console\Command;
use think\console\Input;
use think\console\Output;

/**
 * `php think cache:bump-shapes`（阶段 19K「定时任务页面缓存预热接入 +
 * 整体缓存形状失效」计划）：对 `CacheShapeDomainRegistry` 登记的每个缓存
 * 域各调用一次 `CacheKey::bumpDomain()`，让下一次请求全部改读数据库、
 * 按当前代码形状重新写入缓存。
 *
 * 写法照抄 `php think config:cache-bump`（{@see ConfigCacheBump}），只是
 * 从"单个 `config` 域"扩展成"一张登记表批量执行"——`config` 域本身不在
 * 这张登记表里，它已经有自己更强的定义指纹防线，见
 * `CacheShapeDomainRegistry` 类文档「为什么 config 域不登记在这里」。
 *
 * 供发布脚本在迁移执行完毕后调用一次（`README.md`「发布脚本执行迁移后
 * 应额外调用」一节，与 `config:cache-bump` 并列）。无入参，幂等（重复
 * 执行只是把各域版本号继续 +1，不会有副作用）。
 */
final class CacheBumpShapes extends Command
{
    protected function configure(): void
    {
        $this->setName('cache:bump-shapes')
            ->setDescription('对 CacheShapeDomainRegistry 登记的每个缓存域执行一次 bumpDomain，立即失效对应缓存');
    }

    protected function execute(Input $input, Output $output): int
    {
        /** @var CacheKey $cacheKey */
        $cacheKey = app(CacheKey::class);

        foreach (CacheShapeDomainRegistry::domains() as $domain) {
            $newVersion = $cacheKey->bumpDomain($domain);
            $output->writeln(sprintf('<info>%s 域缓存版本号已提升至 v%d</info>', $domain, $newVersion));
        }

        return 0;
    }
}
