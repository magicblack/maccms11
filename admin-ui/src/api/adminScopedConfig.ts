/**
 * v11 通用 config scope（GET/PUT /admin/config/{scope}）。
 * 本模块只放类型与薄封装；展示文案在 views / locales。
 */
import { http } from '@/adapters/http'

import type { PlayConfig } from '@/api/generated/models/playConfig'

export type V11UserConfig = {
  /** 会员模块总开关（与 `reg_open` 一起判定注册是否开放） */
  status: boolean
  /** 开放注册 */
  reg_open: boolean
  /** 外站登录/注册/会员导流 URL，空串保持本站入口 */
  auth_external_url: string
  /** 新注册账号是否立即可用：false = 待管理员启用（`user.status` 置 0） */
  reg_status: boolean
  /** 注册赠送积分，0 = 不送（不产生台账） */
  reg_points: number
  /** 同一 IP 当日注册上限，0 = 不限 */
  reg_num: number
  /** 用户名过滤词，命中即拒绝注册（大小写不敏感的子串匹配） */
  filter_words: string[]
  /** 注册是否要图形验证码 */
  reg_verify: boolean
  /** 登录是否要图形验证码 */
  login_verify: boolean
  /** 试看时长（分钟），0 = 关闭 */
  trysee: number
  reg_phone_sms: boolean
  reg_email_sms: boolean
  email_white_hosts: string[]
  email_black_hosts: string[]
  portrait_status: boolean
  portrait_size: string
  vod_points_type: boolean
  art_points_type: boolean
  manga_points_type: boolean
}

export type V11PlayConfig = PlayConfig

export type V11UploadConfig = {
  image_exts: string[]
  image_max_size: number
  video_cover_exts: string[]
  video_cover_max_size: number
  subtitle_exts: string[]
  subtitle_max_size: number
  attachment_exts: string[]
  attachment_max_size: number
  media_exts: string[]
  media_max_size: number
  presign_enabled: boolean
  presign_max_size: number
  retain_days: number
  image_quality: number
  /** ：v10 `upload.thumb/thumb_size/thumb_type/img_key/img_api/protocol` */
  thumb: boolean
  thumb_size: string
  thumb_type: number
  img_key: string
  img_api: string
  protocol: 'http' | 'https'
  /** ：`local|remote` 或 v10 上传驱动名 */
  mode: string
  remoteurl: string
  keep_local: boolean
  /** ：FTP 驱动（`api_ftp_pwd` 非空时读回 `********`，原样回写视为不修改） */
  api_ftp_host: string
  api_ftp_port: number
  api_ftp_user: string
  api_ftp_pwd: string
  api_ftp_path: string
  api_ftp_url: string
  /** ：七牛云驱动（`api_qiniu_secretkey` 同上为掩码） */
  api_qiniu_bucket: string
  api_qiniu_accesskey: string
  api_qiniu_secretkey: string
  api_qiniu_url: string
  /** ：又拍云驱动（`api_upyun_pwd` 同上为掩码） */
  api_upyun_bucket: string
  api_upyun_username: string
  api_upyun_pwd: string
  api_upyun_url: string
  /** ：站点级 S3 目标（`api_s3_secretkey` 同上为掩码） */
  api_s3_bucket: string
  api_s3_accesskey: string
  api_s3_secretkey: string
  api_s3_region: string
  api_s3_endpoint: string
  api_s3_basepath: string
  api_s3_domain: string
  /** ：公共图床（`api_weibo_pwd`/`api_weibo_cookie`/`api_uomg_key` 同上为掩码；`api_weibo_time` 由驱动维护） */
  api_weibo_user: string
  api_weibo_pwd: string
  api_weibo_size: string
  api_weibo_cookie: string
  api_weibo_time: string
  api_uomg_openid: string
  api_uomg_key: string
  api_uomg_type: string
}

/** 文字水印（`watermark` scope，v10 `upload.watermark*`） */
export type V11WatermarkConfig = {
  mode: 'text' | 'image'
  image_annex_id: number
  enabled: boolean
  location: number
  content: string
  size: number
  color: string
}

export type V11AnalyticsConfig = {
  events: string[]
  event_prop_keys: string[]
  event_props_max_bytes: number
  batch_max_items: number
  batch_max_bytes: number
  rate_window_sec: number
  rate_limit_ip: number
  rate_limit_visitor: number
  /** ：events 独立全站预算（与 search.api_global_rate_* 分桶） */
  global_rate_max: number
  global_rate_window_sec: number
  /** v10 `analytics.track_region` */
  track_region: boolean
  /** v10 `analytics.server_track` */
  server_track: boolean
  /** 事件白名单开关，出厂关 = v10 正则判定 */
  events_whitelist: boolean
}

export type V11AccessLogConfig = {
  sample_rate: number
}

/**
 * 邀请奖励与三级分佣（阶段 19I-1/19I-2）。独立 scope：邀请/分佣是独立产品域，
 * `user` 只管账号本身的开关。`milestone_tiers` 是 JSON 字符串，编解码见
 * `@/utils/inviteMilestoneTiers`。
 */
export type V11InviteConfig = {
  /** 被邀请人注册成功时，邀请人得到的积分；0 = 关闭 */
  invite_reg_points: number
  /** 邀请人从下线访问推广链接得到的积分；0 = 关闭 */
  invite_visit_points: number
  /** 同一（邀请人、访客 IP）每日最多计奖励的次数，访问积分 >0 时生效，最小 1 */
  invite_visit_daily_limit: number
  /** 三级消费分佣总开关 */
  reward_status: boolean
  /** 一/二/三级分佣比例，百分比整数（10 = 10%），取值 0-100 */
  reward_ratio: number
  reward_ratio_2: number
  reward_ratio_3: number
  /** 邀请人数里程碑总开关 */
  milestone_status: boolean
  /** 里程碑梯度表的 JSON 字符串，见 `ConfigService::assertInviteMilestoneTiersValid()` */
  milestone_tiers: string
}

/**
 * 提现（阶段 11E）。独立 scope：`CashService::apply()` 拿 `cash_status` 判总开关、
 * `cash_min` 判门槛、`cash_ratio` 折算积分，键名与 v10 `user.cash_*` 同名但归属不同组。
 */
export type V11CashConfig = {
  /** 提现总开关，false = 拒绝一切提现申请 */
  cash_status: boolean
  /** 最低提现金额，单位是**积分**（不是元），最小 1 */
  cash_min: number
  /** 兑换比例：1 元 = `cash_ratio` 积分，最小 1 */
  cash_ratio: number
}

export type V11PageCacheConfig = {
  enabled: boolean
  disable_for_authenticated: boolean
  ttl_home: number
  ttl_detail: number
  ttl_category: number
}

export type V11StaticConfig = {
  enabled: boolean
  object_prefix: string
  default_limit_type: number
  default_limit_vod: number
  /** 需要预热的页型（阶段 18U） */
  page_types: string[]
  default_limit_detail: number
  /** 预热不传 force_refresh 时取这里 */
  force_refresh_default: boolean
  warm_all_langs: boolean
}

export type V11WeixinConfig = {
  status: boolean
  /** 服务器配置 Token；读取时非空回显掩码 `********` */
  token: string
  timestamp_tolerance_seconds: number
  /** POST /api/wechat 每 IP 每窗口最多次数，默认 120（WX-4） */
  rate_limit_max: number
  /** 限频窗口秒数，默认 60（WX-4） */
  rate_limit_window_seconds: number
  sousuo: string
  guanzhu: string
  wuziyuan: string
  wuziyuanlink: string
  bofang: number
  msgtype: number
  /** 只读派生字段，不接受 PUT */
  duijie: string
}

/** v10 旧地址兼容层（阶段 19L）：`api.php/{provide,receive,timming,monitor}` 专用配置 */
export type V11LegacyConfig = {
  /** 六种内容类型的兼容输出总开关（false 时输出纯文本 closed，同 v10） */
  provide_status_vod: boolean
  provide_status_art: boolean
  provide_status_actor: boolean
  provide_status_role: boolean
  provide_status_website: boolean
  provide_status_manga: boolean
  /** 是否启用 IP 白名单 */
  provide_charge_vod: boolean
  provide_charge_art: boolean
  provide_charge_actor: boolean
  provide_charge_role: boolean
  provide_charge_website: boolean
  provide_charge_manga: boolean
  /** `#` 分隔的域名/IP 白名单，仅对应 charge 开启时生效 */
  provide_auth_vod: string
  provide_auth_art: string
  provide_auth_actor: string
  provide_auth_role: string
  provide_auth_website: string
  provide_auth_manga: string
  /** 受限语法自定义过滤条件（保存时后端解析校验，失败 422 并指出字符位置） */
  datafilter_vod: string
  datafilter_art: string
  datafilter_actor: string
  datafilter_role: string
  datafilter_website: string
  datafilter_manga: string
  /** v10 `api.vod.from`：非空时播放分组过滤恒定生效 */
  from_vod: string
  /** v10 `api.<t>.imgurl`：供应接口图片前缀；空、`/` 或 `http(s)://` 开头 */
  imgurl_vod: string
  imgurl_art: string
  imgurl_actor: string
  imgurl_role: string
  imgurl_website: string
  imgurl_manga: string
  /** v10 `api.<t>.cachetime`：整页缓存秒数，0 不缓存 */
  cachetime_vod: number
  cachetime_art: number
  cachetime_actor: number
  cachetime_role: number
  cachetime_website: number
  cachetime_manga: number
  /** v10 `api.<t>.pagesize`：供应接口默认每页条数，≥1 */
  pagesize_vod: number
  pagesize_art: number
  pagesize_actor: number
  pagesize_role: number
  pagesize_website: number
  pagesize_manga: number
  /** v10 `api.<t>.typefilter`：分类 id 白名单（十进制串列表，role 没有，） */
  typefilter_vod: string[]
  typefilter_art: string[]
  typefilter_actor: string[]
  typefilter_website: string[]
  typefilter_manga: string[]
  /** v10 `api.vod.detail_inc_hits`：`ac=detail` 单个 id 时影片点击 +1 */
  detail_inc_hits: boolean
  /** v10 `api.publicapi.*`：`api.php/<模块>/get_list` 等公共接口总网关 */
  publicapi_status: boolean
  publicapi_charge: boolean
  publicapi_auth: string
  /** `api.php/receive/*` 总开关 */
  receive_status: boolean
  /** 共享密钥，长度 <16 视为未配置；**非空时读取回显 `********`，提交掩码 = 不改*/
  receive_pass: string
  /** `api.php/monitor/cron` 的令牌，同上掩码语义 */
  monitor_cron_token: string
  /** v10 PATHINFO 分段分隔符（单字符） */
  pathinfo_depr: string
  /** v10 伪静态后缀候选，管道分隔 */
  url_html_suffix: string
  /** v10 `rewrite.route`：伪静态规则，每项一行 `规则 => 控制器/动作` */
  rewrite_routes: string[]
  /** v10 `rewrite.route_status`：规则开关，切换时服务端重新派生 `url_rule` */
  rewrite_route_status: boolean
  /** v10 `rewrite.suffix_hide` */
  rewrite_suffix_hide: boolean
  /** v10 静态生成路径 `页型键[@view] => 路径`，迁移写入 */
  static_paths: string[]
  static_page_sp: string
  static_suffix: string
}

/** 整合登录 scope；`*_client_secret` 读回 `********`，原样提交=不改 */
export type V11OauthConfig = {
  github_client_id: string
  github_client_secret: string
  gitee_client_id: string
  gitee_client_secret: string
  qq_status: boolean
  qq_client_id: string
  qq_client_secret: string
  weixin_status: boolean
  weixin_client_id: string
  weixin_client_secret: string
}

export type AdminConfigScope =
  | 'user'
  | 'oauth'
  | 'site'
  | 'invite'
  | 'cash'
  | 'page_cache'
  | 'static'
  | 'url_rule'
  | 'weixin'
  | 'pay'
  | 'upload'
  | 'analytics'
  | 'access_log'
  | 'quickmenu'
  | 'monitor'
  | 'legacy'
  | 'play'
  | 'search'
  | 'content_list'
  | 'security'
  | 'watermark'
  | 'webpush'
  | 'social'
  | 'template'

/** 支付 scope（PayConfig）；密钥类字段读回 `********`，原样提交=不改 */
export type V11PayConfig = {
  enabled: boolean
  driver: string
  min: number
  scale: number
  alipay_mode: string
  alipay_app_id: string
  alipay_private_key: string
  alipay_public_key: string
  alipay_gateway_url: string
  alipay_mapi_account: string
  alipay_mapi_key: string
  weixin_app_id: string
  weixin_mch_id: string
  weixin_api_key: string
  weixin_gateway_url: string
  notify_rate_max: number
  notify_rate_window: number
  card_redeem_rate_max: number
  card_redeem_rate_window: number
  card_url: string
  codepay_app_id: string
  codepay_secret: string
  codepay_gateway_url: string
  codepay_pay_type: string
  codepay_act: string
  zhapay_app_id: string
  zhapay_secret: string
  zhapay_gateway_url: string
  zhapay_pay_type: string
  zhapay_settle_mode: string
  epay_gateway_url: string
  epay_app_id: string
  epay_secret: string
  epay_pay_type: string
  jeepay_gateway_url: string
  jeepay_mch_no: string
  jeepay_app_id: string
  jeepay_secret: string
  jeepay_way_codes: string
  jeepay_verify_ssl: boolean
}

export function fetchAdminConfigScope<T>(scope: AdminConfigScope) {
  return http.get<T>(`/admin/config/${scope}`)
}

export function saveAdminConfigScope<T>(scope: AdminConfigScope, body: Partial<T>) {
  return http.put<T>(`/admin/config/${scope}`, body)
}

/** 多行文本 ↔ string[]（一行一项，去空行） */
export function linesToList(text: string): string[] {
  return text
    .split(/\r?\n/)
    .map((s) => s.trim())
    .filter(Boolean)
}

export function listToLines(list: string[] | undefined | null): string {
  return (list || []).join('\n')
}

/** 只提交与 baseline 不同的键 */
export function diffPatch<T extends Record<string, unknown>>(
  current: T,
  baseline: T,
): Partial<T> {
  const patch: Partial<T> = {}
  for (const key of Object.keys(current) as (keyof T)[]) {
    if (current[key] !== baseline[key]) patch[key] = current[key]
  }
  return patch
}
