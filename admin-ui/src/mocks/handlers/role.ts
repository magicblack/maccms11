import { http } from 'msw'
import type { RoleRow } from '@/api/role'
import { macFail, macOk, withDelay } from '../utils'

let seed = 3
const now = Math.floor(Date.now() / 1000)

let roles: RoleRow[] = [
  {
    role_id: 1,
    role_rid: 2,
    role_name: '丹妮莉丝·坦格利安',
    role_en: 'daenerys',
    role_status: 1,
    role_level: 5,
    role_lock: 0,
    role_pic: '/upload/role/dany.jpg',
    role_actor: '艾米莉亚·克拉克',
    role_blurb: '龙之母',
    vod_name: '权力的游戏',
    role_hits: 12000,
    role_hits_month: 800,
    role_hits_week: 200,
    role_hits_day: 40,
    role_time: now - 86400,
  },
  {
    role_id: 2,
    role_rid: 2,
    role_name: '琼恩·雪诺',
    role_en: 'jon-snow',
    role_status: 1,
    role_level: 3,
    role_lock: 0,
    role_pic: '',
    role_actor: '基特·哈灵顿',
    vod_name: '权力的游戏',
    role_hits: 9800,
    role_time: now - 172800,
  },
  {
    role_id: 3,
    role_rid: 1,
    role_name: '待审核角色',
    role_status: 0,
    role_level: 0,
    role_lock: 0,
    vod_name: '肖申克的救赎',
    role_hits: 0,
    role_time: now - 3600,
  },
]

function parseBody(request: Request): Promise<Record<string, unknown>> {
  return request.clone().text().then((text) => {
    const params = new URLSearchParams(text)
    const out: Record<string, unknown> = {}
    for (const [key, value] of params.entries()) out[key] = value
    return out
  })
}

function normalizeIds(raw: unknown): number[] {
  if (Array.isArray(raw)) return raw.map((v) => Number(v)).filter((n) => n > 0)
  if (raw == null || raw === '') return []
  return String(raw).split(',').map((v) => Number(v.trim())).filter((n) => n > 0)
}

function filterRoles(url: URL): RoleRow[] {
  const wd = (url.searchParams.get('wd') || '').trim().toLowerCase()
  const status = url.searchParams.get('status')
  const level = url.searchParams.get('level')
  const pic = url.searchParams.get('pic')
  const rid = url.searchParams.get('rid')
  let filtered = [...roles]
  if (status === '0' || status === '1') {
    filtered = filtered.filter((row) => String(row.role_status) === status)
  }
  if (level) filtered = filtered.filter((row) => String(row.role_level) === level)
  if (rid) filtered = filtered.filter((row) => String(row.role_rid) === rid)
  if (pic === '1') filtered = filtered.filter((row) => !row.role_pic)
  else if (pic === '2') filtered = filtered.filter((row) => String(row.role_pic || '').startsWith('http'))
  else if (pic === '3') filtered = filtered.filter((row) => String(row.role_pic || '').includes('#err'))
  if (wd) filtered = filtered.filter((row) => row.role_name.toLowerCase().includes(wd))
  filtered.sort((a, b) => Number(b.role_time || 0) - Number(a.role_time || 0))
  return filtered
}

export const roleHandlers = [
  http.get('/admin/spa/role', async ({ request }) => {
    await withDelay(80)
    const url = new URL(request.url)
    const page = Math.max(1, Number(url.searchParams.get('page') || 1))
    const limit = Math.max(1, Number(url.searchParams.get('limit') || 20))
    const filtered = filterRoles(url)
    const start = (page - 1) * limit
    return macOk({
      title: '角色库',
      list: filtered.slice(start, start + limit),
      total: filtered.length,
      page,
      limit,
    })
  }),

  http.get('/admin/spa/role/info', async ({ request }) => {
    await withDelay(60)
    const id = Number(new URL(request.url).searchParams.get('id') || 0)
    if (id > 0) {
      const found = roles.find((row) => row.role_id === id)
      if (!found) return macFail(0, '数据不存在')
      return macOk({
        title: '角色库',
        info: { ...found },
        vod: { vod_id: Number(found.role_rid || 0), vod_name: found.vod_name },
      })
    }
    return macOk({
      title: '角色库',
      info: { role_id: 0, role_rid: 0, role_name: '', role_status: 1, role_level: 0 },
    })
  }),

  http.post('/admin/role/info', async ({ request }) => {
    await withDelay(100)
    const body = await parseBody(request)
    const id = Number(body.role_id || 0)
    const name = String(body.role_name || '').trim()
    if (!name) return macFail(0, '名称不能为空')
    const ts = Math.floor(Date.now() / 1000)
    const row: RoleRow = {
      ...(id > 0 ? roles.find((item) => item.role_id === id) || {} : {}),
      role_id: id,
      role_rid: Number(body.role_rid ?? 0),
      role_name: name,
      role_en: String(body.role_en || ''),
      role_status: Number(body.role_status ?? 1),
      role_level: Number(body.role_level ?? 0),
      role_pic: String(body.role_pic || ''),
      role_actor: String(body.role_actor || ''),
      role_blurb: String(body.role_blurb || ''),
      vod_name: String(body.vod_name || roles.find((item) => item.role_id === id)?.vod_name || ''),
      role_hits: Number(body.role_hits ?? 0),
      role_time: ts,
    }
    if (id > 0) {
      const idx = roles.findIndex((item) => item.role_id === id)
      if (idx < 0) return macFail(0, '数据不存在')
      roles[idx] = { ...roles[idx], ...row, role_id: id }
    } else {
      seed += 1
      row.role_id = seed
      roles.unshift(row)
    }
    return macOk(null, '保存成功')
  }),

  http.post('/admin/role/del', async ({ request }) => {
    await withDelay(80)
    const ids = normalizeIds((await parseBody(request)).ids)
    if (!ids.length) return macFail(0, '参数错误')
    roles = roles.filter((row) => !ids.includes(row.role_id))
    return macOk(null, '删除成功')
  }),

  http.post('/admin/role/field', async ({ request }) => {
    await withDelay(80)
    const body = await parseBody(request)
    const ids = normalizeIds(body.ids)
    const col = String(body.col || '')
    const val = body.val
    const allowed = ['role_status', 'role_lock', 'role_level', 'role_hits']
    if (!ids.length || !allowed.includes(col)) return macFail(0, '参数错误')
    ids.forEach((id) => {
      const idx = roles.findIndex((row) => row.role_id === id)
      if (idx < 0) return
      if (col === 'role_status') roles[idx].role_status = Number(val)
      else if (col === 'role_lock') roles[idx].role_lock = Number(val)
      else if (col === 'role_level') roles[idx].role_level = Number(val)
      else if (col === 'role_hits') roles[idx].role_hits = Number(val)
    })
    return macOk(null, '保存成功')
  }),
]
