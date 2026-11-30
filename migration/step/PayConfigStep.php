<?php

declare(strict_types=1);

namespace migration\step;

use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\trade\PayChannelCatalog;
use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\PhpArrayFileReader;
use migration\support\UnsafePhpArrayFileException;
use migration\support\V10SiteRoot;

/**
 * v10 `application/extra/maccms.php` 的 `pay` 段支付网关凭据 → v11 `pay` scope。不迁的话升级后
 * 全部通道凭据丢失，站点无法收款。
 *
 * **逐键映射**（来源：v10 各驱动 `application/common/extend/pay/*.php` 的读取点，与后台支付设置表单
 * `application/admin/view_new/extend/pay/*.html` 的字段；值一律 `trim()`，v10 驱动使用时也 `trim()`）：
 *
 * | v10 键（`pay` 段） | v11 键 | v10 读取点 |
 * |---|---|---|
 * | `alipay.appid` | `alipay_app_id` | `Alipay.php:16`（partner） |
 * | `alipay.account` | `alipay_mapi_account` | `Alipay.php:17`（seller_email） |
 * | `alipay.appkey` | `alipay_mapi_key`（密钥） | `Alipay.php:103,138`（md5 签名） |
 * | `weixin.appid` / `mchid` / `appkey` | `weixin_app_id` / `weixin_mch_id` / `weixin_api_key`（密钥） | `Weixin.php:13-14,72` |
 * | `codepay.appid` / `appkey` / `type` | `codepay_app_id` / `codepay_secret`（密钥） / `codepay_pay_type` | `Codepay.php:18,45,77`；`type` 是前台可选子渠道（`Payment::payMethodsForConfig()`） |
 * | `codepay.ac` | `codepay_act` | `Codepay.php:25`（发给网关的 `ac`） |
 * | `zhapay.appid` / `appkey` / `type` / `act` | `zhapay_app_id` / `zhapay_secret`（密钥） / `zhapay_pay_type` / `zhapay_settle_mode` | `Zhapay.php:18,25,46,78` |
 * | `epay.api_url` / `appid` / `appkey` | `epay_gateway_url` / `epay_app_id` / `epay_secret`（密钥） | `Epay.php:17-48`（`api_url . 'submit.php'`，v11 驱动同样拼接） |
 * | `jeepay.api_url` / `mch_no` / `appid` / `appkey` / `way_codes` | `jeepay_gateway_url` / `jeepay_mch_no` / `jeepay_app_id` / `jeepay_secret`（密钥） / `jeepay_way_codes` | `Jeepay.php:18-27,138` |
 *
 * **换算与 v11 才有的字段**：
 * - v10 支付宝只有 mapi（即时到账 md5）一种接法（`Alipay.php:26` 表单提交到 `https://mapi.alipay.com/gateway.do`），v10 有
 *   支付宝段时写 `alipay_mode = mapi`、`alipay_gateway_url = https://mapi.alipay.com/gateway.do`（v11 出厂是 openapi）。
 * - 码支付：v10 驱动读的是 `codepay.ac`（`Codepay.php:25`），后台表单存的却是 `codepay.act`，所以 v10 实际发给网关的 `ac`
 *   恒为空串（键不存在）。照 v10 结果：`codepay_act` = `ac` 原值，没有 `ac` 键时写空串；`act` 是 v10 死键。
 * - `pay.driver`（v11 原生下单未指定通道时的回落值，`OrderService.php:374`；v10 没有这个概念，用户总是自选）：迁移后按
 *   alipay、codepay、epay、jeepay、weixin、zhapay 的顺序取第一个已配齐（{@see PayChannelCatalog::isReady()}）的通道，
 *   一个都没配齐时不动。
 * - `jeepay.verify_ssl`→ `jeepay_verify_ssl`：照 v10 `Jeepay.php:243-248` 的 `intval()`，非 0 为 true（校验 TLS 证书），
 *   0（含非数字串）为 false；没有该键不写（v11 出厂 true = v10 缺省 1）。
 * - v10 段里没有的键不写（保持 v11 出厂值）；v10 有该键就以 v10 为准覆盖（v11 尚未发布，作者 2026-10-08）。
 *
 * **不在本步骤**：`pay.min`、`pay.scale`、`pay.card.url` 已由 `LegacyConfigStep` 迁移；`codepay.act` 是 v10 死键（见上）。
 *
 * **值不合法**（超出 v11 字段长度、网关地址不是 http(s)、含控制字符）：该键不写、保留 v11 当前值，报 warn。密钥字段
 * （`secret => true`）在报告里只写键名，不写值；本步骤的报告一律只写键名。
 *
 * 文件用 `PhpArrayFileReader` 的 token 白名单解析，禁止 include。写入经 `ConfigService::update('pay', …, true)`（含校验与缓存
 * 失效，`true` 让密钥按字面量写入而不是被当成掩码）。幂等：重复执行写入同一组值。
 */
final class PayConfigStep implements Step
{
    public const CONFIG_FILE = 'application/extra/maccms.php';

    /** v10 键（`pay` 段内的点分路径）=> v11 `pay` scope 键。 */
    public const KEY_MAP = [
        'alipay.appid'     => 'alipay_app_id',
        'alipay.account'   => 'alipay_mapi_account',
        'alipay.appkey'    => 'alipay_mapi_key',
        'weixin.appid'     => 'weixin_app_id',
        'weixin.mchid'     => 'weixin_mch_id',
        'weixin.appkey'    => 'weixin_api_key',
        'codepay.appid'    => 'codepay_app_id',
        'codepay.appkey'   => 'codepay_secret',
        'codepay.type'     => 'codepay_pay_type',
        'codepay.ac'       => 'codepay_act',
        'zhapay.appid'     => 'zhapay_app_id',
        'zhapay.appkey'    => 'zhapay_secret',
        'zhapay.type'      => 'zhapay_pay_type',
        'zhapay.act'       => 'zhapay_settle_mode',
        'epay.api_url'     => 'epay_gateway_url',
        'epay.appid'       => 'epay_app_id',
        'epay.appkey'      => 'epay_secret',
        'jeepay.api_url'   => 'jeepay_gateway_url',
        'jeepay.mch_no'    => 'jeepay_mch_no',
        'jeepay.appid'     => 'jeepay_app_id',
        'jeepay.appkey'    => 'jeepay_secret',
        'jeepay.way_codes' => 'jeepay_way_codes',
    ];

    /** v10 支付宝即时到账网关（`Alipay.php:26`）。 */
    public const ALIPAY_MAPI_GATEWAY = 'https://mapi.alipay.com/gateway.do';

    /** `pay.driver` 回落值的选取顺序。 */
    private const DRIVER_ORDER = ['alipay', 'codepay', 'epay', 'jeepay', 'weixin', 'zhapay'];

    public function __construct(
        private readonly string $v10Root,
        private readonly ConfigService $configService,
        private readonly PayChannelCatalog $catalog,
    ) {
    }

    public function name(): string
    {
        return 'pay_config';
    }

    public function precheck(Report $report): void
    {
        $values = $this->plan($report);
        if ($values !== null) {
            $report->info($this->name(), ReportCode::PAY_CONFIG_MIGRATED, self::CONFIG_FILE, 0, '预检：将写入 pay scope 的键：' . implode(',', array_keys($values)) . '（precheck 不写库）');
        }
    }

    public function run(Report $report): void
    {
        $values = $this->plan($report);
        if ($values === null) {
            return;
        }

        $written = $this->write($values, $report);

        $driver = $this->firstReadyDriver();
        if ($driver !== null) {
            $this->configService->update('pay', ['driver' => $driver], true);
            $written[] = 'driver';
        }

        $report->info($this->name(), ReportCode::PAY_CONFIG_MIGRATED, self::CONFIG_FILE, 0, '已写入 pay scope 的键：' . implode(',', $written));
    }

    /**
     * 一次写入；校验失败时逐键重写，只跳过不合法的键（报告只写键名）。
     *
     * @param array<string, bool|string> $values
     *
     * @return list<string> 实际写入的键
     */
    private function write(array $values, Report $report): array
    {
        try {
            $this->configService->update('pay', $values, true);

            return array_keys($values);
        } catch (ApiException) {
        }

        $written = [];
        foreach ($values as $key => $value) {
            try {
                $this->configService->update('pay', [$key => $value], true);
                $written[] = $key;
            } catch (ApiException) {
                $report->warn($this->name(), ReportCode::PAY_CONFIG_VALUE_SKIPPED, self::CONFIG_FILE, $key, "v10 值不符合 v11 pay.{$key} 的要求（长度、格式或协议），未写入，保留 v11 当前值；请在后台支付设置里重填");
            }
        }

        return $written;
    }

    private function firstReadyDriver(): ?string
    {
        $cfg = $this->configService->get('pay');
        foreach (self::DRIVER_ORDER as $driver) {
            if ($this->catalog->isReady($driver, $cfg)) {
                return $driver;
            }
        }

        return null;
    }

    /**
     * 读文件并算出要写入的键值；`null` 表示本步骤什么都不写（已写报告）。
     *
     * @return array<string, bool|string>|null
     */
    private function plan(Report $report): ?array
    {
        $root = V10SiteRoot::resolve($this->v10Root, $this->name(), $report);
        if ($root === null) {
            return null;
        }

        $path = $root . '/' . self::CONFIG_FILE;
        if (!is_file($path)) {
            $report->info($this->name(), ReportCode::PAY_CONFIG_MIGRATED, self::CONFIG_FILE, 0, 'v10 站点没有 maccms.php，无支付配置可迁');

            return null;
        }

        try {
            $raw = PhpArrayFileReader::read($path);
        } catch (UnsafePhpArrayFileException $e) {
            $report->error($this->name(), ReportCode::V10_CONFIG_FILE_UNSAFE, self::CONFIG_FILE, 0, $e->getMessage());

            return null;
        }

        $pay = $raw['pay'] ?? null;
        if (!is_array($pay)) {
            $report->info($this->name(), ReportCode::PAY_CONFIG_MIGRATED, self::CONFIG_FILE, 0, 'maccms.php 没有 pay 段，保持出厂值');

            return null;
        }

        $values = [];
        foreach (self::KEY_MAP as $v10Key => $v11Key) {
            [$channel, $field] = explode('.', $v10Key, 2);
            $section           = $pay[$channel] ?? null;
            if (!is_array($section) || !array_key_exists($field, $section)) {
                continue;
            }
            if (!is_scalar($section[$field])) {
                $report->warn($this->name(), ReportCode::PAY_CONFIG_VALUE_SKIPPED, self::CONFIG_FILE, $v11Key, "v10 pay.{$v10Key} 不是标量，未写入");

                continue;
            }
            $values[$v11Key] = trim((string) $section[$field]);
        }

        // JeePay TLS 证书校验：v10 `intval($verify_ssl)`，非 0 为校验（见类文档）。
        $jeepay = $pay['jeepay'] ?? null;
        if (is_array($jeepay) && array_key_exists('verify_ssl', $jeepay)) {
            if (is_scalar($jeepay['verify_ssl'])) {
                $values['jeepay_verify_ssl'] = (int) trim((string) $jeepay['verify_ssl']) !== 0;
            } else {
                $report->warn($this->name(), ReportCode::PAY_CONFIG_VALUE_SKIPPED, self::CONFIG_FILE, 'jeepay_verify_ssl', 'v10 pay.jeepay.verify_ssl 不是标量，未写入');
            }
        }

        // 码支付：v10 驱动读 `ac`（不存在时发空串），表单存的 `act` 从未被读取（见类文档）。
        if (is_array($pay['codepay'] ?? null) && !array_key_exists('codepay_act', $values)) {
            $values['codepay_act'] = '';
        }

        // v10 支付宝只有 mapi 一种接法。
        if (is_array($pay['alipay'] ?? null)) {
            $values['alipay_mode']        = 'mapi';
            $values['alipay_gateway_url'] = self::ALIPAY_MAPI_GATEWAY;
        }

        return $values;
    }
}
