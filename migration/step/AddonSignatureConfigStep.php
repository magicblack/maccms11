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
 * v10 本地插件包签名配置 -> v11 `plugin_market.require_local_signature` / `local_public_key`。
 *
 * 照 v10 `AddonSecureInstaller` 的读法：
 * - `requireSignature()`（`:61-66`）：`!empty($GLOBALS['config']['addon']['require_local_signature'])`，所以 `'0'`、`''`、`0` 为关，其余为开；
 * - `loadPublicKeyPem()`（`:469-489`）：`addon.local_public_key` 非空字符串时，含 `-----BEGIN` 当 PEM 文本，否则当 .pem 文件路径读；
 *   两者都没有结果时读 `application/data/addon/local_public.pem`。
 * 路径指向的文件读不到（迁移机器上不存在）时写 warn 并照 v10 回落默认文件；读到的不是合法公钥时写 warn，不写该键。
 * v10 出厂 `maccms.php` 没有 `addon` 段，也没有 `local_public.pem`，与 v11 出厂值相同，此时什么都不写。
 * 同一份文件的 `addon_cloud.legacy_catalog`一并迁到 `plugin_market.legacy_catalog`：只有 v10 判为关闭的
 * `'0'`/`0` 写 false，其余（含未配置）保持出厂 true。
 * 文件经 `PhpArrayFileReader` 的 token 白名单解析，不执行。幂等：重复执行写同一组值。
 */
final class AddonSignatureConfigStep implements Step
{
    public const CONFIG_FILE = 'application/extra/maccms.php';

    public const DEFAULT_KEY_FILE = 'application/data/addon/local_public.pem';

    public function __construct(
        private readonly string $v10Root,
        private readonly ConfigService $configService,
    ) {
    }

    public function name(): string
    {
        return 'addon_signature_config';
    }

    public function precheck(Report $report): void
    {
        $values = $this->plan($report);
        if ($values !== null && $values !== []) {
            $report->info($this->name(), ReportCode::ADDON_SIGNATURE_CONFIG_MIGRATED, self::CONFIG_FILE, 0, '预检：将写入 plugin_market ' . self::describe($values) . '（precheck 不写库）');
        }
    }

    public function run(Report $report): void
    {
        $values = $this->plan($report);
        if ($values === null || $values === []) {
            return;
        }

        $this->configService->update('plugin_market', $values);
        $report->info($this->name(), ReportCode::ADDON_SIGNATURE_CONFIG_MIGRATED, self::CONFIG_FILE, 0, '已写入 plugin_market ' . self::describe($values));
    }

    /** @return array<string, bool|string>|null null 表示没有可读的源（已报告） */
    private function plan(Report $report): ?array
    {
        $root = V10SiteRoot::resolve($this->v10Root, $this->name(), $report);
        if ($root === null) {
            return null;
        }

        $addon = [];
        $cloud = [];
        $path  = $root . '/' . self::CONFIG_FILE;
        if (is_file($path)) {
            try {
                $raw = PhpArrayFileReader::read($path);
            } catch (UnsafePhpArrayFileException $e) {
                $report->error($this->name(), ReportCode::V10_CONFIG_FILE_UNSAFE, self::CONFIG_FILE, 0, $e->getMessage());

                return null;
            }
            $addon = is_array($raw['addon'] ?? null) ? $raw['addon'] : [];
            $cloud = is_array($raw['addon_cloud'] ?? null) ? $raw['addon_cloud'] : [];
        }

        $values = [];
        // ：v10 `Addon::fetchLegacyOnlineCatalog()`（`:165-170`）只在 `(string) addon_cloud.legacy_catalog === '0'` 时关闭旧目录。
        if (array_key_exists('legacy_catalog', $cloud) && is_scalar($cloud['legacy_catalog']) && (string) $cloud['legacy_catalog'] === '0') {
            $values['legacy_catalog'] = false;
        }
        if (array_key_exists('require_local_signature', $addon)) {
            $values['require_local_signature'] = !empty($addon['require_local_signature']);
        }

        $pem     = '';
        $source  = '';
        $setting = $addon['local_public_key'] ?? null;
        if (is_string($setting) && trim($setting) !== '') {
            $setting = trim($setting);
            if (str_contains($setting, '-----BEGIN')) {
                $pem    = $setting;
                $source = 'local_public_key';
            } elseif (is_file($setting) && is_readable($setting)) {
                $pem    = trim((string) file_get_contents($setting));
                $source = $setting;
            } else {
                $report->warn($this->name(), ReportCode::ADDON_SIGNATURE_CONFIG_INVALID, self::CONFIG_FILE, 'local_public_key', "v10 local_public_key 指向的文件 \"{$setting}\" 在迁移机器上读不到，照 v10 回落 " . self::DEFAULT_KEY_FILE);
            }
        }
        if ($pem === '' && is_file($root . '/' . self::DEFAULT_KEY_FILE)) {
            $pem    = trim((string) file_get_contents($root . '/' . self::DEFAULT_KEY_FILE));
            $source = self::DEFAULT_KEY_FILE;
        }
        if ($pem !== '') {
            if (openssl_pkey_get_public($pem) === false || strlen($pem) > 10000) {
                $report->warn($this->name(), ReportCode::ADDON_SIGNATURE_CONFIG_INVALID, self::CONFIG_FILE, 'local_public_key', "{$source} 不是合法的 PEM 公钥（v10 验签同样失败），未写入");
            } else {
                $values['local_public_key'] = $pem;
            }
        }

        if ($values === []) {
            $report->info($this->name(), ReportCode::ADDON_SIGNATURE_CONFIG_MIGRATED, self::CONFIG_FILE, 0, 'v10 未配置本地插件包签名，保持出厂值（= v10 缺省）');
        }

        return $values;
    }

    /** @param array<string, bool|string> $values */
    private static function describe(array $values): string
    {
        if (isset($values['local_public_key'])) {
            $values['local_public_key'] = '（PEM 公钥 ' . strlen((string) $values['local_public_key']) . ' 字节）';
        }

        return (string) json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
