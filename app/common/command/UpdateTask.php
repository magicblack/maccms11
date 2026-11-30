<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\service\AppVersionService;
use app\common\service\update\ArtifactDownloader;
use app\common\service\update\ArtifactExtractor;
use app\common\service\update\SiteState;
use app\common\service\update\UpdateStateService;
use app\common\service\update\UpdateTaskService;
use app\common\service\update\UpdateTaskVerifier;
use app\common\service\update\VerifiedManifest;
use DateTimeImmutable;
use think\console\Command;
use think\console\Input;
use think\console\input\Argument;
use think\console\input\Option;
use think\console\Output;
use think\db\PDOConnection;
use think\facade\Db;

/**
 * ：宿主执行器与 Web 侧共用的受限任务 CLI。
 *
 * 只暴露固定动作与白名单字段；**不接受** URL、路径、shell、compose 参数。执行器用
 * `update:task claim` 取任务、`update:task finish/fail` 写终态；Web 侧只创建任务行。
 *
 * 例：php think update:task claim --executor=host-1
 */
final class UpdateTask extends Command
{
    protected function configure(): void
    {
        $this->setName('update:task')
            ->setDescription('官方更新任务：claim/heartbeat/finish/fail/cancel/rollback/policy/state/manifest')
            ->addArgument('op', Argument::REQUIRED, 'claim|heartbeat|finish|fail|cancel|rollback|policy|state|manifest')
            ->addOption('executor', null, Option::VALUE_REQUIRED, '执行器标识', 'executor')
            ->addOption('task', null, Option::VALUE_REQUIRED, 'task_id')
            ->addOption('error', null, Option::VALUE_REQUIRED, '错误码')
            ->addOption('actor', null, Option::VALUE_REQUIRED, '操作者标识', 'cli')
            ->addOption('enable', null, Option::VALUE_REQUIRED, '1/0（policy）')
            ->addOption('limit', null, Option::VALUE_REQUIRED, '列表条数', '20')
            ->addOption('envelope', null, Option::VALUE_REQUIRED, '清单信封路径（enqueue，服务端本地文件）')
            ->addOption('requested-by', null, Option::VALUE_REQUIRED, '管理员 id（enqueue）', '1')
            ->addOption('manifest-version', null, Option::VALUE_REQUIRED, '版本（enqueue）')
            ->addOption('channel', null, Option::VALUE_REQUIRED, '通道（enqueue）', 'stable')
            ->addOption('sequence', null, Option::VALUE_REQUIRED, 'sequence（enqueue）', '1')
            ->addOption('artifact-sha', null, Option::VALUE_REQUIRED, '制品 sha256（enqueue）')
            ->addOption('deadline-minutes', null, Option::VALUE_REQUIRED, '截止分钟（enqueue）', '120')
            ->addOption('archive', null, Option::VALUE_REQUIRED, '制品路径（extract）')
            ->addOption('dest', null, Option::VALUE_REQUIRED, '解包目标目录（extract）');
    }

    protected function execute(Input $input, Output $output): int
    {
        $op       = (string) $input->getArgument('op');
        $executor = (string) $input->getOption('executor');
        $taskId   = (string) $input->getOption('task');
        $actor    = (string) $input->getOption('actor');
        $tasks    = new UpdateTaskService();
        $state    = new UpdateStateService();

        switch ($op) {
            case 'claim':
                $task = $tasks->claimNext($executor);
                if ($task === null) {
                    $output->writeln('NONE=1');

                    return 0;
                }
                foreach (['task_id', 'channel', 'version', 'sequence', 'artifact_sha256', 'manifest_sha256', 'deadline', 'requested_by', 'status'] as $key) {
                    $output->writeln(strtoupper($key) . '=' . (string) ($task[$key] ?? ''));
                }

                return 0;

            case 'heartbeat':
                $output->writeln($tasks->heartbeat($taskId, $executor) ? 'OK=1' : 'OK=0');

                return 0;

            case 'finish':
            case 'fail':
                $error = $input->getOption('error');
                $tasks->finish($taskId, $op === 'finish', is_string($error) && $error !== '' ? $error : null, $actor);
                $output->writeln('OK=1');

                return 0;

            case 'cancel':
                $output->writeln('STATUS=' . $tasks->requestCancel($taskId, $actor));

                return 0;

            case 'ack-cancel':
                $tasks->acknowledgeCancel($taskId, $actor);
                $output->writeln('OK=1');

                return 0;

            case 'show':
                $task = $tasks->requireTask($taskId);
                foreach (['task_id', 'channel', 'version', 'status', 'artifact_sha256', 'manifest_sha256', 'deadline'] as $key) {
                    $output->writeln(strtoupper($key) . '=' . (string) ($task[$key] ?? ''));
                }

                return 0;

            case 'rollback':
                $tasks->markRolledBack($taskId, $actor);
                $output->writeln('OK=1');

                return 0;

            case 'policy':
                $state->setPolicy((string) $input->getOption('enable') === '1', $actor);
                $output->writeln('OK=1');

                return 0;

            case 'state':
                $output->writeln((string) json_encode([
                    'stable'   => $state->get('stable'),
                    'security' => $state->get('security'),
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

                return 0;

            case 'enqueue':
                $envelopePath = (string) $input->getOption('envelope');
                $envelope     = is_file($envelopePath) ? (string) file_get_contents($envelopePath) : '';
                $decoded      = self::manifestBytes($envelope);
                if ($envelope === '' || $decoded === null) {
                    $output->writeln('OK=0');

                    return 1;
                }
                $task = $tasks->create(
                    UpdateTaskService::ACTION_INSTALL,
                    (string) $input->getOption('channel'),
                    (string) $input->getOption('manifest-version'),
                    (string) $input->getOption('artifact-sha'),
                    hash('sha256', $decoded),
                    $envelope,
                    (int) $input->getOption('sequence'),
                    (int) $input->getOption('requested-by'),
                    new DateTimeImmutable('+' . max(1, (int) $input->getOption('deadline-minutes')) . ' minutes'),
                    $actor,
                );
                $output->writeln('OK=1');
                $output->writeln('TASK_ID=' . (string) $task['task_id']);

                return 0;

            case 'verify':
                $manifest = $this->verifyTask($tasks, $state, $taskId);
                foreach ([
                    'VERIFIED_VERSION' => $manifest->version,
                    'ARTIFACT_URL'     => $manifest->artifact['url'],
                    'ARTIFACT_SHA256'  => $manifest->artifact['sha256'],
                    'ARTIFACT_SIZE'    => (string) $manifest->artifact['size'],
                    'ARTIFACT_FORMAT'  => $manifest->artifact['format'],
                    'MANIFEST_SHA256'  => $manifest->manifestSha256,
                    'OK'               => '1',
                ] as $key => $value) {
                    $output->writeln($key . '=' . $value);
                }

                return 0;

            case 'download':
                $manifest  = $this->verifyTask($tasks, $state, $taskId);
                $directory = (string) getenv('UPDATE_DOWNLOAD_DIR');
                if ($directory === '' || !is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
                    $output->writeln('OK=0');

                    return 1;
                }
                $artifact = (new ArtifactDownloader(temporaryDirectory: $directory))->download($manifest, (new UpdateTaskVerifier($state))->trustRootFor((string) $manifest->channel));
                $target   = $directory . '/artifact.' . $manifest->version . '.' . $manifest->artifact['format'];
                if (!@rename($artifact->path, $target)) {
                    $artifact->delete();
                    $output->writeln('OK=0');

                    return 1;
                }
                $output->writeln('OK=1');
                $output->writeln('ARTIFACT_PATH=' . $target);
                $output->writeln('ARTIFACT_SHA256=' . $manifest->artifact['sha256']);

                return 0;

            case 'extract':
                $archive = (string) $input->getOption('archive');
                $dest    = (string) $input->getOption('dest');
                (new ArtifactExtractor())->extract($archive, $dest);
                $output->writeln('OK=1');

                return 0;

            case 'manifest':
                $task = $tasks->requireTask($taskId);
                $output->writeln(base64_encode((string) $task['manifest_envelope']));

                return 0;

            case 'list':
                $output->writeln((string) json_encode($tasks->recent((int) $input->getOption('limit')), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

                return 0;
        }

        $output->writeln('用法：php think update:task <claim|heartbeat|finish|fail|cancel|rollback|policy|state|manifest|list>');

        return 2;
    }

    private static function manifestBytes(string $envelope): ?string
    {
        $decoded = json_decode($envelope, true, 32);
        if (!is_array($decoded) || !is_string($decoded['manifest'] ?? null)) {
            return null;
        }

        return \app\common\service\update\ProtocolCodec::base64UrlDecode($decoded['manifest']);
    }

    private function verifyTask(UpdateTaskService $tasks, UpdateStateService $state, string $taskId): VerifiedManifest
    {
        $task       = $tasks->requireTask($taskId);
        $runtime    = getenv('UPDATE_RUNTIME') ?: 'frankenphp';
        $connection = Db::connect();
        /** @var PDOConnection $connection */
        $schemaRows  = $connection->query('SELECT MAX(`version`) AS `v` FROM `migrations`');
        $schemaValue = isset($schemaRows[0]['v']) ? (int) $schemaRows[0]['v'] : 0;
        $site        = new SiteState(
            (new AppVersionService())->version(),
            null,
            $schemaValue,
            PHP_VERSION,
            'mysql',
            $runtime,
        );
        $confirmed = getenv('UPDATE_CONFIRM_VERSION');
        $confirmed = is_string($confirmed) && $confirmed !== '' ? $confirmed : null;

        return (new UpdateTaskVerifier($state))->verifyInstall($task, $site, $state->policyEnabled(), $confirmed);
    }
}
