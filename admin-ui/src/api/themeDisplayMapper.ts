import { cloneDeep, isEqual } from 'lodash-es'
import type { ThemeDisplayConfig } from '@/api/generated/models/themeDisplayConfig'
import type { ThemeDisplayConfigUpdate } from '@/api/generated/models/themeDisplayConfigUpdate'

/** F4：list_cover / cover_ratio 已从 UI 退役，不进托管组（不随保存提交）；GET 映射仍保留在下方以吞旧字段。 */
const UI_MANAGED_GROUPS: (keyof ThemeDisplayConfig)[] = [
  'logo',
  'lazy',
  'head',
  'foot',
  'contact',
  'site_card',
  'app_dl',
  'type',
  'vod',
  'hotvod',
  'manga',
  'art',
  'topic',
  'banner',
  'show',
  'play',
  'nav',
  'color',
  'gbook',
  'user',
  'seos',
  'ads',
  'actor',
  'rank',
  'links',
  'playlink',
  'allmenu',
  'bnav',
  // （cover_ratio 已退役出 UI）
  'badge',
  'ad_slots',
  'homemenu',
  // 
  'live',
]

export function boolToUi(value: boolean): '0' | '1' {
  return value ? '1' : '0'
}

export function boolFromUi(value: unknown): boolean {
  return String(value) === '1'
}

function mapBoolsToUi(value: unknown): unknown {
  if (Array.isArray(value)) return value.map(mapBoolsToUi)
  if (value && typeof value === 'object') {
    const out: Record<string, unknown> = {}
    for (const [k, v] of Object.entries(value as Record<string, unknown>)) {
      if (typeof v === 'boolean') out[k] = boolToUi(v)
      else out[k] = mapBoolsToUi(v)
    }
    return out
  }
  return value
}

function mapBoolsFromUi(value: unknown): unknown {
  if (Array.isArray(value)) return value.map(mapBoolsFromUi)
  if (value && typeof value === 'object') {
    const out: Record<string, unknown> = {}
    for (const [k, v] of Object.entries(value as Record<string, unknown>)) {
      if (v === '0' || v === '1') out[k] = boolFromUi(v)
      else out[k] = mapBoolsFromUi(v)
    }
    return out
  }
  return value
}

function htitleGroupToUi(group: { hbtn: boolean; htitle: string; hnum: number }) {
  return {
    hbtn: boolToUi(group.hbtn),
    htitle: group.htitle,
    hnum: String(group.hnum),
  }
}

function colorGroupToUi(group: { select: string; sbtn: boolean; ms: string; mbtn: boolean }) {
  return {
    select: String(group.select ?? '0'),
    sbtn: boolToUi(group.sbtn),
    ms: group.ms,
    mbtn: boolToUi(group.mbtn),
  }
}

function colorGroupFromUi(raw: Record<string, unknown>) {
  const msRaw = String(raw.ms ?? 'white')
  return {
    select: String(raw.select ?? '0'),
    sbtn: boolFromUi(raw.sbtn),
    ms: msRaw === 'black' ? 'dark' : msRaw,
    mbtn: boolFromUi(raw.mbtn),
  }
}

function htitleGroupFromUi(raw: Record<string, unknown>) {
  return {
    hbtn: boolFromUi(raw.hbtn),
    htitle: String(raw.htitle ?? ''),
    hnum: Number(raw.hnum ?? 0),
  }
}
export function apiConfigToUiForm(cfg: ThemeDisplayConfig): Record<string, unknown> {
  return {
    logo: { ...cfg.logo },
    lazy: cfg.lazy,
    head: { ...cfg.head },
    foot: { ...cfg.foot },
    contact: { ...cfg.contact },
    site_card: { ...cfg.site_card },
    app_dl: { ...cfg.app_dl },
    type: {
      hom: (cfg.type.hom || []).map((row) => ({
        id: row.id != null ? String(row.id) : '',
        icon_l: row.icon_l ?? '',
        icon_b: row.icon_b ?? '',
        cover: row.cover === 'h' ? 'h' : 'v',
      })),
    },
    vod: { hnum: String(cfg.vod.hnum ?? 0) },
    hotvod: {
      btn: boolToUi(cfg.hotvod.btn),
      title: cfg.hotvod.title,
      tabs: (cfg.hotvod.tabs || []).map((tab) => ({
        id: tab.id != null ? String(tab.id) : '',
        icon_l: tab.icon_l ?? '',
        icon_b: tab.icon_b ?? '',
      })),
    },
    manga: htitleGroupToUi(cfg.manga),
    art: htitleGroupToUi(cfg.art),
    topic: {
      hbtn: boolToUi(cfg.topic.hbtn),
      cells: (cfg.topic.cells || []).map((cell) => ({
        id: cell.id != null ? String(cell.id) : '',
        title: cell.title ?? '',
        sub: cell.sub ?? '',
      })),
    },
    banner: mapBoolsToUi(cfg.banner) as Record<string, unknown>,
    show: { ...cfg.show },
    play: { ...cfg.play, chatroom: boolToUi(cfg.play.chatroom ?? true) },
    // F4：GET 仍吞旧字段；不在 UI_MANAGED_GROUPS，不会随 PUT 提交
    list_cover: {
      manga: cfg.list_cover?.manga,
      art: cfg.list_cover?.art,
      live_default: cfg.list_cover?.live_default === 'h' ? 'h' : 'v',
      vod: (cfg.list_cover?.vod || []).map((row) => ({
        id: row.id != null ? String(row.id) : '',
        cover: row.cover ?? 'h',
      })),
    },
    nav: {
      id: cfg.nav.id ?? '',
      customs: (cfg.nav.customs || []).map((row) => ({
        enabled: boolToUi(row.enabled),
        name: row.name ?? '',
        link: row.link ?? '',
      })),
    },
    color: colorGroupToUi(cfg.color),
    gbook: { ...cfg.gbook },
    user: { ...cfg.user },
    seos: { ...cfg.seos },
    // ：`ads.btn` 是三态整数（0 关闭、1 开启、2 VIP 会员隐藏），按字符串交给单选框
    ads: { ...(mapBoolsToUi(cfg.ads) as Record<string, unknown>), btn: String(cfg.ads.btn ?? 0) },
    actor: mapBoolsToUi(cfg.actor) as Record<string, unknown>,
    rank: {
      ...(mapBoolsToUi(cfg.rank) as Record<string, unknown>),
      num: String(cfg.rank.num ?? 10),
    },
    links: {
      ...(mapBoolsToUi(cfg.links) as Record<string, unknown>),
      num: String(cfg.links.num ?? 20),
    },
    playlink: mapBoolsToUi(cfg.playlink) as Record<string, unknown>,
    allmenu: (cfg.allmenu || []).map((row) => ({
      id: row.id != null ? String(row.id) : '',
      name: row.name ?? '',
      icon: row.icon ?? '',
    })),
    bnav: (cfg.bnav || []).map((row) => ({
      id: row.id != null ? String(row.id) : '',
      name: row.name ?? '',
      link: row.link ?? '',
      icon_light_nor: row.icon_light_nor ?? '',
      icon_light_sel: row.icon_light_sel ?? '',
      icon_dark_nor: row.icon_dark_nor ?? '',
      icon_dark_sel: row.icon_dark_sel ?? '',
    })),
    // F4：GET 仍吞旧 cover_ratio；不进托管组
    cover_ratio: {
      h_w: String(cfg.cover_ratio?.h_w ?? 69),
      h_h: String(cfg.cover_ratio?.h_h ?? 40),
      v_w: String(cfg.cover_ratio?.v_w ?? 20),
      v_h: String(cfg.cover_ratio?.v_h ?? 29),
    },
    badge: {
      serial_btn: boolToUi(cfg.badge?.serial_btn ?? true),
      cover_sub_btn: boolToUi(cfg.badge?.cover_sub_btn ?? true),
    },
    ad_slots: cloneDeep(cfg.ad_slots ?? {}),
    homemenu: (cfg.homemenu || []).map((row) => ({
      id: row.id != null ? String(row.id) : '',
      name: row.name ?? '',
      icon: row.icon ?? '',
    })),
    live: htitleGroupToUi(cfg.live ?? { hbtn: true, htitle: '', hnum: 6 }),
  }
}

function uiFormToApiGroup(key: keyof ThemeDisplayConfig, ui: Record<string, unknown>): unknown {
  const raw = ui[key]
  if (raw == null || typeof raw !== 'object') {
    if (key === 'lazy') return String(ui.lazy ?? '')
    return raw
  }

  switch (key) {
    case 'logo':
    case 'head':
    case 'foot':
    case 'contact':
    case 'site_card':
    case 'app_dl':
    case 'show':
    case 'gbook':
    case 'user':
    case 'seos':
      return cloneDeep(raw)
    case 'playlink':
    case 'badge':
      return mapBoolsFromUi(raw)
    case 'play': {
      const p = raw as Record<string, unknown>
      return { height: String(p.height ?? ''), notice: String(p.notice ?? ''), chatroom: boolFromUi(p.chatroom) }
    }
    case 'cover_ratio': {
      // F4：UI 已不提交；保留分支供旧客户端/测试直调
      const r = raw as Record<string, unknown>
      const num = (v: unknown) => (v === '' || v == null ? '' : Number.isFinite(Number(v)) ? Number(v) : String(v))
      return { h_w: num(r.h_w), h_h: num(r.h_h), v_w: num(r.v_w), v_h: num(r.v_h) }
    }
    case 'ad_slots':
      return cloneDeep(raw)
    case 'homemenu':
      return (Array.isArray(raw) ? raw : []).map((row) => {
        const r = row as Record<string, unknown>
        const idNum = Number(r.id)
        return { id: Number.isFinite(idNum) && idNum > 0 ? idNum : 0, name: String(r.name ?? ''), icon: String(r.icon ?? '') }
      })
    case 'live': {
      // ：条数只有 12 与 6 两档（v10 非 12 一律 6）
      const group = htitleGroupFromUi(raw as Record<string, unknown>)
      return { ...group, hnum: group.hnum === 12 ? 12 : 6 }
    }
    case 'lazy':
      return String(ui.lazy ?? '')
    case 'type': {
      const hom = Array.isArray((raw as { hom?: unknown }).hom) ? (raw as { hom: unknown[] }).hom : []
      return {
        hom: hom.map((row) => {
          const r = row as Record<string, unknown>
          const idNum = Number(r.id)
          return {
            id: Number.isFinite(idNum) && idNum > 0 ? idNum : 0,
            icon_l: String(r.icon_l ?? ''),
            icon_b: String(r.icon_b ?? ''),
            // F4 UI 已退役 type.hom.cover；透传以免整组保存抹掉旧值
            cover: String(r.cover) === 'h' ? 'h' : 'v',
          }
        }),
      }
    }
    case 'vod':
      return { hnum: Number((raw as { hnum?: unknown }).hnum ?? 0) }
    case 'hotvod': {
      const h = raw as Record<string, unknown>
      const tabs = Array.isArray(h.tabs) ? h.tabs : []
      return {
        btn: boolFromUi(h.btn),
        title: String(h.title ?? ''),
        tabs: tabs.map((tab) => {
          const t = tab as Record<string, unknown>
          const idNum = Number(t.id)
          return {
            id: Number.isFinite(idNum) && idNum > 0 ? idNum : 0,
            icon_l: String(t.icon_l ?? ''),
            icon_b: String(t.icon_b ?? ''),
          }
        }),
      }
    }
    case 'manga':
    case 'art':
      return htitleGroupFromUi(raw as Record<string, unknown>)
    case 'topic': {
      const tp = raw as Record<string, unknown>
      const cells = Array.isArray(tp.cells) ? tp.cells : []
      return {
        hbtn: boolFromUi(tp.hbtn),
        cells: cells.map((cell) => {
          const c = cell as Record<string, unknown>
          const idNum = Number(c.id)
          return {
            id: Number.isFinite(idNum) && idNum > 0 ? idNum : 0,
            title: String(c.title ?? ''),
            sub: String(c.sub ?? ''),
          }
        }),
      }
    }
    case 'banner':
      return mapBoolsFromUi(raw)
    case 'color':
      return colorGroupFromUi(raw as Record<string, unknown>)
    case 'ads': {
      const r = raw as Record<string, unknown>
      const btn = Number(r.btn ?? 0)
      return { ...(mapBoolsFromUi(raw) as Record<string, unknown>), btn: btn === 1 || btn === 2 ? btn : 0 }
    }
    case 'actor':
      return mapBoolsFromUi(raw)
    case 'rank': {
      const r = raw as Record<string, unknown>
      return {
        hbtn: boolFromUi(r.hbtn),
        hby: String(r.hby ?? 'all'),
        hid: String(r.hid ?? ''),
        htitle: String(r.htitle ?? ''),
        btn: boolFromUi(r.btn),
        title: String(r.title ?? ''),
        num: Number(r.num ?? 10),
        id: String(r.id ?? ''),
      }
    }
    case 'links': {
      const r = raw as Record<string, unknown>
      return {
        btn: boolFromUi(r.btn),
        title: String(r.title ?? ''),
        num: Number(r.num ?? 20),
      }
    }
    case 'list_cover': {
      // F4：UI 已不提交；保留分支供旧客户端/测试直调
      const lc = raw as Record<string, unknown>
      const vod = Array.isArray(lc.vod) ? lc.vod : []
      return {
        manga: lc.manga,
        art: lc.art,
        live_default: String(lc.live_default) === 'h' ? 'h' : 'v',
        vod: vod.map((row) => {
          const r = row as Record<string, unknown>
          const idNum = Number(r.id)
          const cover = String(r.cover ?? 'h')
          return {
            id: Number.isFinite(idNum) && idNum > 0 ? idNum : 0,
            cover: cover === 'v' ? 'v' : 'h',
          }
        }),
      }
    }
    case 'nav': {
      const n = raw as Record<string, unknown>
      const customs = Array.isArray(n.customs) ? n.customs : []
      return {
        id: String(n.id ?? ''),
        customs: customs.map((row) => {
          const r = row as Record<string, unknown>
          return {
            enabled: boolFromUi(r.enabled),
            name: String(r.name ?? ''),
            link: String(r.link ?? ''),
          }
        }),
      }
    }
    case 'allmenu':
      return (Array.isArray(raw) ? raw : []).map((row) => {
        const r = row as Record<string, unknown>
        const idNum = Number(r.id)
        return {
          id: Number.isFinite(idNum) && idNum > 0 ? idNum : 0,
          name: String(r.name ?? ''),
          icon: String(r.icon ?? ''),
        }
      })
    case 'bnav':
      return (Array.isArray(raw) ? raw : []).map((row) => {
        const r = row as Record<string, unknown>
        const idNum = Number(r.id)
        return {
          id: Number.isFinite(idNum) && idNum > 0 ? idNum : 0,
          name: String(r.name ?? ''),
          link: String(r.link ?? ''),
          icon_light_nor: String(r.icon_light_nor ?? ''),
          icon_light_sel: String(r.icon_light_sel ?? ''),
          icon_dark_nor: String(r.icon_dark_nor ?? ''),
          icon_dark_sel: String(r.icon_dark_sel ?? ''),
        }
      })
    default:
      return cloneDeep(raw)
  }
}

export function uiFormToApiConfig(ui: Record<string, unknown>): ThemeDisplayConfig {
  const out = {} as ThemeDisplayConfig
  for (const key of UI_MANAGED_GROUPS) {
    ;(out as unknown as Record<string, unknown>)[key] = uiFormToApiGroup(key, ui)
  }
  return out
}

/** 只提交相对 baseline 有变更的顶层分组 */
export function buildThemeDisplayPatch(
  ui: Record<string, unknown>,
  baseline: ThemeDisplayConfig,
): ThemeDisplayConfigUpdate {
  const next = uiFormToApiConfig(ui)
  const patch: ThemeDisplayConfigUpdate = {}
  for (const key of UI_MANAGED_GROUPS) {
    const before = baseline[key]
    const after = next[key]
    if (!isEqual(before, after)) {
      ;(patch as Record<string, unknown>)[key] = after
    }
  }
  return patch
}
