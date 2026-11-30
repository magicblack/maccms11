<template>
  <div
    class="mac-page-shell"
    :class="{
      'mac-page-shell--wide': wide,
      'mac-page-shell--workspace': useWorkspace,
      'mac-page-shell--list': isListPage,
    }"
  >
    <a-spin :spinning="loading" class="mac-page-shell__spin">
      <div v-if="useWorkspace" class="mac-page-shell__body mac-page-shell__body--workspace">
        <MacFormWorkspace
          :page-title="resolvedTitle"
          :page-desc="resolvedDesc"
          :icon="icon"
          :iconify="resolvedIconify"
          :primary-tabs="primaryTabs"
          :primary-tab="primaryTab"
          :sections="sections"
          :section-tab="sectionTab"
          :saving="saving"
          :show-footer="showFooter"
          :status-text="resolvedStatusText"
          @save="emit('save')"
          @reset="emit('reset')"
          @update:primary-tab="emit('update:primaryTab', $event)"
          @update:section-tab="emit('update:sectionTab', $event)"
        >
          <slot />
          <template v-if="$slots.aside" #aside>
            <slot name="aside" />
          </template>
          <template v-if="$slots.headerExtra" #headerExtra>
            <slot name="headerExtra" />
          </template>
        </MacFormWorkspace>
      </div>

      <template v-else>
        <div
          class="mac-page-shell__body"
          :class="{ 'mac-page-shell__body--list': isListPage }"
        >
          <div v-if="isListPage" class="mac-list-page">
            <header v-if="showTitle || resolvedDesc" class="mac-list-page__header">
              <div v-if="resolvedIconify" class="mac-list-page__header-icon" aria-hidden="true">
                <Icon :icon="resolvedIconify" :size="18" />
              </div>
              <div class="mac-list-page__header-text">
                <h2 v-if="showTitle" class="mac-list-page__title mac-page-shell__title">{{ resolvedTitle }}</h2>
                <p v-if="resolvedDesc" class="mac-list-page__desc">{{ resolvedDesc }}</p>
              </div>
            </header>
            <div class="mac-list-page__content">
              <slot />
            </div>
          </div>
          <template v-else>
            <div v-if="showTitle || resolvedDesc" class="mac-page-shell__head">
              <h2 v-if="showTitle" class="mac-page-shell__title">{{ resolvedTitle }}</h2>
              <p v-if="resolvedDesc" class="mac-page-shell__desc">{{ resolvedDesc }}</p>
            </div>
            <slot />
          </template>
        </div>
        <div v-if="showFooter" class="mac-page-shell__footer">
          <a-space :size="12">
            <a-button type="primary" :loading="saving" @click="emit('save')">{{ $t('components.panels.common.save') }}</a-button>
            <a-button @click="emit('reset')">{{ $t('components.panels.common.reset') }}</a-button>
          </a-space>
        </div>
      </template>
    </a-spin>
  </div>
</template>

<script lang="ts" setup>
  import type { Component } from 'vue'
  import { computed } from 'vue'
  import { useRoute } from 'vue-router'
  import { Icon } from '@/components/basic/icon'
  import { transformI18n, useI18n } from '@/hooks/useI18n'
  import MacFormWorkspace, {
    type WorkspaceSection,
    type WorkspaceTab,
  } from '@/components/mac/MacFormWorkspace.vue'

  defineOptions({ name: 'MacPageShell' })

  const props = defineProps({
    title: { type: String, default: '' },
    description: { type: String, default: '' },
    icon: { type: Object as () => Component | null, default: null },
    loading: { type: Boolean, default: false },
    saving: { type: Boolean, default: false },
    showFooter: { type: Boolean, default: true },
    wide: { type: Boolean, default: false },
    workspace: { type: Boolean, default: undefined },
    primaryTabs: { type: Array as () => WorkspaceTab[], default: () => [] },
    primaryTab: { type: String, default: '' },
    sections: { type: Array as () => WorkspaceSection[], default: () => [] },
    sectionTab: { type: String, default: '' },
    statusText: { type: String, default: '' },
    /** 列表页模式；默认：非 workspace 且无底栏保存区 */
    list: { type: Boolean, default: undefined },
    /** 页内已有更醒目的大标题（如仪表板）时可关掉壳层标题 */
    hideTitle: { type: Boolean, default: false },
  })

  const emit = defineEmits<{
    save: []
    reset: []
    'update:primaryTab': [id: string]
    'update:sectionTab': [id: string]
  }>()

  const route = useRoute()
  const { t } = useI18n()

  const resolvedStatusText = computed(() => props.statusText || t('components.panels.macPageShell.defaultStatusText'))

  const useWorkspace = computed(() => {
    if (props.workspace !== undefined) return props.workspace
    return props.showFooter
  })

  const isListPage = computed(() => {
    if (props.list !== undefined) return props.list
    return !useWorkspace.value
  })

  const resolvedTitle = computed(() => {
    const fromProp = props.title ? transformI18n(props.title) : ''
    if (fromProp) return fromProp
    const meta = route.meta?.title
    return typeof meta === 'string' ? transformI18n(meta) : ''
  })

  const showTitle = computed(() => !props.hideTitle && !!resolvedTitle.value)

  const resolvedDesc = computed(() => {
    if (props.description) return transformI18n(props.description)
    const meta = route.meta?.description
    return typeof meta === 'string' ? transformI18n(meta) : ''
  })

  /** 列表页 / 未传 Vue 图标组件时，用菜单路由 meta.icon（Iconify） */
  const resolvedIconify = computed(() => {
    if (props.icon) return ''
    const metaIcon = route.meta?.icon
    return typeof metaIcon === 'string' && metaIcon ? metaIcon : ''
  })
</script>

<style lang="less" scoped>
  .mac-page-shell {
    display: flex;
    flex-direction: column;
    width: 100%;
    height: 100%;
    min-width: 0;
    min-height: 0;
    margin: 0;
  }

  .mac-page-shell__spin {
    display: flex;
    flex: 1;
    flex-direction: column;
    min-height: 0;
  }

  .mac-page-shell :deep(.ant-spin-nested-loading),
  .mac-page-shell :deep(.ant-spin-container) {
    display: flex;
    flex: 1;
    flex-direction: column;
    min-height: 0;
    height: 100%;
  }

  .mac-page-shell__head {
    flex: 0 0 auto;
    margin: 0 0 16px;
  }

  .mac-page-shell__title {
    margin: 0;
    color: var(--mac-admin-ink, #1a2233);
    font-size: 16px;
    font-weight: 600;
    line-height: 1.4;
  }

  .mac-page-shell__desc {
    margin: 6px 0 0;
    color: var(--mac-admin-muted, #64748b);
    font-size: 13px;
    line-height: 1.5;
  }

  .mac-page-shell__body {
    flex: 1 1 auto;
    min-width: 0;
    min-height: 0;
    overflow: auto;
    padding: var(--mac-admin-page-pad, 10px);
    box-sizing: border-box;
  }

  .mac-page-shell:not(.mac-page-shell--workspace) .mac-page-shell__body {
    padding-bottom: 8px;
  }

  .mac-page-shell__body--workspace {
    display: flex;
    flex-direction: column;
    min-height: 0;
  }

  .mac-page-shell--workspace :deep(.mac-workspace) {
    flex: 1 1 auto;
    min-height: 0;
    height: auto;
    border: 1px solid var(--mac-admin-line, #e8edf3);
    border-radius: var(--mac-admin-radius-lg, 12px);
    box-shadow: var(--mac-admin-shadow, 0 1px 2px rgba(16, 24, 40, 0.05));
  }

  .mac-page-shell :deep(.ant-row) {
    margin-left: 0 !important;
    margin-right: 0 !important;
  }

  .mac-page-shell--wide .mac-page-shell__body {
    max-width: none;
  }

  .mac-page-shell__footer {
    flex: 0 0 auto;
    z-index: 2;
    margin: 0;
    padding: 16px 0 0;
    border-top: 1px solid var(--mac-admin-line, #e8edf3);
    background: var(--mac-admin-surface, #fff);
  }

  .mac-page-shell:not(.mac-page-shell--wide):not(.mac-page-shell--workspace) .mac-page-shell__footer {
    padding-left: 164px;
  }

  @media (max-width: 768px) {
    .mac-page-shell__footer {
      padding-left: 0;
    }
  }
</style>
