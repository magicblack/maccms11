import { http } from 'msw'
import type { SignMilestoneRow } from '@/api/signMilestone'
import { macFail, macOk, withDelay } from '../utils'

let seed = 3

let milestones: SignMilestoneRow[] = [
  {
    milestone_id: 1,
    milestone_days: 7,
    milestone_points: 50,
    milestone_sort: 10,
    milestone_status: 1,
    milestone_time_add: 1700000000,
  },
  {
    milestone_id: 2,
    milestone_days: 30,
    milestone_points: 200,
    milestone_sort: 20,
    milestone_status: 1,
    milestone_time_add: 1700001000,
  },
  {
    milestone_id: 3,
    milestone_days: 100,
    milestone_points: 500,
    milestone_sort: 30,
    milestone_status: 0,
    milestone_time_add: 1700002000,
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
      for (const [key, value] of params.entries()) {
        out[key] = value
      }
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

export const signMilestoneHandlers = [
  http.get('/admin/spa/sign_milestone', async ({ request }) => {
    await withDelay(80)
    const url = new URL(request.url)
    const page = Math.max(1, Number(url.searchParams.get('page') || 1))
    const limit = Math.max(1, Number(url.searchParams.get('limit') || 20))
    const status = url.searchParams.get('status')

    let filtered = [...milestones]
    if (status === '0' || status === '1') {
      filtered = filtered.filter((row) => String(row.milestone_status) === status)
    }
    filtered.sort((a, b) => {
      const sortDiff = Number(a.milestone_sort) - Number(b.milestone_sort)
      if (sortDiff !== 0) return sortDiff
      return Number(a.milestone_days) - Number(b.milestone_days)
    })

    const total = filtered.length
    const start = (page - 1) * limit
    const list = filtered.slice(start, start + limit).map((row) => ({ ...row }))

    return macOk({
      title: '签到里程碑管理',
      list,
      total,
      page,
      limit,
    })
  }),

  http.get('/admin/spa/sign_milestone/info', async ({ request }) => {
    await withDelay(60)
    const url = new URL(request.url)
    const id = Number(url.searchParams.get('id') || 0)
    if (id > 0) {
      const found = milestones.find((row) => row.milestone_id === id)
      if (!found) return macFail(0, '数据不存在')
      return macOk({ title: '签到里程碑管理', info: { ...found } })
    }
    return macOk({
      title: '签到里程碑管理',
      info: {
        milestone_id: 0,
        milestone_days: '',
        milestone_points: '',
        milestone_sort: 0,
        milestone_status: 1,
      },
    })
  }),

  http.post('/admin/sign_milestone/info', async ({ request }) => {
    await withDelay(100)
    const body = await parseBody(request)
    const id = Number(body.milestone_id || 0)
    const days = Number(body.milestone_days || 0)
    const points = Number(body.milestone_points || 0)
    if (days < 1) return macFail(0, '连续签到天数不能小于 1')
    if (points < 1) return macFail(0, '奖励积分不能小于 1')

    const row: SignMilestoneRow = {
      milestone_id: id,
      milestone_days: days,
      milestone_points: points,
      milestone_sort: Number(body.milestone_sort || 0),
      milestone_status: Number(body.milestone_status ?? 1),
      milestone_time_add: Math.floor(Date.now() / 1000),
    }

    if (id > 0) {
      const idx = milestones.findIndex((item) => item.milestone_id === id)
      if (idx < 0) return macFail(0, '数据不存在')
      milestones[idx] = { ...milestones[idx], ...row }
    } else {
      seed += 1
      row.milestone_id = seed
      milestones.push(row)
    }
    return macOk(null, '保存成功')
  }),

  http.post('/admin/sign_milestone/del', async ({ request }) => {
    await withDelay(80)
    const body = await parseBody(request)
    const ids = normalizeIds(body.ids)
    if (!ids.length) return macFail(0, '参数错误')
    milestones = milestones.filter((row) => !ids.includes(row.milestone_id))
    return macOk(null, '删除成功')
  }),

  http.post('/admin/sign_milestone/field', async ({ request }) => {
    await withDelay(80)
    const body = await parseBody(request)
    const ids = normalizeIds(body.ids)
    const col = String(body.col || '')
    const val = String(body.val ?? '')
    if (!ids.length || col !== 'milestone_status') return macFail(0, '参数错误')

    ids.forEach((id) => {
      const idx = milestones.findIndex((row) => row.milestone_id === id)
      if (idx >= 0) {
        milestones[idx] = { ...milestones[idx], milestone_status: val }
      }
    })
    return macOk(null, '设置成功')
  }),
]
