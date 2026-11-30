import { http } from 'msw'
import { macFail, macOk, withDelay } from '../utils'
import { PAY_EXTEND_TABS, URLSEND_EXTEND_TABS } from '@/composables/useExtendFields'

const DB_TABLES = [
  { name: 'mac_vod', rows: 1200, size: '48 MB', redundancy: '0.5 MB', comment: '视频', checked: true },
  { name: 'mac_art', rows: 320, size: '12 MB', redundancy: '0.1 MB', comment: '文章', checked: true },
  { name: 'mac_user', rows: 89, size: '2 MB', redundancy: '0 MB', comment: '会员', checked: false },
]

const DB_BACKUPS = [
  { id: '1704067200', name: '20240101-120000', part: 1, compress: '无', size: '12.5 MB', time: '2024-01-01 12:00:00' },
]

const LOCAL_ADDONS = [
  {
    name: 'demo_addon',
    title: '演示插件',
    version: '1.0.0',
    status: 1,
    state: 1,
    author: 'MacCMS',
    intro: '本地演示插件',
    image: '',
    createtime: 1704067200,
  },
  {
    name: 'offline_addon',
    title: '已停用插件',
    version: '0.9.0',
    status: 0,
    state: 0,
    author: 'Demo',
    intro: '已停用的示例插件',
    image: '',
    createtime: 1703980800,
  },
]

const CLOUD_ADDONS = [
  {
    id: 'cloud-001',
    name: 'cloud_demo',
    title: '云市场插件',
    version: '2.0.0',
    author: 'MacCMS',
    intro: '云市场演示插件',
    image: '',
    price: '0.00',
    install: 0,
    compat_ok: 1,
  },
  {
    id: 'cloud-002',
    name: 'demo_addon',
    title: '演示插件',
    version: '1.1.0',
    author: 'MacCMS',
    intro: '可升级版本',
    image: '',
    price: '0.00',
    install: 1,
    compat_ok: 1,
    local_cmp: 'update',
    local_version: '1.0.0',
  },
]

export const adminPagesHandlers = [
  http.get('/admin/spa/database/index', async ({ request }) => {
    await withDelay(60)
    const url = new URL(request.url)
    const group = url.searchParams.get('group') === 'import' ? 'import' : 'export'
    return macOk({
      title: '数据库管理',
      group,
      tables: DB_TABLES,
      backup_files: DB_BACKUPS,
      upload_storage_ready: true,
      upload_storage_mode: '七牛云',
    })
  }),
  http.post('/admin/database/export', async () => {
    await withDelay(200)
    return macOk({ message: '备份完成（Mock）' })
  }),
  http.post('/admin/database/import', async () => {
    await withDelay(200)
    return macOk({ message: '还原完成（Mock）' })
  }),
  http.post('/admin/database/optimize', async () => {
    await withDelay(200)
    return macOk({ message: '优化完成（Mock）' })
  }),
  http.post('/admin/database/repair', async () => {
    await withDelay(200)
    return macOk({ message: '修复完成（Mock）' })
  }),
  http.get('/admin/spa/addon/index', async () => {
    await withDelay(60)
    return macOk({
      title: '应用插件',
      cloud_enabled: true,
      list: LOCAL_ADDONS,
      market: CLOUD_ADDONS,
      addon_audit: [{ time: 1704067200, addon: 'demo_addon', result: '通过', msg: 'Mock 审核记录' }],
    })
  }),
  http.get('/admin/addon/downloaded', async ({ request }) => {
    await withDelay(80)
    const url = new URL(request.url)
    const cloud = url.searchParams.get('cloud') === '1'
    const search = (url.searchParams.get('search') || '').toLowerCase()
    const rows = (cloud ? CLOUD_ADDONS : LOCAL_ADDONS).filter((row) => {
      if (!search) return true
      const title = String(row.title || row.name || '').toLowerCase()
      return title.includes(search)
    })
    return macOk({ rows, mock: cloud ? 1 : 0 })
  }),
  http.post('/admin/addon/field', async () => {
    await withDelay(100)
    return macOk(null, '状态已更新')
  }),
  http.post('/admin/addon/state', async () => {
    await withDelay(100)
    return macOk(null, '状态已更新')
  }),
  http.post('/admin/addon/uninstall', async () => {
    await withDelay(120)
    return macOk(null, '卸载完成（Mock）')
  }),
  http.post('/admin/addon/cloudInstall', async () => {
    await withDelay(200)
    return macOk(null, '安装任务已提交（Mock）')
  }),
  http.get('/admin/spa/addon/config', async ({ request }) => {
    await withDelay(60)
    const url = new URL(request.url)
    const name = url.searchParams.get('name') || 'demo_addon'
    return macOk({
      title: '插件配置',
      name,
      config: { status: '1', api_key: 'demo-key', debug: '0' },
    })
  }),
  http.post('/admin/addon/config', async () => {
    await withDelay(100)
    return macOk(null, '配置已保存')
  }),
  http.post('/admin/addon/local', async () => {
    await withDelay(200)
    return macOk(null, '插件上传成功（Mock）')
  }),
  http.get('/admin/spa/urlsend/index', async () => {
    await withDelay(60)
    return macOk({
      title: 'URL推送',
      site_url: 'https://demo.example.com',
      extends: { ext_list: URLSEND_EXTEND_TABS.map((t) => ({ key: t.key, name: t.label })) },
      config: {
        urlsend: {
          baidufast: { token: 'demo-token', site: 'https://demo.example.com' },
          baidu: { site: 'https://demo.example.com', token: '' },
        },
      },
      modules: ['vod', 'art', 'topic', 'actor', 'role', 'website', 'manga'],
      break_baidu_push: '',
    })
  }),
  http.post('/admin/urlsend/index', async () => {
    await withDelay(120)
    return macOk(null, '配置已保存')
  }),
  http.post('/admin/urlsend/push', async () => {
    await withDelay(200)
    return macOk({ pushed: 42, page: 1 }, '批量推送完成（Mock）')
  }),
  http.get('/admin/spa/template/index', async ({ request }) => {
    await withDelay(60)
    const path = new URL(request.url).searchParams.get('path') || 'default/html'
    const parent = path.includes('/') ? path.split('/').slice(0, -1).join('/') : ''
    return macOk({
      title: '网站模板',
      path,
      parent_path: parent,
      curpath: `./template/${path}`,
      num_path: 2,
      num_file: 3,
      sum_size: '18 KB',
      files: [
        { name: 'index.html', type: 'file', size: '2 KB', path: `${path}/index.html` },
        { name: 'vod', type: 'dir', path: `${path}/vod` },
        { name: 'art', type: 'dir', path: `${path}/art` },
        { name: 'public', type: 'dir', path: `${path}/public` },
      ],
      templates: [
        { dir: 'default', name: '默认模板', active: false },
        { dir: 'spike', name: 'Spike', active: true },
        { dir: 'np2', name: 'NP2', active: false },
      ],
    })
  }),
  http.post('/admin/template/install', async () => {
    await withDelay(120)
    return macOk(null, '模板已切换')
  }),
  http.get('/admin/spa/template/info', async ({ request }) => {
    await withDelay(60)
    const url = new URL(request.url)
    const fname = url.searchParams.get('fname') || 'index.html'
    const fpath = url.searchParams.get('fpath') || 'default/html'
    return macOk({
      title: '编辑模板文件',
      fpath,
      fname,
      fcontent: `<!-- mock ${fpath}/${fname} -->\n<html><body>demo</body></html>`,
      filter: 'eval( / assert( / system(',
    })
  }),
  http.post('/admin/template/info', async () => {
    await withDelay(100)
    return macOk(null, '保存成功')
  }),
  http.get('/admin/spa/template/wizard', async () => {
    await withDelay(60)
    return macOk({
      title: '标签向导',
      categories: [
        { key: 'vod', label: '视频' },
        { key: 'art', label: '文章' },
        { key: 'topic', label: '专题' },
        { key: 'link', label: '链接' },
        { key: 'type', label: '分类' },
        { key: 'tag', label: 'Tag' },
      ],
    })
  }),
  http.get('/admin/spa/tpl_config/theme', async () => {
    await withDelay(60)
    return macOk({
      title: '主题配置',
      current: 'spike',
      themes: [{ key: 'default', name: '默认' }, { key: 'spike', name: 'Spike' }, { key: 'np2', name: 'NP2' }],
      theme: {
        logo: { bpic: '', wpic: '', foot_bpic: '', foot_wpic: '', icon: '', webapp: '' },
        lazy: '',
        head: { text: '' },
        foot: { text: '' },
        contact: { url: '' },
        site_card: { apk_android_url: '', apk_ios_url: '' },
        app_dl: { title: '下载 App', subtitle: '', btn: '立即下载' },
        type: {
          hom: [
            { id: '26', name: '电影', icon_l: '', icon_b: '' },
            { id: '27', name: '电视剧', icon_l: '', icon_b: '' },
          ],
        },
        vod: { hnum: '12' },
        hotvod: { btn: '1', title: '热门推荐' },
        manga: { hbtn: '0', htitle: '漫画', hnum: '6' },
        art: { hbtn: '0', htitle: '资讯', hnum: '6' },
        topic: { hbtn: '0' },
        banner: { style_pc: '1', style_h5: '1' },
        show: { filter: 'area|lang|year' },
        play: { chatroom: '1' },
        list_cover: { manga: 'v', art: 'v' },
        cover_ratio: { h_w: 69, h_h: 40, v_w: 20, v_h: 29 },
        detail: { related_num: '12', comment: '1' },
        nav: { mode: 'top', links: [{ label: '首页', url: '/' }], search: '1', history: '1', user: '1' },
        fnav: { btn: '1', ym: 'index|vod' },
        style: { theme: 'light', font: '14', radius: '8' },
        misc: { watermark: '0', lazyload: '1', pjax: '0' },
        seo: {
          index_title: '演示站点',
          index_keywords: '电影,电视剧',
          index_description: '在线影视站',
          vod_title: '{name} - 免费观看',
          art_title: '{name}',
          topic_title: '{name}',
        },
        ad_slots: {
          index_top: 'banner_top',
          index_mid: 'banner_mid',
          play_top: '',
          play_bottom: '',
          detail_side: '',
          global_float: '',
        },
      },
    })
  }),
  http.post('/admin/tpl_config/theme', async ({ request }) => {
    await withDelay(100)
    try {
      await request.json()
    } catch {
      /* form */
    }
    return macOk(null, '主题配置已保存')
  }),
  http.get('/admin/spa/template_market/index', async () => {
    await withDelay(60)
    return macOk({
      title: '模板市场',
      cloud_enabled: true,
      active_dir: 'spike',
      tags: ['影视', '漫画', '资讯'],
      items: [
        {
          id: 'tpl-001',
          dir: 'cinema-clean',
          name: '清爽影视',
          version: '2.1.0',
          installed: false,
          desc: '五列海报 + 顶栏导航',
          tags: ['影视'],
        },
        {
          id: 'tpl-002',
          dir: 'np2',
          name: 'NP2 官方',
          version: '1.0.0',
          installed: true,
          active: true,
          desc: '移动端优先 Page Builder 主题',
          tags: ['影视'],
        },
      ],
      local_templates: [
        { dir: 'default', name: '默认模板', version: '1.0' },
        { dir: 'spike', name: 'Spike', version: '2.0' },
      ],
    })
  }),
  http.post('/admin/template_market/install', async () => {
    await withDelay(200)
    return macOk(null, '安装任务已提交')
  }),
  http.post('/admin/template_market/activate', async () => {
    await withDelay(120)
    return macOk(null, '模板已启用')
  }),
  http.get('/admin/spa/theme_gen/index', async () => {
    await withDelay(60)
    return macOk({
      title: '主题生成',
      parents: { default: '默认', spike: 'Spike', np2: 'NP2', starter: 'Starter' },
      form: { dir: '', name: '', parent: 'starter', style: '', colors: '', layout: '', notes: '' },
    })
  }),
  http.post('/admin/theme_gen/index', async ({ request }) => {
    await withDelay(200)
    let body: Record<string, string> = {}
    try {
      body = (await request.json()) as Record<string, string>
    } catch {
      /* ignore */
    }
    if (!body.dir) {
      return macOk({ message: '请填写主题目录', errors: ['dir 不能为空'] })
    }
    return macOk({
      message: `主题 ${body.dir} 资源生成完成（Mock）`,
      warnings: [`已写入 template/${  body.dir}`, '已生成 draft.json 种子'],
    })
  }),
  http.post('/admin/vodplayer/import', async ({ request }) => {
    await withDelay(120)
    const text = await request.clone().text()
    const content = new URLSearchParams(text).get('content') || ''
    if (!content.trim()) return macFail(0, '导入内容为空')
    return macOk({ message: '播放器导入成功（Mock）' })
  }),
  http.get('/admin/spa/system/configconnect', async () => {
    await withDelay(60)
    return macOk({
      title: '第三方登录',
      config: { connect: { qq: { status: '0' }, weixin: { status: '0' } }, pay: {} },
      extends: { ext_list: PAY_EXTEND_TABS.map((t) => ({ key: t.key, name: t.label })) },
    })
  }),
]
