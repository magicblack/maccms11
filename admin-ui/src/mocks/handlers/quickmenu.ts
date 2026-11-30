import { http } from 'msw'
import { macOk, withDelay } from '../utils'

const DEFAULT_QUICKMENU = [
  '测试系统模块菜单,system/config',
  '测试远程地址菜单,//www.baidu.com/',
  '测试插件文件菜单,/application/xxxx.html',
  '行分隔符,###',
  '文章管理,art/data',
].join('\r')

let quickmenuText = DEFAULT_QUICKMENU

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

export const quickmenuHandlers = [
  http.get('/admin/spa/quickmenu', async () => {
    await withDelay(60)
    return macOk({
      title: '快捷菜单配置',
      quickmenu: quickmenuText,
    })
  }),

  http.post('/index/quickmenu', async ({ request }) => {
    await withDelay(100)
    const body = await parseBody(request)
    const raw = String(body.quickmenu ?? '')
    quickmenuText = raw.replace(/\n/g, '').replace(/\r/g, '\r')
    return macOk(null, '保存成功')
  }),
]
