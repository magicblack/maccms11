<?php

declare(strict_types=1);

namespace app\common\command;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ai\SeoAiService;
use app\common\service\ConfigService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * `php think seo:generate --mid=1|2 --limit=100 --id=0`：批量生成 AI SEO（，照 v10 `application/command/SeoAiGenerate.php`，
 * 站长升级前写在系统 crontab 里的命令照常可用）。参数、默认值、输出文案同 v10：
 *
 * - `--mid` 只认 1（影片）、2（文章），其它输出 `invalid mid, use 1 or 2` 后结束，不调 AI（退出码 0，同 v10）；
 * - `--id>0` 只处理该条，**不看审核状态**；否则取已审核（`status=1`）内容按 id 降序前 `--limit` 条（`max(1, intval)`）；
 * - 每条输出 `ok: <id>` 或 `fail: <id> - <原因>`，最后 `done, success=N, fail=M`。AI 成功与降级（未配置/调用失败）都算 `ok`（v10
 *   `generateAndSave()` 两种 status 都返回 code=1）；内容不存在为 `vod not found`/`art not found`（v10 `generateByMidObj()` 文案）。
 *
 * 生成走 `SeoAiService`（与后台单条生成同一条路径：凭据、降级、写 `seo_ai_result`、页面缓存失效），语言取 `lang.default`
 * （同后台 `ContentAi::seoLanguage()`；v10 取系统语言 `maccms.app.lang`）。
 */
final class SeoGenerate extends Command
{
    private const TABLES = [1 => 'vod', 2 => 'art'];

    protected function configure(): void
    {
        $this->setName('seo:generate')
            ->setDescription('Generate AI SEO metadata for content')
            ->addOption('mid', null, Option::VALUE_OPTIONAL, '1=vod,2=art', '1')
            ->addOption('limit', null, Option::VALUE_OPTIONAL, 'Batch size', '100')
            ->addOption('id', null, Option::VALUE_OPTIONAL, 'Generate only one content ID', '0');
    }

    protected function execute(Input $input, Output $output): int
    {
        $mid   = (int) $input->getOption('mid');
        $limit = max(1, (int) $input->getOption('limit'));
        $oneId = (int) $input->getOption('id');

        if (!isset(self::TABLES[$mid])) {
            $output->writeln('invalid mid, use 1 or 2');

            return 0;
        }

        if ($oneId > 0) {
            $ids = [$oneId];
        } else {
            /** @var array<int, int|string> $column */
            $column = Db::name(self::TABLES[$mid])->where('status', 1)->order('id', 'desc')->limit($limit)->column('id');
            $ids    = array_map('intval', $column);
        }

        /** @var SeoAiService $seoAi */
        $seoAi = app(SeoAiService::class);
        /** @var ConfigService $config */
        $config = app(ConfigService::class);
        $lang   = (string) ($config->get('lang')['default'] ?? '');
        if ($lang === '') {
            $lang = 'zh-Hans';
        }

        $ok   = 0;
        $fail = 0;
        foreach ($ids as $id) {
            try {
                $seoAi->generate($seoAi->prepare($mid, $id, $lang));
            } catch (ApiException $e) {
                $fail++;
                $output->writeln('fail: ' . $id . ' - ' . ($e->code() === ErrorCode::NotFound ? self::TABLES[$mid] . ' not found' : $e->getMessage()));

                continue;
            } catch (Throwable $e) {
                Log::error('AI SEO generate failed (mid=' . $mid . ', id=' . $id . '): ' . $e->getMessage());
                $fail++;
                $output->writeln('fail: ' . $id . ' - ' . $e->getMessage());

                continue;
            }
            $ok++;
            $output->writeln('ok: ' . $id);
        }

        $output->writeln('done, success=' . $ok . ', fail=' . $fail);

        return 0;
    }
}
