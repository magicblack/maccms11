<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\queue\QueueRegistry;
use InvalidArgumentException;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * `php think queue:names --role=<queue|queue-db|queue-data|queue-ai-member>`（阶段 18
 * 「部署编排」计划任务包 18J）：按字典序输出指定 worker 角色应当消费的
 * 队列名，逗号分隔，供部署文件的 `--queue=` 参数取值——取代此前部署侧
 * 手工维护的硬编码清单（`QueueRegistry` 类文档「起因」一节）。
 *
 * `--role` 值必须是 `QueueRegistry::ROLES` 登记过的四者之一，非法值直接
 * 报错退出（非 0 退出码），不做静默兜底——同
 * `app\common\command\BufferFlush` 对未登记 `name` 的既定处理方式。
 */
final class QueueNames extends Command
{
    protected function configure(): void
    {
        $this->setName('queue:names')
            ->addOption('role', null, Option::VALUE_REQUIRED, 'worker 角色：queue、queue-db、queue-data、queue-ai-member 之一')
            ->setDescription('按字典序输出指定 worker 角色应当消费的队列名（逗号分隔），供部署文件 --queue= 取值，单一来源见 QueueRegistry');
    }

    protected function execute(Input $input, Output $output): int
    {
        $role = (string) $input->getOption('role');

        try {
            $names = QueueRegistry::namesForRole($role);
        } catch (InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return 1;
        }

        $output->writeln(implode(',', $names));

        return 0;
    }
}
