import { http } from 'msw'
import type { MangaRow } from '@/api/manga'
import { macFail, macOk, withDelay } from '../utils'

let seed = 4
const now = Math.floor(Date.now() / 1000)

let mangas: MangaRow[] = [
  {
    manga_id: 1,
    type_id: 5,
    type: { type_id: 5, type_name: '漫画' },
    manga_name: '海贼王',
    manga_sub: 'ONE PIECE',
    manga_en: 'one-piece',
    manga_letter: 'H',
    manga_status: 1,
    manga_level: 9,
    manga_lock: 0,
    manga_author: '尾田荣一郎',
    manga_from: '少年Jump',
    manga_hits: 125000,
    manga_hits_month: 8200,
    manga_hits_week: 2100,
    manga_hits_day: 380,
    manga_score: 9.6,
    manga_score_all: 960,
    manga_score_num: 100,
    manga_up: 5200,
    manga_down: 120,
    manga_points: 0,
    manga_pic: '/upload/manga/op.jpg',
    manga_chapter_url: '第1话$https://img.example.com/1.jpg#第2话$https://img.example.com/2.jpg',
    manga_tag: '热血,冒险',
    manga_blurb: '路飞追寻大秘宝的冒险故事。',
    manga_content: '<p>大海贼时代...</p>',
    manga_time: now - 86400,
    manga_time_make: now - 86400,
    manga_recycle_time: 0,
    ismake: 1,
    seo_ai_status: 1,
  },
  {
    manga_id: 2,
    type_id: 5,
    type: { type_id: 5, type_name: '漫画' },
    manga_name: '火影忍者',
    manga_sub: 'NARUTO',
    manga_en: 'naruto',
    manga_letter: 'H',
    manga_status: 1,
    manga_level: 3,
    manga_lock: 1,
    manga_author: '岸本齐史',
    manga_from: '少年Jump',
    manga_hits: 98000,
    manga_hits_month: 5100,
    manga_hits_week: 1200,
    manga_hits_day: 210,
    manga_score: 9.2,
    manga_score_all: 920,
    manga_score_num: 100,
    manga_up: 4100,
    manga_down: 80,
    manga_points: 5,
    manga_pic: 'https://cdn.example.com/naruto.jpg',
    manga_chapter_url: '',
    manga_tag: '忍者,热血',
    manga_blurb: '漩涡鸣人的成长之路。',
    manga_content: '<p>木叶村...</p>',
    manga_time: now - 172800,
    manga_time_make: now - 172800,
    manga_recycle_time: 0,
    ismake: 1,
    seo_ai_status: 0,
  },
  {
    manga_id: 3,
    type_id: 5,
    type: { type_id: 5, type_name: '漫画' },
    manga_name: '待审核漫画',
    manga_sub: '',
    manga_en: 'pending-manga',
    manga_letter: 'D',
    manga_status: 0,
    manga_level: 0,
    manga_lock: 0,
    manga_author: 'Mock作者',
    manga_from: '',
    manga_hits: 0,
    manga_hits_month: 0,
    manga_hits_week: 0,
    manga_hits_day: 0,
    manga_score: 0,
    manga_score_all: 0,
    manga_score_num: 0,
    manga_up: 0,
    manga_down: 0,
    manga_points: 10,
    manga_pic: '',
    manga_chapter_url: '第1话$https://img.example.com/a.jpg',
    manga_tag: '',
    manga_blurb: '',
    manga_content: '',
    manga_time: now - 3600,
    manga_time_make: 0,
    manga_recycle_time: 0,
    ismake: 0,
    seo_ai_status: 2,
  },
  {
    manga_id: 4,
    type_id: 5,
    type: { type_id: 5, type_name: '漫画' },
    manga_name: '回收站漫画',
    manga_sub: '',
    manga_en: 'recycled',
    manga_letter: 'H',
    manga_status: 1,
    manga_level: 0,
    manga_lock: 0,
    manga_author: '',
    manga_from: '',
    manga_hits: 100,
    manga_hits_month: 10,
    manga_hits_week: 5,
    manga_hits_day: 1,
    manga_score: 5,
    manga_score_all: 50,
    manga_score_num: 10,
    manga_up: 1,
    manga_down: 0,
    manga_points: 0,
    manga_pic: '/upload/manga/err#err.jpg',
    manga_chapter_url: '',
    manga_tag: '',
    manga_blurb: '已回收',
    manga_content: '',
    manga_time: now - 7200,
    manga_time_make: 0,
    manga_recycle_time: now - 1800,
    ismake: 0,
    seo_ai_status: 0,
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

function defaultInfo(): Partial<MangaRow> {
  return {
    manga_id: 0,
    type_id: 5,
    manga_name: '',
    manga_sub: '',
    manga_en: '',
    manga_letter: '',
    manga_status: 1,
    manga_level: 0,
    manga_lock: 0,
    manga_color: '',
    manga_rel_vod: '',
    manga_rel_manga: '',
    manga_pic: '',
    manga_pic_thumb: '',
    manga_pic_slide: '',
    manga_tag: '',
    manga_remarks: '',
    manga_class: '',
    manga_blurb: '',
    manga_content: '',
    manga_chapter_from: '',
    manga_chapter_url: '',
    manga_author: '',
    manga_from: '',
    manga_hits: 0,
    manga_hits_month: 0,
    manga_hits_week: 0,
    manga_hits_day: 0,
    manga_score: 0,
    manga_score_all: 0,
    manga_score_num: 0,
    manga_up: 0,
    manga_down: 0,
    manga_points: 0,
    manga_title: '',
    manga_key: '',
    manga_des: '',
  }
}

function withIsmake(row: MangaRow): MangaRow {
  const timeMake = Number(row.manga_time_make || 0)
  const time = Number(row.manga_time || 0)
  return {
    ...row,
    ismake: timeMake >= time ? 1 : 0,
  }
}

function filterMangas(url: URL): MangaRow[] {
  const wd = (url.searchParams.get('wd') || '').trim().toLowerCase()
  const status = url.searchParams.get('status')
  const level = url.searchParams.get('level')
  const lock = url.searchParams.get('lock')
  const pic = url.searchParams.get('pic')
  const recycle = url.searchParams.get('recycle')
  const repeat = url.searchParams.get('repeat')
  const urlFilter = url.searchParams.get('url')
  const points = url.searchParams.get('points')
  const type = url.searchParams.get('type')

  let filtered = [...mangas]
  if (recycle === '1') {
    filtered = filtered.filter((row) => Number(row.manga_recycle_time || 0) > 0)
  } else {
    filtered = filtered.filter((row) => Number(row.manga_recycle_time || 0) === 0)
  }
  if (status === '0' || status === '1') {
    filtered = filtered.filter((row) => String(row.manga_status) === status)
  }
  if (level) {
    filtered = filtered.filter((row) => String(row.manga_level) === level)
  }
  if (lock === '0' || lock === '1') {
    filtered = filtered.filter((row) => String(row.manga_lock) === lock)
  }
  if (type) {
    filtered = filtered.filter((row) => String(row.type_id) === type)
  }
  if (pic === '1') {
    filtered = filtered.filter((row) => !row.manga_pic)
  } else if (pic === '2') {
    filtered = filtered.filter((row) => String(row.manga_pic || '').startsWith('http'))
  } else if (pic === '3') {
    filtered = filtered.filter((row) => String(row.manga_pic || '').includes('#err'))
  }
  if (urlFilter === '1') {
    filtered = filtered.filter((row) => !row.manga_chapter_url)
  }
  if (points === '1') {
    filtered = filtered.filter((row) => Number(row.manga_points || 0) > 0)
  }
  if (repeat === '1') {
    const names = new Set<string>()
    const dupNames = new Set<string>()
    filtered.forEach((row) => {
      const name = row.manga_name.toLowerCase()
      if (names.has(name)) dupNames.add(name)
      names.add(name)
    })
    filtered = filtered.filter((row) => dupNames.has(row.manga_name.toLowerCase()))
  }
  if (wd) {
    filtered = filtered.filter((row) => row.manga_name.toLowerCase().includes(wd))
  }
  filtered.sort((a, b) => Number(b.manga_time || 0) - Number(a.manga_time || 0))
  return filtered
}

export const mangaHandlers = [
  http.get('/admin/spa/manga', async ({ request }) => {
    await withDelay(80)
    const url = new URL(request.url)
    const page = Math.max(1, Number(url.searchParams.get('page') || 1))
    const limit = Math.max(1, Number(url.searchParams.get('limit') || 20))
    const filtered = filterMangas(url)
    const total = filtered.length
    const start = (page - 1) * limit
    const list = filtered.slice(start, start + limit).map((row) => withIsmake({ ...row }))
    return macOk({
      title: '漫画管理',
      list,
      total,
      page,
      limit,
    })
  }),

  http.get('/admin/spa/manga/info', async ({ request }) => {
    await withDelay(60)
    const url = new URL(request.url)
    const id = Number(url.searchParams.get('id') || 0)
    if (id > 0) {
      const found = mangas.find((row) => row.manga_id === id)
      if (!found) return macFail(0, '数据不存在')
      return macOk({ title: '漫画管理', info: { ...found } })
    }
    return macOk({ title: '漫画管理', info: defaultInfo() })
  }),

  http.post('/admin/manga/info', async ({ request }) => {
    await withDelay(100)
    const body = await parseBody(request)
    const id = Number(body.manga_id || 0)
    const name = String(body.manga_name || '').trim()
    if (!name) return macFail(0, '名称不能为空')

    const ts = Math.floor(Date.now() / 1000)
    const row: MangaRow = {
      ...defaultInfo(),
      ...(id > 0 ? mangas.find((item) => item.manga_id === id) || {} : {}),
      manga_id: id,
      type_id: Number(body.type_id ?? 5),
      type: { type_id: Number(body.type_id ?? 5), type_name: '漫画' },
      manga_name: name,
      manga_sub: String(body.manga_sub || ''),
      manga_en: String(body.manga_en || ''),
      manga_letter: String(body.manga_letter || ''),
      manga_status: Number(body.manga_status ?? 1),
      manga_level: Number(body.manga_level ?? 0),
      manga_lock: Number(body.manga_lock ?? 0),
      manga_color: String(body.manga_color || ''),
      manga_rel_vod: String(body.manga_rel_vod || ''),
      manga_rel_manga: String(body.manga_rel_manga || ''),
      manga_pic: String(body.manga_pic || ''),
      manga_pic_thumb: String(body.manga_pic_thumb || ''),
      manga_pic_slide: String(body.manga_pic_slide || ''),
      manga_tag: String(body.manga_tag || ''),
      manga_remarks: String(body.manga_remarks || ''),
      manga_class: String(body.manga_class || ''),
      manga_blurb: String(body.manga_blurb || ''),
      manga_content: String(body.manga_content || ''),
      manga_chapter_from: String(body.manga_chapter_from || ''),
      manga_chapter_url: String(body.manga_chapter_url || ''),
      manga_author: String(body.manga_author || ''),
      manga_from: String(body.manga_from || ''),
      manga_hits: Number(body.manga_hits ?? 0),
      manga_hits_month: Number(body.manga_hits_month ?? 0),
      manga_hits_week: Number(body.manga_hits_week ?? 0),
      manga_hits_day: Number(body.manga_hits_day ?? 0),
      manga_score: Number(body.manga_score ?? 0),
      manga_score_all: Number(body.manga_score_all ?? 0),
      manga_score_num: Number(body.manga_score_num ?? 0),
      manga_up: Number(body.manga_up ?? 0),
      manga_down: Number(body.manga_down ?? 0),
      manga_points: Number(body.manga_points ?? 0),
      manga_title: String(body.manga_title || ''),
      manga_key: String(body.manga_key || ''),
      manga_des: String(body.manga_des || ''),
      manga_time:
        body.uptime === '1' || body.uptime === 1
          ? ts
          : Number(body.manga_time || ts),
      manga_time_make:
        id > 0 ? Number(mangas.find((item) => item.manga_id === id)?.manga_time_make || 0) : 0,
      manga_recycle_time: 0,
    }

    if (id > 0) {
      const idx = mangas.findIndex((item) => item.manga_id === id)
      if (idx < 0) return macFail(0, '数据不存在')
      mangas[idx] = { ...mangas[idx], ...row, manga_id: id }
    } else {
      seed += 1
      row.manga_id = seed
      row.manga_time = ts
      mangas.unshift(row)
    }
    return macOk(null, '保存成功')
  }),

  http.post('/admin/manga/del', async ({ request }) => {
    await withDelay(80)
    const body = await parseBody(request)
    const ids = normalizeIds(body.ids)
    const purge = body.purge === 1 || body.purge === '1'
    if (!ids.length) return macFail(0, '参数错误')
    if (purge) {
      mangas = mangas.filter((row) => !ids.includes(row.manga_id))
    } else {
      const ts = Math.floor(Date.now() / 1000)
      mangas = mangas.map((row) =>
        ids.includes(row.manga_id) ? { ...row, manga_recycle_time: ts } : row,
      )
    }
    return macOk(null, purge ? '删除成功' : '已移入回收站')
  }),

  http.post('/admin/manga/restore', async ({ request }) => {
    await withDelay(80)
    const body = await parseBody(request)
    const ids = normalizeIds(body.ids)
    if (!ids.length) return macFail(0, '参数错误')
    mangas = mangas.map((row) =>
      ids.includes(row.manga_id) ? { ...row, manga_recycle_time: 0 } : row,
    )
    return macOk(null, '恢复成功')
  }),

  http.post('/admin/manga/field', async ({ request }) => {
    await withDelay(80)
    const body = await parseBody(request)
    const ids = normalizeIds(body.ids)
    const col = String(body.col || '')
    const val = body.val
    const start = body.start
    const end = body.end
    if (!ids.length || !['manga_status', 'manga_lock', 'manga_level', 'manga_hits', 'type_id'].includes(col)) {
      return macFail(0, '参数错误')
    }
    ids.forEach((id) => {
      const idx = mangas.findIndex((row) => row.manga_id === id)
      if (idx < 0) return
      if (col === 'manga_status') mangas[idx].manga_status = Number(val)
      else if (col === 'manga_lock') mangas[idx].manga_lock = Number(val)
      else if (col === 'manga_level') mangas[idx].manga_level = Number(val)
      else if (col === 'type_id') mangas[idx].type_id = Number(val)
      else if (col === 'manga_hits') {
        const min = Number(start || val)
        const max = Number(end || val)
        mangas[idx].manga_hits = Math.floor(Math.random() * (max - min + 1)) + min
      }
    })
    return macOk(null, '保存成功')
  }),

  http.post('/admin/manga/batch', async ({ request }) => {
    await withDelay(120)
    const body = await parseBody(request)
    const hasAction =
      body.ck_del ||
      body.ck_level ||
      body.ck_status ||
      body.ck_lock ||
      body.ck_hits ||
      body.ck_type ||
      body.ck_replace
    if (!hasAction) return macFail(0, '参数错误')

    const filtered = filterMangas(
      new URL(`http://local/?${new URLSearchParams({
        type: String(body.type || ''),
        status: String(body.status || ''),
        level: String(body.level || ''),
        lock: String(body.lock || ''),
        pic: String(body.pic || ''),
        wd: String(body.wd || ''),
        recycle: String(body.recycle || ''),
      })}`),
    )
    let affected = 0

    if (body.ck_del === '1' || body.ck_del === 1) {
      const ts = Math.floor(Date.now() / 1000)
      const ids = new Set(filtered.map((row) => row.manga_id))
      mangas = mangas.map((row) =>
        ids.has(row.manga_id) ? { ...row, manga_recycle_time: ts } : row,
      )
      affected = ids.size
      return macOk({ affected }, `已移入回收站 ${affected} 条`)
    }
    if (body.ck_del === '4' || body.ck_del === 4) {
      const ids = new Set(filtered.map((row) => row.manga_id))
      mangas = mangas.filter((row) => !ids.has(row.manga_id))
      affected = ids.size
      return macOk({ affected }, `已永久删除 ${affected} 条`)
    }

    filtered.forEach((row) => {
      const idx = mangas.findIndex((item) => item.manga_id === row.manga_id)
      if (idx < 0) return
      if (body.ck_level && body.val_level) mangas[idx].manga_level = Number(body.val_level)
      if (body.ck_status != null && body.val_status != null) {
        mangas[idx].manga_status = Number(body.val_status)
      }
      if (body.ck_lock != null && body.val_lock != null) {
        mangas[idx].manga_lock = Number(body.val_lock)
      }
      if (body.ck_hits && body.val_hits_min && body.val_hits_max) {
        const min = Number(body.val_hits_min)
        const max = Number(body.val_hits_max)
        mangas[idx].manga_hits = Math.floor(Math.random() * (max - min + 1)) + min
      }
      if (body.ck_type && body.val_type) mangas[idx].type_id = Number(body.val_type)
      if (body.ck_replace && body.replace_field && body.replace_search != null) {
        const field = String(body.replace_field) as keyof MangaRow
        const current = String(mangas[idx][field] ?? '')
        const search = String(body.replace_search)
        const withVal = String(body.replace_with ?? '')
        if (current.includes(search)) {
          ;(mangas[idx] as Record<string, unknown>)[field] = current.split(search).join(withVal)
        }
      }
      affected += 1
    })
    return macOk({ affected }, `批量设置完成，影响 ${affected} 条`)
  }),
]
