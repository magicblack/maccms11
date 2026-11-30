import { ref } from 'vue'
import { Modal, message } from 'ant-design-vue'
import { ApiError, http } from '@/adapters/http'
import {
  adminArtBulkImport,
  adminArtDedupe,
  getAdminArtBulkExportUrl,
} from '@/api/generated/endpoints/admin-art'
import {
  adminMangaBulkImport,
  adminMangaDedupe,
  getAdminMangaBulkExportUrl,
} from '@/api/generated/endpoints/admin-manga'
import {
  adminVodBulkImport,
  adminVodDedupe,
  getAdminVodBulkExportUrl,
} from '@/api/generated/endpoints/admin-vod'
import type { AdminVodBulkExportParams } from '@/api/generated/models/adminVodBulkExportParams'
import type { AdminArtBulkExportParams } from '@/api/generated/models/adminArtBulkExportParams'
import type { AdminMangaBulkExportParams } from '@/api/generated/models/adminMangaBulkExportParams'
import type { BulkImportResult } from '@/api/generated/models/bulkImportResult'
import { useI18n } from '@/hooks/useI18n'

/** 三个内容域的批量导入导出（`admin-bulk-io`，） */
export type ContentBulkModule = 'vod' | 'art' | 'manga'
export type ContentExportFormat = 'csv' | 'xlsx'

/**
 * 导出参数白名单（与三个内容域契约的 query 完全一致；传 `page` / `limit` 等契约外的键会 422，
 * 所以这里不给索引签名，多塞字段在类型层面就报错）。`format` 由 `exportList` 第二参数决定。
 * 注意 `status` 枚举各域不同：vod 为 0~4，art / manga 只有 0/1，所以参数类型按域区分。
 */
type ExportParamsMap = {
  vod: Omit<AdminVodBulkExportParams, 'format'>
  art: Omit<AdminArtBulkExportParams, 'format'>
  manga: Omit<AdminMangaBulkExportParams, 'format'>
}
export type ContentExportParams<M extends ContentBulkModule = ContentBulkModule> = ExportParamsMap[M]
type ExportQuery<M extends ContentBulkModule> = ContentExportParams<M> & { format: ContentExportFormat }

/** 列表页的字符串筛选值 → 契约的 0/1 枚举；空串 / 非 0|1 一律不带，避免 `status=` 触发 422 */
export function exportBit(v: unknown): 0 | 1 | undefined {
  const s = String(v ?? '')
  return s === '0' ? 0 : s === '1' ? 1 : undefined
}

/** vod 的 `status` 枚举是 0~4（待审 / 已审 / 驳回 / 草稿等预设）；其它值不带 */
export function exportVodStatus(v: unknown): 0 | 1 | 2 | 3 | 4 | undefined {
  const n = Number(String(v ?? '') === '' ? Number.NaN : v)
  return n === 0 || n === 1 || n === 2 || n === 3 || n === 4 ? n : undefined
}

/** 三个域的导出 URL 构造；各域入参类型由 `ExportQuery<M>` 约束 */
const EXPORT_URL: { [K in ContentBulkModule]: (q: ExportQuery<K>) => string } = {
  vod: (q) => getAdminVodBulkExportUrl(q),
  art: (q) => getAdminArtBulkExportUrl(q),
  manga: (q) => getAdminMangaBulkExportUrl(q),
}

const MODULE_IO = {
  vod: { import: adminVodBulkImport, dedupe: adminVodDedupe },
  art: { import: adminArtBulkImport, dedupe: adminArtDedupe },
  manga: { import: adminMangaBulkImport, dedupe: adminMangaDedupe },
} as const

/**
 * 内容列表页的「导出 / 导入 / 一键去重」。
 *
 * - 导出：`GET …/export` 是附件响应，**必须走适配器的 `asBlob` 分支带令牌取二进制**
 *   （生成客户端默认按 JSON 解析会失败，契约 `admin-bulk-io.md` 也明确不能用 `<a href>`）；
 *   文件名本地按 `<module>_export_<时间>.<格式>` 拼（服务端 `Content-Disposition` 另有同名）。
 * - 导入：`POST …/import` 是 `multipart/form-data`，响应给出 新增/更新/失败/忽略行/忽略列 与逐行错误；
 *   逐行独立写入，全部失败也是 200，所以按计数提示而不是当异常。
 * - 去重：`POST …/dedupe` `retain=min|max`，未回收数据里同名一组只留最小/最大 id，其余物理删除。
 */
export function useContentBulkIo<M extends ContentBulkModule>(module: M, reload: () => Promise<void>) {
  const { t } = useI18n()
  const io = MODULE_IO[module]

  const exporting = ref(false)
  const importing = ref(false)
  const deduping = ref(false)

  function triggerDownload(blob: Blob, format: ContentExportFormat) {
    const stamp = new Date().toISOString().slice(0, 19).replace(/[-:T]/g, '')
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = `${module}_export_${stamp}.${format}`
    a.click()
    URL.revokeObjectURL(url)
  }

  /** 导出当前筛选结果（把列表页的筛选参数原样透传，导出与列表同口径） */
  async function exportList(params: ContentExportParams<M> = {}, format: ContentExportFormat = 'xlsx') {
    exporting.value = true
    try {
      const blob = await http.get<Blob>((EXPORT_URL[module] as (q: ExportQuery<M>) => string)({ ...params, format }), { asBlob: true })
      if (!blob || blob.size === 0) {
        message.warning(t('components.configFields.exportEmpty'))
        return
      }
      triggerDownload(blob, format)
    } catch (e) {
      // 后端 422 等错误信封（如没有 zip 扩展、max 非法）由适配器转成 ApiError，原因直接展示
      message.error(e instanceof ApiError && e.message ? e.message : t('components.configFields.exportFailed'))
    } finally {
      exporting.value = false
    }
  }

  async function importFile(file: File) {
    importing.value = true
    try {
      const result = (await io.import({ file })) as unknown as BulkImportResult
      const parts = [
        t('views.common.importCreated', { n: Number(result?.created) || 0 }),
        t('views.common.importUpdated', { n: Number(result?.updated) || 0 }),
        t('views.common.importFailed', { n: Number(result?.failed) || 0 }),
      ]
      if (result?.ignored_rows) parts.push(t('views.common.importIgnoredRows', { n: result.ignored_rows }))
      const line = parts.join(' · ')
      const first = result?.errors?.[0]
      if (first) {
        message.warning(`${line}｜${t('views.common.importFirstError', { row: first.row, message: first.message || first.code })}`)
      } else {
        message.success(line)
      }
      await reload()
    } catch (e) {
      message.error(e instanceof ApiError ? e.message : t('views.common.importFailedTip'))
    } finally {
      importing.value = false
    }
  }

  function dedupeRepeats(retain: 'min' | 'max') {
    Modal.confirm({
      title: retain === 'min' ? t('views.common.dedupeKeepMinConfirm') : t('views.common.dedupeKeepMaxConfirm'),
      okType: 'danger',
      onOk: async () => {
        deduping.value = true
        try {
          const data = (await io.dedupe({ retain })) as unknown as { deleted?: number }
          message.success(t('views.common.dedupeDone', { n: Number(data?.deleted) || 0 }))
          await reload()
        } catch (e) {
          message.error(e instanceof ApiError ? e.message : t('views.common.loadFailed'))
        } finally {
          deduping.value = false
        }
      },
    })
  }

  return { exporting, importing, deduping, exportList, importFile, dedupeRepeats, MODULE: module }
}
