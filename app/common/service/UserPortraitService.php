<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\AnnexMid;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\model\User;
use app\common\service\upload\AnnexService;
use app\common\service\upload\ImageRecoder;
use think\facade\Db;
use think\facade\Filesystem;
use think\file\UploadedFile;

/**
 * 会员头像上传（阶段 19「运维支撑与合规收尾」计划任务包 19M，v10 参照
 * `application/index/controller/User.php::portrait()` + `model('Upload')
 * ->upload()` 的 `flag=user` 分支）。
 *
 * **与 v10 的对应关系**：
 * - `config.user.portrait_status`：开关照抄（`0` 时拒绝上传，422→改用
 *   403 `portrait_disabled`，同 `SearchDisabled` 等既有"功能开关"错误码
 *   口径，而不是照搬 v10 `code=0` 的普通业务失败信封）。
 * - `config.user.portrait_size`：尺寸处理照抄 v10 `\think\Image::
 *   thumb($w, $h, THUMB_FIXED)`——整图拉伸（不裁剪、不保持宽高比）到
 *   `宽x高`，落地在 `ImageRecoder::recodeToSize()`（见该方法文档），
 *   `parsePortraitSize()` 复刻 v10 `explode('x', ...)` 的解析口径（缺
 *   `x` 时宽高相同）。
 * - 校验三件套（扩展名白名单 + `finfo` 真实 MIME 嗅探 + 解码失败拒绝）
 *   复用阶段 13A 既定链路的同一套配置键（`config.upload.image_exts`/
 *   `image_max_size`/`image_quality`），与 `UploadService::store()`
 *   `type=image` 分支等价，只是多了一步强制拉伸——同一份安全护栏，不
 *   另起一套宽松的规则。
 * - **无状态铁律**：v10 写本地文件 `upload/user/{uid%10}/{uid}.jpg`，
 *   v11 改走 `AnnexService::storeOrReuse()` 落对象存储（`disk=s3`），
 *   `user.portrait`/`portrait_thumb` 两列存的是可直接使用的绝对 URL
 *   （`Filesystem::disk('s3')->url()`），不是相对路径——这是这两列在
 *   迁移 `20260910000008_create_user_tables.php` 里的列注释「头像 URL」
 *   本来的语义。v11 表结构预留了 `portrait_thumb` 双尺寸位，但 v10 头像
 *   上传只产出一种尺寸，本类让两列写同一个 URL，不臆造 v10 没有的第二种
 *   尺寸规格；将来若产品需要独立缩略图规格，只需改本类的写入值，不涉及
 *   迁移变更。
 * - **旧头像的处置**：v10 用确定性文件名（`{uid}.jpg`）原地覆盖，效果
 *   是"旧文件自然消失，全站只剩一份"。v11 的对象存储走内容寻址
 *   （`AnnexService::storeOrReuse()` 按 sha256 hash 生成 key），同一个
 *   用户两次上传不同字节的头像会产生两个不同的对象，不会像 v10 那样自动
 *   覆盖，因此本类显式做"旧头像解除引用"：按 `(mid=UserPortrait,
 *   rid=user.id)` 查找当前头像的 annex 行，上传新头像成功后调用
 *   `AnnexService::releaseReference()` 解除旧行的引用（不立即删除对象
 *   存储里的字节）——解除引用后旧行的 `mid`/`rid` 变回 `NULL`，成为
 *   `annex:prune` 命令下一次运行时会清理的孤儿，这是仓库既有的"取舍 5：
 *   孤儿清理只在命令里做，不在请求内删"架构（见 `AnnexService` 类文档），
 *   本类不为头像单开一条立即删除的例外路径，避免同一套对象存储上出现
 *   两种不一致的清理时机。
 * - **删除头像**（`remove()`，对应 v10 `op=remove` 分支）：同样只解除
 *   引用、清空 `user.portrait`/`portrait_thumb`，不立即删对象。v10 会
 *   返回一个"默认头像"静态资源路径（`mac_get_user_portrait()`）；v11 不
 *   在后端硬编码任何主题静态资源路径（`theme/` 由前端负责，本包不碰），
 *   清空后返回空字符串，由前端展示自己的默认头像图——这是与 v10 的一处
 *   刻意差异，写进计划文档「偏离」小节。
 */
final class UserPortraitService
{
    /** v10 `explode('x', ...)` 解析失败/越界时的兜底默认值（v10 原始配置默认值）。 */
    private const FALLBACK_DIMENSION = 100;

    /** v10 没有这道钳制（纯 GD 层防炸：0/负数会话炸 `imagecreatetruecolor()`，过大的值会把内存吃穿）。 */
    private const MIN_DIMENSION = 1;

    private const MAX_DIMENSION = 2000;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly AnnexService $annexService,
        private readonly ImageRecoder $imageRecoder,
    ) {
    }

    /**
     * @return array{portrait: string, portrait_thumb: string}
     *
     * @throws ApiException portrait_disabled / upload_ext_forbidden / upload_too_large / upload_mime_mismatch
     */
    public function upload(User $user, UploadedFile $file): array
    {
        $userConfig = $this->configService->get('user');
        if ($userConfig['portrait_status'] !== true) {
            throw new ApiException(ErrorCode::PortraitDisabled);
        }

        $uploadConfig = $this->configService->get('upload');
        /** @var array<int, string> $allowedExts */
        $allowedExts = (array) $uploadConfig['image_exts'];
        $maxSize     = (int) $uploadConfig['image_max_size'];

        $claimedExt = strtolower($file->getOriginalExtension());
        if ($claimedExt === '' || !in_array($claimedExt, $allowedExts, true)) {
            throw new ApiException(ErrorCode::UploadExtForbidden);
        }

        $size = $file->getSize();
        if ($size <= 0 || $size > $maxSize) {
            throw new ApiException(ErrorCode::UploadTooLarge);
        }

        // 只读一次：PHP SAPI 自己管理的上传缓冲文件，同
        // `UploadService::store()` 类文档「无状态铁律落点」。
        $bytes = file_get_contents($file->getPathname());
        if ($bytes === false) {
            throw new ApiException(ErrorCode::UploadMimeMismatch);
        }

        $realMime = $this->detectMime($bytes);
        if (!ImageRecoder::supportsMime($realMime)) {
            throw new ApiException(ErrorCode::UploadMimeMismatch);
        }

        $targetExt = ImageRecoder::MIME_TO_EXT[$realMime];
        if (!in_array($targetExt, $allowedExts, true)) {
            throw new ApiException(ErrorCode::UploadMimeMismatch);
        }

        [$width, $height] = self::parsePortraitSize((string) $userConfig['portrait_size']);

        $recoded = $this->imageRecoder->recodeToSize($bytes, $realMime, (int) $uploadConfig['image_quality'], $width, $height);
        if ($recoded === null) {
            throw new ApiException(ErrorCode::UploadMimeMismatch);
        }

        $oldAnnex = $this->currentAnnex($user->id);

        $hash = hash('sha256', $recoded['bytes']);
        $path = sprintf('uploads/portrait/%s/%s.%s', date('Ymd'), $hash, $recoded['ext']);

        $annex = $this->annexService->storeOrReuse([
            'disk'          => 's3',
            'path'          => $path,
            'hash'          => $hash,
            'size'          => strlen($recoded['bytes']),
            'mime'          => $recoded['mime'],
            'ext'           => $recoded['ext'],
            'original_name' => 'portrait.' . $recoded['ext'],
            'mid'           => AnnexMid::UserPortrait->value,
            'rid'           => $user->id,
        ], $recoded['bytes']);

        if ($oldAnnex !== null && (int) $oldAnnex['id'] !== (int) $annex['id']) {
            $this->annexService->releaseReference((int) $oldAnnex['id'], AnnexMid::UserPortrait, $user->id);
        }

        $url = Filesystem::disk((string) $annex['disk'])->url((string) $annex['path']);

        Db::name('user')->where('id', $user->id)->update([
            'portrait'       => $url,
            'portrait_thumb' => $url,
            'updated_at'     => date('Y-m-d H:i:s'),
        ]);

        return ['portrait' => $url, 'portrait_thumb' => $url];
    }

    /**
     * `DELETE /api/user/portrait`：对应 v10 `portrait()` 的 `op=remove`
     * 分支——解除当前头像的 annex 引用（不立即删对象，见类文档）、清空
     * `user.portrait`/`portrait_thumb`。没有头像可删时同样返回成功（幂等，
     * v10 原实现对"本来就没有头像"同样直接执行删除动作、不做存在性判断，
     * 效果等价）。
     *
     * @return array{portrait: string, portrait_thumb: string}
     */
    public function remove(User $user): array
    {
        $oldAnnex = $this->currentAnnex($user->id);
        if ($oldAnnex !== null) {
            $this->annexService->releaseReference((int) $oldAnnex['id'], AnnexMid::UserPortrait, $user->id);
        }

        Db::name('user')->where('id', $user->id)->update([
            'portrait'       => '',
            'portrait_thumb' => '',
            'updated_at'     => date('Y-m-d H:i:s'),
        ]);

        return ['portrait' => '', 'portrait_thumb' => ''];
    }

    /**
     * 当前生效头像对应的 annex 行（`mid=UserPortrait, rid=user.id`）。
     * 若两个不同用户碰巧上传了字节完全相同的图片，`annex.hash` 唯一索引
     * 下这张图片只会有一行、引用归先到者——本方法按 `(mid, rid)` 查询，
     * 后到者查不到"属于自己的"那一行（`AnnexService` 既有限制「一个内容
     * 当前只记一处引用来源」），因此后到者的 `currentAnnex()` 恒为
     * `null`，不会误把别人的引用当成自己的去解除——`releaseReference()`
     * 内部还有一层 `(mid, rid)` 精确匹配兜底，双重保险。
     *
     * @return array<string, mixed>|null
     */
    private function currentAnnex(int $userId): ?array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('annex')
            ->where('mid', AnnexMid::UserPortrait->value)
            ->where('rid', $userId)
            ->find();

        return $row;
    }

    private function detectMime(string $bytes): string
    {
        $info = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $info->buffer($bytes);

        return $mime === false ? 'application/octet-stream' : $mime;
    }

    /**
     * v10 `explode('x', strtolower($config['portrait_size']))` 的口径：
     * 缺 `x` 时宽高相同（v10 `if (!isset($t_size[1])) { $t_size[1] =
     * $t_size[0]; }`）。追加 v10 没有的越界钳制（{@see self::MIN_DIMENSION}/
     * {@see self::MAX_DIMENSION}）：站长在后台把 `portrait_size` 填成空
     * 串/非法格式/`0x0`/天文数字时，不让 GD 在 `imagecreatetruecolor()`
     * 这一步直接炸掉或吃穿内存，退回安全默认值/夹紧到上限，而不是让整个
     * 上传请求 500。
     *
     * @return array{0: int, 1: int}
     */
    public static function parsePortraitSize(string $raw): array
    {
        $raw = strtolower(trim($raw));

        if (preg_match('/^(\d{1,5})x(\d{1,5})$/', $raw, $m) === 1) {
            $width  = (int) $m[1];
            $height = (int) $m[2];
        } elseif (preg_match('/^(\d{1,5})$/', $raw, $m) === 1) {
            $width  = (int) $m[1];
            $height = $width;
        } else {
            $width  = self::FALLBACK_DIMENSION;
            $height = self::FALLBACK_DIMENSION;
        }

        $width  = max(self::MIN_DIMENSION, min(self::MAX_DIMENSION, $width === 0 ? self::FALLBACK_DIMENSION : $width));
        $height = max(self::MIN_DIMENSION, min(self::MAX_DIMENSION, $height === 0 ? self::FALLBACK_DIMENSION : $height));

        return [$width, $height];
    }
}
