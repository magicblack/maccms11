/**
 * 数据库管理（v11 `/admin/database`，阶段 12D）。
 *
 * 与 v10 的数据库页形态差别很大，几条口径直接决定页面怎么写：
 * - **不提供任意 SQL 执行入口**（v11 取舍 1，那是一个完整提权面），只有
 *   `optimize`/`repair`/`analyze` 三个白名单动作，`table` 必须命中表清单；
 *   其中 `repair` 对 InnoDB 是无效操作，返回结果里只有 MySQL 的提示文字，
 *   要原样展示，不能让站长以为点了就修好了；
 * - 备份/还原**一律走队列、不落节点本地盘**，创建出来是任务（queued/running/
 *   done/failed），要看状态而不是当同步操作；
 * - 还原是破坏性操作，必须提交该备份的 sha256 校验和做二次确认。
 */
import { http } from '@/adapters/http'
import { tr } from '@/api/i18nLabels'

export type DbTable = {
  name: string
  rows: number
  data_bytes: number
  index_bytes: number
  engine: string | null
}

export type DbMaintainAction = 'optimize' | 'analyze' | 'repair'

export type DbMaintainResultRow = {
  table: string
  op: string
  msg_type: string
  msg_text: string
}

export type DbBackupTask = {
  id: number
  type: 'backup' | 'restore'
  status: 'queued' | 'running' | 'done' | 'failed'
  source_backup_id: number | null
  pre_backup_id: number | null
  size_bytes: number | null
  checksum: string | null
  table_count: number | null
  /** ：只备份了这些表；null = 全部 */
  tables?: string[] | null
  row_count: number | null
  error_message: string | null
  created_at: string
  started_at: string | null
  finished_at: string | null
}

export const DB_MAINTAIN_ACTIONS: { label: string; value: DbMaintainAction }[] = [
  { get label() { return tr('api.database.optimize') }, value: 'optimize' },
  { get label() { return tr('api.database.analyze') }, value: 'analyze' },
]

export const DB_TASK_STATUS_TEXT: Record<DbBackupTask['status'], string> = {
  get queued() { return tr('api.common.job.queued') },
  get running() { return tr('api.common.job.running') },
  get done() { return tr('api.common.job.done') },
  get failed() { return tr('api.common.job.failed') },
}

export const DB_TASK_STATUS_COLOR: Record<DbBackupTask['status'], string> = {
  queued: 'default',
  running: 'processing',
  done: 'green',
  failed: 'red',
}

export const DB_TASK_TYPE_TEXT: Record<DbBackupTask['type'], string> = {
  get backup() { return tr('api.database.backup') },
  get restore() { return tr('api.database.restore') },
}

export async function fetchDbTables(): Promise<DbTable[]> {
  const data = (await http.get<{ items?: DbTable[] }>('/admin/database/tables')) as unknown as {
    items?: DbTable[]
  }
  return data?.items || []
}

export async function maintainTable(
  action: DbMaintainAction,
  table: string,
): Promise<DbMaintainResultRow[]> {
  const data = (await http.post<{ result?: DbMaintainResultRow[] }>('/admin/database/maintain', {
    action,
    table,
  })) as unknown as { result?: DbMaintainResultRow[] }
  return data?.result || []
}

export async function fetchDbBackups(params: {
  page?: number
  per_page?: number
}): Promise<{ items: DbBackupTask[]; total: number }> {
  const data = (await http.get<{ items?: DbBackupTask[]; pagination?: { total?: number } }>(
    '/admin/database/backups',
    { params: { page: params.page ?? 1, per_page: params.per_page ?? 20 } },
  )) as unknown as { items?: DbBackupTask[]; pagination?: { total?: number } }
  return { items: data?.items || [], total: Number(data?.pagination?.total || 0) }
}

/** 创建备份任务（走队列，回来后是 queued）。`tables` 为空表示全部 */
export async function createDbBackup(tables: string[] = []): Promise<DbBackupTask> {
  return (await http.post<DbBackupTask>(
    '/admin/database/backups',
    tables.length ? { tables } : undefined,
  )) as unknown as DbBackupTask
}

/** `SHOW COLUMNS` 一行 */
export type DbColumn = {
  field: string
  type: string
  null: string
  key: string
  default: string | null
  extra: string
}

export async function fetchDbColumns(table: string): Promise<DbColumn[]> {
  const data = (await http.get<{ items?: DbColumn[] }>('/admin/database/columns', {
    params: { table },
  })) as unknown as { items?: DbColumn[] }
  return data?.items || []
}

export async function fetchDbBackup(id: number | string): Promise<DbBackupTask> {
  return (await http.get<DbBackupTask>(
    `/admin/database/backups/${encodeURIComponent(String(id))}`,
  )) as unknown as DbBackupTask
}

export async function removeDbBackup(id: number | string) {
  return http.delete<unknown>(`/admin/database/backups/${encodeURIComponent(String(id))}`)
}

/** 还原：必须带上该备份的 sha256 校验和，否则 422 */
export async function restoreDbBackup(id: number | string, checksum: string): Promise<DbBackupTask> {
  return (await http.post<DbBackupTask>(
    `/admin/database/backups/${encodeURIComponent(String(id))}/restore`,
    { checksum },
  )) as unknown as DbBackupTask
}

/** 字节数转可读单位 */
export function formatBytes(bytes?: number | null): string {
  if (bytes === null || bytes === undefined || !Number.isFinite(bytes)) return '—'
  const units = ['B', 'KB', 'MB', 'GB', 'TB']
  let value = Number(bytes)
  let unit = 0
  while (value >= 1024 && unit < units.length - 1) {
    value /= 1024
    unit += 1
  }
  return `${unit === 0 ? value : Math.round(value * 100) / 100} ${units[unit]}`
}
