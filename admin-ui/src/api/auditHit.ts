/**
 * 审核规则命中记录（v11 `admin-vod-audit-rule` 标签，阶段 17 任务包 17F）。
 *
 * 只读、不重做规则引擎本身：命中计数走**异步缓冲**写入，因此 `hits` 与 `samples`
 * 都可能滞后于真实命中——页面文案不能写「实时命中次数」（见契约描述）。
 *
 * 落点是**已接的**「审核自动规则」页（`views/vod_audit_rule/`）：跨规则命中列表 + 单规则
 * 命中次数与最近样本。
 *
 * 本模块只放数据获取，**不放展示文案**。
 */
import type { VodAuditRuleHit } from '@/api/generated/models/vodAuditRuleHit'
import { adminAuditHitList, adminVodAuditRuleHits } from '@/api/generated/endpoints/admin-vod-audit-rule'

export type { VodAuditRuleHit }

/** 命中动作：与规则的动作枚举同源（0=转待审 1=自动通过 2=自动驳回），展示层映射在页面 */
export type AuditHitPage = {
  list: VodAuditRuleHit[]
  total: number
  page: number
  limit: number
}

export type VodAuditRuleHits = {
  ruleId: number
  hits: number
  samples: VodAuditRuleHit[]
}

export async function fetchAuditHitList(query: {
  page?: number
  limit?: number
  ruleId?: number | string
} = {}): Promise<AuditHitPage> {
  const rid = query.ruleId === undefined || query.ruleId === '' ? undefined : Number(query.ruleId)
  const data = (await adminAuditHitList({
    page: query.page ?? 1,
    per_page: query.limit ?? 20,
    rule_id: Number.isFinite(rid) ? rid : undefined,
  })) as unknown as { items?: VodAuditRuleHit[]; pagination?: { total?: number; page?: number; per_page?: number } }
  return {
    list: data.items || [],
    total: data.pagination?.total ?? 0,
    page: data.pagination?.page ?? query.page ?? 1,
    limit: data.pagination?.per_page ?? query.limit ?? 20,
  }
}

/** 单条规则的累计命中次数 + 最近样本（`limit` 默认 20、上限 100） */
export async function fetchVodAuditRuleHits(ruleId: number, limit = 20): Promise<VodAuditRuleHits> {
  const data = (await adminVodAuditRuleHits(ruleId, { limit })) as unknown as {
    rule_id: number
    hits: number
    samples: VodAuditRuleHit[]
  }
  return { ruleId: data.rule_id, hits: data.hits ?? 0, samples: data.samples || [] }
}
