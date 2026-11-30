<template>
  <div class="mac-tpl-theme-nested" data-testid="tpl-theme-bnav">
    <div class="mac-tpl-theme-nested__intro">{{ t('views.tpl_config.theme.tabs.navTab.bnavIntro') }}</div>
    <div class="mac-tpl-theme-nested__panel">
      <div class="mac-tpl-theme-nested__head">
        <div class="mac-tpl-theme-nested__head-main">
          <span class="mac-tpl-theme-nested__head-title">{{ t('views.tpl_config.theme.tabs.navTab.bnavTitle') }}</span>
          <span class="mac-tpl-theme-nested__head-badge">{{ rows.length }}/{{ maxRows }}</span>
        </div>
      </div>

      <div class="mac-tpl-theme-nested__sheet">
        <div ref="listRef" class="mac-tpl-theme-nested__list">
          <div v-for="(row, index) in rows" :key="`bnav-${index}`" class="mac-tpl-theme-nested__item mac-tpl-theme-nested__item--bnav">
            <span class="mac-tpl-theme-nested__handle sortable-handle--rail" />

            <MacTypePicker
              module-tabs
              :input-test-id="`bnav-${index}-id`"
              class="mac-tpl-theme-nested__field--type"
              :model-value="String(row.id ?? '')"
              @update:model-value="(v: string) => patchRow(index, 'id', v)"
              @pick="(p) => applyTypePick(index, p)"
            />

            <a-input
              size="small"
              :placeholder="t('views.common.name')"
              :value="String(row.name ?? '')"
              @update:value="(v: string) => patchRow(index, 'name', v)"
            />

            <a-input
              size="small"
              :placeholder="t('views.tpl_config.theme.tabs.navTab.link')"
              :value="String(row.link ?? '')"
              @update:value="(v: string) => patchRow(index, 'link', v)"
            />

            <MacImageUpload
              class="mac-tpl-theme-nested__upload mac-tpl-theme-nested__upload--compact"
              :model-value="String(row.icon_light_nor ?? '')"
              :placeholder="t('views.tpl_config.theme.tabs.navTab.iconLightNor')"
              upload-type="image"
              @update:model-value="(v: string) => patchRow(index, 'icon_light_nor', v)"
            />
            <MacImageUpload
              class="mac-tpl-theme-nested__upload mac-tpl-theme-nested__upload--compact"
              :model-value="String(row.icon_light_sel ?? '')"
              :placeholder="t('views.tpl_config.theme.tabs.navTab.iconLightSel')"
              upload-type="image"
              @update:model-value="(v: string) => patchRow(index, 'icon_light_sel', v)"
            />
            <MacImageUpload
              class="mac-tpl-theme-nested__upload mac-tpl-theme-nested__upload--compact"
              :model-value="String(row.icon_dark_nor ?? '')"
              :placeholder="t('views.tpl_config.theme.tabs.navTab.iconDarkNor')"
              upload-type="image"
              @update:model-value="(v: string) => patchRow(index, 'icon_dark_nor', v)"
            />
            <MacImageUpload
              class="mac-tpl-theme-nested__upload mac-tpl-theme-nested__upload--compact"
              :model-value="String(row.icon_dark_sel ?? '')"
              :placeholder="t('views.tpl_config.theme.tabs.navTab.iconDarkSel')"
              upload-type="image"
              @update:model-value="(v: string) => patchRow(index, 'icon_dark_sel', v)"
            />

            <a-button size="small" danger :disabled="rows.length <= 1" @click="removeRow(index)">
              {{ t('views.common.delete') }}
            </a-button>
          </div>
        </div>

        <div class="mac-tpl-theme-nested__foot">
          <a-button size="small" type="dashed" :disabled="rows.length >= maxRows" @click="addRow">
            <PlusOutlined />
            {{ t('views.tpl_config.theme.tabs.navTab.addBnav') }}
          </a-button>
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

  defineOptions({ name: 'ThemeBnavTable' })

  export type ThemeBnavRow = {
    id?: string | number
    name?: string
    link?: string
    icon_light_nor?: string
    icon_light_sel?: string
    icon_dark_nor?: string
    icon_dark_sel?: string
  }

  const props = withDefaults(
    defineProps<{ rows: ThemeBnavRow[]; maxRows?: number }>(),
    { maxRows: 4 },
  )

  const emit = defineEmits<{ 'update:rows': [rows: ThemeBnavRow[]] }>()

  const { t } = useI18n()
  const listRef = ref<HTMLElement | null>(null)

  function cloneRows(): ThemeBnavRow[] {
    return props.rows.map((row) => ({ ...row }))
  }

  function patchRow(index: number, key: keyof ThemeBnavRow, value: string) {
    const next = cloneRows()
    const row = { ...(next[index] ?? {}) }
    row[key] = value
    next[index] = row
    emit('update:rows', next)
  }

  function applyTypePick(index: number, payload: { id: string; name: string }) {
    const next = cloneRows()
    const row = { ...(next[index] ?? {}) }
    row.id = payload.id
    if (!String(row.name ?? '').trim() && payload.name) row.name = payload.name
    next[index] = row
    emit('update:rows', next)
  }

  function removeRow(index: number) {
    if (props.rows.length <= 1) return
    emit('update:rows', props.rows.filter((_, i) => i !== index))
  }

  function addRow() {
    if (props.rows.length >= props.maxRows) return
    emit('update:rows', [
      ...cloneRows(),
      {
        id: '',
        name: '',
        link: '/',
        icon_light_nor: '',
        icon_light_sel: '',
        icon_dark_nor: '',
        icon_dark_sel: '',
      },
    ])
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

  .mac-tpl-theme-nested__item--bnav {
    display: grid;
    grid-template-columns:
      minmax(140px, 180px) minmax(80px, 120px) minmax(100px, 140px) repeat(4, minmax(0, 1fr))
      72px;
    column-gap: 8px;
    row-gap: 8px;
    align-items: center;
    padding-left: 40px;
  }

  .mac-tpl-theme-nested__upload--compact :deep(.mac-image-upload__row) {
    flex-wrap: wrap;
  }

  @media (max-width: 1200px) {
    .mac-tpl-theme-nested__item--bnav {
      display: flex;
      flex-wrap: wrap;
      gap: 10px;
    }
  }
</style>
