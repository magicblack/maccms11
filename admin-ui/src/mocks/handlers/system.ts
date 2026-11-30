import { http } from 'msw'
import { macOk, withDelay } from '../utils'

const mockConfig: Record<string, unknown> = {
  site: {
    site_name: '演示站点',
    site_url: 'http://localhost',
    site_wapurl: '',
    site_keywords: '视频,在线',
    site_description: '演示站点描述',
    site_icp: '',
    site_qq: '',
    site_email: '',
    install_dir: '/',
    site_logo: '',
    site_waplogo: '',
    site_banner: '',
    site_app_launch_image: '',
    template_dir: 'default',
    html_dir: 'html',
    mob_template_dir: 'default',
    mob_html_dir: 'html',
    site_polyfill: '0',
    plugin_domain_deploy: '0',
    mob_status: '0',
    site_tj: '',
    site_status: '1',
    site_close_tip: '站点维护中',
    mainland_ip_limit: '0',
    site_publish_status: '0',
    site_publish_permanent_text: '永久发布页',
    site_publish_permanent_url: 'https://example.com',
    site_publish_groups: JSON.stringify([
      {
        id: 'group1',
        title: '线路一',
        hint: '推荐',
        urls: ['https://a.example.com', 'https://b.example.com'],
      },
    ]),
    publish_groups: { __sent: '' },
  },
  app: {
    pathinfo_depr: '/',
    popedom_filter: '0',
    cache_type: 'file',
    cache_host: '127.0.0.1',
    cache_port: '6379',
    cache_username: '',
    cache_password: '',
    cache_db: '0',
    cache_flag: 'mac',
    cache_core: '0',
    cache_time: '3600',
    cache_page: '0',
    cache_time_page: '3600',
    compress: '0',
    input_type: 'get',
    ajax_page: '0',
    wall_filter: '0',
    show: '1',
    show_verify: '0',
    search: '1',
    search_verify: '0',
    search_len: '10',
    search_timespan: '3',
    security_csrf_admin: '0',
    security_csrf_admin_exempt: 'upload/*',
    security_csrf_http_code: '403',
    anti_scrape_api_enabled: '0',
    anti_scrape_api_window_sec: '60',
    anti_scrape_api_search_window_sec: '30',
    anti_scrape_api_exempt: 'timming/index',
    anti_scrape_index_enabled: '0',
    anti_scrape_index_window_sec: '60',
    admin_audit_encrypt: '0',
    admin_audit_crypto_secret: '',
    admin_audit_extra_redact: '',
    api_jwt_enabled: '0',
    api_jwt_secret: '',
    api_jwt_ttl: '3600',
    api_jwt_iss: 'maccms',
    search_vod_rule: [],
    content_lang_list: [],
    content_lang_default: 'zh-cn',
    search_art_rule: [],
    vod_search_optimise: [],
    vod_search_optimise_cache_minutes: '60',
    copyright_status: '0',
    copyright_notice: '',
    browser_junmp: '0',
    page_404: 'jump',
    player_sort: '',
    encrypt: '0',
    search_hot: '',
    art_extend_class: '',
    vod_extend_class: '',
    vod_extend_state: '',
    vod_extend_version: '',
    vod_extend_area: '',
    vod_extend_lang: '',
    vod_extend_year: '',
    vod_extend_weekday: '',
    actor_extend_area: '',
    filter_words: '',
    extra_var: '',
    collect_timespan: '3',
    pagesize: '20',
    makesize: '30',
    admin_login_verify: '0',
    editor: 'ueditor',
    lang: 'zh-cn',
  },
  seo: {
    vod: { name: '视频首页', key: '视频,在线', des: '视频 SEO' },
    art: { name: '文章首页', key: '文章', des: '文章 SEO' },
    actor: { name: '演员首页', key: '演员', des: '演员 SEO' },
    role: { name: '角色首页', key: '角色', des: '角色 SEO' },
    plot: { name: '剧情首页', key: '剧情', des: '剧情 SEO' },
    website: { name: '网址首页', key: '网址', des: '网址 SEO' },
  },
  ai_seo: {
    enabled: '0',
    auto_generate: '0',
    template_inject: '0',
    provider: '',
    model: '',
    api_base: '',
    api_key: '',
    timeout: '30',
  },
  ai_cover: {
    enabled: '0',
    prompt_suffix: '',
    model: '',
    api_base: '',
    api_key: '',
    timeout: '60',
    size: '1024x1024',
    quality: 'medium',
  },
  view: {
    index: '0',
    map: '0',
    search: '0',
    rss: '0',
    label: '0',
    vod_type: '0',
    vod_show: '0',
    art_type: '0',
    art_show: '0',
    topic_index: '0',
    topic_detail: '0',
    vod_detail: '0',
    vod_play: '0',
    vod_down: '0',
    art_detail: '0',
    actor_index: '0',
    actor_detail: '0',
    role_index: '0',
    role_detail: '0',
    plot_index: '0',
    plot_detail: '0',
    vod_role: '0',
    vod_plot: '0',
    manga_type: '0',
    manga_show: '0',
    manga_detail: '0',
    manga_read: '0',
    manga_down: '0',
  },
  path: {
    topic_index: 'topic/index',
    topic_detail: 'topic/{id}/index',
    vod_type: 'vodtypehtml/{id}/index',
    vod_detail: 'vodhtml/{id}/index',
    vod_play: 'vodplayhtml/{id}/index',
    vod_down: 'voddownhtml/{id}/index',
    art_type: 'arttypehtml/{id}/index',
    art_detail: 'arthtml/{id}/index',
    page_sp: '-',
    suffix: 'html',
  },
  rewrite: { suffix_hide: '0', route_status: '0', status: '0', encode_key: '', encode_len: '6', route: '' },
  play: {
    width: '100%',
    height: '100%',
    widthmob: '100%',
    heightmob: '100%',
    second: '5',
    prestrain: '',
    buffer: '',
    parse: '',
    autofull: '0',
  },
  upload: {
    img_key: '',
    img_api: '',
    thumb: '0',
    thumb_size: '300x300',
    thumb_type: '1',
    watermark: '0',
    watermark_location: '1',
    watermark_content: '',
    watermark_size: '16',
    watermark_color: '#FFFFFF',
    protocol: 'http',
    mode: 'local',
    keep_local: '0',
    remoteurl: '',
    api: {
      qiniu: { bucket: '', accesskey: '', secretkey: '', url: '' },
      ftp: { host: '', port: '21', user: '', pwd: '', path: '/', url: '' },
    },
  },
  connect: {
    qq: { status: '0', key: '', secret: '' },
    weixin: { status: '0', key: '', secret: '' },
  },
  weixin: {
    status: '0',
    duijie: '',
    sousuo: '',
    token: '',
    guanzhu: '',
    wuziyuan: '',
    wuziyuanlink: '',
    bofang: '0',
    msgtype: '0',
  },
  pay: {
    min: '10',
    scale: '10',
    card: { url: '' },
    alipay: { account: '', appid: '', appkey: '' },
    weixin: { appid: '', mchid: '', appkey: '' },
    codepay: { appid: '', appkey: '', type: '1,2,3', act: '0' },
    epay: { api_url: '', appid: '', appkey: '' },
    zhapay: { appid: '', appkey: '', type: '1,2', act: '2' },
    jeepay: { api_url: '', mch_no: '', appid: '', appkey: '', way_codes: '', verify_ssl: '1' },
  },
  collect: {
    vod: { status: '1', hits_start: '0', hits_end: '1000', updown_start: '0', updown_end: '100', score: '1', pic: '1', tag: '1', class_filter: '0', psename: '0', urlrole: '0', filter: '' },
    art: { status: '1', hits_start: '0', hits_end: '500', updown_start: '0', updown_end: '50', score: '1', pic: '1', tag: '1', filter: '' },
    actor: { status: '1', hits_start: '0', hits_end: '100', updown_start: '0', updown_end: '10', score: '0', pic: '1', tag: '0', filter: '' },
    role: { status: '1', hits_start: '0', hits_end: '100', updown_start: '0', updown_end: '10', score: '0', pic: '1', tag: '0', filter: '' },
    website: { status: '1', hits_start: '0', hits_end: '100', updown_start: '0', updown_end: '10', score: '0', pic: '0', tag: '0', filter: '' },
    comment: { status: '1', hits_start: '0', hits_end: '10', updown_start: '0', updown_end: '5', score: '0', pic: '0', tag: '0', filter: '' },
    manga: { status: '1', hits_start: '0', hits_end: '500', updown_start: '0', updown_end: '50', score: '1', pic: '1', tag: '1', filter: '' },
    words: '第1季=第一季',
  },
  interface: {
    status: '0',
    pass: '',
    vodtype: '',
    arttype: '',
    actortype: '',
    websitetype: '',
  },
  api: {
    vod: { status: '1', charge: '0', detail_inc_hits: '1', pagesize: '20', imgurl: '' },
    art: { status: '1', charge: '0', detail_inc_hits: '1', pagesize: '20', imgurl: '' },
    actor: { status: '1', charge: '0', detail_inc_hits: '1', pagesize: '20', imgurl: '' },
    role: { status: '1', charge: '0', detail_inc_hits: '1', pagesize: '20', imgurl: '' },
    website: { status: '1', charge: '0', detail_inc_hits: '1', pagesize: '20', imgurl: '' },
    manga: { status: '1', charge: '0', detail_inc_hits: '1', pagesize: '20', imgurl: '' },
    publicapi: { status: '1', charge: '0', detail_inc_hits: '0', pagesize: '20', imgurl: '' },
  },
  analytics: { server_track: '0', track_region: '0', events_whitelist: '0' },
  email: {
    type: 'phpmailer',
    time: '30',
    nick: '演示站点',
    test: '',
    tpl: {
      test_title: '测试邮件',
      test_body: '这是一封测试邮件',
      user_reg_title: '欢迎注册',
      user_reg_body: '您的验证码是 {code}',
      user_bind_title: '绑定验证',
      user_bind_body: '绑定验证码 {code}',
      user_findpass_title: '找回密码',
      user_findpass_body: '重置验证码 {code}',
    },
    phpmailer: {
      host: 'smtp.example.com',
      port: '465',
      secure: 'ssl',
      username: '',
      password: '',
    },
  },
  sms: {
    type: 'aliyun',
    sign: '演示站点',
    tpl_code_reg: '',
    tpl_code_bind: '',
    tpl_code_findpass: '',
    aliyun: { appid: '', appkey: '' },
    qcloud: { appid: '', appkey: '' },
  },
  user_access: {
    user_access_log_enabled: '1',
    user_access_throttle_min: '10',
    retain_user_access_days: '90',
    user_access_anonymize_days: '30',
    user_access_fail_ip_window: '3600',
    user_access_fail_ip_cap: '200',
  },
  meilisearch: {
    enabled: '0',
    host: 'http://127.0.0.1:7700',
    index_uid: 'maccms_contents',
    api_key: '',
    timeout: '8',
    ssl_verify: '1',
    sync_on_save: '1',
    search_only_wd: '1',
  },
}

function pagePayload(page: string) {
  if (page === 'timming/index') {
    return {
      title: '调度任务',
      meta: { api_base: 'http://localhost/api.php' },
      list: {
        notify_vip_expire: {
          name: 'notify_vip_expire',
          des: 'VIP 到期提醒',
          status: '1',
          file: 'notify',
          interval: '3600',
          runtime: '1700000000',
          weeks: '1,2,3,4,5',
          hours: '8,9,10',
        },
      },
    }
  }
  if (page === 'domain/index') {
    return {
      title: '站群管理',
      domain_list: {},
      meta: { templates: ['default', 'spike', 'np2'] },
    }
  }
  if (page === 'api_doc/index') {
    return {
      title: 'API 文档',
      meta: {
        api_base: 'http://localhost/api.php',
        openapi_url: '/admin/api_doc/openapi',
      },
    }
  }

  const config = { ...mockConfig }
  if (page === 'system/configuseraccess') {
    config.user_access = {
      user_access_log_enabled: '1',
      user_access_throttle_min: '10',
      retain_user_access_days: '90',
      user_access_anonymize_days: '30',
      user_access_fail_ip_window: '3600',
      user_access_fail_ip_cap: '200',
    }
  }

  const meta: Record<string, unknown> = {
    api_key_saved: 0,
    api_key_tail: '',
  }

  if (page === 'system/config') {
    meta.templates = ['default', 'spike', 'np2', 'site']
    meta.editors = { ueditor: 'UEditor', tinymce: 'TinyMCE' }
  }

  if (page === 'meilisearch/index') {
    meta.health = { ok: true }
    meta.stats = { numberOfDocuments: 128 }
  }

  return {
    title: pageTitleFor(page),
    config,
    meta,
  }
}

function pageTitleFor(page: string) {
  const titles: Record<string, string> = {
    'system/config': '网站参数配置',
    'system/configcollect': '采集参数配置',
    'system/configconnect': '对接配置',
    'system/configemail': '邮件配置',
    'system/configsms': '短信配置',
    'system/configupload': '附件参数配置',
    'meilisearch/index': 'Meilisearch',
  }
  return titles[page] || page
}

export const systemHandlers = [
  http.get('/admin/spa/system', async ({ request }) => {
    await withDelay(80)
    const url = new URL(request.url)
    const page = url.searchParams.get('page') || ''
    return macOk(pagePayload(page))
  }),

  http.post('/admin/system/:path*', async () => {
    await withDelay(120)
    return macOk(null, '保存成功')
  }),

  http.post('/admin/meilisearch/:path*', async () => {
    await withDelay(120)
    return macOk(null, '保存成功')
  }),

  http.post('/admin/timming/:action', async () => {
    await withDelay(120)
    return macOk(null, '保存成功')
  }),

  http.post('/admin/system/test_cache', async () => {
    await withDelay(200)
    return macOk({ msg: '连接成功' })
  }),
]
