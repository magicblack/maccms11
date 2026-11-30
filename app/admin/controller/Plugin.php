<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\plugin\PluginManager;
use app\common\service\ConfigService;
use app\common\service\plugin\market\PluginUploadConflictException;
use app\common\service\plugin\market\UnsignedPluginUploadService;
use app\common\service\plugin\PluginConfigSchemaService;
use app\common\service\plugin\PluginListService;
use app\common\util\ApiResponse;
use think\App;
use think\file\UploadedFile;
use think\Response;

/**
 * 插件生命周期管理（docs/contracts/openapi.yaml admin-plugin 标签，
 * 阶段 18「插件体系」计划任务包 18A）。只做「入参校验 → 调用
 * `PluginManager`/`ConfigService` → 出参」，状态机与安装/卸载语义全部
 * 在 `PluginManager`。权限点 `plugin.read`（`index`/`config`）、
 * `plugin.update`（`install`/`uninstall`/`enable`/`disable`/
 * `updateConfig`）。
 */
final class Plugin extends BaseController
{
    public function __construct(
        App $app,
        private readonly PluginManager $pluginManager,
        private readonly ConfigService $configService,
        private readonly UnsignedPluginUploadService $unsignedPluginUploadService,
        private readonly PluginListService $pluginListService,
        private readonly PluginConfigSchemaService $pluginConfigSchemaService,
    ) {
        parent::__construct($app);
    }

    public function uploadUnsigned(): Response
    {
        if (array_diff(array_keys((array) $this->request->post()), ['confirm_unsigned']) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $admin = $this->unsignedPluginUploadService->assertMayUpload($this->request->authUser, $this->request->post('confirm_unsigned'));
        $file  = $this->request->file('file');
        if (!$file instanceof UploadedFile) {
            throw new ApiException(ErrorCode::PluginUploadInvalidPackage);
        }
        try {
            $result = $this->unsignedPluginUploadService->upload($file, (int) $admin->id, $this->request->pluginUploadAudit);
        } catch (PluginUploadConflictException $exception) {
            throw new ApiException(ErrorCode::PluginUploadConflict);
        }
        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /** ：照 v10 `Addon::downloaded` 的 search/offset/limit，`legacy_meta=1` 时合并旧目录展示信息。 */
    public function index(): Response
    {
        $query  = (array) $this->request->get();
        $search = $query['search'] ?? '';
        if (!is_string($search) || mb_strlen($search) > 100) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $offset = self::intParam($query, 'offset', 0, 100000);
        $limit  = self::intParam($query, 'limit', 0, 100);
        $legacy = self::intParam($query, 'legacy_meta', 0, 1);

        return ApiResponse::ok($this->pluginListService->list($search, $offset, $limit, $legacy === 1), (string) $this->request->traceId);
    }

    /** @param array<string, mixed> $query */
    private static function intParam(array $query, string $name, int $min, int $max): int
    {
        $value = $query[$name] ?? '';
        if ($value === '') {
            return $min;
        }
        if (!is_string($value) || preg_match('/^\d{1,6}$/', $value) !== 1 || (int) $value < $min || (int) $value > $max) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return (int) $value;
    }

    public function install(string $slug): Response
    {
        $data    = (array) $this->request->post();
        $source  = $data['source']  ?? 'builtin';
        $version = $data['version'] ?? null;
        if (array_diff(array_keys($data), ['source', 'version']) !== []
            || !in_array($source, ['builtin', 'market'], true)
            || ($version !== null && !is_string($version))
            || ($source === 'market' && $version === null)
            || ($source === 'builtin' && array_key_exists('version', $data))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }
        $result = $this->pluginManager->install($slug, $source, $version);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * 取舍 1「卸载默认保留数据表，删数据要显式二次确认」：请求体
     * `drop_data` 必须显式传布尔 `true` 才会回滚该插件的迁移（真正删表/
     * 删数据），缺省或任何非布尔值都按 `false` 处理（未显式传递布尔真值
     * 不算"二次确认"，直接 422，不接受隐式真值如字符串 `"true"`）。
     */
    public function uninstall(string $slug): Response
    {
        $data = (array) $this->request->post();

        if (array_key_exists('drop_data', $data) && !is_bool($data['drop_data'])) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $dropData = (bool) ($data['drop_data'] ?? false);

        $result = $this->pluginManager->uninstall($slug, $dropData);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    public function enable(string $slug): Response
    {
        $result = $this->pluginManager->enable($slug);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    public function disable(string $slug): Response
    {
        $result = $this->pluginManager->disable($slug);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * 插件自己的配置读写（取舍 5：走既有 `ConfigService`，scope 名为
     * `plugin.<slug>`）。scope 是否已知（即插件是否已在
     * `PluginRegistry` 里注册）由 `ConfigService` 自己校验，未注册的
     * slug 一律 404，不在这里重复判断。
     */
    public function config(string $slug): Response
    {
        return ApiResponse::ok($this->pluginConfigSchemaService->show($slug), (string) $this->request->traceId);
    }

    public function updateConfig(string $slug): Response
    {
        $data = (array) $this->request->put();

        $updated = $this->configService->update('plugin.' . $slug, $data);

        return ApiResponse::ok($updated, (string) $this->request->traceId);
    }
}
