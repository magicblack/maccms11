import { ref, unref } from 'vue';
import { defineStore } from 'pinia';
import type { RouteRecordRaw } from 'vue-router';
import { store } from '@/store';
import { clearV11Token, getV11Token } from '@/adapters/http';
import { loginApi, logoutApi } from '@/api/auth';
import type { MacLoginParams, MacUserInfo } from '@/api/types';
import { isLocaleType } from '@/locales/config';
import { useLocale } from '@/locales/useLocale';
import { resetRouter } from '@/router';
import { generateDynamicRoutes } from '@/router/helper/routeHelper';
import { macModulesToRoutes } from '@/adapters/mac/macMenuToRoutes';
import { applySpaRouteExtensions } from '@/adapters/mac/spaRouteExtensions';
import type { MacMenuModule } from '@/data/mac-menu.types';
import macMenuJson from '@/data/mac-menu.json';
import { useMenuStore } from '@/store/modules/menu';
import { useTabsViewStore } from '@/store/modules/tabsView';
import { fetchCurrentAdmin } from '@/api/admin';
import { filterMenusByAuth } from '@/adapters/mac/menuPerms';

/** Session 登录占位 token（真实鉴权靠 Cookie） */
const SESSION_TOKEN = 'mac-admin-session';

export const useUserStore = defineStore(
  'user',
  () => {
    // 启动时优先取 Bearer token（localStorage 的 mac-admin-v11-token）：
    // 只靠 pinia 持久化块会在「某次 401 清空 → 空值被持久化」后无法自愈，
    // 而 v11 的会话本来就是这个 token 说了算。
    const token = ref<string | undefined>(getV11Token() || undefined);
    const perms = ref<string[]>([]);
    const menus = ref<RouteRecordRaw[]>([]);
    const userInfo = ref<MacUserInfo>({});

    const sortMenus = (items: RouteRecordRaw[] = []) => {
      return items
        .filter((n) => {
          const flag = !n.meta?.hideInMenu;
          if (flag && n.children?.length) {
            n.children = sortMenus(n.children);
          }
          return flag;
        })
        .sort((a, b) => ~~Number(a.meta?.orderNo) - ~~Number(b.meta?.orderNo));
    };

    const clearLoginStatus = () => {
      token.value = '';
      perms.value = [];
      menus.value = [];
      userInfo.value = {};
      clearV11Token();
      resetRouter();
    };

    const setToken = (_token: string) => {
      token.value = _token;
    };

    const login = async (params: MacLoginParams) => {
      const profile = await loginApi(params);
      userInfo.value = profile;
      setToken(profile.token || getV11Token() || SESSION_TOKEN);
      // 界面语言跟随账号：后端值覆盖本地；未知值保持现状
      const { changeLocale, getLocale } = useLocale();
      if (isLocaleType(profile.lang) && profile.lang !== unref(getLocale)) {
        await changeLocale(profile.lang);
      }
      await afterLogin();
    };

    /** 登录后注册静态壳路由（后续由 MacCMS 菜单 JSON 扩展） */
    const afterLogin = async () => {
      await fetchPermsAndMenus();
    };

    const fetchPermsAndMenus = async () => {
      // ：侧栏按当前管理员权限隐藏（v10 `Index::index` 逐项 check_auth）；取不到身份时抛出，由路由守卫回登录页
      perms.value = (await fetchCurrentAdmin()).auth;
      // 菜单一律用静态 mac-menu.json（v10 的 index/menu 取菜单已随兼容层删除）
      const modules: MacMenuModule[] = macMenuJson as MacMenuModule[];
      const menuStore = useMenuStore();
      const tabsViewStore = useTabsViewStore();
      tabsViewStore.clearTabs();
      menuStore.setModules(modules);
      const dynamicRoutes = applySpaRouteExtensions(macModulesToRoutes(modules));
      const result = generateDynamicRoutes(dynamicRoutes);
      menus.value = filterMenusByAuth(sortMenus(result), perms.value);
    };

    const logout = async () => {
      try {
        await logoutApi();
      } finally {
        clearLoginStatus();
      }
    };

    return {
      token,
      perms,
      menus,
      userInfo,
      login,
      afterLogin,
      logout,
      clearLoginStatus,
      fetchPermsAndMenus,
    };
  },
  {
    persist: {
      // 原有的 `afterRestore` 钩子在 pinia-plugin-persistedstate v4 已改名为 `afterHydrate`，升级后一直没被调用；
      // 实际由登录接口（`api/auth.ts` 的 `setV11Token()`）写 localStorage，这里不再保留死钩子
      pick: ['token', 'userInfo'],
    },
  },
);

export function useUserStoreWithOut() {
  return useUserStore(store);
}
