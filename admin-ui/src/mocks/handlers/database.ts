import { http } from 'msw'
import { macFail, macOk, withDelay } from '../utils'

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

export const databaseHandlers = [
  http.get('/admin/spa/database/sql', async () => {
    await withDelay(60)
    return macOk({ title: '执行SQL语句', sql: '' })
  }),

  http.post('/admin/database/sql', async ({ request }) => {
    await withDelay(120)
    const body = await parseBody(request)
    const sql = String(body.sql ?? '').trim()
    if (!sql) return macFail(0, '请输入 SQL')
    return macOk({ message: 'SQL 执行成功（Mock）', affected: 1 })
  }),
]
