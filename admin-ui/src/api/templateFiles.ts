/**
 * 模板包文件浏览 / 在线编辑 / 历史回滚（阶段 19 TPL-1）。
 *
 * 封装 generated `adminTemplateFile*`；`relpath` 按段 encode，保留 `/`。
 */
import {
  adminTemplateFileDestroy,
  adminTemplateFileHistory,
  adminTemplateFileRollback,
  adminTemplateFileSave,
  adminTemplateFileShow,
  adminTemplateFileTree,
} from '@/api/generated/endpoints/admin-template'
import type { TemplateFileContent } from '@/api/generated/models/templateFileContent'
import type { TemplateFileEntry } from '@/api/generated/models/templateFileEntry'
import type { TemplateFileHistoryEntry } from '@/api/generated/models/templateFileHistoryEntry'
import type { TemplateFileSaveResult } from '@/api/generated/models/templateFileSaveResult'

function encodeRelPath(relpath: string): string {
  return String(relpath || '')
    .split('/')
    .filter((s) => s.length > 0)
    .map(encodeURIComponent)
    .join('/')
}

export async function fetchTemplateFileTree(dir: string): Promise<TemplateFileEntry[]> {
  const data = (await adminTemplateFileTree(dir)) as unknown as { items?: TemplateFileEntry[] }
  return data?.items || []
}

export async function fetchTemplateFile(dir: string, relpath: string): Promise<TemplateFileContent> {
  return (await adminTemplateFileShow(dir, encodeRelPath(relpath))) as unknown as TemplateFileContent
}

export async function saveTemplateFile(
  dir: string,
  relpath: string,
  content: string,
): Promise<TemplateFileSaveResult> {
  return (await adminTemplateFileSave(dir, encodeRelPath(relpath), {
    content,
  })) as unknown as TemplateFileSaveResult
}

export async function deleteTemplateFile(dir: string, relpath: string): Promise<TemplateFileSaveResult> {
  return (await adminTemplateFileDestroy(dir, encodeRelPath(relpath))) as unknown as TemplateFileSaveResult
}

export async function fetchTemplateFileHistory(
  dir: string,
  path: string,
): Promise<TemplateFileHistoryEntry[]> {
  const data = (await adminTemplateFileHistory(dir, { path })) as unknown as {
    items?: TemplateFileHistoryEntry[]
  }
  return data?.items || []
}

export async function rollbackTemplateFile(
  dir: string,
  path: string,
  timestamp: string,
): Promise<TemplateFileSaveResult> {
  return (await adminTemplateFileRollback(dir, {
    path,
    timestamp,
  })) as unknown as TemplateFileSaveResult
}

/** 把扁平清单折叠成「当前前缀下的目录 + 直接子文件」 */
export function groupTemplateEntriesAtPrefix(
  all: TemplateFileEntry[],
  prefix: string,
): {
  dirs: { name: string; path: string; size: number; mtime: string }[]
  files: TemplateFileEntry[]
} {
  const prefixNorm = String(prefix || '').replace(/^\/+|\/+$/g, '')
  const dirSizes = new Map<string, number>()
  /** 目录的修改时间取其下文件的最新 `mtime`（ISO 8601 同时区，字符串比较即时间比较） */
  const dirMtimes = new Map<string, string>()
  const touchDir = (dirName: string, e: TemplateFileEntry) => {
    dirSizes.set(dirName, (dirSizes.get(dirName) || 0) + e.size)
    const prev = dirMtimes.get(dirName) || ''
    if ((e.mtime || '') > prev) dirMtimes.set(dirName, e.mtime)
  }
  const files: TemplateFileEntry[] = []

  for (const e of all) {
    const p = e.path
    if (prefixNorm) {
      if (!p.startsWith(`${prefixNorm  }/`)) continue
      const rest = p.slice(prefixNorm.length + 1)
      const slash = rest.indexOf('/')
      if (slash === -1) {
        files.push(e)
      } else {
        touchDir(rest.slice(0, slash), e)
      }
    } else {
      const slash = p.indexOf('/')
      if (slash === -1) {
        files.push(e)
      } else {
        touchDir(p.slice(0, slash), e)
      }
    }
  }

  const dirs = [...dirSizes.entries()]
    .map(([name, size]) => ({
      name,
      path: prefixNorm ? `${prefixNorm}/${name}` : name,
      size,
      mtime: dirMtimes.get(name) || '',
    }))
    .sort((a, b) => a.name.localeCompare(b.name))
  files.sort((a, b) => a.path.localeCompare(b.path))
  return { dirs, files }
}

/** 目录树 / 广告列表的 `mtime`（ISO 8601）按本地时间显示成 `YYYY-MM-DD HH:mm:ss` */
export function formatMtime(iso: string | null | undefined): string {
  if (!iso) return '—'
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return '—'
  const p = (n: number) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}:${p(d.getSeconds())}`
}

export function formatByteSize(n: number): string {
  if (!Number.isFinite(n) || n < 0) return '—'
  if (n < 1024) return `${n} B`
  if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`
  return `${(n / (1024 * 1024)).toFixed(1)} MB`
}

export function parentDirPath(path: string): string {
  const p = String(path || '').replace(/^\/+|\/+$/g, '')
  if (!p) return ''
  const i = p.lastIndexOf('/')
  return i === -1 ? '' : p.slice(0, i)
}

export function joinTemplatePath(prefix: string, name: string): string {
  const base = String(prefix || '').replace(/^\/+|\/+$/g, '')
  const leaf = String(name || '').replace(/^\/+/, '')
  return base ? `${base}/${leaf}` : leaf
}
