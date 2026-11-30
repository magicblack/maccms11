import { http } from 'msw'
import type { CjContentRow, CjNodeRow } from '@/api/cj'
import { macFail, macOk, withDelay } from '../utils'

let seed = 2
let contentSeed = 100

let nodes: CjNodeRow[] = [
  { nodeid: 1, name: '演示规则-文章', lastdate: Math.floor(Date.now() / 1000) - 86400, mid: 2, sourcetype: 1 },
  { nodeid: 2, name: '演示规则-视频', lastdate: Math.floor(Date.now() / 1000) - 3600, mid: 1, sourcetype: 0 },
]

const contents: CjContentRow[] = [
  {
    id: 1,
    nodeid: 1,
    title: '示例文章 A',
    url: 'https://demo.example/a',
    status: 2,
    data: { title: '示例文章 A', content: '<p>正文 A</p>' },
  },
  {
    id: 2,
    nodeid: 1,
    title: '示例文章 B',
    url: 'https://demo.example/b',
    status: 2,
    data: { title: '示例文章 B', content: '<p>正文 B</p>' },
  },
  {
    id: 3,
    nodeid: 2,
    title: '示例视频 C',
    url: 'https://demo.example/c',
    status: 1,
    data: { title: '示例视频 C' },
  },
  {
    id: 4,
    nodeid: 2,
    title: '示例视频 D',
    url: 'https://demo.example/d',
    status: 3,
    data: { title: '示例视频 D', content: '已发布' },
  },
]

function parseBody(request: Request): Promise<Record<string, unknown>> {
  return request
    .clone()
    .text()
    .then((text) => {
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

function findNode(id: number) {
  return nodes.find((row) => row.nodeid === id)
}

function mockUrlPage(nodeid: number, page: number) {
  const totalPage = 2
  const pageSize = 5
  const all = Array.from({ length: pageSize }, (_, i) => ({
    url: `https://demo.example/node${nodeid}/p${page}-${i + 1}`,
    title: `演示标题 ${page}-${i + 1}`,
  }))
  const re = page === 1 ? 1 : 0
  return {
    url_list: `第 ${page} 页列表`,
    total: all.length,
    re,
    total_page: totalPage,
    page,
    list: all,
  }
}

export const cjHandlers = [
  http.get('/admin/spa/cj', async ({ request }) => {
    await withDelay(80)
    const url = new URL(request.url)
    const page = Math.max(1, Number(url.searchParams.get('page') || 1))
    const limit = Math.max(1, Number(url.searchParams.get('limit') || 20))
    const filtered = [...nodes].sort((a, b) => Number(b.nodeid) - Number(a.nodeid))
    const total = filtered.length
    const list = filtered.slice((page - 1) * limit, page * limit)
    return macOk({ title: '自定义规则', list, total, page, limit })
  }),

  http.get('/admin/spa/cj/info', async ({ request }) => {
    await withDelay(60)
    const url = new URL(request.url)
    const id = Number(url.searchParams.get('id') || 0)
    if (id > 0) {
      const found = findNode(id)
      if (!found) return macFail(0, '数据不存在')
      return macOk({ title: '自定义规则', data: { ...found } })
    }
    return macOk({
      title: '自定义规则',
      data: { nodeid: 0, name: '', mid: 1, sourcetype: 0, lastdate: 0 },
    })
  }),

  http.get('/admin/spa/cj/col_url', async ({ request }) => {
    await withDelay(120)
    const url = new URL(request.url)
    const id = Number(url.searchParams.get('id') || 0)
    const page = Math.max(1, Number(url.searchParams.get('page') || 1))
    const node = findNode(id)
    if (!node) return macFail(0, '规则不存在')
    const payload = mockUrlPage(id, page)
    if (page >= payload.total_page) {
      node.lastdate = Math.floor(Date.now() / 1000)
    }
    return macOk({
      title: '采集网址',
      node: { ...node },
      ...payload,
    })
  }),

  http.get('/admin/spa/cj/col_content', async ({ request }) => {
    await withDelay(150)
    const url = new URL(request.url)
    const id = Number(url.searchParams.get('id') || 0)
    const page = Math.max(1, Number(url.searchParams.get('page') || 1))
    const node = findNode(id)
    if (!node) return macFail(0, '规则不存在')

    const pending = contents.filter((row) => row.nodeid === id && row.status === 1)
    const total = pending.length || 3
    const limit = 2
    const totalPage = Math.max(1, Math.ceil(total / limit))
    const slice = pending.slice((page - 1) * limit, page * limit)
    const logs = slice.length
      ? slice.map((row) => `${row.url}  ok`)
      : [`第 ${page} 批模拟采集完成`]

    slice.forEach((row) => {
      row.status = 2
      row.data = { title: row.title, content: `<p>${row.title} 正文</p>` }
    })

    if (!slice.length && page === 1) {
      contentSeed += 1
      contents.unshift({
        id: contentSeed,
        nodeid: id,
        title: `新采集内容 #${contentSeed}`,
        url: `https://demo.example/new/${contentSeed}`,
        status: 2,
        data: { title: `新采集内容 #${contentSeed}`, content: '<p>mock</p>' },
      })
      logs.push(`https://demo.example/new/${contentSeed}  ok`)
    }

    const done = page >= totalPage
    if (done) {
      node.lastdate = Math.floor(Date.now() / 1000)
    }

    return macOk({
      title: '采集内容',
      total,
      total_page: totalPage,
      page,
      limit,
      done,
      logs,
    })
  }),

  http.get('/admin/spa/cj/publish', async ({ request }) => {
    await withDelay(80)
    const url = new URL(request.url)
    const id = Number(url.searchParams.get('id') || 0)
    const page = Math.max(1, Number(url.searchParams.get('page') || 1))
    const limit = Math.max(1, Number(url.searchParams.get('limit') || 20))
    const status = (url.searchParams.get('status') || '').trim()
    const node = findNode(id)
    if (!node) return macFail(0, '规则不存在')

    let filtered = contents.filter((row) => row.nodeid === id)
    if (status) {
      filtered = filtered.filter((row) => String(row.status) === status)
    }
    filtered = [...filtered].sort((a, b) => Number(b.id) - Number(a.id))
    const total = filtered.length
    const list = filtered.slice((page - 1) * limit, page * limit).map((row) => ({ ...row }))

    return macOk({
      title: '发布内容',
      node: { ...node },
      list,
      total,
      page,
      limit,
    })
  }),

  http.get('/admin/spa/cj/show', async ({ request }) => {
    await withDelay(60)
    const url = new URL(request.url)
    const id = Number(url.searchParams.get('id') || 0)
    const found = contents.find((row) => row.id === id)
    if (!found) return macFail(0, '数据不存在')
    return macOk({ title: '查看内容', info: { ...found } })
  }),

  http.post('/admin/cj/info', async ({ request }) => {
    await withDelay(100)
    const body = await parseBody(request)
    const data: Record<string, unknown> = {}
    Object.entries(body).forEach(([key, value]) => {
      const m = /^data\[(.+)\]$/.exec(key)
      if (m) data[m[1]] = value
    })
    const id = Number(data.nodeid || 0)
    const name = String(data.name || '').trim()
    if (!name) return macFail(0, '名称不能为空')

    const row: CjNodeRow = {
      nodeid: id,
      name,
      lastdate: id > 0 ? Number(nodes.find((n) => n.nodeid === id)?.lastdate || 0) : 0,
      mid: Number(data.mid || 1),
      sourcetype: Number(data.sourcetype || 0),
    }

    if (id > 0) {
      const idx = nodes.findIndex((item) => item.nodeid === id)
      if (idx < 0) return macFail(0, '数据不存在')
      nodes[idx] = { ...nodes[idx], ...row }
    } else {
      seed += 1
      row.nodeid = seed
      nodes.unshift(row)
    }
    return macOk(null, '保存成功')
  }),

  http.post('/admin/cj/del', async ({ request }) => {
    await withDelay(80)
    const body = await parseBody(request)
    const ids = normalizeIds(body.ids)
    if (!ids.length) return macFail(0, '参数错误')
    nodes = nodes.filter((row) => !ids.includes(row.nodeid))
    return macOk(null, '删除成功')
  }),

  http.post('/admin/cj/content_del', async ({ request }) => {
    await withDelay(80)
    const body = await parseBody(request)
    const all = String(body.all || '0') === '1'
    const ids = all ? contents.map((row) => row.id) : normalizeIds(body.ids)
    if (!ids.length) return macFail(0, '参数错误')
    for (let i = contents.length - 1; i >= 0; i -= 1) {
      if (ids.includes(contents[i].id)) contents.splice(i, 1)
    }
    return macOk(null, '删除成功')
  }),

  http.post('/admin/cj/content_into', async ({ request }) => {
    await withDelay(120)
    const body = await parseBody(request)
    const nodeid = Number(body.id || 0)
    const all = String(body.all || '0') === '1'
    const ids = all ? [] : normalizeIds(body.ids)
    const targets = contents.filter((row) => {
      if (row.nodeid !== nodeid || row.status !== 2) return false
      if (all) return true
      return ids.includes(row.id)
    })
    targets.forEach((row) => {
      row.status = 3
    })
    return macOk({ message: `导入成功 ${targets.length} 条` }, '导入成功')
  }),
]
