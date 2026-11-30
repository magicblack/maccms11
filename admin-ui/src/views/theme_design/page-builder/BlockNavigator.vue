<template>
  <div id="pb-layers-panel" class="pb-layers" data-testid="pb-block-navigator">
    <div class="pb-layers__region">
      <div class="pb-layers__region-title">{{ $t('views.theme_design.pageBuilder.blockNavigator.k132a78') }}</div>
      <p v-if="!blocks.length" class="pb-layers__empty">{{ $t('views.theme_design.pageBuilder.blockNavigator.k31514e') }}</p>
      <ul v-else class="pb-layers__list">
        <li
          v-for="(block, index) in blocks"
          :key="block.id"
          class="gjs-layer-item pb-layer-row"
          :class="{
            'is-active': block.id === selectedId,
            'is-disabled': !block.enabled,
          }"
          @click="emit('select', block.id)"
        >
          <div class="gjs-layer-item-left">
            <span class="gjs-layer-move" aria-hidden="true">⋮⋮</span>
            <span class="gjs-layer-title">
              <span class="gjs-layer-title-inn">
                <span class="pb-layer-row__label">{{ block.label }}</span>
                <span class="pb-layer-row__comp">{{ block.component || block.id }}</span>
              </span>
            </span>
          </div>
          <div class="gjs-layer-item-right">
            <button
              type="button"
              class="pb-layer-row__nudge"
              :title="$t('views.theme_design.pageBuilder.blockNavigator.k315eac')"
              :disabled="index === 0"
              @click.stop="emit('move', block.id, -1)"
            >
              ↑
            </button>
            <button
              type="button"
              class="pb-layer-row__nudge"
              :title="$t('views.theme_design.pageBuilder.blockNavigator.k17acd2')"
              :disabled="index === blocks.length - 1"
              @click.stop="emit('move', block.id, 1)"
            >
              ↓
            </button>
            <span class="gjs-layer-count">{{ index + 1 }}</span>
            <button
              type="button"
              class="pb-layer-row__eye"
              :title="block.enabled ? $t('views.theme_design.pageBuilder.blockNavigator.hide') : $t('views.theme_design.pageBuilder.blockNavigator.show')"
              @click.stop="emit('toggle', block.id, !block.enabled)"
            >
              {{ block.enabled ? $t('views.theme_design.pageBuilder.blockNavigator.stateShown') : $t('views.theme_design.pageBuilder.blockNavigator.stateHidden') }}
            </button>
            <button
              type="button"
              class="pb-layer-row__del"
              :title="$t('views.common.delete')"
              @click.stop="emit('remove', block.id)"
            >
              ×
            </button>
          </div>
        </li>
      </ul>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import type { PbBlock } from './types'

  defineOptions({ name: 'PbBlockNavigator' })

  defineProps<{
    blocks: PbBlock[]
    selectedId: string | null
  }>()

  const emit = defineEmits<{
    select: [id: string]
    toggle: [id: string, enabled: boolean]
    remove: [id: string]
    move: [id: string, delta: number]
  }>()
</script>
