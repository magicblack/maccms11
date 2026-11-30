<template>
  <div class="mac-tpl-theme-nested" data-testid="tpl-theme-homemenu">
    <div class="mac-tpl-theme-nested__intro">{{ K('homemenuTip') }}</div>
    <div class="mac-tpl-theme-nested__panel">
      <div class="mac-tpl-theme-nested__head">
        <div class="mac-tpl-theme-nested__head-main">
          <span class="mac-tpl-theme-nested__head-title">{{ K('homemenuTitle') }}</span>
          <span class="mac-tpl-theme-nested__head-badge">{{ rows.length }}</span>
        </div>
      </div>

      <div class="mac-tpl-theme-nested__sheet">
        <div ref="listRef" class="mac-tpl-theme-nested__list">
          <div v-for="(row, index) in rows" :key="`homemenu-${index}`" class="mac-tpl-theme-nested__item mac-tpl-theme-nested__item--homemenu">
            <span class="mac-tpl-theme-nested__handle sortable-handle--rail" />

            <MacTypePicker
              module-tabs
              :input-test-id="`homemenu-${index}-id`"
              class="mac-tpl-theme-nested__field--type"
              :model-value="String(row.id ?? '')"
              @update:model-value="(v: string) => patchRow(index, 'id', v)"
            />

            <a-input
              :value="String(row.name ?? '')"
              :placeholder="K('homemenuName')"
              :data-testid="`homemenu-${index}-name`"
              @update:value="(v: string) => patchRow(index, 'name', v)"
            />

            <MacImageUpload
              class="mac-tpl-theme-nested__upload"
              :model-value="String(row.icon ?? '')"
              :placeholder="t('views.tpl_config.theme.tabs.navTab.iconPlaceholder')"
              upload-type="image"
              @update:model-value="(v: string) => patchRow(index, 'icon', v)"
            />

            <a-button size="small" danger @click="removeRow(index)">
              {{ t('views.common.delete') }}
            </a-button>
          </div>
        </div>

        <div class="mac-tpl-theme-nested__foot">
          <a-button size="small" type="dashed" :disabled="rows.length >= MAX_ROWS" data-testid="homemenu-add" @click="addRow">
            <PlusOutlined />
            {{ K('addHomemenu') }}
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

  defineOptions({ name: 'ThemeHomemenuTable' })

  export type ThemeHomemenuRow = {
    id?: string | number
    name?: string
    icon?: string
  }

  const props = defineProps<{ rows: ThemeHomemenuRow[] }>()
  const emit = defineEmits<{ 'update:rows': [rows: ThemeHomemenuRow[]] }>()

  const { t } = useI18n()
  const K = (key: string) => t(`views.tpl_config.theme.v10Keys.${key}`)
  /** v10 语言包 `homemenu_tip`：最多 8 条（后端同样校验） */
  const MAX_ROWS = 8
  const listRef = ref<HTMLElement | null>(null)

  function cloneRows(): ThemeHomemenuRow[] {
    return props.rows.map((row) => ({ ...row }))
  }

  function patchRow(index: number, key: keyof ThemeHomemenuRow, value: string) {
    const next = cloneRows()
    const row = { ...(next[index] ?? {}) }
    row[key] = value
    next[index] = row
    emit('update:rows', next)
  }

  function removeRow(index: number) {
    emit('update:rows', props.rows.filter((_, i) => i !== index))
  }

  function addRow() {
    if (props.rows.length >= MAX_ROWS) return
    emit('update:rows', [...cloneRows(), { id: '', name: '', icon: '' }])
  }

  onMounted(() => {
    if (!listRef.value) return
    const { initSortable } = useSortable(listRef.value, {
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

  .mac-tpl-theme-nested__item--homemenu {
    display: grid;
    grid-template-columns: minmax(160px, 200px) minmax(120px, 200px) minmax(0, 1fr) 72px;
    column-gap: 12px;
    align-items: center;
    padding-left: 40px;
  }
</style>
