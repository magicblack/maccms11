import { http } from 'msw'
import {
  buildResourceHubDemoIndex,
  resourceHubDemoAddCustom,
  resourceHubDemoCheck,
  resourceHubDemoDeleteCustom,
} from '@/mocks/data/resourceHubDemo'
import { macFail, macOk, withDelay } from '../utils'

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

export const resourceHubHandlers = [
  http.get('/admin/spa/resource_hub', async () => {
    await withDelay(100)
    return macOk(buildResourceHubDemoIndex())
  }),

  http.post('/admin/resource_hub/check', async ({ request }) => {
    await withDelay(120)
    const body = await parseBody(request)
    const url = String(body.url || '')
    if (!url) return macFail(0, '参数错误')
    return macOk(resourceHubDemoCheck(url), '检测成功')
  }),

  http.post('/admin/resource_hub/addToCollect', async ({ request }) => {
    await withDelay(100)
    const body = await parseBody(request)
    if (!body.name || !body.url) return macFail(0, '参数错误')
    return macOk(null, '已添加到采集列表')
  }),

  http.post('/admin/resource_hub/addTimming', async ({ request }) => {
    await withDelay(100)
    const body = await parseBody(request)
    if (!body.name || !body.url) return macFail(0, '参数错误')
    return macOk(null, '已添加定时任务')
  }),

  http.post('/admin/resource_hub/autoBind', async ({ request }) => {
    await withDelay(150)
    const body = await parseBody(request)
    if (!body.url) return macFail(0, '参数错误')
    return macOk(null, '自动绑定完成：12/15')
  }),

  http.post('/admin/resource_hub/autoPlayer', async ({ request }) => {
    await withDelay(150)
    const body = await parseBody(request)
    if (!body.url) return macFail(0, '参数错误')
    return macOk({ players: ['m3u8', 'ffm3u8'], added: 1 }, '自动配置播放器完成')
  }),

  http.post('/admin/resource_hub/addCustomSite', async ({ request }) => {
    await withDelay(100)
    const body = await parseBody(request)
    try {
      resourceHubDemoAddCustom(body as Record<string, string>)
    } catch (e) {
      return macFail(0, e instanceof Error ? e.message : '参数错误')
    }
    return macOk(null, '添加成功')
  }),

  http.post('/admin/resource_hub/delCustomSite', async ({ request }) => {
    await withDelay(80)
    const body = await parseBody(request)
    const index = Number(body.index ?? -1)
    try {
      resourceHubDemoDeleteCustom(index)
    } catch (e) {
      return macFail(0, e instanceof Error ? e.message : '参数错误')
    }
    return macOk(null, '删除成功')
  }),
]
