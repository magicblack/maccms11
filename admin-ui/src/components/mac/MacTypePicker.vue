<template>
  <div
    class="mac-type-picker"
    :class="{
      'is-disabled': disabled,
      'is-selected': hasSelection,
      'is-multiple': multiple,
      'is-block': block,
    }"
  >
    <input
      v-if="inputTestId"
      type="text"
      class="mac-type-picker__sr-input"
      :data-testid="inputTestId"
      :value="modelValue"
      tabindex="-1"
      aria-hidden="true"
      @input="onSrInput"
    />
    <button
      type="button"
      class="mac-type-picker__trigger"
      :disabled="disabled"
      :aria-label="t('components.panels.macTypePicker.pickBtn')"
      :aria-expanded="modalOpen"
      @click="openModal"
    >
      <span class="mac-type-picker__trigger-leading" aria-hidden="true">
        <CheckCircleFilled v-if="hasSelection" class="mac-type-picker__icon is-ok" />
        <FolderOutlined v-else class="mac-type-picker__icon" />
      </span>
      <span class="mac-type-picker__trigger-text">{{ triggerLabel }}</span>
      <DownOutlined class="mac-type-picker__chevron" aria-hidden="true" />
    </button>

    <a-modal
      v-model:open="modalOpen"
      class="mac-type-picker-modal"
      wrap-class-name="mac-type-picker-modal-wrap"
      :title="t('components.panels.macTypePicker.modalTitle')"
      :width="560"
      :footer="null"
      destroy-on-close
      @after-open-change="onModalOpenChange"
    >
      <div class="mac-type-picker__modal-body">
        <p class="mac-type-picker__meta">{{ metaText }}</p>
        <div v-if="moduleTabs" class="mac-type-picker__tabs" role="tablist">
          <button
            v-for="tab in midTabItems"
            :key="tab.id"
            type="button"
            role="tab"
            class="mac-type-picker__tab"
            :class="{ 'is-active': activeMidTab === tab.id }"
            :aria-selected="activeMidTab === tab.id"
            @click="activeMidTab = tab.id"
          >
            {{ tab.label }}
          </button>
        </div>
        <a-input-search
          v-model:value="keyword"
          allow-clear
          size="large"
          class="mac-type-picker__search"
          :placeholder="searchPlaceholder"
        />
        <div v-if="multiple" class="mac-type-picker__selected-bar" :class="{ 'is-empty': !draftIds.length }">
          <div class="mac-type-picker__selected-head">
            {{ t('components.panels.macTypePicker.selectedHead') }}
            <span v-if="draftIds.length" class="mac-type-picker__selected-count">（{{ draftIds.length }}）</span>
          </div>
          <div class="mac-type-picker__selected-chips">
            <span v-if="!draftIds.length" class="mac-type-picker__selected-empty">
              {{ t('components.panels.macTypePicker.noneSelectedHint') }}
            </span>
            <span v-for="id in draftIds" :key="id" class="mac-type-picker__chip">
              <span class="mac-type-picker__chip-text">{{ chipLabel(id) }}</span>
              <button
                type="button"
                class="mac-type-picker__chip-remove"
                :aria-label="t('components.panels.macTypePicker.removeType')"
                @click.stop="removeDraftId(id)"
              >
                ×
              </button>
            </span>
          </div>
        </div>
        <div v-if="!loading && entries.length" class="mac-type-picker__toolbar">
          <span class="mac-type-picker__count">
            {{ t('components.panels.macTypePicker.resultCount', { n: filtered.length }) }}
          </span>
          <a-button
            v-if="hasSelection && !multiple"
            type="link"
            size="small"
            class="mac-type-picker__clear"
            @click="clearSelection"
          >
            {{ t('components.panels.macTypePicker.clearSelection') }}
          </a-button>
        </div>
        <a-spin :spinning="loading">
          <ul
            class="mac-type-picker__list mac-type-picker__list--tree"
            role="listbox"
            :aria-label="t('components.panels.macTypePicker.modalTitle')"
          >
            <li v-if="!loading && filtered.length === 0" class="mac-type-picker__empty">
              {{ t('components.panels.macTypePicker.empty') }}
            </li>
            <li
              v-for="(item, rowIdx) in filtered"
              :key="item.id"
              role="option"
              tabindex="0"
              class="mac-type-picker__item"
              :class="{
                'is-active': isItemSelected(item.id),
                'is-child': item.depth > 0,
                'is-parent': item.hasChildren,
                'is-root-parent': item.depth === 0 && item.hasChildren,
                [`mac-type-picker__item--depth-${Math.min(item.depth, 6)}`]: true,
                'is-parent-block-start': isParentBlockStart(item, rowIdx),
              }"
              :style="{ '--mac-type-picker-depth': String(item.depth) }"
              :aria-selected="isItemSelected(item.id)"
              @click="onItemClick(item)"
              @keydown.enter.prevent="onItemClick(item)"
              @keydown.space.prevent="onItemClick(item)"
            >
              <span v-if="multiple" class="mac-type-picker__check" :class="{ 'is-checked': isItemSelected(item.id) }" aria-hidden="true" />
              <span v-if="item.depth > 0" class="mac-type-picker__branch" aria-hidden="true" />
              <span class="mac-type-picker__item-main">
                <span class="mac-type-picker__item-label">
                  <span v-if="showMidTag" class="mac-type-picker__mid-tag">{{ midTagLabel(item.mid) }}</span>
                  {{ item.name }}
                </span>
                <span v-if="item.depth > 0 || keyword.trim()" class="mac-type-picker__item-path">{{ item.label }}</span>
                <span class="mac-type-picker__item-id">ID {{ item.id }}</span>
              </span>
              <CheckOutlined v-if="!multiple && isItemSelected(item.id)" class="mac-type-picker__item-check" aria-hidden="true" />
            </li>
            <li
              v-if="multiple && !loading"
              role="option"
              tabindex="0"
              class="mac-type-picker__item mac-type-picker__item--clear-all"
              @click="clearDraftAll"
              @keydown.enter.prevent="clearDraftAll"
              @keydown.space.prevent="clearDraftAll"
            >
              <span class="mac-type-picker__item-label">{{ t('components.panels.macTypePicker.clearAllNav') }}</span>
            </li>
          </ul>
        </a-spin>
        <div v-if="multiple" class="mac-type-picker__footer">
          <a-button type="primary" size="small" @click="confirmMultiple">
            {{ t('components.panels.macTypePicker.confirm') }}
            <span v-if="draftIds.length" class="mac-type-picker__confirm-count">（{{ draftIds.length }}）</span>
          </a-button>
          <a-button size="small" @click="resetDraft">{{ t('components.panels.macTypePicker.reset') }}</a-button>
          <p class="mac-type-picker__footer-meta">{{ t('components.panels.macTypePicker.multiMeta') }}</p>
        </div>
      </div>
    </a-modal>
  </div>
</template>

<script lang="ts" setup>
  import { computed, ref, watch } from 'vue'
  import { CheckCircleFilled, CheckOutlined, DownOutlined, FolderOutlined } from '@ant-design/icons-vue'
  import {
    buildTypePickerIndex,
    filterTypePickerEntries,
    filterEntriesByMidTab,
    loadTypePickerList,
    buildTypePickerEntries,
    resolveThemeMidTab,
    parseTypeIdList,
    joinTypeIdList,
    type ThemeTypePickerMid,
    type TypePickerEntry,
  } from '@/composables/useTypePickerTree'
  import { midLabel } from '@/api/type'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'MacTypePicker' })

  const props = withDefaults(
    defineProps<{
      modelValue?: string
      /** 固定模块；与 moduleTabs 互斥，仅拉取该 mid */
      mid?: number
      /** 主题配置：视频 / 文章(小说) / 漫画 Tab，对齐 v10 */
      moduleTabs?: boolean
      /** 逗号分隔多 ID（如 theme[nav][id]） */
      multiple?: boolean
      /** 多选时触发按钮默认文案：nav=导航分类 */
      multiPreset?: 'nav' | 'default'
      /** 占满表单列宽 */
      block?: boolean
      disabled?: boolean
      inputTestId?: string
    }>(),
    {
      modelValue: '',
      mid: 1,
      moduleTabs: false,
      multiple: false,
      multiPreset: 'default',
      block: false,
      disabled: false,
      inputTestId: '',
    },
  )

  const emit = defineEmits<{
    'update:modelValue': [value: string]
    pick: [payload: { id: string; name: string }]
  }>()

  const { t } = useI18n()

  const modalOpen = ref(false)
  const keyword = ref('')
  const loading = ref(false)
  const entries = ref<TypePickerEntry[]>([])
  const index = ref(new Map<number, TypePickerEntry>())
  const activeMidTab = ref<'all' | ThemeTypePickerMid>('all')
  const draftIds = ref<string[]>([])

  type MidTabId = 'all' | ThemeTypePickerMid

  const midTabItems = computed(() => [
    { id: 'all' as MidTabId, label: t('components.panels.macTypePicker.tabAll') },
    { id: 1 as MidTabId, label: t('components.panels.macTypePicker.tabVod') },
    { id: 2 as MidTabId, label: t('components.panels.macTypePicker.tabArt') },
    { id: 12 as MidTabId, label: t('components.panels.macTypePicker.tabManga') },
  ])

  function midTagLabel(mid: number) {
    if (mid === 1) return t('components.panels.macTypePicker.tabVod')
    if (mid === 2) return t('components.panels.macTypePicker.tabArt')
    if (mid === 12) return t('components.panels.macTypePicker.tabManga')
    return midLabel(mid)
  }

  const showMidTag = computed(() => props.moduleTabs && activeMidTab.value === 'all')

  const metaText = computed(() => {
    if (props.multiple) {
      return props.moduleTabs
        ? t('components.panels.macTypePicker.themeMultiMeta')
        : t('components.panels.macTypePicker.multiMeta')
    }
    if (props.moduleTabs) {
      return t('components.panels.macTypePicker.themeMeta')
    }
    return t('components.panels.macTypePicker.singleMeta')
  })

  const searchPlaceholder = computed(() => {
    if (!props.moduleTabs) {
      return t('components.panels.macTypePicker.searchPh')
    }
    const tab = midTabItems.value.find((x) => x.id === activeMidTab.value)
    const scope = tab && tab.id !== 'all' ? tab.label : t('components.panels.macTypePicker.tabAll')
    return t('components.panels.macTypePicker.searchPhScoped', { scope })
  })

  function isParentBlockStart(item: TypePickerEntry, rowIdx: number) {
    if (item.depth !== 0 || rowIdx === 0) return false
    return true
  }

  const scopedEntries = computed(() => {
    if (props.moduleTabs) {
      return filterEntriesByMidTab(entries.value, index.value, activeMidTab.value)
    }
    return entries.value
  })

  const filtered = computed(() => filterTypePickerEntries(scopedEntries.value, keyword.value, index.value))

  const selectedIds = computed(() => parseTypeIdList(props.modelValue))

  const hasSelection = computed(() => {
    if (props.multiple) {
      return selectedIds.value.length > 0
    }
    const id = Number(props.modelValue)
    return Number.isFinite(id) && id > 0
  })

  function labelForSingleId(idStr: string): string {
    const id = Number(idStr)
    if (!Number.isFinite(id) || id < 1) {
      return idStr
    }
    const hit = index.value.get(id)
    if (hit) {
      if (props.moduleTabs) {
        return `${midTagLabel(hit.mid)} · ${hit.name || hit.label}`
      }
      return hit.name || hit.label
    }
    return t('components.panels.macTypePicker.idInvalid', { id: idStr })
  }

  function chipLabel(idStr: string) {
    const full = labelForSingleId(idStr)
    if (full.startsWith('ID ')) return full
    const parts = full.split('·')
    return parts.length > 1 ? parts.slice(1).join('·').trim() : full
  }

  const defaultMultiBtnLabel = computed(() => {
    if (props.multiPreset === 'nav') {
      return t('components.panels.macTypePicker.pickNavMulti')
    }
    return t('components.panels.macTypePicker.pickMulti')
  })

  function multiTriggerLabel(ids: string[]): string {
    if (!ids.length) {
      return defaultMultiBtnLabel.value
    }
    if (ids.length === 1) {
      return labelForSingleId(ids[0])
    }
    const labels = ids.map((id) => labelForSingleId(id))
    const named = labels.every((l) => l && !l.startsWith('ID '))
    if (named) {
      const max = 3
      const head = labels.slice(0, max).join('、')
      return labels.length > max ? `${head}…` : head
    }
    return t('components.panels.macTypePicker.selectedCount', { n: ids.length })
  }

  const triggerLabel = computed(() => {
    if (props.multiple) {
      return multiTriggerLabel(selectedIds.value)
    }
    const raw = String(props.modelValue ?? '').trim()
    if (!raw || raw === '0') {
      return t('components.panels.macTypePicker.pickBtn')
    }
    return labelForSingleId(raw)
  })

  function isItemSelected(id: number) {
    if (props.multiple) {
      return draftIds.value.some((x) => String(x) === String(id))
    }
    return String(id) === String(props.modelValue)
  }

  function syncDraftFromModel() {
    draftIds.value = parseTypeIdList(props.modelValue)
  }

  async function ensureLoaded() {
    loading.value = true
    try {
      const list = await loadTypePickerList(props.moduleTabs ? undefined : props.mid)
      const midFilter = props.moduleTabs ? undefined : props.mid
      entries.value = buildTypePickerEntries(list, midFilter)
      index.value = buildTypePickerIndex(entries.value)
    } finally {
      loading.value = false
    }
  }

  function openModal() {
    if (props.disabled) return
    syncDraftFromModel()
    modalOpen.value = true
  }

  function onModalOpenChange(open: boolean) {
    if (open) {
      keyword.value = ''
      syncDraftFromModel()
      activeMidTab.value = resolveThemeMidTab(props.modelValue, index.value)
      ensureLoaded().then(() => {
        syncDraftFromModel()
        activeMidTab.value = resolveThemeMidTab(props.modelValue, index.value)
      })
    }
  }

  function onItemClick(item: TypePickerEntry) {
    if (props.multiple) {
      toggleDraftId(String(item.id))
      return
    }
    selectItem(item)
  }

  function toggleDraftId(id: string) {
    const sid = String(id)
    if (draftIds.value.some((x) => String(x) === sid)) {
      draftIds.value = draftIds.value.filter((x) => String(x) !== sid)
    } else {
      draftIds.value = [...draftIds.value, sid]
    }
  }

  function removeDraftId(id: string) {
    draftIds.value = draftIds.value.filter((x) => String(x) !== String(id))
  }

  function clearDraftAll() {
    draftIds.value = []
  }

  function resetDraft() {
    draftIds.value = []
  }

  function confirmMultiple() {
    const val = joinTypeIdList(draftIds.value)
    emit('update:modelValue', val)
    modalOpen.value = false
  }

  function selectItem(item: TypePickerEntry) {
    const id = String(item.id)
    emit('update:modelValue', id)
    emit('pick', { id, name: item.name })
    modalOpen.value = false
  }

  function clearSelection() {
    emit('update:modelValue', '')
    modalOpen.value = false
  }

  function onSrInput(e: Event) {
    const v = (e.target as HTMLInputElement).value
    emit('update:modelValue', v)
  }

  watch(
    () => [props.mid, props.moduleTabs] as const,
    () => {
      entries.value = []
      index.value = new Map()
      ensureLoaded()
    },
    { immediate: true },
  )

  watch(
    () => props.modelValue,
    () => {
      if (modalOpen.value) {
        syncDraftFromModel()
      }
    },
  )
</script>

<style lang="less" scoped>
  .mac-type-picker {
    position: relative;
    width: 100%;
    max-width: 200px;

    &.is-block {
      max-width: none;
    }
  }

  .mac-type-picker__sr-input {
    position: absolute;
    width: 1px;
    height: 1px;
    padding: 0;
    margin: -1px;
    overflow: hidden;
    clip: rect(0, 0, 0, 0);
    white-space: nowrap;
    border: 0;
  }

  .mac-type-picker__trigger {
    display: flex;
    align-items: center;
    gap: 8px;
    width: 100%;
    min-height: 32px;
    padding: 4px 10px 4px 8px;
    border: 1px solid var(--mac-admin-line, #dce3eb);
    border-radius: 8px;
    background: var(--mac-admin-surface, #fff);
    color: var(--mac-admin-ink, #1a2233);
    font-size: 13px;
    line-height: 1.4;
    cursor: pointer;
    box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
    transition:
      border-color var(--mac-admin-duration-fast, 150ms) ease,
      box-shadow var(--mac-admin-duration-fast, 150ms) ease,
      background-color var(--mac-admin-duration-fast, 150ms) ease;

    &:hover:not(:disabled) {
      border-color: var(--mac-admin-brand, #40cc92);
      box-shadow: 0 0 0 3px var(--mac-admin-brand-ring, rgba(64, 204, 146, 0.12));
    }

    &:focus-visible {
      outline: none;
      border-color: var(--mac-admin-brand, #40cc92);
      box-shadow: 0 0 0 3px var(--mac-admin-brand-ring, rgba(64, 204, 146, 0.18));
    }

    &:disabled {
      cursor: not-allowed;
      opacity: 0.5;
      background: #f1f5f9;
      box-shadow: none;
    }
  }

  .mac-type-picker.is-selected .mac-type-picker__trigger {
    border-color: rgba(64, 204, 146, 0.45);
    background: linear-gradient(180deg, #fff 0%, #f7fdfb 100%);
  }

  .mac-type-picker__trigger-leading {
    display: flex;
    flex-shrink: 0;
    align-items: center;
    justify-content: center;
    width: 22px;
    height: 22px;
    border-radius: 6px;
    background: #f1f5f9;
  }

  .mac-type-picker.is-selected .mac-type-picker__trigger-leading {
    background: var(--mac-admin-brand-soft, #e4f8f0);
  }

  .mac-type-picker__icon {
    font-size: 13px;
    color: var(--mac-admin-muted, #64748b);

    &.is-ok {
      color: var(--mac-admin-brand-deep, #2db87d);
    }
  }

  .mac-type-picker__trigger-text {
    flex: 1;
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    text-align: left;
    font-weight: 500;
  }

  .mac-type-picker:not(.is-selected) .mac-type-picker__trigger-text {
    font-weight: 400;
    color: var(--mac-admin-muted, #64748b);
  }

  .mac-type-picker__chevron {
    flex-shrink: 0;
    font-size: 10px;
    color: var(--mac-admin-muted, #94a3b8);
  }

  .mac-type-picker__modal-body {
    margin: -8px 0 0;
  }

  .mac-type-picker__meta {
    margin: 0 0 14px;
    color: var(--mac-admin-muted, #64748b);
    font-size: 13px;
    line-height: 1.55;
  }

  .mac-type-picker__search {
    margin-bottom: 10px;
  }

  .mac-type-picker__tabs {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 12px;
  }

  .mac-type-picker__tab {
    padding: 6px 12px;
    border: 1px solid var(--mac-admin-line, #dce3eb);
    border-radius: 999px;
    background: #fff;
    color: var(--mac-admin-muted, #64748b);
    font-size: 12px;
    font-weight: 500;
    line-height: 1.2;
    cursor: pointer;
    transition:
      border-color var(--mac-admin-duration-fast, 150ms) ease,
      background-color var(--mac-admin-duration-fast, 150ms) ease,
      color var(--mac-admin-duration-fast, 150ms) ease;

    &:hover {
      border-color: #cbd5e1;
      color: var(--mac-admin-ink, #1a2233);
    }

    &.is-active {
      border-color: rgba(64, 204, 146, 0.55);
      background: var(--mac-admin-brand-soft, #e4f8f0);
      color: var(--mac-admin-brand-deep, #2db87d);
    }

    &:focus-visible {
      outline: 2px solid var(--mac-admin-brand, #40cc92);
      outline-offset: 1px;
    }
  }

  .mac-type-picker__mid-tag {
    display: inline-block;
    margin-right: 6px;
    padding: 1px 6px;
    border-radius: 4px;
    background: #f1f5f9;
    color: var(--mac-admin-muted, #64748b);
    font-size: 10px;
    font-weight: 600;
    vertical-align: 1px;
  }

  .mac-type-picker__item.is-active .mac-type-picker__mid-tag {
    background: rgba(255, 255, 255, 0.65);
  }

  .mac-type-picker__toolbar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    margin-bottom: 8px;
    min-height: 24px;
  }

  .mac-type-picker__count {
    color: var(--mac-admin-muted, #64748b);
    font-size: 12px;
  }

  .mac-type-picker__clear {
    padding: 0;
    height: auto;
    font-size: 12px;
  }

  .mac-type-picker__selected-bar {
    margin-bottom: 12px;
    padding: 10px 12px;
    border: 1px solid var(--mac-admin-line, #e8edf3);
    border-radius: 10px;
    background: #fff;
  }

  .mac-type-picker__selected-head {
    margin-bottom: 8px;
    font-size: 12px;
    font-weight: 600;
    color: var(--mac-admin-ink, #1a2233);
  }

  .mac-type-picker__selected-count {
    font-weight: 500;
    color: var(--mac-admin-muted, #64748b);
  }

  .mac-type-picker__selected-chips {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    min-height: 28px;
  }

  .mac-type-picker__selected-empty {
    font-size: 12px;
    color: var(--mac-admin-muted, #94a3b8);
    line-height: 1.5;
  }

  .mac-type-picker__chip {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    max-width: 100%;
    padding: 2px 6px 2px 8px;
    border-radius: 6px;
    background: var(--mac-admin-brand-soft, #e4f8f0);
    color: var(--mac-admin-brand-deep, #2db87d);
    font-size: 12px;
  }

  .mac-type-picker__chip-text {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .mac-type-picker__chip-remove {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 18px;
    height: 18px;
    padding: 0;
    border: 0;
    border-radius: 4px;
    background: transparent;
    color: inherit;
    font-size: 14px;
    line-height: 1;
    cursor: pointer;
    opacity: 0.75;

    &:hover {
      opacity: 1;
      background: rgba(255, 255, 255, 0.45);
    }
  }

  .mac-type-picker__check {
    flex-shrink: 0;
    width: 16px;
    height: 16px;
    border: 1.5px solid #cbd5e1;
    border-radius: 4px;
    background: #fff;

    &.is-checked {
      border-color: var(--mac-admin-brand-deep, #2db87d);
      background: var(--mac-admin-brand, #40cc92)
        url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 12 12'%3E%3Cpath fill='none' stroke='%23fff' stroke-width='2' d='M2 6l3 3 5-6'/%3E%3C/svg%3E")
        center / 11px no-repeat;
    }
  }

  .mac-type-picker__item--clear-all {
    margin-top: 6px;
    border-top: 1px dashed #e2e8f0;
    padding-top: 12px;
    color: var(--mac-admin-muted, #64748b);

    .mac-type-picker__item-label {
      font-size: 12px;
    }
  }

  .mac-type-picker__footer {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    margin-top: 14px;
    padding-top: 12px;
    border-top: 1px solid #eef2f6;
  }

  .mac-type-picker__confirm-count {
    margin-left: 2px;
    font-weight: 400;
    opacity: 0.9;
  }

  .mac-type-picker__footer-meta {
    flex: 1 1 100%;
    margin: 4px 0 0;
    font-size: 12px;
    color: var(--mac-admin-muted, #94a3b8);
    line-height: 1.45;
  }

  .mac-type-picker__list--tree {
    padding: 8px 6px;
  }

  .mac-type-picker__list {
    max-height: min(420px, 52vh);
    margin: 0;
    padding: 6px;
    overflow: auto;
    list-style: none;
    border: 1px solid var(--mac-admin-line, #e8edf3);
    border-radius: 10px;
    background: #f8fafc;
  }

  .mac-type-picker__empty {
    padding: 32px 16px;
    color: var(--mac-admin-muted, #64748b);
    font-size: 13px;
    text-align: center;
    background: #fff;
    border-radius: 8px;
  }

  .mac-type-picker__item {
    position: relative;
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: 2px;
    padding: 9px 12px 9px calc(12px + var(--mac-type-picker-depth, 0) * 18px);
    border: 1px solid transparent;
    border-radius: 8px;
    background: #fff;
    cursor: pointer;
    transition:
      border-color var(--mac-admin-duration-fast, 150ms) ease,
      box-shadow var(--mac-admin-duration-fast, 150ms) ease,
      background-color var(--mac-admin-duration-fast, 150ms) ease;

    &:last-child {
      margin-bottom: 0;
    }

    &:hover {
      border-color: var(--mac-admin-line, #dce3eb);
      box-shadow: 0 2px 8px rgba(15, 23, 42, 0.06);
    }

    &:focus-visible {
      outline: none;
      border-color: var(--mac-admin-brand, #40cc92);
      box-shadow: 0 0 0 2px var(--mac-admin-brand-ring, rgba(64, 204, 146, 0.16));
    }

    &.is-active {
      border-color: rgba(64, 204, 146, 0.5);
      background: var(--mac-admin-brand-soft, #e4f8f0);
    }

    &.is-parent .mac-type-picker__item-label {
      font-weight: 600;
    }

    &.is-parent-block-start {
      margin-top: 6px;
      padding-top: 11px;
      border-top: 1px dashed #e2e8f0;
    }

    &.is-child {
      padding-left: calc(16px + var(--mac-type-picker-depth, 1) * 18px);
    }
  }

  .mac-type-picker__branch {
    position: absolute;
    left: calc(8px + (var(--mac-type-picker-depth, 1) - 1) * 18px);
    top: 50%;
    flex-shrink: 0;
    width: 12px;
    height: 12px;
    margin-top: -6px;
    border-left: 2px solid #cbd5e1;
    border-bottom: 2px solid #cbd5e1;
    border-radius: 0 0 0 2px;
    opacity: 0.9;
  }

  .mac-type-picker__item-main {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 2px;
  }

  .mac-type-picker__item-label {
    font-size: 13px;
    line-height: 1.4;
    color: var(--mac-admin-ink, #1a2233);
  }

  .mac-type-picker__item-path {
    font-size: 11px;
    line-height: 1.35;
    color: var(--mac-admin-muted, #94a3b8);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .mac-type-picker__item-id {
    font-size: 11px;
    color: var(--mac-admin-muted, #94a3b8);
    font-variant-numeric: tabular-nums;
  }

  .mac-type-picker__item-check {
    flex-shrink: 0;
    font-size: 14px;
    color: var(--mac-admin-brand-deep, #2db87d);
  }
</style>

<style lang="less">
  .mac-type-picker-modal-wrap .ant-modal-content {
    border-radius: 12px;
    overflow: hidden;
    box-shadow: 0 16px 48px rgba(15, 23, 42, 0.12);
  }

  .mac-type-picker-modal-wrap .ant-modal-header {
    padding: 16px 20px 12px;
    border-bottom: 1px solid #eef2f6;
  }

  .mac-type-picker-modal-wrap .ant-modal-title {
    font-size: 16px;
    font-weight: 600;
    color: #1a2233;
  }

  .mac-type-picker-modal-wrap .ant-modal-body {
    padding: 12px 20px 20px;
  }
</style>
