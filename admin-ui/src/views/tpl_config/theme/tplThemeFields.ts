import type { ConfigField, ConfigSectionDef } from '@/composables/useConfigFieldHelpers'
import { useI18n } from '@/hooks/useI18n'

/**
 * 本页所有文案（tab 标题 / 字段 label / 选项 label / tip）走语包取词。
 *
 * 口径：常量不做模块顶层求值 —— 顶层求值会把译文冻结在首次 import 时的语言上，
 * 切换语言后不刷新。故统一暴露为函数，由组件在 computed 里调用，取词发生在渲染期。
 * 见 src/views/dashboard/welcome/index.vue 的同款处理。
 */

export const TPL_THEME_TAB_KEYS = ['basic', 'home', 'nav', 'other', 'page', 'seo', 'ads'] as const

export type TplThemeTabKey = (typeof TPL_THEME_TAB_KEYS)[number]

export function tplThemeTabs(): { key: TplThemeTabKey; label: string }[] {
  const { t } = useI18n()
  return [
    { key: 'basic', label: t('views.tpl_config.theme.primaryTabs.basic') },
    { key: 'home', label: t('views.tpl_config.theme.primaryTabs.home') },
    { key: 'nav', label: t('views.tpl_config.theme.primaryTabs.nav') },
    { key: 'other', label: t('views.tpl_config.theme.primaryTabs.other') },
    { key: 'page', label: t('views.tpl_config.theme.primaryTabs.page') },
    { key: 'seo', label: t('views.tpl_config.theme.primaryTabs.seo') },
    { key: 'ads', label: t('views.tpl_config.theme.primaryTabs.ads') },
  ]
}

function yesNoOptions(): ConfigField['options'] {
  const { t } = useI18n()
  return [
    { label: t('views.tpl_config.theme.options.off'), value: '0' },
    { label: t('views.tpl_config.theme.options.on'), value: '1' },
  ]
}

function bannerStyleOptions(): ConfigField['options'] {
  const { t } = useI18n()
  return [
    { label: t('views.tpl_config.theme.options.style1'), value: '1' },
    { label: t('views.tpl_config.theme.options.style2'), value: '2' },
    { label: t('views.tpl_config.theme.options.style3'), value: '3' },
    { label: t('views.tpl_config.theme.options.style4'), value: '4' },
  ]
}


/** 条数下拉：数值是逻辑值（提交给后端），展示文案为「{n} 条」，语言各异 */
function numOptions(values: string[]): ConfigField['options'] {
  const { t } = useI18n()
  return values.map((value) => ({ label: t('views.tpl_config.theme.options.nItems', { n: value }), value }))
}

/** 主题图：单行路径框，无清空叉（避免 affix 撑高）；预览靠左侧缩略图 */
function themeImageField(key: string, name: string, label: string, tipKey?: string): ConfigField {
  const { t } = useI18n()
  return {
    key,
    name,
    label,
    type: 'upload',
    uploadPathAllowClear: false,
    uploadPathHoverPreview: false,
    ...(tipKey ? { tip: t(`views.tpl_config.theme.tips.${tipKey}`) } : {}),
  }
}

export function tplThemeFields(tab: TplThemeTabKey): ConfigField[] {
  const { t } = useI18n()
  const L = (key: string) => t(`views.tpl_config.theme.fields.${key}`)

  const basic: ConfigField[] = [
    themeImageField('logo.bpic', 'theme[logo][bpic]', L('logoDarkHead'), 'logoDarkHead'),
    themeImageField('logo.wpic', 'theme[logo][wpic]', L('logoLightHead'), 'logoLightHead'),
    themeImageField('logo.foot_bpic', 'theme[logo][foot_bpic]', L('logoDarkFoot'), 'logoDarkFoot'),
    themeImageField('logo.foot_wpic', 'theme[logo][foot_wpic]', L('logoLightFoot'), 'logoLightFoot'),
    themeImageField('logo.icon', 'theme[logo][icon]', L('logoIcon'), 'logoIcon'),
    themeImageField('logo.webapp', 'theme[logo][webapp]', L('logoWebapp'), 'logoWebapp'),
    themeImageField('lazy', 'theme[lazy]', L('lazyPlaceholder'), 'lazyPlaceholder'),
    {
      key: 'head.text',
      name: 'theme[head][text]',
      label: L('headText'),
      type: 'textarea',
      rows: 4,
      tip: t('views.tpl_config.theme.tips.headText'),
    },
    {
      key: 'foot.text',
      name: 'theme[foot][text]',
      label: L('footText'),
      type: 'textarea',
      rows: 4,
      tip: t('views.tpl_config.theme.tips.footText'),
    },
    {
      key: 'contact.url',
      name: 'theme[contact][url]',
      label: L('contactUrl'),
      type: 'input',
      tip: t('views.tpl_config.theme.tips.contactUrl'),
      placeholder: 'https://',
    },
    {
      key: 'site_card.apk_android_url',
      name: 'theme[site_card][apk_android_url]',
      label: L('apkAndroid'),
      type: 'input',
      tip: t('views.tpl_config.theme.tips.apkAndroidUrl'),
      placeholder: 'https://',
    },
    {
      key: 'site_card.apk_ios_url',
      name: 'theme[site_card][apk_ios_url]',
      label: L('apkIos'),
      type: 'input',
      tip: t('views.tpl_config.theme.tips.apkIosUrl'),
      placeholder: 'https://',
    },
    {
      key: 'app_dl.title',
      name: 'theme[app_dl][title]',
      label: L('appDlTitle'),
      type: 'input',
      tip: t('views.tpl_config.theme.tips.appDlTitle'),
    },
    {
      key: 'app_dl.subtitle',
      name: 'theme[app_dl][subtitle]',
      label: L('appDlSubtitle'),
      type: 'input',
      tip: t('views.tpl_config.theme.tips.appDlSubtitle'),
    },
    {
      key: 'app_dl.btn',
      name: 'theme[app_dl][btn]',
      label: L('appDlBtn'),
      type: 'input',
      tip: t('views.tpl_config.theme.tips.appDlBtn'),
    },
  ]

  const home: ConfigField[] = [
    {
      key: 'vod.hnum',
      name: 'theme[vod][hnum]',
      label: L('vodHomeNum'),
      type: 'select',
      options: numOptions(['6', '12', '18', '24']),
      tip: t('views.tpl_config.theme.tips.vodHomeNum'),
    },
    {
      key: 'hotvod.btn',
      name: 'theme[hotvod][btn]',
      label: L('hotvodBtn'),
      type: 'radio',
      options: yesNoOptions(),
      tip: t('views.tpl_config.theme.tips.hotvodBtn'),
    },
    {
      key: 'hotvod.title',
      name: 'theme[hotvod][title]',
      label: L('hotvodTitle'),
      type: 'input',
      tip: t('views.tpl_config.theme.tips.hotvodTitle'),
    },
    {
      key: 'manga.hbtn',
      name: 'theme[manga][hbtn]',
      label: L('mangaHomeBtn'),
      type: 'radio',
      options: yesNoOptions(),
      tip: t('views.tpl_config.theme.tips.mangaHomeBtn'),
    },
    {
      key: 'manga.htitle',
      name: 'theme[manga][htitle]',
      label: L('mangaHomeTitle'),
      type: 'input',
      tip: t('views.tpl_config.theme.tips.mangaHomeTitle'),
    },
    {
      key: 'manga.hnum',
      name: 'theme[manga][hnum]',
      label: L('mangaHomeNum'),
      type: 'select',
      options: numOptions(['6', '12']),
      tip: t('views.tpl_config.theme.tips.mangaHomeNum'),
    },
    {
      key: 'art.hbtn',
      name: 'theme[art][hbtn]',
      label: L('artHomeBtn'),
      type: 'radio',
      options: yesNoOptions(),
      tip: t('views.tpl_config.theme.tips.artHomeBtn'),
    },
    {
      key: 'art.htitle',
      name: 'theme[art][htitle]',
      label: L('artHomeTitle'),
      type: 'input',
      tip: t('views.tpl_config.theme.tips.artHomeTitle'),
    },
    // ：首页直播区（v10 默认模板读 theme.live，v10 后台没有这三项）
    {
      key: 'live.hbtn',
      name: 'theme[live][hbtn]',
      label: L('liveHomeBtn'),
      type: 'radio',
      options: yesNoOptions(),
      tip: t('views.tpl_config.theme.tips.liveHomeBtn'),
    },
    {
      key: 'live.htitle',
      name: 'theme[live][htitle]',
      label: L('liveHomeTitle'),
      type: 'input',
      tip: t('views.tpl_config.theme.tips.liveHomeTitle'),
    },
    {
      key: 'live.hnum',
      name: 'theme[live][hnum]',
      label: L('liveHomeNum'),
      type: 'select',
      options: numOptions(['6', '12']),
      tip: t('views.tpl_config.theme.tips.liveHomeNum'),
    },
    {
      key: 'topic.hbtn',
      name: 'theme[topic][hbtn]',
      label: L('topicHomeBtn'),
      type: 'radio',
      options: yesNoOptions(),
      tip: t('views.tpl_config.theme.tips.topicHomeBtn'),
    },
    {
      key: 'actor.hbtn',
      name: 'theme[actor][hbtn]',
      label: L('actorHomeBtn'),
      type: 'radio',
      options: yesNoOptions(),
      tip: t('views.tpl_config.theme.tips.actorHomeBtn'),
    },
    {
      key: 'actor.htitle',
      name: 'theme[actor][htitle]',
      label: L('actorHomeTitle'),
      type: 'input',
      tip: t('views.tpl_config.theme.tips.actorHomeTitle'),
    },
    {
      key: 'actor.id',
      name: 'theme[actor][id]',
      label: L('actorTypeIds'),
      type: 'type-ids',
      // 后端 validateActor 只校验 type.id 存在；演员模块分类是 mid=8。前台首页明星区尚无消费方，见 PR 评论
      typeMid: 8,
      tip: t('views.tpl_config.theme.tips.actorTypeIds'),
    },
    {
      key: 'rank.hbtn',
      name: 'theme[rank][hbtn]',
      label: L('rankHomeBtn'),
      type: 'radio',
      options: yesNoOptions(),
      tip: t('views.tpl_config.theme.tips.rankHomeBtn'),
    },
    {
      key: 'rank.htitle',
      name: 'theme[rank][htitle]',
      label: L('rankHomeTitle'),
      type: 'input',
      tip: t('views.tpl_config.theme.tips.rankHomeTitle'),
    },
    {
      key: 'rank.hby',
      name: 'theme[rank][hby]',
      label: L('rankHomeBy'),
      type: 'select',
      options: [
        { label: t('views.tpl_config.theme.options.rankAll'), value: 'all' },
        { label: t('views.tpl_config.theme.options.rankDay'), value: 'day' },
        { label: t('views.tpl_config.theme.options.rankWeek'), value: 'week' },
        { label: t('views.tpl_config.theme.options.rankMonth'), value: 'month' },
        { label: t('views.tpl_config.theme.options.rankYear'), value: 'year' },
      ],
      tip: t('views.tpl_config.theme.tips.rankHomeBy'),
    },
    {
      key: 'rank.hid',
      name: 'theme[rank][hid]',
      label: L('rankHomeTypeIds'),
      type: 'type-ids',
      // LabelPageService::rank() 只认 mid=1 的分类；hid/id 允许整串 parent（取默认顶级分类）
      typeMid: 1,
      typeSentinels: ['parent'],
      tip: t('views.tpl_config.theme.tips.rankHomeTypeIds'),
    },
    {
      key: 'rank.btn',
      name: 'theme[rank][btn]',
      label: L('rankPageBtn'),
      type: 'radio',
      options: yesNoOptions(),
      tip: t('views.tpl_config.theme.tips.rankPageBtn'),
    },
    {
      key: 'rank.title',
      name: 'theme[rank][title]',
      label: L('rankPageTitle'),
      type: 'input',
      tip: t('views.tpl_config.theme.tips.rankPageTitle'),
    },
    {
      key: 'rank.num',
      name: 'theme[rank][num]',
      label: L('rankPageNum'),
      type: 'select',
      options: numOptions(['5', '10', '15', '20', '30']),
      tip: t('views.tpl_config.theme.tips.rankPageNum'),
    },
    {
      key: 'rank.id',
      name: 'theme[rank][id]',
      label: L('rankPageTypeIds'),
      type: 'type-ids',
      typeMid: 1,
      typeSentinels: ['parent'],
      tip: t('views.tpl_config.theme.tips.rankPageTypeIds'),
    },
    {
      key: 'links.btn',
      name: 'theme[links][btn]',
      label: L('linksBtn'),
      type: 'radio',
      options: yesNoOptions(),
      tip: t('views.tpl_config.theme.tips.linksBtn'),
    },
    {
      key: 'links.title',
      name: 'theme[links][title]',
      label: L('linksTitle'),
      type: 'input',
      tip: t('views.tpl_config.theme.tips.linksTitle'),
    },
    {
      key: 'links.num',
      name: 'theme[links][num]',
      label: L('linksNum'),
      type: 'select',
      options: numOptions(['10', '20', '30', '50']),
      tip: t('views.tpl_config.theme.tips.linksNum'),
    },
    {
      key: 'banner.btn',
      name: 'theme[banner][btn]',
      label: t('views.tpl_config.theme.v10Ads.bannerBtn'),
      type: 'radio',
      options: yesNoOptions(),
      tip: t('views.tpl_config.theme.v10Ads.adModuleTip'),
      testid: 'tpl-banner-btn',
    },
    {
      key: 'banner.ms',
      name: 'theme[banner][ms]',
      label: t('views.tpl_config.theme.v10Ads.bannerMs'),
      type: 'radio',
      options: [
        { label: t('views.tpl_config.theme.v10Ads.bannerMsSmall'), value: 'small' },
        { label: t('views.tpl_config.theme.v10Ads.bannerMsBig'), value: 'big' },
      ],
      tip: t('views.tpl_config.theme.v10Ads.bannerMsTip'),
    },
    {
      key: 'banner.smbg',
      name: 'theme[banner][smbg]',
      label: t('views.tpl_config.theme.v10Ads.bannerSmbg'),
      type: 'radio',
      options: yesNoOptions(),
    },
    {
      key: 'banner.bgstyle',
      name: 'theme[banner][bgstyle]',
      label: t('views.tpl_config.theme.v10Ads.bannerSmbg'),
      type: 'input',
      placeholder: t('views.tpl_config.theme.v10Ads.bannerBgstyleTip'),
      tip: t('views.tpl_config.theme.v10Ads.bannerBgstyleTip'),
    },
    {
      key: 'banner.style_pc',
      name: 'theme[banner][style_pc]',
      label: L('bannerStylePc'),
      type: 'select',
      options: bannerStyleOptions(),
      tip: t('views.tpl_config.theme.tips.bannerStylePc'),
    },
    {
      key: 'banner.style_h5',
      name: 'theme[banner][style_h5]',
      label: L('bannerStyleH5'),
      type: 'select',
      options: bannerStyleOptions(),
      tip: t('views.tpl_config.theme.tips.bannerStyleH5'),
    },
  ]

  /** ：v10 `TplConfig` 承接、v11 原先缺的键（文案取 v10 语言包，v10 写死中文的自译） */
  const K = (key: string) => t(`views.tpl_config.theme.v10Keys.${key}`)
  const page: ConfigField[] = [
    {
      key: 'show.filter',
      name: 'theme[show][filter]',
      label: L('showFilter'),
      type: 'input',
      tip: t('views.tpl_config.theme.tips.showFilter'),
    },
    {
      key: 'play.height',
      name: 'theme[play][height]',
      label: L('playHeight'),
      type: 'input',
      tip: t('views.tpl_config.theme.tips.playHeight'),
    },
    {
      key: 'play.notice',
      name: 'theme[play][notice]',
      label: L('playNotice'),
      type: 'textarea',
      rows: 4,
      tip: t('views.tpl_config.theme.tips.playNotice'),
    },
    {
      key: 'play.chatroom',
      name: 'theme[play][chatroom]',
      label: K('chatroomTitle'),
      type: 'radio',
      options: yesNoOptions(),
      testid: 'tpl-play-chatroom',
      tip: K('chatroomHelp'),
    },
    {
      key: 'badge.serial_btn',
      name: 'theme[badge][serial_btn]',
      label: K('badgeSerial'),
      type: 'radio',
      options: yesNoOptions(),
      testid: 'tpl-badge-serial',
      tip: K('badgeSerialTip'),
    },
    {
      key: 'badge.cover_sub_btn',
      name: 'theme[badge][cover_sub_btn]',
      label: K('badgeCoverSub'),
      type: 'radio',
      options: yesNoOptions(),
      testid: 'tpl-badge-cover-sub',
      tip: K('badgeCoverSubTip'),
    },
    {
      key: 'playlink.btn',
      name: 'theme[playlink][btn]',
      label: L('playlinkBtn'),
      type: 'radio',
      options: yesNoOptions(),
      tip: t('views.tpl_config.theme.tips.playlinkBtn'),
    },
  ]

  const nav: ConfigField[] = [
    {
      key: 'nav.id',
      name: 'theme[nav][id]',
      label: L('navTypeIds'),
      type: 'input',
      tip: t('views.tpl_config.theme.tips.navTypeIds'),
    },
  ]

  const other: ConfigField[] = [
    {
      key: 'color.select',
      name: 'theme[color][select]',
      label: L('colorSelect'),
      type: 'select',
      options: [
        { label: t('views.tpl_config.theme.options.themeDefault'), value: '0' },
        { label: t('views.tpl_config.theme.options.themeGreen'), value: 'green' },
        { label: t('views.tpl_config.theme.options.themeBlue'), value: 'blue' },
        { label: t('views.tpl_config.theme.options.themePink'), value: 'pink' },
        { label: t('views.tpl_config.theme.options.themeRed'), value: 'red' },
        { label: t('views.tpl_config.theme.options.themeGold'), value: 'gold' },
      ],
      tip: t('views.tpl_config.theme.tips.colorSelect'),
    },
    {
      key: 'color.sbtn',
      name: 'theme[color][sbtn]',
      label: L('colorSbtn'),
      type: 'radio',
      options: yesNoOptions(),
      tip: t('views.tpl_config.theme.tips.colorSbtn'),
    },
    {
      key: 'color.ms',
      name: 'theme[color][ms]',
      label: L('colorMs'),
      type: 'select',
      options: [
        { label: t('views.tpl_config.theme.options.themeLight'), value: 'white' },
        { label: t('views.tpl_config.theme.options.themeDark'), value: 'dark' },
      ],
      tip: t('views.tpl_config.theme.tips.colorMs'),
    },
    {
      key: 'color.mbtn',
      name: 'theme[color][mbtn]',
      label: L('colorMbtn'),
      type: 'radio',
      options: yesNoOptions(),
      tip: t('views.tpl_config.theme.tips.colorMbtn'),
    },
    {
      key: 'gbook.title',
      name: 'theme[gbook][title]',
      label: L('gbookTitle'),
      type: 'input',
      tip: t('views.tpl_config.theme.tips.gbookTitle'),
    },
    {
      key: 'user.title',
      name: 'theme[user][title]',
      label: L('userTitle'),
      type: 'input',
      tip: t('views.tpl_config.theme.tips.userTitle'),
    },
  ]

  const seoField = (key: string, labelKey: string, tipKey: string, rows?: number): ConfigField => ({
    key: `seos.${key}`,
    name: `theme[seos][${key}]`,
    label: L(labelKey),
    type: rows ? 'textarea' : 'input',
    ...(rows ? { rows } : {}),
    tip: t(`views.tpl_config.theme.tips.${tipKey}`),
  })

  const seo: ConfigField[] = [
    seoField('index_name', 'seoIndexTitle', 'seoTitle'),
    seoField('index_key', 'seoIndexKeywords', 'seoKeywords', 3),
    seoField('index_des', 'seoIndexDescription', 'seoDescription', 3),
    seoField('detail_name', 'seoVodTitle', 'seoTitle'),
    seoField('detail_key', 'seoVodKeywords', 'seoKeywords', 3),
    seoField('detail_des', 'seoVodDescription', 'seoDescription', 3),
    seoField('play_name', 'seoPlayTitle', 'seoTitle'),
    seoField('play_key', 'seoPlayKeywords', 'seoKeywords', 3),
    seoField('play_des', 'seoPlayDescription', 'seoDescription', 3),
    seoField('down_name', 'seoDownTitle', 'seoTitle'),
    seoField('down_key', 'seoDownKeywords', 'seoKeywords', 3),
    seoField('down_des', 'seoDownDescription', 'seoDescription', 3),
    seoField('arti_name', 'seoArtTitle', 'seoTitle'),
    seoField('arti_key', 'seoArtKeywords', 'seoKeywords', 3),
    seoField('arti_des', 'seoArtDescription', 'seoDescription', 3),
    seoField('artd_name', 'seoArtDetailTitle', 'seoTitle'),
    seoField('artd_key', 'seoArtDetailKeywords', 'seoKeywords', 3),
    seoField('artd_des', 'seoArtDetailDescription', 'seoDescription', 3),
    seoField('topic_name', 'seoTopicTitle', 'seoTitle'),
    seoField('topic_key', 'seoTopicKeywords', 'seoKeywords', 3),
    seoField('topic_des', 'seoTopicDescription', 'seoDescription', 3),
    seoField('topicd_name', 'seoTopicDetailTitle', 'seoTitle'),
    seoField('topicd_key', 'seoTopicDetailKeywords', 'seoKeywords', 3),
    seoField('topicd_des', 'seoTopicDetailDescription', 'seoDescription', 3),
    seoField('website_name', 'seoWebsiteTitle', 'seoTitle'),
    seoField('website_key', 'seoWebsiteKeywords', 'seoKeywords', 3),
    seoField('website_des', 'seoWebsiteDescription', 'seoDescription', 3),
  ]

  /** ：广告页签照 v10 `TplConfig` 表单（`theme.html:2100-2580`）：全站三态开关 + 各位开关、代码 / 标题链接图片 */
  const A = (key: string) => t(`views.tpl_config.theme.v10Ads.${key}`)
  const adSwitch = (slot: string, tipKey = 'adModuleTip'): ConfigField => ({
    key: `ads.${slot}.btn`,
    name: `theme[ads][${slot}][btn]`,
    label: A('adStatus'),
    type: 'radio',
    options: yesNoOptions(),
    tip: A(tipKey),
    testid: `tpl-ads-${slot}-btn`,
  })
  /**
   * 广告位的代码 / 图片入口由 `AdsSlotPanel.vue` 承接（投放方式切换），
   * 通用声明式字段列表里不再出现 `ads.<slot>.content` / `pic` / `link`。
   */
  const adCard = (slot: 'play' | 'search_v' | 'artlist'): ConfigField[] => [
    adSwitch(slot),
    { key: `ads.${slot}.tbtn`, name: `theme[ads][${slot}][tbtn]`, label: A('adTag'), type: 'radio', options: yesNoOptions() },
    { key: `ads.${slot}.title`, name: `theme[ads][${slot}][title]`, label: A('adTitle'), type: 'input', placeholder: A('adTitle') },
    ...(slot === 'search_v'
      ? [{ key: 'ads.search_v.sub', name: 'theme[ads][search_v][sub]', label: A('adSub'), type: 'input', placeholder: A('adSub') } as ConfigField]
      : []),
    { key: `ads.${slot}.link`, name: `theme[ads][${slot}][link]`, label: A('adLink'), type: 'input', placeholder: 'https://' },
    { ...themeImageField(`ads.${slot}.pic`, `theme[ads][${slot}][pic]`, A('adPicPc')) },
    { ...themeImageField(`ads.${slot}.pic_mobile`, `theme[ads][${slot}][pic_mobile]`, A('adPicMobile')) },
  ]
  /**
   * 说明：代码位（all/double/vod_w/vod_r/art_w/art_r）的「广告状态 + 投放方式 + 内容」
   * 已由 `AdsSlotPanel.vue` 承接——运营默认看到上传图片，需要时切到广告代码；
   * 对联宽高 `ads.double.w/h` 也在该面板内，不再单独分组。
   * 这里只保留整页级的全站开关和三个「标题 + 图片」卡片位。
   */
  const ads: ConfigField[] = [
    {
      key: 'ads.btn',
      name: 'theme[ads][btn]',
      label: A('adsBtn'),
      type: 'radio',
      options: [
        { label: A('adsBtnOff'), value: '0' },
        { label: A('adsBtnOn'), value: '1' },
        { label: A('adsBtnVip'), value: '2' },
      ],
      tip: A('adsBtnTip'),
      testid: 'tpl-ads-btn',
    },
    ...adCard('play'),
    ...adCard('search_v'),
    ...adCard('artlist'),
  ]

  const groups: Record<TplThemeTabKey, ConfigField[]> = { basic, home, page, nav, other, seo, ads }
  return groups[tab] ?? []
}

const THEME_SECTION = (id: string, labelKey: string, keys: string[]): ConfigSectionDef => ({
  id,
  label: `views.tpl_config.theme.sections.${labelKey}`,
  keys,
})

/** v10 theme.html 各 Tab 内 fieldset 分区（legend 文案见 sections.* 语包） */
export function tplThemeSections(tab: TplThemeTabKey): ConfigSectionDef[] {
  switch (tab) {
    case 'basic':
      return [
        THEME_SECTION(
          'basic',
          'basic',
          [
            'logo.bpic',
            'logo.wpic',
            'logo.foot_bpic',
            'logo.foot_wpic',
            'logo.icon',
            'logo.webapp',
            'lazy',
            'head.text',
            'foot.text',
            'contact.url',
            'site_card.apk_android_url',
            'site_card.apk_ios_url',
            'app_dl.title',
            'app_dl.subtitle',
            'app_dl.btn',
          ],
        ),
      ]
    case 'home':
      return [
        THEME_SECTION('hotvod', 'hotvod', ['hotvod.btn', 'hotvod.title']),
        THEME_SECTION('manga', 'mangaModule', ['manga.hbtn', 'manga.htitle', 'manga.hnum']),
        THEME_SECTION('art', 'artModule', ['art.hbtn', 'art.htitle']),
        THEME_SECTION('topic', 'topicModule', ['topic.hbtn']),
        THEME_SECTION('live', 'liveModule', ['live.hbtn', 'live.htitle', 'live.hnum']),
        THEME_SECTION('actor', 'actorModule', ['actor.hbtn', 'actor.htitle', 'actor.id']),
        THEME_SECTION('rank', 'rankModule', [
          'rank.hbtn',
          'rank.htitle',
          'rank.hby',
          'rank.hid',
          'rank.btn',
          'rank.title',
          'rank.num',
          'rank.id',
        ]),
        THEME_SECTION('links', 'linksModule', ['links.btn', 'links.title', 'links.num']),
        THEME_SECTION('banner', 'bannerModule', ['banner.btn', 'banner.ms', 'banner.smbg', 'banner.bgstyle', 'banner.style_pc', 'banner.style_h5']),
      ]
    case 'page':
      return [
        THEME_SECTION('play', 'playPage', ['play.height', 'play.notice', 'play.chatroom']),
        THEME_SECTION('show', 'filterPage', ['show.filter']),
        THEME_SECTION('playlink', 'playlinkPage', ['playlink.btn']),
        THEME_SECTION('badge', 'badge', ['badge.serial_btn', 'badge.cover_sub_btn']),
      ]
    case 'other':
      return [
        THEME_SECTION('personality', 'personality', ['color.select', 'color.sbtn', 'color.ms', 'color.mbtn']),
        THEME_SECTION('pageTitles', 'pageTitles', ['gbook.title', 'user.title']),
      ]
    case 'nav':
      return [THEME_SECTION('navTypes', 'navTypes', ['nav.id'])]
    case 'seo':
      return [
        THEME_SECTION('seoIndex', 'seoIndex', ['seos.index_name', 'seos.index_key', 'seos.index_des']),
        THEME_SECTION('seoDetail', 'seoVodDetail', ['seos.detail_name', 'seos.detail_key', 'seos.detail_des']),
        THEME_SECTION('seoPlay', 'seoPlay', ['seos.play_name', 'seos.play_key', 'seos.play_des']),
        THEME_SECTION('seoDown', 'seoDown', ['seos.down_name', 'seos.down_key', 'seos.down_des']),
        THEME_SECTION('seoArt', 'seoArtList', ['seos.arti_name', 'seos.arti_key', 'seos.arti_des']),
        THEME_SECTION('seoArtDetail', 'seoArtDetail', ['seos.artd_name', 'seos.artd_key', 'seos.artd_des']),
        THEME_SECTION('seoTopic', 'seoTopicList', ['seos.topic_name', 'seos.topic_key', 'seos.topic_des']),
        THEME_SECTION('seoTopicDetail', 'seoTopicDetail', [
          'seos.topicd_name',
          'seos.topicd_key',
          'seos.topicd_des',
        ]),
        THEME_SECTION('seoWebsite', 'seoWebsite', [
          'seos.website_name',
          'seos.website_key',
          'seos.website_des',
        ]),
      ]
    case 'ads':
      return [
        { id: 'adsBtn', label: 'views.tpl_config.theme.v10Ads.adsBtn', keys: ['ads.btn'] },
        // 对联宽高已并入 AdsSlotPanel（全站对联广告），不再单独 fieldset
        { id: 'adsPlay', label: 'views.tpl_config.theme.v10Ads.adPlay', keys: ['ads.play.btn', 'ads.play.tbtn', 'ads.play.title', 'ads.play.link', 'ads.play.pic', 'ads.play.pic_mobile'] },
        { id: 'adsSearchV', label: 'views.tpl_config.theme.v10Ads.adSearchV', keys: ['ads.search_v.btn', 'ads.search_v.tbtn', 'ads.search_v.title', 'ads.search_v.sub', 'ads.search_v.link', 'ads.search_v.pic', 'ads.search_v.pic_mobile'] },
        { id: 'adsArtlist', label: 'views.tpl_config.theme.v10Ads.adArtlist', keys: ['ads.artlist.btn', 'ads.artlist.tbtn', 'ads.artlist.title', 'ads.artlist.link', 'ads.artlist.pic', 'ads.artlist.pic_mobile'] },
      ]
    default:
      return []
  }
}

export function allTplThemeFields(): ConfigField[] {
  return TPL_THEME_TAB_KEYS.flatMap((tab) => tplThemeFields(tab))
}
