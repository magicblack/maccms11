import './polyfill';
import { createApp } from 'vue';
import App from './App.vue';
import { setupRouter } from './router';
import { setupIcons } from './components/basic/icon';
import { setupStore } from '@/store';
import { setupI18n } from '@/locales';
import { setupAntd, setupAssets, setupGlobalMethods } from '@/plugins';
import { Modal } from 'ant-design-vue';
import { setV11UnauthorizedHandler } from '@/adapters/http';
import { withDeployPrefix } from '@/utils/deployPath';
import { installSubmitGuard } from '@/utils/submitGuard';
import { LOGIN_NAME } from '@/router/constant';
import { useUserStore } from '@/store/modules/user';
import router from '@/router';

const app = createApp(App);

/** 避免并发 401 重复清会话 / 重复跳转 */
let unauthorizedRedirecting = false;

function setupPlugins() {
  setupIcons();
  setupAntd(app);
  setupAssets();
  setupGlobalMethods(app);
  // 全局防连点：提交类按钮 300ms 内的第二次点击被拦下（见 utils/submitGuard.ts）
  installSubmitGuard();
}

async function enableMocking() {
  const enableInProd = import.meta.env.VITE_ENABLE_MOCK === 'true';
  if (!import.meta.env.DEV && !enableInProd) return;
  if (import.meta.env.VITE_ENABLE_MOCK !== 'true') return;
  const { worker } = await import('./mocks/browser');
  await worker.start({
    onUnhandledRequest: 'bypass',
    serviceWorker: {
      url: withDeployPrefix(`${import.meta.env.BASE_URL}mockServiceWorker.js`),
    },
  });
}

async function setupApp() {
  await enableMocking();

  setupStore(app);
  await setupI18n(app);
  await setupRouter(app);

  // 401：须同时清 Pinia token。只清 localStorage 时守卫仍认为已登录，
  // 访问 Login 会被 next({ path: '/mac/1/welcome' }) 踢回后台。
  setV11UnauthorizedHandler(() => {
    if (unauthorizedRedirecting) return;
    unauthorizedRedirecting = true;
    Modal.destroyAll();
    const userStore = useUserStore();
    const redirect =
      router.currentRoute.value.name !== LOGIN_NAME
        ? router.currentRoute.value.fullPath
        : undefined;
    userStore.clearLoginStatus();
    router
      .replace({
        name: LOGIN_NAME,
        query: redirect ? { redirect } : undefined,
      })
      .catch(() => undefined)
      .finally(() => {
        unauthorizedRedirecting = false;
      });
  });

  app.mount('#app');
}

setupPlugins();
setupApp();
