<?php

declare(strict_types=1);

namespace app\common\service\legacyapi;

use app\common\service\collect\PlayListCodec;
use app\common\util\DisplayText;
use think\facade\Db;

/**
 * v11 内容表行 → v10 `mac_<type>` 表行形状的换算（阶段 19L「v10 旧入口兼容」
 * 计划批次五，设计文档第 16 节）。
 *
 * v10 `PublicApi` 家族 G1 控制器大量直接 `Db::table('mac_xxx')->find()`/
 * `->field('xxx_a,xxx_b')->select()` 后原样 JSON 输出，列名、列序、取值类型
 * 就是对外协议。本类按v10 源码 `application/install/sql/install.sql`
 * 的 `CREATE TABLE mac_<type>` **逐列、按原列序**列出 v10 列名，逐列写明取自
 * v11 的哪一列（或哪张关联表），调用方用 `rows($kind, $v11Rows, $fields)`
 * 指定要哪些 v10 列（`['*']` = 全部列，等价 v10 `field('*')`）。
 *
 * 取值类型照 v10 PDO（`ATTR_EMULATE_PREPARES=false`、`STRINGIFY_FETCHES=false`，
 * ThinkPHP 5.0 连接默认参数）的真实返回：整型列是 int、`decimal` 列是字符串
 * （`"8.5"`）、`varchar`/`text` 是字符串；v10 `int(10)` 时间戳列在 v11 是
 * `datetime`，换算回 Unix 时间戳（空值为 0，同 v10 默认值）。
 *
 * **v11 拆成关联表的 v10 逗号串/`$$$` 串列**（`*_tag`/`*_class`/
 * `vod_actor`/`vod_play_*`/`*_rel_*` 等）按需批量现算：只在调用方确实要这
 * 一列时才查对应关联表，且整批行一次 `whereIn` 查完（不逐行 N+1）。
 */
final class LegacyContentRows
{
    /** user_record / content_tag 等通用表的模块编号。 */
    public const MID = [
        'vod' => 1, 'art' => 2, 'topic' => 3, 'actor' => 8, 'role' => 9, 'website' => 11, 'manga' => 12,
    ];

    /**
     * v10 列名 => 取值规则。规则形如 `类型:v11列或关联名`：
     * `int`/`str`/`dec`（decimal 字符串）/`ts`（datetime→Unix 时间戳）/
     * `year`（v11 smallint，0 视为 v10 空串）/`shots`（JSON 数组→`#` 串）/
     * `dstr`（字符串，解开库内已存的 HTML 实体，供前台再转义一次，）/
     * `json`（JSON 列→原始 JSON 字符串）/`csvjson`（JSON 数组→逗号串）/
     * `rel`（关联表现算，见 {@see relation()}）/
     * `hide`（键照 v10 保留、值恒为空串：作者来源 IP 是个人信息，不对外输出，）。
     *
     * @var array<string, array<string, string>>
     */
    private const COLUMNS = [
        'vod' => [
            'vod_id'           => 'int:id', 'type_id' => 'int:type_id', 'type_id_1' => 'int:type_id_1', 'group_id' => 'int:group_id',
            'vod_name'         => 'str:name', 'vod_sub' => 'dstr:sub', 'vod_en' => 'str:en', 'vod_status' => 'int:status',
            'vod_audit_remark' => 'str:audit_remark', 'vod_letter' => 'str:letter', 'vod_color' => 'str:color',
            'vod_tag'          => 'rel:tag', 'vod_class' => 'rel:class', 'vod_pic' => 'str:pic', 'vod_pic_thumb' => 'str:pic_thumb',
            'vod_pic_slide'    => 'str:pic_slide', 'vod_pic_original' => 'str:pic_original', 'vod_pic_screenshot' => 'shots:pic_screenshot',
            'vod_actor'        => 'rel:person1', 'vod_director' => 'rel:person2', 'vod_writer' => 'rel:person3', 'vod_behind' => 'rel:person4',
            'vod_blurb'        => 'str:blurb', 'vod_remarks' => 'str:remarks', 'vod_pubdate' => 'str:pubdate', 'vod_publish_time' => 'ts:published_at',
            'vod_total'        => 'int:total', 'vod_serial' => 'str:serial', 'vod_tv' => 'str:tv', 'vod_weekday' => 'str:weekday',
            'vod_area'         => 'str:area', 'vod_lang' => 'str:lang', 'vod_year' => 'year:year', 'vod_version' => 'str:version',
            'vod_state'        => 'str:state', 'vod_author' => 'str:author', 'vod_jumpurl' => 'str:jump_url', 'vod_tpl' => 'str:tpl',
            'vod_tpl_play'     => 'str:tpl_play', 'vod_tpl_down' => 'str:tpl_down', 'vod_isend' => 'int:is_end', 'vod_lock' => 'int:is_locked',
            'vod_level'        => 'int:level', 'vod_copyright' => 'int:copyright', 'vod_points' => 'int:points', 'vod_points_play' => 'int:points_play',
            'vod_points_down'  => 'int:points_down', 'vod_hits' => 'int:hits', 'vod_hits_day' => 'int:hits_day', 'vod_hits_week' => 'int:hits_week',
            'vod_hits_month'   => 'int:hits_month', 'vod_duration' => 'str:duration', 'vod_up' => 'int:up', 'vod_down' => 'int:down',
            'vod_score'        => 'dec:score', 'vod_score_all' => 'int:score_all', 'vod_score_num' => 'int:score_num', 'vod_time' => 'ts:updated_at',
            'vod_time_add'     => 'ts:created_at', 'vod_time_hits' => 'ts:hits_at', 'vod_time_make' => 'ts:made_at', 'vod_recycle_time' => 'ts:recycled_at',
            'vod_trysee'       => 'int:try_see', 'vod_douban_id' => 'int:douban_id', 'vod_douban_score' => 'dec:douban_score', 'vod_reurl' => 'str:reurl',
            'vod_rel_vod'      => 'rel:rel1', 'vod_rel_art' => 'rel:rel2', 'vod_pwd' => 'str:pwd', 'vod_pwd_url' => 'str:pwd_url',
            'vod_pwd_play'     => 'str:pwd_play', 'vod_pwd_play_url' => 'str:pwd_play_url', 'vod_pwd_down' => 'str:pwd_down',
            'vod_pwd_down_url' => 'str:pwd_down_url', 'vod_content' => 'str:content', 'vod_play_from' => 'rel:play_from',
            'vod_play_server'  => 'rel:play_server', 'vod_play_note' => 'rel:play_note', 'vod_play_url' => 'rel:play_url',
            'vod_down_from'    => 'rel:down_from', 'vod_down_server' => 'rel:down_server', 'vod_down_note' => 'rel:down_note',
            'vod_down_url'     => 'rel:down_url', 'vod_plot' => 'int:has_plot', 'vod_plot_name' => 'rel:plot_name',
            'vod_plot_detail'  => 'rel:plot_detail', 'vod_share_count' => 'int:share_count',
        ],
        'art' => [
            'art_id'         => 'int:id', 'type_id' => 'int:type_id', 'type_id_1' => 'int:type_id_1', 'group_id' => 'int:group_id',
            'art_name'       => 'str:name', 'art_sub' => 'str:sub', 'art_en' => 'str:en', 'art_status' => 'int:status',
            'art_letter'     => 'str:letter', 'art_color' => 'str:color', 'art_from' => 'str:source_name', 'art_author' => 'str:author',
            'art_tag'        => 'rel:tag', 'art_class' => 'rel:class', 'art_pic' => 'str:pic', 'art_pic_thumb' => 'str:pic_thumb',
            'art_pic_slide'  => 'str:pic_slide', 'art_pic_screenshot' => 'shots:pic_screenshot', 'art_blurb' => 'str:blurb',
            'art_remarks'    => 'str:remarks', 'art_jumpurl' => 'str:jump_url', 'art_tpl' => 'str:tpl', 'art_level' => 'int:level',
            'art_lock'       => 'int:is_locked', 'art_points' => 'int:points', 'art_points_detail' => 'int:points_detail', 'art_up' => 'int:up',
            'art_down'       => 'int:down', 'art_hits' => 'int:hits', 'art_hits_day' => 'int:hits_day', 'art_hits_week' => 'int:hits_week',
            'art_hits_month' => 'int:hits_month', 'art_time' => 'ts:updated_at', 'art_time_add' => 'ts:created_at', 'art_time_hits' => 'ts:hits_at',
            'art_time_make'  => 'ts:made_at', 'art_recycle_time' => 'ts:recycled_at', 'art_score' => 'dec:score', 'art_score_all' => 'int:score_all',
            'art_score_num'  => 'int:score_num', 'art_rel_art' => 'rel:rel2', 'art_rel_vod' => 'rel:rel1', 'art_pwd' => 'str:pwd',
            'art_pwd_url'    => 'str:pwd_url', 'art_title' => 'str:title', 'art_note' => 'str:note', 'art_content' => 'str:content',
        ],
        'manga' => [
            'manga_id'               => 'int:id', 'type_id' => 'int:type_id', 'type_id_1' => 'int:type_id_1', 'group_id' => 'int:group_id',
            'manga_name'             => 'str:name', 'manga_sub' => 'str:sub', 'manga_en' => 'str:en', 'manga_status' => 'int:status',
            'manga_letter'           => 'str:letter', 'manga_color' => 'str:color', 'manga_from' => 'str:source_name', 'manga_author' => 'str:author',
            'manga_tag'              => 'rel:tag', 'manga_class' => 'rel:class', 'manga_pic' => 'str:pic', 'manga_pic_thumb' => 'str:pic_thumb',
            'manga_pic_slide'        => 'str:pic_slide', 'manga_pic_screenshot' => 'shots:pic_screenshot', 'manga_blurb' => 'str:blurb',
            'manga_remarks'          => 'str:remarks', 'manga_jumpurl' => 'str:jump_url', 'manga_tpl' => 'str:tpl', 'manga_level' => 'int:level',
            'manga_lock'             => 'int:is_locked', 'manga_points' => 'int:points', 'manga_points_detail' => 'int:points_detail',
            'manga_up'               => 'int:up', 'manga_down' => 'int:down', 'manga_hits' => 'int:hits', 'manga_hits_day' => 'int:hits_day',
            'manga_hits_week'        => 'int:hits_week', 'manga_hits_month' => 'int:hits_month', 'manga_time' => 'ts:updated_at',
            'manga_time_add'         => 'ts:created_at', 'manga_time_hits' => 'ts:hits_at', 'manga_time_make' => 'ts:made_at',
            'manga_score'            => 'dec:score', 'manga_score_all' => 'int:score_all', 'manga_score_num' => 'int:score_num',
            'manga_rel_manga'        => 'rel:rel12', 'manga_rel_vod' => 'rel:rel1', 'manga_pwd' => 'str:pwd', 'manga_pwd_url' => 'str:pwd_url',
            'manga_content'          => 'str:content', 'manga_serial' => 'str:serial', 'manga_total' => 'int:total',
            'manga_chapter_from'     => 'rel:chapter_from', 'manga_chapter_url' => 'rel:chapter_url',
            'manga_last_update_time' => 'ts:last_chapter_at', 'manga_age_rating' => 'int:age_rating', 'manga_orientation' => 'int:orientation',
            'manga_is_vip'           => 'int:is_vip', 'manga_copyright_info' => 'str:copyright_info', 'manga_recycle_time' => 'ts:recycled_at',
        ],
        'actor' => [
            'actor_id'         => 'int:id', 'type_id' => 'int:type_id', 'type_id_1' => 'int:type_id_1', 'actor_name' => 'str:name',
            'actor_en'         => 'str:en', 'actor_alias' => 'str:alias', 'actor_status' => 'int:status', 'actor_lock' => 'int:is_locked',
            'actor_letter'     => 'str:letter', 'actor_sex' => 'str:sex', 'actor_color' => 'str:color', 'actor_pic' => 'str:pic',
            'actor_blurb'      => 'str:blurb', 'actor_remarks' => 'str:remarks', 'actor_area' => 'str:area', 'actor_height' => 'str:height',
            'actor_weight'     => 'str:weight', 'actor_birthday' => 'str:birthday', 'actor_birtharea' => 'str:birth_area',
            'actor_blood'      => 'str:blood', 'actor_starsign' => 'str:starsign', 'actor_school' => 'str:school', 'actor_works' => 'str:works',
            'actor_tag'        => 'rel:tag', 'actor_class' => 'rel:class', 'actor_level' => 'int:level', 'actor_time' => 'ts:updated_at',
            'actor_time_add'   => 'ts:created_at', 'actor_time_hits' => 'ts:hits_at', 'actor_time_make' => 'ts:made_at',
            'actor_hits'       => 'int:hits', 'actor_hits_day' => 'int:hits_day', 'actor_hits_week' => 'int:hits_week',
            'actor_hits_month' => 'int:hits_month', 'actor_score' => 'dec:score', 'actor_score_all' => 'int:score_all',
            'actor_score_num'  => 'int:score_num', 'actor_up' => 'int:up', 'actor_down' => 'int:down', 'actor_tpl' => 'str:tpl',
            'actor_jumpurl'    => 'str:jump_url', 'actor_content' => 'str:content',
        ],
        'role' => [
            'role_id'         => 'int:id', 'role_rid' => 'int:vod_id', 'role_name' => 'str:name', 'role_en' => 'str:en',
            'role_status'     => 'int:status', 'role_lock' => 'int:is_locked', 'role_letter' => 'str:letter', 'role_color' => 'str:color',
            'role_actor'      => 'str:actor_name', 'role_remarks' => 'str:remarks', 'role_pic' => 'str:pic', 'role_sort' => 'int:sort',
            'role_level'      => 'int:level', 'role_time' => 'ts:updated_at', 'role_time_add' => 'ts:created_at', 'role_time_hits' => 'ts:hits_at',
            'role_time_make'  => 'ts:made_at', 'role_hits' => 'int:hits', 'role_hits_day' => 'int:hits_day', 'role_hits_week' => 'int:hits_week',
            'role_hits_month' => 'int:hits_month', 'role_score' => 'dec:score', 'role_score_all' => 'int:score_all',
            'role_score_num'  => 'int:score_num', 'role_up' => 'int:up', 'role_down' => 'int:down', 'role_tpl' => 'str:tpl',
            'role_jumpurl'    => 'str:jump_url', 'role_content' => 'str:content',
        ],
        'topic' => [
            'topic_id'         => 'int:id', 'topic_name' => 'str:name', 'topic_en' => 'str:en', 'topic_sub' => 'str:sub',
            'topic_status'     => 'int:status', 'topic_sort' => 'int:sort', 'topic_letter' => 'str:letter', 'topic_color' => 'str:color',
            'topic_tpl'        => 'str:tpl', 'topic_type' => 'str:mid_scope', 'topic_pic' => 'str:pic', 'topic_pic_thumb' => 'str:pic_thumb',
            'topic_pic_slide'  => 'str:pic_slide', 'topic_key' => 'str:seo_key', 'topic_des' => 'str:seo_des', 'topic_title' => 'str:seo_title',
            'topic_blurb'      => 'str:blurb', 'topic_remarks' => 'str:remarks', 'topic_level' => 'int:level', 'topic_up' => 'int:up',
            'topic_down'       => 'int:down', 'topic_score' => 'dec:score', 'topic_score_all' => 'int:score_all', 'topic_score_num' => 'int:score_num',
            'topic_hits'       => 'int:hits', 'topic_hits_day' => 'int:hits_day', 'topic_hits_week' => 'int:hits_week',
            'topic_hits_month' => 'int:hits_month', 'topic_time' => 'ts:updated_at', 'topic_time_add' => 'ts:created_at',
            'topic_time_hits'  => 'ts:hits_at', 'topic_time_make' => 'ts:made_at', 'topic_tag' => 'rel:tag', 'topic_rel_vod' => 'rel:rel1',
            'topic_rel_art'    => 'rel:rel2', 'topic_content' => 'str:content', 'topic_extend' => 'json:extend',
        ],
        'website' => [
            'website_id'           => 'int:id', 'type_id' => 'int:type_id', 'type_id_1' => 'int:type_id_1', 'website_name' => 'str:name',
            'website_sub'          => 'str:sub', 'website_en' => 'str:en', 'website_status' => 'int:status', 'website_letter' => 'str:letter',
            'website_color'        => 'str:color', 'website_lock' => 'int:is_locked', 'website_sort' => 'int:sort', 'website_jumpurl' => 'str:jump_url',
            'website_pic'          => 'str:pic', 'website_pic_screenshot' => 'shots:pic_screenshot', 'website_logo' => 'str:logo',
            'website_area'         => 'str:area', 'website_lang' => 'str:lang', 'website_level' => 'int:level', 'website_time' => 'ts:updated_at',
            'website_time_add'     => 'ts:created_at', 'website_time_hits' => 'ts:hits_at', 'website_time_make' => 'ts:made_at',
            'website_time_referer' => 'ts:referer_at', 'website_hits' => 'int:hits', 'website_hits_day' => 'int:hits_day',
            'website_hits_week'    => 'int:hits_week', 'website_hits_month' => 'int:hits_month', 'website_score' => 'dec:score',
            'website_score_all'    => 'int:score_all', 'website_score_num' => 'int:score_num', 'website_up' => 'int:up',
            'website_down'         => 'int:down', 'website_referer' => 'int:referer', 'website_referer_day' => 'int:referer_day',
            'website_referer_week' => 'int:referer_week', 'website_referer_month' => 'int:referer_month', 'website_tag' => 'rel:tag',
            'website_class'        => 'rel:class', 'website_remarks' => 'str:remarks', 'website_tpl' => 'str:tpl', 'website_blurb' => 'str:blurb',
            'website_content'      => 'str:content',
        ],
        'live' => [
            'live_id'       => 'int:id', 'cate_id' => 'int:cate_id', 'live_name' => 'str:name', 'live_sub' => 'str:sub', 'live_en' => 'str:en',
            'live_pic'      => 'str:pic', 'live_url' => 'rel:live_url', 'live_play_from' => 'rel:live_play_from', 'live_status' => 'int:status',
            'live_lock'     => 'int:is_locked', 'live_sort' => 'int:sort', 'live_level' => 'int:level', 'live_hits' => 'int:hits',
            'live_hits_day' => 'int:hits_day', 'live_hits_week' => 'int:hits_week', 'live_hits_month' => 'int:hits_month',
            'live_time_add' => 'ts:created_at', 'live_time' => 'ts:updated_at', 'live_time_hits' => 'ts:hits_at',
            'live_blurb'    => 'str:blurb', 'live_content' => 'str:content',
        ],
        'live_category' => [
            'cate_id'     => 'int:id', 'cate_name' => 'str:name', 'cate_en' => 'str:en', 'cate_pic' => 'str:pic', 'cate_sort' => 'int:sort',
            'cate_status' => 'int:status', 'cate_time_add' => 'ts:created_at', 'cate_time' => 'ts:updated_at',
        ],
        'type' => [
            'type_id'         => 'int:id', 'type_name' => 'str:name', 'type_en' => 'str:en', 'type_sort' => 'int:sort', 'type_mid' => 'int:mid',
            'type_pid'        => 'int:pid', 'type_status' => 'int:status', 'type_tpl' => 'str:tpl', 'type_tpl_list' => 'str:tpl_list',
            'type_tpl_detail' => 'str:tpl_detail', 'type_tpl_play' => 'str:tpl_play', 'type_tpl_down' => 'str:tpl_down',
            'type_key'        => 'str:seo_key', 'type_des' => 'str:seo_des', 'type_title' => 'str:seo_title', 'type_union' => 'csvjson:union_ids',
            'type_extend'     => 'json:extend', 'type_logo' => 'str:logo', 'type_pic' => 'str:pic', 'type_jumpurl' => 'str:jump_url',
        ],
        'link' => [
            'link_id'       => 'int:id', 'link_type' => 'int:type', 'link_name' => 'str:name', 'link_sort' => 'int:sort',
            'link_add_time' => 'ts:created_at', 'link_time' => 'ts:updated_at', 'link_url' => 'str:url', 'link_logo' => 'str:logo',
        ],
        'gbook' => [
            'gbook_id'      => 'int:id', 'gbook_rid' => 'int:rid', 'user_id' => 'int:user_id', 'gbook_status' => 'int:status',
            'gbook_name'    => 'str:name', 'gbook_ip' => 'hide:ip', 'gbook_time' => 'ts:created_at', 'gbook_reply_time' => 'ts:replied_at',
            'gbook_content' => 'str:content', 'gbook_reply' => 'str:reply',
        ],
        'comment' => [
            'comment_id'     => 'int:id', 'comment_mid' => 'int:mid', 'comment_rid' => 'int:rid', 'comment_pid' => 'int:pid',
            'user_id'        => 'int:user_id', 'comment_status' => 'int:status', 'comment_name' => 'str:name',
            'comment_ip'     => 'hide:ip', 'comment_time' => 'ts:created_at', 'comment_content' => 'str:content',
            'comment_up'     => 'int:up', 'comment_down' => 'int:down', 'comment_reply' => 'int:reply_count',
            'comment_report' => 'int:report',
        ],
    ];

    /**
     * v10 列名 => v11 物理列名（只收录可以直接一对一映射到 v11 物理列的
     * 列，关联表现算列不在内）。给调用方拼 `WHERE`/`ORDER BY` 用。
     */
    public static function column(string $kind, string $v10Column): ?string
    {
        $spec = self::COLUMNS[$kind][$v10Column] ?? null;
        if ($spec === null) {
            return null;
        }

        [$type, $source] = explode(':', $spec, 2);

        return $type === 'rel' ? null : $source;
    }

    /**
     * @return array<int, string> v10 全部列名，按 install.sql 原列序
     */
    public static function allColumns(string $kind): array
    {
        return array_keys(self::COLUMNS[$kind]);
    }

    /**
     * `$forDisplay=false` 时 `dstr` 列按库内原值输出（批量导出必须原样，否则「导出 → 导入」会改写库内值，）。
     *
     * @param array<int, array<string, mixed>> $rows   v11 行
     * @param array<int, string>               $fields v10 列名（`['*']` = 全部）
     *
     * @return array<int, array<string, mixed>>
     */
    public function rows(string $kind, array $rows, array $fields, bool $forDisplay = true): array
    {
        if ($rows === []) {
            return [];
        }

        if ($fields === ['*']) {
            $fields = self::allColumns($kind);
        }

        $ids       = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $relations = [];
        foreach ($fields as $field) {
            $spec            = self::COLUMNS[$kind][$field] ?? throw new \InvalidArgumentException("v10 {$kind} 表没有列：{$field}");
            [$type, $source] = explode(':', $spec, 2);
            if ($type === 'rel' && !isset($relations[$source])) {
                $relations[$source] = $this->relation($kind, $source, $ids);
            }
        }

        $out = [];
        foreach ($rows as $row) {
            $id   = (int) $row['id'];
            $item = [];
            foreach ($fields as $field) {
                [$type, $source] = explode(':', self::COLUMNS[$kind][$field], 2);
                if ($type === 'dstr' && !$forDisplay) {
                    $type = 'str';
                }
                $item[$field] = $type === 'rel'
                    ? ($relations[$source][$id] ?? '')
                    : self::convert($type, $row[$source] ?? null);
            }
            $out[] = $item;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, string>   $fields
     *
     * @return array<string, mixed>
     */
    public function row(string $kind, array $row, array $fields = ['*']): array
    {
        return $this->rows($kind, [$row], $fields)[0];
    }

    public static function convert(string $type, mixed $value): mixed
    {
        return match ($type) {
            'int'     => (int) ($value ?? 0),
            'str'     => (string) ($value ?? ''),
            'dstr'    => DisplayText::decodePlainStoredEntities((string) ($value ?? '')),
            'dec'     => $value === null ? '0.0' : (string) $value,
            'ts'      => self::unixTs($value),
            'year'    => (int) ($value ?? 0) === 0 ? '' : (string) $value,
            'shots'   => self::screenshots($value),
            'json'    => $value === null ? '' : (is_string($value) ? $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE)),
            'csvjson' => self::csvFromJson($value),
            'hide'    => '',
            default   => throw new \InvalidArgumentException('未知换算类型：' . $type),
        };
    }

    public static function unixTs(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        $ts = strtotime((string) $value);

        return $ts === false ? 0 : $ts;
    }

    private static function screenshots(mixed $value): string
    {
        // ：带名称的项还原为 v10 的 `名称$地址`。
        return PlayListCodec::encodeScreenshots(PlayListCodec::screenshotItems($value));
    }

    private static function csvFromJson(mixed $value): string
    {
        $decoded = is_string($value) ? json_decode($value, true) : $value;

        return is_array($decoded) ? implode(',', array_map('strval', $decoded)) : '';
    }

    /**
     * @param array<int, int> $ids
     *
     * @return array<int, string|int>
     */
    private function relation(string $kind, string $name, array $ids): array
    {
        $mid = self::MID[$kind] ?? 0;

        return match (true) {
            $name === 'tag'                  => $this->dictNames('content_tag', 'tag', 'tag_id', $mid, $ids),
            $name === 'class'                => $this->dictNames('content_class', 'class', 'class_id', $mid, $ids),
            str_starts_with($name, 'person') => $this->personNames($ids, (int) substr($name, 6)),
            str_starts_with($name, 'rel')    => $this->relatedIds($mid, (int) substr($name, 3), $ids),
            str_starts_with($name, 'play_')  => $this->sourceColumn('vod_play_source', 'vod_play_url', substr($name, 5), $ids),
            str_starts_with($name, 'down_')  => $this->sourceColumn('vod_down_source', 'vod_down_url', substr($name, 5), $ids),
            $name === 'plot_name'            => $this->plotColumn($ids, 'name'),
            $name === 'plot_detail'          => $this->plotColumn($ids, 'detail'),
            $name === 'chapter_from'         => $this->chapterColumn($ids, 'from'),
            $name === 'chapter_url'          => $this->chapterColumn($ids, 'url'),
            $name === 'live_url'             => $this->liveColumn($ids, 'url'),
            $name === 'live_play_from'       => $this->liveColumn($ids, 'from'),
            default                          => throw new \InvalidArgumentException('未知关联：' . $name),
        };
    }

    /**
     * @param array<int, int> $ids
     *
     * @return array<int, string>
     */
    private function dictNames(string $relTable, string $dictTable, string $dictIdColumn, int $mid, array $ids): array
    {
        $links = Db::name($relTable)->where('mid', $mid)->whereIn('rid', $ids)->order('rid', 'asc')->order('sort', 'asc')->select()->toArray();
        if ($links === []) {
            return [];
        }

        /** @var array<int, string> $names */
        $names = Db::name($dictTable)->whereIn('id', array_values(array_unique(array_column($links, $dictIdColumn))))->column('name', 'id');

        $grouped = [];
        foreach ($links as $link) {
            $name = $names[(int) $link[$dictIdColumn]] ?? null;
            if ($name !== null) {
                $grouped[(int) $link['rid']][] = $name;
            }
        }

        return array_map(static fn (array $list): string => implode(',', $list), $grouped);
    }

    /**
     * @param array<int, int> $ids
     *
     * @return array<int, string>
     */
    private function personNames(array $ids, int $role): array
    {
        $rows = Db::name('vod_person')->whereIn('vod_id', $ids)->where('role', $role)->order('vod_id', 'asc')->order('sort', 'asc')->select()->toArray();

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(int) $row['vod_id']][] = (string) $row['name'];
        }

        return array_map(static fn (array $list): string => implode(',', $list), $grouped);
    }

    /**
     * @param array<int, int> $ids
     *
     * @return array<int, string>
     */
    private function relatedIds(int $srcMid, int $dstMid, array $ids): array
    {
        $rows = Db::name('content_relation')->where('src_mid', $srcMid)->whereIn('src_id', $ids)->where('dst_mid', $dstMid)
            ->order('src_id', 'asc')->order('sort', 'asc')->order('id', 'asc')->select()->toArray();

        $grouped = [];
        foreach ($rows as $row) {
            $dstId                           = (int) ($row['dst_id'] ?? 0);
            $grouped[(int) $row['src_id']][] = $dstId > 0 ? (string) $dstId : (string) ($row['dst_name'] ?? '');
        }

        return array_map(static fn (array $list): string => implode(',', $list), $grouped);
    }

    /**
     * `vod_play_*`/`vod_down_*` 四列：v10 主表物理列是 `$$$` 分隔的整串，
     * v11 拆成 `*_source`（每组一行）+ `*_url`（每集一行），这里拼回原形。
     *
     * @param array<int, int> $ids
     *
     * @return array<int, string>
     */
    private function sourceColumn(string $sourceTable, string $urlTable, string $part, array $ids): array
    {
        $sources = Db::name($sourceTable)->whereIn('vod_id', $ids)->order('vod_id', 'asc')->order('sid', 'asc')->select()->toArray();
        if ($sources === []) {
            return [];
        }

        $episodesBySource = [];
        if ($part === 'url') {
            $urls = Db::name($urlTable)->whereIn('source_id', array_column($sources, 'id'))->order('sid', 'asc')->order('nid', 'asc')->select()->toArray();
            foreach ($urls as $url) {
                $episodesBySource[(int) $url['source_id']][] = ['name' => (string) $url['name'], 'url' => (string) $url['url']];
            }
        }

        $grouped = [];
        foreach ($sources as $source) {
            $grouped[(int) $source['vod_id']][] = match ($part) {
                'from'   => (string) $source['flag'],
                'server' => (string) ($source['server'] ?? ''),
                'note'   => (string) ($source['note'] ?? ''),
                default  => PlayListCodec::encodeEpisodes($episodesBySource[(int) $source['id']] ?? []),
            };
        }

        return array_map(static fn (array $list): string => PlayListCodec::joinGroups($list), $grouped);
    }

    /**
     * @param array<int, int> $ids
     *
     * @return array<int, string>
     */
    private function plotColumn(array $ids, string $column): array
    {
        $rows = Db::name('vod_plot')->whereIn('vod_id', $ids)->order('vod_id', 'asc')->order('nid', 'asc')->select()->toArray();

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(int) $row['vod_id']][] = (string) ($row[$column] ?? '');
        }

        return array_map(static fn (array $list): string => implode('$$$', $list), $grouped);
    }

    /**
     * `manga_chapter_from`/`manga_chapter_url`：v11 `manga_chapter` 每话一行
     * （`sid` 分组），拼回 v10 `$$$` 分组 + `#` 分集 + `名称$地址` 形状；
     * `from` 取 v11 主表 `chapter_from`（`$$$` 分隔的来源标识，逐组对应），
     * 主表为空时退回分组序号。
     *
     * @param array<int, int> $ids
     *
     * @return array<int, string>
     */
    private function chapterColumn(array $ids, string $part): array
    {
        $rows = Db::name('manga_chapter')->whereIn('manga_id', $ids)->order('manga_id', 'asc')->order('sid', 'asc')->order('nid', 'asc')->select()->toArray();

        $bySid = [];
        foreach ($rows as $row) {
            $bySid[(int) $row['manga_id']][(int) $row['sid']][] = ['name' => (string) $row['name'], 'url' => self::chapterUrl($row)];
        }

        if ($part === 'url') {
            return array_map(
                static fn (array $groups): string => PlayListCodec::joinGroups(array_map(
                    static fn (array $episodes): string => PlayListCodec::encodeEpisodes($episodes),
                    array_values($groups),
                )),
                $bySid,
            );
        }

        /** @var array<int, string> $declared */
        $declared = Db::name('manga')->whereIn('id', $ids)->column('chapter_from', 'id');

        $out = [];
        foreach ($ids as $id) {
            $raw = (string) ($declared[$id] ?? '');
            if ($raw !== '') {
                $out[$id] = $raw;

                continue;
            }
            if (isset($bySid[$id])) {
                $out[$id] = PlayListCodec::joinGroups(array_map('strval', array_keys($bySid[$id])));
            }
        }

        return $out;
    }

    /**
     * 一话的 v10 地址：`url` 为空时是图片清单 `pages` 用 `,` 拼（v10 `名$图1,图2`；迁移把图片拆进 `pages`、`url` 留空，）。
     *
     * @param array<string, mixed> $row
     */
    private static function chapterUrl(array $row): string
    {
        $url = (string) $row['url'];
        if ($url !== '') {
            return $url;
        }
        $pages = is_string($row['pages'] ?? null) ? json_decode($row['pages'], true) : ($row['pages'] ?? null);

        return is_array($pages) ? implode(',', array_map('strval', $pages)) : '';
    }

    /**
     * `live_url`：v10 是 `清晰度名$地址#清晰度名$地址` 单列（`Live::
     * parseUrlList()` 的输入）；v11 拆成 `live_url` 多行（`quality`/`url`）。
     * `live_play_from`：v10 频道级协议（默认 `hls`），v11 落在每条线路的
     * `protocol` 上，取第一条线路的协议，无线路时同 v10 默认 `hls`。
     *
     * @param array<int, int> $ids
     *
     * @return array<int, string>
     */
    private function liveColumn(array $ids, string $part): array
    {
        $rows = Db::name('live_url')->whereIn('live_id', $ids)->order('live_id', 'asc')->order('sort', 'asc')->order('id', 'asc')->select()->toArray();

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(int) $row['live_id']][] = $row;
        }

        $out = [];
        foreach ($ids as $id) {
            $lines = $grouped[$id] ?? [];
            if ($part === 'from') {
                $protocol = $lines    === [] ? '' : (string) ($lines[0]['protocol'] ?? '');
                $out[$id] = $protocol === '' ? 'hls' : $protocol;

                continue;
            }
            $out[$id] = implode('#', array_map(
                static fn (array $l): string => ((string) ($l['quality'] ?? '')) . '$' . (string) $l['url'],
                $lines,
            ));
        }

        return $out;
    }
}
