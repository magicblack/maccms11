<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\ConfigService;
use app\common\service\monitor\AbnormalAccessDetector;
use app\common\service\monitor\MonitorSwitch;
use app\common\service\security\AnomalyDetector;
use think\console\Command;
use think\console\Input;
use think\console\Output;

/**
 * `php think anomaly:detect`（阶段 17「监控与安全」计划任务包 17D）：
 * 周期性检测异常访问（高频/敏感路径探测/登录爆破/UA 异常/4xx 过多，
 * 起受 `security.anomaly_track_enabled` 控制，出厂关闭），按取舍 5
 * 处置（白名单放行/自动封禁总开关关闭则仅记录/写入类端点自动封禁/
 * 读取类端点降速）。零参数，供 `ScheduleRegistry`（`every_cycle`）直接
 * 调度，真正的判定逻辑在 `AnomalyDetector::run()`。
 */
final class AnomalyDetect extends Command
{
    protected function configure(): void
    {
        $this->setName('anomaly:detect')
            ->setDescription('周期性检测异常访问并按配置处置（降速/封禁/忽略）');
    }

    protected function execute(Input $input, Output $output): int
    {
        if (!app(MonitorSwitch::class)->enabled()) {
            $output->writeln(MonitorSwitch::DISABLED_MESSAGE);

            return 0;
        }

        $detector = app(AnomalyDetector::class);
        $result   = $detector->run();
        // ：IP×分钟聚合（v10 `AbnormalAccessDetector`），同受 `security.anomaly_track_enabled` 控制
        $abnormal = (app(ConfigService::class)->get('security')['anomaly_track_enabled'] ?? false) === true
            ? app(AbnormalAccessDetector::class)->run()
            : ['minutes' => 0, 'suspicious' => 0, 'high' => 0];

        $output->writeln(sprintf(
            '<info>异常检测完成：high_frequency=%d sensitive_path=%d login_bruteforce=%d ua_anomaly=%d err4=%d abnormal_access=%d/%d</info>',
            $result['high_frequency'],
            $result['sensitive_path'],
            $result['login_bruteforce'],
            $result['ua_anomaly'],
            $result['err4'],
            $abnormal['suspicious'],
            $abnormal['high'],
        ));

        // ：本轮检测实际使用的阈值，与 access_anomaly.matched_rule 同源；排查「库值与执行值是否一致」用。
        $th = $detector->thresholds();
        $output->writeln(sprintf('阈值：err4=%d high_frequency=%d/%dmin', $th['err4'], $th['high_frequency'], $th['high_frequency_window_minutes']));

        return 0;
    }
}
