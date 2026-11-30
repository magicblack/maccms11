import { http } from 'msw'
import { TYPE_MID_OPTIONS, type TypeRow } from '@/api/type'
import { macFail, macOk, withDelay } from '../utils'

let seed = 5

let types: TypeRow[] = [
  {
    type_id: 1,
    type_pid: 0,
    type_name: '电影',
    type_en: 'dianying',
    type_sort: 1,
    type_mid: 1,
    type_status: 1,
    type_tpl: 'type.html',
    type_tpl_list: 'show.html',
    type_tpl_detail: 'detail.html',
    type_tpl_play: 'play.html',
    type_tpl_down: 'down.html',
    type_logo: '',
    type_pic: '',
    type_jumpurl: '',
    cc: 12,
  },
  {
    type_id: 2,
    type_pid: 1,
    type_name: '动作片',
    type_en: 'dongzuopian',
    type_sort: 1,
    type_mid: 1,
    type_status: 1,
    type_tpl: 'type.html',
    type_tpl_list: 'show.html',
    type_tpl_detail: 'detail.html',
    type_tpl_play: 'play.html',
    type_tpl_down: 'down.html',
    cc: 5,
  },
  {
    type_id: 3,
    type_pid: 1,
    type_name: '喜剧片',
    type_en: 'xijupian',
    type_sort: 2,
    type_mid: 1,
    type_status: 1,
    type_tpl: 'type.html',
    type_tpl_list: 'show.html',
    type_tpl_detail: 'detail.html',
    type_tpl_play: 'play.html',
    type_tpl_down: 'down.html',
    cc: 7,
  },
  {
    type_id: 4,
    type_pid: 0,
    type_name: '资讯',
    type_en: 'zixun',
    type_sort: 2,
    type_mid: 2,
    type_status: 1,
    type_tpl: 'art_type.html',
    type_tpl_list: 'art_show.html',
    type_tpl_detail: 'art_detail.html',
    cc: 3,
  },
  {
    type_id: 5,
    type_pid: 0,
    type_name: '漫画',
    type_en: 'manhua',
    type_sort: 3,
    type_mid: 12,
    type_status: 0,
    type_tpl: 'manga_type.html',
    type_tpl_list: 'manga_show.html',
    type_tpl_detail: 'manga_detail.html',
    cc: 0,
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

function emptyType(partial: Partial<TypeRow> = {}): TypeRow {
  return {
    type_id: 0,
    type_pid: 0,
    type_name: '',
    type_en: '',
    type_sort: 0,
    type_mid: 1,
    type_status: 1,
    type_tpl: 'type.html',
    type_tpl_list: 'show.html',
    type_tpl_detail: 'detail.html',
    type_tpl_play: 'play.html',
    type_tpl_down: 'down.html',
    type_logo: '',
    type_pic: '',
    type_jumpurl: '',
    cc: 0,
    ...partial,
  }
}

function toTree(): TypeRow[] {
  const roots = types
    .filter((t) => Number(t.type_pid) === 0)
    .sort((a, b) => Number(a.type_sort) - Number(b.type_sort))
    .map((t) => ({ ...t }))

  return roots.map((root) => ({
    ...root,
    children: types
      .filter((t) => Number(t.type_pid) === root.type_id)
      .sort((a, b) => Number(a.type_sort) - Number(b.type_sort))
      .map((t) => ({ ...t })),
  }))
}

function parentsOnly() {
  return types
    .filter((t) => Number(t.type_pid) === 0)
    .sort((a, b) => Number(a.type_sort) - Number(b.type_sort))
    .map((t) => ({
      type_id: t.type_id,
      type_name: t.type_name,
      type_mid: Number(t.type_mid),
    }))
}

export const typeHandlers = [
  http.get('/admin/spa/type', async () => {
    await withDelay(80)
    const list = toTree()
    return macOk({
      title: '分类管理',
      list,
      total: types.length,
      midOptions: TYPE_MID_OPTIONS,
    })
  }),

  http.get('/admin/spa/type/info', async ({ request }) => {
    await withDelay(60)
    const url = new URL(request.url)
    const id = Number(url.searchParams.get('id') || 0)
    const pid = Number(url.searchParams.get('pid') || 0)
    const parents = parentsOnly()

    if (id > 0) {
      const found = types.find((t) => t.type_id === id)
      if (!found) return macFail(0, '数据不存在')
      return macOk({ title: '分类管理', info: { ...found }, parents })
    }

    let mid = 1
    if (pid > 0) {
      const parent = types.find((t) => t.type_id === pid)
      if (parent) mid = Number(parent.type_mid) || 1
    }
    return macOk({
      title: '分类管理',
      info: emptyType({ type_pid: pid, type_mid: mid }),
      parents,
    })
  }),

  http.post('/admin/type/info', async ({ request }) => {
    await withDelay(100)
    const body = await parseBody(request)
    const id = Number(body.type_id || 0)
    const name = String(body.type_name || '').trim()
    if (!name) return macFail(0, '名称不能为空')

    const row = emptyType({
      type_id: id,
      type_pid: Number(body.type_pid || 0),
      type_name: name,
      type_en: String(body.type_en || name),
      type_sort: Number(body.type_sort || 0),
      type_mid: Number(body.type_mid || 1),
      type_status: Number(body.type_status ?? 1),
      type_tpl: String(body.type_tpl || ''),
      type_tpl_list: String(body.type_tpl_list || ''),
      type_tpl_detail: String(body.type_tpl_detail || ''),
      type_tpl_play: String(body.type_tpl_play || ''),
      type_tpl_down: String(body.type_tpl_down || ''),
      type_logo: String(body.type_logo || ''),
      type_pic: String(body.type_pic || ''),
      type_jumpurl: String(body.type_jumpurl || ''),
    })

    if (id > 0) {
      const idx = types.findIndex((t) => t.type_id === id)
      if (idx < 0) return macFail(0, '数据不存在')
      row.cc = types[idx].cc || 0
      types[idx] = row
    } else {
      seed += 1
      row.type_id = seed
      row.cc = 0
      types.push(row)
    }
    return macOk(null, '保存成功')
  }),

  http.post('/admin/type/del', async ({ request }) => {
    await withDelay(80)
    const body = await parseBody(request)
    const ids = normalizeIds(body.ids)
    if (!ids.length) return macFail(0, '参数错误')
    // 删父级时一并删子级
    const remove = new Set(ids)
    for (const t of types) {
      if (remove.has(t.type_pid)) remove.add(t.type_id)
    }
    types = types.filter((t) => !remove.has(t.type_id))
    return macOk(null, '删除成功')
  }),

  http.post('/admin/type/batch', async ({ request }) => {
    await withDelay(100)
    const body = await parseBody(request)
    const ids = normalizeIds(body.ids)
    if (!ids.length) return macFail(0, '参数错误')

    for (const id of ids) {
      const idx = types.findIndex((t) => t.type_id === id)
      if (idx < 0) continue
      const cur = types[idx]
      types[idx] = {
        ...cur,
        type_name: String(body[`type_name_${id}`] ?? cur.type_name ?? '未知'),
        type_sort: Number(body[`type_sort_${id}`] ?? cur.type_sort),
        type_en: String(body[`type_en_${id}`] ?? cur.type_en),
        type_tpl: String(body[`type_tpl_${id}`] ?? cur.type_tpl),
        type_tpl_list: String(body[`type_tpl_list_${id}`] ?? cur.type_tpl_list),
        type_tpl_detail: String(body[`type_tpl_detail_${id}`] ?? cur.type_tpl_detail),
      }
    }
    return macOk(null, '保存成功')
  }),

  http.post('/admin/type/field', async ({ request }) => {
    await withDelay(60)
    const body = await parseBody(request)
    const ids = normalizeIds(body.ids)
    const col = String(body.col || '')
    const val = String(body.val ?? '')
    if (!ids.length || col !== 'type_status' || !['0', '1'].includes(val)) {
      return macFail(0, '参数错误')
    }
    for (const id of ids) {
      const idx = types.findIndex((t) => t.type_id === id)
      if (idx >= 0) types[idx] = { ...types[idx], type_status: Number(val) }
    }
    return macOk(null, '操作成功')
  }),

  http.get('/admin/spa/type/extend', async ({ request }) => {
    await withDelay(40)
    const url = new URL(request.url)
    const id = Number(url.searchParams.get('id') || 0)
    const found = types.find((t) => t.type_id === id)
    const mid = found ? Number(found.type_mid) : 1
    return macOk({
      mid,
      extend: {
        area: ['大陆', '香港'],
        lang: ['国语'],
        year: ['2024'],
        class: ['动作'],
      },
    })
  }),

  http.post('/admin/type/i18n', async ({ request }) => {
    await withDelay(60)
    const body = await parseBody(request)
    if (!String(body.name || '').trim()) return macFail(0, '名称不能为空')
    return macOk(null, '保存成功')
  }),
]
