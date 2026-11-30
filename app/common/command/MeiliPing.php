<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\ConfigService;
use app\common\service\search\MeiliClient;
use think\console\Command;
use think\console\Input;
use think\console\Output;
use Throwable;

/**
 * `php think meili:ping`（阶段 5D-0「运维与配置骨架」计划「一个连通性自检
 * 命令」）：向 `config.meili`（`host`/`port`/`timeout`）指向的 Meilisearch
 * 实例发一次 `GET /version`，验证服务是否可达。
 *
 * 这是整个 5D 降级哲学的第一块砖：Meili 不可达时必须返回非 0 退出码，
 * **不得抛出未捕获异常**（后续 5D-2 的查询降级路径要能安全地假设这类探测
 * 失败只是「返回 false/非 0」，不会把异常甩给调用方）——因此 execute() 全程
 * 包在 try/catch 里。
 *
 * 鉴权凭据同 `MeiliClient::apiKeyOf()`（`.env` 优先，其次后台 `meili.api_key`，），
 * 不在任何输出里回显。
 */
final class MeiliPing extends Command
{
    protected function configure(): void
    {
        $this->setName('meili:ping')
            ->setDescription('检测 Meilisearch 连通性（配置见 GET /admin/config/meili）');
    }

    protected function execute(Input $input, Output $output): int
    {
        try {
            return $this->ping($output);
        } catch (Throwable $e) {
            $output->writeln(sprintf('<error>Meilisearch 探测失败：%s</error>', $e->getMessage()));

            return 1;
        }
    }

    private function ping(Output $output): int
    {
        /** @var ConfigService $configService */
        $configService = app(ConfigService::class);
        $config        = $configService->get('meili');

        $timeout   = (int) $config['timeout'];
        $masterKey = MeiliClient::apiKeyOf($config);

        $url = MeiliClient::baseUrlOf($config) . '/version';

        $ch = curl_init($url);
        if ($ch === false) {
            $output->writeln('<error>Meilisearch 不可达：无法初始化 HTTP 请求</error>');

            return 1;
        }

        $headers = ['Accept: application/json'];
        if ($masterKey !== '') {
            $headers[] = 'Authorization: Bearer ' . $masterKey;
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => $timeout,
        ] + MeiliClient::tlsCurlOptions($config));

        $body     = curl_exec($ch);
        $errno    = curl_errno($ch);
        $error    = curl_error($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno !== 0 || $body === false) {
            $output->writeln(sprintf('<error>Meilisearch 不可达：%s</error>', $error !== '' ? $error : ('curl errno ' . $errno)));

            return 1;
        }

        if ($httpCode !== 200) {
            $output->writeln(sprintf('<error>Meilisearch 返回异常状态码：%d</error>', $httpCode));

            return 1;
        }

        /** @var mixed $data */
        $data = json_decode((string) $body, true);
        if (!is_array($data)) {
            $output->writeln('<error>Meilisearch 返回内容无法解析</error>');

            return 1;
        }

        $output->writeln(sprintf(
            '<info>Meilisearch 可达：pkgVersion=%s commitSha=%s</info>',
            is_string($data['pkgVersion'] ?? null) ? $data['pkgVersion'] : 'unknown',
            is_string($data['commitSha'] ?? null) ? $data['commitSha'] : 'unknown'
        ));

        return 0;
    }
}
