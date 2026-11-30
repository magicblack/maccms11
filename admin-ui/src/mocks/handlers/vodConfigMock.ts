import { http } from 'msw'
import type { VodConfigModule, VodConfigRow } from '@/api/vodConfig'
import { macFail, macOk, withDelay } from '../utils'

type Store = Record<string, VodConfigRow>

export function parseBody(request: Request): Promise<Record<string, unknown>> {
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

function normalizeIds(raw: unknown): string[] {
  if (Array.isArray(raw)) {
    return raw.map((v) => String(v).trim()).filter(Boolean)
  }
  if (raw == null || raw === '') return []
  return String(raw)
    .split(',')
    .map((v) => v.trim())
    .filter(Boolean)
}

function sortRows(store: Store): VodConfigRow[] {
  return Object.values(store).sort((a, b) => Number(b.sort || 0) - Number(a.sort || 0))
}

function emptyRow(): VodConfigRow {
  return {
    from: '',
    show: '',
    des: '',
    tip: '',
    sort: 0,
    status: 1,
    ps: 0,
    target: '_self',
    parse: '',
  }
}

export function createVodConfigHandlers(
  module: VodConfigModule,
  title: string,
  seed: Store,
  options?: { withCode?: boolean },
) {
  let store: Store = { ...seed }

  return [
    http.get(`/admin/spa/${module}`, async () => {
      await withDelay(80)
      return macOk({
        title,
        list: sortRows(store).map((row) => ({ ...row })),
      })
    }),

    http.get(`/admin/spa/${module}/info`, async ({ request }) => {
      await withDelay(60)
      const url = new URL(request.url)
      const id = (url.searchParams.get('id') || '').trim()
      if (id) {
        const found = store[id]
        if (!found) return macFail(0, '数据不存在')
        const info: VodConfigRow = { ...found }
        if (options?.withCode) {
          info.code = `// mock player code for ${id}\nMacPlayer.Init();`
        }
        return macOk({ title, info })
      }
      return macOk({ title, info: emptyRow() })
    }),

    http.post(`/admin/${module}/info`, async ({ request }) => {
      await withDelay(100)
      const body = await parseBody(request)
      let from = String(body.from || '').trim()
      if (!from) return macFail(0, '编码不能为空')
      if (/[./\\]/.test(from)) return macFail(0, '参数错误')
      if (/^\d+$/.test(from)) from = `${from}_`

      const row: VodConfigRow = {
        from,
        show: String(body.show || ''),
        des: String(body.des || ''),
        tip: String(body.tip || ''),
        sort: Number(body.sort || 0),
        status: Number(body.status ?? 1),
        ps: Number(body.ps ?? 0),
        target: String(body.target || '_self'),
        parse: String(body.parse || ''),
        id: from,
      }

      store[from] = row
      return macOk(null, '保存成功')
    }),

    http.post(`/admin/${module}/del`, async ({ request }) => {
      await withDelay(80)
      const body = await parseBody(request)
      const ids = normalizeIds(body.ids)
      if (!ids.length) return macFail(0, '参数错误')
      ids.forEach((id) => {
        delete store[id]
      })
      return macOk(null, '删除成功')
    }),

    http.post(`/admin/${module}/field`, async ({ request }) => {
      await withDelay(80)
      const body = await parseBody(request)
      const ids = normalizeIds(body.ids)
      const col = String(body.col || '')
      const val = String(body.val ?? '')
      if (!ids.length || !['status', 'ps'].includes(col)) return macFail(0, '参数错误')

      if (module === 'vodserver') {
        Object.keys(store).forEach((key) => {
          store[key] = { ...store[key], [col]: val }
        })
      } else {
        ids.forEach((id) => {
          if (store[id]) {
            store[id] = { ...store[id], [col]: val }
          }
        })
      }
      return macOk(null, '保存成功')
    }),
  ]
}
