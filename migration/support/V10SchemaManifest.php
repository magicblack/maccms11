<?php

declare(strict_types=1);

namespace migration\support;

/**
 * ：迁移读取的 v10 表与列（表名不带前缀），供 `v10:precheck` 的缺表缺列检查。
 *
 * 取自 `tests/fixtures/v10/schema.sql`——夹具只建步骤会读的表，逐字段摘录 v10 master 的官方 schema，
 * 全部迁移用例都跑在它上面。`tests/Unit/Migration/V10SchemaManifestTest.php` 逐表逐列比对两者，
 * 给步骤加新表/新列（夹具随之更新）而没改这里，用例会红。
 *
 * 可选表（`OPTIONAL`）缺失不算错：读取它们的步骤在表不存在时按无数据处理。`content_lang` 是 v10
 * 2026-08-28 才加的（maccms10 `0056452a`，版本号仍是 2026.1000.4056），4056 发布包装出来的站点没有它；
 * 其余几张是只报告残留行数、不迁移的表；`annex` 只给 `upload_files` 取上传时间，读不到时按文件修改时间。
 * `admin_audit_log`在较早的 v10 里没有，缺失时 `admin_audit` 步骤按无数据结束。
 * `content_ai_annotation`同理，缺失时 `content_ai_annotation` 步骤按无数据结束。
 * `monitor_metric_min`/`monitor_metric_hour`同理，缺失时 `monitor_metric` 步骤跳过该表。
 * `monitor_alert_rule`/`monitor_alert_event`同理，缺失时 `monitor_alert` 步骤跳过。
 * `monitor_abnormal_access`是 v10 监控子系统的表，未装监控的 v10 没有，缺失时同名步骤按无数据结束。
 * 可选表存在时仍检查列。
 *
 * ：v10 两条安装路径建出来的表结构不一样。全新安装（`install.sql`）的 `share_log` 有 `share_day` 与按天唯一键、
 * `sign_milestone` 有名称/图标/说明三列；在线升级（`data/update/database.php:712,886`）只在表不存在时建表，且建的表没有这些列，
 * 表已存在也不补列。`OPTIONAL_COLUMNS` 里的列缺失不算错，读取它们的步骤按两种形态处理。
 */
final class V10SchemaManifest
{
    /** @var list<string> */
    public const OPTIONAL = ['admin_audit_log', 'annex', 'content_ai_annotation', 'content_lang', 'monitor_abnormal_access', 'monitor_alert_event', 'monitor_alert_rule', 'monitor_metric_hour', 'monitor_metric_min', 'monitor_state', 'tmpart', 'tmpmanga', 'vod_repeat', 'vod_search'];

    /** @var array<string, list<string>> */
    public const OPTIONAL_COLUMNS = [
        'share_log'      => ['share_day'],
        'sign_milestone' => ['milestone_name', 'milestone_icon', 'milestone_desc'],
    ];

    /** @var array<string, list<string>> */
    public const TABLES = [
        'admin'                 => ['admin_id', 'admin_name', 'admin_pwd', 'admin_random', 'admin_status', 'admin_auth', 'admin_login_time', 'admin_login_ip', 'admin_login_num', 'admin_last_login_time', 'admin_last_login_ip'],
        'group'                 => ['group_id', 'group_name', 'group_status', 'group_type', 'group_popedom', 'group_points_day', 'group_points_week', 'group_points_month', 'group_points_year', 'group_points_free', 'group_activity_points_day', 'group_activity_points_week', 'group_activity_points_month', 'group_activity_points_year', 'group_activity_start_time_day', 'group_activity_start_time_week', 'group_activity_start_time_month', 'group_activity_start_time_year', 'group_activity_end_time_day', 'group_activity_end_time_week', 'group_activity_end_time_month', 'group_activity_end_time_year'],
        'type'                  => ['type_id', 'type_name', 'type_en', 'type_sort', 'type_mid', 'type_pid', 'type_status', 'type_tpl', 'type_tpl_list', 'type_tpl_detail', 'type_tpl_play', 'type_tpl_down', 'type_key', 'type_des', 'type_title', 'type_union', 'type_extend', 'type_logo', 'type_pic', 'type_jumpurl'],
        'vod_audit_rule'        => ['rule_id', 'rule_name', 'rule_type', 'rule_pattern', 'rule_action', 'rule_remark', 'rule_status', 'rule_sort', 'rule_time_add', 'rule_time'],
        'vod'                   => ['vod_id', 'type_id', 'type_id_1', 'group_id', 'vod_name', 'vod_sub', 'vod_en', 'vod_status', 'vod_audit_remark', 'vod_letter', 'vod_color', 'vod_tag', 'vod_class', 'vod_pic', 'vod_pic_thumb', 'vod_pic_slide', 'vod_pic_original', 'vod_pic_screenshot', 'vod_actor', 'vod_director', 'vod_writer', 'vod_behind', 'vod_blurb', 'vod_remarks', 'vod_pubdate', 'vod_publish_time', 'vod_total', 'vod_serial', 'vod_tv', 'vod_weekday', 'vod_area', 'vod_lang', 'vod_year', 'vod_version', 'vod_state', 'vod_author', 'vod_jumpurl', 'vod_tpl', 'vod_tpl_play', 'vod_tpl_down', 'vod_isend', 'vod_lock', 'vod_level', 'vod_copyright', 'vod_points', 'vod_points_play', 'vod_points_down', 'vod_hits', 'vod_hits_day', 'vod_hits_week', 'vod_hits_month', 'vod_duration', 'vod_up', 'vod_down', 'vod_score', 'vod_score_all', 'vod_score_num', 'vod_time', 'vod_time_add', 'vod_time_hits', 'vod_time_make', 'vod_recycle_time', 'vod_trysee', 'vod_douban_id', 'vod_douban_score', 'vod_reurl', 'vod_rel_vod', 'vod_rel_art', 'vod_pwd', 'vod_pwd_url', 'vod_pwd_play', 'vod_pwd_play_url', 'vod_pwd_down', 'vod_pwd_down_url', 'vod_content', 'vod_play_from', 'vod_play_server', 'vod_play_note', 'vod_play_url', 'vod_down_from', 'vod_down_server', 'vod_down_note', 'vod_down_url', 'vod_plot', 'vod_plot_name', 'vod_plot_detail', 'vod_share_count'],
        'content_lang'          => ['id', 'content_type', 'content_id', 'lang_code', 'data', 'status', 'source', 'update_time'],
        'vod_play_fail'         => ['fail_id', 'vod_id', 'vod_sid', 'vod_nid', 'play_from', 'vod_name', 'fail_count', 'switch_count', 'first_fail_time', 'last_fail_time', 'last_fail_ip'],
        'vod_repeat'            => ['id1', 'name1'],
        'vod_search'            => ['search_key', 'search_word', 'search_field', 'search_hit_count', 'search_last_hit_time', 'search_update_time', 'search_result_count', 'search_result_ids'],
        'art'                   => ['art_id', 'type_id', 'type_id_1', 'group_id', 'art_name', 'art_sub', 'art_en', 'art_status', 'art_letter', 'art_color', 'art_from', 'art_author', 'art_tag', 'art_class', 'art_pic', 'art_pic_thumb', 'art_pic_slide', 'art_pic_screenshot', 'art_blurb', 'art_remarks', 'art_jumpurl', 'art_tpl', 'art_level', 'art_lock', 'art_points', 'art_points_detail', 'art_up', 'art_down', 'art_hits', 'art_hits_day', 'art_hits_week', 'art_hits_month', 'art_time', 'art_time_add', 'art_time_hits', 'art_time_make', 'art_recycle_time', 'art_score', 'art_score_all', 'art_score_num', 'art_rel_art', 'art_rel_vod', 'art_pwd', 'art_pwd_url', 'art_title', 'art_note', 'art_content'],
        'manga'                 => ['manga_id', 'type_id', 'type_id_1', 'group_id', 'manga_name', 'manga_sub', 'manga_en', 'manga_status', 'manga_letter', 'manga_color', 'manga_from', 'manga_author', 'manga_tag', 'manga_class', 'manga_pic', 'manga_pic_thumb', 'manga_pic_slide', 'manga_pic_screenshot', 'manga_blurb', 'manga_remarks', 'manga_jumpurl', 'manga_tpl', 'manga_level', 'manga_lock', 'manga_points', 'manga_points_detail', 'manga_up', 'manga_down', 'manga_hits', 'manga_hits_day', 'manga_hits_week', 'manga_hits_month', 'manga_time', 'manga_time_add', 'manga_time_hits', 'manga_time_make', 'manga_score', 'manga_score_all', 'manga_score_num', 'manga_rel_manga', 'manga_rel_vod', 'manga_pwd', 'manga_pwd_url', 'manga_content', 'manga_serial', 'manga_total', 'manga_chapter_from', 'manga_chapter_url', 'manga_last_update_time', 'manga_age_rating', 'manga_orientation', 'manga_is_vip', 'manga_copyright_info', 'manga_recycle_time'],
        'tmpart'                => ['id1', 'name1'],
        'tmpmanga'              => ['id1', 'name1'],
        'actor'                 => ['actor_id', 'type_id', 'type_id_1', 'actor_name', 'actor_en', 'actor_alias', 'actor_status', 'actor_lock', 'actor_letter', 'actor_sex', 'actor_color', 'actor_pic', 'actor_blurb', 'actor_remarks', 'actor_area', 'actor_height', 'actor_weight', 'actor_birthday', 'actor_birtharea', 'actor_blood', 'actor_starsign', 'actor_school', 'actor_works', 'actor_tag', 'actor_class', 'actor_level', 'actor_time', 'actor_time_add', 'actor_time_hits', 'actor_time_make', 'actor_hits', 'actor_hits_day', 'actor_hits_week', 'actor_hits_month', 'actor_score', 'actor_score_all', 'actor_score_num', 'actor_up', 'actor_down', 'actor_tpl', 'actor_jumpurl', 'actor_content'],
        'role'                  => ['role_id', 'role_rid', 'role_name', 'role_en', 'role_status', 'role_lock', 'role_letter', 'role_color', 'role_actor', 'role_remarks', 'role_pic', 'role_sort', 'role_level', 'role_time', 'role_time_add', 'role_time_hits', 'role_time_make', 'role_hits', 'role_hits_day', 'role_hits_week', 'role_hits_month', 'role_score', 'role_score_all', 'role_score_num', 'role_up', 'role_down', 'role_tpl', 'role_jumpurl', 'role_content'],
        'topic'                 => ['topic_id', 'topic_name', 'topic_en', 'topic_sub', 'topic_status', 'topic_sort', 'topic_letter', 'topic_color', 'topic_tpl', 'topic_type', 'topic_pic', 'topic_pic_thumb', 'topic_pic_slide', 'topic_key', 'topic_des', 'topic_title', 'topic_blurb', 'topic_remarks', 'topic_level', 'topic_up', 'topic_down', 'topic_score', 'topic_score_all', 'topic_score_num', 'topic_hits', 'topic_hits_day', 'topic_hits_week', 'topic_hits_month', 'topic_time', 'topic_time_add', 'topic_time_hits', 'topic_time_make', 'topic_tag', 'topic_rel_vod', 'topic_rel_art', 'topic_content', 'topic_extend'],
        'website'               => ['website_id', 'type_id', 'type_id_1', 'website_name', 'website_sub', 'website_en', 'website_status', 'website_letter', 'website_color', 'website_lock', 'website_sort', 'website_jumpurl', 'website_pic', 'website_pic_screenshot', 'website_logo', 'website_area', 'website_lang', 'website_level', 'website_time', 'website_time_add', 'website_time_hits', 'website_time_make', 'website_time_referer', 'website_hits', 'website_hits_day', 'website_hits_week', 'website_hits_month', 'website_score', 'website_score_all', 'website_score_num', 'website_up', 'website_down', 'website_referer', 'website_referer_day', 'website_referer_week', 'website_referer_month', 'website_tag', 'website_class', 'website_remarks', 'website_tpl', 'website_blurb', 'website_content'],
        'live'                  => ['live_id', 'cate_id', 'live_name', 'live_sub', 'live_en', 'live_pic', 'live_url', 'live_play_from', 'live_status', 'live_lock', 'live_sort', 'live_level', 'live_hits', 'live_hits_day', 'live_hits_week', 'live_hits_month', 'live_time_add', 'live_time', 'live_time_hits', 'live_blurb', 'live_content'],
        'live_category'         => ['cate_id', 'cate_name', 'cate_en', 'cate_pic', 'cate_sort', 'cate_status', 'cate_time_add', 'cate_time'],
        'user'                  => ['user_id', 'group_id', 'user_name', 'user_pwd', 'user_nick_name', 'user_qq', 'user_email', 'user_phone', 'user_status', 'user_portrait', 'user_portrait_thumb', 'user_openid_qq', 'user_openid_weixin', 'user_question', 'user_answer', 'user_points', 'user_points_froze', 'user_down_quota', 'user_reg_time', 'user_reg_ip', 'user_login_time', 'user_login_ip', 'user_last_login_time', 'user_last_login_ip', 'user_login_num', 'user_extend', 'user_random', 'user_end_time', 'user_pid', 'user_pid_2', 'user_pid_3', 'user_invite_code', 'user_invite_count', 'user_invite_reward_time', 'user_invite_reward_level'],
        'ulog'                  => ['ulog_id', 'user_id', 'ulog_mid', 'ulog_type', 'ulog_rid', 'ulog_sid', 'ulog_nid', 'ulog_points', 'ulog_point', 'ulog_duration', 'ulog_time', 'ulog_touch'],
        'link'                  => ['link_id', 'link_type', 'link_name', 'link_sort', 'link_add_time', 'link_time', 'link_url', 'link_logo'],
        'plog'                  => ['plog_id', 'user_id', 'user_id_1', 'plog_type', 'plog_points', 'plog_time', 'plog_remarks'],
        'visit'                 => ['visit_id', 'user_id', 'visit_ip', 'visit_ly', 'visit_time'],
        'card'                  => ['card_id', 'card_no', 'card_pwd', 'card_money', 'card_points', 'card_use_status', 'card_sale_status', 'user_id', 'card_add_time', 'card_use_time'],
        'cash'                  => ['cash_id', 'user_id', 'cash_status', 'cash_points', 'cash_money', 'cash_bank_name', 'cash_bank_no', 'cash_payee_name', 'cash_time', 'cash_time_audit'],
        'mall_goods'            => ['mall_goods_id', 'mall_goods_name', 'mall_goods_type', 'mall_goods_points', 'mall_goods_stock', 'mall_goods_status', 'mall_goods_sort', 'mall_goods_ext', 'mall_goods_time_add', 'mall_goods_time'],
        'mall_order'            => ['mall_order_id', 'user_id', 'mall_goods_id', 'mall_goods_name', 'mall_goods_type', 'mall_order_points', 'mall_order_quantity', 'mall_order_status', 'mall_order_snapshot', 'mall_order_delivery', 'mall_order_remarks', 'mall_order_time', 'mall_order_complete_time'],
        'coupon'                => ['coupon_id', 'coupon_name', 'coupon_type', 'coupon_value', 'coupon_min_price', 'coupon_scene', 'coupon_target', 'coupon_total', 'coupon_received', 'coupon_used', 'coupon_per_user', 'coupon_start_time', 'coupon_end_time', 'coupon_status', 'coupon_time'],
        'coupon_user'           => ['coupon_user_id', 'coupon_id', 'user_id', 'coupon_user_status', 'coupon_user_time', 'coupon_user_use_time', 'order_id', 'order_code'],
        'seckill'               => ['seckill_id', 'seckill_name', 'seckill_target_type', 'seckill_target_id', 'seckill_target_long', 'seckill_origin_points', 'seckill_price_points', 'seckill_total', 'seckill_sold', 'seckill_per_user', 'seckill_start_time', 'seckill_end_time', 'seckill_status', 'seckill_time'],
        'seckill_user'          => ['seckill_user_id', 'seckill_id', 'user_id', 'order_code', 'seckill_user_time'],
        'order'                 => ['order_id', 'user_id', 'order_status', 'order_code', 'order_price', 'order_time', 'order_points', 'order_pay_type', 'order_pay_time', 'order_remarks'],
        'comment'               => ['comment_id', 'comment_mid', 'comment_rid', 'comment_pid', 'user_id', 'comment_status', 'comment_name', 'comment_ip', 'comment_time', 'comment_content', 'comment_up', 'comment_down', 'comment_reply', 'comment_report'],
        'gbook'                 => ['gbook_id', 'gbook_rid', 'user_id', 'gbook_status', 'gbook_name', 'gbook_ip', 'gbook_time', 'gbook_reply_time', 'gbook_content', 'gbook_reply'],
        'danmaku'               => ['danmaku_id', 'vod_id', 'vod_sid', 'vod_nid', 'user_id', 'user_name', 'danmaku_time', 'danmaku_type', 'danmaku_color', 'danmaku_text', 'danmaku_ip', 'danmaku_send_time', 'danmaku_status', 'danmaku_report'],
        'share_log'             => ['share_id', 'user_id', 'share_mid', 'share_rid', 'share_platform', 'share_ip', 'share_day', 'share_time'],
        'notify'                => ['notify_id', 'user_id', 'notify_type', 'notify_title', 'notify_content', 'notify_read', 'notify_time', 'notify_link'],
        'notify_read'           => ['user_id', 'notify_id', 'read_time'],
        'user_follow'           => ['follow_id', 'user_id', 'follow_uid', 'follow_status', 'follow_mutual', 'follow_time'],
        'user_pm'               => ['pm_id', 'from_uid', 'to_uid', 'pm_content', 'pm_ip', 'pm_time', 'pm_read', 'pm_status'],
        'task'                  => ['task_id', 'task_name', 'task_type', 'task_action', 'task_icon', 'task_desc', 'task_points', 'task_target', 'task_sort', 'task_status', 'task_time_add', 'task_time'],
        'task_log'              => ['log_id', 'user_id', 'task_id', 'task_action', 'log_progress', 'log_status', 'log_points', 'log_date', 'log_time', 'log_claim_time'],
        'sign_log'              => ['sign_id', 'user_id', 'sign_date', 'sign_time', 'sign_points', 'sign_serial_days'],
        'sign_milestone'        => ['milestone_id', 'milestone_name', 'milestone_days', 'milestone_points', 'milestone_icon', 'milestone_desc', 'milestone_sort', 'milestone_status', 'milestone_time_add', 'milestone_time'],
        'sign_milestone_log'    => ['log_id', 'user_id', 'milestone_id', 'milestone_days', 'log_points', 'log_time'],
        'dynamics'              => ['dynamics_id', 'user_id', 'dynamics_type', 'dyn_mid', 'dyn_rid', 'dyn_pid', 'dyn_text', 'dyn_extra', 'dyn_time'],
        'user_access_log'       => ['log_id', 'user_id', 'user_name', 'log_action', 'log_mid', 'log_rid', 'log_ip', 'log_ip_long', 'log_ua', 'log_ua_hash', 'log_device', 'log_os', 'log_browser', 'log_path', 'log_anonymized', 'log_time'],
        'search_query_log'      => ['log_id', 'user_id', 'mid', 'keyword', 'log_time'],
        'monitor_state'         => ['state_key', 'state_num', 'state_val', 'updated_at'],
        'collect'               => ['collect_id', 'collect_name', 'collect_url', 'collect_type', 'collect_mid', 'collect_appid', 'collect_appkey', 'collect_param', 'collect_filter', 'collect_filter_from', 'collect_filter_year', 'collect_opt', 'collect_sync_pic_opt'],
        'cj_node'               => ['nodeid', 'name', 'lastdate', 'sourcecharset', 'sourcetype', 'urlpage', 'pagesize_start', 'pagesize_end', 'page_base', 'par_num', 'url_contain', 'url_except', 'url_start', 'url_end', 'title_rule', 'title_html_rule', 'type_rule', 'type_html_rule', 'content_rule', 'content_html_rule', 'content_page_start', 'content_page_end', 'content_page_rule', 'content_page', 'content_nextpage', 'down_attachment', 'watermark', 'coll_order', 'customize_config', 'program_config', 'mid'],
        'cj_content'            => ['id', 'nodeid', 'status', 'url', 'title', 'data'],
        'cj_history'            => ['md5'],
        'seo_ai_result'         => ['seo_id', 'seo_mid', 'seo_obj_id', 'seo_obj_uuid', 'seo_title', 'seo_keywords', 'seo_description', 'seo_provider', 'seo_model', 'seo_source_hash', 'seo_error', 'seo_status', 'seo_time_add', 'seo_time_update'],
        'chatroom'              => ['chat_id', 'vod_id', 'user_id', 'user_name', 'chat_content', 'chat_ip', 'chat_time', 'chat_status', 'chat_report'],
        'msg'                   => ['msg_id', 'user_id', 'msg_type', 'msg_status', 'msg_to', 'msg_code', 'msg_content', 'msg_time'],
        'push_subscription'     => ['subscription_id', 'user_id', 'endpoint', 'p256dh', 'auth', 'user_agent', 'create_time', 'update_time'],
        'push_queue'            => ['queue_id', 'title', 'body', 'url', 'icon', 'sent', 'failed', 'last_id', 'status', 'create_time', 'update_time'],
        'annex'                 => ['annex_id', 'annex_time', 'annex_file', 'annex_size', 'annex_type'],
        'admin_audit_log'       => ['audit_id', 'admin_id', 'admin_name', 'audit_time', 'audit_ip', 'audit_method', 'audit_route', 'audit_uri', 'audit_http_code', 'audit_payload'],
        'content_ai_annotation' => ['id', 'mid', 'content_id', 'ai_tags', 'ai_summary', 'ai_type_id', 'ai_confidence', 'source_hash', 'status', 'provider', 'model', 'error_msg', 'time_add', 'time_update'],
        'monitor_metric_min'    => ['metric_key', 'stat_min', 'metric_type', 'metric_value', 'updated_at'],
        'monitor_metric_hour'   => ['metric_key', 'stat_hour', 'metric_type', 'val_avg', 'val_max', 'val_min', 'val_sum', 'sample_cnt', 'updated_at'],
        'monitor_alert_rule'    => ['rule_id', 'rule_name', 'rule_status', 'rule_source', 'rule_metric', 'rule_agg', 'rule_window_min', 'rule_op', 'rule_threshold', 'rule_for_min', 'rule_severity', 'rule_silence_min', 'rule_recover_min', 'rule_channels', 'rule_detect_mode', 'rule_detect_param', 'rule_time_add', 'rule_time'],
        'monitor_alert_event'   => ['event_id', 'rule_id', 'rule_name', 'event_metric', 'event_severity', 'event_status', 'event_value', 'event_baseline', 'event_threshold', 'event_summary', 'event_fingerprint', 'event_start_ts', 'event_last_ts', 'event_end_ts', 'event_notify_ts', 'event_notify_cnt', 'event_notify_result'],

        // ：v10 监控子系统的表（可选）
        'monitor_abnormal_access' => ['access_id', 'access_ip', 'stat_min', 'hit_cnt', 'err4_cnt', 'err5_cnt', 'scan_cnt', 'bad_ua_cnt', 'blocked_cnt', 'risk_score', 'access_level', 'last_ua', 'last_path', 'updated_at'],
    ];
}
