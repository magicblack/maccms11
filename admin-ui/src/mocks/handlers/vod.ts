import { http } from 'msw'
import type { VodRow } from '@/api/vod'
import { macFail, macOk, withDelay } from '../utils'

let seed = 8
const now = Math.floor(Date.now() / 1000)

let vods: VodRow[] = [
  {
    vod_id: 1,
    type_id: 1,
    type: { type_id: 1, type_name: '电影' },
    vod_name: '肖申克的救赎',
    vod_sub: 'The Shawshank Redemption',
    vod_en: 'shawshank',
    vod_letter: 'X',
    vod_status: 1,
    vod_level: 9,
    vod_lock: 0,
    vod_isend: 1,
    vod_copyright: 0,
    vod_plot: 0,
    vod_role: 0,
    vod_actor: '蒂姆·罗宾斯,摩根·弗里曼',
    vod_director: '弗兰克·德拉邦特',
    vod_area: '美国',
    vod_lang: '英语',
    vod_year: '1994',
    vod_pic: '/upload/vod/shawshank.jpg',
    vod_play_url: '第1集$https://play.example.com/1.m3u8',
    vod_play_from: 'm3u8',
    vod_blurb: '希望让人自由。',
    vod_hits: 256000,
    vod_hits_month: 12000,
    vod_hits_week: 3200,
    vod_hits_day: 580,
    vod_score: 9.7,
    vod_score_all: 970,
    vod_score_num: 100,
    vod_up: 8900,
    vod_down: 120,
    vod_points_play: 0,
    vod_points_down: 0,
    vod_time: now - 86400,
    vod_time_make: now - 86400,
    vod_recycle_time: 0,
    ismake: 1,
    seo_ai_status: 1,
  },
  {
    vod_id: 2,
    type_id: 2,
    type: { type_id: 2, type_name: '连续剧' },
    vod_name: '权力的游戏',
    vod_sub: 'Game of Thrones',
    vod_status: 1,
    vod_level: 3,
    vod_lock: 1,
    vod_isend: 1,
    vod_plot: 1,
    vod_role: 1,
    vod_actor: '艾米莉亚·克拉克',
    vod_pic: 'https://cdn.example.com/got.jpg',
    vod_play_url: '第1集$https://play.example.com/got1.m3u8#第2集$https://play.example.com/got2.m3u8',
    vod_play_from: 'm3u8',
    vod_hits: 198000,
    vod_score: 9.3,
    vod_points_play: 5,
    vod_points_down: 0,
    vod_time: now - 172800,
    vod_time_make: now - 172800,
    vod_recycle_time: 0,
    ismake: 1,
    seo_ai_status: 0,
  },
  {
    vod_id: 3,
    type_id: 1,
    type: { type_id: 1, type_name: '电影' },
    vod_name: '待审核测试片',
    vod_status: 0,
    vod_level: 0,
    vod_lock: 0,
    vod_isend: 0,
    vod_plot: 0,
    vod_role: 0,
    vod_pic: '',
    vod_play_url: '',
    vod_play_from: '',
    vod_hits: 0,
    vod_score: 0,
    vod_time: now - 3600,
    vod_time_make: 0,
    vod_recycle_time: 0,
    ismake: 0,
    seo_ai_status: 0,
  },
  {
    vod_id: 4,
    type_id: 1,
    type: { type_id: 1, type_name: '电影' },
    vod_name: '需积分影片',
    vod_status: 1,
    vod_level: 2,
    vod_lock: 0,
    vod_pic: '/upload/vod/points.jpg',
    vod_play_url: '第1集$https://play.example.com/p.m3u8',
    vod_play_from: 'm3u8',
    vod_points_play: 10,
    vod_points_down: 5,
    vod_hits: 5000,
    vod_score: 8.0,
    vod_time: now - 7200,
    vod_time_make: now - 7200,
    vod_recycle_time: 0,
    ismake: 1,
  },
  {
    vod_id: 5,
    type_id: 1,
    type: { type_id: 1, type_name: '电影' },
    vod_name: '重名测试视频',
    vod_status: 1,
    vod_level: 0,
    vod_lock: 0,
    vod_pic: '/upload/vod/a.jpg',
    vod_play_url: '第1集$https://play.example.com/a.m3u8',
    vod_hits: 100,
    vod_time: now - 5000,
    vod_time_make: now - 5000,
    vod_recycle_time: 0,
    ismake: 1,
  },
  {
    vod_id: 6,
    type_id: 1,
    type: { type_id: 1, type_name: '电影' },
    vod_name: '重名测试视频',
    vod_status: 1,
    vod_level: 0,
    vod_lock: 0,
    vod_pic: '/upload/vod/b.jpg',
    vod_play_url: '第1集$https://play.example.com/b.m3u8',
    vod_hits: 80,
    vod_time: now - 4000,
    vod_time_make: now - 4000,
    vod_recycle_time: 0,
    ismake: 1,
  },
  {
    vod_id: 7,
    type_id: 1,
    type: { type_id: 1, type_name: '电影' },
    vod_name: '回收站视频',
    vod_status: 1,
    vod_level: 0,
    vod_lock: 0,
    vod_pic: '/upload/vod/err#err.jpg',
    vod_play_url: '',
    vod_hits: 50,
    vod_time: now - 2000,
    vod_time_make: 0,
    vod_recycle_time: now - 1000,
    ismake: 0,
  },
  {
    vod_id: 8,
    type_id: 1,
    type: { type_id: 1, type_name: '电影' },
    vod_name: '已驳回影片',
    vod_status: 2,
    vod_level: 0,
    vod_lock: 0,
    vod_audit_remark: '内容不合规',
    vod_pic: '/upload/vod/reject.jpg',
    vod_play_url: '第1集$https://play.example.com/r.m3u8',
    vod_hits: 200,
    vod_time: now - 3000,
    vod_time_make: now - 3000,
    vod_recycle_time: 0,
    ismake: 1,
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

function defaultInfo(): Partial<VodRow> {
  return {
    vod_id: 0,
    type_id: 1,
    vod_name: '',
    vod_sub: '',
    vod_en: '',
    vod_status: 1,
    vod_level: 0,
    vod_lock: 0,
    vod_isend: 1,
    vod_copyright: 0,
    vod_pic: '',
    vod_blurb: '',
    vod_content: '',
    vod_actor: '',
    vod_director: '',
    vod_area: '',
    vod_lang: '',
    vod_year: '',
    vod_play_url: '',
    vod_play_from: '',
    vod_points_play: 0,
    vod_points_down: 0,
  }
}

function withMeta(row: VodRow): VodRow {
  const timeMake = Number(row.vod_time_make || 0)
  const time = Number(row.vod_time || 0)
  return {
    ...row,
    ismake: timeMake >= time ? 1 : 0,
    seo_ai_status: Number(row.seo_ai_status || 0),
  }
}

function filterVods(url: URL): VodRow[] {
  const wd = (url.searchParams.get('wd') || '').trim().toLowerCase()
  const status = url.searchParams.get('status')
  const level = url.searchParams.get('level')
  const lock = url.searchParams.get('lock')
  const pic = url.searchParams.get('pic')
  const recycle = url.searchParams.get('recycle')
  const repeat = url.searchParams.get('repeat')
  const urlFilter = url.searchParams.get('url')
  const points = url.searchParams.get('points')
  const plot = url.searchParams.get('plot')
  const type = url.searchParams.get('type')
  const order = url.searchParams.get('order') || 'vod_time'

  let filtered = [...vods]
  if (recycle === '1') {
    filtered = filtered.filter((row) => Number(row.vod_recycle_time || 0) > 0)
  } else {
    filtered = filtered.filter((row) => Number(row.vod_recycle_time || 0) === 0)
  }
  if (['0', '1', '2', '3', '4'].includes(status || '')) {
    filtered = filtered.filter((row) => String(row.vod_status) === status)
  }
  if (level) filtered = filtered.filter((row) => String(row.vod_level) === level)
  if (lock === '0' || lock === '1') {
    filtered = filtered.filter((row) => String(row.vod_lock) === lock)
  }
  if (type) filtered = filtered.filter((row) => String(row.type_id) === type)
  if (pic === '1') filtered = filtered.filter((row) => !row.vod_pic)
  else if (pic === '2') filtered = filtered.filter((row) => String(row.vod_pic || '').startsWith('http'))
  else if (pic === '3') filtered = filtered.filter((row) => String(row.vod_pic || '').includes('#err'))
  if (urlFilter === '1') filtered = filtered.filter((row) => !row.vod_play_url)
  if (points === '1') {
    filtered = filtered.filter(
      (row) => Number(row.vod_points_play || 0) > 0 || Number(row.vod_points_down || 0) > 0,
    )
  }
  if (plot === '1') filtered = filtered.filter((row) => Number(row.vod_plot || 0) === 1)
  if (repeat === '1') {
    const names = new Set<string>()
    const dupNames = new Set<string>()
    filtered.forEach((row) => {
      const name = row.vod_name.toLowerCase()
      if (names.has(name)) dupNames.add(name)
      names.add(name)
    })
    filtered = filtered.filter((row) => dupNames.has(row.vod_name.toLowerCase()))
  }
  if (wd) {
    filtered = filtered.filter(
      (row) =>
        row.vod_name.toLowerCase().includes(wd) ||
        String(row.vod_actor || '').toLowerCase().includes(wd) ||
        String(row.vod_sub || '').toLowerCase().includes(wd),
    )
  }
  const orderKey = order as keyof VodRow
  filtered.sort((a, b) => {
    if (repeat === '1') return a.vod_name.localeCompare(b.vod_name)
    const av = Number(a[orderKey] || 0)
    const bv = Number(b[orderKey] || 0)
    return bv - av
  })
  return filtered
}

export const vodHandlers = [
  http.get('/admin/spa/vod', async ({ request }) => {
    await withDelay(80)
    const url = new URL(request.url)
    const page = Math.max(1, Number(url.searchParams.get('page') || 1))
    const limit = Math.max(1, Number(url.searchParams.get('limit') || 20))
    const filtered = filterVods(url)
    const start = (page - 1) * limit
    const list = filtered.slice(start, start + limit).map((row) => withMeta({ ...row }))
    return macOk({ title: '视频管理', list, total: filtered.length, page, limit })
  }),

  http.get('/admin/spa/vod/info', async ({ request }) => {
    await withDelay(60)
    const id = Number(new URL(request.url).searchParams.get('id') || 0)
    if (id > 0) {
      const found = vods.find((row) => row.vod_id === id)
      if (!found) return macFail(0, '数据不存在')
      return macOk({ title: '视频管理', info: { ...found } })
    }
    return macOk({ title: '视频管理', info: defaultInfo() })
  }),

  http.post('/admin/vod/info', async ({ request }) => {
    await withDelay(100)
    const body = await parseBody(request)
    const id = Number(body.vod_id || 0)
    const name = String(body.vod_name || '').trim()
    if (!name) return macFail(0, '名称不能为空')
    const ts = Math.floor(Date.now() / 1000)
    const row: VodRow = {
      ...defaultInfo(),
      ...(id > 0 ? vods.find((item) => item.vod_id === id) || {} : {}),
      vod_id: id,
      type_id: Number(body.type_id ?? 1),
      type: { type_id: Number(body.type_id ?? 1), type_name: '电影' },
      vod_name: name,
      vod_sub: String(body.vod_sub || ''),
      vod_en: String(body.vod_en || ''),
      vod_status: Number(body.vod_status ?? 1),
      vod_level: Number(body.vod_level ?? 0),
      vod_lock: Number(body.vod_lock ?? 0),
      vod_isend: Number(body.vod_isend ?? 1),
      vod_copyright: Number(body.vod_copyright ?? 0),
      vod_pic: String(body.vod_pic || ''),
      vod_blurb: String(body.vod_blurb || ''),
      vod_content: String(body.vod_content || ''),
      vod_actor: String(body.vod_actor || ''),
      vod_director: String(body.vod_director || ''),
      vod_area: String(body.vod_area || ''),
      vod_lang: String(body.vod_lang || ''),
      vod_year: String(body.vod_year || ''),
      vod_play_url: String(body.vod_play_url || ''),
      vod_play_from: String(body.vod_play_from || 'm3u8'),
      vod_points_play: Number(body.vod_points_play ?? 0),
      vod_points_down: Number(body.vod_points_down ?? 0),
      vod_audit_remark: String(body.vod_audit_remark || ''),
      vod_time:
        body.uptime === '1' || body.uptime === 1 ? ts : Number(body.vod_time || ts),
      vod_time_make: id > 0 ? Number(vods.find((item) => item.vod_id === id)?.vod_time_make || 0) : 0,
      vod_recycle_time: 0,
      vod_hits: Number(body.vod_hits ?? vods.find((item) => item.vod_id === id)?.vod_hits ?? 0),
      vod_score: Number(body.vod_score ?? vods.find((item) => item.vod_id === id)?.vod_score ?? 0),
    }
    if (id > 0) {
      const idx = vods.findIndex((item) => item.vod_id === id)
      if (idx < 0) return macFail(0, '数据不存在')
      vods[idx] = { ...vods[idx], ...row, vod_id: id }
    } else {
      seed += 1
      row.vod_id = seed
      row.vod_time = ts
      vods.unshift(row)
    }
    return macOk(null, '保存成功')
  }),

  http.post('/admin/vod/del', async ({ request }) => {
    await withDelay(80)
    const body = await parseBody(request)
    const ids = normalizeIds(body.ids)
    const purge = body.purge === 1 || body.purge === '1'
    if (!ids.length) return macFail(0, '参数错误')
    if (purge) {
      vods = vods.filter((row) => !ids.includes(row.vod_id))
    } else {
      const ts = Math.floor(Date.now() / 1000)
      vods = vods.map((row) =>
        ids.includes(row.vod_id) ? { ...row, vod_recycle_time: ts } : row,
      )
    }
    return macOk(null, purge ? '删除成功' : '已移入回收站')
  }),

  http.post('/admin/vod/restore', async ({ request }) => {
    await withDelay(80)
    const ids = normalizeIds((await parseBody(request)).ids)
    if (!ids.length) return macFail(0, '参数错误')
    vods = vods.map((row) =>
      ids.includes(row.vod_id) ? { ...row, vod_recycle_time: 0 } : row,
    )
    return macOk(null, '恢复成功')
  }),

  http.post('/admin/vod/field', async ({ request }) => {
    await withDelay(80)
    const body = await parseBody(request)
    const ids = normalizeIds(body.ids)
    const col = String(body.col || '')
    const val = body.val
    const start = body.start
    const end = body.end
    const allowed = ['vod_status', 'vod_lock', 'vod_level', 'vod_hits', 'type_id', 'vod_copyright']
    if (!ids.length || !allowed.includes(col)) return macFail(0, '参数错误')
    ids.forEach((id) => {
      const idx = vods.findIndex((row) => row.vod_id === id)
      if (idx < 0) return
      if (col === 'vod_status') vods[idx].vod_status = Number(val)
      else if (col === 'vod_lock') vods[idx].vod_lock = Number(val)
      else if (col === 'vod_level') vods[idx].vod_level = Number(val)
      else if (col === 'type_id') vods[idx].type_id = Number(val)
      else if (col === 'vod_copyright') vods[idx].vod_copyright = Number(val)
      else if (col === 'vod_hits') {
        const min = Number(start || val)
        const max = Number(end || val)
        vods[idx].vod_hits = Math.floor(Math.random() * (max - min + 1)) + min
      }
    })
    return macOk(null, '保存成功')
  }),

  http.post('/admin/vod/batch', async ({ request }) => {
    await withDelay(120)
    const body = await parseBody(request)
    const hasAction =
      body.ck_del ||
      body.ck_level ||
      body.ck_status ||
      body.ck_lock ||
      body.ck_hits ||
      body.ck_points ||
      body.ck_type ||
      body.ck_tag ||
      body.ck_replace
    if (!hasAction) return macFail(0, '参数错误')

    const filtered = filterVods(
      new URL(
        `http://local/?${new URLSearchParams({
          type: String(body.type || ''),
          status: String(body.status || ''),
          level: String(body.level || ''),
          lock: String(body.lock || ''),
          pic: String(body.pic || ''),
          wd: String(body.wd || ''),
        })}`,
      ),
    )
    let affected = 0

    if (body.ck_del === '1' || body.ck_del === 1) {
      const ts = Math.floor(Date.now() / 1000)
      const ids = new Set(filtered.map((row) => row.vod_id))
      vods = vods.map((row) =>
        ids.has(row.vod_id) ? { ...row, vod_recycle_time: ts } : row,
      )
      return macOk({ affected: ids.size }, `已移入回收站 ${ids.size} 条`)
    }
    if (body.ck_del === '4' || body.ck_del === 4) {
      const ids = new Set(filtered.map((row) => row.vod_id))
      vods = vods.filter((row) => !ids.has(row.vod_id))
      return macOk({ affected: ids.size }, `已永久删除 ${ids.size} 条`)
    }

    filtered.forEach((row) => {
      const idx = vods.findIndex((item) => item.vod_id === row.vod_id)
      if (idx < 0) return
      if (body.ck_level && body.val_level) vods[idx].vod_level = Number(body.val_level)
      if (body.ck_status != null && body.val_status != null) {
        vods[idx].vod_status = Number(body.val_status)
      }
      if (body.ck_lock != null && body.val_lock != null) {
        vods[idx].vod_lock = Number(body.val_lock)
      }
      if (body.ck_hits && body.val_hits_min && body.val_hits_max) {
        const min = Number(body.val_hits_min)
        const max = Number(body.val_hits_max)
        vods[idx].vod_hits = Math.floor(Math.random() * (max - min + 1)) + min
      }
      if (body.ck_type && body.val_type) vods[idx].type_id = Number(body.val_type)
      if (body.ck_replace && body.replace_field && body.replace_search != null) {
        const field = String(body.replace_field) as keyof VodRow
        const current = String(vods[idx][field] ?? '')
        const search = String(body.replace_search)
        const withVal = String(body.replace_with ?? '')
        if (current.includes(search)) {
          ;(vods[idx] as Record<string, unknown>)[field] = current.split(search).join(withVal)
        }
      }
      affected += 1
    })
    return macOk({ affected }, `批量设置完成，影响 ${affected} 条`)
  }),
]
