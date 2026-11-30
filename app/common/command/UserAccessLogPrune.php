<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\ConfigService;
use app\common\service\security\UserAccessLogPruneService;
use InvalidArgumentException;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Lang;

final class UserAccessLogPrune extends Command
{
    protected function configure(): void
    {
        Lang::switchLangSet((string) app()->config->get('lang.default_lang', 'zh-Hans'));
        $this->setName('user-access-log:prune')
            ->addOption('days', null, Option::VALUE_OPTIONAL, Lang::get('user_access_log_prune.help_days'))
            ->addOption('anonymize-days', null, Option::VALUE_OPTIONAL, Lang::get('user_access_log_prune.help_anonymize_days'))
            ->addOption('max', null, Option::VALUE_OPTIONAL, Lang::get('user_access_log_prune.help_max'))
            ->setDescription(Lang::get('user_access_log_prune.description'));
    }

    protected function execute(Input $input, Output $output): int
    {
        $options = [];
        foreach (['days', 'anonymize-days', 'max'] as $name) {
            $option = $input->getOption($name);
            if ($option === null) {
                $options[$name] = null;

                continue;
            }
            $filtered = filter_var($option, FILTER_VALIDATE_INT);
            if ($filtered === false) {
                $output->writeln('<error>' . Lang::get('user_access_log_prune.integer_invalid', ['option' => $name]) . '</error>');

                return 1;
            }
            $options[$name] = $filtered;
        }

        $monitor = [];
        if ($options['days'] === null || $options['anonymize-days'] === null) {
            $monitor = app(ConfigService::class)->get('monitor');
        }
        $days = $options['days']           ?? max(1, min(365, (int) ($monitor['retain_user_access_days'] ?? UserAccessLogPruneService::DEFAULT_DAYS)));
        $anon = $options['anonymize-days'] ?? max(0, min(365, (int) ($monitor['user_access_anonymize_days'] ?? UserAccessLogPruneService::DEFAULT_ANONYMIZE_DAYS)));
        $max  = $options['max']            ?? UserAccessLogPruneService::DEFAULT_MAX_ROWS;

        try {
            $result = app(UserAccessLogPruneService::class)->prune($days, $anon, $max);
        } catch (InvalidArgumentException $exception) {
            $output->writeln('<error>' . $exception->getMessage() . '</error>');

            return 1;
        }

        $output->writeln('<info>' . Lang::get('user_access_log_prune.result', $result) . '</info>');

        return 0;
    }
}
