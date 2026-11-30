/**
 * 数据批量替换（v11 `/admin/data-replace`，阶段 12E）。
 *
 * 几条口径决定页面怎么写：
 * - 替换是**先预览再提交**：预览是只读的，返回命中行数与样本，并带一份
 *   覆盖"命中行 id + 当前字段内容"的指纹；提交必须把指纹原样带回，预览
 *   之后数据被改动过会被拒绝，页面要提示重新预览；
 * - 提交只**登记任务**（排队中），真正执行是异步的，页面要轮询进度，
 *   不能当同步操作；
 * - 可替换的表/字段是服务端登记好的固定组合，本模块的下拉选项必须与
 *   服务端白名单一致，页面不能提交任意表名+字段名。
 */
import { http } from '@/adapters/http'
import { tr } from '@/api/i18nLabels'

export type DataReplaceMatchMode = 'exact' | 'contains'
export type DataReplaceKind = 'data_replace' | 'batch_player'
export type DataReplaceStatus = 'queued' | 'running' | 'done' | 'failed'
export type DataReplaceRowStatus = 'replaced' | 'skipped'

export type DataReplacePreviewSample = {
  id: number
  value: string
}

export type DataReplacePreviewResult = {
  table: string
  field: string
  match_mode: DataReplaceMatchMode
  search: string
  /** 命中总行数 */
  matched_count: number
  /** 提交时原样带回的指纹 */
  fingerprint: string
  /** 命中的前若干条样本 */
  sample: DataReplacePreviewSample[]
}

export type DataReplaceTaskRow = {
  row_id: number
  status: DataReplaceRowStatus
  old_value: string | null
  current_value: string | null
}

export type DataReplaceTask = {
  id: number
  kind: DataReplaceKind
  status: DataReplaceStatus
  table: string
  field: string
  match_mode: DataReplaceMatchMode
  search: string
  replace: string
  matched_count: number
  replaced_count: number | null
  skipped_count: number | null
  error_message: string | null
  created_by: number | null
  created_at: string
  started_at: string | null
  finished_at: string | null
  /** 替换前的原值快照，便于人工回溯 */
  rows: DataReplaceTaskRow[]
  rows_total: number
  rows_truncated: boolean
}

export type DataReplaceFieldOption = {
  label: string
  value: string
}

export type DataReplaceTargetOption = {
  label: string
  value: string
  fields: DataReplaceFieldOption[]
}

/** 可替换的范围，与服务端登记的组合一致（不接受任意表名 + 字段名） */
export const DATA_REPLACE_TARGETS: DataReplaceTargetOption[] = [
  {
    get label() { return tr('api.common.mod.vod') },
    value: 'vod',
    fields: [
      { get label() { return tr('api.dataReplace.pic') }, value: 'pic' },
      { get label() { return tr('api.dataReplace.picThumb') }, value: 'pic_thumb' },
      { get label() { return tr('api.dataReplace.picSlide') }, value: 'pic_slide' },
      { get label() { return tr('api.dataReplace.picOriginal') }, value: 'pic_original' },
      { get label() { return tr('api.dataReplace.jumpUrl') }, value: 'jump_url' },
    ],
  },
  {
    get label() { return tr('api.common.mod.art') },
    value: 'art',
    fields: [
      { get label() { return tr('api.dataReplace.pic') }, value: 'pic' },
      { get label() { return tr('api.dataReplace.picThumb') }, value: 'pic_thumb' },
      { get label() { return tr('api.dataReplace.picSlide') }, value: 'pic_slide' },
      { get label() { return tr('api.dataReplace.jumpUrl') }, value: 'jump_url' },
    ],
  },
  {
    get label() { return tr('api.common.mod.manga') },
    value: 'manga',
    fields: [
      { get label() { return tr('api.dataReplace.pic') }, value: 'pic' },
      { get label() { return tr('api.dataReplace.picThumb') }, value: 'pic_thumb' },
      { get label() { return tr('api.dataReplace.picSlide') }, value: 'pic_slide' },
      { get label() { return tr('api.dataReplace.jumpUrl') }, value: 'jump_url' },
    ],
  },
  {
    get label() { return tr('api.dataReplace.website') },
    value: 'website',
    fields: [
      { get label() { return tr('api.dataReplace.image') }, value: 'pic' },
      { label: 'Logo', value: 'logo' },
      { get label() { return tr('api.dataReplace.jumpUrl') }, value: 'jump_url' },
    ],
  },
  {
    get label() { return tr('api.dataReplace.link') },
    value: 'link',
    fields: [
      { get label() { return tr('api.dataReplace.url') }, value: 'url' },
      { label: 'Logo', value: 'logo' },
    ],
  },
]

/** 表名 → 展示名（后端只回表名与字段名，标签在前端这里映射；未登记的回落到表名） */
export const DATA_REPLACE_TABLE_LABELS: Record<string, string> = {
  get vod() { return tr('api.common.mod.vod') },
  get art() { return tr('api.common.mod.art') },
  get manga() { return tr('api.common.mod.manga') },
  get vod_play_url() { return tr('api.dataReplace.vodPlay') },
  get vod_down_url() { return tr('api.dataReplace.vodDown') },
  get website() { return tr('api.dataReplace.website') },
  get link() { return tr('api.dataReplace.link') },
}

/** 字段名 → 展示名（同一字段在不同表里含义一致，如 pic 一律「封面」） */
export const DATA_REPLACE_FIELD_LABELS: Record<string, string> = {
  get pic() { return tr('api.dataReplace.pic') },
  get pic_thumb() { return tr('api.dataReplace.picThumb') },
  get pic_slide() { return tr('api.dataReplace.picSlide') },
  get pic_original() { return tr('api.dataReplace.picOriginal') },
  get jump_url() { return tr('api.dataReplace.jumpUrl') },
  logo: 'Logo',
  get url() { return tr('api.dataReplace.url') },
  get name() { return tr('api.common.field.name') },
}

/**
 * 可替换的表与字段（`GET /admin/data-replace/fields`，v10 `DataReplace::getFields`）。
 *
 * 与服务端登记的白名单一致：`vod`/`art`/`manga` 的**全部文本类列**、播放/下载地址子表、
 * `website`、`link`——比前端原先写死的那几个字段多得多，字段类型由后端取自
 * `information_schema`（库里不存在的登记项后端已略过）。标签在前端按上面的映射渲染，
 * 映射里没有的字段直接用字段名。
 */
export async function fetchDataReplaceTargets(): Promise<DataReplaceTargetOption[]> {
  return (await fetchDataReplaceFields()).targets
}

type DataReplaceFieldsResponse = {
  items?: Array<{ table: string; fields: Array<{ field: string; type: string }> }>
  all_tables?: string[]
}

/**
 * 同上，另带 `allTables`：只有超级管理员才返回，普通管理员为 null。
 * 传 `table` 时只取那一张表（超级管理员可以是白名单外的表）。
 */
export async function fetchDataReplaceFields(
  table?: string,
): Promise<{ targets: DataReplaceTargetOption[]; allTables: string[] | null }> {
  const data = (await http.get<DataReplaceFieldsResponse>(
    '/admin/data-replace/fields',
    table ? { params: { table } } : undefined,
  )) as unknown as DataReplaceFieldsResponse
  return {
    targets: toTargetOptions(Array.isArray(data?.items) ? data.items : []),
    allTables: Array.isArray(data?.all_tables) ? data.all_tables.map(String) : null,
  }
}

function toTargetOptions(
  items: Array<{ table: string; fields: Array<{ field: string; type: string }> }>,
): DataReplaceTargetOption[] {
  return items.map((item) => ({
    label: DATA_REPLACE_TABLE_LABELS[item.table] || item.table,
    value: item.table,
    fields: (item.fields || []).map((f) => ({
      label: DATA_REPLACE_FIELD_LABELS[f.field] || f.field,
      value: f.field,
    })),
  }))
}

export const DATA_REPLACE_MATCH_OPTIONS: { label: string; value: DataReplaceMatchMode }[] = [
  { get label() { return tr('api.dataReplace.contains') }, value: 'contains' },
  { get label() { return tr('api.dataReplace.exact') }, value: 'exact' },
]

export const DATA_REPLACE_STATUS_TEXT: Record<DataReplaceStatus, string> = {
  get queued() { return tr('api.common.job.queued') },
  get running() { return tr('api.common.job.running') },
  get done() { return tr('api.common.job.done') },
  get failed() { return tr('api.common.job.failed') },
}

export const DATA_REPLACE_STATUS_COLOR: Record<DataReplaceStatus, string> = {
  queued: 'default',
  running: 'processing',
  done: 'green',
  failed: 'red',
}

export const DATA_REPLACE_ROW_STATUS_TEXT: Record<DataReplaceRowStatus, string> = {
  get replaced() { return tr('api.dataReplace.replaced') },
  get skipped() { return tr('api.dataReplace.skipped') },
}

/** 该状态是否已经不会再变化（可停止轮询） */
export function isDataReplaceFinished(status: DataReplaceStatus): boolean {
  return status === 'done' || status === 'failed'
}

/** 响应里的数字统一收敛成数值（字符串数字一律转掉），供两个模块共用 */
export function normalizeDataReplacePreview(data: DataReplacePreviewResult): DataReplacePreviewResult {
  return {
    table: String(data?.table ?? ''),
    field: String(data?.field ?? ''),
    match_mode: (data?.match_mode === 'exact' ? 'exact' : 'contains') as DataReplaceMatchMode,
    search: String(data?.search ?? ''),
    matched_count: Number(data?.matched_count ?? 0),
    fingerprint: String(data?.fingerprint ?? ''),
    sample: (data?.sample || []).map((item) => ({
      id: Number(item?.id ?? 0),
      value: String(item?.value ?? ''),
    })),
  }
}

export function normalizeDataReplaceTask(data: DataReplaceTask): DataReplaceTask {
  return {
    ...data,
    id: Number(data?.id ?? 0),
    matched_count: Number(data?.matched_count ?? 0),
    replaced_count: data?.replaced_count == null ? null : Number(data.replaced_count),
    skipped_count: data?.skipped_count == null ? null : Number(data.skipped_count),
    created_by: data?.created_by == null ? null : Number(data.created_by),
    rows: (data?.rows || []).map((row) => ({
      row_id: Number(row?.row_id ?? 0),
      status: row?.status === 'skipped' ? 'skipped' : 'replaced',
      old_value: row?.old_value ?? null,
      current_value: row?.current_value ?? null,
    })),
    rows_total: Number(data?.rows_total ?? 0),
    rows_truncated: Boolean(data?.rows_truncated),
  }
}

/**
 * 过滤条件：预览与提交必须带同一组。
 * `where` 只有超级管理员能用，必须以 AND 开头。
 */
export type DataReplaceFilters = {
  id_min?: number
  id_max?: number
  type_id?: number
  where?: string
}

/** 预览：只读，不改数据；提交时必须带上这里返回的 fingerprint */
export async function previewDataReplace(payload: {
  table: string
  field: string
  match_mode: DataReplaceMatchMode
  search: string
  filters?: DataReplaceFilters
}): Promise<DataReplacePreviewResult> {
  const data = (await http.post<DataReplacePreviewResult>(
    '/admin/data-replace/preview',
    payload,
  )) as unknown as DataReplacePreviewResult
  return normalizeDataReplacePreview(data)
}

/** 提交替换：只登记任务，执行是异步的 */
export async function submitDataReplace(payload: {
  table: string
  field: string
  match_mode: DataReplaceMatchMode
  search: string
  replace: string
  fingerprint: string
  filters?: DataReplaceFilters
}): Promise<DataReplaceTask> {
  const data = (await http.post<DataReplaceTask>(
    '/admin/data-replace',
    payload,
  )) as unknown as DataReplaceTask
  return normalizeDataReplaceTask(data)
}

/** 任务进度与结果（播放源标识替换的任务也走这里） */
export async function fetchDataReplaceTask(id: number | string): Promise<DataReplaceTask> {
  const data = (await http.get<DataReplaceTask>(
    `/admin/data-replace/${encodeURIComponent(String(id))}`,
  )) as unknown as DataReplaceTask
  return normalizeDataReplaceTask(data)
}
