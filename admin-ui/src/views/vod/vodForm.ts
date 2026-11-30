import type { VodRow } from '@/api/vod'
import type { PlayUrlRow } from '@/components/mac/PlayUrlEditor.vue'

export type VodPlotRow = { name: string; detail: string }

/** 视频表单模型（与 `@/api/vod.ts` 的写入字段一一对应；数值项以文本承载，转换在 api 层） */
export type VodEditModel = {
  vod_id: number
  /** 新增时为空：不选分类不能保存（v10 `vod/info.html` 默认「请选择分类」，） */
  type_id: number | string | undefined
  vod_name: string
  vod_sub: string
  vod_en: string
  vod_letter: string
  vod_status: number
  vod_level: number
  vod_lock: number
  vod_isend: number
  vod_copyright: number
  vod_color: string
  vod_pic: string
  vod_pic_original: string
  vod_pic_thumb: string
  vod_pic_slide: string
  vod_pic_screenshot: string
  vod_blurb: string
  vod_content: string
  vod_remarks: string
  vod_actor: string
  vod_director: string
  vod_writer: string
  vod_behind: string
  vod_area: string
  vod_lang: string
  vod_year: string
  vod_tag: string
  vod_class: string
  vod_douban_id: string
  vod_douban_score: string
  vod_rel_vod: string
  vod_rel_art: string
  vod_publish_time: string
  vod_pubdate: string
  vod_total: string
  vod_serial: string
  vod_tv: string
  vod_weekday: string
  vod_duration: string
  vod_version: string
  vod_state: string
  vod_author: string
  vod_jumpurl: string
  vod_trysee: string
  vod_play_url: string
  vod_play_from: string
  vod_play_note: string
  vod_play_server: string
  vod_down_url: string
  vod_down_from: string
  vod_down_note: string
  vod_down_server: string
  play_groups: PlayUrlRow[]
  down_groups: PlayUrlRow[]
  plot_rows: VodPlotRow[]
  vod_points: string
  vod_points_play: string
  vod_points_down: string
  /** ：v10 后台影片表单可手改的人气字段（显式改过才提交） */
  vod_hits: string
  vod_hits_day: string
  vod_hits_week: string
  vod_hits_month: string
  vod_up: string
  vod_down: string
  vod_pwd: string
  vod_pwd_url: string
  vod_pwd_play: string
  vod_pwd_play_url: string
  vod_pwd_down: string
  vod_pwd_down_url: string
  vod_audit_remark: string
  vod_tpl: string
  vod_tpl_play: string
  vod_tpl_down: string
}

function splitGroups(val: string): string[] {
  if (!val) return ['']
  return val.split('$$$')
}

export function parsePlayGroups(
  from: string,
  url: string,
  note = '',
  server = '',
): PlayUrlRow[] {
  const froms = splitGroups(from)
  const urls = splitGroups(url)
  const notes = splitGroups(note)
  const servers = splitGroups(server)
  const len = Math.max(froms.length, urls.length, 1)
  return Array.from({ length: len }, (_, i) => ({
    from: froms[i] || '',
    url: urls[i] || '',
    note: notes[i] || '',
    server: servers[i] || 'no',
  }))
}

export function serializePlayGroups(rows: PlayUrlRow[]): {
  from: string
  url: string
  note: string
  server: string
} {
  const clean = rows.length ? rows : [{ from: '', url: '', note: '', server: 'no' }]
  return {
    from: clean.map((r) => r.from).join('$$$'),
    url: clean.map((r) => r.url).join('$$$'),
    note: clean.map((r) => r.note).join('$$$'),
    server: clean.map((r) => r.server).join('$$$'),
  }
}

export function emptyVodModel(): VodEditModel {
  return {
    vod_id: 0,
    type_id: undefined,
    vod_name: '',
    vod_sub: '',
    vod_en: '',
    vod_letter: '',
    vod_status: 1,
    vod_level: 0,
    vod_lock: 0,
    vod_isend: 1,
    vod_copyright: 0,
    vod_color: '',
    vod_pic: '',
    vod_pic_original: '',
    vod_pic_thumb: '',
    vod_pic_slide: '',
    vod_pic_screenshot: '',
    vod_blurb: '',
    vod_content: '',
    vod_remarks: '',
    vod_actor: '',
    vod_director: '',
    vod_writer: '',
    vod_behind: '',
    vod_area: '',
    vod_lang: '',
    vod_year: '',
    vod_tag: '',
    vod_class: '',
    vod_douban_id: '',
    vod_douban_score: '',
    vod_rel_vod: '',
    vod_rel_art: '',
    vod_publish_time: '',
    vod_pubdate: '',
    vod_total: '0',
    vod_serial: '',
    vod_tv: '',
    vod_weekday: '',
    vod_duration: '',
    vod_version: '',
    vod_state: '',
    vod_author: '',
    vod_jumpurl: '',
    vod_trysee: '0',
    vod_play_url: '',
    vod_play_from: 'm3u8',
    vod_play_note: '',
    vod_play_server: 'no',
    vod_down_url: '',
    vod_down_from: '',
    vod_down_note: '',
    vod_down_server: '',
    play_groups: [{ from: 'm3u8', server: 'no', note: '', url: '' }],
    down_groups: [{ from: '', server: 'no', note: '', url: '' }],
    plot_rows: [{ name: '', detail: '' }],
    vod_points: '0',
    vod_points_play: '0',
    vod_points_down: '0',
    vod_hits: '0',
    vod_hits_day: '0',
    vod_hits_week: '0',
    vod_hits_month: '0',
    vod_up: '0',
    vod_down: '0',
    vod_pwd: '',
    vod_pwd_url: '',
    vod_pwd_play: '',
    vod_pwd_play_url: '',
    vod_pwd_down: '',
    vod_pwd_down_url: '',
    vod_audit_remark: '',
    vod_tpl: '',
    vod_tpl_play: '',
    vod_tpl_down: '',
  }
}

export function applyVodInfo(model: VodEditModel, info: Partial<VodRow> & Record<string, unknown>) {
  model.vod_id = Number(info.vod_id || 0)
  model.type_id = info.type_id ? info.type_id : undefined
  model.vod_name = String(info.vod_name || '')
  model.vod_sub = String(info.vod_sub || '')
  model.vod_en = String(info.vod_en || '')
  model.vod_letter = String(info.vod_letter || '')
  model.vod_status = Number(info.vod_status ?? 1)
  model.vod_level = Number(info.vod_level ?? 0)
  model.vod_lock = Number(info.vod_lock ?? 0)
  model.vod_isend = Number(info.vod_isend ?? 1)
  model.vod_copyright = Number(info.vod_copyright ?? 0)
  model.vod_color = String(info.vod_color || '')
  model.vod_pic = String(info.vod_pic || '')
  model.vod_pic_original = String(info.vod_pic_original || '')
  model.vod_pic_thumb = String(info.vod_pic_thumb || '')
  model.vod_pic_slide = String(info.vod_pic_slide || '')
  model.vod_pic_screenshot = String(info.vod_pic_screenshot || '')
  model.vod_blurb = String(info.vod_blurb || '')
  model.vod_content = String(info.vod_content || '')
  model.vod_remarks = String(info.vod_remarks || '')
  model.vod_actor = String(info.vod_actor || '')
  model.vod_director = String(info.vod_director || '')
  model.vod_writer = String(info.vod_writer || '')
  model.vod_behind = String(info.vod_behind || '')
  model.vod_area = String(info.vod_area || '')
  model.vod_lang = String(info.vod_lang || '')
  model.vod_year = String(info.vod_year || '')
  model.vod_tag = String(info.vod_tag || '')
  model.vod_class = String(info.vod_class || '')
  model.vod_douban_id = String(info.vod_douban_id || '')
  model.vod_douban_score = String(info.vod_douban_score || '')
  model.vod_rel_vod = String(info.vod_rel_vod || '')
  model.vod_rel_art = String(info.vod_rel_art || '')
  model.vod_publish_time = String(info.vod_publish_time || '')
  model.vod_pubdate = String(info.vod_pubdate || '')
  model.vod_total = String(info.vod_total ?? '0')
  model.vod_serial = String(info.vod_serial || '')
  model.vod_tv = String(info.vod_tv || '')
  model.vod_weekday = String(info.vod_weekday || '')
  model.vod_duration = String(info.vod_duration || '')
  model.vod_version = String(info.vod_version || '')
  model.vod_state = String(info.vod_state || '')
  model.vod_author = String(info.vod_author || '')
  model.vod_jumpurl = String(info.vod_jumpurl || '')
  model.vod_trysee = String(info.vod_trysee ?? '0')
  model.vod_play_url = String(info.vod_play_url || '')
  model.vod_play_from = String(info.vod_play_from || 'm3u8')
  model.vod_play_note = String(info.vod_play_note || '')
  model.vod_play_server = String(info.vod_play_server || 'no')
  model.vod_down_url = String(info.vod_down_url || '')
  model.vod_down_from = String(info.vod_down_from || '')
  model.vod_down_note = String(info.vod_down_note || '')
  model.vod_down_server = String(info.vod_down_server || '')
  if (Array.isArray(info.play_groups) && info.play_groups.length) {
    model.play_groups = info.play_groups as PlayUrlRow[]
  } else {
    model.play_groups = parsePlayGroups(
      model.vod_play_from,
      model.vod_play_url,
      model.vod_play_note,
      model.vod_play_server,
    )
  }
  if (Array.isArray(info.down_groups) && info.down_groups.length) {
    model.down_groups = info.down_groups as PlayUrlRow[]
  } else {
    model.down_groups = parsePlayGroups(
      model.vod_down_from,
      model.vod_down_url,
      model.vod_down_note,
      model.vod_down_server,
    )
  }
  const plotName = String(info.vod_plot_name || '')
  const plotDetail = String(info.vod_plot_detail || '')
  if (plotName || plotDetail) {
    const names = plotName.split('$$$')
    const details = plotDetail.split('$$$')
    model.plot_rows = names.map((name, i) => ({ name, detail: details[i] || '' }))
  }
  model.vod_points = String(info.vod_points ?? '0')
  model.vod_points_play = String(info.vod_points_play ?? '0')
  model.vod_points_down = String(info.vod_points_down ?? '0')
  model.vod_hits = String(info.vod_hits ?? '0')
  model.vod_hits_day = String(info.vod_hits_day ?? '0')
  model.vod_hits_week = String(info.vod_hits_week ?? '0')
  model.vod_hits_month = String(info.vod_hits_month ?? '0')
  model.vod_up = String(info.vod_up ?? '0')
  model.vod_down = String(info.vod_down ?? '0')
  model.vod_pwd = String(info.vod_pwd || '')
  model.vod_pwd_url = String(info.vod_pwd_url || '')
  model.vod_pwd_play = String(info.vod_pwd_play || '')
  model.vod_pwd_play_url = String(info.vod_pwd_play_url || '')
  model.vod_pwd_down = String(info.vod_pwd_down || '')
  model.vod_pwd_down_url = String(info.vod_pwd_down_url || '')
  model.vod_audit_remark = String(info.vod_audit_remark || '')
  model.vod_tpl = String(info.vod_tpl || '')
  model.vod_tpl_play = String(info.vod_tpl_play || '')
  model.vod_tpl_down = String(info.vod_tpl_down || '')
}

export function vodModelToPayload(model: VodEditModel): Record<string, unknown> {
  const play = serializePlayGroups(model.play_groups)
  const down = serializePlayGroups(model.down_groups)
  return {
    ...model,
    vod_play_from: play.from,
    vod_play_url: play.url,
    vod_play_note: play.note,
    vod_play_server: play.server,
    vod_down_from: down.from,
    vod_down_url: down.url,
    vod_down_note: down.note,
    vod_down_server: down.server,
    vod_plot_name: model.plot_rows.map((r) => r.name).join('$$$'),
    vod_plot_detail: model.plot_rows.map((r) => r.detail).join('$$$'),
  }
}

/** 视频模块路由前缀（`/mac/<moduleKey>`），随菜单模块 id 走，不写死 */
export function vodRouteBase(moduleKey: unknown) {
  return `/mac/${String(moduleKey || '4')}`
}
