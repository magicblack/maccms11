import { http } from 'msw'
import { macFail, macOk, withDelay } from '../utils'

type TagRow = { id: number; name: string; slug?: string; use_count?: number }

const store: TagRow[] = [
  { id: 1, name: '热血', slug: 're-xue', use_count: 0 },
  { id: 2, name: '治愈', slug: 'zhi-yu', use_count: 0 },
]

export const tagHandlers = [
  http.get('/admin/spa/tag', async ({ request }) => {
    await withDelay()
    const url = new URL(request.url)
    const page = Number(url.searchParams.get('page') || 1)
    const limit = Number(url.searchParams.get('limit') || 20)
    const start = (page - 1) * limit
    const items = store.slice(start, start + limit)
    return macOk({ list: items.map((t) => ({ tag_id: t.id, tag_name: t.name, tag_slug: t.slug, tag_use_count: t.use_count })), total: store.length, page, limit })
  }),
  http.post('/admin/tag/info', async ({ request }) => {
    await withDelay()
    const body = (await request.json()) as { tag_id?: number; tag_name?: string }
    const name = String(body.tag_name || '').trim()
    if (!name) return macFail(0, '名称不能为空')
    if (body.tag_id) {
      const row = store.find((t) => t.id === Number(body.tag_id))
      if (row) row.name = name
      return macOk(null)
    }
    const id = store.length ? Math.max(...store.map((t) => t.id)) + 1 : 1
    store.push({ id, name, slug: name, use_count: 0 })
    return macOk(null)
  }),
  http.post('/admin/tag/del', async ({ request }) => {
    await withDelay()
    const body = (await request.json()) as { ids?: string }
    const ids = String(body.ids || '').split(',').map(Number)
    for (let i = store.length - 1; i >= 0; i--) {
      if (ids.includes(store[i].id)) store.splice(i, 1)
    }
    return macOk(null)
  }),
]
