<template>
  <div class="mac-tpl-theme-hom" data-testid="tpl-theme-hom-modules">
    <div class="mac-tpl-theme-hom__intro" role="note">
      {{ t('views.tpl_config.theme.tabs.homeTab.homeModuleIntro') }}
    </div>

    <div class="mac-tpl-theme-hom__panel">
      <div class="mac-tpl-theme-hom__head">
        <div class="mac-tpl-theme-hom__head-main">
          <span class="mac-tpl-theme-hom__head-title">{{ t('views.tpl_config.theme.tabs.homeTab.listHeadTitle') }}</span>
          <span class="mac-tpl-theme-hom__head-badge">{{ rows.length }}/{{ maxRows }}</span>
        </div>
        <span class="mac-tpl-theme-hom__head-hint">{{ t('views.tpl_config.theme.tabs.homeTab.listHeadHint') }}</span>
      </div>

      <div class="mac-tpl-theme-hom__sheet">
      <div class="mac-tpl-theme-hom__columns mac-tpl-theme-hom__columns--wide" aria-hidden="true">
        <span></span>
        <span>{{ t('views.tpl_config.theme.tabs.homeTab.columnCategory') }}</span>
        <span>{{ t('views.common.name') }}</span>
        <span>{{ t('views.tpl_config.theme.tabs.homeTab.iconLight') }}</span>
        <span>{{ t('views.tpl_config.theme.tabs.homeTab.iconDark') }}</span>
        <span>{{ t('views.common.action') }}</span>
      </div>

      <div ref="listRef" class="mac-tpl-theme-hom__list">
        <div
          v-for="(row, index) in rows"
          :key="`hom-${index}`"
          class="mac-tpl-theme-hom__item"
          :data-hom-index="index"
        >
          <span class="mac-tpl-theme-hom__handle sortable-handle--rail" :title="t('views.tpl_config.theme.tabs.homeTab.dragHint')" />

          <span class="mac-tpl-theme-hom__module-label">
            {{ t('views.tpl_config.theme.tabs.homeTab.moduleLabel', { n: index + 1 }) }}
          </span>

          <MacTypePicker
            module-tabs
            :input-test-id="`hom-${index}-id`"
            class="mac-tpl-theme-hom__field mac-tpl-theme-hom__field--type"
            :model-value="String(row.id ?? '')"
            @update:model-value="(v: string) => patchRow(index, 'id', v)"
            @pick="(p) => applyTypePick(index, p)"
          />

          <a-input
            class="mac-tpl-theme-hom__field mac-tpl-theme-hom__field--name"
            size="small"
            :placeholder="t('views.tpl_config.theme.tabs.homeTab.namePlaceholder')"
            :value="String(row.name ?? '')"
            @update:value="(v: string) => patchRow(index, 'name', v)"
          />


          <MacImageUpload
            :data-testid="`hom-${index}-icon-l`"
            class="mac-tpl-theme-hom__upload mac-tpl-theme-hom__field--icon-l"
            :model-value="String(row.icon_l ?? '')"
            :placeholder="t('views.tpl_config.theme.tabs.homeTab.iconLightPlaceholder')"
            upload-type="image"
            @update:model-value="(v: string) => patchRow(index, 'icon_l', v)"
          />

          <MacImageUpload
            :data-testid="`hom-${index}-icon-b`"
            class="mac-tpl-theme-hom__upload mac-tpl-theme-hom__field--icon-b"
            :model-value="String(row.icon_b ?? '')"
            :placeholder="t('views.tpl_config.theme.tabs.homeTab.iconDarkPlaceholder')"
            upload-type="image"
            @update:model-value="(v: string) => patchRow(index, 'icon_b', v)"
          />

          <a-button
            size="small"
            danger
            class="mac-tpl-theme-hom__remove"
            :disabled="rows.length <= 1"
            @click="removeRow(index)"
          >
            {{ t('views.common.delete') }}
          </a-button>
        </div>
      </div>

      <div class="mac-tpl-theme-hom__foot">
        <a-button size="small" type="dashed" :disabled="rows.length >= maxRows" @click="addRow">
          <PlusOutlined />
          {{ t('views.tpl_config.theme.tabs.homeTab.addModule') }}
        </a-button>
        <span v-if="rows.length >= maxRows" class="mac-tpl-theme-hom__limit">
          {{ t('views.tpl_config.theme.tabs.homeTab.maxModules', { n: maxRows }) }}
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

  defineOptions({ name: 'ThemeHomeModuleTable' })

  export type ThemeHomModuleRow = {
    id?: string | number
    icon_l?: string
    icon_b?: string
    name?: string
    /** @deprecated F4 UI 已退役；GET 仍可能带回，提交时透传以免抹掉 */
    cover?: 'h' | 'v'
  }

  const props = withDefaults(
    defineProps<{
      rows: ThemeHomModuleRow[]
      maxRows?: number
    }>(),
    { maxRows: 4 },
  )

  const emit = defineEmits<{ 'update:rows': [rows: ThemeHomModuleRow[]] }>()

  const { t } = useI18n()
  const listRef = ref<HTMLElement | null>(null)

  function cloneRows(): ThemeHomModuleRow[] {
    return props.rows.map((row) => ({ ...row }))
  }

  function patchRow(index: number, key: keyof ThemeHomModuleRow, value: string) {
    const next = cloneRows()
    const row = { ...(next[index] ?? {}) }
    if (key === 'id') row.id = value
    else if (key === 'name') row.name = value
    else if (key === 'icon_l') row.icon_l = value
    else if (key === 'icon_b') row.icon_b = value
    next[index] = row
    emit('update:rows', next)
  }

  function applyTypePick(index: number, payload: { id: string; name: string }) {
    const next = cloneRows()
    const row = { ...(next[index] ?? {}) }
    row.id = payload.id
    if (!String(row.name ?? '').trim() && payload.name) {
      row.name = payload.name
    }
    next[index] = row
    emit('update:rows', next)
  }

  function removeRow(index: number) {
    if (props.rows.length <= 1) return
    emit(
      'update:rows',
      props.rows.filter((_, i) => i !== index),
    )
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
      delay: 120,
      delayOnTouchOnly: true,
      onEnd(evt) {
        const oldIndex = evt.oldIndex
        const newIndex = evt.newIndex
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
  .mac-tpl-theme-hom__intro {
    margin: 0 0 14px;
    padding: 10px 12px 10px 14px;
    border-left: 3px solid var(--mac-admin-brand, #40cc92);
    border-radius: 0 8px 8px 0;
    background: linear-gradient(90deg, var(--mac-admin-brand-soft, #e4f8f0) 0%, rgba(228, 248, 240, 0.35) 100%);
    color: var(--mac-admin-ink, #334155);
    font-size: 13px;
    line-height: 1.6;
  }

  .mac-tpl-theme-hom__panel {
    margin-bottom: 4px;
  }

  .mac-tpl-theme-hom__head {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-end;
    justify-content: space-between;
    gap: 8px 16px;
    margin-bottom: 12px;
    padding: 0 2px;
  }

  .mac-tpl-theme-hom__head-main {
    display: flex;
    align-items: center;
    gap: 10px;
  }

  .mac-tpl-theme-hom__head-title {
    color: var(--mac-admin-ink, #1a2233);
    font-size: 14px;
    font-weight: 600;
    letter-spacing: 0.01em;
  }

  .mac-tpl-theme-hom__head-badge {
    display: inline-flex;
    align-items: center;
    padding: 2px 8px;
    border-radius: 999px;
    background: #f1f5f9;
    color: var(--mac-admin-muted, #64748b);
    font-size: 11px;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
  }

  .mac-tpl-theme-hom__head-hint {
    color: var(--mac-admin-muted, #64748b);
    font-size: 12px;
    line-height: 1.5;
  }

  .mac-tpl-theme-hom__sheet {
    padding: 14px 14px 12px;
    border: 1px solid var(--mac-admin-line, #e8edf3);
    border-radius: 10px;
    background: linear-gradient(180deg, #fafbfc 0%, #f8fafc 100%);
    box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.8);
  }

  .mac-tpl-theme-hom__columns {
    display: none;
  }

  @hom-row-grid-columns: 56px 200px 160px minmax(0, 1fr) minmax(0, 1fr) 72px;

  @media (min-width: 1100px) {
    .mac-tpl-theme-hom__columns--wide {
      display: grid;
      grid-template-columns: @hom-row-grid-columns;
      column-gap: 12px;
      margin-bottom: 6px;
      padding: 8px 12px 8px 40px;
      border-radius: 8px;
      background: rgba(255, 255, 255, 0.72);
      font-size: 11px;
      font-weight: 600;
      letter-spacing: 0.04em;
      color: var(--mac-admin-muted, #64748b);

      span {
        text-align: left;
        min-width: 0;
      }
    }
  }

  .mac-tpl-theme-hom__list {
    display: flex;
    flex-direction: column;
    gap: 10px;
  }

  .mac-tpl-theme-hom__item {
    position: relative;
    margin: 0;
    padding: 14px 14px 14px 40px;
    border: 1px solid rgba(226, 232, 240, 0.95);
    border-radius: 10px;
    background: #fff;
    box-shadow:
      0 1px 2px rgba(15, 23, 42, 0.04),
      0 0 0 1px rgba(255, 255, 255, 0.6) inset;
    transition:
      border-color var(--mac-admin-duration-fast, 150ms) ease,
      box-shadow var(--mac-admin-duration-fast, 150ms) ease,
      transform var(--mac-admin-duration-fast, 150ms) ease;

    &:hover {
      border-color: #cbd5e1;
      box-shadow:
        0 4px 14px rgba(15, 23, 42, 0.06),
        0 0 0 1px rgba(255, 255, 255, 0.8) inset;
    }
  }

  .mac-tpl-theme-hom__handle {
    position: absolute;
    left: 0;
    top: 0;
    bottom: 0;
    width: 36px;
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: grab;
    user-select: none;
    border-radius: 10px 0 0 10px;
    background: linear-gradient(90deg, #f1f5f9 0%, rgba(241, 245, 249, 0) 100%);
    transition: background var(--mac-admin-duration-fast, 150ms) ease;

    &:active {
      cursor: grabbing;
      background: linear-gradient(90deg, #e2e8f0 0%, rgba(226, 232, 240, 0) 100%);
    }

    &::before {
      content: '';
      width: 4px;
      height: 18px;
      border-radius: 2px;
      background: repeating-linear-gradient(
        to bottom,
        #94a3b8 0,
        #94a3b8 2px,
        transparent 2px,
        transparent 5px
      );
      box-shadow: 6px 0 0 0 #cbd5e1;
    }
  }

  .mac-tpl-theme-hom__module-label {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 48px;
    padding: 4px 8px;
    border-radius: 6px;
    background: #f1f5f9;
    color: var(--mac-admin-ink, #475569);
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 0.02em;
    line-height: 1.2;
  }

  .mac-tpl-theme-hom__field--type {
    width: 100%;
    max-width: 200px;
  }

  .mac-tpl-theme-hom__field--name {
    width: 100%;
    max-width: 100%;
  }

  .mac-tpl-theme-hom__upload {
    width: 100%;
    min-width: 0;

    :deep(.mac-image-upload__row) {
      flex-wrap: nowrap;
      gap: 8px;
    }

    :deep(.mac-image-upload__path) {
      flex: 1 1 auto;
      min-width: 0;
    }

    :deep(.mac-image-upload__path .ant-input),
    :deep(.mac-tpl-theme-hom__field--name.ant-input) {
      border-radius: 8px;
    }

    :deep(.mac-image-upload__btn) {
      flex-shrink: 0;
    }
  }

  .mac-tpl-theme-hom__field--name :deep(.ant-input) {
    border-radius: 8px;
  }

  .mac-tpl-theme-hom__remove {
    justify-self: start;
    min-height: 32px;
    border-radius: 8px;
  }

  @media (min-width: 1100px) {
    .mac-tpl-theme-hom__item {
      display: grid;
      grid-template-columns: @hom-row-grid-columns;
      column-gap: 12px;
      row-gap: 8px;
      align-items: center;
    }
  }

  @media (max-width: 1099px) {
    .mac-tpl-theme-hom__item {
      display: flex;
      flex-wrap: wrap;
      align-items: flex-start;
      gap: 10px;
    }

    .mac-tpl-theme-hom__field--type {
      width: 200px;
    }

    .mac-tpl-theme-hom__field--name {
      width: 160px;
    }


    .mac-tpl-theme-hom__upload {
      flex: 1 1 220px;
      min-width: min(100%, 220px);
    }
  }

  .mac-tpl-theme-hom__foot {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 12px;
    margin-top: 14px;
    padding-top: 12px;
    border-top: 1px dashed #dce3eb;
  }

  .mac-tpl-theme-hom__limit {
    color: var(--mac-admin-muted, #64748b);
    font-size: 12px;
  }

  @media (prefers-reduced-motion: reduce) {
    .mac-tpl-theme-hom__item,
    .mac-tpl-theme-hom__handle {
      transition: none;
    }

    .mac-tpl-theme-hom__item:hover {
      transform: none;
    }
  }
</style>
