<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\ConfigService;
use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\facade\Db;

/**
 * `php think chatroom:clean`（阶段 9「互动与社交」计划任务包 9D「弹幕 +
 * 聊天室」）：清理 `chat_message` 表里超过 `config.chatroom.retain_days`
 * 天的历史消息（按 `created_at` 判定）。`retain_days<=0` 视为不自动清理
 * （同 `SocialRateLimiter::assert()` 的 `max<=0||window<=0` ＝不限制这条
 * 语义一致的"0 关闭"约定），本次执行直接跳过、退出码仍为 0。
 *
 * 无状态铁律：保留期本身来自 `config` 表（`ConfigService`），不读命令行
 * 参数也不落任何本地文件，多节点各自跑这条命令效果一致、互不冲突（按
 * `created_at` 范围删除天然幂等）。
 *
 * 本命令只交付命令本身，尚未接入 `docker/` 编排里的 scheduler 定时任务——
 * 建议加入 scheduler 命令列表（如每 60 分钟跑一次 `chatroom:clean`，与
 * 既有 `buffer:flush` 等命令同一节奏），`deploy/` 在本仓库之外，本任务包
 * 不直接改，见 `docs/contracts/admin-chatroom.md`「历史消息保留」。
 */
final class ChatroomClean extends Command
{
    protected function configure(): void
    {
        $this->setName('chatroom:clean')
            ->setDescription('清理超过 config.chatroom.retain_days 天的聊天室历史消息');
    }

    protected function execute(Input $input, Output $output): int
    {
        /** @var ConfigService $configService */
        $configService = app(ConfigService::class);

        $cfg  = $configService->get('chatroom');
        $days = (int) $cfg['retain_days'];

        if ($days <= 0) {
            $output->writeln('<info>config.chatroom.retain_days<=0，不自动清理，跳过</info>');

            return 0;
        }

        $threshold = date('Y-m-d H:i:s', time() - $days * 86400);
        $deleted   = Db::name('chat_message')->where('created_at', '<', $threshold)->delete();

        $output->writeln(sprintf('<info>已清理 %d 行超过 %d 天的聊天室历史消息</info>', $deleted, $days));

        return 0;
    }
}
