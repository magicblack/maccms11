<?php

declare(strict_types=1);

namespace app\web\controller;

use app\BaseController;
use app\common\service\PlayerService;
use think\App;
use think\Response;

/**
 * 播放器 JS 输出（docs/contracts/theme-data.md「播放器 JS 地址」一节，
 * 阶段 2A「播放器／播放服务器／下载器」计划）：`GET /player/{code}.js`。
 *
 * v10 把播放器 JS 写到本地磁盘的 `static` 播放器目录（`<from>.js`），v11 全部
 * 入库（`player.options.js`），这里按 code 从库/缓存读出原样输出，不写任何
 * 本地文件。停用、不存在、code 不合规一律 404。
 */
final class Player extends BaseController
{
    public function __construct(App $app, private readonly PlayerService $playerService)
    {
        parent::__construct($app);
    }

    public function js(string $file): Response
    {
        if (!str_ends_with($file, '.js')) {
            abort(404);
        }

        $code   = substr($file, 0, -3);
        $result = $this->playerService->jsFor($code);

        if ($result === null) {
            abort(404);
        }

        /** @var array{content: string, etag: string} $result */
        $headers = [
            'Content-Type'  => 'application/javascript; charset=utf-8',
            'ETag'          => $result['etag'],
            'Cache-Control' => 'public, max-age=300',
            // 独立审核第一轮 P3-1：这是脚本资源，明确告诉浏览器不要按内容
            // 嗅探类型（历史上曾被用于把非脚本响应当脚本执行的攻击面）。
            'X-Content-Type-Options' => 'nosniff',
        ];

        /** @var string|null $ifNoneMatch */
        $ifNoneMatch = $this->request->header('if-none-match');
        if ($ifNoneMatch !== null && self::ifNoneMatchHits($ifNoneMatch, $result['etag'])) {
            return response('', 304)->header($headers);
        }

        return response($result['content'], 200)->header($headers);
    }

    /**
     * `If-None-Match` 按 RFC 9110 §8.8.3.2 的弱比较规则判定（独立审核第一轮
     * P3-1）：允许逗号分隔的多个 entity-tag、`*`（匹配任意），以及带 `W/`
     * 弱校验前缀的值——弱比较只比较 opaque-tag 本身，忽略两侧的弱校验前缀
     * （我们自己签发的 ETag 永远是强校验，不带 `W/`，所以只需要去掉客户端
     * 传来的那一侧）。
     */
    private static function ifNoneMatchHits(string $header, string $etag): bool
    {
        $header = trim($header);
        if ($header === '*') {
            return true;
        }

        foreach (explode(',', $header) as $candidate) {
            $candidate = trim($candidate);
            if (str_starts_with($candidate, 'W/')) {
                $candidate = substr($candidate, 2);
            }
            if ($candidate === $etag) {
                return true;
            }
        }

        return false;
    }
}
