<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 主题呈现层配置（阶段 19 任务包 P1-8「主题呈现层配置」，对齐总表 P1-8，
 * 设计  §1.9/§3.7、
 * 「验收方决定」第 1 条：「主题呈现配置存储：采用新表 JSON 列」）。
 *
 * v10 `application/extra/mctheme.php`（根键 `theme`）29 个分组的 1:1
 * 映射，逐组一列：真正嵌套/数组形态的分组落 `json` 列（`*_json`），本身
 * 就是单一标量的分组落普通标量列（`lazy`/`head_text`/`foot_text`/
 * `contact_url`/`vod_hnum`/`show_filter`/`playlink_btn`/`gbook_title`/
 * `user_title`），读写时在 `app\common\service\ThemeDisplayConfigService`
 * 按 v10 原始分组形状（如 `head` => `{"text": "..."}`）包装/解包，不改变
 * 对外契约的嵌套形状。
 *
 * 单例表：全站只有一行，`id` 恒为 1（与站长是否多站无关——验收方决定
 * 第 2 条「主题呈现配置跟随模板包，不按站点覆盖，与 v10 `mctheme.php`
 * 按模板存放一致」）。首次写入前查询不到行时，
 * `ThemeDisplayConfigService::get()` 返回代码默认值（不落库），与
 * `ConfigService` 「默认值 ⊕ 库里已存值」同一处置口径；首次 `update()`
 * 时用 `INSERT ... ON DUPLICATE KEY UPDATE`（`id=1` 主键）原子建行，不
 * 需要 `ConfigService::update()` 那套多行并发下的 `SELECT ... FOR UPDATE`
 * + 死锁重试（本表全程只有一行，不存在多行并发插入不同 `scope`/`name`
 * 组合触发 InnoDB 间隙锁冲突的场景）。
 *
 * 首页分类图标（`home_types_json`，对应 v10 `type.hom`）、专题引用
 * （`topic_json.cells`）、演员分类引用（`actor_json.ids`）、排行榜分类
 * 引用（`rank_json.hid`/`rank_json.id`）、导航分类引用（`nav_json.id`）、
 * 全部菜单/底部导航（`allmenu_json`/`bnav_json`）、列表页封面比例
 * （`list_cover_json.vod`）：v10 全部硬编码具体分类 ID（1/2/4/35 等，
 * 该 v10 安装自己的分类），v11 **不照抄这些魔法数字**——默认值一律为
 * 空（空数组/空字符串），字段形状改为引用真实存在的 `type.id`/
 * `topic.id`，由站长按自己站点的实际分类/专题配置，写入时校验
 * 引用存在（见 Service 类文档）。
 *
 * 图片/Logo 类字段（`logo_json` 各键、`app_dl_json` 的 `applogo*`、
 * `allmenu_json`/`bnav_json` 的 `icon*`）本次只存 URL 字符串，不接入
 * 附件台账——对齐总表另有「站点图片资产」包（P1-7）处理"裸字符串路径
 * 接入 annex 台账"这个问题，本包与其的衔接方式见设计文档「范围外」
 * 一节：P1-7 落地后，这些字段可以在不改表结构的前提下把字符串值换成
 * P1-7 签发的公开 URL，字段类型不变（仍是字符串），因此本表结构不需要
 * 为此预留任何过渡列。
 *
 * 可逆、幂等：`change()` 由 Phinx 自动生成对称的 down（删表）。
 */
final class CreateThemeDisplayConfigTable extends Migrator
{
    public function change(): void
    {
        $this->table('theme_display_config', [
            'id'          => false,
            'primary_key' => 'id',
            'engine'      => 'InnoDB',
            'collation'   => 'utf8mb4_0900_ai_ci',
            'comment'     => '主题呈现层配置（阶段 19 P1-8，v10 application/extra/mctheme.php 单例）',
        ])
            ->addColumn('id', 'integer', ['signed' => false, 'null' => false, 'comment' => '恒为 1，全站单例行'])
            ->addColumn('logo_json', 'json', ['null' => true, 'default' => null, 'comment' => '首页 Logo：黑/白 Lottie 动画、页脚 Logo、favicon、iOS 收藏图标（对应 v10 theme.logo）'])
            ->addColumn('lazy', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '图片懒加载占位图 URL（对应 v10 theme.lazy）'])
            ->addColumn('head_text', 'text', ['null' => true, 'comment' => '页头自定义文本片段（对应 v10 theme.head.text）'])
            ->addColumn('foot_text', 'text', ['null' => true, 'comment' => '页脚自定义文本片段（对应 v10 theme.foot.text）'])
            ->addColumn('contact_url', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '联系方式外链（对应 v10 theme.contact.url）'])
            ->addColumn('site_card_json', 'json', ['null' => true, 'default' => null, 'comment' => 'App 下载卡片安卓/iOS 链接（对应 v10 theme.site_card）'])
            ->addColumn('app_dl_json', 'json', ['null' => true, 'default' => null, 'comment' => 'App 下载引导条（对应 v10 theme.app_dl）'])
            ->addColumn('home_types_json', 'json', ['null' => true, 'default' => null, 'comment' => '首页分类图标（对应 v10 theme.type.hom，字段改引用真实 type.id）'])
            ->addColumn('vod_hnum', 'smallinteger', ['signed' => false, 'null' => false, 'default' => 6, 'comment' => '首页影片区块数量（对应 v10 theme.vod.hnum）'])
            ->addColumn('hotvod_json', 'json', ['null' => true, 'default' => null, 'comment' => '热门推荐区块（对应 v10 theme.hotvod）'])
            ->addColumn('manga_json', 'json', ['null' => true, 'default' => null, 'comment' => '首页漫画区块（对应 v10 theme.manga）'])
            ->addColumn('art_json', 'json', ['null' => true, 'default' => null, 'comment' => '首页文章区块（对应 v10 theme.art）'])
            ->addColumn('topic_json', 'json', ['null' => true, 'default' => null, 'comment' => '首页专题卡片（对应 v10 theme.topic，字段改引用真实 topic.id）'])
            ->addColumn('actor_json', 'json', ['null' => true, 'default' => null, 'comment' => '首页明星区（对应 v10 theme.actor）'])
            ->addColumn('rank_json', 'json', ['null' => true, 'default' => null, 'comment' => '排行榜模块（对应 v10 theme.rank）'])
            ->addColumn('links_json', 'json', ['null' => true, 'default' => null, 'comment' => '友情链接展示（对应 v10 theme.links）'])
            ->addColumn('banner_json', 'json', ['null' => true, 'default' => null, 'comment' => '首页 Banner 样式（对应 v10 theme.banner）'])
            ->addColumn('theme_play_json', 'json', ['null' => true, 'default' => null, 'comment' => '播放页外观 height/notice（对应 v10 theme.play，与 ConfigService play scope 无关，见类文档）'])
            ->addColumn('show_filter', 'string', ['limit' => 50, 'null' => false, 'default' => 'a|b|c|d|e', 'comment' => '分类筛选字母过滤规则（对应 v10 theme.show.filter）'])
            ->addColumn('playlink_btn', 'boolean', ['null' => false, 'default' => false, 'comment' => '播放线路跳转开关（对应 v10 theme.playlink.btn）'])
            ->addColumn('nav_json', 'json', ['null' => true, 'default' => null, 'comment' => '顶部导航（对应 v10 theme.nav）'])
            ->addColumn('allmenu_json', 'json', ['null' => true, 'default' => null, 'comment' => '全部分类菜单（对应 v10 theme.allmenu）'])
            ->addColumn('bnav_json', 'json', ['null' => true, 'default' => null, 'comment' => '底部导航（对应 v10 theme.bnav）'])
            ->addColumn('list_cover_json', 'json', ['null' => true, 'default' => null, 'comment' => '列表页封面比例（对应 v10 theme.list_cover）'])
            ->addColumn('color_json', 'json', ['null' => true, 'default' => null, 'comment' => '配色模式（对应 v10 theme.color）'])
            ->addColumn('gbook_title', 'string', ['limit' => 100, 'null' => false, 'default' => '留言', 'comment' => '留言板页面标题（对应 v10 theme.gbook.title）'])
            ->addColumn('user_title', 'string', ['limit' => 100, 'null' => false, 'default' => '会员', 'comment' => '会员中心页面标题（对应 v10 theme.user.title）'])
            ->addColumn('seos_json', 'json', ['null' => true, 'default' => null, 'comment' => '各页面类型 SEO 标题/关键词/描述（对应 v10 theme.seos）'])
            ->addColumn('ads_json', 'json', ['null' => true, 'default' => null, 'comment' => '广告位开关+内容（对应 v10 theme.ads）'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '创建时间'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最后更新时间'])
            ->create();
    }
}
