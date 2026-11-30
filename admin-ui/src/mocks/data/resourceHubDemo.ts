/**
 * MSW / 无后端时的资源站中心演示数据（对齐 v10 ResourceHub 分类结构）。
 *
 * 形状是 **v10 的**（`title`/`mid`/`desc` 那套字符串字段），与 v11 契约的
 * `ResourceHubSite`（`category`/`health`/`collect_id` 等）不是一回事，
 * 所以类型在本文件内自持，不复用 api 层类型。
 */
type ResourceHubSite = {
  name: string
  url: string
  type: string
  mid: string
  desc: string
  recommend?: number
  verified?: boolean
}

type ResourceHubZone = {
  title: string
  sites: ResourceHubSite[]
}

type ResourceHubIndexResult = {
  title: string
  sites: Record<string, ResourceHubZone>
  cloud_error: boolean
}

const CLOUD_BY_ZONE: Record<string, ResourceHubZone> = {
  main: {
    title: '综合资源站（推荐）',
    sites: [
      {
        name: 'MacCMS 演示综合源',
        url: 'https://demo-main.example.com/api.php/provide/vod/',
        type: '2',
        mid: '1',
        desc: 'JSON · 更新快 · 推荐接入',
        recommend: 1,
        verified: true,
      },
    ],
  },
  vod: {
    title: '影视资源站',
    sites: [
      {
        name: '演示资源站 A',
        url: 'https://vod-a.example.com/api.php/provide/vod/',
        type: '2',
        mid: '1',
        desc: 'JSON 接口，含多线路',
        recommend: 1,
        verified: true,
      },
      {
        name: '演示资源站 B',
        url: 'https://vod-b.example.com/api.xml',
        type: '1',
        mid: '1',
        desc: 'XML 接口',
        recommend: 0,
        verified: false,
      },
      {
        name: '演示资源站 C',
        url: 'https://vod-c.example.com/api.php/provide/vod/at/xml/',
        type: '1',
        mid: '1',
        desc: 'XML 子路径',
        recommend: 0,
        verified: true,
      },
    ],
  },
  short: {
    title: '短剧资源站',
    sites: [
      {
        name: '短剧演示源',
        url: 'https://short-drama.example.com/api.php/provide/vod/',
        type: '2',
        mid: '1',
        desc: '短剧专题接口',
        recommend: 0,
        verified: false,
      },
    ],
  },
  art: {
    title: '资讯资源站',
    sites: [
      {
        name: '文章演示源',
        url: 'https://art-feed.example.com/api.php/provide/art/',
        type: '2',
        mid: '2',
        desc: '文章 mid=2',
        recommend: 0,
        verified: true,
      },
    ],
  },
}

let customSites: ResourceHubSite[] = [
  {
    name: '本地测试源',
    url: 'https://collect-local.example.com/api.json',
    type: '2',
    mid: '1',
    desc: '用户自定义资源站（演示）',
  },
]

export function cloneResourceHubDemoSites(): Record<string, ResourceHubZone> {
  const sites: Record<string, ResourceHubZone> = {}
  for (const [key, zone] of Object.entries(CLOUD_BY_ZONE)) {
    sites[key] = {
      title: zone.title,
      sites: zone.sites.map((s) => ({ ...s })),
    }
  }
  sites.custom = {
    title: '自定义资源站',
    sites: customSites.map((s) => ({ ...s })),
  }
  return sites
}

export function buildResourceHubDemoIndex(cloudError = false): ResourceHubIndexResult {
  return {
    title: '资源站中心',
    sites: cloneResourceHubDemoSites(),
    cloud_error: cloudError,
  }
}

export function resourceHubDemoHasSites(data: ResourceHubIndexResult | null | undefined): boolean {
  if (!data?.sites || typeof data.sites !== 'object') return false
  return Object.values(data.sites).some((zone) => Array.isArray(zone.sites) && zone.sites.length > 0)
}

export function resourceHubDemoCheck(_url: string) {
  return { total: 1280 }
}

export function resourceHubDemoAddCustom(payload: Record<string, string>) {
  const name = String(payload.name || '').trim()
  const url = String(payload.url || '').trim()
  if (!name || !url) {
    throw new Error('参数错误')
  }
  customSites.push({
    name,
    url,
    type: String(payload.type || '2'),
    mid: String(payload.mid || '1'),
    desc: String(payload.desc || ''),
  })
}

export function resourceHubDemoDeleteCustom(index: number) {
  if (index < 0 || index >= customSites.length) {
    throw new Error('参数错误')
  }
  customSites.splice(index, 1)
}
