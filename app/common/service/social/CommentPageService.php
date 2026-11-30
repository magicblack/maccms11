<?php

declare(strict_types=1);

namespace app\common\service\social;

use app\common\exception\ApiException;
use app\common\service\ConfigService;
use app\common\service\UrlRuleService;

/**
 * 独立评论页 `/comment?mid=&rid=`，照 v10 `index\Comment::index()` + 出厂模板 `comment/index.html`：
 * 按模块编号 `mid` 与内容 id `rid` 列已审核评论。每页条数跟后台「评论 → 默认分页」（`config.comment.pagesize`），
 * 未配置时退回 v10 出厂模板 `{maccms:comment num="10"}` 的 10 条。
 *
 * 只在这里做「这个 mid/rid 能不能出页面」的判定，列表本身调 {@see CommentService::list()}（`status=1`、按 mid+rid 过滤、
 * 楼中楼），不另写查询。内容存在性与内容页链接都走 {@see UrlRuleService::buildFromResolved()}——与旧链接 301
 * 判定内容可见（`status=1`、未进回收站）是同一口径。
 */
final class CommentPageService
{
    /** v10 模块编号 → v11 内容类型（`comment.mid` 列注释的全集）。 */
    public const MID_TYPE = [1 => 'vod', 2 => 'art', 3 => 'topic', 8 => 'actor', 9 => 'role', 11 => 'website', 12 => 'manga'];

    /** 未配置或配置越界时的每页条数（v10 出厂模板 `{maccms:comment num="10"}`）。 */
    public const DEFAULT_PER_PAGE = 10;

    /** 上限同 `config.comment.pagesize` 与 `CommentListValidate` 的 `per_page`。 */
    public const MAX_PER_PAGE = 100;

    public function __construct(
        private readonly CommentService $commentService,
        private readonly UrlRuleService $urlRuleService,
        private readonly ConfigService $configService,
    ) {
    }

    /** 后台「评论 → 默认分页」（`config.comment.pagesize`）。 */
    public function perPage(): int
    {
        $size = (int) ($this->configService->get('comment')['pagesize'] ?? 0);
        if ($size < 1) {
            return self::DEFAULT_PER_PAGE;
        }

        return min($size, self::MAX_PER_PAGE);
    }

    /**
     * 内容可见时返回内容页地址，否则 null（`mid` 不在 {@see MID_TYPE}、`rid` 非正、内容不存在或不可见）。
     */
    public function contentUrl(int $mid, int $rid): ?string
    {
        $type = self::MID_TYPE[$mid] ?? null;
        if ($type === null || $rid <= 0) {
            return null;
        }

        return $this->urlRuleService->buildFromResolved($type, ['id' => $rid]);
    }

    /**
     * @return array{mid: int, rid: int, type: string, content_url: string, items: array<int, array<string, mixed>>, total: int, page: int, per_page: int}|null
     *         内容不能出页面时 null（调用方 404）
     *
     * @throws ApiException comment_disabled（评论关闭，先于内容判定，同 v10 构造函数里先判开关）
     */
    public function page(int $mid, int $rid, int $page): ?array
    {
        // 开关先判：v10 在控制器构造时就退出，不看参数。`list()` 内部同样会判，这里提前是为了关闭时不泄露内容是否存在。
        $this->commentService->assertEnabledForPage();

        $url = $this->contentUrl($mid, $rid);
        if ($url === null || $page < 1) {
            return null;
        }

        $result = $this->commentService->list(['mid' => $mid, 'rid' => $rid, 'page' => $page, 'per_page' => $this->perPage()]);

        return ['mid' => $mid, 'rid' => $rid, 'type' => self::MID_TYPE[$mid], 'content_url' => $url] + $result;
    }
}
