import { computed, ref } from 'vue'
import { useI18n } from '@/hooks/useI18n'
import type { RowFieldKind } from './RowFieldModal.vue'

/** 列表「快捷修改」下拉 + 弹窗的状态；`hitsKey` 区分影片「点击」与文章/角色「人气」。 */
export function useRowField(hitsKey: 'hits' | 'popularity') {
  const { t } = useI18n()
  const rowFieldOpen = ref(false)
  const rowFieldKind = ref<RowFieldKind>('type')
  const rowFieldTitle = computed(() =>
    t(`components.rowFields.${rowFieldKind.value === 'hits' ? hitsKey : rowFieldKind.value}`),
  )
  function openRowField(kind: RowFieldKind) {
    rowFieldKind.value = kind
    rowFieldOpen.value = true
  }
  /** `a-menu` 的 click 回调：菜单项 key 即字段种类 */
  function onRowFieldMenu({ key }: { key: string | number }) {
    openRowField(String(key) as RowFieldKind)
  }
  return { rowFieldOpen, rowFieldKind, rowFieldTitle, openRowField, onRowFieldMenu }
}
