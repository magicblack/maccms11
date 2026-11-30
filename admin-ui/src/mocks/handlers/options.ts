import { http } from 'msw'
import { macOk, withDelay } from '../utils'

const store: Record<string, string[]> = {
  vod_area: ['大陆', '香港', '美国'],
  vod_lang: ['国语', '英语'],
  vod_year: ['2024', '2025'],
  vod_class: ['动作', '喜剧'],
  vod_state: ['正片', '预告'],
  vod_version: ['HD', 'TC'],
  art_class: ['教程', '资讯'],
  actor_area: ['大陆', '香港'],
}

export const optionsHandlers = [
  http.get('/admin/spa/options', async ({ request }) => {
    await withDelay()
    const url = new URL(request.url)
    const key = String(url.searchParams.get('key') || '')
    return macOk(store[key] || [])
  }),
  http.post('/admin/options/index', async ({ request }) => {
    await withDelay()
    const body = (await request.json()) as { key?: string; values?: string }
    const key = String(body.key || '')
    store[key] = String(body.values || '')
      .split(/[\n,，]/)
      .map((s) => s.trim())
      .filter(Boolean)
    return macOk(null)
  }),
]
