import type { TypeRow } from '@/api/type'
import { i18n } from '@/locales'

/**
 * 分类表单模型（字段与 `@/api/type.ts` 的写入字段一一对应）。
 * 数值字段统一用短文本承载，类型转换由 api 层完成。
 */
export type TypeEditModel = {
  type_id: number
  type_mid: number
  type_pid: number
  type_status: number
  type_sort: string
  type_name: string
  type_en: string
  type_tpl: string
  type_tpl_list: string
  type_tpl_detail: string
  type_tpl_play: string
  type_tpl_down: string
  type_logo: string
  type_pic: string
  type_jumpurl: string
  type_title: string
  type_key: string
  type_des: string
  /**
   * 扩展字段。
   * 筛选类键（class/area/…）为英文逗号分隔串；`cover` 为单个比例 token（方案 F），勿与 type_pic 混淆。
   */
  type_extend: Record<string, string>
}

/** 新建分类时按模块预填的模板名（视频模块另有播放/下载模板） */
export const TYPE_TPL_DEFAULTS = {
  type_tpl: 'type.html',
  type_tpl_list: 'show.html',
  type_tpl_detail: 'detail.html',
  type_tpl_play: 'play.html',
  type_tpl_down: 'down.html',
} as const

type TypeTplFields = {
  type_mid?: number | string
  type_tpl?: string
  type_tpl_list?: string
  type_tpl_detail?: string
  type_tpl_play?: string
  type_tpl_down?: string
}

/** 模板字段为空时回落默认文件名（列表展示、编辑回填、批量保存共用） */
export function withTypeTplDefaults<T extends TypeTplFields>(row: T): T {
  const isVod = Number(row.type_mid ?? 1) === 1
  const tpl = String(row.type_tpl ?? '').trim()
  const tplList = String(row.type_tpl_list ?? '').trim()
  const tplDetail = String(row.type_tpl_detail ?? '').trim()
  const tplPlay = String(row.type_tpl_play ?? '').trim()
  const tplDown = String(row.type_tpl_down ?? '').trim()

  return {
    ...row,
    type_tpl: tpl || TYPE_TPL_DEFAULTS.type_tpl,
    type_tpl_list: tplList || TYPE_TPL_DEFAULTS.type_tpl_list,
    type_tpl_detail: tplDetail || TYPE_TPL_DEFAULTS.type_tpl_detail,
    type_tpl_play: isVod ? tplPlay || TYPE_TPL_DEFAULTS.type_tpl_play : tplPlay,
    type_tpl_down: isVod ? tplDown || TYPE_TPL_DEFAULTS.type_tpl_down : tplDown,
  }
}

export function emptyTypeModel(): TypeEditModel {
  return {
    type_id: 0,
    type_mid: 1,
    type_pid: 0,
    type_status: 1,
    type_sort: '0',
    type_name: '',
    type_en: '',
    type_tpl: TYPE_TPL_DEFAULTS.type_tpl,
    type_tpl_list: TYPE_TPL_DEFAULTS.type_tpl_list,
    type_tpl_detail: TYPE_TPL_DEFAULTS.type_tpl_detail,
    type_tpl_play: TYPE_TPL_DEFAULTS.type_tpl_play,
    type_tpl_down: TYPE_TPL_DEFAULTS.type_tpl_down,
    type_logo: '',
    type_pic: '',
    type_jumpurl: '',
    type_title: '',
    type_key: '',
    type_des: '',
    type_extend: {},
  }
}

/** 详情回填：缺失字段回落为默认值，避免 undefined 进入受控输入 */
export function applyTypeInfo(model: TypeEditModel, info: Partial<TypeRow>) {
  Object.assign(
    model,
    withTypeTplDefaults({
      type_id: Number(info.type_id || 0),
      type_mid: Number(info.type_mid ?? 1),
      type_pid: Number(info.type_pid ?? 0),
      type_status: Number(info.type_status ?? 1),
      type_sort: String(info.type_sort ?? 0),
      type_name: String(info.type_name || ''),
      type_en: String(info.type_en || ''),
      type_tpl: String(info.type_tpl || ''),
      type_tpl_list: String(info.type_tpl_list || ''),
      type_tpl_detail: String(info.type_tpl_detail || ''),
      type_tpl_play: String(info.type_tpl_play || ''),
      type_tpl_down: String(info.type_tpl_down || ''),
      type_logo: String(info.type_logo || ''),
      type_pic: String(info.type_pic || ''),
      type_jumpurl: String(info.type_jumpurl || ''),
      type_title: String(info.type_title || ''),
      type_key: String(info.type_key || ''),
      type_des: String(info.type_des || ''),
      type_extend: { ...(info.type_extend || {}) },
    }),
  )
}

/**
 * 编辑页可填的扩展字段，照 v10 `admin/view_new/type/info.html:194-260`：文章（mid=2）只有扩展分类，
 * 其余模块 8 项（主演、导演 v10 也在表单里，筛选页不用，照样保存）。
 */
export function typeExtendFormKeys(mid: number | string): string[] {
  // 不含 cover：封面比例是独立控件，不能进筛选逗号串输入框（方案 F / TASK-cover-F2）
  return Number(mid) === 2 ? ['class'] : ['class', 'area', 'lang', 'year', 'star', 'director', 'state', 'version']
}

/** 封面比例 token → [w,h]（对齐 TypeCover::OPTIONS） */
export const TYPE_COVER_RATIO_WH: Record<string, readonly [number, number]> = {
  '3-4': [3, 4],
  '2-3': [2, 3],
  '9-16': [9, 16],
  '20-29': [20, 29],
  '1-1': [1, 1],
  '16-9': [16, 9],
  '69-40': [69, 40],
}

/** 封面比例预设快捷；value 为空由 UI placeholder 表达「继承父类」 */
export const TYPE_COVER_RATIO_OPTIONS = Object.entries(TYPE_COVER_RATIO_WH).map(([value, [w, h]]) => ({
  value,
  label: `${w}:${h}`,
}))

/** 解析自定义/预设比例 → [w,h]；非法 null（与 TypeCover::parseRatioToken 对齐） */
export function parseCoverRatioWh(token: string): readonly [number, number] | null {
  const t = String(token ?? '').trim()
  if (!t) return null
  if (TYPE_COVER_RATIO_WH[t]) return TYPE_COVER_RATIO_WH[t]
  const m = /^(\d{1,3})\s*[-:]\s*(\d{1,3})$/.exec(t)
  if (!m) return null
  let w = Number(m[1])
  let h = Number(m[2])
  if (!Number.isInteger(w) || !Number.isInteger(h) || w < 1 || w > 100 || h < 1 || h > 100) return null
  const g = (function gcd(a: number, b: number): number {
    a = Math.abs(a)
    b = Math.abs(b)
    while (b) {
      const x = b
      b = a % b
      a = x
    }
    return a || 1
  })(w, h)
  return [w / g, h / g] as const
}

/** 由比例 token 推导横/竖（w>h→h，否则 v；与 TypeCover::orientFromWh 一致；不入库） */
export function coverOrientFromRatio(token: string): 'h' | 'v' | '' {
  const wh = parseCoverRatioWh(token)
  if (!wh) return ''
  const [w, h] = wh
  return w > h ? 'h' : 'v'
}

/** 切换模块时的模板默认值：非视频模块不写播放/下载模板 */
export function applyTypeTplDefaults(model: TypeEditModel, mid: number | string) {
  const isVod = Number(mid) === 1
  model.type_tpl = TYPE_TPL_DEFAULTS.type_tpl
  model.type_tpl_list = TYPE_TPL_DEFAULTS.type_tpl_list
  model.type_tpl_detail = TYPE_TPL_DEFAULTS.type_tpl_detail
  model.type_tpl_play = isVod ? TYPE_TPL_DEFAULTS.type_tpl_play : ''
  model.type_tpl_down = isVod ? TYPE_TPL_DEFAULTS.type_tpl_down : ''
}

/** 分类模块路由前缀（`/mac/<moduleKey>`），随菜单模块 id 走，不写死 */
export function typeRouteBase(moduleKey: unknown) {
  return `/mac/${String(moduleKey || '3')}`
}

function flattenTypes(list: TypeRow[]): TypeRow[] {
  const out: TypeRow[] = []
  for (const row of list) {
    out.push(row)
    if (row.children?.length) out.push(...flattenTypes(row.children))
  }
  return out
}

/** 候选父分类：同模块的顶级分类，排除自身 */
export function typeParentOptions(
  list: TypeRow[],
  current: { type_id?: number; type_mid?: number | string },
) {
  const selfId = Number(current.type_id || 0)
  const mid = Number(current.type_mid ?? 1)
  return [
    { label: i18n.global.t('views.type.topLevelCategory'), value: 0 },
    ...flattenTypes(list)
      .filter((row) => Number(row.type_pid) === 0 && Number(row.type_mid) === mid)
      .filter((row) => Number(row.type_id) !== selfId)
      .map((row) => ({ label: row.type_name, value: Number(row.type_id) })),
  ]
}

/** 该分类是否已有子分类（有子分类时模块与父分类都改不动） */
export function typeHasChildren(list: TypeRow[], id: number | string) {
  const target = Number(id || 0)
  if (!target) return false
  return flattenTypes(list).some((row) => Number(row.type_pid) === target)
}
