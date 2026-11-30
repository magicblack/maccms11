<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\upload\PresignService;
use app\common\service\upload\RemoteUploadService;
use app\common\service\upload\UploadService;
use app\common\util\ApiResponse;
use app\common\validate\AdminUploadFetchRemoteValidate;
use app\common\validate\AdminUploadPresignValidate;
use app\common\validate\AdminUploadValidate;
use think\App;
use think\file\UploadedFile;
use think\Response;

/**
 * 通用上传（阶段 13「系统设置与外部整合」计划任务包 13A，v11 取舍 1/2/3/4）。
 * 只做「校验形状 → 调用 Service → 出参」，扩展名/MIME/大小/重编码/去重
 * 全部在 `app\common\service\upload\UploadService`/`PresignService`，见
 * 两者类文档。
 */
final class Upload extends BaseController
{
    /** @var array<string, bool> */
    private const STORE_ALLOWED_KEYS = ['type' => true, 'mid' => true, 'rid' => true, 'thumb' => true, 'imgdata' => true];

    /** @var array<string, bool> */
    private const PRESIGN_ALLOWED_KEYS = ['type' => true, 'filename' => true, 'content_type' => true, 'size' => true];

    /** @var array<string, bool> */
    private const FETCH_REMOTE_ALLOWED_KEYS = ['url' => true, 'mid' => true, 'rid' => true];

    public function __construct(
        App $app,
        private readonly UploadService $uploadService,
        private readonly PresignService $presignService,
        private readonly RemoteUploadService $remoteUploadService,
        private readonly ConfigService $configService,
    ) {
        parent::__construct($app);
    }

    /** `GET /admin/uploads/limits`：上传控件用的扩展名白名单与大小上限。 */
    public function limits(): Response
    {
        return ApiResponse::ok($this->configService->uploadLimits(), (string) $this->request->traceId);
    }

    /**
     * `POST /admin/uploads`：服务端代传（首选路径，取舍 2）。文件取 `file`，或 base64 图片取 `imgdata`（，v10
     * `Upload.php:118-128`），二者恰好给一个。
     */
    public function store(): Response
    {
        $data = (array) $this->request->post();
        if (array_diff_key($data, self::STORE_ALLOWED_KEYS) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $this->validate($data, AdminUploadValidate::class);

        $file    = $this->request->file('file');
        $imgdata = $data['imgdata'] ?? null;
        if ($file instanceof UploadedFile === ($imgdata !== null) || ($imgdata !== null && !is_string($imgdata))) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $mid = array_key_exists('mid', $data) ? (int) $data['mid'] : null;
        $rid = array_key_exists('rid', $data) ? (int) $data['rid'] : null;

        // `thumb` 的宽松布尔写法按字面意思解析（字符串 'false' / '0' 是 false，不能用 (bool) 强转）。
        $thumb = array_key_exists('thumb', $data) && filter_var($data['thumb'], FILTER_VALIDATE_BOOLEAN);

        $annex = $file instanceof UploadedFile
            ? $this->uploadService->store($file, (string) $data['type'], $mid, $rid, $thumb)
            : $this->uploadService->storeBase64Image((string) $imgdata, (string) $data['type'], $mid, $rid, $thumb);

        return ApiResponse::ok($annex, (string) $this->request->traceId);
    }

    /**
     * `POST /admin/uploads/presign`：预签名直传（可选开关，默认关闭，
     * 取舍 2）。
     */
    public function presign(): Response
    {
        $data = (array) $this->request->post();
        if (array_diff_key($data, self::PRESIGN_ALLOWED_KEYS) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $this->validate($data, AdminUploadPresignValidate::class);

        $result = $this->presignService->presign(
            (string) $data['type'],
            (string) $data['filename'],
            (string) $data['content_type'],
            (int) $data['size'],
        );

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * `POST /admin/uploads/fetch-remote`：把编辑器里粘贴的远程图片抓回本站
     * （阶段 13「系统设置与外部整合」计划任务包 13B「编辑器集成」）。
     * SSRF 校验、下载、三件套落地、附件台账登记全部在
     * `RemoteUploadService`，本方法只做「校验形状 → 调用 Service → 出参」。
     */
    public function fetchRemote(): Response
    {
        $data = (array) $this->request->post();
        if (array_diff_key($data, self::FETCH_REMOTE_ALLOWED_KEYS) !== []) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $this->validate($data, AdminUploadFetchRemoteValidate::class);

        $mid = array_key_exists('mid', $data) ? (int) $data['mid'] : null;
        $rid = array_key_exists('rid', $data) ? (int) $data['rid'] : null;

        $annex = $this->remoteUploadService->fetch((string) $data['url'], $mid, $rid);

        return ApiResponse::ok($annex, (string) $this->request->traceId);
    }
}
