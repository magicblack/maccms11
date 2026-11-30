import { http } from 'msw'
import type { DanmakuRow } from '@/api/danmaku'
import { macFail, macOk, withDelay } from '../utils'

let danmakus: DanmakuRow[] = [
  {
    danmaku_id: 1,
    vod_id: 101,
    vod_sid: 1,
    vod_nid: 1,
    user_id: 2,
    user_name: '影迷甲',
    danmaku_text: '前方高能！',
    danmaku_time: 32.5,
    danmaku_type: 0,
    danmaku_color: '#ffffff',
    danmaku_send_time: 1700000000,
    danmaku_ip: 2130706433,
    danmaku_report: 0,
    danmaku_status: 1,
  },
  {
    danmaku_id: 2,
    vod_id: 101,
    vod_sid: 1,
    vod_nid: 1,
    user_id: 3,
    user_name: '路人乙',
    danmaku_text: 'Mock 待审核弹幕，用于 E2E 筛选。',
    danmaku_time: 88,
    danmaku_type: 1,
    danmaku_color: '#ff0000',
    danmaku_send_time: 1700003600,
    danmaku_ip: 3232235777,
    danmaku_report: 0,
    danmaku_status: 0,
  },
  {
    danmaku_id: 3,
    vod_id: 102,
    vod_sid: 2,
    vod_nid: 3,
    user_id: 5,
    user_name: '测试用户',
    danmaku_text: '这集结尾太刀了',
    danmaku_time: 1200,
    danmaku_type: 2,
    danmaku_color: '#00ff00',
    danmaku_send_time: 1700007200,
    danmaku_ip: 167772161,
    danmaku_report: 1,
    danmaku_status: 1,
  },
  {
    danmaku_id: 4,
    vod_id: 103,
    vod_sid: 1,
    vod_nid: 2,
    user_id: 6,
    user_name: '弹幕达人',
    danmaku_text: '滚动弹幕测试内容',
    danmaku_time: 15,
    danmaku_type: 0,
    danmaku_color: '#ffff00',
    danmaku_send_time: 1700010800,
    danmaku_ip: 2886729728,
    danmaku_report: 0,
    danmaku_status: 1,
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

function filterDanmakus(params: URLSearchParams): DanmakuRow[] {
  let filtered = [...danmakus]
  const status = params.get('status')
  const report = params.get('report')
  const vodId = (params.get('vod_id') || '').trim()
  const uid = (params.get('uid') || '').trim()
  const wd = (params.get('wd') || '').trim().toLowerCase()

  if (status === '0' || status === '1') {
    filtered = filtered.filter((row) => String(row.danmaku_status) === status)
  }
  if (report === '1') {
    filtered = filtered.filter((row) => Number(row.danmaku_report) === 0)
  } else if (report === '2') {
    filtered = filtered.filter((row) => Number(row.danmaku_report) > 0)
  }
  if (vodId) {
    filtered = filtered.filter((row) => String(row.vod_id) === vodId)
  }
  if (uid) {
    filtered = filtered.filter((row) => String(row.user_id || '') === uid)
  }
  if (wd) {
    filtered = filtered.filter(
      (row) =>
        row.user_name.toLowerCase().includes(wd) ||
        row.danmaku_text.toLowerCase().includes(wd),
    )
  }

  filtered.sort((a, b) => Number(b.danmaku_id) - Number(a.danmaku_id))
  return filtered
}

export const danmakuHandlers = [
  http.get('/admin/spa/danmaku', async ({ request }) => {
    await withDelay(80)
    const url = new URL(request.url)
    const page = Math.max(1, Number(url.searchParams.get('page') || 1))
    const limit = Math.max(1, Number(url.searchParams.get('limit') || 20))
    const filtered = filterDanmakus(url.searchParams)
    const total = filtered.length
    const start = (page - 1) * limit
    const list = filtered.slice(start, start + limit).map((row) => ({ ...row }))

    return macOk({
      title: '弹幕管理',
      list,
      total,
      page,
      limit,
    })
  }),

  http.post('/admin/danmaku/del', async ({ request }) => {
    await withDelay(80)
    const body = await parseBody(request)
    const all = Number(body.all || 0) === 1
    if (all) {
      danmakus = []
      return macOk(null, '删除成功')
    }
    const ids = normalizeIds(body.ids)
    if (!ids.length) return macFail(0, '参数错误')
    danmakus = danmakus.filter((row) => !ids.includes(row.danmaku_id))
    return macOk(null, '删除成功')
  }),

  http.post('/admin/danmaku/field', async ({ request }) => {
    await withDelay(60)
    const body = await parseBody(request)
    const ids = normalizeIds(body.ids)
    const col = String(body.col || '')
    const val = String(body.val ?? '')
    if (!ids.length || col !== 'danmaku_status' || !['0', '1'].includes(val)) {
      return macFail(0, '参数错误')
    }
    for (const id of ids) {
      const idx = danmakus.findIndex((row) => row.danmaku_id === id)
      if (idx >= 0) danmakus[idx] = { ...danmakus[idx], danmaku_status: Number(val) }
    }
    return macOk(null, '操作成功')
  }),
]
