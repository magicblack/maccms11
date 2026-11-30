import { computed, ref } from 'vue';
import { defineStore } from 'pinia';
import type { RouteRecordNormalized } from 'vue-router';
import type { MacMenuModule } from '@/data/mac-menu.types';
import macMenuJson from '@/data/mac-menu.json';
import { resolveModuleKeyFromRouteName } from '@/adapters/mac/macMenuToRoutes';
import { resolveQuickMenu, type QuickMenuEntry } from '@/adapters/mac/menuPerms';
import { fetchQuickmenuConfig } from '@/api/quickmenu';

export const useMenuStore = defineStore('mac-menu', () => {
  const modules = ref<MacMenuModule[]>(macMenuJson as MacMenuModule[]);
  const activeModuleKey = ref('1');
  /** ：快捷菜单（`quickmenu` 配置，显示在首页模块侧栏） */
  const quickMenu = ref<QuickMenuEntry[]>([]);

  const activeModule = computed(() =>
    modules.value.find((m) => m.id === activeModuleKey.value),
  );

  function setModules(list: MacMenuModule[]) {
    if (list.length) modules.value = list;
  }

  function setActiveModule(key: string) {
    if (modules.value.some((m) => m.id === key)) {
      activeModuleKey.value = key;
    }
  }

  function syncActiveModuleFromRoute(route: Pick<RouteRecordNormalized, 'name'> | null) {
    const key = resolveModuleKeyFromRouteName(modules.value, route?.name as string);
    if (key) activeModuleKey.value = key;
  }

  /** 读 `quickmenu` 配置；无该配置读取权限或请求失败时不显示快捷菜单 */
  async function loadQuickMenu() {
    try {
      const config = await fetchQuickmenuConfig();
      quickMenu.value = resolveQuickMenu(config?.items ?? [], modules.value);
    } catch {
      quickMenu.value = [];
    }
  }

  return {
    modules,
    quickMenu,
    loadQuickMenu,
    activeModuleKey,
    activeModule,
    setModules,
    setActiveModule,
    syncActiveModuleFromRoute,
  };
});
