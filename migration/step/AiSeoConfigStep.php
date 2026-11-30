<?php

declare(strict_types=1);

namespace migration\step;

use app\common\service\ConfigService;
use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\PhpArrayFileReader;
use migration\support\UnsafePhpArrayFileException;
use migration\support\V10SiteRoot;

/**
 * v10 `application/extra/maccms.php` 的 `ai_seo` 段 → v11 `ai_seo` scope（ 第 5 批 C，与 `seo_ai_result` 一起迁：
 * 只迁结果不迁 `template_inject` 开关，前台不会展示）。
 *
 * 取值照 v10 读取方式（`admin/controller/System.php:1189-1214`、`common/util/SeoAi.php:114-120`）：
 * - 三个开关只认 `'1'`；
 * - `provider`：v10 只有小写后等于 `openai` 才真正调用模型，其它值一律走兜底文案。v11 枚举是 openai/claude，且同样只有 openai 会生成
 *   （`SeoAiService::canGenerate()`），所以非 openai 写 `claude` 以保持「不生成、走兜底」的行为，记 warn；
 * - `api_base` 空 → v10 默认 `https://api.openai.com/v1`；`timeout` 照 v10 `max(5, …)`，超过 v11 上限 600 钳到 600 并 warn；
 * - `api_key` 原样写入（`keepLiteralSecrets`）。
 * 文件没有 `ai_seo` 段时不写（v11 出厂值 = v10 出厂值：v10 默认 `maccms.php` 没有该段，后台表单缺省即关闭）。幂等：重复执行写同一组值。
 */
final class AiSeoConfigStep implements Step
{
    private const CONFIG_FILE = 'application/extra/maccms.php';

    public function __construct(
        private readonly string $v10Root,
        private readonly ConfigService $configService,
    ) {
    }

    public function name(): string
    {
        return 'ai_seo_config';
    }

    public function precheck(Report $report): void
    {
        if ($this->plan($report) !== null) {
            $report->info($this->name(), ReportCode::AI_SEO_CONFIG_MIGRATED, self::CONFIG_FILE, 0, '预检：将写入 ai_seo 配置（precheck 不写库）');
        }
    }

    public function run(Report $report): void
    {
        $values = $this->plan($report);
        if ($values === null) {
            return;
        }
        $this->configService->update('ai_seo', $values, true);
        $report->info($this->name(), ReportCode::AI_SEO_CONFIG_MIGRATED, self::CONFIG_FILE, 0, '已写入 ai_seo 配置（enabled=' . ($values['enabled'] ? '1' : '0') . '，template_inject=' . ($values['template_inject'] ? '1' : '0') . '）');
    }

    /**
     * @return array<string, bool|int|string>|null
     */
    private function plan(Report $report): ?array
    {
        $root = V10SiteRoot::resolve($this->v10Root, $this->name(), $report);
        if ($root === null) {
            return null;
        }
        $path = $root . '/' . self::CONFIG_FILE;
        if (!is_file($path)) {
            $report->info($this->name(), ReportCode::AI_SEO_CONFIG_MIGRATED, self::CONFIG_FILE, 0, 'v10 站点没有 maccms.php，无 AI SEO 配置可迁');

            return null;
        }
        try {
            $raw = PhpArrayFileReader::read($path);
        } catch (UnsafePhpArrayFileException $e) {
            $report->error($this->name(), ReportCode::V10_CONFIG_FILE_UNSAFE, self::CONFIG_FILE, 0, $e->getMessage());

            return null;
        }
        $ai = $raw['ai_seo'] ?? null;
        if (!is_array($ai)) {
            $report->info($this->name(), ReportCode::AI_SEO_CONFIG_MIGRATED, self::CONFIG_FILE, 0, 'maccms.php 没有 ai_seo 段，保持出厂值（关闭）');

            return null;
        }

        $str = static fn (string $key): string => is_scalar($ai[$key] ?? null) ? trim((string) $ai[$key]) : '';

        $provider = strtolower($str('provider'));
        if ($provider !== 'openai') {
            $report->warn($this->name(), ReportCode::AI_SEO_CONFIG_ADJUSTED, self::CONFIG_FILE, 'provider', "v10 provider=\"{$provider}\" 不会调用模型（v10 只有 openai 会生成），写 claude 以保持只用兜底文案");
            $provider = 'claude';
        }

        $model = $str('model');
        if ($model === '' || mb_strlen($model) > 100 || preg_match('/[<>{};]/u', $model) === 1) {
            if ($model !== '') {
                $report->warn($this->name(), ReportCode::AI_SEO_CONFIG_ADJUSTED, self::CONFIG_FILE, 'model', 'v10 model 不合 v11 取值规则，改用 gpt-4o-mini');
            }
            $model = 'gpt-4o-mini';
        }

        $apiBase = $str('api_base');
        if ($apiBase === '' || filter_var($apiBase, FILTER_VALIDATE_URL) === false || !preg_match('#^https?://#i', $apiBase) || strlen($apiBase) > 255) {
            if ($apiBase !== '') {
                $report->warn($this->name(), ReportCode::AI_SEO_CONFIG_ADJUSTED, self::CONFIG_FILE, 'api_base', 'v10 api_base 不是合法 http(s) 地址，改用 https://api.openai.com/v1');
            }
            $apiBase = 'https://api.openai.com/v1';
        }

        $timeout = max(5, (int) ($ai['timeout'] ?? 20));
        if ($timeout > 600) {
            $report->warn($this->name(), ReportCode::AI_SEO_CONFIG_ADJUSTED, self::CONFIG_FILE, 'timeout', "v10 timeout={$timeout} 超过 v11 上限，按 600 写入");
            $timeout = 600;
        }

        $apiKey = $str('api_key');
        if (mb_strlen($apiKey) > 255) {
            $report->warn($this->name(), ReportCode::AI_SEO_CONFIG_ADJUSTED, self::CONFIG_FILE, 'api_key', 'v10 api_key 超过 255 字符，未迁移，请在 v11 后台重新填写');
            $apiKey = '';
        }

        return [
            'enabled'         => $str('enabled')         === '1',
            'auto_generate'   => $str('auto_generate')   === '1',
            'template_inject' => $str('template_inject') === '1',
            'provider'        => $provider,
            'model'           => $model,
            'api_base'        => $apiBase,
            'api_key'         => $apiKey,
            'timeout'         => $timeout,
        ];
    }
}
