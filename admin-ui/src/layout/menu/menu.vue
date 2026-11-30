<template>
  <div class="menu-container mac-side-menu">
    <Menu
      v-model:selected-keys="selectedKeys"
      :open-keys="openKeys"
      mode="inline"
      :theme="theme"
      :inline-collapsed="collapsed"
      :inline-indent="collapsed ? 0 : 24"
      @click="clickMenuItem"
    >
      <MyMenuItem
        v-for="item in sideRouteItems"
        :key="String(item.name)"
        :item="item"
        :collapsed="!!collapsed"
      />
      <!-- ：快捷菜单（v10 首页模块侧栏追加「快捷菜单」分组，`quickmenu` 配置每行一项） -->
      <Menu.ItemGroup
        v-if="menuStore.activeModuleKey === '1' && menuStore.quickMenu.length && !collapsed"
        :title="$t('components.layoutGlobal.quickMenu')"
        data-testid="mac-quick-menu"
      >
        <Menu.Item
          v-for="(entry, index) in menuStore.quickMenu"
          :key="`quick-${index}`"
          :disabled="entry.kind === 'text' || entry.kind === 'unmapped'"
          :title="entry.kind === 'unmapped' ? $t('components.layoutGlobal.quickMenuUnmapped', { target: entry.target }) : undefined"
          :data-testid="`mac-quick-menu-${index}`"
          @click="openQuickEntry(entry)"
        >
          {{ entry.name }}
        </Menu.Item>
      </Menu.ItemGroup>
    </Menu>
  </div>
</template>

<script setup lang="ts">
  import { ref, computed, watch, onMounted, type PropType } from 'vue';
  import { useRoute, useRouter } from 'vue-router';
  import { Menu, type MenuTheme, type MenuProps } from 'ant-design-vue';
  import MyMenuItem from './components/menu-item.vue';
  import { useUserStore } from '@/store/modules/user';
  import { useMenuStore } from '@/store/modules/menu';
  import { LOGIN_NAME } from '@/router/constant';
  import type { QuickMenuEntry } from '@/adapters/mac/menuPerms';

  const props = defineProps({
    collapsed: {
      type: Boolean,
    },
    theme: {
      type: String as PropType<MenuTheme>,
    },
  });

  const userStore = useUserStore();
  const menuStore = useMenuStore();
  const currentRoute = useRoute();
  const router = useRouter();
  const openKeys = ref<string[]>([]);
  const selectedKeys = ref<string[]>([currentRoute.name as string]);

  const sideRouteItems = computed(() => {
    const mod = userStore.menus.find((m) => m.meta?.moduleKey === menuStore.activeModuleKey);
    return mod?.children ?? [];
  });

  const getRouteByName = (name: string) => router.getRoutes().find((n) => n.name === name);

  const getOpenKeys = () => {
    return (
      currentRoute.meta?.namePath ?? (currentRoute.matched.slice(1).map((n) => n.name) as string[])
    );
  };

  watch(
    () => props.collapsed,
    () => {
      selectedKeys.value = [currentRoute.name] as string[];
      setTimeout(() => {
        openKeys.value = getOpenKeys();
      });
    },
  );

  watch(
    () => currentRoute.fullPath,
    () => {
      menuStore.syncActiveModuleFromRoute(currentRoute);
      selectedKeys.value = [currentRoute.meta?.activeMenu ?? currentRoute.name] as string[];
      if (currentRoute.name === LOGIN_NAME || props.collapsed) return;
      openKeys.value = getOpenKeys();
    },
    { immediate: true },
  );

  function openQuickEntry(entry: QuickMenuEntry) {
    if (entry.kind === 'route') router.push({ name: entry.routeName });
    else if (entry.kind === 'external') window.open(entry.url, '_blank', 'noopener');
  }

  onMounted(() => {
    menuStore.loadQuickMenu();
  });

  const clickMenuItem: MenuProps['onClick'] = ({ key }) => {
    if (String(key).startsWith('quick-')) return;
    if (key === currentRoute.name) return;
    const preSelectedKeys = selectedKeys.value;
    const targetRoute = getRouteByName(key as string);
    const { isExt, extOpenMode } = targetRoute?.meta || {};
    if (targetRoute && isExt && extOpenMode === 1) {
      queueMicrotask(() => {
        selectedKeys.value = preSelectedKeys;
      });
    }
  };
</script>

<style lang="less" scoped>
  .menu-container {
    width: 100%;
    overflow: auto;

    &::-webkit-scrollbar {
      width: 0;
      height: 0;
    }

    &.mac-side-menu {
      height: 100%;
    }

    & > :deep(.ant-menu) {
      width: 100%;
      border-inline-end: none !important;
    }
  }
</style>
