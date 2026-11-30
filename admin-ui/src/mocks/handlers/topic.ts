import { http } from 'msw'
import type { TopicRow } from '@/api/topic'
import { macFail, macOk, withDelay } from '../utils'

let seed = 3

const now = Math.floor(Date.now() / 1000)

let topics: TopicRow[] = [
  {
    topic_id: 1,
    topic_name: '热门电影专题',
    topic_sub: '年度精选',
    topic_en: 'hot-movies',
    topic_letter: 'R',
    topic_status: 1,
    topic_level: 9,
    topic_sort: 100,
    topic_color: '#ff5722',
    topic_tpl: 'detail.html',
    topic_type: '动作,科幻',
    topic_tag: '热门,推荐',
    topic_title: '热门电影专题 - 苹果CMS',
    topic_key: '电影,专题',
    topic_des: '精选热门电影合集',
    topic_blurb: '汇集年度最受欢迎的电影作品。',
    topic_content: '<p>欢迎来到热门电影专题。</p>',
    topic_remarks: '首页推荐',
    topic_pic: '/upload/topic/hot.jpg',
    topic_pic_thumb: '/upload/topic/hot_thumb.jpg',
    topic_pic_slide: '/upload/topic/hot_slide.jpg',
    topic_rel_vod: '1,2,3',
    topic_rel_art: '',
    topic_hits: 8520,
    topic_hits_month: 2100,
    topic_hits_week: 680,
    topic_hits_day: 120,
    topic_score: 8.5,
    topic_score_all: 850,
    topic_score_num: 100,
    topic_up: 320,
    topic_down: 12,
    topic_time: now - 86400,
    topic_time_make: now - 86400,
    ismake: 1,
  },
  {
    topic_id: 2,
    topic_name: '经典动漫回顾',
    topic_sub: '',
    topic_en: 'classic-anime',
    topic_letter: 'J',
    topic_status: 1,
    topic_level: 3,
    topic_sort: 90,
    topic_color: '',
    topic_tpl: 'detail.html',
    topic_type: '动漫',
    topic_tag: '经典',
    topic_title: '',
    topic_key: '',
    topic_des: '',
    topic_blurb: '重温经典动漫作品。',
    topic_content: '<p>经典动漫专题内容。</p>',
    topic_remarks: '',
    topic_pic: '',
    topic_pic_thumb: '',
    topic_pic_slide: '',
    topic_rel_vod: '10,11',
    topic_rel_art: '5',
    topic_hits: 3200,
    topic_hits_month: 800,
    topic_hits_week: 200,
    topic_hits_day: 45,
    topic_score: 9.1,
    topic_score_all: 910,
    topic_score_num: 100,
    topic_up: 150,
    topic_down: 5,
    topic_time: now - 172800,
    topic_time_make: now - 172800,
    ismake: 1,
  },
  {
    topic_id: 3,
    topic_name: '待审核专题',
    topic_sub: '草稿',
    topic_en: 'pending-topic',
    topic_letter: 'D',
    topic_status: 0,
    topic_level: 0,
    topic_sort: 0,
    topic_color: '',
    topic_tpl: 'detail.html',
    topic_type: '',
    topic_tag: '',
    topic_title: '',
    topic_key: '',
    topic_des: '',
    topic_blurb: '',
    topic_content: '',
    topic_remarks: '',
    topic_pic: '',
    topic_pic_thumb: '',
    topic_pic_slide: '',
    topic_rel_vod: '',
    topic_rel_art: '',
    topic_hits: 0,
    topic_hits_month: 0,
    topic_hits_week: 0,
    topic_hits_day: 0,
    topic_score: 0,
    topic_score_all: 0,
    topic_score_num: 0,
    topic_up: 0,
    topic_down: 0,
    topic_time: now - 3600,
    topic_time_make: 0,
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

function defaultInfo(): Partial<TopicRow> {
  return {
    topic_id: 0,
    topic_name: '',
    topic_sub: '',
    topic_en: '',
    topic_letter: '',
    topic_status: 1,
    topic_level: 0,
    topic_sort: 0,
    topic_color: '',
    topic_tpl: 'detail.html',
    topic_type: '',
    topic_tag: '',
    topic_title: '',
    topic_key: '',
    topic_des: '',
    topic_blurb: '',
    topic_content: '',
    topic_remarks: '',
    topic_pic: '',
    topic_pic_thumb: '',
    topic_pic_slide: '',
    topic_rel_vod: '',
    topic_rel_art: '',
    topic_hits: 0,
    topic_hits_month: 0,
    topic_hits_week: 0,
    topic_hits_day: 0,
    topic_score: 0,
    topic_score_all: 0,
    topic_score_num: 0,
    topic_up: 0,
    topic_down: 0,
  }
}

function withIsmake(row: TopicRow): TopicRow {
  const timeMake = Number(row.topic_time_make || 0)
  const time = Number(row.topic_time || 0)
  return {
    ...row,
    ismake: timeMake >= time ? 1 : 0,
  }
}

export const topicHandlers = [
  http.get('/admin/spa/topic', async ({ request }) => {
    await withDelay(80)
    const url = new URL(request.url)
    const page = Math.max(1, Number(url.searchParams.get('page') || 1))
    const limit = Math.max(1, Number(url.searchParams.get('limit') || 20))
    const wd = (url.searchParams.get('wd') || '').trim().toLowerCase()
    const status = url.searchParams.get('status')

    let filtered = [...topics]
    if (status === '0' || status === '1') {
      filtered = filtered.filter((row) => String(row.topic_status) === status)
    }
    if (wd) {
      filtered = filtered.filter((row) => row.topic_name.toLowerCase().includes(wd))
    }
    filtered.sort((a, b) => Number(b.topic_time || 0) - Number(a.topic_time || 0))

    const total = filtered.length
    const start = (page - 1) * limit
    const list = filtered.slice(start, start + limit).map((row) => withIsmake({ ...row }))

    return macOk({
      title: '专题管理',
      list,
      total,
      page,
      limit,
    })
  }),

  http.get('/admin/spa/topic/info', async ({ request }) => {
    await withDelay(60)
    const url = new URL(request.url)
    const id = Number(url.searchParams.get('id') || 0)
    if (id > 0) {
      const found = topics.find((row) => row.topic_id === id)
      if (!found) return macFail(0, '数据不存在')
      return macOk({ title: '专题管理', info: { ...found } })
    }
    return macOk({ title: '专题管理', info: defaultInfo() })
  }),

  http.post('/admin/topic/info', async ({ request }) => {
    await withDelay(100)
    const body = await parseBody(request)
    const id = Number(body.topic_id || 0)
    const name = String(body.topic_name || '').trim()
    const tpl = String(body.topic_tpl || 'detail.html').trim()
    if (!name) return macFail(0, '名称不能为空')
    if (!tpl) return macFail(0, '模板不能为空')

    const ts = Math.floor(Date.now() / 1000)
    const row: TopicRow = {
      ...defaultInfo(),
      ...(id > 0 ? topics.find((item) => item.topic_id === id) || {} : {}),
      topic_id: id,
      topic_name: name,
      topic_sub: String(body.topic_sub || ''),
      topic_en: String(body.topic_en || ''),
      topic_letter: String(body.topic_letter || ''),
      topic_status: Number(body.topic_status ?? 1),
      topic_level: Number(body.topic_level ?? 0),
      topic_sort: Number(body.topic_sort ?? 0),
      topic_color: String(body.topic_color || ''),
      topic_tpl: tpl,
      topic_type: String(body.topic_type || ''),
      topic_tag: String(body.topic_tag || ''),
      topic_title: String(body.topic_title || ''),
      topic_key: String(body.topic_key || ''),
      topic_des: String(body.topic_des || ''),
      topic_blurb: String(body.topic_blurb || ''),
      topic_content: String(body.topic_content || ''),
      topic_remarks: String(body.topic_remarks || ''),
      topic_pic: String(body.topic_pic || ''),
      topic_pic_thumb: String(body.topic_pic_thumb || ''),
      topic_pic_slide: String(body.topic_pic_slide || ''),
      topic_rel_vod: String(body.topic_rel_vod || ''),
      topic_rel_art: String(body.topic_rel_art || ''),
      topic_hits: Number(body.topic_hits ?? 0),
      topic_hits_month: Number(body.topic_hits_month ?? 0),
      topic_hits_week: Number(body.topic_hits_week ?? 0),
      topic_hits_day: Number(body.topic_hits_day ?? 0),
      topic_score: Number(body.topic_score ?? 0),
      topic_score_all: Number(body.topic_score_all ?? 0),
      topic_score_num: Number(body.topic_score_num ?? 0),
      topic_up: Number(body.topic_up ?? 0),
      topic_down: Number(body.topic_down ?? 0),
      topic_time: body.uptime === '1' || body.uptime === 1 ? ts : Number(body.topic_time || ts),
      topic_time_make: id > 0 ? Number(topics.find((item) => item.topic_id === id)?.topic_time_make || 0) : 0,
    }

    if (id > 0) {
      const idx = topics.findIndex((item) => item.topic_id === id)
      if (idx < 0) return macFail(0, '数据不存在')
      topics[idx] = { ...topics[idx], ...row, topic_id: id }
    } else {
      seed += 1
      row.topic_id = seed
      row.topic_time = ts
      topics.unshift(row)
    }
    return macOk(null, '保存成功')
  }),

  http.post('/admin/topic/del', async ({ request }) => {
    await withDelay(80)
    const body = await parseBody(request)
    const ids = normalizeIds(body.ids)
    if (!ids.length) return macFail(0, '参数错误')
    topics = topics.filter((row) => !ids.includes(row.topic_id))
    return macOk(null, '删除成功')
  }),

  http.post('/admin/topic/field', async ({ request }) => {
    await withDelay(80)
    const body = await parseBody(request)
    const ids = normalizeIds(body.ids)
    const col = String(body.col || '')
    const val = body.val
    if (!ids.length || !['topic_status', 'topic_level'].includes(col)) {
      return macFail(0, '参数错误')
    }
    ids.forEach((id) => {
      const idx = topics.findIndex((row) => row.topic_id === id)
      if (idx < 0) return
      if (col === 'topic_status') {
        topics[idx].topic_status = Number(val)
      } else {
        topics[idx].topic_level = Number(val)
      }
    })
    return macOk(null, '保存成功')
  }),
]
