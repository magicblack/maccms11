import { http } from 'msw'
import type { ArtPageItem, ArtRow, ArtTypeTreeNode } from '@/api/art'
import { macFail, macOk, withDelay } from '../utils'

let seed = 6

const now = Math.floor(Date.now() / 1000)

const typeTree: ArtTypeTreeNode[] = [
  {
    type_id: 4,
    type_name: '资讯',
    type_mid: 2,
    child: [
      { type_id: 6, type_name: '行业动态', type_mid: 2 },
      { type_id: 7, type_name: '影评', type_mid: 2 },
    ],
  },
]

const typeMap: Record<number, { type_id: number; type_name: string; type_pid: number }> = {
  4: { type_id: 4, type_name: '资讯', type_pid: 0 },
  6: { type_id: 6, type_name: '行业动态', type_pid: 4 },
  7: { type_id: 7, type_name: '影评', type_pid: 4 },
}

let arts: ArtRow[] = [
  {
    art_id: 1,
    type_id: 6,
    art_name: 'CMS 入门指南',
    art_sub: '新手必读',
    art_en: 'cms-guide',
    art_letter: 'C',
    art_status: 1,
    art_level: 9,
    art_lock: 0,
    art_color: '#1890ff',
    art_tag: '教程,入门',
    art_class: '教程',
    art_blurb: '苹果 CMS 后台入门说明。',
    art_remarks: '首页推荐',
    art_pic: '/upload/art/guide.jpg',
    art_rel_vod: '1,2',
    art_rel_art: '',
    art_hits: 5200,
    art_hits_month: 1200,
    art_hits_week: 380,
    art_hits_day: 56,
    art_score: 8.6,
    art_score_all: 860,
    art_score_num: 100,
    art_up: 120,
    art_down: 3,
    art_author: '编辑部',
    art_from: '原创',
    art_time: now - 86400 * 3,
    art_time_make: now - 86400 * 3,
    art_recycle_time: 0,
    seo_ai_status: 1,
  },
  {
    art_id: 2,
    type_id: 7,
    art_name: '待审核影评稿',
    art_sub: '',
    art_en: 'pending-review',
    art_letter: 'D',
    art_status: 0,
    art_level: 2,
    art_lock: 0,
    art_tag: '影评',
    art_blurb: '一篇待审核的文章。',
    art_hits: 120,
    art_hits_month: 40,
    art_hits_week: 12,
    art_hits_day: 2,
    art_score: 7.2,
    art_score_all: 72,
    art_score_num: 10,
    art_author: '影迷',
    art_time: now - 3600,
    art_time_make: 0,
    art_recycle_time: 0,
    seo_ai_status: 0,
  },
  {
    art_id: 3,
    type_id: 6,
    art_name: '已锁定维护公告',
    art_sub: '系统',
    art_status: 1,
    art_level: 1,
    art_lock: 1,
    art_blurb: '维护期间请勿编辑。',
    art_hits: 890,
    art_hits_month: 200,
    art_hits_week: 50,
    art_hits_day: 8,
    art_score: 6.5,
    art_author: '管理员',
    art_time: now - 86400,
    art_time_make: now - 86400 * 2,
    art_recycle_time: 0,
    seo_ai_status: 2,
  },
  {
    art_id: 4,
    type_id: 4,
    art_name: '重名测试文章',
    art_sub: 'A',
    art_status: 1,
    art_level: 0,
    art_lock: 0,
    art_hits: 50,
    art_author: '测试',
    art_time: now - 7200,
    art_time_make: now - 7200,
    art_recycle_time: 0,
  },
  {
    art_id: 5,
    type_id: 4,
    art_name: '重名测试文章',
    art_sub: 'B',
    art_status: 1,
    art_level: 0,
    art_lock: 0,
    art_hits: 30,
    art_author: '测试',
    art_time: now - 3600,
    art_time_make: now - 3600,
    art_recycle_time: 0,
  },
]

const pageContent: Record<number, ArtPageItem[]> = {
  1: [
    { page: 1, title: '第一章', note: '', content: '<p>欢迎使用苹果 CMS。</p>' },
    { page: 2, title: '第二章', note: '进阶', content: '<p>更多配置说明。</p>' },
  ],
  2: [{ page: 1, title: '', note: '', content: '<p>待审核正文。</p>' }],
  3: [{ page: 1, title: '', note: '', content: '<p>维护公告正文。</p>' }],
}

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

function attachType(row: ArtRow): ArtRow {
  const typeId = Number(row.type_id || 0)
  const type = typeMap[typeId]
  const timeMake = Number(row.art_time_make || 0)
  const time = Number(row.art_time || 0)
  return {
    ...row,
    type: type ? { type_id: type.type_id, type_name: type.type_name } : undefined,
    ismake: timeMake >= time ? 1 : 0,
    seo_ai_status: Number(row.seo_ai_status || 0),
  }
}

function defaultInfo(): Partial<ArtRow> {
  return {
    art_id: 0,
    type_id: 0,
    art_name: '',
    art_sub: '',
    art_en: '',
    art_letter: '',
    art_status: 1,
    art_level: 0,
    art_lock: 0,
    art_color: '',
    art_tag: '',
    art_class: '',
    art_blurb: '',
    art_remarks: '',
    art_pic: '',
    art_pic_thumb: '',
    art_pic_slide: '',
    art_rel_vod: '',
    art_rel_art: '',
    art_hits: 0,
    art_hits_month: 0,
    art_hits_week: 0,
    art_hits_day: 0,
    art_score: 0,
    art_score_all: 0,
    art_score_num: 0,
    art_up: 0,
    art_down: 0,
    art_points: 0,
    art_points_detail: 0,
    art_tpl: '',
    art_author: '',
    art_from: '',
    art_jumpurl: '',
    art_pwd: '',
    art_pwd_url: '',
  }
}

function filterArts(params: URLSearchParams): ArtRow[] {
  const recycle = params.get('recycle') === '1'
  const repeat = params.get('repeat') === '1'
  const wd = (params.get('wd') || '').trim().toLowerCase()
  const status = params.get('status')
  const lock = params.get('lock')
  const level = params.get('level')
  const type = params.get('type')
  const pic = params.get('pic')
  const order = params.get('order') || 'art_time'

  let filtered = arts.filter((row) => {
    const inRecycle = Number(row.art_recycle_time || 0) > 0
    if (recycle !== inRecycle) return false
    if (status === '0' || status === '1') {
      if (String(row.art_status) !== status) return false
    }
    if (lock === '0' || lock === '1') {
      if (String(row.art_lock || 0) !== lock) return false
    }
    if (level) {
      if (String(row.art_level) !== level) return false
    }
    if (type) {
      const tid = Number(type)
      if (Number(row.type_id) !== tid && Number(row.type_id_1) !== tid) return false
    }
    if (pic === '1' && String(row.art_pic || '').trim() !== '') return false
    if (pic === '2' && !String(row.art_pic || '').startsWith('http')) return false
    if (pic === '3' && !String(row.art_pic || '').includes('#err')) return false
    if (wd && !String(row.art_name || '').toLowerCase().includes(wd)) return false
    return true
  })

  if (repeat) {
    const nameCount: Record<string, number> = {}
    for (const row of filtered) {
      const name = String(row.art_name || '')
      nameCount[name] = (nameCount[name] || 0) + 1
    }
    filtered = filtered.filter((row) => (nameCount[String(row.art_name || '')] || 0) > 1)
    filtered.sort((a, b) => String(a.art_name).localeCompare(String(b.art_name)))
  } else {
    const sortKey = order as keyof ArtRow
    filtered.sort((a, b) => Number(b[sortKey] || 0) - Number(a[sortKey] || 0))
  }

  return filtered
}

function collectPageList(body: Record<string, unknown>): ArtPageItem[] {
  const titles = body['art_title[]'] || body.art_title
  const notes = body['art_note[]'] || body.art_note
  const contents = body['art_content[]'] || body.art_content
  const titleArr = Array.isArray(titles) ? titles : titles ? [titles] : ['']
  const noteArr = Array.isArray(notes) ? notes : notes ? [notes] : ['']
  const contentArr = Array.isArray(contents) ? contents : contents ? [contents] : ['']
  const max = Math.max(titleArr.length, noteArr.length, contentArr.length, 1)
  const pages: ArtPageItem[] = []
  for (let i = 0; i < max; i++) {
    pages.push({
      page: i + 1,
      title: String(titleArr[i] || ''),
      note: String(noteArr[i] || ''),
      content: String(contentArr[i] || ''),
    })
  }
  return pages
}

export const artHandlers = [
  http.get('/admin/spa/art', async ({ request }) => {
    await withDelay(80)
    const url = new URL(request.url)
    const page = Math.max(1, Number(url.searchParams.get('page') || 1))
    const limit = Math.max(1, Number(url.searchParams.get('limit') || 20))
    const filtered = filterArts(url.searchParams)
    const total = filtered.length
    const start = (page - 1) * limit
    const list = filtered.slice(start, start + limit).map((row) => attachType({ ...row }))

    return macOk({
      title: '文章管理',
      list,
      total,
      page,
      limit,
      type_tree: typeTree,
    })
  }),

  http.get('/admin/spa/art/info', async ({ request }) => {
    await withDelay(60)
    const url = new URL(request.url)
    const id = Number(url.searchParams.get('id') || 0)
    if (id > 0) {
      const found = arts.find((row) => row.art_id === id)
      if (!found) return macFail(0, '数据不存在')
      return macOk({
        title: '文章管理',
        info: { ...found },
        art_page_list: pageContent[id] || [{ page: 1, title: '', note: '', content: '' }],
        seo_ai_status: Number(found.seo_ai_status || 0),
        type_tree: typeTree,
      })
    }
    return macOk({
      title: '文章管理',
      info: defaultInfo(),
      art_page_list: [{ page: 1, title: '', note: '', content: '' }],
      seo_ai_status: 0,
      type_tree: typeTree,
    })
  }),

  http.post('/admin/art/info', async ({ request }) => {
    await withDelay(100)
    const body = await parseBody(request)
    const id = Number(body.art_id || 0)
    const name = String(body.art_name || '').trim()
    if (!name) return macFail(0, '名称不能为空')

    const ts = Math.floor(Date.now() / 1000)
    const pages = collectPageList(body)
    const row: ArtRow = {
      ...defaultInfo(),
      ...(id > 0 ? arts.find((item) => item.art_id === id) || {} : {}),
      art_id: id,
      type_id: Number(body.type_id || 0),
      art_name: name,
      art_sub: String(body.art_sub || ''),
      art_en: String(body.art_en || ''),
      art_letter: String(body.art_letter || ''),
      art_status: Number(body.art_status ?? 1),
      art_level: Number(body.art_level ?? 0),
      art_lock: Number(body.art_lock ?? 0),
      art_color: String(body.art_color || ''),
      art_tag: String(body.art_tag || ''),
      art_class: String(body.art_class || ''),
      art_blurb: String(body.art_blurb || ''),
      art_remarks: String(body.art_remarks || ''),
      art_pic: String(body.art_pic || ''),
      art_pic_thumb: String(body.art_pic_thumb || ''),
      art_pic_slide: String(body.art_pic_slide || ''),
      art_rel_vod: String(body.art_rel_vod || ''),
      art_rel_art: String(body.art_rel_art || ''),
      art_hits: Number(body.art_hits ?? 0),
      art_hits_month: Number(body.art_hits_month ?? 0),
      art_hits_week: Number(body.art_hits_week ?? 0),
      art_hits_day: Number(body.art_hits_day ?? 0),
      art_score: Number(body.art_score ?? 0),
      art_score_all: Number(body.art_score_all ?? 0),
      art_score_num: Number(body.art_score_num ?? 0),
      art_up: Number(body.art_up ?? 0),
      art_down: Number(body.art_down ?? 0),
      art_points: Number(body.art_points ?? 0),
      art_points_detail: Number(body.art_points_detail ?? 0),
      art_tpl: String(body.art_tpl || ''),
      art_author: String(body.art_author || ''),
      art_from: String(body.art_from || ''),
      art_jumpurl: String(body.art_jumpurl || ''),
      art_pwd: String(body.art_pwd || ''),
      art_pwd_url: String(body.art_pwd_url || ''),
      art_time:
        body.uptime === '1' || body.uptime === 1
          ? ts
          : Number(body.art_time || (id > 0 ? arts.find((item) => item.art_id === id)?.art_time : ts) || ts),
      art_time_make:
        id > 0 ? Number(arts.find((item) => item.art_id === id)?.art_time_make || 0) : 0,
      art_recycle_time: 0,
    }

    if (id > 0) {
      const idx = arts.findIndex((item) => item.art_id === id)
      if (idx < 0) return macFail(0, '数据不存在')
      arts[idx] = { ...arts[idx], ...row, art_id: id }
      pageContent[id] = pages
    } else {
      seed += 1
      row.art_id = seed
      row.art_time = ts
      arts.unshift(row)
      pageContent[row.art_id] = pages
    }
    return macOk(null, '保存成功')
  }),

  http.post('/admin/art/del', async ({ request }) => {
    await withDelay(80)
    const body = await parseBody(request)
    if (body.repeat === '1' || body.repeat === 1) {
      const retain = String(body.retain || 'min')
      const grouped: Record<string, number[]> = {}
      for (const row of arts) {
        const name = String(row.art_name || '')
        if (!grouped[name]) grouped[name] = []
        grouped[name].push(row.art_id)
      }
      const removeIds = new Set<number>()
      for (const ids of Object.values(grouped)) {
        if (ids.length < 2) continue
        const sorted = [...ids].sort((a, b) => a - b)
        const keep = retain === 'max' ? sorted[sorted.length - 1] : sorted[0]
        for (const id of ids) {
          if (id !== keep) removeIds.add(id)
        }
      }
      arts = arts.filter((row) => !removeIds.has(row.art_id))
      return macOk(null, '删除成功')
    }

    const ids = normalizeIds(body.ids)
    if (!ids.length) return macFail(0, '参数错误')
    const purge = body.purge === '1' || body.purge === 1
    if (purge) {
      arts = arts.filter((row) => !ids.includes(row.art_id))
    } else {
      const ts = Math.floor(Date.now() / 1000)
      arts = arts.map((row) =>
        ids.includes(row.art_id) ? { ...row, art_recycle_time: ts } : row,
      )
    }
    return macOk(null, '删除成功')
  }),

  http.post('/admin/art/restore', async ({ request }) => {
    await withDelay(80)
    const body = await parseBody(request)
    const ids = normalizeIds(body.ids)
    if (!ids.length) return macFail(0, '参数错误')
    arts = arts.map((row) =>
      ids.includes(row.art_id) ? { ...row, art_recycle_time: 0 } : row,
    )
    return macOk(null, '还原成功')
  }),

  http.post('/admin/art/field', async ({ request }) => {
    await withDelay(80)
    const body = await parseBody(request)
    const ids = normalizeIds(body.ids)
    const col = String(body.col || '')
    const val = body.val
    const start = body.start
    const end = body.end
    if (!ids.length || !['art_status', 'art_lock', 'art_level', 'art_hits', 'type_id'].includes(col)) {
      return macFail(0, '参数错误')
    }
    ids.forEach((id) => {
      const idx = arts.findIndex((row) => row.art_id === id)
      if (idx < 0) return
      if (start != null && start !== '') {
        const min = Number(start)
        const max = Number(end || 9999)
        ;(arts[idx] as Record<string, unknown>)[col] = Math.floor(Math.random() * (max - min + 1)) + min
      } else if (col === 'type_id') {
        const typeId = Number(val)
        arts[idx].type_id = typeId
        arts[idx].type_id_1 = typeMap[typeId]?.type_pid || 0
      } else {
        arts[idx][col as keyof ArtRow] = val as never
      }
    })
    return macOk(null, '保存成功')
  }),

  http.post('/admin/art/batch', async ({ request }) => {
    await withDelay(120)
    const body = await parseBody(request)
    const page = Math.max(1, Number(body.page || 1))
    const limit = Math.max(1, Number(body.limit || 100))
    const total = Number(body.total || 0)
    const whereParams = new URLSearchParams()
    for (const key of ['type', 'status', 'level', 'lock', 'pic', 'wd', 'recycle']) {
      if (body[key] != null && body[key] !== '') whereParams.set(key, String(body[key]))
    }
    const matched = filterArts(whereParams)

    if (body.ck_del === '1' || body.ck_del === 1) {
      const ts = Math.floor(Date.now() / 1000)
      const ids = new Set(matched.map((row) => row.art_id))
      arts = arts.map((row) => (ids.has(row.art_id) ? { ...row, art_recycle_time: ts } : row))
      return macOk({ done: true, message: '批量移入回收站完成' })
    }
    if (body.ck_del === '4' || body.ck_del === 4) {
      const ids = new Set(matched.map((row) => row.art_id))
      arts = arts.filter((row) => !ids.has(row.art_id))
      return macOk({ done: true, message: '批量永久删除完成' })
    }

    const hasOp =
      body.ck_level ||
      body.ck_status ||
      body.ck_lock ||
      body.ck_hits ||
      body.ck_type ||
      body.ck_replace
    if (!hasOp) return macFail(0, '参数错误')

    const count = total || matched.length
    const pageCount = Math.max(1, Math.ceil(count / limit))
    if (page > pageCount) {
      return macOk({ done: true, message: '批量设置完成' })
    }

    const slice = matched.slice((page - 1) * limit, page * limit)
    slice.forEach((row) => {
      const idx = arts.findIndex((item) => item.art_id === row.art_id)
      if (idx < 0) return
      if (body.ck_level && body.val_level) arts[idx].art_level = Number(body.val_level)
      if (body.ck_status !== undefined && body.val_status !== undefined && body.ck_status) {
        arts[idx].art_status = Number(body.val_status)
      }
      if (body.ck_lock !== undefined && body.val_lock !== undefined && body.ck_lock) {
        arts[idx].art_lock = Number(body.val_lock)
      }
      if (body.ck_hits && body.val_hits_min && body.val_hits_max) {
        const min = Number(body.val_hits_min)
        const max = Number(body.val_hits_max)
        arts[idx].art_hits = Math.floor(Math.random() * (max - min + 1)) + min
      }
      if (body.ck_type && body.val_type) {
        const typeId = Number(body.val_type)
        arts[idx].type_id = typeId
        arts[idx].type_id_1 = typeMap[typeId]?.type_pid || 0
      }
      if (body.ck_replace && body.replace_field && body.replace_search != null) {
        const field = String(body.replace_field)
        const search = String(body.replace_search)
        const withStr = String(body.replace_with || '')
        const current = String((arts[idx] as Record<string, unknown>)[field] || '')
        ;(arts[idx] as Record<string, unknown>)[field] = current.split(search).join(withStr)
      }
    })

    return macOk({
      done: page >= pageCount,
      message: `已处理第 ${page}/${pageCount} 批`,
      page: page + 1,
      total: count,
      page_count: pageCount,
    })
  }),

  http.post('/admin/art/aiSeoGenerate', async ({ request }) => {
    await withDelay(100)
    const body = await parseBody(request)
    const id = Number(body.id || 0)
    if (id <= 0) return macFail(0, '参数错误')
    const idx = arts.findIndex((row) => row.art_id === id)
    if (idx < 0) return macFail(0, '数据不存在')
    arts[idx].seo_ai_status = 1
    return macOk({ seo_status: 1 }, '保存成功')
  }),
]
