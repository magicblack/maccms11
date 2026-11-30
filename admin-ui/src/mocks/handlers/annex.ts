import { http, HttpResponse } from 'msw'
import type { Annex } from '@/api/annex'
import { signMilestoneHandlers } from './signMilestone'
import { macOk, v11Ok, withDelay } from '../utils'

/** v10 文件浏览器的行形状（mock 自用；真实接口 `GET /admin/annexes/files` 见 `AnnexDirectoryListing`） */
type AnnexFileRow = { isfile: 0 | 1; name: string; path: string; size?: string; time?: number }

const HASH = (seed: string) => seed.repeat(64).slice(0, 64)

let annexes: Annex[] = [
  {
    id: 1,
    disk: 'oss',
    path: 'uploads/20240101/8f14e45fceea167a5a36dedd4bea2543.jpg',
    hash: HASH('a1'),
    size: 153600,
    mime: 'image/jpeg',
    ext: 'jpg',
    original_name: 'demo-cover.jpg',
    mid: 1,
    rid: 12,
    created_at: '2024-01-01 10:00:00',
  },
  {
    id: 2,
    disk: 'oss',
    path: 'uploads/20240102/45c48cce2e2d7fbdea1afc51c7c6ad26.png',
    hash: HASH('b2'),
    size: 204800,
    mime: 'image/png',
    ext: 'png',
    original_name: 'banner.png',
    mid: 2,
    rid: 3,
    created_at: '2024-01-02 11:30:00',
  },
  {
    id: 3,
    disk: 'oss',
    path: 'uploads/20240103/d3d9446802a44259755d38e6d163e820.pdf',
    hash: HASH('c3'),
    size: 512000,
    mime: 'application/pdf',
    ext: 'pdf',
    original_name: 'manual.pdf',
    mid: null,
    rid: null,
    created_at: '2024-01-03 09:15:00',
  },
  {
    id: 4,
    disk: 'oss',
    path: 'uploads/20240104/6512bd43d9caa6e02c990b0a82652dca.zip',
    hash: HASH('d4'),
    size: 1048576,
    mime: 'application/zip',
    ext: 'zip',
    original_name: 'clip.zip',
    mid: 11,
    rid: 7,
    created_at: '2024-01-04 20:05:00',
  },
]

const annexFileTree: Record<string, AnnexFileRow[]> = {
  '@upload': [
    { isfile: 0, name: 'vod', path: '@upload@vod' },
    { isfile: 0, name: 'art', path: '@upload@art' },
    { isfile: 0, name: 'file', path: '@upload@file' },
    { isfile: 1, name: 'readme.txt', path: 'upload/readme.txt', size: '1.2K', time: 1700000000 },
  ],
  '@upload@vod': [
    { isfile: 0, name: '2024', path: '@upload@vod@2024' },
  ],
  '@upload@vod@2024': [
    { isfile: 1, name: 'demo-cover.jpg', path: 'upload/vod/2024/demo-cover.jpg', size: '150K', time: 1700000000 },
  ],
  '@upload@art': [
    { isfile: 1, name: 'banner.png', path: 'upload/art/banner.png', size: '200K', time: 1700001000 },
  ],
  '@upload@file': [
    { isfile: 1, name: 'manual.pdf', path: 'upload/file/manual.pdf', size: '500K', time: 1700002000 },
  ],
}

function resolveAnnexPath(raw: string | null) {
  const path = (raw || '@upload').trim() || '@upload'
  return path.startsWith('@upload') ? path : '@upload'
}

function parentPath(path: string) {
  const idx = path.lastIndexOf('@')
  return idx > 0 ? path.slice(0, idx) : '@upload'
}

export const annexHandlers = [
  http.get('/admin/annexes', async ({ request }) => {
    await withDelay(80)
    const url = new URL(request.url)
    const page = Math.max(1, Number(url.searchParams.get('page') || 1))
    const perPage = Math.max(1, Number(url.searchParams.get('per_page') || 20))
    const mid = (url.searchParams.get('mid') || '').trim()
    const rid = (url.searchParams.get('rid') || '').trim()
    const ext = (url.searchParams.get('ext') || '').trim()
    const referenced = (url.searchParams.get('referenced') || '').trim()

    let filtered = [...annexes]
    if (mid) filtered = filtered.filter((row) => String(row.mid ?? '') === mid)
    if (rid) filtered = filtered.filter((row) => String(row.rid ?? '') === rid)
    if (ext) filtered = filtered.filter((row) => row.ext === ext)
    if (referenced === '1') filtered = filtered.filter((row) => row.mid != null)
    if (referenced === '0') filtered = filtered.filter((row) => row.mid == null)
    filtered.sort((a, b) => b.id - a.id)

    const total = filtered.length
    const start = (page - 1) * perPage
    const items = filtered.slice(start, start + perPage).map((row) => ({ ...row }))
    const totalPages = perPage > 0 ? Math.ceil(total / perPage) : 0

    return v11Ok({
      items,
      pagination: { page, per_page: perPage, total, total_pages: totalPages },
    })
  }),

  http.get('/admin/annexes/:id', async ({ params }) => {
    await withDelay(80)
    const row = annexes.find((item) => String(item.id) === String(params.id))
    if (!row) {
      return HttpResponse.json(
        { status: 'error', error: 'annex_not_found', message: '附件不存在' },
        { status: 404 },
      )
    }
    return v11Ok({ ...row })
  }),

  http.delete('/admin/annexes/:id', async ({ params }) => {
    await withDelay(80)
    const row = annexes.find((item) => String(item.id) === String(params.id))
    if (!row) {
      return HttpResponse.json(
        { status: 'error', error: 'annex_not_found', message: '附件不存在' },
        { status: 404 },
      )
    }
    if (row.mid != null) {
      return HttpResponse.json(
        { status: 'error', error: 'annex_in_use', message: '该附件仍被引用，无法删除' },
        { status: 422 },
      )
    }
    annexes = annexes.filter((item) => item.id !== row.id)
    return v11Ok({ id: row.id })
  }),

  http.get('/admin/spa/annex/file', async ({ request }) => {
    await withDelay(80)
    const url = new URL(request.url)
    const path = resolveAnnexPath(url.searchParams.get('path'))
    const files = annexFileTree[path] || []
    const numPath = files.filter((row) => row.isfile === 0).length
    const numFile = files.filter((row) => row.isfile === 1).length
    const uppath = parentPath(path)
    const ischild = path === '@upload' ? 0 : 1
    return macOk({
      title: '附件文件夹',
      path,
      uppath,
      ischild,
      num_path: numPath,
      num_file: numFile,
      sum_size: `${numFile * 150}K`,
      files,
    })
  }),

  http.get('/admin/spa/annex/check', async ({ request }) => {
    await withDelay(120)
    const url = new URL(request.url)
    const start = Math.max(1, Number(url.searchParams.get('start') || 1))
    const dataCount = Number(url.searchParams.get('data_count') || annexes.length)
    const pageCount = Math.max(1, Number(url.searchParams.get('page_count') || 2))
    const logs = [`正在检测附件表... 共 ${dataCount} 条，第 ${start}/${pageCount} 批`]
    if (start === 1 && annexes.length > 2) {
      const removed = annexes.pop()
      if (removed) logs.push(`${removed.original_name} ...del`)
    }
    const done = start >= pageCount
    if (done) logs.push('无效文件清理完毕')
    return macOk({
      title: '检测无效文件',
      done,
      message: done ? '检测完成' : '继续检测中...',
      logs,
      next: done ? undefined : { start: start + 1, data_count: dataCount, page_count: pageCount },
    })
  }),

  http.get('/admin/spa/annex/init', async ({ request }) => {
    await withDelay(120)
    const url = new URL(request.url)
    const ck = Number(url.searchParams.get('ck') || 0)
    if (!ck) {
      return macOk({
        title: '数据初始化',
        done: false,
        message: '请确认后开始初始化',
        logs: [
          '附件数据初始化 1.0：扫描分类/视频/文章等表，将本地图片写入附件索引。',
        ],
      })
    }
    const start = Math.max(1, Number(url.searchParams.get('start') || 1))
    const tbi = Math.max(0, Number(url.searchParams.get('tbi') || 0))
    const tables = ['actor', 'art', 'topic', 'type', 'vod', 'website', 'role']
    const tab = tables[tbi] || tables[tables.length - 1]
    const pageCount = 2
    const logs = [`正在检测 ${tab} 表... 第 ${start}/${pageCount} 批`]
    if (start === 1) {
      const seed = `${tab}-${Date.now()}`
      annexes.unshift({
        id: Date.now(),
        disk: 'oss',
        path: `uploads/20240105/${seed}.jpg`,
        hash: HASH(seed.slice(0, 2)),
        size: 102400,
        mime: 'image/jpeg',
        ext: 'jpg',
        original_name: `mock-init-${tab}.jpg`,
        mid: 1,
        rid: tbi + 1,
        created_at: '2024-01-05 00:00:00',
      })
      logs.push(`${tab} 示例记录 ...ok`)
    }
    let done = false
    let next: Record<string, unknown> | undefined
    if (start >= pageCount) {
      if (tbi + 1 >= tables.length) {
        done = true
        logs.push('附件数据初始化结束')
      } else {
        logs.push(`表 ${tab} 检测完毕，继续下一张表...`)
        next = { ck: 1, start: 1, tbi: tbi + 1 }
      }
    } else {
      next = { ck: 1, start: start + 1, tbi }
    }
    return macOk({
      title: '数据初始化',
      done,
      message: done ? '初始化完成' : '初始化进行中...',
      logs,
      next,
    })
  }),

  ...signMilestoneHandlers,
]
