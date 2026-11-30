import { http } from 'msw'
import type { VodPlayFailRow } from '@/api/vodplayfail'
import { macFail, macOk, withDelay } from '../utils'

const now = Math.floor(Date.now() / 1000)
const iso = (ts: number) => new Date(ts * 1000).toISOString()

let fails: VodPlayFailRow[] = [
  {
    fail_id: 1,
    vod_id: 1,
    vod_name: "肖申克的救赎",
    vod_link: null,
    vod_sid: 1,
    vod_nid: 1,
    flag: "m3u8",
    fail_count: 28,
    switch_count: 5,
    last_fail_ip: "192.168.1.100",
    last_fail_at: iso(now - 3600),
    status: 0,
  },
  {
    fail_id: 2,
    vod_id: 2,
    vod_name: "权力的游戏",
    vod_link: null,
    vod_sid: 1,
    vod_nid: 3,
    flag: "m3u8",
    fail_count: 15,
    switch_count: 2,
    last_fail_ip: "10.0.0.55",
    last_fail_at: iso(now - 7200),
    status: 0,
  },
  {
    fail_id: 3,
    vod_id: 4,
    vod_name: "需积分影片",
    vod_link: null,
    vod_sid: 2,
    vod_nid: 1,
    flag: "yun",
    fail_count: 8,
    switch_count: 1,
    last_fail_ip: "172.16.0.8",
    last_fail_at: iso(now - 1800),
    status: 1,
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

function filterFails(url: URL): VodPlayFailRow[] {
  const wd = (url.searchParams.get('wd') || '').trim().toLowerCase()
  const vodId = url.searchParams.get('vod_id')
  const order = url.searchParams.get('order') || ''
  let filtered = [...fails]
  if (vodId) filtered = filtered.filter((row) => String(row.vod_id) === vodId)
  if (wd) filtered = filtered.filter((row) => row.vod_name.toLowerCase().includes(wd))
  if (order === 'time') {
    filtered.sort((a, b) => String(b.last_fail_at || "").localeCompare(String(a.last_fail_at || "")))
  } else {
    filtered.sort(
      (a, b) =>
        Number(b.fail_count || 0) - Number(a.fail_count || 0) ||
        String(b.last_fail_at || "").localeCompare(String(a.last_fail_at || "")),
    )
  }
  return filtered
}

export const vodplayfailHandlers = [
  http.get('/admin/spa/vodplayfail', async ({ request }) => {
    await withDelay(80)
    const url = new URL(request.url)
    const page = Math.max(1, Number(url.searchParams.get('page') || 1))
    const limit = Math.max(1, Number(url.searchParams.get('limit') || 20))
    const filtered = filterFails(url)
    const start = (page - 1) * limit
    return macOk({
      title: '播放失败统计',
      list: filtered.slice(start, start + limit),
      total: filtered.length,
      page,
      limit,
    })
  }),

  http.post('/admin/vodplayfail/del', async ({ request }) => {
    await withDelay(80)
    const body = await parseBody(request)
    const all = body.all === 1 || body.all === '1'
    if (all) {
      fails = []
      return macOk(null, '清空成功')
    }
    const ids = normalizeIds(body.ids)
    if (!ids.length) return macFail(0, '参数错误')
    fails = fails.filter((row) => !ids.includes(row.fail_id))
    return macOk(null, '删除成功')
  }),
]
