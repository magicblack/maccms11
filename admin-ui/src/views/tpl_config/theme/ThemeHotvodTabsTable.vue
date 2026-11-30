<template>
  <div class="mac-tpl-theme-nested" data-testid="tpl-theme-hotvod-tabs">
    <div class="mac-tpl-theme-nested__panel">
      <div class="mac-tpl-theme-nested__head">
        <div class="mac-tpl-theme-nested__head-main">
          <span class="mac-tpl-theme-nested__head-title">{{ t('views.tpl_config.theme.tabs.homeTab.hotvodTabsTitle') }}</span>
          <span class="mac-tpl-theme-nested__head-badge">{{ rows.length }}/{{ maxRows }}</span>
        </div>
      </div>

      <div class="mac-tpl-theme-nested__sheet">
        <div ref="listRef" class="mac-tpl-theme-nested__list">
          <div v-for="(row, index) in rows" :key="`hotvod-tab-${index}`" class="mac-tpl-theme-nested__item mac-tpl-theme-nested__item--hotvod">
            <span class="mac-tpl-theme-nested__handle sortable-handle--rail" />

            <span class="mac-tpl-theme-nested__row-label">{{ index + 1 }}</span>

            <MacTypePicker
              module-tabs
              :input-test-id="`hotvod-tab-${index}-id`"
              class="mac-tpl-theme-nested__field--type"
              :model-value="String(row.id ?? '')"
              @update:model-value="(v: string) => patchRow(index, 'id', v)"
              @pick="(p) => applyTypePick(index, p)"
            />

            <!-- ：v10 theme[hotvod][tabs][n][name]，空则前台用分类名 -->
            <a-input
              :value="String(row.name ?? '')"
              :maxlength="50"
              :placeholder="t('views.tpl_config.theme.tabs.homeTab.namePlaceholder')"
              :data-testid="`hotvod-tab-${index}-name`"
              @update:value="(v: string) => patchRow(index, 'name', v)"
            />

            <MacImageUpload
              :data-testid="`hotvod-tab-${index}-icon-l`"
              class="mac-tpl-theme-nested__upload"
              :model-value="String(row.icon_l ?? '')"
              :placeholder="t('views.tpl_config.theme.tabs.homeTab.iconLightPlaceholder')"
              upload-type="image"
              @update:model-value="(v: string) => patchRow(index, 'icon_l', v)"
            />

            <MacImageUpload
              :data-testid="`hotvod-tab-${index}-icon-b`"
              class="mac-tpl-theme-nested__upload"
              :model-value="String(row.icon_b ?? '')"
              :placeholder="t('views.tpl_config.theme.tabs.homeTab.iconDarkPlaceholder')"
              upload-type="image"
              @update:model-value="(v: string) => patchRow(index, 'icon_b', v)"
            />

            <a-button size="small" danger :disabled="rows.length <= 1" @click="removeRow(index)">
              {{ t('views.common.delete') }}
            </a-button>
          </div>
        </div>

        <div class="mac-tpl-theme-nested__foot">
          <a-button size="small" type="dashed" :disabled="rows.length >= maxRows" @click="addRow">
            <PlusOutlined />
            {{ t('views.tpl_config.theme.tabs.homeTab.addHotvodTab') }}
          </a-button>
          <span v-if="rows.length >= maxRows" class="mac-tpl-theme-nested__limit">
            {{ t('views.tpl_config.theme.tabs.homeTab.maxHotvodTabs', { n: maxRows }) }}
          </span>
        </div>
      </div>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import { onMounted, ref } from 'vue'
  import { PlusOutlined } from '@ant-design/icons-vue'
  import MacImageUpload from '@/components/mac/MacImageUpload.vue'
  import MacTypePicker from '@/components/mac/MacTypePicker.vue'
  import { useSortable } from '@/hooks/useSortable'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'ThemeHotvodTabsTable' })

  export type ThemeHotvodTabRow = {
    id?: string | number
    name?: string
    icon_l?: string
    icon_b?: string
  }

  const props = withDefaults(
    defineProps<{ rows: ThemeHotvodTabRow[]; maxRows?: number }>(),
    { maxRows: 12 },
  )

  const emit = defineEmits<{ 'update:rows': [rows: ThemeHotvodTabRow[]] }>()

  const { t } = useI18n()
  const listRef = ref<HTMLElement | null>(null)

  function cloneRows(): ThemeHotvodTabRow[] {
    return props.rows.map((row) => ({ ...row }))
  }

  function patchRow(index: number, key: keyof ThemeHotvodTabRow, value: string) {
    const next = cloneRows()
    const row = { ...(next[index] ?? {}) }
    row[key] = value
    next[index] = row
    emit('update:rows', next)
  }

  function applyTypePick(index: number, payload: { id: string }) {
    patchRow(index, 'id', payload.id)
  }

  function removeRow(index: number) {
    if (props.rows.length <= 1) return
    emit('update:rows', props.rows.filter((_, i) => i !== index))
  }

  function addRow() {
    if (props.rows.length >= props.maxRows) return
    emit('update:rows', [...cloneRows(), { id: '', name: '', icon_l: '', icon_b: '' }])
  }

  onMounted(() => {
    if (!listRef.value) return
    const { initSortable } = useSortable(listRef, {
      handle: '.sortable-handle--rail',
      animation: 200,
      onEnd(evt) {
        const { oldIndex, newIndex } = evt
        if (oldIndex == null || newIndex == null || oldIndex === newIndex) return
        const next = cloneRows()
        const [moved] = next.splice(oldIndex, 1)
        next.splice(newIndex, 0, moved)
        emit('update:rows', next)
      },
    })
    initSortable()
  })
</script>

<style lang="less" scoped>
  @import './theme-nested-table.less';

  .mac-tpl-theme-nested__item--hotvod {
    display: grid;
    grid-template-columns: 48px minmax(160px, 200px) minmax(120px, 180px) minmax(0, 1fr) minmax(0, 1fr) 72px;
    column-gap: 12px;
    align-items: center;
  }

  @media (max-width: 900px) {
    .mac-tpl-theme-nested__item--hotvod {
      display: flex;
      flex-wrap: wrap;
      gap: 10px;
    }
  }
</style>
