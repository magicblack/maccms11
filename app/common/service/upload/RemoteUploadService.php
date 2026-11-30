<?php

declare(strict_types=1);

namespace app\common\service\upload;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkException;
use app\common\service\http\ResponseTooLargeException;
use app\common\service\http\SafeHttpClient;

/**
 * 编辑器远程图片抓取落地（阶段 13「系统设置与外部整合」计划任务包 13B
 * 「编辑器集成」）：`POST /admin/uploads/fetch-remote` 把编辑器里粘贴的
 * 远程图片 URL 抓回本站。
 *
 * **组合而非重写**（见 `docs/contracts/admin-upload.md`）：
 * - SSRF 防护（协议白名单、私网/回环/链路本地/保留地址黑名单、DNS 解析、
 *   重定向逐跳复检、响应体流式截断上限）全部来自阶段 8A 的
 *   `SafeHttpClient`，本类不实现任何出站 HTTP 细节，也不直接使用 curl/
 *   `file_get_contents`/`stream_context`。
 * - 落地（扩展名白名单 + `finfo` 真实 MIME 嗅探 + GD 重编码 + 附件台账
 *   登记/秒传去重）全部来自阶段 13A 的 `UploadService::storeRemoteImage()`，
 *   与 `POST /admin/uploads` 走同一条落地路径，不第二次实现三件套。
 *
 * **为什么不复用 `app\common\service\collect\RemoteImageFetcher`**（阶段 13
 * 的计划原文本来写的是复用它，这是有意偏离，13B 独立审核已核实确认）：
 * 它只用 `getimagesizefromstring()` 探类型，**没有 `finfo` 真实 MIME 嗅探、
 * 没有 GD 重编码**（EXIF 等载荷不会被剥离），也**不经过 `AnnexService`**
 * （无哈希去重、无引用登记），存储路径方案也与 13A 不同。远程抓回来的字节
 * 比用户上传的**更**不可信，不是更可信，所以必须走三件套那条路径。
 *
 * 注意理由**不是**「`RemoteImageFetcher` 写本地磁盘」——它走的是
 * `Filesystem::disk()`，本仓库默认盘就是 `s3`，不构成无状态铁律违规。把理由
 * 说成落盘会留下一个错误先例，将来有人可能反过来用它论证「某个真的往节点
 * 本地磁盘写的场景也不算违规」。
 *
 * **无状态铁律**：`SafeHttpClient::get()` 的响应体、`UploadService` 内部
 * 全部中间处理（哈希、`finfo` 嗅探、GD 解码重编码）均只在内存字符串上
 * 进行，本类同样不调用
 * `file_put_contents`/`fopen`/`mkdir`/`touch`/`tempnam`/`sys_get_temp_dir`
 * 中的任何一个。
 */
final class RemoteUploadService
{
    public function __construct(
        private readonly SafeHttpClient $httpClient,
        private readonly UploadService $uploadService,
        private readonly ConfigService $configService,
    ) {
    }

    /**
     * @return array<string, mixed> 落库后的 `annex` 行（与 `UploadService::store()`
     *         返回同一形状，含 `url`；`$thumb` 为真时多一个 `thumbs` 键，见 `UploadService::store()`）
     *
     * @throws ApiException upload_remote_blocked / upload_too_large /
     *                        upload_remote_fetch_failed / upload_mime_mismatch
     */
    public function fetch(string $url, ?int $mid, ?int $rid, bool $thumb = false): array
    {
        $config = $this->configService->get('upload');
        // 取舍同 PresignService：站长配置只能把上限调低，不能调过
        // SafeHttpClient 的硬上限（10 MB，MAX_IMAGE_BYTES）。传给
        // SafeHttpClient::get() 的 $maxBytes 由传输层逐块核对、一旦超限
        // 立即中止接收（见 CurlHttpTransport::send() 的 WRITEFUNCTION），
        // 不是先整包下载完再事后判断大小。
        $maxBytes = min((int) $config['image_max_size'], SafeHttpClient::MAX_IMAGE_BYTES);

        try {
            $response = $this->httpClient->get($url, $maxBytes);
        } catch (BlockedUrlException) {
            throw new ApiException(ErrorCode::UploadRemoteBlocked);
        } catch (ResponseTooLargeException) {
            throw new ApiException(ErrorCode::UploadTooLarge);
        } catch (NetworkException) {
            throw new ApiException(ErrorCode::UploadRemoteFetchFailed);
        }

        return $this->uploadService->publish($this->uploadService->storeRemoteImage($response->body, $url, $mid, $rid, $thumb));
    }
}
