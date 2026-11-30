<template>
  <div
    class="mac-vod-picker"
    :class="{ 'is-disabled': disabled, 'is-selected': hasSelection, 'is-multiple': multiple, 'is-block': block }"
  >
    <button
      type="button"
      class="mac-vod-picker__trigger"
      :disabled="disabled"
      :data-testid="inputTestId || 'mac-vod-picker-trigger'"
      @click="openModal"
    >
      <span class="mac-vod-picker__trigger-text">{{ triggerLabel }}</span>
      <span class="mac-vod-picker__chevron" aria-hidden="true">▾</span>
    </button>

    <div v-if="multiple && selectedIds.length" class="mac-vod-picker__chips">
      <span v-for="id in selectedIds" :key="id" class="mac-vod-picker__chip">
        <span>{{ labelForId(id) }}</span>
        <button
          type="button"
          class="mac-vod-picker__chip-remove"
          :disabled="disabled"
          :aria-label="t('components.panels.macVodPicker.remove')"
          @click="removeId(id)"
        >
          ×
        </button>
      </span>
    </div>

    <a-modal
      v-model:open="modalOpen"
      :title="t('components.panels.macVodPicker.modalTitle')"
      :width="560"
      :footer="null"
      destroy-on-close
      @after-open-change="onModalOpenChange"
    >
      <p class="mac-vod-picker__meta">{{ metaText }}</p>
      <a-input-search
        v-model:value="keyword"
        allow-clear
        size="large"
        :placeholder="t('components.panels.macVodPicker.searchPh')"
        :loading="loading"
        data-testid="mac-vod-picker-search"
        @search="doSearch"
      />
      <div v-if="multiple" class="mac-vod-picker__selected-bar">
        {{ t('components.panels.macVodPicker.selectedHead') }}
        <span v-if="draftIds.length">（{{ draftIds.length }}）</span>
        <span v-else class="mac-vod-picker__muted">{{ t('components.panels.macVodPicker.noneSelected') }}</span>
      </div>
      <a-spin :spinning="loading">
        <a-list
          v-if="results.length"
          size="small"
          :data-source="results"
          class="mac-vod-picker__list"
          data-testid="mac-vod-picker-list"
        >
          <template #renderItem="{ item }">
            <a-list-item
              class="mac-vod-picker__item"
              :class="{ 'is-on': isDraftSelected(item.vod_id) }"
              @click="onItemClick(item)"
            >
              <span>
                #{{ item.vod_id }} {{ item.vod_name }}
                <span class="mac-vod-picker__muted">
                  {{ item.vod_year || '' }} {{ item.type?.type_name || '' }}
                </span>
              </span>
              <template #actions>
                <span v-if="isDraftSelected(item.vod_id)">✓</span>
              </template>
            </a-list-item>
          </template>
        </a-list>
        <p v-else-if="searched && !loading" class="mac-vod-picker__empty">
          {{ t('components.panels.macVodPicker.empty') }}
        </p>
        <p v-else-if="!searched" class="mac-vod-picker__empty">
          {{ t('components.panels.macVodPicker.searchHint') }}
        </p>
      </a-spin>
      <div v-if="multiple" class="mac-vod-picker__footer">
        <a-button type="primary" size="small" data-testid="mac-vod-picker-confirm" @click="confirmMultiple">
          {{ t('components.panels.macVodPicker.confirm') }}
        </a-button>
        <a-button size="small" @click="draftIds = []">{{ t('components.panels.macVodPicker.reset') }}</a-button>
      </div>
    </a-modal>
  </div>
</template>

<script lang="ts" setup>
  import { computed, ref, watch } from 'vue'
  import { fetchVodList, type VodRow } from '@/api/vod'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'MacVodPicker' })

  const props = withDefaults(
    defineProps<{
      /** 单选：影片 id 字符串；多选：逗号分隔 id */
      modelValue?: string
      multiple?: boolean
      block?: boolean
      disabled?: boolean
      inputTestId?: string
    }>(),
    {
      modelValue: '',
      multiple: false,
      block: false,
      disabled: false,
      inputTestId: '',
    },
  )

  const emit = defineEmits<{
    'update:modelValue': [value: string]
    pick: [payload: { id: number; name: string }]
  }>()

  const { t } = useI18n()

  const modalOpen = ref(false)
  const keyword = ref('')
  const loading = ref(false)
  const searched = ref(false)
  const results = ref<VodRow[]>([])
  const draftIds = ref<string[]>([])
  /** id → 显示名缓存（搜索命中 / 已选） */
  const nameCache = ref<Record<string, string>>({})

  function parseIds(raw: string | undefined): string[] {
    if (!raw || !String(raw).trim()) return []
    return String(raw)
      .split(/[,，\s]+/)
      .map((s) => s.trim())
      .filter((s) => /^\d+$/.test(s) && Number(s) > 0)
  }

  function joinIds(ids: string[]): string {
    return [...new Set(ids)].join(',')
  }

  const selectedIds = computed(() => parseIds(props.modelValue))

  const hasSelection = computed(() => selectedIds.value.length > 0)

  const metaText = computed(() =>
    props.multiple
      ? t('components.panels.macVodPicker.multiMeta')
      : t('components.panels.macVodPicker.singleMeta'),
  )

  function labelForId(id: string): string {
    const name = nameCache.value[id]
    return name ? `#${id} ${name}` : `#${id}`
  }

  const triggerLabel = computed(() => {
    if (props.multiple) {
      const ids = selectedIds.value
      if (!ids.length) return t('components.panels.macVodPicker.pickMulti')
      if (ids.length === 1) return labelForId(ids[0])
      return t('components.panels.macVodPicker.selectedCount', { n: ids.length })
    }
    const id = selectedIds.value[0]
    if (!id) return t('components.panels.macVodPicker.pickBtn')
    return labelForId(id)
  })

  function rememberNames(rows: VodRow[]) {
    const next = { ...nameCache.value }
    for (const row of rows) {
      next[String(row.vod_id)] = row.vod_name || ''
    }
    nameCache.value = next
  }

  async function doSearch() {
    const wd = keyword.value.trim()
    if (!wd) {
      results.value = []
      searched.value = true
      return
    }
    loading.value = true
    try {
      const res = await fetchVodList({ page: 1, limit: 20, wd })
      results.value = res.list
      rememberNames(res.list)
      searched.value = true
    } catch {
      results.value = []
      searched.value = true
    } finally {
      loading.value = false
    }
  }

  /** 打开时若已有 id，尝试按 id 拉一条以补名称 */
  async function hydrateNames(ids: string[]) {
    const missing = ids.filter((id) => !nameCache.value[id])
    if (!missing.length) return
    loading.value = true
    try {
      for (const id of missing.slice(0, 20)) {
        const res = await fetchVodList({ page: 1, limit: 5, wd: id })
        rememberNames(res.list)
      }
    } finally {
      loading.value = false
    }
  }

  function openModal() {
    if (props.disabled) return
    modalOpen.value = true
  }

  function onModalOpenChange(open: boolean) {
    if (!open) return
    keyword.value = ''
    results.value = []
    searched.value = false
    draftIds.value = [...selectedIds.value]
    hydrateNames(draftIds.value)
  }

  function isDraftSelected(vodId: number) {
    return draftIds.value.includes(String(vodId))
  }

  function onItemClick(item: VodRow) {
    const id = String(item.vod_id)
    nameCache.value = { ...nameCache.value, [id]: item.vod_name || '' }
    if (props.multiple) {
      if (draftIds.value.includes(id)) {
        draftIds.value = draftIds.value.filter((x) => x !== id)
      } else {
        draftIds.value = [...draftIds.value, id]
      }
      return
    }
    emit('update:modelValue', id)
    emit('pick', { id: item.vod_id, name: item.vod_name || '' })
    modalOpen.value = false
  }

  function confirmMultiple() {
    emit('update:modelValue', joinIds(draftIds.value))
    modalOpen.value = false
  }

  function removeId(id: string) {
    if (props.disabled) return
    const next = selectedIds.value.filter((x) => x !== id)
    emit('update:modelValue', joinIds(next))
  }

  watch(
    () => props.modelValue,
    (v) => {
      const ids = parseIds(v)
      if (ids.length) hydrateNames(ids)
    },
    { immediate: true },
  )
</script>

<style scoped>
  .mac-vod-picker {
    display: flex;
    flex-direction: column;
    gap: 8px;
    align-items: flex-start;
  }
  .mac-vod-picker.is-block {
    width: 100%;
  }
  .mac-vod-picker.is-block .mac-vod-picker__trigger {
    width: 100%;
    justify-content: space-between;
  }
  .mac-vod-picker__trigger {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    min-height: 32px;
    padding: 4px 12px;
    border: 1px solid #d9d9d9;
    border-radius: 6px;
    background: #fff;
    cursor: pointer;
    text-align: left;
  }
  .mac-vod-picker.is-disabled .mac-vod-picker__trigger {
    opacity: 0.55;
    cursor: not-allowed;
  }
  .mac-vod-picker__trigger-text {
    flex: 1;
  }
  .mac-vod-picker__chevron {
    color: rgba(0, 0, 0, 0.45);
  }
  .mac-vod-picker__chips {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
  }
  .mac-vod-picker__chip {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 2px 8px;
    border-radius: 4px;
    background: #f5f5f5;
    font-size: 12px;
  }
  .mac-vod-picker__chip-remove {
    border: 0;
    background: transparent;
    cursor: pointer;
    line-height: 1;
    padding: 0 2px;
  }
  .mac-vod-picker__meta,
  .mac-vod-picker__muted,
  .mac-vod-picker__empty {
    color: rgba(0, 0, 0, 0.45);
    font-size: 12px;
  }
  .mac-vod-picker__list {
    margin-top: 8px;
    max-height: 320px;
    overflow: auto;
  }
  .mac-vod-picker__item {
    cursor: pointer;
  }
  .mac-vod-picker__item.is-on {
    background: #e6f4ff;
  }
  .mac-vod-picker__footer {
    display: flex;
    gap: 8px;
    margin-top: 12px;
  }
  .mac-vod-picker__selected-bar {
    margin-top: 8px;
    font-size: 12px;
  }
</style>
