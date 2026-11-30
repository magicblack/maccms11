import { createVodConfigHandlers } from './vodConfigMock'

export const vodserverHandlers = createVodConfigHandlers('vodserver', '服务器组', {
  server1: {
    from: 'server1',
    show: '测试服务器1',
    des: 'https://api.example.com/parse',
    tip: 'tip提示信息1',
    sort: 100,
    status: 1,
    id: 'server1',
  },
})
