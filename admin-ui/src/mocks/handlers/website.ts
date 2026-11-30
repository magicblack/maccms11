import { http } from 'msw'
import type { WebsiteRow, WebsiteTypeTreeNode } from '@/api/website'
import { macFail, macOk, withDelay } from '../utils'

let seed = 3
const now = Math.floor(Date.now() / 1000)

const TYPE_TREE: WebsiteTypeTreeNode[] = [
  {
    type_id: 110,
    type_name: '网址导航',
    type_mid: 11,
    child: [{ type_id: 111, type_name: '技术站点', type_mid: 11 }],
  },
]

let websites: WebsiteRow[] = [
  {
    website_id: 1,
    type_id: 111,
    website_name: '苹果CMS官网',
    website_jumpurl: 'https://www.maccms.la',
    website_status: 1,
    website_level: 9,
    website_lock: 0,
    website_hits: 5200,
    website_referer: 120,
    website_time: now - 86400,
    website_time_make: now - 86400,
    type: { type_id: 111, type_name: '技术站点' },
    ismake: 1,
  },
  {
    website_id: 2,
    type_id: 110,
    website_name: '待审核演示站',
    website_jumpurl: 'https://demo.example.com',
    website_status: 0,
    website_level: 3,
    website_lock: 0,
    website_hits: 800,
    website_referer: 0,
    website_time: now - 172800,
    website_time_make: now - 172800,
    type: { type_id: 110, type_name: '网址导航' },
    ismake: 1,
  },
  {
    website_id: 3,
    type_id: 111,
    website_name: '已锁定站点',
    website_jumpurl: 'https://locked.example.com',
    website_status: 1,
    website_level: 1,
    website_lock: 1,
    website_hits: 300,
    website_referer: 5,
    website_time: now - 3600,
    website_time_make: now - 3600,
    type: { type_id: 111, type_name: '技术站点' },
    ismake: 0,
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

function filterList(url: URL) {
  const type = url.searchParams.get('type') || ''
  const level = url.searchParams.get('level') || ''
  const status = url.searchParams.get('status') || ''
  const lock = url.searchParams.get('lock') || ''
  const pic = url.searchParams.get('pic') || ''
  const wd = (url.searchParams.get('wd') || '').trim().toLowerCase()
  const repeat = url.searchParams.get('repeat') || ''

  let filtered = [...websites]
  if (type) filtered = filtered.filter((r) => String(r.type_id) === type)
  if (level) filtered = filtered.filter((r) => String(r.website_level) === level)
  if (status === '0' || status === '1') {
    filtered = filtered.filter((r) => String(r.website_status) === status)
  }
  if (lock === '0' || lock === '1') {
    filtered = filtered.filter((r) => String(r.website_lock) === lock)
  }
  if (pic === '1') filtered = filtered.filter((r) => !r.website_pic)
  if (pic === '2') filtered = filtered.filter((r) => String(r.website_pic || '').startsWith('http'))
  if (pic === '3') filtered = filtered.filter((r) => String(r.website_pic || '').includes('#err'))
  if (wd) filtered = filtered.filter((r) => r.website_name.toLowerCase().includes(wd))
  if (repeat === '1') {
    const names = new Set<string>()
    const dup: WebsiteRow[] = []
    for (const row of filtered) {
      const key = row.website_name.toLowerCase()
      if (names.has(key)) dup.push(row)
      else names.add(key)
    }
    filtered = dup
  }

  const order = url.searchParams.get('order') || 'website_time'
  filtered.sort((a, b) => {
    const av = Number((a as Record<string, unknown>)[order] ?? a.website_time ?? 0)
    const bv = Number((b as Record<string, unknown>)[order] ?? b.website_time ?? 0)
    return bv - av
  })
  return filtered
}

export const websiteHandlers = [
  http.get('/admin/spa/website', async ({ request }) => {
    await withDelay(80)
    const url = new URL(request.url)
    const page = Math.max(1, Number(url.searchParams.get('page') || 1))
    const limit = Math.max(1, Number(url.searchParams.get('limit') || 20))
    const filtered = filterList(url)
    const total = filtered.length
    const start = (page - 1) * limit
    const list = filtered.slice(start, start + limit).map((row) => ({ ...row }))
    return macOk({ title: '网址管理', list, total, page, limit, type_tree: TYPE_TREE })
  }),

  http.get('/admin/spa/website/info', async ({ request }) => {
    await withDelay(60)
    const url = new URL(request.url)
    const id = Number(url.searchParams.get('id') || 0)
    if (id > 0) {
      const found = websites.find((row) => row.website_id === id)
      if (!found) return macFail(0, '数据不存在')
      return macOk({ title: '网址管理', info: { ...found }, type_tree: TYPE_TREE })
    }
    return macOk({
      title: '网址管理',
      info: {
        website_id: 0,
        type_id: 111,
        website_name: '',
        website_jumpurl: '',
        website_status: 1,
        website_level: 0,
        website_lock: 0,
        website_content: '',
      },
      type_tree: TYPE_TREE,
    })
  }),

  http.post('/admin/website/info', async ({ request }) => {
    await withDelay(100)
    const body = await parseBody(request)
    const id = Number(body.website_id || 0)
    const name = String(body.website_name || '').trim()
    if (!name) return macFail(0, '名称不能为空')
    const typeId = Number(body.type_id || 0)
    const typeNode = TYPE_TREE.flatMap((n) => [n, ...(n.child || [])]).find((t) => t.type_id === typeId)

    const row: WebsiteRow = {
      website_id: id,
      type_id: typeId,
      website_name: name,
      website_sub: String(body.website_sub || ''),
      website_en: String(body.website_en || ''),
      website_jumpurl: String(body.website_jumpurl || ''),
      website_status: Number(body.website_status ?? 1),
      website_level: Number(body.website_level ?? 0),
      website_lock: Number(body.website_lock ?? 0),
      website_content: String(body.website_content || ''),
      website_blurb: String(body.website_blurb || ''),
      website_pic: String(body.website_pic || ''),
      website_logo: String(body.website_logo || ''),
      website_hits: Number(body.website_hits ?? 0),
      website_referer: Number(body.website_referer ?? 0),
      website_time: Math.floor(Date.now() / 1000),
      website_time_make: Math.floor(Date.now() / 1000),
      type: typeNode ? { type_id: typeNode.type_id, type_name: typeNode.type_name } : undefined,
      ismake: 1,
    }

    if (id > 0) {
      const idx = websites.findIndex((item) => item.website_id === id)
      if (idx < 0) return macFail(0, '数据不存在')
      websites[idx] = { ...websites[idx], ...row }
    } else {
      seed += 1
      row.website_id = seed
      websites.unshift(row)
    }
    return macOk(null, '保存成功')
  }),

  http.post('/admin/website/del', async ({ request }) => {
    await withDelay(80)
    const body = await parseBody(request)
    const ids = normalizeIds(body.ids)
    if (!ids.length) return macFail(0, '参数错误')
    websites = websites.filter((row) => !ids.includes(row.website_id))
    return macOk(null, '删除成功')
  }),

  http.post('/admin/website/field', async ({ request }) => {
    await withDelay(80)
    const body = await parseBody(request)
    const ids = normalizeIds(body.ids)
    const col = String(body.col || '')
    const val = body.val
    if (!ids.length || !col) return macFail(0, '参数错误')
    websites = websites.map((row) => {
      if (!ids.includes(row.website_id)) return row
      const next = { ...row } as Record<string, unknown>
      next[col] = val
      return next as WebsiteRow
    })
    return macOk(null, '操作成功')
  }),

  http.post('/admin/website/batch', async ({ request }) => {
    await withDelay(120)
    const body = await parseBody(request)
    const url = new URL(`http://local/?${  new URLSearchParams()}`)
    for (const [k, v] of Object.entries(body)) {
      if (v != null && v !== '') url.searchParams.set(k, String(v))
    }
    const matched = filterList(url)

    if (body.ck_del === '1' || body.ck_del === 1) {
      const ids = new Set(matched.map((r) => r.website_id))
      websites = websites.filter((r) => !ids.has(r.website_id))
      return macOk({ done: true, message: '批量删除完成' }, '批量删除完成')
    }

    matched.forEach((row) => {
      const idx = websites.findIndex((r) => r.website_id === row.website_id)
      if (idx < 0) return
      const next = { ...websites[idx] }
      if (body.ck_level && body.val_level) next.website_level = Number(body.val_level)
      if (body.ck_status !== undefined && body.ck_status !== '' && body.val_status !== undefined) {
        next.website_status = Number(body.val_status)
      }
      if (body.ck_lock !== undefined && body.ck_lock !== '' && body.val_lock !== undefined) {
        next.website_lock = Number(body.val_lock)
      }
      if (body.ck_hits && body.val_hits_min && body.val_hits_max) {
        const min = Number(body.val_hits_min)
        const max = Number(body.val_hits_max)
        next.website_hits = Math.floor(Math.random() * (max - min + 1)) + min
      }
      websites[idx] = next
    })
    return macOk({ done: true, message: `已处理 ${matched.length} 条` }, '批量操作完成')
  }),
]
