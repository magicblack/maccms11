<template>
  <div class="mac-tpl-theme-nested" data-testid="tpl-theme-topic-cells">
    <div class="mac-tpl-theme-nested__panel">
      <div class="mac-tpl-theme-nested__head">
        <div class="mac-tpl-theme-nested__head-main">
          <span class="mac-tpl-theme-nested__head-title">{{ t('views.tpl_config.theme.tabs.homeTab.topicCellsTitle') }}</span>
          <span class="mac-tpl-theme-nested__head-badge">{{ rows.length }}/{{ maxRows }}</span>
        </div>
      </div>

      <div class="mac-tpl-theme-nested__sheet">
        <div ref="listRef" class="mac-tpl-theme-nested__list">
          <div v-for="(row, index) in rows" :key="`topic-cell-${index}`" class="mac-tpl-theme-nested__item mac-tpl-theme-nested__item--topic">
            <span class="mac-tpl-theme-nested__handle sortable-handle--rail" />

            <span class="mac-tpl-theme-nested__row-label">{{ index + 1 }}</span>

            <a-select
              show-search
              allow-clear
              :filter-option="false"
              class="mac-tpl-theme-nested__topic-select"
              :placeholder="t('views.tpl_config.theme.tabs.homeTab.topicIdPlaceholder')"
              :value="row.id ? String(row.id) : undefined"
              :options="topicOptions"
              :loading="topicLoading"
              @search="onTopicSearch"
              @change="(v: string | undefined) => patchRow(index, 'id', v ? String(v) : '')"
            />

            <a-input
              size="small"
              :placeholder="t('views.tpl_config.theme.tabs.homeTab.topicTitlePlaceholder')"
              :value="String(row.title ?? '')"
              @update:value="(v: string) => patchRow(index, 'title', v)"
            />

            <a-input
              size="small"
              :placeholder="t('views.tpl_config.theme.tabs.homeTab.topicSubPlaceholder')"
              :value="String(row.sub ?? '')"
              @update:value="(v: string) => patchRow(index, 'sub', v)"
            />

            <a-button size="small" danger :disabled="rows.length <= 1" @click="removeRow(index)">
              {{ t('views.common.delete') }}
            </a-button>
          </div>
        </div>

        <div class="mac-tpl-theme-nested__foot">
          <a-button size="small" type="dashed" :disabled="rows.length >= maxRows" @click="addRow">
            <PlusOutlined />
            {{ t('views.tpl_config.theme.tabs.homeTab.addTopicCell') }}
          </a-button>
        </div>
      </div>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import { onMounted, ref } from 'vue'
  import { PlusOutlined } from '@ant-design/icons-vue'
  import { fetchTopicList } from '@/api/topic'
  import { useSortable } from '@/hooks/useSortable'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'ThemeTopicCellsTable' })

  export type ThemeTopicCellRow = {
    id?: string | number
    title?: string
    sub?: string
  }

  const props = withDefaults(
    defineProps<{ rows: ThemeTopicCellRow[]; maxRows?: number }>(),
    { maxRows: 10 },
  )

  const emit = defineEmits<{ 'update:rows': [rows: ThemeTopicCellRow[]] }>()

  const { t } = useI18n()
  const listRef = ref<HTMLElement | null>(null)
  const topicLoading = ref(false)
  const topicOptions = ref<{ label: string; value: string }[]>([])

  function cloneRows(): ThemeTopicCellRow[] {
    return props.rows.map((row) => ({ ...row }))
  }

  function patchRow(index: number, key: keyof ThemeTopicCellRow, value: string) {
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
    if (props.rows.length >= props.maxRows) return
    emit('update:rows', [...cloneRows(), { id: '', title: '', sub: '' }])
  }

  async function onTopicSearch(wd: string) {
    topicLoading.value = true
    try {
      const data = await fetchTopicList({ page: 1, limit: 30, wd: wd.trim(), status: '1' })
      topicOptions.value = data.list.map((row) => ({
        value: String(row.topic_id),
        label: row.topic_name || `#${row.topic_id}`,
      }))
    } finally {
      topicLoading.value = false
    }
  }

  onMounted(() => {
    void onTopicSearch('')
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

  .mac-tpl-theme-nested__item--topic {
    display: grid;
    grid-template-columns: 48px minmax(180px, 220px) minmax(0, 1fr) minmax(0, 1fr) 72px;
    column-gap: 12px;
    align-items: center;
  }

  .mac-tpl-theme-nested__topic-select {
    width: 100%;
  }

  @media (max-width: 900px) {
    .mac-tpl-theme-nested__item--topic {
      display: flex;
      flex-wrap: wrap;
      gap: 10px;
    }
  }
</style>
