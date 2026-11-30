/**
 * 插件体系（v11 `admin-plugin` 标签，阶段 18A）。
 *
 * 三点与 v10 不同、实现时必须守住：
 * 1. **状态是三态**：0=未安装 / 1=已安装 / 2=已启用（v10 只有启用/停用两态）；
 * 2. **卸载默认不删数据**，只有显式 `drop_data: true` 才回滚该插件迁移；
 * 3. 配置接口返回 `{values, schema}`：`schema` 是插件 `configFields()` 的字段定义，
 *    第三方插件据此渲染通用表单；有专用表单的内置插件仍用本模块的 `PLUGIN_CONFIG_FIELDS`。
 *
 * 本模块只放枚举、类型转换与数据获取，**不放展示文案**。
 */
import type { Plugin } from '@/api/generated/models/plugin'
import type { PluginList } from '@/api/generated/models/pluginList'
import type { PluginConfigFieldSchema } from '@/api/generated/models/pluginConfigFieldSchema'
import type { UnsignedPluginUploadResponse } from '@/api/generated/models/unsignedPluginUploadResponse'
import { AdminPluginIndexLegacyMeta } from '@/api/generated/models/adminPluginIndexLegacyMeta'
import { PluginInstallRequestSource } from '@/api/generated/models/pluginInstallRequestSource'
import { adminPluginMarketUpload } from '@/api/generated/endpoints/admin-plugin-market'
import {
  adminPluginConfigShow,
  adminPluginConfigUpdate,
  adminPluginDisable,
  adminPluginEnable,
  adminPluginIndex,
  adminPluginInstall,
  adminPluginUninstall,
} from '@/api/generated/endpoints/admin-plugin'

export type { Plugin, PluginList, PluginConfigFieldSchema, UnsignedPluginUploadResponse }

/** 本地插件包上限：同后端 `UnsignedPluginUploadService`（v10 `Addon::local` 10MB） */
export const PLUGIN_UPLOAD_MAX_BYTES = 10485760

/** 后台 `upload_require_confirm` 打开时 `confirm_unsigned` 必须等于的字面量 */
export const PLUGIN_UPLOAD_CONFIRMATION = 'I_UNDERSTAND_UNSIGNED_CODE_RUNS_ON_ALL_NODES'

/** 插件标识：清单是动态的（后端随时可能新增插件），不按生成的 slug 联合类型收紧 */
export type PluginSlug = string

/** 18C AI 内容生成插件；配置宜在「系统 → AI 标注设置」与本地应用生命周期分开维护 */
export const AICONTENT_PLUGIN_SLUG = 'aicontent'

/** 0=未安装 1=已安装 2=已启用 */
export const PLUGIN_STATUSES = [0, 1, 2] as const
export type PluginStatusValue = (typeof PLUGIN_STATUSES)[number]

/** 状态 → 词条键（文案由页面取 `views.addon.index.status*`） */
export const PLUGIN_STATUS_KEYS: Record<number, string> = {
  0: 'statusNotInstalled',
  1: 'statusInstalled',
  2: 'statusEnabled',
}

/**
 * 配置字段类型：数值走短文本、布尔与少选项枚举走单选、多选项枚举走下拉（与后台既有表单口径一致）。
 * `radio` 与 `select` 的取舍对齐 v10：选项少（≤4）用单选，多了才用下拉（v10 的 `mode` 是 radio、
 * 六家服务商那种长枚举才是 select）。
 */
export type PluginConfigField =
  | { key: string; labelKey: string; type: 'switch' }
  | { key: string; labelKey: string; type: 'number'; min: number; max: number }
  | { key: string; labelKey: string; type: 'radio'; options: { value: string; labelKey: string }[] }
  | { key: string; labelKey: string; type: 'select'; options: { value: string; labelKey: string }[] }
  | { key: string; labelKey: string; type: 'multi'; options: { value: string; labelKey: string }[] }

/**
 * 各插件的配置字段表（label 键在 `views.addon.index.fields.*`）。
 * 契约不给字段定义，这份表就是唯一出处；插件新增字段时要同步这里。
 */
export const PLUGIN_CONFIG_FIELDS: Record<string, PluginConfigField[]> = {
  aicontent: [
    { key: 'enabled', labelKey: 'pluginAicontentEnabled', type: 'switch' },
    {
      key: 'types',
      labelKey: 'pluginAicontentTypes',
      type: 'multi',
      options: [
        { value: 'title', labelKey: 'contentTypeTitle' },
        { value: 'summary', labelKey: 'contentTypeSummary' },
        { value: 'tag', labelKey: 'contentTypeTag' },
        { value: 'body', labelKey: 'contentTypeBody' },
      ],
    },
  ],
  adminloginbg: [
    // #756：图源照 v10——已上传的图片，或外部壁纸（v10 出厂）
    {
      key: 'source',
      labelKey: 'pluginLoginBgSource',
      type: 'radio',
      options: [
        { value: 'upload', labelKey: 'loginBgSourceUpload' },
        { value: 'wallpaper', labelKey: 'loginBgSourceWallpaper' },
      ],
    },
    {
      key: 'mode',
      labelKey: 'pluginLoginBgMode',
      type: 'radio',
      options: [
        { value: 'random', labelKey: 'loginBgModeRandom' },
        { value: 'carousel', labelKey: 'loginBgModeCarousel' },
        { value: 'daily', labelKey: 'loginBgModeDaily' },
      ],
    },
    { key: 'interval_seconds', labelKey: 'pluginLoginBgInterval', type: 'number', min: 1, max: 3600 },
  ],
  socialws: [
    { key: 'chat_max', labelKey: 'pluginSocialwsChatMax', type: 'number', min: 1, max: 100000 },
    { key: 'chat_window', labelKey: 'pluginSocialwsChatWindow', type: 'number', min: 1, max: 86400 },
    { key: 'pm_max', labelKey: 'pluginSocialwsPmMax', type: 'number', min: 1, max: 100000 },
    { key: 'pm_window', labelKey: 'pluginSocialwsPmWindow', type: 'number', min: 1, max: 86400 },
    { key: 'notify_max', labelKey: 'pluginSocialwsNotifyMax', type: 'number', min: 1, max: 100000 },
    { key: 'notify_window', labelKey: 'pluginSocialwsNotifyWindow', type: 'number', min: 1, max: 86400 },
  ],
}

/** 有专用表单的内置插件；其余插件（含上传的第三方插件）按后端 `schema` 渲染通用表单 */
export function hasDedicatedConfigForm(slug: PluginSlug): boolean {
  return Object.prototype.hasOwnProperty.call(PLUGIN_CONFIG_FIELDS, slug)
}

/** 该插件专用表单的字段；未登记返回空数组 */
export function pluginConfigFields(slug: PluginSlug): PluginConfigField[] {
  return PLUGIN_CONFIG_FIELDS[slug] || []
}

/** 配置值 → 表单值（数值与布尔都转成字符串，与整站表单口径一致） */
export function pluginConfigForm(
  fields: PluginConfigField[],
  values: Record<string, unknown>,
): Record<string, string | string[]> {
  const form: Record<string, string | string[]> = {}
  for (const f of fields) {
    const raw = values[f.key]
    if (f.type === 'multi') {
      form[f.key] = Array.isArray(raw) ? raw.map((v) => String(v)) : []
    } else if (f.type === 'switch') {
      form[f.key] = raw ? '1' : '0'
    } else {
      form[f.key] = raw === undefined || raw === null ? '' : String(raw)
    }
  }
  return form
}

export type PluginConfigError = { field: string; reason: 'invalidNumber' | 'outOfRange' | 'emptyMulti' }

/** 提交前自检：数值必须是整数且在范围内；多选在 enabled 开启时不能为空 */
export function validatePluginConfig(
  fields: PluginConfigField[],
  form: Record<string, string | string[]>,
): PluginConfigError | null {
  for (const f of fields) {
    const v = form[f.key]
    if (f.type === 'number') {
      const s = String(v ?? '').trim()
      if (!/^-?\d+$/.test(s)) return { field: f.key, reason: 'invalidNumber' }
      const n = Number(s)
      if (n < f.min || n > f.max) return { field: f.key, reason: 'outOfRange' }
    }
    // 多选项只在所属开关打开时才要求非空（关着的时候清空是合法配置）
    if (f.type === 'multi' && (!Array.isArray(v) || v.length === 0)) {
      const enabledOn = String(form.enabled ?? '') === '1'
      if (enabledOn) return { field: f.key, reason: 'emptyMulti' }
    }
  }
  return null
}

/** 表单值 → 请求体（数值与布尔的类型转换都在这层做，页面只提交字符串） */
export function buildPluginConfigPayload(
  fields: PluginConfigField[],
  form: Record<string, string | string[]>,
): Record<string, unknown> {
  const payload: Record<string, unknown> = {}
  for (const f of fields) {
    const v = form[f.key]
    if (f.type === 'multi') payload[f.key] = Array.isArray(v) ? v : []
    else if (f.type === 'switch') payload[f.key] = v === '1'
    else if (f.type === 'number') payload[f.key] = Number(String(v ?? '').trim())
    else payload[f.key] = String(v ?? '')
  }
  return payload
}

/** 本地插件列表：服务端按 slug/name/intro 搜索与分页，始终合并旧目录展示信息（同 v10 `Addon::downloaded`） */
export async function fetchPluginList(params: { search?: string; offset?: number; limit?: number } = {}): Promise<PluginList> {
  const data = (await adminPluginIndex({
    search: params.search || undefined,
    offset: params.offset,
    limit: params.limit,
    legacy_meta: AdminPluginIndexLegacyMeta.NUMBER_1,
  })) as unknown as PluginList
  return {
    items: Array.isArray(data?.items) ? data.items : [],
    total: Number(data?.total || 0),
    legacy_catalog: Boolean(data?.legacy_catalog),
  }
}

/** 上传本地插件 zip（只发布版本，不登记安装） */
export async function uploadPluginPackage(file: File, confirmUnsigned = false): Promise<UnsignedPluginUploadResponse> {
  return (await adminPluginMarketUpload({
    file,
    ...(confirmUnsigned ? { confirm_unsigned: PLUGIN_UPLOAD_CONFIRMATION } : {}),
  } as Parameters<typeof adminPluginMarketUpload>[0])) as unknown as UnsignedPluginUploadResponse
}

/** 把上传得到的版本登记为「已安装」（停用），由站长再手动启用 */
export async function installUploadedPlugin(slug: PluginSlug, version: string): Promise<Plugin> {
  return (await adminPluginInstall(slug as Parameters<typeof adminPluginInstall>[0], {
    source: PluginInstallRequestSource.market,
    version,
  })) as unknown as Plugin
}

export async function installPlugin(slug: PluginSlug): Promise<Plugin> {
  return (await adminPluginInstall(slug as Parameters<typeof adminPluginInstall>[0])) as unknown as Plugin
}

/** `dropData: true` 才会回滚该插件迁移（真正删表/删数据），默认只退回"未安装" */
export async function uninstallPlugin(slug: PluginSlug, dropData = false): Promise<Plugin> {
  return (await adminPluginUninstall(
    slug as Parameters<typeof adminPluginUninstall>[0],
    dropData ? { drop_data: true } : {},
  )) as unknown as Plugin
}

export async function enablePlugin(slug: PluginSlug): Promise<Plugin> {
  return (await adminPluginEnable(slug as Parameters<typeof adminPluginEnable>[0])) as unknown as Plugin
}

export async function disablePlugin(slug: PluginSlug): Promise<Plugin> {
  return (await adminPluginDisable(slug as Parameters<typeof adminPluginDisable>[0])) as unknown as Plugin
}

/** 配置当前值与字段定义 */
export async function fetchPluginConfigWithSchema(
  slug: PluginSlug,
): Promise<{ values: Record<string, unknown>; schema: PluginConfigFieldSchema[] }> {
  const data = (await adminPluginConfigShow(slug as Parameters<typeof adminPluginConfigShow>[0])) as unknown as {
    values?: Record<string, unknown>
    schema?: PluginConfigFieldSchema[]
  }
  return {
    values: data?.values && typeof data.values === 'object' ? data.values : {},
    schema: Array.isArray(data?.schema) ? data.schema : [],
  }
}

export async function fetchPluginConfig(slug: PluginSlug): Promise<Record<string, unknown>> {
  return (await fetchPluginConfigWithSchema(slug)).values
}

/** 通用表单的值：数值、布尔、多值都按字符串编辑（同整站表单口径），提交时按 schema 转回 */
export type SchemaFormValue = string | string[]

export function schemaConfigForm(
  schema: PluginConfigFieldSchema[],
  values: Record<string, unknown>,
): Record<string, SchemaFormValue> {
  const form: Record<string, SchemaFormValue> = {}
  for (const f of schema) {
    const raw = values[f.key]
    if (f.type === 'string_list') form[f.key] = Array.isArray(raw) ? raw.map((v) => String(v)) : []
    else if (f.type === 'bool') form[f.key] = raw ? '1' : '0'
    else if (f.type === 'type_id') {
      if ((f as { multiple?: boolean }).multiple) {
        if (Array.isArray(raw)) {
          form[f.key] = raw.map((v) => String(v)).filter((s) => s && s !== '0').join(',')
        } else {
          form[f.key] = raw == null || raw === 0 || raw === '0' ? '' : String(raw)
        }
      }
      else if (raw === undefined || raw === null || raw === '' || Number(raw) === 0) form[f.key] = ''
      else form[f.key] = String(raw)
    }
    else form[f.key] = raw === undefined || raw === null ? '' : String(raw)
  }
  return form
}

export type SchemaConfigError = { field: string; reason: 'invalidNumber' | 'outOfRange' | 'required' | 'tooLong' }

/** 提交前按 schema 自检（后端仍逐项校验）：int/type_id 是整数且在范围内；必填；长度上限 */
export function validateSchemaConfig(
  schema: PluginConfigFieldSchema[],
  form: Record<string, SchemaFormValue>,
): SchemaConfigError | null {
  for (const f of schema) {
    const v = form[f.key]
    if (f.type === 'int' || (f.type === 'type_id' && !(f as { multiple?: boolean }).multiple)) {
      const s = String(v ?? '').trim()
      // type_id 清空表示未选分类 → 0
      const normalized = s === '' && f.type === 'type_id' ? '0' : s
      if (!/^-?\d+$/.test(normalized)) return { field: f.key, reason: 'invalidNumber' }
      const n = Number(normalized)
      if ((f.min !== null && n < f.min) || (f.max !== null && n > f.max)) return { field: f.key, reason: 'outOfRange' }
    } else if (f.type === 'string' || f.type === 'url') {
      const s = String(v ?? '')
      if (f.required && s.trim() === '') return { field: f.key, reason: 'required' }
      if (f.max_length !== null && s.length > f.max_length) return { field: f.key, reason: 'tooLong' }
    }
  }
  return null
}

/** 表单值 → 请求体；secret 字段未改动（仍为掩码）照原样提交，后端视为未修改 */
export function buildSchemaConfigPayload(
  schema: PluginConfigFieldSchema[],
  form: Record<string, SchemaFormValue>,
): Record<string, unknown> {
  const payload: Record<string, unknown> = {}
  for (const f of schema) {
    const v = form[f.key]
    if (f.type === 'string_list') payload[f.key] = Array.isArray(v) ? v : []
    else if (f.type === 'bool') payload[f.key] = v === '1'
    else if (f.type === 'int' || (f.type === 'type_id' && !(f as { multiple?: boolean }).multiple)) {
      const s = String(v ?? '').trim()
      payload[f.key] = s === '' ? 0 : Number(s)
    }
    else if (f.type === 'type_id') payload[f.key] = String(v ?? '').trim()
    else payload[f.key] = String(v ?? '')
  }
  return payload
}

export async function updatePluginConfig(
  slug: PluginSlug,
  values: Record<string, unknown>,
): Promise<Record<string, unknown>> {
  const data = (await adminPluginConfigUpdate(
    slug as Parameters<typeof adminPluginConfigUpdate>[0],
    values,
  )) as unknown as Record<string, unknown>
  return data && typeof data === 'object' ? data : {}
}
