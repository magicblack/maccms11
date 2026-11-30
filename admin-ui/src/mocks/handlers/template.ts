import { http } from 'msw'
import { macOk, withDelay } from '../utils'

const MOCK_ADS = {
  title: '广告位管理',
  curpath: './template/default/html/ads',
  num_file: 2,
  sum_size: '1.2 KB',
  files: [
    {
      name: 'banner.js',
      note: '文件',
      size: '512 B',
      time: Math.floor(Date.now() / 1000) - 86400,
      path: './template/default/html/ads',
      fullname: './template/default/html/ads/banner.js',
      call_code: '<script src="{$maccms.path_ads}banner.js"></script>',
    },
    {
      name: 'footer.js',
      note: '文件',
      size: '768 B',
      time: Math.floor(Date.now() / 1000) - 172800,
      path: './template/default/html/ads',
      fullname: './template/default/html/ads/footer.js',
      call_code: '<script src="{$maccms.path_ads}footer.js"></script>',
    },
  ],
}

export const templateHandlers = [
  http.get('/admin/spa/template/ads', async () => {
    await withDelay(60)
    return macOk(MOCK_ADS)
  }),
]
