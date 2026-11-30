import { createVodConfigHandlers } from './vodConfigMock'

export const voddownerHandlers = createVodConfigHandlers('voddowner', '下载器', {
  http: {
    from: 'http',
    show: 'http下载',
    des: 'des提示信息',
    tip: 'tip提示信息',
    sort: 90,
    status: 1,
    ps: 0,
    target: '_self',
    parse: '',
    id: 'http',
  },
  xunlei: {
    from: 'xunlei',
    show: 'xunlei下载',
    des: 'des提示信息',
    tip: 'tip提示信息',
    sort: 89,
    status: 1,
    ps: 0,
    target: '_self',
    parse: '',
    id: 'xunlei',
  },
})
