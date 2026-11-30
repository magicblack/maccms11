<?php

declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User as UserModel;
use app\common\service\UserPortraitService;
use app\common\service\UserProfileService;
use app\common\util\ApiResponse;
use think\App;
use think\file\UploadedFile;
use think\Response;

/**
 * 会员中心：资料修改 / 改密码 / 头像上传（阶段 7「用户与账号」计划任务包
 * 7B + 阶段 19「运维支撑与合规收尾」计划任务包 19M，docs/contracts/
 * openapi.yaml 的 api-user 标签）。业务规则全部在 `UserProfileService`/
 * `UserPortraitService`，本类只做入参取值 → 调用 → 出参。
 */
final class User extends BaseController
{
    public function __construct(
        App $app,
        private readonly UserProfileService $profileService,
        private readonly UserPortraitService $portraitService,
    ) {
        parent::__construct($app);
    }

    public function updateProfile(): Response
    {
        /** @var UserModel $user */
        $user = $this->request->authUser;
        $data = (array) $this->request->put();

        $this->profileService->updateProfile($user, $data);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }

    public function changePassword(): Response
    {
        /** @var UserModel $user */
        $user = $this->request->authUser;
        $data = (array) $this->request->put();

        $this->validate($data, [
            'old_password' => 'require|string',
            'new_password' => 'require|string',
        ]);

        $this->profileService->changePassword($user, (string) $data['old_password'], (string) $data['new_password']);

        return ApiResponse::ok((object) [], (string) $this->request->traceId);
    }

    /**
     * `POST /api/user/portrait`（阶段 19「运维支撑与合规收尾」计划任务包
     * 19M）：`multipart/form-data`，`file` 字段。
     */
    public function uploadPortrait(): Response
    {
        /** @var UserModel $user */
        $user = $this->request->authUser;

        $file = $this->request->file('file');
        if (!$file instanceof UploadedFile) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $result = $this->portraitService->upload($user, $file);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }

    /**
     * `DELETE /api/user/portrait`（阶段 19「运维支撑与合规收尾」计划任务包
     * 19M）：清空当前头像，恢复未设置状态。
     */
    public function removePortrait(): Response
    {
        /** @var UserModel $user */
        $user = $this->request->authUser;

        $result = $this->portraitService->remove($user);

        return ApiResponse::ok($result, (string) $this->request->traceId);
    }
}
