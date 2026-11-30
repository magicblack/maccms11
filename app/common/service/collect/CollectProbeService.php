<?php

declare(strict_types=1);

namespace app\common\service\collect;

use app\common\enum\ErrorCode;
use app\common\exception\ApiException;
use app\common\service\http\BlockedUrlException;
use app\common\service\http\NetworkException;
use app\common\service\http\ResponseTooLargeException;

/**
 * 测试未保存的资源站并探测接口格式：
 * 指定了 `type` 只按该格式拉 `ac=list` 首页；没指定时先按 JSON，响应解析不了再按 XML（v10 `vod()` 的 `type` 为空分支），
 * 返回探测到的格式与远端总数，后台表单据此回填接口类型。不落库、不记健康检测（没有资源站行）。
 *
 * 只在「格式不对」（`CollectParseException`）时换 XML 重试：出站拦截、网络错误、响应超限换格式也不会成功，
 * 直接按 `collect_source_unreachable` 返回，不多发一次请求。
 */
final class CollectProbeService
{
    public function __construct(private readonly CollectSourceClient $sourceClient)
    {
    }

    /**
     * @param array{url: string, type: ?int, appid: string, appkey: string, param: string, mid: int} $input
     *
     * @return array{type: int, total: int, pagecount: int}
     */
    public function probe(array $input): array
    {
        $types = $input['type'] !== null ? [$input['type']] : [CollectSourceClient::TYPE_JSON, CollectSourceClient::TYPE_XML];

        $lastError = null;
        foreach ($types as $type) {
            $collect = ['url' => $input['url'], 'type' => $type, 'appid' => $input['appid'], 'appkey' => $input['appkey'], 'param' => $input['param'], 'mid' => $input['mid']];
            try {
                $page = $this->sourceClient->fetchPage($collect, ['ac' => 'list'], 1);

                return ['type' => $type, 'total' => $page['total'], 'pagecount' => $page['pagecount']];
            } catch (CollectParseException $e) {
                $lastError = $e;
            } catch (BlockedUrlException|NetworkException|ResponseTooLargeException) {
                throw new ApiException(ErrorCode::CollectSourceUnreachable);
            }
        }

        // 同 `testConnection()`：解析失败带地址与响应开头，便于站长判断填错了什么。
        throw new ApiException(ErrorCode::CollectSourceUnreachable, $lastError->getMessage());
    }
}
