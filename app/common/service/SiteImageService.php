<?php

declare(strict_types=1);

namespace app\common\service;

use app\common\enum\AnnexMid;
use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\upload\AnnexService;
use app\common\service\upload\ImageRecoder;
use app\common\validate\ConcernsStrictIntegers;
use think\facade\Db;
use think\facade\Filesystem;

/**
 * 站点图片资产（logo/waplogo/banner/App 启动图）接入 13A `annex` 附件台账
 * （阶段 19「运维支撑与合规收尾」计划任务包 19Q，v10 功能对齐总表 P1-7，
 * v10 参照 `application/admin/controller/System.php::config()` 里
 * `site_logo`/`site_waplogo`/`site_banner`/`site_app_launch_image` 四个
 * 字段的上传表单 + `application/api/controller/Config.php::get_config()`
 * 的公开下发）。
 *
 * **不重新实现文件校验**：图片必须先经既有 `POST /admin/uploads`
 * （`type=image`）落对象存储、拿到未被任何域引用的 `annex.id`，本类只做
 * 「校验该 annex 确实是图片格式 → 登记/解除引用 → 把完整 URL 写进
 * `ConfigService` 的 `site` scope」，与 `AdminLoginBgImageService`
 * （阶段 18B）同一模式——不是 19M `UserPortraitService` 那种直接接收
 * `multipart/form-data` 的写法。**取舍理由**：v10 对这几个字段没有强制
 * 尺寸/比例要求（无 `site_logo_size` 一类配置键，已读源码核实），不需要
 * 像头像那样强制拉伸到固定尺寸，复用通用上传端点已经做过的三件套校验
 * （扩展名白名单 + `finfo` 真实 MIME 嗅探 + `ImageRecoder` 重编码）即可，
 * 没有理由再重复一遍。
 *
 * **单值字段（logo/waplogo/app_launch_image）与列表字段（banner）用不同
 * 的 `annex.rid` 约定**（`AnnexMid` 类文档已提前说明）：
 * - 三个单值字段各自占用一个专属 `AnnexMid`，`rid` 统一用 `0` 占位——
 *   `site` scope 是全局单例配置，没有像 `user.id` 那样天然的记录 id
 *   可用（19M 头像用 `rid=user.id`），`0` 只是"这是一个不需要按记录区分
 *   引用来源的单例槽位"的占位符，不代表真实存在 id=0 的某条记录。
 * - `site_banner` 是一个列表，同一个 `mid` 下可以同时有多张图，因此改用
 *   `rid=annex.id` 本身——每张图的 annex id 天然唯一，不需要另外维护一套
 *   序号。
 *
 * **已知限制（继承自 `AnnexService` 既有设计，非本包引入）**：同一张图片
 * 被两个不同字段同时引用时（如 `site_logo`/`site_waplogo` 使用同一个
 * `annex_id`，v10 默认值本身就是这么设的），`AnnexService::
 * claimReference()`"一个内容当前只记一处引用来源"的既有限制下，只有
 * 先注册的那个字段真正持有这个 annex 的引用；另一个字段的配置值仍然是
 * 合法可用的 URL，但清理时机（何时被 `annex:prune` 回收）以持有引用的
 * 那个字段何时释放为准。这是 `AnnexService` 类文档已经写明的既有取舍，
 * 本类不为共享图片场景单开一套多引用计数机制。
 *
 * **回收路径**：解除引用后旧行的 `mid`/`rid` 变回 `NULL`，只是成为
 * `annex:prune` 命令下一次运行时会清理的孤儿，不在请求内同步删对象
 * （同 `UserPortraitService`/`AdminLoginBgImageService` 既定架构）。
 */
final class SiteImageService
{
    use ConcernsStrictIntegers;

    /** `site` scope 里三个"单值"图片字段 → 各自专属的 `AnnexMid`。 */
    private const SINGLE_FIELDS = [
        'site_logo'             => AnnexMid::SiteLogo,
        'site_waplogo'          => AnnexMid::SiteWapLogo,
        'site_app_launch_image' => AnnexMid::SiteAppLaunchImage,
    ];

    /** 单值字段统一使用的占位 `rid`（见类文档）。 */
    private const SINGLE_RID = 0;

    /**
     * `site_banner` 数组长度上限，必须与 `ConfigService::SCOPES['site']
     * ['site_banner']['max_items']` 保持一致——两处各自独立声明，任一处
     * 改动都要同步另一处（同类内 `URL_OR_EMPTY` 正则两处重复声明的既有
     * 处理口径）。这里提前拦截，避免"先 claim 引用、再被 `ConfigService::
     * update()` 的校验打回"这种需要回滚已登记引用的麻烦。
     */
    private const BANNER_MAX_ITEMS = 20;

    public function __construct(
        private readonly ConfigService $configService,
        private readonly AnnexService $annexService,
    ) {
    }

    /**
     * `PUT /admin/config/site/images/{field}`：把 `annex_id` 指向的图片
     * 设为该字段当前值，登记新引用、解除旧引用（若存在且不是同一行）。
     * 请求体形状校验（只允许 `annex_id` 一个键、必须是严格正整数）在本类
     * 完成，控制器只做「取参 → 调用 → 出参」（同 `AdminLoginBgImageService`
     * 既定分工）。
     *
     * @param array<int|string, mixed> $data 请求体，只允许 `{"annex_id": <正整数>}`
     *
     * @return string 写入 `ConfigService` 的完整 URL
     *
     * @throws ApiException validation_failed（`field` 不是受支持的单值字段，
     *                        或请求体形状不合法） / annex_not_found /
     *                        upload_mime_mismatch
     */
    public function setImage(string $field, array $data): string
    {
        $mid = self::SINGLE_FIELDS[$field] ?? null;
        if ($mid === null) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $annexId = $this->extractAnnexId($data);
        $annex   = $this->resolveImageAnnex($annexId);
        $old     = $this->currentAnnex($mid, self::SINGLE_RID);

        $this->annexService->claimReference($annexId, $mid, self::SINGLE_RID);
        if ($old !== null && (int) $old['id'] !== $annexId) {
            $this->annexService->releaseReference((int) $old['id'], $mid, self::SINGLE_RID);
        }

        $url = Filesystem::disk((string) $annex['disk'])->url((string) $annex['path']);

        $this->configService->update('site', [$field => $url]);

        return $url;
    }

    /**
     * `DELETE /admin/config/site/images/{field}`：解除当前引用（若存在）、
     * 清空该字段。没有引用可解除时同样返回成功（幂等，同
     * `UserPortraitService::remove()` 既定口径）。
     *
     * @throws ApiException validation_failed（`field` 不是受支持的单值字段）
     */
    public function clearImage(string $field): void
    {
        $mid = self::SINGLE_FIELDS[$field] ?? null;
        if ($mid === null) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $old = $this->currentAnnex($mid, self::SINGLE_RID);
        if ($old !== null) {
            $this->annexService->releaseReference((int) $old['id'], $mid, self::SINGLE_RID);
        }

        $this->configService->update('site', [$field => '']);
    }

    /**
     * `POST /admin/config/site/banner`：把 `annex_id` 指向的图片追加到
     * `site.site_banner` 数组末尾，登记引用（`rid=annex.id`，见类文档）。
     *
     * @param array<int|string, mixed> $data 请求体，只允许 `{"annex_id": <正整数>}`
     *
     * @return array<int, string> 追加后的完整 `site_banner` 数组
     *
     * @throws ApiException validation_failed（请求体形状不合法，或超过数组
     *                        长度上限） / annex_not_found / upload_mime_mismatch
     */
    public function addBanner(array $data): array
    {
        $annexId = $this->extractAnnexId($data);
        $annex   = $this->resolveImageAnnex($annexId);

        /** @var array<int, string> $current */
        $current = (array) $this->configService->get('site')['site_banner'];
        if (count($current) >= self::BANNER_MAX_ITEMS) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        $this->annexService->claimReference($annexId, AnnexMid::SiteBanner, $annexId);

        $url       = Filesystem::disk((string) $annex['disk'])->url((string) $annex['path']);
        $current[] = $url;

        $this->configService->update('site', ['site_banner' => $current]);

        return $current;
    }

    /**
     * `DELETE /admin/config/site/banner`：按完整 URL 从 `site.site_banner`
     * 数组中移除一项，并解除对应 annex 的引用。数组里没有这个 URL 时
     * 原样返回当前数组，不报错（幂等，同 `UserPortraitService::remove()`
     * 既定口径）——按 URL 而不是 `annex_id` 识别，因为 `GET /admin/
     * config/site` 只回显 URL，不回显 annex id（`site_banner` 的值本身
     * 就是 URL 数组，见类文档）。
     *
     * @param array<int|string, mixed> $data 请求体，只允许 `{"url": <非空字符串>}`
     *
     * @return array<int, string> 移除后的完整 `site_banner` 数组
     *
     * @throws ApiException validation_failed（请求体形状不合法）
     */
    public function removeBanner(array $data): array
    {
        $url = $this->extractUrl($data);

        /** @var array<int, string> $current */
        $current = (array) $this->configService->get('site')['site_banner'];

        $index = array_search($url, $current, true);
        if ($index === false) {
            return $current;
        }

        unset($current[$index]);
        $current = array_values($current);

        $this->configService->update('site', ['site_banner' => $current]);

        $annexId = $this->resolveBannerAnnexId($url);
        if ($annexId !== null) {
            $this->annexService->releaseReference($annexId, AnnexMid::SiteBanner, $annexId);
        }

        return $current;
    }

    /**
     * `site_banner` 只存 URL，删除时需要反查是哪一个 `annex.id` 产出了
     * 这个 URL 才能解除引用。当前挂在 `AnnexMid::SiteBanner` 下的行数
     * 受 {@see self::BANNER_MAX_ITEMS} 钳制（≤20），这里按需现算每行的
     * URL 逐个比对，不需要额外的反向索引表。
     */
    private function resolveBannerAnnexId(string $url): ?int
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = Db::name('annex')->where('mid', AnnexMid::SiteBanner->value)->select()->toArray();

        foreach ($rows as $row) {
            if (Filesystem::disk((string) $row['disk'])->url((string) $row['path']) === $url) {
                return (int) $row['id'];
            }
        }

        return null;
    }

    /**
     * @param array<int|string, mixed> $data
     */
    private function extractAnnexId(array $data): int
    {
        if (array_diff_key($data, ['annex_id' => true]) !== []
            || !array_key_exists('annex_id', $data)
            || !$this->strictPosInt($data['annex_id'])
        ) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return (int) $data['annex_id'];
    }

    /**
     * @param array<int|string, mixed> $data
     */
    private function extractUrl(array $data): string
    {
        if (array_diff_key($data, ['url' => true]) !== []
            || !array_key_exists('url', $data)
            || !is_string($data['url'])
            || $data['url'] === ''
        ) {
            throw new ApiException(ErrorCode::ValidationFailed);
        }

        return $data['url'];
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveImageAnnex(int $annexId): array
    {
        $annex = $this->annexService->findOrFail($annexId);

        if (!ImageRecoder::supportsMime((string) $annex['mime'])) {
            throw new ApiException(ErrorCode::UploadMimeMismatch);
        }

        return $annex;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function currentAnnex(AnnexMid $mid, int $rid): ?array
    {
        /** @var array<string, mixed>|null $row */
        $row = Db::name('annex')
            ->where('mid', $mid->value)
            ->where('rid', $rid)
            ->find();

        return $row;
    }
}
