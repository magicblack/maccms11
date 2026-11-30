import { h } from 'vue';
import { useRouter, useRoute } from 'vue-router';
import { App, Modal, message } from 'ant-design-vue';
import { QuestionCircleOutlined } from '@ant-design/icons-vue';
import { useUserStore } from '@/store/modules/user';
import { useKeepAliveStore } from '@/store/modules/keepAlive';
import { LOGIN_NAME } from '@/router/constant';
import { useI18n } from '@/hooks/useI18n';

/** 退出登录确认：确保弹窗在跳转前销毁，避免 API 失败或路由切换后 Modal 残留 */
export function useLogoutConfirm() {
  const router = useRouter();
  const route = useRoute();
  const userStore = useUserStore();
  const keepAliveStore = useKeepAliveStore();
  const { modal } = App.useApp();
  const { t } = useI18n();

  function confirmLogout() {
    modal.confirm({
      title: t('components.configFields.logoutConfirmTitle'),
      icon: h(QuestionCircleOutlined),
      centered: true,
      async onOk() {
        try {
          await userStore.logout();
          keepAliveStore.clear();
          message.success(t('components.configFields.loggedOut'));
        } catch {
          message.warning(t('components.configFields.logoutPartialFailed'));
        } finally {
          Modal.destroyAll();
          await router.replace({
            name: LOGIN_NAME,
            query: { redirect: route.fullPath },
          });
        }
      },
    });
  }

  return { confirmLogout };
}
