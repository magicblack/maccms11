<template>
  <div class="login-page">
    <div class="login-locale" data-testid="login-locale-picker">
      <LocalePicker />
    </div>
    <div v-if="bgImages.length" class="login-bg" aria-hidden="true">
      <img
        v-for="(img, idx) in bgImages"
        :key="img.url + idx"
        class="login-bg__img"
        :class="{ 'is-active': idx === bgIndex }"
        :src="img.url"
        alt=""
        loading="eager"
        decoding="async"
      />
      <div class="login-bg__scrim" />
    </div>
    <p v-if="activeCopyright" class="login-bg__copyright" data-testid="login-bg-copyright">
      {{ activeCopyright }}
    </p>

    <div class="login-box" :class="{ 'has-bg': bgImages.length > 0 }" data-testid="login-page">
    <div class="login-logo">
      <img src="@/assets/images/logo-mac.png" width="45" height="45" alt="MacCMS" decoding="async" />
      <h1 class="mb-0 ml-2 text-3xl font-bold">{{ $t('views.login.kef1990') }}</h1>
    </div>
    <a-form layout="horizontal" :model="loginFormModel" @submit.prevent="handleSubmit">
      <a-form-item>
        <a-input
          v-model:value="loginFormModel.admin_name"
          size="large"
          :placeholder="$t('views.login.adminAccount')"
        >
          <template #prefix>
            <Icon icon="ant-design:user-outlined" />
          </template>
        </a-input>
      </a-form-item>
      <a-form-item>
        <a-input
          v-model:value="loginFormModel.admin_pwd"
          size="large"
          type="password"
          :placeholder="$t('views.login.password')"
          autocomplete="current-password"
        >
          <template #prefix>
            <Icon icon="ant-design:lock-outlined" />
          </template>
        </a-input>
      </a-form-item>
      <a-form-item v-if="captchaVisible" class="login-form__captcha" data-testid="login-captcha-row">
        <a-input
          v-model:value="loginFormModel.captcha_code"
          size="large"
          :placeholder="$t('views.login.captchaPlaceholder')"
          :maxlength="8"
          data-testid="login-captcha-code"
        >
          <template #prefix>
            <Icon icon="ant-design:safety-outlined" />
          </template>
          <template #suffix>
            <img
              v-if="captchaImage"
              :src="captchaImage"
              class="login-captcha__img"
              data-testid="login-captcha-img"
              :title="$t('views.login.captchaRefresh')"
              @click="refreshCaptcha"
            />
            <a-spin v-else size="small" />
          </template>
        </a-input>
      </a-form-item>
      <a-form-item>
        <a-button type="primary" html-type="submit" size="large" :loading="loading" block>
          {{ $t('views.login.k402d19') }}
        </a-button>
      </a-form-item>
      <p v-if="mockHint" class="mock-hint">{{ mockHint }}</p>
    </a-form>
    </div>
  </div>
</template>

<script setup lang="ts">
  import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
  import { useRoute, useRouter } from 'vue-router';
  import { message, Modal } from 'ant-design-vue';
  import { Icon } from '@/components/basic/icon';
  import { useUserStore } from '@/store/modules/user'
  import { fetchAdminLoginPageBootstrap, fetchCaptcha } from '@/api/auth';
  import { to } from '@/utils/awaitTo';
  import { MOCK_ADMIN } from '@/mocks/data';
  import { useI18n } from '@/hooks/useI18n';
  import { LocalePicker } from '@/components/basic/locale-picker';
  import { fetchAdminLoginBg, LOGIN_BG_INTERVAL_MS } from '@/api/loginBg';
  import type { LoginBgImage } from '@/api/loginBg';

  const { t } = useI18n();

  /** 登录页背景：公开端点给什么显示什么（1 张=静态，多张=自动轮播） */
  const bgImages = ref<LoginBgImage[]>([]);
  const bgIndex = ref(0);
  const activeCopyright = computed(() => bgImages.value[bgIndex.value]?.copyright || '');
  let bgTimer: ReturnType<typeof setInterval> | null = null;

  onMounted(async () => {
    const [bgResult, pageBootstrap] = await Promise.allSettled([
      fetchAdminLoginBg(),
      fetchAdminLoginPageBootstrap(),
    ]);
    if (bgResult.status === 'fulfilled') {
      bgImages.value = bgResult.value;
    } else {
      bgImages.value = [];
    }
    if (bgImages.value.length > 1) {
      bgTimer = setInterval(() => {
        bgIndex.value = (bgIndex.value + 1) % bgImages.value.length;
      }, LOGIN_BG_INTERVAL_MS);
    }
    if (pageBootstrap.status === 'fulfilled' && pageBootstrap.value.captcha_required) {
      captchaVisible.value = true;
      await refreshCaptcha();
    }
  });

  onBeforeUnmount(() => {
    if (bgTimer) clearInterval(bgTimer);
  });

  /** 只在 Mock 模式提示演示账号；真实后端不显示任何账号信息 */
  const mockHint = computed(() =>
    import.meta.env.VITE_ENABLE_MOCK === 'true'
      ? t('views.login.mockHint', {
          account: MOCK_ADMIN.admin_name,
          password: MOCK_ADMIN.admin_pwd,
        })
      : '',
  );

  const route = useRoute();
  const router = useRouter();
  const userStore = useUserStore();

  const loading = ref(false);
  const loginFormModel = ref({
    admin_name: import.meta.env.VITE_ENABLE_MOCK === 'true' ? MOCK_ADMIN.admin_name : '',
    admin_pwd: import.meta.env.VITE_ENABLE_MOCK === 'true' ? MOCK_ADMIN.admin_pwd : '',
    captcha_code: '',
  });

  /**
   * 后台登录验证码（阶段 19C）：进入页时读 `GET /admin/auth/login-page` 的
   * `captcha_required`；若引导接口失败则仍可在首次 `captcha_invalid` 后露出。
   */
  const captchaVisible = ref(false);
  const captchaId = ref('');
  const captchaImage = ref('');

  const refreshCaptcha = async () => {
    try {
      const data = await fetchCaptcha();
      captchaId.value = data.captcha_id;
      captchaImage.value = data.image;
      loginFormModel.value.captcha_code = '';
    } catch {
      /* 拿不到验证码图时不阻塞登录：后端会说缺验证码，这里保持空图 */
    }
  };

  const handleSubmit = async () => {
    const { admin_name, admin_pwd } = loginFormModel.value;
    if (!admin_name.trim() || !admin_pwd.trim()) {
      return message.warning(t('views.login.kd118ef'));
    }
    if (captchaVisible.value && !loginFormModel.value.captcha_code.trim()) {
      return message.warning(t('views.login.captchaRequired'));
    }

    loading.value = true;
    message.loading(t('views.login.k04c8f7'), 0);

    const [err] = await to(
      userStore.login({
        admin_name,
        admin_pwd,
        captcha_id: captchaVisible.value ? captchaId.value : undefined,
        captcha_code: captchaVisible.value ? loginFormModel.value.captcha_code : undefined,
      }),
    );
    loading.value = false;
    message.destroy();

    if (err) {
      // 触发点：后端要求验证码（缺失或输错都是这个码）→ 显示验证码并换一张。
      // 只看错误码：message 已按管理员语言本地化，不能拿文案判断。
      const captchaIssue = (err as { error?: string }).error === 'captcha_invalid';
      if (captchaIssue) {
        if (!captchaVisible.value) {
          captchaVisible.value = true;
          message.warning(t('views.login.captchaRequired'));
        } else {
          message.warning(t('views.login.captchaInvalid'));
        }
        await refreshCaptcha();
        return;
      }
      Modal.error({
        title: t('views.login.kb6076a'),
        content: err.message,
      });
      return;
    }

    message.success(t('views.login.k71fa3b'));
    router.replace((route.query.redirect as string) || '/mac/1/welcome');
  };
</script>

<style lang="less" scoped>
  .login-captcha__img {
    display: block;
    width: auto;
    height: 28px;
    max-height: 28px;
    cursor: pointer;
    border-radius: 4px;
  }

  .login-page {
    position: relative;
    min-height: 100vh;
  }

  .login-locale {
    position: fixed;
    top: 16px;
    right: 16px;
    z-index: 3;
  }

  .login-locale :deep(.mac-tool-btn--locale) {
    color: rgba(255, 255, 255, 0.92);
    background: rgba(16, 24, 40, 0.45);
    border: 1px solid rgba(255, 255, 255, 0.18);
    border-radius: 999px;
  }

  .login-locale :deep(.mac-tool-btn--locale:hover) {
    color: #fff;
    background: rgba(16, 24, 40, 0.62);
  }

  .login-bg {
    position: fixed;
    inset: 0;
    z-index: 0;
    overflow: hidden;
  }

  .login-bg__img {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    object-fit: cover;
    opacity: 0;
    transition: opacity 600ms ease-out;
  }

  .login-bg__img.is-active {
    opacity: 1;
  }

  .login-bg__scrim {
    position: absolute;
    inset: 0;
    background: rgba(16, 24, 40, 0.4);
  }

  .login-bg__copyright {
    position: fixed;
    right: 14px;
    bottom: 10px;
    z-index: 2;
    margin: 0;
    color: rgba(255, 255, 255, 0.85);
    font-size: 12px;
  }

  @media (prefers-reduced-motion: reduce) {
    .login-bg__img {
      transition: none;
    }
  }

  .login-box {
    display: flex;
    flex-direction: column;
    align-items: center;
    width: 100vw;
    min-height: 100vh;
    padding: 120px 24px 48px;
    background: linear-gradient(160deg, #f0fdf7 0%, #f6fffb 45%, #ffffff 100%);

    &.has-bg {
      position: relative;
      z-index: 1;
      background: transparent;

      .login-logo h1 {
        color: #fff;
        text-shadow: 0 1px 3px rgba(0, 0, 0, 0.35);
      }

      :deep(.ant-form) {
        background: #fff;
        border-radius: 12px;
        box-shadow: 0 10px 30px rgba(16, 24, 40, 0.16);
      }
    }

    .login-logo {
      display: flex;
      align-items: center;
      margin-bottom: 32px;

      h1 {
        color: var(--mac-admin-text, #101828);
        letter-spacing: 0.02em;
      }
    }

    :deep(.ant-form) {
      width: min(400px, 100%);
      padding: 32px 28px 24px;

      .ant-col {
        width: 100%;
      }

      /* large 输入框统一 40px，验证码 suffix 内的图不撑高 */
      .ant-input-affix-wrapper-lg {
        height: 40px;
        min-height: 40px;
        padding-top: 0;
        padding-bottom: 0;
        align-items: center;
      }

      .login-form__captcha .ant-input-suffix {
        display: flex;
        align-items: center;
        height: 28px;
        margin-inline-start: 8px;
      }

      .ant-btn-primary {
        height: 44px;
        font-weight: 600;
      }
    }

    .mock-hint {
      margin: 12px 0 0;
      text-align: center;
      font-size: 12px;
      color: var(--mac-admin-text-muted, rgba(16, 24, 40, 0.45));
    }
  }
</style>
