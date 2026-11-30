/**
 * 管理员操作审计（v11 `admin-audits` 标签，阶段 17「监控与安全」任务包 17A）。
 *
 * **只读**：契约明确不提供 update/delete（取舍 1「审计只追加不可篡改」），页面因此
 * 没有删除入口——v10 那张表的字段叫 `audit_*`，v11 换成 `action`/`target_resource`
 * 这套通用寻址，映射在下面的 `toRow`。
 *
 * 本模块只放取值/枚举与数据获取，**不放展示文案**——文案走 `views.adminaudit.*` 九语词条。
 */
import type { AdminAudit } from '@/api/generated/models/adminAudit'
import { adminAuditShow, adminAuditsIndex } from '@/api/generated/endpoints/admin-audits'

export type { AdminAudit }

/** HTTP 方法筛选项 */
export const ADMIN_AUDIT_METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as const

/** 请求来源设备类别（已聚合，不是原始 UA）；展示层映射在 `views/adminaudit/index.vue` */
export const ADMIN_AUDIT_UA_CATEGORIES = ['desktop', 'mobile', 'tablet', 'bot', 'unknown'] as const

export type AdminAuditQuery = {
  page?: number
  limit?: number
  /** 管理员 id；`0` 是**系统自身操作**（如 `audit:prune` 的清理记录），不是死查询 */
  adminId?: string
  action?: string
  /** '0' 失败 / '1' 成功 */
  success?: string
  targetResource?: string
  /** ，v10 `wd`：同时模糊匹配动作、账号、URI */
  keyword?: string
  /** ：HTTP 方法 */
  method?: string
  /** 按 `created_at`，`YYYY-MM-DD` */
  startDate?: string
  endDate?: string
}

export type AdminAuditPage = {
  list: AdminAudit[]
  total: number
  page: number
  limit: number
}

function toInt(value: string | undefined): number | undefined {
  if (value === undefined || value === '') return undefined
  const n = Number(value)
  return Number.isFinite(n) ? n : undefined
}

export async function fetchAdminAuditList(query: AdminAuditQuery = {}): Promise<AdminAuditPage> {
  const data = (await adminAuditsIndex({
    page: query.page ?? 1,
    per_page: query.limit ?? 20,
    admin_id: toInt(query.adminId),
    action: query.action || undefined,
    success: query.success === undefined || query.success === '' ? undefined : (Number(query.success) as 0 | 1),
    target_resource: query.targetResource || undefined,
    keyword: query.keyword?.trim() || undefined,
    method: query.method || undefined,
    from: query.startDate || undefined,
    to: query.endDate || undefined,
  })) as unknown as { items?: AdminAudit[]; pagination?: { total?: number; page?: number; per_page?: number } }
  return {
    list: data.items || [],
    total: data.pagination?.total ?? 0,
    page: data.pagination?.page ?? query.page ?? 1,
    limit: data.pagination?.per_page ?? query.limit ?? 20,
  }
}

export async function fetchAdminAuditDetail(id: number): Promise<AdminAudit> {
  return (await adminAuditShow(id)) as unknown as AdminAudit
}

/** 详情抽屉与列表共用的目标展示（`target_resource`/`target_id` 与 `target_mid`/`target_rid` 互斥出现） */
export function auditTargetLabel(row: {
  target_mid?: number | null
  target_rid?: number | null
  target_resource?: string | null
  target_id?: number | null
}): string {
  if (row.target_mid != null && row.target_rid != null) return `${row.target_mid}-${row.target_rid}`
  if (row.target_resource) return row.target_id == null ? row.target_resource : `${row.target_resource}#${row.target_id}`
  return ''
}
