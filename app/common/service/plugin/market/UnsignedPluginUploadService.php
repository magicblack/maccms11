<?php

declare(strict_types=1);

namespace app\common\service\plugin\market;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\Admin;
use app\common\plugin\PluginRegistry;
use app\common\service\ConfigService;
use app\common\service\util\SafeZipExtractor;
use app\common\util\Clock;
use RuntimeException;
use think\App;
use think\facade\Db;
use think\facade\Filesystem;
use think\facade\Log;
use think\file\UploadedFile;
use Throwable;

final class UnsignedPluginUploadService
{
    /** v10 包签名文件名（`AddonSecureInstaller.php:319`），放包根，不进 manifest 的 files 清单。 */
    private const SIGNATURE_FILE = 'package.sig';

    /** `upload_require_confirm` 打开时 `confirm_unsigned` 必须等于的字面量。 */
    public const CONFIRMATION = 'I_UNDERSTAND_UNSIGNED_CODE_RUNS_ON_ALL_NODES';

    public function __construct(
        private readonly SafeZipExtractor $extractor,
        private readonly PluginCodeScanner $scanner,
        private readonly App $app,
        private readonly PluginLifecycleLock $lock,
        private readonly Clock $clock,
        private readonly LocalPackageSignatureVerifier $signatureVerifier,
        private readonly ConfigService $configService,
    ) {
    }

    /**
     * 上传前置门槛。v10 `Addon::local()` 只要 `addon/local` 权限（路由上的 `plugin_market.install_unsigned`），
     * 没有确认短语、不要求超级管理员；v11 原有的两道收紧由 `plugin_market.upload_require_confirm`、
     * `upload_require_super_admin` 控制，出厂关闭。确认先于身份判断，两者都在读取包内容之前。
     *
     * @throws ApiException plugin_upload_confirmation_required / plugin_upload_forbidden
     */
    public function assertMayUpload(mixed $admin, mixed $confirmation): Admin
    {
        $config = $this->configService->get('plugin_market');
        if (($config['upload_require_confirm'] ?? false) === true && $confirmation !== self::CONFIRMATION) {
            throw new ApiException(ErrorCode::PluginUploadConfirmationRequired);
        }
        if (!$admin instanceof Admin || (($config['upload_require_super_admin'] ?? false) === true && !$admin->hasPermission('*'))) {
            throw new ApiException(ErrorCode::PluginUploadForbidden);
        }

        return $admin;
    }

    /**
     * 安装/回滚到未签名版本所需的身份（`MarketPluginVersionService::assertMayActivate()` 共用，与上传同一口径）。
     */
    public function mayActivateUnsigned(?Admin $admin): bool
    {
        if (!$admin instanceof Admin) {
            return false;
        }
        if (($this->configService->get('plugin_market')['upload_require_super_admin'] ?? false) === true) {
            return $admin->hasPermission('*');
        }

        return $admin->hasPermission('plugin_market.install_unsigned');
    }

    /** @param array{slug: string, version: string, package_hash: string, source: string, signature_verified: bool} $audit
     * @return array<string, mixed>
     */
    public function upload(UploadedFile $file, int $adminId, array &$audit = ['slug' => '', 'version' => '', 'package_hash' => '', 'source' => 'upload', 'signature_verified' => false]): array
    {
        // ：扫描与签名要求出厂关闭、公钥出厂空（= v10）。
        $config  = $this->configService->get('plugin_market');
        $options = [
            'code_scan'         => ($config['upload_code_scan'] ?? false)        === true,
            'require_signature' => ($config['require_local_signature'] ?? false) === true,
            'public_key'        => (string) ($config['local_public_key'] ?? ''),
        ];
        if (strtolower((string) $file->getOriginalExtension()) !== 'zip' || (int) $file->getSize() > 10485760) {
            throw new ApiException(ErrorCode::PluginUploadInvalidPackage);
        }
        $archive = $file->getRealPath();
        if (!is_string($archive) || !is_file($archive)) {
            throw new ApiException(ErrorCode::PluginUploadInvalidPackage);
        }
        $temporary = $this->app->getRuntimePath() . 'plugin_upload_tmp';
        try {
            $extracted = $this->extractor->extract($archive, $temporary);
        } catch (Throwable $exception) {
            Log::warning('插件上传解压拒绝：' . $exception::class . ' ' . $exception->getMessage());
            throw new ApiException(ErrorCode::PluginUploadInvalidPackage);
        }
        $root    = $extracted['root'];
        $cleanup = $extracted['cleanup'];
        try {
            foreach ($extracted['files'] as $relative) {
                if (in_array(strtolower(basename($relative)), ['info.ini', 'install.sql'], true)) {
                    throw new ApiException(ErrorCode::PluginUploadInvalidPackage, lang('error.plugin_upload_invalid_package') . ' (v10: info.ini/install.sql)');
                }
            }
            $manifestPath = $root . DIRECTORY_SEPARATOR . 'manifest.json';
            if (!is_file($manifestPath)) {
                throw new RuntimeException('缺少 manifest.json');
            }
            $manifest = json_decode((string) file_get_contents($manifestPath), true);
            if (!is_array($manifest)) {
                throw new RuntimeException('manifest.json 不是合法对象');
            }
            $errors = PluginManifestValidator::validate($manifest);
            if ($errors !== []) {
                throw new RuntimeException(implode('; ', $errors));
            }
            $slug    = (string) $manifest['slug'];
            $version = date('YmdHis', (int) $this->clock->now());
            $audit   = ['slug' => $slug, 'version' => $version, 'package_hash' => substr((string) $manifest['package_hash'], 7, 12), 'source' => 'upload', 'signature_verified' => false];
            // v10：带签名就验，验不过（含没有公钥）一律拒绝；不带签名只在要求签名时拒绝。
            $signaturePath = $root . DIRECTORY_SEPARATOR . self::SIGNATURE_FILE;
            $verified      = false;
            if (is_file($signaturePath)) {
                if (!$this->signatureVerifier->verify((array) $manifest['files'], (string) file_get_contents($signaturePath), $options['public_key'])) {
                    throw new RuntimeException('package.sig 验签失败');
                }
                $verified = true;
            } elseif ($options['require_signature']) {
                throw new RuntimeException('要求签名但包里没有 package.sig');
            }
            $audit['signature_verified'] = $verified;
            if (PluginRegistry::has($slug) || Db::name('plugin')->where('slug', $slug)->where('source', 'builtin')->find() !== null) {
                throw new ApiException(ErrorCode::PluginSlugConflict);
            }
            $files = $manifest['files'];
            foreach ($files as $relative => $meta) {
                if (!is_string($relative) || !is_array($meta)) {
                    throw new RuntimeException('manifest 文件清单无效');
                }
                $path = $root . DIRECTORY_SEPARATOR . $relative;
                if (!is_file($path)) {
                    throw new RuntimeException('manifest 文件不存在：' . $relative);
                }
                $guardError = PluginPackageFileGuard::validate($relative, $path);
                if ($guardError !== null) {
                    throw new RuntimeException($guardError . '：' . $relative);
                }
                if ($options['code_scan'] && str_ends_with(strtolower($relative), '.php')) {
                    $this->scanner->scan($path, $relative);
                }
                $hash = 'sha256:' . hash_file('sha256', $path);
                if (!hash_equals((string) $meta['hash'], $hash) || (int) $meta['size'] !== (int) filesize($path)) {
                    throw new RuntimeException('文件完整性校验失败：' . $relative);
                }
            }
            $actual   = [];
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $item) {
                if (!$item->isFile()) {
                    continue;
                }
                $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($item->getPathname(), strlen($root) + 1));
                if ($relative !== 'manifest.json' && $relative !== self::SIGNATURE_FILE) {
                    $actual[$relative] = true;
                }
            }
            if (array_diff_key($actual, $files) !== [] || array_diff_key($files, $actual) !== []) {
                throw new RuntimeException('manifest 文件清单必须双向一致');
            }
            $provenance = json_encode([
                'signature_verified' => $verified,
                'source'             => 'upload',
                'catalog_item_id'    => null,
                'admin_id'           => $adminId,
                'created_at'         => date(DATE_ATOM),
            ], JSON_THROW_ON_ERROR);
            $this->lock->run($slug, function () use ($slug, $version, $files, $root, $manifest, $provenance): array {
                $disk = Filesystem::disk('s3');
                if ($disk->fileExists(PluginPackageKeys::manifestKey($slug, $version)) || $disk->fileExists(PluginPackageKeys::provenanceKey($slug, $version))) {
                    throw new PluginUploadConflictException();
                }
                $written = [];
                try {
                    foreach ($files as $relative => $_meta) {
                        $key       = PluginPackageKeys::fileKey($slug, $version, $relative);
                        $written[] = $key;
                        $disk->write($key, (string) file_get_contents($root . DIRECTORY_SEPARATOR . $relative));
                    }
                    $key       = PluginPackageKeys::provenanceKey($slug, $version);
                    $written[] = $key;
                    $disk->write($key, $provenance);
                    $key       = PluginPackageKeys::manifestKey($slug, $version);
                    $written[] = $key;
                    $disk->write($key, json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                } catch (Throwable $exception) {
                    foreach (array_reverse($written) as $key) {
                        try {
                            $disk->delete($key);
                        } catch (Throwable $cleanupException) {
                            Log::warning('插件上传对象清理失败：' . $cleanupException::class);
                        }
                    }
                    throw new ApiException(ErrorCode::PluginPackageUnavailable);
                }
                return [];
            });
            return [
                'slug'               => $slug, 'version' => $version, 'package_hash' => $manifest['package_hash'],
                'manifest'           => ['name' => $manifest['name'], 'version' => $manifest['version'], 'author' => $manifest['author'], 'entry_class' => $manifest['entry_class'], 'hooks' => $manifest['hooks'], 'migrations' => count($manifest['migrations'])],
                'signature_verified' => $verified, 'warnings' => [],
            ];
        } catch (PluginCodeRejectedException $exception) {
            throw new ApiException(ErrorCode::PluginUploadInvalidPackage, lang('error.plugin_upload_invalid_package') . ': ' . $exception->relativePath . ':' . $exception->lineNumber);
        } catch (ApiException | PluginUploadConflictException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            Log::warning('插件上传校验拒绝：' . $exception::class . ' ' . $exception->getMessage());
            throw new ApiException(ErrorCode::PluginUploadInvalidPackage);
        } finally {
            $this->extractor->remove($cleanup);
        }
    }
}
