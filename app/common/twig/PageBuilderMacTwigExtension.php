<?php

declare(strict_types=1);

namespace app\common\twig;

use app\common\service\template\v10compat\V10Functions;
use app\common\service\TypeVodLengthSort;
use app\common\util\MsgChannels;
use app\common\util\TypeCover;
use app\common\util\TypeLayout;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** PB kit Twig 所需的 `mac_*` 函数（对齐 v10 `TwigMaccms` 子集）。 */
final class PageBuilderMacTwigExtension extends AbstractExtension
{
    public function __construct(private readonly PageBuilderMacBridge $bridge)
    {
    }

    public function getFunctions(): array
    {
        $b = $this->bridge;

        return [
            new TwigFunction('mac_top_types', [$b, 'topTypes']),
            new TwigFunction('mac_vod', static fn (array $args = []) => $b->macVod($args)),
            new TwigFunction('mac_art', static fn (array $args = []) => $b->macArt($args)),
            new TwigFunction('mac_manga', static fn (array $args = []) => $b->macManga($args)),
            new TwigFunction('mac_topic', static fn (array $args = []) => $b->macTopic($args)),
            new TwigFunction('mac_actor', static fn (array $args = []) => $b->macActor($args)),
            new TwigFunction('mac_website', static fn (array $args = []) => $b->macWebsite($args)),
            new TwigFunction('mac_live_list', static fn (array $args = []) => $b->macLiveList($args)),
            new TwigFunction('mac_live_cates', [$b, 'macLiveCates']),
            new TwigFunction('mac_role', static fn (array $args = []) => $b->macRole($args)),
            new TwigFunction('mac_gbook', static fn (array $args = []) => $b->macGbook($args)),
            new TwigFunction('mac_comment', [$b, 'macComment'], ['needs_context' => true]),
            new TwigFunction('mac_rank_boards', [$b, 'macRankBoards']),
            new TwigFunction('mac_txt_merge', [$b, 'macTxtMerge']),
            new TwigFunction('mac_day', [$b, 'macDay'], ['is_safe' => ['html']]),
            new TwigFunction('mac_substring', [V10Functions::class, 'substring']),
            new TwigFunction('mac_friend_date', static fn (array $context, mixed $time = 0): string|false => V10Functions::friendDate($time, V10Functions::str($context['lang'] ?? 'zh-Hans')), ['needs_context' => true]),
            new TwigFunction('mac_link', static fn (array $args = []) => $b->macLink($args)),
            new TwigFunction('mac_type', static fn (array $args = []) => $b->macType($args)),
            new TwigFunction('mac_class', static fn (array $args = []) => $b->macClass($args)),
            new TwigFunction('mac_area', static fn (array $args = []) => $b->macArea($args)),
            new TwigFunction('mac_lang', static fn (array $args = []) => $b->macLang($args)),
            new TwigFunction('mac_year', static fn (array $args = []) => $b->macYear($args)),
            new TwigFunction('mac_version', static fn (array $args = []) => $b->macVersion($args)),
            new TwigFunction('mac_state', static fn (array $args = []) => $b->macState($args)),
            new TwigFunction('mac_letter', static fn (array $args = []) => $b->macLetter($args)),
            new TwigFunction('mac_paging', [$b, 'macPaging']),
            new TwigFunction('mac_url', [$b, 'macUrl']),
            new TwigFunction('mac_url_page', static fn (string $url, $num = 1) => $b->macUrlPage($url, (int) $num)),
            new TwigFunction('mac_url_type', [$b, 'macUrlType']),
            new TwigFunction('mac_filter_row_url', [$b, 'macFilterRowUrl']),
            new TwigFunction('mac_url_img', [$b, 'macUrlImg']),
            new TwigFunction('mac_url_content_img', [$b, 'macUrlContentImg'], ['is_safe' => ['html']]),
            new TwigFunction('mac_url_vod_detail', [$b, 'macUrlVodDetail']),
            new TwigFunction('mac_url_vod_click', [$b, 'macUrlVodClick']),
            new TwigFunction('mac_url_vod_search', [$b, 'macUrlVodSearch']),
            new TwigFunction('mac_url_vod_play', [$b, 'macUrlVodPlay']),
            new TwigFunction('mac_url_art_detail', [$b, 'macUrlArtDetail']),
            new TwigFunction('mac_url_manga_detail', [$b, 'macUrlMangaDetail']),
            new TwigFunction('mac_url_manga_play', [$b, 'macUrlMangaPlay']),
            new TwigFunction('mac_url_topic_detail', [$b, 'macUrlTopicDetail']),
            new TwigFunction('mac_url_actor_detail', [$b, 'macUrlActorDetail']),
            new TwigFunction('mac_url_role_detail', [$b, 'macUrlRoleDetail']),
            new TwigFunction('mac_url_plot_detail', static fn (array $info, array $param = []) => $b->macUrlPlotDetail($info, $param)),
            new TwigFunction('mac_url_website_detail', [$b, 'macUrlWebsiteDetail']),
            new TwigFunction('mac_url_website_index', [$b, 'macUrlWebsiteIndex']),
            new TwigFunction('mac_verify_on', [$b, 'macVerifyOn']),
            new TwigFunction('mac_td_preview_mode', [$b, 'tdPreviewMode']),
            new TwigFunction('mac_get_user_portrait', [$b, 'macGetUserPortrait']),
            new TwigFunction('mac_i18n_key', [$b, 'macI18nKey']),
            new TwigFunction('mac_lang_default', [$b, 'macLangDefault']),
            new TwigFunction('mac_module_label', [$b, 'macModuleLabel']),
            new TwigFunction('mac_user_fav_id', [$b, 'macUserFavId']),
            new TwigFunction('mac_user_like_id', [$b, 'macUserLikeId']),
            new TwigFunction('mac_content_like_count', [$b, 'macContentLikeCount']),
            // 方案 F：只读 type.extend.cover；orient 由 TypeCover 从 w/h 推导，不读 cover_orient
            new TwigFunction('mac_type_cover', static fn (int $typeId = 0): array => TypeCover::forType($b->typeList(), $typeId)),
            // 分类呈现形态：沿父链读 type.extend.layout（auto/cover/text），查不到为 auto
            new TwigFunction('mac_type_layout', static fn (int $typeId = 0): string => TypeLayout::forType($b->typeList(), $typeId)),
            // 当页具体呈现：layout + 条目封面占比 → cover|text（PB 列表组件用）
            new TwigFunction('mac_layout_mode', static fn (string $layout, array $items = []): string => TypeLayout::resolveForItems($layout, $items)),
            new TwigFunction('type_vod_length_sort', static fn (int $typeId = 0): string => app(TypeVodLengthSort::class)->forType($typeId)),
            new TwigFunction('msg_channels', static fn (): array => MsgChannels::current()),
        ];
    }
}
