import { http } from 'msw'
import type { CollectRow } from '@/api/collect'
import { macFail, macOk, withDelay } from '../utils'

let seed = 2

let collects: CollectRow[] = [
  {
    collect_id: 1,
    collect_name: '演示资源站',
    collect_url: 'https://collect.example.com/api.xml',
    collect_param: '',
    collect_type: 1,
    collect_mid: 1,
    collect_opt: 0,
    collect_filter: 0,
    collect_filter_from: '',
    collect_filter_year: '',
    collect_sync_pic_opt: 0,
  },
  {
    collect_id: 2,
    collect_name: '文章 JSON 源',
    collect_url: 'https://collect.example.com/art.json',
    collect_param: 'ac=list',
    collect_type: 2,
    collect_mid: 2,
    collect_opt: 0,
    collect_filter: 0,
    collect_sync_pic_opt: 1,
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

export const collectHandlers = [
  http.get('/admin/spa/collect', async ({ request }) => {
    await withDelay(80)
    const url = new URL(request.url)
    const page = Math.max(1, Number(url.searchParams.get('page') || 1))
    const limit = Math.max(1, Number(url.searchParams.get('limit') || 100))
    const filtered = [...collects].sort((a, b) => Number(b.collect_id) - Number(a.collect_id))
    const total = filtered.length
    const start = (page - 1) * limit
    const list = filtered.slice(start, start + limit).map((row) => ({ ...row }))
    return macOk({
      title: '自定义接口',
      list,
      total,
      page,
      limit,
      collect_break_vod: '',
      collect_break_art: 'https://legacy.example/collect/api?mid=2',
      collect_break_actor: '',
      collect_break_role: '',
      collect_break_website: '',
      collect_break_manga: '',
    })
  }),

  http.get('/admin/spa/collect/info', async ({ request }) => {
    await withDelay(60)
    const url = new URL(request.url)
    const id = Number(url.searchParams.get('id') || 0)
    if (id > 0) {
      const found = collects.find((row) => row.collect_id === id)
      if (!found) return macFail(0, '数据不存在')
      return macOk({ title: '自定义接口', info: { ...found } })
    }
    return macOk({
      title: '自定义接口',
      info: {
        collect_id: 0,
        collect_name: '',
        collect_url: '',
        collect_param: '',
        collect_type: 1,
        collect_mid: 1,
        collect_opt: 0,
        collect_filter: 0,
        collect_filter_from: '',
        collect_filter_year: '',
        collect_sync_pic_opt: 0,
      },
    })
  }),

  http.post('/admin/collect/info', async ({ request }) => {
    await withDelay(100)
    const body = await parseBody(request)
    const id = Number(body.collect_id || 0)
    const name = String(body.collect_name || '').trim()
    const collectUrl = String(body.collect_url || '').trim()
    if (!name) return macFail(0, '名称不能为空')
    if (!collectUrl) return macFail(0, '接口地址不能为空')

    const row: CollectRow = {
      collect_id: id,
      collect_name: name,
      collect_url: collectUrl,
      collect_param: String(body.collect_param || ''),
      collect_type: Number(body.collect_type || 1),
      collect_mid: Number(body.collect_mid || 1),
      collect_opt: Number(body.collect_opt ?? 0),
      collect_filter: Number(body.collect_filter ?? 0),
      collect_filter_from: String(body.collect_filter_from || ''),
      collect_filter_year: String(body.collect_filter_year || ''),
      collect_sync_pic_opt: Number(body.collect_sync_pic_opt ?? 0),
    }

    if (id > 0) {
      const idx = collects.findIndex((item) => item.collect_id === id)
      if (idx < 0) return macFail(0, '数据不存在')
      collects[idx] = { ...collects[idx], ...row }
    } else {
      seed += 1
      row.collect_id = seed
      collects.unshift(row)
    }
    return macOk(null, '保存成功')
  }),

  http.post('/admin/collect/del', async ({ request }) => {
    await withDelay(80)
    const body = await parseBody(request)
    const ids = normalizeIds(body.ids)
    if (!ids.length) return macFail(0, '参数错误')
    collects = collects.filter((row) => !ids.includes(row.collect_id))
    return macOk(null, '删除成功')
  }),

  http.post('/admin/collect/test', async ({ request }) => {
    await withDelay(120)
    const body = await parseBody(request)
    const url = String(body.cjurl || '')
    if (!url) return macFail(0, '接口地址不能为空')
    const isJson = url.toLowerCase().includes('json')
    return macOk({ msg: isJson ? 'json' : 'xml' }, isJson ? 'json' : 'xml')
  }),

  http.post('/admin/collect/clearbind', async () => {
    await withDelay(80)
    return macOk(null, '清空绑定成功')
  }),
]
