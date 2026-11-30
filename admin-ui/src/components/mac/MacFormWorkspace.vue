<template>
  <div class="mac-workspace" data-testid="mac-form-workspace">
    <header v-if="pageTitle || primaryTabs.length" class="mac-workspace__hero">
      <div v-if="pageTitle" class="mac-workspace__hero-main">
        <div v-if="icon || iconify" class="mac-workspace__hero-icon" aria-hidden="true">
          <component v-if="icon" :is="icon" />
          <Icon v-else :icon="iconify" :size="18" />
        </div>
        <div class="mac-workspace__hero-text">
          <h1 class="mac-workspace__hero-title">{{ pageTitle }}</h1>
          <p v-if="pageDesc" class="mac-workspace__hero-desc">{{ pageDesc }}</p>
        </div>
      </div>

      <div class="mac-workspace__hero-side">
        <MacSegmentTabs
          v-if="primaryTabs.length"
          :model-value="primaryTab"
          :tabs="resolvedPrimaryTabs"
          align="end"
          :aria-label="$t('components.configFields.configGroups')"
          @update:model-value="emit('update:primaryTab', $event)"
        />
        <!-- 页面级次要动作（如「发信台账」），与分组标签同排，不独占一行 -->
        <slot name="headerExtra" />
      </div>
    </header>

    <div class="mac-workspace__body">
      <aside v-if="sections.length" class="mac-workspace__sections" :aria-label="$t('components.configFields.formSections')">
        <button
          v-for="section in sections"
          :key="section.id"
          type="button"
          class="mac-workspace__section-btn"
          :class="{ 'is-active': section.id === sectionTab }"
          @click="selectSection(section.id)"
        >
          {{ t(section.label) }}
        </button>
      </aside>

      <div ref="formScrollEl" class="mac-workspace__form">
        <slot />
      </div>

      <aside v-if="$slots.aside" class="mac-workspace__aside">
        <slot name="aside" />
      </aside>
    </div>

    <footer v-if="showFooter" class="mac-workspace__bar">
      <div class="mac-workspace__status">
        <span class="mac-workspace__status-dot" aria-hidden="true" />
        <span>{{ statusText || $t('components.configFields.formReadyHint') }}</span>
      </div>
      <a-space :size="12">
        <a-button @click="emit('reset')">{{ $t('components.configFields.reset') }}</a-button>
        <a-button type="primary" :loading="saving" @click="emit('save')">{{ $t('components.configFields.saveSettings') }}</a-button>
      </a-space>
    </footer>
  </div>
</template>

<script lang="ts" setup>
  import { computed, nextTick, ref, watch } from 'vue'
  import type { Component } from 'vue'
  import { Icon } from '@/components/basic/icon'
  import MacSegmentTabs from '@/components/mac/MacSegmentTabs.vue'
  import { useI18n } from '@/hooks/useI18n'

  export type WorkspaceTab = { id: string; label: string }
  export type WorkspaceSection = { id: string; label: string }

  defineOptions({ name: 'MacFormWorkspace' })

  const props = defineProps({
    pageTitle: { type: String, default: '' },
    pageDesc: { type: String, default: '' },
    icon: { type: Object as () => Component | null, default: null },
    iconify: { type: String, default: '' },
    primaryTabs: { type: Array as () => WorkspaceTab[], default: () => [] },
    primaryTab: { type: String, default: '' },
    sections: { type: Array as () => WorkspaceSection[], default: () => [] },
    sectionTab: { type: String, default: '' },
    saving: { type: Boolean, default: false },
    showFooter: { type: Boolean, default: true },
    statusText: { type: String, default: '' },
  })

  const emit = defineEmits<{
    save: []
    reset: []
    'update:primaryTab': [id: string]
    'update:sectionTab': [id: string]
  }>()

  const { t } = useI18n()

  /** tab / section 的 label 存 i18n key，在本组件渲染边界取词，宿主无需自己翻译 */
  const resolvedPrimaryTabs = computed(() => props.primaryTabs.map((tab) => ({ ...tab, label: t(tab.label) })))

  const formScrollEl = ref<HTMLElement | null>(null)

  /** 切换顶部分组 Tab 后，表单区回到顶部（滚动容器为 .mac-workspace__form） */
  function scrollWorkspaceFormToTop() {
    nextTick(() => {
      const formEl = formScrollEl.value
      if (formEl) {
        formEl.scrollTo({ top: 0, left: 0, behavior: 'auto' })
      }
      const shellBody = formEl?.closest('.mac-page-shell__body') as HTMLElement | null
      if (shellBody?.scrollTop) {
        shellBody.scrollTo({ top: 0, left: 0, behavior: 'auto' })
      }
    })
  }

  /**
   * 左侧目录点击：有 `[data-workspace-section]` 则滚到该块，否则回顶（v-show 面板页）。
   * 只在点击时滚动，不监听 sectionTab——滚动侦测改高亮不得反向驱动 scroll，否则与手滚打架。
   */
  function scrollWorkspaceFormToSection(sectionId: string) {
    const formEl = formScrollEl.value
    if (!formEl || !sectionId) {
      scrollWorkspaceFormToTop()
      return
    }
    const target = formEl.querySelector(
      `[data-workspace-section="${CSS.escape(sectionId)}"]`,
    ) as HTMLElement | null
    if (!target) {
      scrollWorkspaceFormToTop()
      return
    }
    const formRect = formEl.getBoundingClientRect()
    const targetRect = target.getBoundingClientRect()
    const nextTop = formEl.scrollTop + (targetRect.top - formRect.top) - 8
    formEl.scrollTo({ top: Math.max(0, nextTop), behavior: 'auto' })
  }

  function selectSection(sectionId: string) {
    emit('update:sectionTab', sectionId)
    nextTick(() => scrollWorkspaceFormToSection(sectionId))
  }

  defineExpose({ scrollToSection: scrollWorkspaceFormToSection })

  watch(
    () => props.primaryTab,
    (next, prev) => {
      if (prev !== undefined && next !== prev) scrollWorkspaceFormToTop()
    },
  )
</script>

<style lang="less" scoped>
  @import '@/styles/mac-form-workspace.less';
</style>
