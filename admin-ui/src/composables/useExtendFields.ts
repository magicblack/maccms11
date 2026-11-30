import type { ConfigField } from '@/composables/useConfigFieldHelpers'
import { useI18n } from '@/hooks/useI18n'

export type ExtendTabDef = {
  key: string
  /** 展示文案的 i18n key（components.configFields.*）；渲染边界（SystemExtendTabs / 下拉选项）经 t() 解析 */
  label: string
  fields: ConfigField[]
}

const onOff = [
  { label: 'components.configFields.close', value: '0' },
  { label: 'components.configFields.open', value: '1' },
]

/** 六个支付驱动的页签。字段键与 PayConfig 扁平一致。 */
export const PAY_EXTEND_TABS: ExtendTabDef[] = [
  {
    key: 'alipay',
    label: 'components.configFields.alipay',
    fields: [
      {
        key: 'pay.alipay_mode',
        name: 'pay[alipay_mode]',
        label: 'components.configFields.payAlipayMode',
        type: 'select',
        options: [
          { label: 'components.configFields.payAlipayModeOpenapi', value: 'openapi' },
          { label: 'components.configFields.payAlipayModeMapi', value: 'mapi' },
        ],
        tip: 'components.configFields.payAlipayModeTip',
      },
      { key: 'pay.alipay_app_id', name: 'pay[alipay_app_id]', label: 'components.configFields.payAlipayAppId', type: 'text', tip: 'components.configFields.payAlipayAppIdTip' },
      { key: 'pay.alipay_private_key', name: 'pay[alipay_private_key]', label: 'components.configFields.payAlipayPrivateKey', type: 'textarea', rows: 3, secret: true, tip: 'components.configFields.paySecretTip' },
      { key: 'pay.alipay_public_key', name: 'pay[alipay_public_key]', label: 'components.configFields.payAlipayPublicKey', type: 'textarea', rows: 3, secret: true, tip: 'components.configFields.paySecretTip' },
      { key: 'pay.alipay_gateway_url', name: 'pay[alipay_gateway_url]', label: 'components.configFields.payAlipayGatewayUrl', type: 'text' },
      { key: 'pay.alipay_mapi_account', name: 'pay[alipay_mapi_account]', label: 'components.configFields.payAlipayMapiAccount', type: 'text', tip: 'components.configFields.payAlipayMapiAccountTip' },
      { key: 'pay.alipay_mapi_key', name: 'pay[alipay_mapi_key]', label: 'components.configFields.payAlipayMapiKey', type: 'text', secret: true, tip: 'components.configFields.paySecretTip' },
    ],
  },
  {
    key: 'weixin',
    label: 'components.configFields.wechat',
    fields: [
      { key: 'pay.weixin_app_id', name: 'pay[weixin_app_id]', label: 'APPID', type: 'text' },
      { key: 'pay.weixin_mch_id', name: 'pay[weixin_mch_id]', label: 'components.configFields.payWeixinMchid', type: 'text' },
      { key: 'pay.weixin_api_key', name: 'pay[weixin_api_key]', label: 'components.configFields.payWeixinAppkey', type: 'text', secret: true, tip: 'components.configFields.paySecretTip' },
      { key: 'pay.weixin_gateway_url', name: 'pay[weixin_gateway_url]', label: 'components.configFields.payWeixinGatewayUrl', type: 'text' },
    ],
  },
  {
    key: 'codepay',
    label: 'components.configFields.codepay',
    fields: [
      { key: 'pay.codepay_app_id', name: 'pay[codepay_app_id]', label: 'components.configFields.payCodepayAppid', type: 'text' },
      { key: 'pay.codepay_secret', name: 'pay[codepay_secret]', label: 'components.configFields.payCodepayAppkey', type: 'text', secret: true, tip: 'components.configFields.paySecretTip' },
      { key: 'pay.codepay_gateway_url', name: 'pay[codepay_gateway_url]', label: 'components.configFields.payGatewayUrl', type: 'text' },
      { key: 'pay.codepay_pay_type', name: 'pay[codepay_pay_type]', label: 'components.configFields.payCodepayType', type: 'text', tip: 'components.configFields.payCodepayTypeTip' },
      { key: 'pay.codepay_act', name: 'pay[codepay_act]', label: 'components.configFields.payCodepayAct', type: 'text', tip: 'components.configFields.payCodepayActTip' },
    ],
  },
  {
    key: 'zhapay',
    label: 'components.configFields.zhapay',
    fields: [
      { key: 'pay.zhapay_app_id', name: 'pay[zhapay_app_id]', label: 'components.configFields.payCodepayAppid', type: 'text' },
      { key: 'pay.zhapay_secret', name: 'pay[zhapay_secret]', label: 'components.configFields.payCodepayAppkey', type: 'text', secret: true, tip: 'components.configFields.paySecretTip' },
      { key: 'pay.zhapay_gateway_url', name: 'pay[zhapay_gateway_url]', label: 'components.configFields.payGatewayUrl', type: 'text' },
      { key: 'pay.zhapay_pay_type', name: 'pay[zhapay_pay_type]', label: 'components.configFields.payCodepayType', type: 'text', tip: 'components.configFields.payZhapayTypeTip' },
      { key: 'pay.zhapay_settle_mode', name: 'pay[zhapay_settle_mode]', label: 'components.configFields.payCodepayAct', type: 'text', tip: 'components.configFields.payZhapayActTip' },
    ],
  },
  {
    key: 'epay',
    label: 'components.configFields.epay',
    fields: [
      { key: 'pay.epay_gateway_url', name: 'pay[epay_gateway_url]', label: 'components.configFields.payGatewayUrl', type: 'text', tip: 'components.configFields.payEpayGatewayUrlTip' },
      { key: 'pay.epay_app_id', name: 'pay[epay_app_id]', label: 'components.configFields.payWeixinMchid', type: 'text' },
      { key: 'pay.epay_secret', name: 'pay[epay_secret]', label: 'components.configFields.secret', type: 'text', secret: true, tip: 'components.configFields.paySecretTip' },
      { key: 'pay.epay_pay_type', name: 'pay[epay_pay_type]', label: 'components.configFields.payCodepayType', type: 'text', tip: 'components.configFields.payEpayTypeTip' },
    ],
  },
  {
    key: 'jeepay',
    // ：页签键与配置键仍是 jeepay，显示名用运营对接的 PGpay
    label: 'PGpay',
    fields: [
      { key: 'pay.jeepay_gateway_url', name: 'pay[jeepay_gateway_url]', label: 'components.configFields.payGatewayUrl', type: 'text', tip: 'components.configFields.suchAsHttpsPayJeepayAiTip' },
      { key: 'pay.jeepay_mch_no', name: 'pay[jeepay_mch_no]', label: 'components.configFields.payWeixinMchid', type: 'text' },
      { key: 'pay.jeepay_app_id', name: 'pay[jeepay_app_id]', label: 'components.configFields.payJeepayAppId', type: 'text', tip: 'components.configFields.payJeepayAppIdTip' },
      { key: 'pay.jeepay_secret', name: 'pay[jeepay_secret]', label: 'components.configFields.payJeepayAppSecret', type: 'text', secret: true, tip: 'components.configFields.paySecretTip' },
      { key: 'pay.jeepay_way_codes', name: 'pay[jeepay_way_codes]', label: 'components.configFields.payJeepayWayCodes', type: 'text', tip: 'components.configFields.payJeepayWayCodesTip' },
      { key: 'pay.jeepay_verify_ssl', name: 'pay[jeepay_verify_ssl]', label: 'components.configFields.verifySsl', type: 'radio', options: onOff, tip: 'components.configFields.payJeepayVerifySslTip' },
    ],
  },
]

export const EMAIL_EXTEND_TABS: ExtendTabDef[] = [
  {
    key: 'phpmailer',
    label: 'PHPMailer',
    fields: [
      { key: 'email.phpmailer.host', name: 'email[phpmailer][host]', label: 'components.configFields.emailPhpmailerHost', type: 'text', tip: 'components.configFields.smtpServerTip' },
      { key: 'email.phpmailer.port', name: 'email[phpmailer][port]', label: 'components.configFields.port', type: 'text', tip: 'components.configFields.smtpPortTip' },
      {
        key: 'email.phpmailer.secure',
        name: 'email[phpmailer][secure]',
        label: 'components.configFields.emailPhpmailerSecure',
        type: 'select',
        options: [
          { label: 'components.configFields.default', value: '' },
          { label: 'TSL', value: 'tsl' },
          { label: 'SSL', value: 'ssl' },
        ],
        tip: 'components.configFields.emailPhpmailerSecureTip',
      },
      { key: 'email.phpmailer.username', name: 'email[phpmailer][username]', label: 'components.configFields.account', type: 'text', tip: 'components.configFields.emailPhpmailerUsernameTip' },
      { key: 'email.phpmailer.password', name: 'email[phpmailer][password]', label: 'components.configFields.password', type: 'text', secret: true, tip: 'components.configFields.emailPhpmailerPasswordTip' },
    ],
  },
]

export const SMS_EXTEND_TABS: ExtendTabDef[] = [
  {
    key: 'aliyun',
    label: 'components.configFields.aliyun',
    fields: [
      { key: 'sms.aliyun.appid', name: 'sms[aliyun][appid]', label: 'KeyId', type: 'text' },
      { key: 'sms.aliyun.appkey', name: 'sms[aliyun][appkey]', label: 'KeySecret', type: 'text', secret: true },
    ],
  },
  {
    key: 'qcloud',
    label: 'components.configFields.qcloud',
    fields: [
      { key: 'sms.qcloud.appid', name: 'sms[qcloud][appid]', label: 'AppId', type: 'text' },
      { key: 'sms.qcloud.appkey', name: 'sms[qcloud][appkey]', label: 'AppKey', type: 'text', secret: true },
    ],
  },
]

export const URLSEND_EXTEND_TABS: ExtendTabDef[] = [
  {
    key: 'baidufast',
    label: 'components.configFields.baidufast',
    fields: [
      { key: 'urlsend.baidufast.token', name: 'urlsend[baidufast][token]', label: 'Token', type: 'text' },
      { key: 'urlsend.baidufast.site', name: 'urlsend[baidufast][site]', label: 'components.configFields.site', type: 'text' },
    ],
  },
  {
    key: 'baidu',
    label: 'components.configFields.baidu',
    fields: [
      { key: 'urlsend.baidu.site', name: 'urlsend[baidu][site]', label: 'components.configFields.site', type: 'text' },
      { key: 'urlsend.baidu.token', name: 'urlsend[baidu][token]', label: 'Token', type: 'text' },
    ],
  },
]

export const UPLOAD_EXTEND_TABS: ExtendTabDef[] = [
  {
    key: 'Qiniu',
    label: 'components.configFields.qiniu',
    fields: [
      { key: 'upload.api.qiniu.bucket', name: 'upload[api][qiniu][bucket]', label: 'components.configFields.uploadApiQiniuBucket', type: 'text' },
      { key: 'upload.api.qiniu.accesskey', name: 'upload[api][qiniu][accesskey]', label: 'components.configFields.uploadApiQiniuAccesskey', type: 'text' },
      { key: 'upload.api.qiniu.secretkey', name: 'upload[api][qiniu][secretkey]', label: 'components.configFields.uploadApiQiniuSecretkey', type: 'text', secret: true },
      { key: 'upload.api.qiniu.url', name: 'upload[api][qiniu][url]', label: 'components.configFields.uploadApiQiniuUrl', type: 'text' },
    ],
  },
  {
    key: 'Ftp',
    label: 'FTP',
    fields: [
      { key: 'upload.api.ftp.host', name: 'upload[api][ftp][host]', label: 'components.configFields.server', type: 'text' },
      { key: 'upload.api.ftp.port', name: 'upload[api][ftp][port]', label: 'components.configFields.port', type: 'text' },
      { key: 'upload.api.ftp.user', name: 'upload[api][ftp][user]', label: 'components.configFields.account2', type: 'text' },
      { key: 'upload.api.ftp.pwd', name: 'upload[api][ftp][pwd]', label: 'components.configFields.password', type: 'text', secret: true },
      { key: 'upload.api.ftp.path', name: 'upload[api][ftp][path]', label: 'components.configFields.path', type: 'text' },
      { key: 'upload.api.ftp.url', name: 'upload[api][ftp][url]', label: 'components.configFields.uploadApiQiniuUrl', type: 'text' },
    ],
  },
]

export function extendTabFields(tabs: ExtendTabDef[]): ConfigField[] {
  return tabs.flatMap((tab) => tab.fields)
}

/** 下拉/单选用的选项：label 在调用处（computed / 渲染期）解析，切语言即时生效 */
export function extendSelectOptions(tabs: ExtendTabDef[]): { label: string; value: string }[] {
  const { t } = useI18n()
  return tabs.map((tab) => ({ label: t(tab.label), value: tab.key }))
}

export { onOff }
