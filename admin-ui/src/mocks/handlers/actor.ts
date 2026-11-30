import { http, HttpResponse } from 'msw'
import type { Actor } from '@/api/generated/models/actor'
import type { ActorListItem } from '@/api/generated/models/actorListItem'
import { v11Ok, withDelay } from '../utils'

let seed = 3
const iso = (offsetSec: number) => new Date(Date.now() - offsetSec * 1000).toISOString()

function listItem(partial: Partial<ActorListItem> & Pick<ActorListItem, 'id' | 'name'>): ActorListItem {
  return {
    type_id: 10,
    type_id_1: 10,
    en: '',
    status: 1,
    level: 0,
    is_locked: 0,
    pic: '',
    hits: 0,
    hits_day: 0,
    hits_week: 0,
    hits_month: 0,
    updated_at: iso(3600),
    recycled_at: null,
    ...partial,
  }
}

let actors: ActorListItem[] = [
  listItem({
    id: 1,
    name: '摩根·弗里曼',
    en: 'morgan-freeman',
    level: 9,
    pic: '/upload/actor/mf.jpg',
    hits: 52000,
    hits_month: 3200,
    hits_week: 800,
    hits_day: 120,
    updated_at: iso(86400),
  }),
  listItem({
    id: 2,
    name: '蒂姆·罗宾斯',
    en: 'tim-robbins',
    level: 3,
    pic: 'https://cdn.example.com/tr.jpg',
    hits: 28000,
    updated_at: iso(172800),
  }),
  listItem({
    id: 3,
    name: '待审核演员',
    status: 0,
    hits: 0,
    updated_at: iso(3600),
  }),
]

const details = new Map<number, Actor>()

function ensureDetail(row: ActorListItem): Actor {
  const cached = details.get(row.id)
  if (cached) return cached
  const full: Actor = {
    ...row,
    alias: '',
    letter: '',
    sex: '',
    color: '',
    blurb: row.id === 1 ? '美国著名演员。' : row.id === 2 ? '美国演员、导演。' : '',
    remarks: '',
    area: row.id === 1 ? '美国' : '',
    height: '',
    weight: '',
    birthday: '',
    birth_area: '',
    blood: '',
    starsign: '',
    school: '',
    works: '',
    score: 0,
    score_all: 0,
    score_num: 0,
    up: 0,
    down: 0,
    tpl: '',
    jump_url: '',
    content: '',
    hits_at: null,
    made_at: null,
    created_at: row.updated_at,
    tags: [],
    classes: [],
    i18n: {},
  }
  details.set(row.id, full)
  return full
}

function filterActors(url: URL): ActorListItem[] {
  const wd = (url.searchParams.get('wd') || '').trim().toLowerCase()
  const status = url.searchParams.get('status')
  const level = url.searchParams.get('level')
  const pic = url.searchParams.get('pic')
  const typeId = url.searchParams.get('type_id')
  let filtered = [...actors]
  if (status === '0' || status === '1') {
    filtered = filtered.filter((row) => String(row.status) === status)
  }
  if (level) filtered = filtered.filter((row) => String(row.level) === level)
  if (typeId) filtered = filtered.filter((row) => String(row.type_id) === typeId)
  if (pic === '1') filtered = filtered.filter((row) => !row.pic)
  else if (pic === '2') filtered = filtered.filter((row) => String(row.pic || '').startsWith('http'))
  else if (pic === '3') filtered = filtered.filter((row) => String(row.pic || '').includes('#err'))
  if (wd) filtered = filtered.filter((row) => row.name.toLowerCase().includes(wd))
  filtered.sort((a, b) => String(b.updated_at || '').localeCompare(String(a.updated_at || '')))
  return filtered
}

function normalizeIds(raw: unknown): number[] {
  if (Array.isArray(raw)) return raw.map((v) => Number(v)).filter((n) => n > 0)
  if (raw == null || raw === '') return []
  return String(raw)
    .split(',')
    .map((v) => Number(v.trim()))
    .filter((n) => n > 0)
}

export const actorHandlers = [
  http.get('/admin/actors', async ({ request }) => {
    await withDelay(80)
    const url = new URL(request.url)
    const page = Math.max(1, Number(url.searchParams.get('page') || 1))
    const perPage = Math.max(1, Number(url.searchParams.get('per_page') || 20))
    const filtered = filterActors(url)
    const start = (page - 1) * perPage
    return v11Ok({
      items: filtered.slice(start, start + perPage),
      pagination: { page, per_page: perPage, total: filtered.length },
    })
  }),

  http.get('/admin/actors/:id', async ({ params }) => {
    await withDelay(60)
    const id = Number(params.id)
    const found = actors.find((row) => row.id === id)
    if (!found) {
      return HttpResponse.json(
        { status: 'error', error: 'not_found', message: '数据不存在' },
        { status: 404 },
      )
    }
    return v11Ok(ensureDetail(found))
  }),

  http.post('/admin/actors', async ({ request }) => {
    await withDelay(100)
    const body = (await request.json()) as Record<string, unknown>
    const name = String(body.name || '').trim()
    if (!name) {
      return HttpResponse.json(
        { status: 'error', error: 'validation', message: '名称不能为空' },
        { status: 422 },
      )
    }
    seed += 1
    const row = listItem({
      id: seed,
      name,
      type_id: Number(body.type_id ?? 10),
      status: Number(body.status ?? 1) as 0 | 1,
      level: Number(body.level ?? 0),
      pic: String(body.pic || ''),
      updated_at: iso(0),
    })
    actors.unshift(row)
    ensureDetail({ ...row, blurb: String(body.blurb || ''), area: String(body.area || '') } as ActorListItem)
    const detail = details.get(row.id)!
    detail.blurb = String(body.blurb || '')
    detail.area = String(body.area || '')
    return v11Ok(detail)
  }),

  http.put('/admin/actors/:id', async ({ params, request }) => {
    await withDelay(100)
    const id = Number(params.id)
    const idx = actors.findIndex((row) => row.id === id)
    if (idx < 0) {
      return HttpResponse.json(
        { status: 'error', error: 'not_found', message: '数据不存在' },
        { status: 404 },
      )
    }
    const body = (await request.json()) as Record<string, unknown>
    const name = String(body.name ?? actors[idx].name).trim()
    if (!name) {
      return HttpResponse.json(
        { status: 'error', error: 'validation', message: '名称不能为空' },
        { status: 422 },
      )
    }
    actors[idx] = {
      ...actors[idx],
      name,
      type_id: Number(body.type_id ?? actors[idx].type_id),
      status: Number(body.status ?? actors[idx].status) as 0 | 1,
      level: Number(body.level ?? actors[idx].level),
      pic: String(body.pic ?? actors[idx].pic),
      updated_at: iso(0),
    }
    const detail = ensureDetail(actors[idx])
    detail.name = name
    detail.blurb = String(body.blurb ?? detail.blurb)
    detail.area = String(body.area ?? detail.area)
    detail.updated_at = actors[idx].updated_at
    return v11Ok(detail)
  }),

  http.post('/admin/actors/recycle', async ({ request }) => {
    await withDelay(80)
    const body = (await request.json()) as { ids?: unknown }
    const ids = normalizeIds(body.ids)
    if (!ids.length) {
      return HttpResponse.json(
        { status: 'error', error: 'validation', message: '参数错误' },
        { status: 422 },
      )
    }
    actors = actors.filter((row) => !ids.includes(row.id))
    ids.forEach((id) => details.delete(id))
    return v11Ok({ updated: ids.length })
  }),

  http.post('/admin/actors/batch', async ({ request }) => {
    await withDelay(80)
    const body = (await request.json()) as { ids?: unknown; set?: Record<string, unknown> }
    const ids = normalizeIds(body.ids)
    const set = body.set || {}
    if (!ids.length) {
      return HttpResponse.json(
        { status: 'error', error: 'validation', message: '参数错误' },
        { status: 422 },
      )
    }
    ids.forEach((id) => {
      const idx = actors.findIndex((row) => row.id === id)
      if (idx < 0) return
      if (set.status != null) actors[idx].status = Number(set.status) as 0 | 1
      if (set.level != null) actors[idx].level = Number(set.level)
      if (set.type_id != null) actors[idx].type_id = Number(set.type_id)
      if (set.is_locked != null) actors[idx].is_locked = Number(set.is_locked) as 0 | 1
    })
    return v11Ok({ updated: ids.length })
  }),
]
