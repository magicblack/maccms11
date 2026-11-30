import { http } from 'msw'
import type { ChatroomRow } from '@/api/chatroom'
import { macFail, macOk, withDelay } from '../utils'

let chatrooms: ChatroomRow[] = [
  {
    chat_id: 1,
    vod_id: 101,
    user_id: 2,
    user_name: '影迷甲',
    chat_content: '这片子开场就很燃！',
    chat_time: 1700000000,
    chat_ip: 2130706433,
    chat_report: 0,
    chat_status: 1,
  },
  {
    chat_id: 2,
    vod_id: 101,
    user_id: 3,
    user_name: '路人乙',
    chat_content: 'Mock 待审核聊天，用于 E2E 筛选。',
    chat_time: 1700003600,
    chat_ip: 3232235777,
    chat_report: 0,
    chat_status: 0,
  },
  {
    chat_id: 3,
    vod_id: 102,
    user_id: 5,
    user_name: '测试用户',
    chat_content: '有人剧透吗？',
    chat_time: 1700007200,
    chat_ip: 167772161,
    chat_report: 2,
    chat_status: 1,
  },
  {
    chat_id: 4,
    vod_id: 103,
    user_id: 6,
    user_name: '聊天达人',
    chat_content: '弹幕和聊天室都上线了。',
    chat_time: 1700010800,
    chat_ip: 2886729728,
    chat_report: 0,
    chat_status: 1,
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

function filterChatrooms(params: URLSearchParams): ChatroomRow[] {
  let filtered = [...chatrooms]
  const status = params.get('status')
  const report = params.get('report')
  const vodId = (params.get('vod_id') || '').trim()
  const uid = (params.get('uid') || '').trim()
  const wd = (params.get('wd') || '').trim().toLowerCase()

  if (status === '0' || status === '1') {
    filtered = filtered.filter((row) => String(row.chat_status) === status)
  }
  if (report === '1') {
    filtered = filtered.filter((row) => Number(row.chat_report) === 0)
  } else if (report === '2') {
    filtered = filtered.filter((row) => Number(row.chat_report) > 0)
  }
  if (vodId) {
    filtered = filtered.filter((row) => String(row.vod_id) === vodId)
  }
  if (uid) {
    filtered = filtered.filter((row) => String(row.user_id || '') === uid)
  }
  if (wd) {
    filtered = filtered.filter(
      (row) =>
        row.user_name.toLowerCase().includes(wd) ||
        row.chat_content.toLowerCase().includes(wd),
    )
  }

  filtered.sort((a, b) => Number(b.chat_id) - Number(a.chat_id))
  return filtered
}

export const chatroomHandlers = [
  http.get('/admin/spa/chatroom', async ({ request }) => {
    await withDelay(80)
    const url = new URL(request.url)
    const page = Math.max(1, Number(url.searchParams.get('page') || 1))
    const limit = Math.max(1, Number(url.searchParams.get('limit') || 20))
    const filtered = filterChatrooms(url.searchParams)
    const total = filtered.length
    const start = (page - 1) * limit
    const list = filtered.slice(start, start + limit).map((row) => ({ ...row }))

    return macOk({
      title: '聊天室管理',
      list,
      total,
      page,
      limit,
    })
  }),

  http.post('/admin/chatroom/del', async ({ request }) => {
    await withDelay(80)
    const body = await parseBody(request)
    const all = Number(body.all || 0) === 1
    if (all) {
      chatrooms = []
      return macOk(null, '删除成功')
    }
    const ids = normalizeIds(body.ids)
    if (!ids.length) return macFail(0, '参数错误')
    chatrooms = chatrooms.filter((row) => !ids.includes(row.chat_id))
    return macOk(null, '删除成功')
  }),

  http.post('/admin/chatroom/field', async ({ request }) => {
    await withDelay(60)
    const body = await parseBody(request)
    const ids = normalizeIds(body.ids)
    const col = String(body.col || '')
    const val = String(body.val ?? '')
    if (!ids.length || col !== 'chat_status' || !['0', '1'].includes(val)) {
      return macFail(0, '参数错误')
    }
    for (const id of ids) {
      const idx = chatrooms.findIndex((row) => row.chat_id === id)
      if (idx >= 0) chatrooms[idx] = { ...chatrooms[idx], chat_status: Number(val) }
    }
    return macOk(null, '操作成功')
  }),
]
