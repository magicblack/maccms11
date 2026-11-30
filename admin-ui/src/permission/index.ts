/**
 * example
 * path -> ./modules/user
 * <a-button v-if="$auth('user.add')">Button</a-button>
 * path -> ./modules/sys/user
 * <a-button v-if="$auth('sysUser.add')">Button</a-button>
 */

import type { App, Directive, DirectiveBinding } from 'vue';
import { useUserStore } from '@/store/modules/user';

/**
 * 验证权限
 * @param permCode 权限码（后端下发的任意字符串，如 `vod.update`；本地 permCode.ts 的类型清单只是开发期提示，不是全量）
 * @returns {boolean} true | false
 */
export const hasPermission = (permCode: string) => {
  const permissionList = useUserStore().perms;

  // ：超管的 `auth` 是通配符 `*`（同 `isMenuLeafVisible()` 的判定）；
  // 以前只做 `includes(permCode)`，通配符账号看不到依赖 `hasPermission()` 的按钮
  // （包括自动安装开关），站长就无法一键关闭。
  return permissionList.includes('*') || permissionList.includes(permCode);
};

const vAuth: Directive = {
  mounted(el: Element, binding: DirectiveBinding<any>) {
    const bindVal = binding.value;

    if (bindVal == undefined) return;

    if (!hasPermission(bindVal)) {
      el.remove();
    }
  },
};

export default {
  install(app: App) {
    app.config.globalProperties.$auth = hasPermission;
    app.directive('auth', vAuth);
  },
};
