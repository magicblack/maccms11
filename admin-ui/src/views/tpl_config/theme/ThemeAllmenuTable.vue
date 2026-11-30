<template>
  <div class="mac-tpl-theme-nested" data-testid="tpl-theme-allmenu">
    <div class="mac-tpl-theme-nested__intro">{{ t('views.tpl_config.theme.tabs.navTab.allmenuIntro') }}</div>
    <div class="mac-tpl-theme-nested__panel">
      <div class="mac-tpl-theme-nested__head">
        <div class="mac-tpl-theme-nested__head-main">
          <span class="mac-tpl-theme-nested__head-title">{{ t('views.tpl_config.theme.tabs.navTab.allmenuTitle') }}</span>
          <span class="mac-tpl-theme-nested__head-badge">{{ rows.length }}</span>
        </div>
      </div>

      <div class="mac-tpl-theme-nested__sheet">
        <div ref="listRef" class="mac-tpl-theme-nested__list">
          <div v-for="(row, index) in rows" :key="`allmenu-${index}`" class="mac-tpl-theme-nested__item mac-tpl-theme-nested__item--allmenu">
            <span class="mac-tpl-theme-nested__handle sortable-handle--rail" />

            <MacTypePicker
              module-tabs
              :input-test-id="`allmenu-${index}-id`"
              class="mac-tpl-theme-nested__field--type"
              :model-value="String(row.id ?? '')"
              @update:model-value="(v: string) => patchRow(index, 'id', v)"
            />

            <a-input
              :value="String(row.name ?? '')"
              :maxlength="50"
              :placeholder="t('views.tpl_config.theme.v10Keys.homemenuName')"
              :data-testid="`allmenu-${index}-name`"
              @update:value="(v: string) => patchRow(index, 'name', v)"
            />

            <MacImageUpload
              class="mac-tpl-theme-nested__upload"
              :model-value="String(row.icon ?? '')"
              :placeholder="t('views.tpl_config.theme.tabs.navTab.iconPlaceholder')"
              upload-type="image"
              @update:model-value="(v: string) => patchRow(index, 'icon', v)"
            />

            <a-button size="small" danger :disabled="rows.length <= 1" @click="removeRow(index)">
              {{ t('views.common.delete') }}
            </a-button>
          </div>
        </div>

        <div class="mac-tpl-theme-nested__foot">
          <a-button size="small" type="dashed" @click="addRow">
            <PlusOutlined />
            {{ t('views.tpl_config.theme.tabs.navTab.addAllmenu') }}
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

  defineOptions({ name: 'ThemeAllmenuTable' })

  export type ThemeAllmenuRow = {
    id?: string | number
    name?: string
    icon?: string
  }

  const props = defineProps<{ rows: ThemeAllmenuRow[] }>()
  const emit = defineEmits<{ 'update:rows': [rows: ThemeAllmenuRow[]] }>()

  const { t } = useI18n()
  const listRef = ref<HTMLElement | null>(null)

  function cloneRows(): ThemeAllmenuRow[] {
    return props.rows.map((row) => ({ ...row }))
  }

  function patchRow(index: number, key: keyof ThemeAllmenuRow, value: string) {
    const next = cloneRows()
    const row = { ...(next[index] ?? {}) }
    row[key] = value
    next[index] = row
    emit('update:rows', next)
  }

  function removeRow(index: number) {
    if (props.rows.length <= 1) return
    emit('update:rows', props.rows.filter((_, i) => i !== index))
  }

  function addRow() {
    emit('update:rows', [...cloneRows(), { id: '', name: '', icon: '' }])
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

  .mac-tpl-theme-nested__item--allmenu {
    display: grid;
    grid-template-columns: minmax(160px, 200px) minmax(120px, 180px) minmax(0, 1fr) 72px;
    column-gap: 12px;
    align-items: center;
    padding-left: 40px;
  }
</style>
