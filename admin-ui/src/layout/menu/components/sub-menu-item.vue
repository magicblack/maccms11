<template>
  <!-- 目录 -->
  <Menu.SubMenu v-if="isShowSubMenu(item)" :key="item?.name" :title="false" v-bind="$attrs">
    <template #title>
      <MenuItemContent :item="item" :collapsed="collapsed" />
    </template>
    <template v-for="child in item.children || []" :key="child.name">
      <MySubMenuItem :item="child" :collapsed="collapsed" />
    </template>
  </Menu.SubMenu>
  <!-- 菜单 -->
  <MyMenuItem v-else :item="item" :collapsed="collapsed" />
</template>

<script setup lang="ts">
  import { Menu } from 'ant-design-vue';
  import MyMenuItem from './menu-item.vue';
  import MenuItemContent from './menu-item-content.vue';
  import type { PropType } from 'vue';
  import type { RouteRecordRaw } from 'vue-router';

  defineOptions({
    name: 'MySubMenuItem',
  });

  defineProps({
    item: {
      type: Object as PropType<RouteRecordRaw>,
      default: () => ({}),
    },
    collapsed: {
      type: Boolean,
      default: false,
    },
  });

  const isShowSubMenu = (menuItem: RouteRecordRaw) => {
    return (
      menuItem?.meta?.type === 0 ||
      (!Object.is(menuItem?.meta?.hideChildrenInMenu, true) && menuItem?.children?.length)
    );
  };
</script>

<style scoped></style>
