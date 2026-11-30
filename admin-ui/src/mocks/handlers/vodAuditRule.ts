import { http } from 'msw'
import type { VodAuditRuleRow } from '@/api/vodAuditRule'
import { macFail, macOk, withDelay } from '../utils'

let seed = 2
const now = Math.floor(Date.now() / 1000)

let rules: VodAuditRuleRow[] = [
  {
    rule_id: 1,
    rule_name: '违禁词自动驳回',
    rule_type: 'title_keyword',
    rule_pattern: '赌博,色情,暴力',
    rule_action: 2,
    rule_remark: '标题含敏感词',
    rule_status: 1,
    rule_sort: 1,
    rule_time: now - 86400,
  },
  {
    rule_id: 2,
    rule_name: '无封面待审核',
    rule_type: 'pic_empty',
    rule_pattern: '',
    rule_action: 0,
    rule_remark: '',
    rule_status: 1,
    rule_sort: 2,
    rule_time: now - 3600,
  },
]

function parseBody(request: Request): Promise<Record<string, unknown>> {
  return request.clone().text().then((text) => {
    const params = new URLSearchParams(text)
    const out: Record<string, unknown> = {}
    for (const [key, value] of params.entries()) out[key] = value
    return out
  })
}

function normalizeIds(raw: unknown): number[] {
  if (Array.isArray(raw)) return raw.map((v) => Number(v)).filter((n) => n > 0)
  if (raw == null || raw === '') return []
  return String(raw).split(',').map((v) => Number(v.trim())).filter((n) => n > 0)
}

function filterRules(url: URL): VodAuditRuleRow[] {
  const wd = (url.searchParams.get('wd') || '').trim().toLowerCase()
  const status = url.searchParams.get('status')
  const type = url.searchParams.get('type')
  let filtered = [...rules]
  if (status === '0' || status === '1') {
    filtered = filtered.filter((row) => String(row.rule_status) === status)
  }
  if (type) filtered = filtered.filter((row) => row.rule_type === type)
  if (wd) {
    filtered = filtered.filter(
      (row) =>
        row.rule_name.toLowerCase().includes(wd) ||
        String(row.rule_pattern || '').toLowerCase().includes(wd) ||
        String(row.rule_remark || '').toLowerCase().includes(wd),
    )
  }
  filtered.sort((a, b) => Number(a.rule_sort) - Number(b.rule_sort) || Number(b.rule_id) - Number(a.rule_id))
  return filtered
}

export const vodAuditRuleHandlers = [
  http.get('/admin/spa/vod_audit_rule', async ({ request }) => {
    await withDelay(80)
    const url = new URL(request.url)
    const page = Math.max(1, Number(url.searchParams.get('page') || 1))
    const limit = Math.max(1, Number(url.searchParams.get('limit') || 20))
    const filtered = filterRules(url)
    const start = (page - 1) * limit
    return macOk({
      title: '审核自动规则',
      list: filtered.slice(start, start + limit),
      total: filtered.length,
      page,
      limit,
    })
  }),

  http.get('/admin/spa/vod_audit_rule/info', async ({ request }) => {
    await withDelay(60)
    const id = Number(new URL(request.url).searchParams.get('id') || 0)
    if (id > 0) {
      const found = rules.find((row) => row.rule_id === id)
      if (!found) return macFail(0, '数据不存在')
      return macOk({ title: '审核自动规则', info: { ...found } })
    }
    return macOk({
      title: '审核自动规则',
      info: {
        rule_id: 0,
        rule_name: '',
        rule_type: 'title_keyword',
        rule_pattern: '',
        rule_action: 2,
        rule_remark: '',
        rule_status: 1,
        rule_sort: 0,
      },
    })
  }),

  http.post('/admin/vod_audit_rule/info', async ({ request }) => {
    await withDelay(100)
    const body = await parseBody(request)
    const id = Number(body.rule_id || 0)
    const name = String(body.rule_name || '').trim()
    if (!name) return macFail(0, '名称不能为空')
    const ts = Math.floor(Date.now() / 1000)
    const row: VodAuditRuleRow = {
      ...(id > 0 ? rules.find((item) => item.rule_id === id) || {} : {}),
      rule_id: id,
      rule_name: name,
      rule_type: String(body.rule_type || 'title_keyword'),
      rule_pattern: String(body.rule_pattern || ''),
      rule_action: Number(body.rule_action ?? 2),
      rule_remark: String(body.rule_remark || ''),
      rule_status: Number(body.rule_status ?? 1),
      rule_sort: Number(body.rule_sort ?? 0),
      rule_time: ts,
    }
    if (id > 0) {
      const idx = rules.findIndex((item) => item.rule_id === id)
      if (idx < 0) return macFail(0, '数据不存在')
      rules[idx] = { ...rules[idx], ...row, rule_id: id }
    } else {
      seed += 1
      row.rule_id = seed
      rules.unshift(row)
    }
    return macOk(null, '保存成功')
  }),

  http.post('/admin/vod_audit_rule/del', async ({ request }) => {
    await withDelay(80)
    const ids = normalizeIds((await parseBody(request)).ids)
    if (!ids.length) return macFail(0, '参数错误')
    rules = rules.filter((row) => !ids.includes(row.rule_id))
    return macOk(null, '删除成功')
  }),

  http.post('/admin/vod_audit_rule/field', async ({ request }) => {
    await withDelay(80)
    const body = await parseBody(request)
    const ids = normalizeIds(body.ids)
    const col = String(body.col || '')
    const val = body.val
    if (!ids.length || col !== 'rule_status') return macFail(0, '参数错误')
    ids.forEach((id) => {
      const idx = rules.findIndex((row) => row.rule_id === id)
      if (idx >= 0) rules[idx].rule_status = Number(val)
    })
    return macOk(null, '保存成功')
  }),
]
