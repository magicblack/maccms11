import { http } from 'msw'
import type { LiveCateRow, LiveRow } from '@/api/live'
import { macFail, macOk, withDelay } from '../utils'

let liveSeed = 2
let cateSeed = 2

let categories: LiveCateRow[] = [
  { cate_id: 1, cate_name: '综合', cate_en: 'general', cate_sort: 100, cate_status: 1 },
  { cate_id: 2, cate_name: '体育', cate_en: 'sports', cate_sort: 90, cate_status: 1 },
]

let lives: LiveRow[] = [
  {
    live_id: 1,
    cate_id: 1,
    live_name: '演示频道 A',
    live_play_from: 'hls',
    live_url: 'https://example.com/live/a.m3u8',
    live_sort: 100,
    live_level: 1,
    live_hits: 1200,
    live_status: 1,
  },
  {
    live_id: 2,
    cate_id: 2,
    live_name: '演示频道 B',
    live_play_from: 'flv',
    live_url: 'https://example.com/live/b.flv',
    live_sort: 80,
    live_level: 0,
    live_hits: 560,
    live_status: 0,
  },
]

function parseBody(request: Request): Promise<Record<string, unknown>> {
  return request
    .clone()
    .text()
    .then((text) => {
      const params = new URLSearchParams(text)
      const out: Record<string, unknown> = {}
      for (const [key, value] of params.entries()) out[key] = value
      return out
    })
}

function normalizeIds(raw: unknown): number[] {
  if (Array.isArray(raw)) return raw.map((v) => Number(v)).filter((n) => n > 0)
  if (raw == null || raw === '') return []
  return String(raw)
    .split(',')
    .map((v) => Number(v.trim()))
    .filter((n) => n > 0)
}

function cateName(id: number | string | undefined) {
  const hit = categories.find((c) => Number(c.cate_id) === Number(id))
  return hit?.cate_name || '—'
}

export const liveHandlers = [
  http.get('/admin/spa/live', async ({ request }) => {
    await withDelay(80)
    const url = new URL(request.url)
    const page = Math.max(1, Number(url.searchParams.get('page') || 1))
    const limit = Math.max(1, Number(url.searchParams.get('limit') || 20))
    const wd = (url.searchParams.get('wd') || '').trim().toLowerCase()
    const cateId = url.searchParams.get('cate_id')
    const status = url.searchParams.get('status')

    let filtered = [...lives]
    if (wd) filtered = filtered.filter((r) => r.live_name.toLowerCase().includes(wd))
    if (cateId !== null && cateId !== '') {
      filtered = filtered.filter((r) => String(r.cate_id) === cateId)
    }
    if (status === '0' || status === '1') {
      filtered = filtered.filter((r) => String(r.live_status) === status)
    }
    filtered.sort((a, b) => Number(b.live_sort || 0) - Number(a.live_sort || 0))

    const total = filtered.length
    const start = (page - 1) * limit
    const list = filtered.slice(start, start + limit).map((row) => ({ ...row }))
    const cate_list = categories.filter((c) => Number(c.cate_status) === 1)
    return macOk({ title: '直播频道', list, total, page, limit, cate_list })
  }),

  http.get('/admin/spa/live/info', async ({ request }) => {
    await withDelay(60)
    const url = new URL(request.url)
    const id = Number(url.searchParams.get('id') || 0)
    const cate_list = categories.filter((c) => Number(c.cate_status) === 1)
    if (id > 0) {
      const found = lives.find((row) => row.live_id === id)
      if (!found) return macFail(0, '数据不存在')
      return macOk({ title: '直播频道', info: { ...found }, cate_list })
    }
    return macOk({
      title: '直播频道',
      info: {
        live_id: 0,
        cate_id: cate_list[0]?.cate_id || 0,
        live_name: '',
        live_play_from: 'hls',
        live_url: '',
        live_sort: 0,
        live_level: 0,
        live_status: 1,
      },
      cate_list,
    })
  }),

  http.post('/admin/live/info', async ({ request }) => {
    await withDelay(100)
    const body = await parseBody(request)
    const id = Number(body.live_id || 0)
    const name = String(body.live_name || '').trim()
    if (!name) return macFail(0, '名称不能为空')

    const row: LiveRow = {
      live_id: id,
      cate_id: Number(body.cate_id || 0),
      live_name: name,
      live_pic: String(body.live_pic || ''),
      live_play_from: String(body.live_play_from || 'hls'),
      live_url: String(body.live_url || ''),
      live_sort: Number(body.live_sort || 0),
      live_level: Number(body.live_level || 0),
      live_hits: Number(body.live_hits || 0),
      live_status: Number(body.live_status ?? 1),
    }

    if (id > 0) {
      const idx = lives.findIndex((item) => item.live_id === id)
      if (idx < 0) return macFail(0, '数据不存在')
      lives[idx] = { ...lives[idx], ...row }
    } else {
      liveSeed += 1
      row.live_id = liveSeed
      lives.unshift(row)
    }
    return macOk(null, '保存成功')
  }),

  http.post('/admin/live/del', async ({ request }) => {
    await withDelay(80)
    const body = await parseBody(request)
    const ids = normalizeIds(body.ids)
    if (!ids.length) return macFail(0, '参数错误')
    lives = lives.filter((row) => !ids.includes(row.live_id))
    return macOk(null, '删除成功')
  }),

  http.post('/admin/live/field', async ({ request }) => {
    await withDelay(80)
    const body = await parseBody(request)
    const ids = normalizeIds(body.ids)
    const col = String(body.col || '')
    const val = body.val
    if (!ids.length || !col) return macFail(0, '参数错误')
    lives = lives.map((row) => {
      if (!ids.includes(row.live_id)) return row
      const next = { ...row } as Record<string, unknown>
      next[col] = val
      return next as LiveRow
    })
    return macOk(null, '操作成功')
  }),

  http.get('/admin/spa/live/category', async () => {
    await withDelay(60)
    const list = [...categories].sort((a, b) => Number(b.cate_sort || 0) - Number(a.cate_sort || 0))
    return macOk({ title: '直播分类', list })
  }),

  http.get('/admin/spa/live/category_info', async ({ request }) => {
    await withDelay(60)
    const url = new URL(request.url)
    const id = Number(url.searchParams.get('id') || 0)
    if (id > 0) {
      const found = categories.find((row) => row.cate_id === id)
      if (!found) return macFail(0, '数据不存在')
      return macOk({ title: '直播分类', info: { ...found } })
    }
    return macOk({
      title: '直播分类',
      info: { cate_id: 0, cate_name: '', cate_en: '', cate_pic: '', cate_sort: 0, cate_status: 1 },
    })
  }),

  http.post('/admin/live/category_info', async ({ request }) => {
    await withDelay(100)
    const body = await parseBody(request)
    const id = Number(body.cate_id || 0)
    const name = String(body.cate_name || '').trim()
    if (!name) return macFail(0, '名称不能为空')

    const row: LiveCateRow = {
      cate_id: id,
      cate_name: name,
      cate_en: String(body.cate_en || ''),
      cate_pic: String(body.cate_pic || ''),
      cate_sort: Number(body.cate_sort || 0),
      cate_status: Number(body.cate_status ?? 1),
    }

    if (id > 0) {
      const idx = categories.findIndex((item) => item.cate_id === id)
      if (idx < 0) return macFail(0, '数据不存在')
      categories[idx] = { ...categories[idx], ...row }
    } else {
      cateSeed += 1
      row.cate_id = cateSeed
      categories.unshift(row)
    }
    return macOk(null, '保存成功')
  }),

  http.post('/admin/live/category_del', async ({ request }) => {
    await withDelay(80)
    const body = await parseBody(request)
    const ids = normalizeIds(body.ids)
    if (!ids.length) return macFail(0, '参数错误')
    categories = categories.filter((row) => !ids.includes(row.cate_id))
    return macOk(null, '删除成功')
  }),
]

export { cateName }
