<template>
  <Teleport to="body">
    <div
      v-if="isOpen"
      class="mac-cmd"
      role="dialog"
      aria-modal="true"
      :aria-label="$t('components.layoutGlobal.globalSearchAria')"
      data-testid="mac-command-palette"
      @click.self="close"
    >
      <div class="mac-cmd__panel">
        <div class="mac-cmd__head">
          <span class="mac-cmd__icon" aria-hidden="true">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
              <circle cx="11" cy="11" r="7" />
              <path d="M20 20l-3-3" />
            </svg>
          </span>
          <input
            ref="inputRef"
            v-model="query"
            class="mac-cmd__input"
            data-testid="mac-command-input"
            :placeholder="$t('components.layoutGlobal.cmdPlaceholder')"
            :aria-label="$t('common.searchText')"
            @keydown="onKey"
          />
          <kbd class="mac-cmd__kbd">ESC</kbd>
        </div>
        <ul class="mac-cmd__list" role="listbox">
          <li v-if="!hits.length" class="mac-cmd__empty">
            {{ $t('components.layoutGlobal.cmdEmpty') }}
          </li>
          <li
            v-for="(item, idx) in hits"
            :key="item.id"
            class="mac-cmd__item"
            :class="{ 'is-active': idx === active }"
            role="option"
            :aria-selected="idx === active"
            @mousedown.prevent="run(item)"
            @mouseenter="active = idx"
          >
            <span class="mac-cmd__kind">{{ kindLabel(item.kind) }}</span>
            <span class="mac-cmd__title">{{ item.title }}</span>
            <span class="mac-cmd__hint">{{ item.hint }}</span>
          </li>
        </ul>
        <div class="mac-cmd__foot">
          <span>{{ $t('components.layoutGlobal.cmdFootSelect') }}</span>
          <span>{{ $t('components.layoutGlobal.cmdFootOpen') }}</span>
          <span>{{ $t('components.layoutGlobal.cmdFootToggle') }}</span>
        </div>
      </div>
    </div>
  </Teleport>
</template>

<script lang="ts" setup>
  import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
  import { useCommandPalette, type PaletteItem, type PaletteKind } from '@/composables/useCommandPalette'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'MacCommandPalette' })

  const { t } = useI18n()
  const { isOpen, close, toggle, search } = useCommandPalette()
  const query = ref('')
  const active = ref(0)
  const inputRef = ref<HTMLInputElement | null>(null)
  const hits = computed(() => search(query.value))

  watch(hits, () => {
    active.value = 0
  })

  watch(isOpen, async (open) => {
    if (!open) return
    query.value = ''
    active.value = 0
    await nextTick()
    inputRef.value?.focus()
  })

  function kindLabel(kind: PaletteKind) {
    if (kind === 'field') return t('components.layoutGlobal.kindField')
    if (kind === 'action') return t('components.layoutGlobal.kindAction')
    return t('components.layoutGlobal.kindMenu')
  }

  function run(item: PaletteItem) {
    item.run()
    close()
  }

  function onKey(e: KeyboardEvent) {
    if (e.key === 'ArrowDown') {
      e.preventDefault()
      active.value = hits.value.length ? (active.value + 1) % hits.value.length : 0
    } else if (e.key === 'ArrowUp') {
      e.preventDefault()
      active.value = hits.value.length ? (active.value - 1 + hits.value.length) % hits.value.length : 0
    } else if (e.key === 'Enter') {
      e.preventDefault()
      const item = hits.value[active.value]
      if (item) run(item)
    } else if (e.key === 'Escape') {
      e.preventDefault()
      close()
    }
  }

  function onGlobalKey(e: KeyboardEvent) {
    if (!(e.metaKey || e.ctrlKey) || e.key.toLowerCase() !== 'k') return
    e.preventDefault()
    toggle()
  }

  onMounted(() => window.addEventListener('keydown', onGlobalKey))
  onUnmounted(() => window.removeEventListener('keydown', onGlobalKey))
</script>

<style lang="less" scoped>
  .mac-cmd {
    position: fixed;
    inset: 0;
    z-index: var(--mac-admin-z-overlay, 1400);
    display: flex;
    align-items: flex-start;
    justify-content: center;
    padding-top: 12vh;
    background: rgba(15, 23, 42, 0.46);
  }

  .mac-cmd__panel {
    width: min(640px, calc(100vw - 32px));
    background: var(--mac-admin-surface, #fff);
    border: 1px solid var(--mac-admin-line, #e8edf3);
    border-radius: 14px;
    box-shadow: 0 28px 80px rgba(15, 23, 42, 0.28);
    overflow: hidden;
  }

  .mac-cmd__head {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 12px 14px;
    border-bottom: 1px solid var(--mac-admin-line, #e8edf3);
  }

  .mac-cmd__icon {
    color: var(--mac-admin-muted, #64748b);
    display: flex;
  }

  .mac-cmd__input {
    flex: 1;
    border: 0;
    outline: none;
    font-size: 15px;
    background: transparent;
    color: var(--mac-admin-ink, #1a2233);
  }

  .mac-cmd__kbd {
    font-size: 11px;
    padding: 2px 6px;
    border-radius: 6px;
    border: 1px solid var(--mac-admin-line, #e8edf3);
    color: var(--mac-admin-muted, #64748b);
  }

  .mac-cmd__list {
    margin: 0;
    padding: 6px 0;
    max-height: 360px;
    overflow: auto;
    list-style: none;
  }

  .mac-cmd__empty,
  .mac-cmd__item {
    padding: 10px 16px;
    font-size: 13px;
  }

  .mac-cmd__empty {
    color: var(--mac-admin-muted, #64748b);
  }

  .mac-cmd__item {
    display: grid;
    grid-template-columns: 44px minmax(0, 1fr) auto;
    gap: 10px;
    align-items: center;
    cursor: pointer;
  }

  .mac-cmd__item.is-active {
    background: var(--mac-admin-brand-soft, #eef4ff);
  }

  .mac-cmd__kind {
    font-size: 11px;
    font-weight: 700;
    color: var(--mac-admin-brand-deep, #1d4ed8);
  }

  .mac-cmd__title {
    font-weight: 600;
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .mac-cmd__hint {
    color: var(--mac-admin-muted, #64748b);
    font-size: 12px;
    white-space: nowrap;
  }

  .mac-cmd__foot {
    display: flex;
    gap: 16px;
    padding: 8px 16px;
    font-size: 11px;
    color: var(--mac-admin-muted, #64748b);
    border-top: 1px solid var(--mac-admin-line, #e8edf3);
    background: #f8fafc;
  }

  @media (prefers-reduced-motion: reduce) {
    .mac-cmd {
      transition: none;
    }
  }
</style>
