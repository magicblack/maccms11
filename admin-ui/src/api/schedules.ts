/**
 * 定时任务（v11 `/admin/schedules`，阶段 12F）。
 *
 * 注册表由后端代码静态登记，**不可通过接口增删改**，后台只做三件事：
 * 看清单、手动触发一次、看执行记录。
 * 触发是**入队异步**：`POST .../run` 只落一行 `running` 记录就返回，
 * 真正的执行由队列 worker 完成，结果要靠轮询。
 */
import { http } from '@/adapters/http'
import { tr } from '@/api/i18nLabels'

export type ScheduleFrequency = {
  type: 'every_cycle' | 'daily_at' | 'hourly_at'
  /** 仅 every_cycle：循环节奏说明（约数） */
  interval_seconds?: number
  /** 仅 daily_at：`HH:MM` */
  time?: string
  /** 仅 hourly_at：命中该分钟触发 */
  minute?: number
}

export type ScheduleRunStatus = 'running' | 'success' | 'failed'

export type ScheduleRun = {
  id: number
  schedule_key: string
  trigger_type: 'manual' | 'scheduled'
  status: ScheduleRunStatus
  admin_id: number | null
  started_at: string
  finished_at: string | null
  output: string | null
}

export type ScheduleEntry = {
  key: string
  command: string
  description: string
  frequency: ScheduleFrequency
  next_run_at: string | null
  last_run: ScheduleRun | null
  /** 当前是否启用 */
  enabled: boolean
  /** 登记时是否声明可停用；只有 `true` 的任务能通过本页开关切换 */
  toggleable: boolean
}

export const SCHEDULE_RUN_STATUS_TEXT: Record<ScheduleRunStatus, string> = {
  get running() { return tr('api.common.job.running') },
  get success() { return tr('api.schedules.success') },
  get failed() { return tr('api.common.job.failed') },
}

export const SCHEDULE_RUN_STATUS_COLOR: Record<ScheduleRunStatus, string> = {
  running: 'processing',
  success: 'green',
  failed: 'red',
}

/** 频率文案：scheduler 是 60 秒一轮的循环，不是 cron */
export function formatFrequency(freq?: ScheduleFrequency | null): string {
  if (!freq) return '—'
  if (freq.type === 'every_cycle') {
    const sec = Number(freq.interval_seconds || 0)
    return sec > 0 ? tr('api.schedules.everyTickSec', { sec }) : tr('api.schedules.everyTick')
  }
  if (freq.type === 'daily_at') return freq.time ? tr('api.schedules.dailyAt', { time: freq.time }) : tr('api.schedules.dailyAt', { time: '' }).trim()
  if (freq.type === 'hourly_at') {
    const m = Number(freq.minute)
    return Number.isFinite(m) ? tr('api.schedules.hourlyAt', { m: String(m).padStart(2, '0') }) : tr('api.schedules.hourly')
  }
  return '—'
}

export async function fetchSchedules(): Promise<ScheduleEntry[]> {
  const data = (await http.get<{ items?: ScheduleEntry[] }>('/admin/schedules')) as unknown as {
    items?: ScheduleEntry[]
  }
  return data?.items || []
}

/**
 * 单任务启停：body 的 `enabled` 必须是 **JSON 布尔**。
 * 只对登记时声明可停用（`toggleable=true`）的任务生效，其余 422 `schedule_not_toggleable`；
 * 返回写入后的状态（`key`/`enabled`/`toggleable`）。
 */
export async function setScheduleEnabled(key: string, enabled: boolean): Promise<ScheduleEntry> {
  return (await http.put<ScheduleEntry>(
    `/admin/schedules/${encodeURIComponent(key)}/enabled`,
    { enabled },
  )) as unknown as ScheduleEntry
}

/** 入队执行一次，返回新建的执行记录（此时状态恒为 running） */
export async function runSchedule(key: string): Promise<ScheduleRun> {
  return (await http.post<ScheduleRun>(
    `/admin/schedules/${encodeURIComponent(key)}/run`,
  )) as unknown as ScheduleRun
}

export async function fetchScheduleRuns(
  key: string,
  params: { page?: number; per_page?: number },
): Promise<{ items: ScheduleRun[]; total: number }> {
  const data = (await http.get<{
    items?: ScheduleRun[]
    pagination?: { total?: number }
  }>(`/admin/schedules/${encodeURIComponent(key)}/runs`, {
    params: { page: params.page ?? 1, per_page: params.per_page ?? 20 },
  })) as unknown as { items?: ScheduleRun[]; pagination?: { total?: number } }
  return { items: data?.items || [], total: Number(data?.pagination?.total || 0) }
}
