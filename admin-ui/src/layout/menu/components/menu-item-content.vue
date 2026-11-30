<template>
  <Tooltip
    v-if="collapsed && menuTitle"
    :title="menuTitle"
    placement="right"
    :mouse-enter-delay="0.1"
    transition-name=""
    overlay-class-name="mac-side-menu-tooltip"
    :align="{ offset: [8, 0] }"
  >
    <span class="mac-menu-item-content mac-menu-item-content--collapsed">
      <Icon :icon="iconName" :size="15" class="mac-menu-item-content__icon" />
    </span>
  </Tooltip>
  <span v-else class="mac-menu-item-content">
    <Icon :icon="iconName" :size="15" class="mac-menu-item-content__icon" />
    <TitleI18n class="mac-menu-item-content__label" :title="item?.meta?.title" />
  </span>
</template>

<script lang="ts" setup>
  import { computed } from 'vue';
  import type { PropType } from 'vue';
  import type { RouteRecordRaw } from 'vue-router';
  import { Tooltip } from 'ant-design-vue';
  import { Icon } from '@/components/basic/icon';
  import { TitleI18n } from '@/components/basic/title-i18n';
  import { transformI18n } from '@/hooks/useI18n';

  defineOptions({
    name: 'MenuItemContent',
  });

  const props = defineProps({
    item: {
      type: Object as PropType<RouteRecordRaw>,
      default: () => ({}),
    },
    collapsed: {
      type: Boolean,
      default: false,
    },
  });

  const menuTitle = computed(() => {
    const label = transformI18n(props.item?.meta?.title as string);
    return label || String(props.item?.name || '');
  });

  const iconName = computed(
    () => (props.item?.meta?.icon as string) || 'ant-design:file-outlined',
  );
</script>

<style lang="less" scoped>
  .mac-menu-item-content {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    min-width: 0;
  }

  .mac-menu-item-content--collapsed {
    align-items: center;
  }

  .mac-menu-item-content__icon {
    flex-shrink: 0;
    color: var(--mac-admin-faint);
  }

  .mac-menu-item-content__label {
    min-width: 0;
    line-height: 1.35;
    overflow-wrap: break-word;
    word-break: break-word;
    white-space: normal;
  }
</style>
