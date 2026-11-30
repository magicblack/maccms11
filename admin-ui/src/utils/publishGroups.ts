export type PublishGroup = {
  id: string
  title: string
  hint: string
  urls: string[]
}

export const PUBLISH_GROUP_MAX = 20
export const PUBLISH_URL_MAX = 30

/** 从 site_publish_groups JSON 或 UI 数组解析 */
export function parsePublishGroups(raw: unknown): PublishGroup[] {
  if (Array.isArray(raw)) {
    return normalizeGroups(raw)
  }
  const text = String(raw ?? '').trim()
  if (!text) return []
  try {
    const data = JSON.parse(text) as unknown
    return Array.isArray(data) ? normalizeGroups(data) : []
  } catch {
    return []
  }
}

function normalizeGroups(rows: unknown[]): PublishGroup[] {
  const out: PublishGroup[] = []
  for (const row of rows) {
    if (out.length >= PUBLISH_GROUP_MAX) break
    if (!row || typeof row !== 'object') continue
    const item = row as Record<string, unknown>
    const id = String(item.id ?? '').trim()
    const title = String(item.title ?? '').trim()
    if (!id || !title) continue
    const urlsRaw = Array.isArray(item.urls) ? item.urls : ['']
    const urls = urlsRaw.map((u) => String(u).trim()).filter(Boolean)
    out.push({
      id,
      title,
      hint: String(item.hint ?? ''),
      urls: urls.length ? urls : [''],
    })
  }
  return out
}

export function createEmptyPublishGroup(index: number): PublishGroup {
  return {
    id: `group${index + 1}`,
    title: '',
    hint: '',
    urls: [''],
  }
}

/**
 * 转为 v11 的 `publish_groups`（**JSON 字符串**，契约上限 120000 字符）。
 * 提交前按服务端同一套规则裁剪：丢掉没 id/title 的组、丢掉没 URL 的组，
 * 组内 URL 去空、每组最多 30 条、最多 20 组——省一次 422。
 */
export function publishGroupsToJson(groups: unknown): string {
  const list = (Array.isArray(groups) ? groups : []) as PublishGroup[]
  const rows = list
    .slice(0, PUBLISH_GROUP_MAX)
    .map((g) => ({
      id: String(g?.id ?? '').trim(),
      title: String(g?.title ?? '').trim(),
      hint: String(g?.hint ?? '').trim(),
      urls: (Array.isArray(g?.urls) ? g.urls : [])
        .map((u) => String(u).trim())
        .filter(Boolean)
        .slice(0, PUBLISH_URL_MAX),
    }))
    .filter((g) => g.id && g.title && g.urls.length > 0)
  return JSON.stringify(rows)
}

/** 有效域名组数（前端提交前自检用：开关打开时至少要有一组，否则后端 422） */
export function validPublishGroupCount(groups: unknown): number {
  const list = (Array.isArray(groups) ? groups : []) as PublishGroup[]
  return list.filter(
    (g) => String(g?.id ?? '').trim() && String(g?.title ?? '').trim() && (g?.urls || []).some((u) => String(u).trim()),
  ).length
}

/** 域名组 id 的格式（契约：`^[a-z0-9_-]{1,32}$`） */
export const PUBLISH_GROUP_ID_RE = /^[a-z0-9_-]{1,32}$/
