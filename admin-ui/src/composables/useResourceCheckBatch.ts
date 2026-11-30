import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { message } from 'ant-design-vue'
import { useMenuStore } from '@/store/modules/menu'
import {
  disableResourceCheck,
  enableResourceCheck,
  RESOURCE_CHECK_MID,
  type ResourceCheckModule,
} from '@/api/resource_check'

/** 检测状态下拉（照 v10 check=0..4） */
export const RESOURCE_CHECK_STATE_OPTIONS = [0, 1, 2, 3, 4] as const

/**
 * 视频/文章/漫画列表「启用所选 / 停用所选 / 资源检测日志」与行内启停。
 * 启用/停用返回是否真的提交了请求：取消弹窗或原因为空时为 false，列表不必重载（保留勾选）。
 */
export function useResourceCheckBatch(module: ResourceCheckModule) {
  const { t } = useI18n()
  const router = useRouter()
  const menuStore = useMenuStore()
  const mid = RESOURCE_CHECK_MID[module]

  async function enableSelected(ids: number[]): Promise<boolean> {
    if (!ids.length) {
      message.warning(t('views.resource_check.selectRows'))
      return false
    }
    // 照 v10 弹窗：点取消不提交（启用原因可选，留空确定才提交）
    const reason = window.prompt(t('views.resource_check.reasonPhOptional'), '')
    if (reason === null) return false
    const n = await enableResourceCheck(mid, ids, reason.trim())
    message.success(t('views.resource_check.enableOk', { n }))
    return true
  }

  async function disableSelected(ids: number[]): Promise<boolean> {
    if (!ids.length) {
      message.warning(t('views.resource_check.selectRows'))
      return false
    }
    const reason = window.prompt(t('views.resource_check.reasonPhRequired'), '')
    if (reason === null) return false
    if (!reason.trim()) {
      message.error(t('views.resource_check.reasonRequired'))
      return false
    }
    const n = await disableResourceCheck(mid, ids, reason.trim())
    message.success(t('views.resource_check.disableOk', { n }))
    return true
  }

  /* SPA 路由挂在 /mac/{组 id}/ 下：组 id 从菜单里按 controller 查，不硬编码 /mac/9 */
  function openLogs(contentId?: number) {
    const mod = menuStore.modules.find((m) => m.items.some((it) => it.controller === 'resource_check'))
    if (!mod) return
    const query: Record<string, string> = { module }
    // 工具栏不带 id（模板里写 `rcOpenLogs()`），行内带该内容 id
    if (typeof contentId === 'number' && contentId > 0) {
      query.id = String(contentId)
      // 行内「日志」链到该内容全部日期；空串让日志页不默认今天
      query.date = ''
    }
    void router.push({ path: `/mac/${mod.id}/resource_check/index`, query })
  }

  function checkStateOptions() {
    return RESOURCE_CHECK_STATE_OPTIONS.map((v) => ({
      label: t(`views.resource_check.st_${v}`),
      value: String(v),
    }))
  }

  return {
    enableSelected,
    disableSelected,
    openLogs,
    checkStateOptions,
  }
}
