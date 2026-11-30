import { http } from 'msw'
import type { GbookRow } from '@/api/gbook'
import { macFail, macOk, withDelay } from '../utils'

let gbooks: GbookRow[] = [
  {
    gbook_id: 1,
    gbook_rid: 0,
    gbook_status: 1,
    gbook_name: '访客甲',
    gbook_content: '网站做得很棒，希望增加更多功能！',
    gbook_reply: '感谢支持，我们会持续改进。',
    gbook_time: 1700000000,
    gbook_reply_time: 1700003600,
    gbook_ip: 2130706433,
    user_id: 2,
  },
  {
    gbook_id: 2,
    gbook_rid: 0,
    gbook_status: 0,
    gbook_name: '路人乙',
    gbook_content: 'Mock 待审核留言，用于 E2E 筛选。',
    gbook_reply: '',
    gbook_time: 1700007200,
    gbook_reply_time: 0,
    gbook_ip: 3232235777,
    user_id: 0,
  },
  {
    gbook_id: 3,
    gbook_rid: 101,
    gbook_status: 0,
    gbook_name: '举报用户',
    gbook_content: '该内容涉嫌违规，请核实处理。',
    gbook_reply: '',
    gbook_time: 1700010800,
    gbook_reply_time: 0,
    gbook_ip: 167772161,
    user_id: 5,
  },
  {
    gbook_id: 4,
    gbook_rid: 0,
    gbook_status: 1,
    gbook_name: '影迷丙',
    gbook_content: '播放器偶尔卡顿，能否优化？',
    gbook_reply: '已记录，下个版本优化。',
    gbook_time: 1700014400,
    gbook_reply_time: 1700018000,
    gbook_ip: 2886729728,
    user_id: 3,
  },
]

function parseBody(request: Request): Promise<Record<string, unknown>> {
  return request
    .clone()
    .text()
    .then((text) => {
      const ct = request.headers.get('content-type') || ''
      if (ct.includes('application/json')) {
        try {
          return JSON.parse(text || '{}') as Record<string, unknown>
        } catch {
          return {}
        }
      }
      const params = new URLSearchParams(text)
      const out: Record<string, unknown> = {}
      const arrays: Record<string, string[]> = {}
      for (const [key, value] of params.entries()) {
        const m = key.match(/^(.+)\[\]$/)
        if (m) {
          const base = m[1]
          if (!arrays[base]) arrays[base] = []
          arrays[base].push(value)
        } else {
          out[key] = value
        }
      }
      Object.assign(out, arrays)
      return out
    })
}

function normalizeIds(raw: unknown): number[] {
  if (Array.isArray(raw)) {
    return raw.map((v) => Number(v)).filter((n) => n > 0)
  }
  if (raw == null || raw === '') return []
  return String(raw)
    .split(',')
    .map((v) => Number(v.trim()))
    .filter((n) => n > 0)
}

function filterGbooks(params: URLSearchParams): GbookRow[] {
  let filtered = [...gbooks]
  const status = params.get('status')
  const type = params.get('type')
  const reply = params.get('reply')
  const wd = (params.get('wd') || '').trim().toLowerCase()

  if (status === '0' || status === '1') {
    filtered = filtered.filter((row) => String(row.gbook_status) === status)
  }
  if (type === '1') {
    filtered = filtered.filter((row) => Number(row.gbook_rid) === 0)
  } else if (type === '2') {
    filtered = filtered.filter((row) => Number(row.gbook_rid) > 0)
  }
  if (reply === '1') {
    filtered = filtered.filter((row) => Number(row.gbook_reply_time) === 0)
  } else if (reply === '2') {
    filtered = filtered.filter((row) => Number(row.gbook_reply_time) > 0)
  }
  if (wd) {
    filtered = filtered.filter(
      (row) =>
        row.gbook_name.toLowerCase().includes(wd) ||
        row.gbook_content.toLowerCase().includes(wd),
    )
  }

  filtered.sort((a, b) => Number(b.gbook_id) - Number(a.gbook_id))
  return filtered
}

export const gbookHandlers = [
  http.get('/admin/spa/gbook', async ({ request }) => {
    await withDelay(80)
    const url = new URL(request.url)
    const page = Math.max(1, Number(url.searchParams.get('page') || 1))
    const limit = Math.max(1, Number(url.searchParams.get('limit') || 20))
    const filtered = filterGbooks(url.searchParams)
    const total = filtered.length
    const start = (page - 1) * limit
    const list = filtered.slice(start, start + limit).map((row) => ({ ...row }))

    return macOk({
      title: '留言管理',
      list,
      total,
      page,
      limit,
    })
  }),

  http.get('/admin/spa/gbook/info', async ({ request }) => {
    await withDelay(60)
    const url = new URL(request.url)
    const id = Number(url.searchParams.get('id') || 0)
    if (id <= 0) return macFail(0, '参数错误')
    const found = gbooks.find((row) => row.gbook_id === id)
    if (!found) return macFail(0, '数据不存在')
    return macOk({ title: '留言管理', info: { ...found } })
  }),

  http.post('/admin/gbook/info', async ({ request }) => {
    await withDelay(100)
    const body = await parseBody(request)
    const id = Number(body.gbook_id || 0)
    const content = String(body.gbook_content || '').trim()
    const name = String(body.gbook_name || '').trim()
    if (!name) return macFail(0, '昵称不能为空')
    if (!content) return macFail(0, '留言内容不能为空')
    if (id <= 0) return macFail(0, '参数错误')

    const idx = gbooks.findIndex((row) => row.gbook_id === id)
    if (idx < 0) return macFail(0, '数据不存在')

    const reply = String(body.gbook_reply || '')
    gbooks[idx] = {
      ...gbooks[idx],
      gbook_name: name,
      gbook_content: content,
      gbook_reply: reply,
      gbook_reply_time: reply.trim() ? Math.floor(Date.now() / 1000) : Number(gbooks[idx].gbook_reply_time || 0),
    }
    return macOk(null, '保存成功')
  }),

  http.post('/admin/gbook/del', async ({ request }) => {
    await withDelay(80)
    const body = await parseBody(request)
    const all = Number(body.all || 0) === 1
    if (all) {
      gbooks = []
      return macOk(null, '删除成功')
    }
    const ids = normalizeIds(body.ids)
    if (!ids.length) return macFail(0, '参数错误')
    gbooks = gbooks.filter((row) => !ids.includes(row.gbook_id))
    return macOk(null, '删除成功')
  }),

  http.post('/admin/gbook/field', async ({ request }) => {
    await withDelay(60)
    const body = await parseBody(request)
    const ids = normalizeIds(body.ids)
    const col = String(body.col || '')
    const val = String(body.val ?? '')
    if (!ids.length || col !== 'gbook_status' || !['0', '1'].includes(val)) {
      return macFail(0, '参数错误')
    }
    for (const id of ids) {
      const idx = gbooks.findIndex((row) => row.gbook_id === id)
      if (idx >= 0) gbooks[idx] = { ...gbooks[idx], gbook_status: Number(val) }
    }
    return macOk(null, '操作成功')
  }),
]
