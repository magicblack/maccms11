<?php

declare(strict_types=1);

namespace migration\step;

use app\common\service\ConfigService;
use app\common\service\upload\driver\UploadDriverRegistry;
use app\common\util\ExternalImageProxy;
use migration\Report;
use migration\ReportCode;
use migration\Step;
use migration\support\PhpArrayFileReader;
use migration\support\UnsafePhpArrayFileException;
use migration\support\V10SiteRoot;

/**
 * v10 `application/extra/maccms.php` 的 `upload` 组 → v11 `upload` scope。
 *
 * | v10 | v11 | 处理 |
 * |---|---|---|
 * | `upload.mode = local` | `mode = local` | 原样 |
 * | `upload.mode = remote` | `mode = remote` | 原样；前台相对路径图片地址 = `remoteurl` + 路径 |
 * | `upload.mode = 2/3/4/5` | 先换名 `upyun/qiniu/ftp/weibo` | 同 v10 `common/model/Upload.php:14-25` |
 * | `upload.mode = ftp/qiniu/upyun/s3/weibo/uomg/alibaba` | 驱动已实现：原样；未实现：`local` | 未实现写 `upload_driver_pending` 警告 |
 * | `upload.keep_local`、`upload.api.<该驱动>.*` | `keep_local`、`api_<驱动>_<字段>` | 驱动模式下随迁（未实现也迁，驱动合入后不用重配） |
 * | `upload.remoteurl` / `img_key` / `img_api` | 同名 | 校验（口径同 `ConfigService`）不合法回落出厂值并写警告 |
 *
 * v10 驱动把图片传到外部存储，并把**完整地址**（`<驱动 url>/<相对路径>`，或图床返回的 URL）写进内容行，所以升级后已有图片地址继续有效；
 * v11 新上传写完对象存储后按 `mode` 推给驱动（`UploadService::publish()`，见 `docs/contracts/v10-upload-driver-migration.md`）。
 * 报告里只写驱动名与迁了几项，不回显任何 `upload.api.*` 配置值。文件没有 `upload` 段时什么都不写。幂等：重复执行写入同一组值（以 v10 为准）。
 */
final class UploadConfigStep implements Step
{
    public const CONFIG_FILE = 'application/extra/maccms.php';

    /** v10 数字旧值 → 驱动名（`common/model/Upload.php:14-25`）。 */
    private const LEGACY_NUMERIC = ['2' => 'upyun', '3' => 'qiniu', '4' => 'ftp', '5' => 'weibo'];

    /**
     * v10 `upload.api.<驱动>.<字段>` → v11 `upload` scope 键（字段取自 v10 `admin/view_new/system/configupload.html`；alibaba 没有字段）。
     *
     * @var array<string, array<string, string>>
     */
    public const API_FIELDS = [
        'ftp'     => ['host' => 'api_ftp_host', 'port' => 'api_ftp_port', 'user' => 'api_ftp_user', 'pwd' => 'api_ftp_pwd', 'path' => 'api_ftp_path', 'url' => 'api_ftp_url'],
        'qiniu'   => ['bucket' => 'api_qiniu_bucket', 'accesskey' => 'api_qiniu_accesskey', 'secretkey' => 'api_qiniu_secretkey', 'url' => 'api_qiniu_url'],
        'upyun'   => ['bucket' => 'api_upyun_bucket', 'username' => 'api_upyun_username', 'pwd' => 'api_upyun_pwd', 'url' => 'api_upyun_url'],
        's3'      => ['bucket' => 'api_s3_bucket', 'accesskey' => 'api_s3_accesskey', 'secretkey' => 'api_s3_secretkey', 'region' => 'api_s3_region', 'endpoint' => 'api_s3_endpoint', 'basepath' => 'api_s3_basepath', 'domain' => 'api_s3_domain'],
        'weibo'   => ['user' => 'api_weibo_user', 'pwd' => 'api_weibo_pwd', 'size' => 'api_weibo_size', 'cookie' => 'api_weibo_cookie', 'time' => 'api_weibo_time'],
        'uomg'    => ['openid' => 'api_uomg_openid', 'key' => 'api_uomg_key', 'type' => 'api_uomg_type'],
        'alibaba' => [],
    ];

    /**
     * 本步骤读取并写入 v11 的 `maccms.php` 键。
     *
     * @return list<string>
     */
    public static function maccmsKeys(): array
    {
        $keys = ['upload.mode', 'upload.remoteurl', 'upload.img_key', 'upload.img_api', 'upload.keep_local'];
        foreach (self::API_FIELDS as $driver => $fields) {
            foreach (array_keys($fields) as $field) {
                $keys[] = "upload.api.{$driver}.{$field}";
            }
        }

        return $keys;
    }

    public function __construct(
        private readonly string $v10Root,
        private readonly ConfigService $configService,
        private readonly UploadDriverRegistry $driverRegistry,
    ) {
    }

    public function name(): string
    {
        return 'upload_config';
    }

    public function precheck(Report $report): void
    {
        $values = $this->plan($report);
        if ($values !== null) {
            $report->info($this->name(), ReportCode::UPLOAD_CONFIG_MIGRATED, self::CONFIG_FILE, 0, '预检：将写入 upload scope 的 mode/remoteurl/img_key/img_api（precheck 不写库）');
        }
    }

    public function run(Report $report): void
    {
        $values = $this->plan($report);
        if ($values === null) {
            return;
        }

        $this->configService->update('upload', $values);
        $extra = count($values) - 4;
        $report->info($this->name(), ReportCode::UPLOAD_CONFIG_MIGRATED, self::CONFIG_FILE, 0, '已写入 upload scope 的 mode=' . $values['mode'] . '、remoteurl、img_key、img_api' . ($extra > 0 ? "，另迁驱动配置 {$extra} 项" : ''));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function plan(Report $report): ?array
    {
        $root = V10SiteRoot::resolve($this->v10Root, $this->name(), $report);
        if ($root === null) {
            return null;
        }

        $path = $root . '/' . self::CONFIG_FILE;
        if (!is_file($path)) {
            $report->info($this->name(), ReportCode::UPLOAD_CONFIG_MIGRATED, self::CONFIG_FILE, 0, 'v10 站点没有 maccms.php，无上传配置可迁');

            return null;
        }

        try {
            $raw = PhpArrayFileReader::read($path);
        } catch (UnsafePhpArrayFileException $e) {
            $report->error($this->name(), ReportCode::V10_CONFIG_FILE_UNSAFE, self::CONFIG_FILE, 0, $e->getMessage());

            return null;
        }

        $src = $raw['upload'] ?? null;
        if (!is_array($src)) {
            $report->info($this->name(), ReportCode::UPLOAD_CONFIG_MIGRATED, self::CONFIG_FILE, 0, 'maccms.php 没有 upload 段，保持出厂值');

            return null;
        }

        $mode   = strtolower(trim((string) ($src['mode'] ?? 'local')));
        $mode   = self::LEGACY_NUMERIC[$mode] ?? $mode;
        $driver = null;
        if (array_key_exists($mode, self::API_FIELDS)) {
            $driver = $mode;
            if (!$this->driverRegistry->has($mode)) {
                $report->warn($this->name(), ReportCode::UPLOAD_DRIVER_PENDING, self::CONFIG_FILE, 'mode', "v10 上传驱动 {$mode} 在 v11 尚未实现：暂按 local 写入 mode（新上传走对象存储），驱动配置已照样迁入，驱动合入后把 mode 改回 {$mode} 即可，无需重配；已有图片地址（完整 URL）继续有效");
                $mode = 'local';
            }
        } elseif ($mode !== 'local' && $mode !== 'remote') {
            $report->warn($this->name(), ReportCode::UPLOAD_CONFIG_ADJUSTED, self::CONFIG_FILE, 'mode', 'v10 值不是已知驱动名，已回落为 local');
            $mode = 'local';
        }

        $values = [
            'mode'      => $mode,
            'remoteurl' => $this->clean($report, 'remoteurl', $src['remoteurl'] ?? null, 'http://img.test.com/', false),
            'img_key'   => $this->clean($report, 'img_key', $src['img_key'] ?? null, 'baidu|douban|tvmao', true),
            'img_api'   => $this->clean($report, 'img_api', $src['img_api'] ?? null, '/img.php?url=', false),
        ];
        if ($driver !== null) {
            $values += $this->driverValues($report, $driver, $src);
        }

        return $values;
    }

    /**
     * `keep_local` 与 `upload.api.<驱动>.*`。值不合法（超长、端口越界、非标量）的那一项保持出厂值并写警告；报告只写键名，不写值。
     *
     * @param array<mixed> $src
     *
     * @return array<string, mixed>
     */
    private function driverValues(Report $report, string $driver, array $src): array
    {
        $values = [];
        if (array_key_exists('keep_local', $src) && is_scalar($src['keep_local'])) {
            $values['keep_local'] = (bool) (int) $src['keep_local'];
        }

        $api = is_array($src['api'] ?? null) && is_array($src['api'][$driver] ?? null) ? $src['api'][$driver] : [];
        foreach (self::API_FIELDS[$driver] as $field => $key) {
            if (!array_key_exists($field, $api)) {
                continue;
            }
            $value = $api[$field];
            if ($key === 'api_ftp_port') {
                $port = is_scalar($value) ? (int) $value : 0;
                if ($port < 1 || $port > 65535) {
                    $report->warn($this->name(), ReportCode::UPLOAD_CONFIG_ADJUSTED, self::CONFIG_FILE, "api.{$driver}.{$field}", 'v10 值不合法，保持出厂值');
                    continue;
                }
                $values[$key] = $port;
                continue;
            }
            $max = $key === 'api_weibo_cookie' ? 4096 : 255;
            if (!is_scalar($value) || mb_strlen((string) $value) > $max) {
                $report->warn($this->name(), ReportCode::UPLOAD_CONFIG_ADJUSTED, self::CONFIG_FILE, "api.{$driver}.{$field}", 'v10 值不合法，保持出厂值');
                continue;
            }
            $values[$key] = (string) $value;
        }

        return $values;
    }

    private function clean(Report $report, string $key, mixed $found, string $default, bool $isKey): string
    {
        if ($found === null || !is_scalar($found)) {
            return $default;
        }

        $value = trim(strip_tags((string) $found));
        $ok    = $isKey ? ExternalImageProxy::isValidKey($value) : ExternalImageProxy::isValidApi($value);
        if (!$ok) {
            $report->warn($this->name(), ReportCode::UPLOAD_CONFIG_ADJUSTED, self::CONFIG_FILE, $key, 'v10 值不合法（格式/长度/协议），已回落为出厂值');

            return $default;
        }

        return $value;
    }
}
