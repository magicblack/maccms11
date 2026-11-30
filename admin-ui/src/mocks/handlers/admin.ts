import { http } from 'msw'
import type { AdminRow } from '@/api/admin'
import { MOCK_USER } from '../data'
import { macFail, macOk, withDelay } from '../utils'

let seed = 3

let admins: AdminRow[] = [
  {
    admin_id: 1,
    admin_name: 'admin',
    admin_status: 1,
    admin_auth: ['*'],
    admin_lang: '',
    admin_last_login_time: '2023-11-14 22:13:20',
    admin_last_login_ip: '127.0.0.1',
    admin_login_num: 128,
  },
  {
    admin_id: 2,
    admin_name: 'editor',
    admin_status: 1,
    admin_auth: ['*'],
    admin_lang: '',
    admin_last_login_time: '2023-11-13 18:26:40',
    admin_last_login_ip: '192.168.1.1',
    admin_login_num: 42,
  },
  {
    admin_id: 3,
    admin_name: 'ops',
    admin_status: 0,
    admin_auth: ['*'],
    admin_lang: '',
    admin_last_login_time: '2023-11-12 14:40:00',
    admin_last_login_ip: '10.0.0.1',
    admin_login_num: 7,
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

export const adminHandlers = [
  http.get('/admin/spa/admin', async ({ request }) => {
    await withDelay(80)
    const url = new URL(request.url)
    const page = Math.max(1, Number(url.searchParams.get('page') || 1))
    const limit = Math.max(1, Number(url.searchParams.get('limit') || 20))
    const wd = (url.searchParams.get('wd') || '').trim().toLowerCase()

    let filtered = [...admins]
    if (wd) {
      filtered = filtered.filter((row) => row.admin_name.toLowerCase().includes(wd))
    }
    filtered.sort((a, b) => Number(b.admin_id) - Number(a.admin_id))

    const total = filtered.length
    const start = (page - 1) * limit
    const list = filtered.slice(start, start + limit).map((row) => ({ ...row }))

    return macOk({
      title: '管理员',
      list,
      total,
      page,
      limit,
      currentAdminId: MOCK_USER.admin_id,
    })
  }),

  http.get('/admin/spa/admin/info', async ({ request }) => {
    await withDelay(60)
    const url = new URL(request.url)
    const id = Number(url.searchParams.get('id') || 0)
    if (id > 0) {
      const found = admins.find((row) => row.admin_id === id)
      if (!found) return macFail(0, '数据不存在')
      return macOk({
        title: '管理员',
        info: { ...found, admin_pwd: '', admin_auth: ['index/welcome'] },
      })
    }
    return macOk({
      title: '管理员',
      info: {
        admin_id: 0,
        admin_name: '',
        admin_pwd: '',
        admin_status: 1,
        admin_auth: ['index/welcome'],
      },
    })
  }),

  http.post('/admin/admin/info', async ({ request }) => {
    await withDelay(100)
    const body = await parseBody(request)
    const id = Number(body.admin_id || 0)
    const name = String(body.admin_name || '').trim()
    if (!name) return macFail(0, '名称不能为空')

    const row: AdminRow = {
      admin_id: id,
      admin_name: name,
      admin_status: Number(body.admin_status ?? 1),
      admin_auth: ['*'],
      admin_lang: '',
      admin_last_login_time: new Date().toISOString().slice(0, 19).replace('T', ' '),
      admin_last_login_ip: '127.0.0.1',
      admin_login_num: 0,
    }

    if (id > 0) {
      const idx = admins.findIndex((item) => item.admin_id === id)
      if (idx < 0) return macFail(0, '数据不存在')
      admins[idx] = { ...admins[idx], ...row }
    } else {
      seed += 1
      row.admin_id = seed
      admins.unshift(row)
    }
    return macOk(null, '保存成功')
  }),

  http.post('/admin/admin/del', async ({ request }) => {
    await withDelay(80)
    const body = await parseBody(request)
    const ids = normalizeIds(body.ids)
    if (!ids.length) return macFail(0, '参数错误')
    if (ids.includes(MOCK_USER.admin_id)) {
      return macFail(0, '不能删除当前登录管理员')
    }
    admins = admins.filter((row) => !ids.includes(row.admin_id))
    return macOk(null, '删除成功')
  }),

  http.post('/admin/admin/field', async ({ request }) => {
    await withDelay(60)
    const body = await parseBody(request)
    const ids = normalizeIds(body.ids)
    const col = String(body.col || '')
    const val = String(body.val ?? '')
    if (!ids.length || col !== 'admin_status' || !['0', '1'].includes(val)) {
      return macFail(0, '参数错误')
    }
    for (const id of ids) {
      const idx = admins.findIndex((row) => row.admin_id === id)
      if (idx >= 0) admins[idx] = { ...admins[idx], admin_status: Number(val) }
    }
    return macOk(null, '操作成功')
  }),
]
