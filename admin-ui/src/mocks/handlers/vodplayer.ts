import { http } from 'msw'
import { createVodConfigHandlers } from './vodConfigMock'
import { macOk, withDelay } from '../utils'

const baseHandlers = createVodConfigHandlers(
  'vodplayer',
  '播放器',
  {
    dplayer: {
      from: 'dplayer',
      show: 'DPlayer-H5播放器',
      des: 'dplayer.js.org',
      tip: '无需安装任何插件',
      sort: 908,
      status: 1,
      ps: 0,
      target: '_self',
      parse: '',
      id: 'dplayer',
    },
    videojs: {
      from: 'videojs',
      show: 'videojs-H5播放器',
      des: 'videojs.com',
      tip: '无需安装任何插件',
      sort: 907,
      status: 1,
      ps: 1,
      target: '_self',
      parse: '',
      id: 'videojs',
    },
  },
  { withCode: true },
)

export const vodplayerHandlers = [
  ...baseHandlers,
  http.get('/admin/vodplayer/export', async ({ request }) => {
    await withDelay(60)
    const url = new URL(request.url)
    const id = (url.searchParams.get('id') || '').trim()
    if (!id) return macOk({ content: '' }, 'ok')
    const payload = {
      from: id,
      show: `${id} 播放器`,
      status: '1',
      sort: '100',
      code: `// export mock ${id}`,
    }
    return macOk({ content: btoa(JSON.stringify(payload)) }, 'ok')
  }),
]
