import { http } from 'msw'
import type { LinkRow } from '@/api/link'
import { macFail, macOk, withDelay } from '../utils'

let seed = 3
let links: LinkRow[] = [
  {
    link_id: 1,
    link_name: '苹果CMS',
    link_url: 'https://www.maccms.la',
    link_logo: '',
    link_type: 0,
    link_sort: 100,
    link_status: 1,
  },
  {
    link_id: 2,
    link_name: '演示友链',
    link_url: 'https://example.com',
    link_logo: 'https://example.com/logo.png',
    link_type: 1,
    link_sort: 90,
    link_status: 1,
  },
  {
    link_id: 3,
    link_name: '测试站点',
    link_url: 'https://test.local',
    link_logo: '',
    link_type: 0,
    link_sort: 80,
    link_status: 1,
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

export const linkHandlers = [
  http.get('/admin/spa/link', async ({ request }) => {
    await withDelay(80)
    const url = new URL(request.url)
    const page = Math.max(1, Number(url.searchParams.get('page') || 1))
    const limit = Math.max(1, Number(url.searchParams.get('limit') || 20))
    const wd = (url.searchParams.get('wd') || '').trim().toLowerCase()

    let filtered = [...links]
    if (wd) {
      filtered = filtered.filter((row) => row.link_name.toLowerCase().includes(wd))
    }
    filtered.sort((a, b) => Number(b.link_id) - Number(a.link_id))

    const total = filtered.length
    const start = (page - 1) * limit
    const list = filtered.slice(start, start + limit).map((row) => ({ ...row }))

    return macOk({
      title: '友链管理',
      list,
      total,
      page,
      limit,
    })
  }),

  http.get('/admin/spa/link/info', async ({ request }) => {
    await withDelay(60)
    const url = new URL(request.url)
    const id = Number(url.searchParams.get('id') || 0)
    if (id > 0) {
      const found = links.find((row) => row.link_id === id)
      if (!found) return macFail(0, '数据不存在')
      return macOk({ title: '友链管理', info: { ...found } })
    }
    return macOk({
      title: '友链管理',
      info: {
        link_id: 0,
        link_name: '',
        link_url: '',
        link_logo: '',
        link_type: 0,
        link_sort: 0,
      },
    })
  }),

  http.post('/admin/link/info', async ({ request }) => {
    await withDelay(100)
    const body = await parseBody(request)
    const id = Number(body.link_id || 0)
    const name = String(body.link_name || '').trim()
    const linkUrl = String(body.link_url || '').trim()
    if (!name) return macFail(0, '名称不能为空')
    if (!linkUrl) return macFail(0, '链接不能为空')

    const row: LinkRow = {
      link_id: id,
      link_name: name,
      link_url: linkUrl,
      link_logo: String(body.link_logo || ''),
      link_type: Number(body.link_type || 0),
      link_sort: Number(body.link_sort || 0),
      link_status: 1,
    }

    if (id > 0) {
      const idx = links.findIndex((item) => item.link_id === id)
      if (idx < 0) return macFail(0, '数据不存在')
      links[idx] = { ...links[idx], ...row }
    } else {
      seed += 1
      row.link_id = seed
      links.unshift(row)
    }
    return macOk(null, '保存成功')
  }),

  http.post('/admin/link/del', async ({ request }) => {
    await withDelay(80)
    const body = await parseBody(request)
    const ids = normalizeIds(body.ids)
    if (!ids.length) return macFail(0, '参数错误')
    links = links.filter((row) => !ids.includes(row.link_id))
    return macOk(null, '删除成功')
  }),

  http.post('/admin/link/batch', async ({ request }) => {
    await withDelay(100)
    const body = await parseBody(request)
    const ids = normalizeIds(body.ids)
    if (!ids.length) return macFail(0, '参数错误')

    const names = (body.link_name as string[]) || []
    const sorts = (body.link_sort as string[]) || []
    const urls = (body.link_url as string[]) || []
    const types = (body.link_type as string[]) || []
    const logos = (body.link_logo as string[]) || []

    ids.forEach((id, k) => {
      const idx = links.findIndex((row) => row.link_id === id)
      if (idx < 0) return
      links[idx] = {
        ...links[idx],
        link_name: String(names[k] ?? links[idx].link_name ?? '未知'),
        link_sort: Number(sorts[k] ?? links[idx].link_sort),
        link_url: String(urls[k] ?? links[idx].link_url),
        link_type: Number(types[k] ?? links[idx].link_type),
        link_logo: String(logos[k] ?? links[idx].link_logo),
      }
    })
    return macOk(null, '保存成功')
  }),

  http.get('/index/check_back_link', async () => {
    await withDelay(60)
    return macOk({ ok: 1 }, '检测完成：已发现回链（Mock）')
  }),
]
