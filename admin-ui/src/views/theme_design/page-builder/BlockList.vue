<template>
  <div class="mac-pb-blocks" data-testid="pb-block-list">
    <div class="mac-pb-blocks__head">
      <span>{{ $t('views.theme_design.pageBuilder.blockList.k6279b0') }}</span>
      <a-dropdown>
        <a-button size="small" type="primary">{{ $t('views.theme_design.pageBuilder.blockList.k092e07') }}</a-button>
        <template #overlay>
          <a-menu @click="onAdd">
            <a-menu-item v-for="item in addableKit" :key="item.id">{{ item.name }} ({{ item.id }})</a-menu-item>
          </a-menu>
        </template>
      </a-dropdown>
    </div>
    <a-empty v-if="!blocks.length" :description="$t('views.theme_design.pageBuilder.blockList.k094699')" />
    <ul v-else class="mac-pb-blocks__list">
      <li
        v-for="(block, index) in blocks"
        :key="`${block.id }-${ index}`"
        class="mac-pb-blocks__item"
        :class="{ 'is-active': block.id === selectedId, 'is-disabled': !block.enabled }"
        @click="emit('select', block.id)"
      >
        <span class="mac-pb-blocks__drag">⋮⋮</span>
        <span class="mac-pb-blocks__label">{{ block.label }}</span>
        <a-switch
          size="small"
          :checked="block.enabled"
          @update:checked="(v: boolean) => emit('toggle', block.id, v)"
          @click.stop
        />
        <a-button size="small" type="link" danger @click.stop="emit('remove', block.id)">{{ $t('views.common.delete') }}</a-button>
      </li>
    </ul>
  </div>
</template>

<script lang="ts" setup>
  import { computed } from 'vue'
  import type { MenuInfo } from 'ant-design-vue/es/menu/src/interface'
  import type { PbBlock, PbKitItem } from './types'

  defineOptions({ name: 'PbBlockList' })

  const props = defineProps<{
    blocks: PbBlock[]
    kit: PbKitItem[]
    selectedId: string | null
  }>()

  const addableKit = computed(() => props.kit.filter((k) => k.palette !== false))

  const emit = defineEmits<{
    select: [id: string]
    toggle: [id: string, enabled: boolean]
    remove: [id: string]
    add: [kitId: string]
  }>()

  function onAdd(info: MenuInfo) {
    if (info.key) emit('add', String(info.key))
  }
</script>

<style lang="less" scoped>
  .mac-pb-blocks {
    display: flex;
    flex-direction: column;
    height: 100%;
    border-right: 1px solid #f0f0f0;
    background: #fafafa;
  }

  .mac-pb-blocks__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 12px;
    font-weight: 600;
    border-bottom: 1px solid #f0f0f0;
  }

  .mac-pb-blocks__list {
    list-style: none;
    margin: 0;
    padding: 8px;
    overflow: auto;
    flex: 1;
  }

  .mac-pb-blocks__item {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 8px 10px;
    margin-bottom: 6px;
    border: 1px solid #e8e8e8;
    border-radius: 8px;
    background: #fff;
    cursor: pointer;
  }

  .mac-pb-blocks__item.is-active {
    border-color: #4f46e5;
    box-shadow: 0 0 0 1px rgba(79, 70, 229, 0.2);
  }

  .mac-pb-blocks__item.is-disabled {
    opacity: 0.55;
  }

  .mac-pb-blocks__drag {
    color: #bbb;
    cursor: grab;
    user-select: none;
  }

  .mac-pb-blocks__label {
    flex: 1;
    min-width: 0;
    font-size: 13px;
  }
</style>
