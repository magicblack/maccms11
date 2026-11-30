import { http } from 'msw'
import type { CommentRow } from '@/api/comment'
import { macFail, macOk, withDelay } from '../utils'

let comments: CommentRow[] = [
  {
    comment_id: 1,
    comment_mid: 1,
    comment_rid: 101,
    comment_pid: 0,
    comment_name: '影迷甲',
    comment_content: '这部片子真不错，推荐观看！',
    comment_time: 1700000000,
    comment_ip: 2130706433,
    comment_up: 12,
    comment_down: 1,
    comment_report: 0,
    comment_status: 1,
    user_id: 2,
    target: { name: '演示电影 A', url: '/vod/detail/101.html' },
  },
  {
    comment_id: 2,
    comment_mid: 2,
    comment_rid: 201,
    comment_pid: 0,
    comment_name: '读者乙',
    comment_content: '文章写得很详细，学习了。',
    comment_time: 1700003600,
    comment_ip: 3232235777,
    comment_up: 3,
    comment_down: 0,
    comment_report: 0,
    comment_status: 0,
    user_id: 3,
    target: { name: 'CMS 入门指南', url: '/art/detail/201.html' },
  },
  {
    comment_id: 3,
    comment_mid: 3,
    comment_rid: 301,
    comment_pid: 0,
    comment_name: '路人丙',
    comment_content: '专题内容需要再核实一下。',
    comment_time: 1700007200,
    comment_ip: 167772161,
    comment_up: 0,
    comment_down: 2,
    comment_report: 3,
    comment_status: 0,
    user_id: 0,
    target: { name: '年度专题', url: '/topic/detail/301.html' },
  },
  {
    comment_id: 4,
    comment_mid: 1,
    comment_rid: 102,
    comment_pid: 0,
    comment_name: '测试用户',
    comment_content: 'Mock 待审核评论，用于 E2E 筛选。',
    comment_time: 1700010800,
    comment_ip: 2886729728,
    comment_up: 1,
    comment_down: 0,
    comment_report: 0,
    comment_status: 0,
    user_id: 5,
    target: { name: '演示电影 B', url: '/vod/detail/102.html' },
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

function filterComments(params: URLSearchParams): CommentRow[] {
  let filtered = [...comments]
  const status = params.get('status')
  const mid = params.get('mid')
  const report = params.get('report')
  const wd = (params.get('wd') || '').trim().toLowerCase()

  if (status === '0' || status === '1') {
    filtered = filtered.filter((row) => String(row.comment_status) === status)
  }
  if (mid && ['1', '2', '3', '8', '9', '11'].includes(mid)) {
    filtered = filtered.filter((row) => String(row.comment_mid) === mid)
  }
  if (report === '1') {
    filtered = filtered.filter((row) => Number(row.comment_report) === 0)
  } else if (report === '2') {
    filtered = filtered.filter((row) => Number(row.comment_report) > 0)
  }
  if (wd) {
    filtered = filtered.filter(
      (row) =>
        row.comment_name.toLowerCase().includes(wd) ||
        row.comment_content.toLowerCase().includes(wd),
    )
  }

  filtered.sort((a, b) => Number(b.comment_id) - Number(a.comment_id))
  return filtered
}

export const commentHandlers = [
  http.get('/admin/spa/comment', async ({ request }) => {
    await withDelay(80)
    const url = new URL(request.url)
    const page = Math.max(1, Number(url.searchParams.get('page') || 1))
    const limit = Math.max(1, Number(url.searchParams.get('limit') || 20))
    const filtered = filterComments(url.searchParams)
    const total = filtered.length
    const start = (page - 1) * limit
    const list = filtered.slice(start, start + limit).map((row) => ({
      ...row,
      target: row.target ? { ...row.target } : null,
    }))

    return macOk({
      title: '评论管理',
      list,
      total,
      page,
      limit,
    })
  }),

  http.get('/admin/spa/comment/info', async ({ request }) => {
    await withDelay(60)
    const url = new URL(request.url)
    const id = Number(url.searchParams.get('id') || 0)
    if (id <= 0) return macFail(0, '参数错误')
    const found = comments.find((row) => row.comment_id === id)
    if (!found) return macFail(0, '数据不存在')
    return macOk({ title: '评论管理', info: { ...found, target: found.target ? { ...found.target } : null } })
  }),

  http.post('/admin/comment/info', async ({ request }) => {
    await withDelay(100)
    const body = await parseBody(request)
    const id = Number(body.comment_id || 0)
    const content = String(body.comment_content || '').trim()
    if (!content) return macFail(0, '内容不能为空')
    if (id <= 0) return macFail(0, '参数错误')

    const idx = comments.findIndex((row) => row.comment_id === id)
    if (idx < 0) return macFail(0, '数据不存在')

    comments[idx] = {
      ...comments[idx],
      comment_content: content,
      comment_up: Number(body.comment_up ?? comments[idx].comment_up),
      comment_down: Number(body.comment_down ?? comments[idx].comment_down),
    }
    return macOk(null, '保存成功')
  }),

  http.post('/admin/comment/del', async ({ request }) => {
    await withDelay(80)
    const body = await parseBody(request)
    const all = Number(body.all || 0) === 1
    if (all) {
      comments = []
      return macOk(null, '删除成功')
    }
    const ids = normalizeIds(body.ids)
    if (!ids.length) return macFail(0, '参数错误')
    comments = comments.filter((row) => !ids.includes(row.comment_id))
    return macOk(null, '删除成功')
  }),

  http.post('/admin/comment/field', async ({ request }) => {
    await withDelay(60)
    const body = await parseBody(request)
    const ids = normalizeIds(body.ids)
    const col = String(body.col || '')
    const val = String(body.val ?? '')
    if (!ids.length || col !== 'comment_status' || !['0', '1'].includes(val)) {
      return macFail(0, '参数错误')
    }
    for (const id of ids) {
      const idx = comments.findIndex((row) => row.comment_id === id)
      if (idx >= 0) comments[idx] = { ...comments[idx], comment_status: Number(val) }
    }
    return macOk(null, '操作成功')
  }),
]
