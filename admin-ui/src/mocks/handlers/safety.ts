import { http } from 'msw'
import { macOk, withDelay } from '../utils'

const MOCK_CHECKUP = {
  title: '安全体检',
  report: {
    summary: {
      overall: 'yellow' as const,
      counts: { green: 4, yellow: 2, red: 1 },
    },
    items: [
      {
        level: 'green' as const,
        title: 'CSRF 防护',
        detail: '已开启',
        suggestion: '保持开启',
      },
      {
        level: 'yellow' as const,
        title: '后台入口',
        detail: '使用默认 xyadmin.php',
        suggestion: '建议重命名后台入口文件',
        manual_url: '/xyadmin.php/admin/system/config',
      },
      {
        level: 'red' as const,
        title: '调试模式',
        detail: 'app_debug 可能为开启状态',
        suggestion: '生产环境请关闭调试',
        fix_action: 'fix_all_recommended',
      },
    ],
  },
}

export const safetyHandlers = [
  http.get('/admin/spa/safety/checkup', async () => {
    await withDelay(80)
    return macOk(MOCK_CHECKUP)
  }),

  http.post('/admin/safety/fix', async ({ request }) => {
    await withDelay(100)
    const body = await request.clone().text()
    const params = new URLSearchParams(body)
    const action = params.get('action') || 'fix_all_recommended'
    return macOk(null, `已执行修复：${action}（Mock）`)
  }),

  http.get('/admin/spa/safety/file', async ({ request }) => {
    await withDelay(150)
    const url = new URL(request.url)
    const ft = url.searchParams.get('ft') || '1,2'
    return macOk({
      title: '文件安全检测',
      message: '扫描完成（Mock）',
      lines: [
        `./index.php --- ok`,
        `./application/common.php --- ${ft.includes('2') ? '疑似篡改' : 'ok'}`,
      ],
    })
  }),

  http.get('/admin/spa/safety/data', async () => {
    await withDelay(150)
    return macOk({
      title: '数据挂马检测',
      message: '扫描完成（Mock）',
      lines: ['mac_vod.vod_content --- ok', 'mac_art.art_content --- ok'],
    })
  }),
]
