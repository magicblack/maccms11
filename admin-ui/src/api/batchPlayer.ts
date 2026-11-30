/**
 * 批量播放器标识替换（v11 `/admin/batch-player`，阶段 12E）。
 *
 * 与「数据批量替换」是两件事，共用同一套预览/提交/查进度的形状：
 * - 匹配方式是固定的**整值相等**，替换的是播放线路数据里记的播放器标识
 *   （`播放器标识`）或播放服务器组标识；
 * - 只改历史数据里的标识，不改播放器/播放服务器字典本身；
 * - 提交同样要带预览返回的 fingerprint，执行同样是异步任务，进度与结果
 *   走 `fetchDataReplaceTask()`。
 */
import { http } from '@/adapters/http'
import {
  normalizeDataReplacePreview,
  normalizeDataReplaceTask,
  type DataReplacePreviewResult,
  type DataReplaceTask,
} from '@/api/dataReplace'
import { tr } from '@/api/i18nLabels'

export type BatchPlayerField = 'flag' | 'server'

export const BATCH_PLAYER_FIELD_OPTIONS: { label: string; value: BatchPlayerField }[] = [
  { get label() { return tr('api.vod.batchPlayerFlag') }, value: 'flag' },
  { get label() { return tr('api.vod.batchPlayerServer') }, value: 'server' },
]

/** 标识取值限制（与服务端一致）：字母、数字、下划线、短横线，最长 30 位 */
export const BATCH_PLAYER_CODE_PATTERN = /^[A-Za-z0-9_-]{1,30}$/

/** 预览命中的线路条数（只读，不改数据） */
export async function previewBatchPlayer(payload: {
  field: BatchPlayerField
  old: string
}): Promise<DataReplacePreviewResult> {
  const data = (await http.post<DataReplacePreviewResult>(
    '/admin/batch-player/preview',
    payload,
  )) as unknown as DataReplacePreviewResult
  return normalizeDataReplacePreview(data)
}

/** 提交替换：只登记任务，执行是异步的 */
export async function submitBatchPlayer(payload: {
  field: BatchPlayerField
  old: string
  new: string
  fingerprint: string
}): Promise<DataReplaceTask> {
  const data = (await http.post<DataReplaceTask>(
    '/admin/batch-player',
    payload,
  )) as unknown as DataReplaceTask
  return normalizeDataReplaceTask(data)
}
