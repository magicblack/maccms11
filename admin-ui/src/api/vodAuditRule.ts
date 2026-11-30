/**
 * 视频审核自动规则 API
 */
import { http } from '@/adapters/http'
import { isoToUnix } from '@/api/contentCommon'
import { tr } from '@/api/i18nLabels'

export type VodAuditRuleRow = {
  rule_id: number
  rule_name: string
  rule_type: string
  rule_pattern?: string
  rule_action: number | string
  rule_remark?: string
  rule_status: number | string
  rule_sort: number | string
  rule_time?: number
}

export type VodAuditRuleListResult = {
  list: VodAuditRuleRow[]
  total: number
  page: number
  limit: number
  title?: string
}

export type VodAuditRuleInfoResult = {
  info: Partial<VodAuditRuleRow>
  title?: string
}

export const RULE_TYPE_OPTIONS = [
  { get label() { return tr('api.vodAuditRule.titleKeyword') }, value: 'title_keyword' },
  { get label() { return tr('api.vodAuditRule.picEmpty') }, value: 'pic_empty' },
  { get label() { return tr('api.vodAuditRule.picInvalid') }, value: 'pic_invalid' },
]

export const RULE_ACTION_OPTIONS = [
  { get label() { return tr('api.vodAuditRule.toReview') }, value: 0 },
  { get label() { return tr('api.vodAuditRule.autoPass') }, value: 1 },
  { get label() { return tr('api.vodAuditRule.autoReject') }, value: 2 },
]

export const RULE_STATUS_OPTIONS = [
  { get label() { return tr('api.common.status.on') }, value: '1' },
  { get label() { return tr('api.common.status.off') }, value: '0' },
]

export function ruleTypeLabel(type: string): string {
  const found = RULE_TYPE_OPTIONS.find((o) => o.value === type)
  return found?.label || type
}

export function ruleActionLabel(action: number | string): string {
  const found = RULE_ACTION_OPTIONS.find((o) => String(o.value) === String(action))
  return found?.label || String(action)
}


/* v11 OpenAPI ↔ UI */
type V11Rule = {
  id: number
  name: string
  type: string
  pattern: string
  action: number
  remark?: string
  status: number
  sort: number
  updated_at?: string | null
}

export function v11RuleToRow(item: V11Rule): VodAuditRuleRow {
  return {
    rule_id: item.id,
    rule_name: item.name,
    rule_type: item.type,
    rule_pattern: item.pattern,
    rule_action: item.action,
    rule_remark: item.remark || '',
    rule_status: item.status,
    rule_sort: item.sort,
    rule_time: isoToUnix(item.updated_at),
  }
}

export function mapV11RuleList(data: {
  items: V11Rule[]
  pagination: { page: number; per_page: number; total: number; total_pages: number }
}): VodAuditRuleListResult {
  return {
    list: (data.items || []).map(v11RuleToRow),
    total: data.pagination?.total ?? 0,
    page: data.pagination?.page ?? 1,
    limit: data.pagination?.per_page ?? 20,
  }
}

export function mapV11RuleDetail(data: V11Rule): VodAuditRuleInfoResult {
  return { info: v11RuleToRow(data) }
}

export function rowToV11RuleWrite(payload: Record<string, unknown>) {
  return {
    name: payload.rule_name,
    type: payload.rule_type,
    pattern: payload.rule_pattern ?? '',
    action: Number(payload.rule_action ?? 0),
    remark: payload.rule_remark ?? '',
    status: Number(payload.rule_status ?? 1),
    sort: Number(payload.rule_sort ?? 0),
  }
}

export function fetchVodAuditRuleList(params: {
  page?: number
  limit?: number
  wd?: string
  type?: string
  status?: string
}) {

return http
  .get<Parameters<typeof mapV11RuleList>[0]>('/admin/vod-audit-rules', {
    /** 筛选照 v10：空值不发 */
    params: {
      page: params.page ?? 1,
      per_page: params.limit ?? 20,
      status: params.status === undefined || params.status === '' ? undefined : Number(params.status),
      type: params.type || undefined,
      wd: String(params.wd || '').trim() || undefined,
    },
  })
  .then(mapV11RuleList)
  

}
export function fetchVodAuditRuleInfo(id?: number | string, row?: Partial<VodAuditRuleRow>) {

if (row && Object.keys(row).length) {
  return Promise.resolve({ info: row } satisfies VodAuditRuleInfoResult)
}
return Promise.resolve({ info: {} } satisfies VodAuditRuleInfoResult)
  

}
export async function saveVodAuditRule(payload: Record<string, unknown>) {

const body = rowToV11RuleWrite(payload)
const id = Number(payload.rule_id || 0)
if (id > 0) {
  const data = await http.put<Parameters<typeof v11RuleToRow>[0]>(
    `/admin/vod-audit-rules/${id}`,
    body,
  )
  return v11RuleToRow(data)
}
const data = await http.post<Parameters<typeof v11RuleToRow>[0]>('/admin/vod-audit-rules', body)
return v11RuleToRow(data)
  

}
export async function deleteVodAuditRules(ids: Array<number | string> | string) {

const list = Array.isArray(ids) ? ids : String(ids).split(',')
await Promise.all(
  list.map((rawId) => http.delete<null>(`/admin/vod-audit-rules/${Number(rawId)}`)),
)
return null
  

}
export async function patchVodAuditRuleStatus(ids: Array<number | string> | string, val: string | number) {
  const list = Array.isArray(ids) ? ids : String(ids).split(',')
  await Promise.all(
    list.map((rawId) =>
      http.put(`/admin/vod-audit-rules/${Number(rawId)}`, { status: Number(val) }),
    ),
  )
  return null
}
