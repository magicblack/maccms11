<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\security\IntegrityManifestService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use Throwable;

/**
 * `php think integrity:manifest [--include-vendor]`（阶段 18「安全巡检」
 * 计划任务包 18K-A「A3 文件完整性」）：构建时生成文件完整性基线清单，
 * 写入对象存储（{@see IntegrityManifestService} 类文档详述"为什么不落
 * 本地磁盘"与"vendor/ 要不要纳入"两个取舍）。
 *
 * **不引入任何外部清单源**（18K-A 硬约束 1）：本命令只读本地磁盘现有
 * 文件、自己算 sha256，不发起任何网络请求去获取"官方文件应该是什么样"
 * ——这是 v11 与 v10 `Safety::file()` 最根本的分歧点，v10 从一个 base64
 * 藏起来的第三方明文 http 地址取清单，v11 认为"发布了什么，构建时自己
 * 知道"，不问第三方。
 *
 * 生产环境的执行时机：部署之后（容器内已能读到 `.env`/对象存储凭据），
 * 与 `migrate:run` 同属"发布后在已部署好的容器里跑一次"的操作，不在
 * `../deploy/release.sh` 的 `build()` 阶段（那一步还没有 `.env`）。
 */
final class IntegrityManifest extends Command
{
    public function __construct(
        private readonly IntegrityManifestService $manifestService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('integrity:manifest')
            ->addOption('include-vendor', null, Option::VALUE_NONE, '清单是否纳入 vendor/（默认不纳入，见 IntegrityManifestService 类文档）')
            ->addOption('bundle', null, Option::VALUE_NONE, '写发布包自带清单（仓库根 integrity-manifest.json，发布脚本构建期用，），不写对象存储')
            ->setDescription('生成文件完整性基线清单（sha256），写入对象存储，供 POST /admin/safety/integrity/scan 比对');
    }

    protected function execute(Input $input, Output $output): int
    {
        $includeVendor = (bool) $input->getOption('include-vendor');

        try {
            $summary = $input->getOption('bundle')
                ? $this->manifestService->generateBundle($includeVendor)
                : $this->manifestService->generate($includeVendor);
        } catch (Throwable $e) {
            $output->writeln(sprintf('<error>生成清单失败：%s</error>', $e->getMessage()));

            return 1;
        }

        $output->writeln(sprintf(
            '清单已生成：文件数 %d，include_vendor=%s，generated_at=%s',
            $summary['file_count'],
            $summary['include_vendor'] ? 'true' : 'false',
            $summary['generated_at'],
        ));

        return 0;
    }
}
