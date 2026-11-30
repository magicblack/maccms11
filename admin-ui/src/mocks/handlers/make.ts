import { http } from 'msw'
import { macOk, withDelay } from '../utils'

const VOD_TYPES = [
  { type_id: 1, type_name: '电影' },
  { type_id: 2, type_name: '连续剧' },
]
const ART_TYPES = [{ type_id: 3, type_name: '资讯' }]
const TOPICS = [{ topic_id: 1, topic_name: '热门专题' }]
const ACTORS = [{ actor_id: 1, actor_name: '演示演员' }]
const ROLES = [{ role_id: 1, role_name: '演示角色' }]
const LABELS = ['hot.html', 'new.html']

export const makeHandlers = [
  http.get('/admin/spa/make/opt', async () => {
    await withDelay(60)
    return macOk({
      title: '生成选项',
      vod_type_list: VOD_TYPES,
      art_type_list: ART_TYPES,
      vod_type_ids: '1,2',
      art_type_ids: '3',
      vod_type_ids_today: '1',
      art_type_ids_today: '3',
      topic_list: TOPICS,
      topic_ids: '1',
      actor_list: ACTORS,
      actor_ids: '1',
      role_list: ROLES,
      role_ids: '1',
      label_list: LABELS,
      label_ids: LABELS.join(','),
    })
  }),
  http.post('/admin/make/opt', async () => {
    await withDelay(200)
    return macOk({ message: '生成任务已提交（Mock）' })
  }),
  http.get('/admin/spa/make/index', async ({ request }) => {
    await withDelay(60)
    const url = new URL(request.url)
    const wap = url.searchParams.get('ac2') === 'wap'
    return macOk({
      title: wap ? '生成WAP首页' : '生成首页',
      wap,
      last_make_time: '2026-01-01 12:00:00',
      progress: 0,
    })
  }),
  http.post('/admin/make/index', async () => {
    await withDelay(200)
    return macOk({ message: '首页生成完成（Mock）', progress: 100 })
  }),
  http.get('/admin/spa/make/map', async () => {
    await withDelay(60)
    return macOk({
      title: '生成地图',
      types: [
        { type_id: 1, type_name: '电影', checked: true },
        { type_id: 2, type_name: '连续剧', checked: true },
        { type_id: 3, type_name: '资讯', checked: false },
      ],
    })
  }),
  http.post('/admin/make/map', async () => {
    await withDelay(200)
    return macOk({ message: '地图生成完成（Mock）' })
  }),
]
