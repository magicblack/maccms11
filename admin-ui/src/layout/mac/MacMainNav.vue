<script setup lang="ts">
  import { computed } from 'vue';
  import { useRouter } from 'vue-router';
  import { Icon } from '@/components/basic/icon';
  import { useUserStore } from '@/store/modules/user';
  import { useMenuStore } from '@/store/modules/menu';
  import { transformI18n } from '@/hooks/useI18n';

  const router = useRouter();
  const userStore = useUserStore();
  const menuStore = useMenuStore();

  const mainModules = computed(() => {
    return userStore.menus.map((item) => ({
      key: String(item.meta?.moduleKey || item.name),
      title: transformI18n(item.meta?.title as string) || String(item.name),
      icon: String(item.meta?.icon || ''),
      routeName: String(item.name),
    }));
  });

  function isActive(mod: { key: string }) {
    return menuStore.activeModuleKey === mod.key;
  }

  function goModule(mod: { key: string; routeName: string }) {
    menuStore.setActiveModule(mod.key);
    const modRoute = userStore.menus.find((m) => m.meta?.moduleKey === mod.key);
    const firstChild = modRoute?.children?.[0];
    if (firstChild?.name) {
      router.push({ name: firstChild.name as string });
    }
  }
</script>

<template>
  <nav class="mac-main-nav" :aria-label="$t('components.layoutGlobal.mainNavAria')">
    <button
      v-for="mod in mainModules"
      :key="mod.key"
      type="button"
      class="mac-main-nav__item"
      :class="{ 'is-active': isActive(mod) }"
      @click="goModule(mod)"
    >
      <Icon v-if="mod.icon" :icon="mod.icon" :size="15" class="mac-main-nav__icon" />
      <span class="mac-main-nav__label">{{ mod.title }}</span>
    </button>
  </nav>
</template>
