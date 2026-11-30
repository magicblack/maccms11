import { http } from 'msw'
import { macFail, macOk, withDelay } from '../utils'

type ClassRow = { id: number; name: string; mid: number; use_count?: number }

const store: ClassRow[] = [
  { id: 1, name: '悬疑', mid: 1, use_count: 0 },
  { id: 2, name: '教程', mid: 2, use_count: 0 },
]

export const classHandlers = [
  http.get('/admin/spa/class', async ({ request }) => {
    await withDelay()
    const url = new URL(request.url)
    const page = Number(url.searchParams.get('page') || 1)
    const limit = Number(url.searchParams.get('limit') || 20)
    const mid = url.searchParams.get('mid')
    let list = store
    if (mid != null && mid !== '' && Number(mid) > 0) {
      list = store.filter((row) => row.mid === Number(mid))
    }
    const start = (page - 1) * limit
    const items = list.slice(start, start + limit)
    return macOk({
      list: items.map((row) => ({
        class_id: row.id,
        class_name: row.name,
        class_mid: row.mid,
        class_use_count: row.use_count,
      })),
      total: list.length,
      page,
      limit,
    })
  }),
  http.post('/admin/class/info', async ({ request }) => {
    await withDelay()
    const body = (await request.json()) as { class_id?: number; class_name?: string; class_mid?: number }
    const name = String(body.class_name || '').trim()
    if (!name) return macFail(0, '名称不能为空')
    const mid = Number(body.class_mid || 1)
    if (body.class_id) {
      const row = store.find((t) => t.id === Number(body.class_id))
      if (row) {
        row.name = name
        row.mid = mid
      }
      return macOk(null)
    }
    const id = store.length ? Math.max(...store.map((t) => t.id)) + 1 : 1
    store.push({ id, name, mid, use_count: 0 })
    return macOk(null)
  }),
  http.post('/admin/class/del', async ({ request }) => {
    await withDelay()
    const body = (await request.json()) as { ids?: string }
    const ids = String(body.ids || '').split(',').map(Number)
    for (let i = store.length - 1; i >= 0; i--) {
      if (ids.includes(store[i].id)) store.splice(i, 1)
    }
    return macOk(null)
  }),
]
