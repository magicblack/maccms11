<script setup lang="ts">
  import { computed, reactive, ref } from 'vue';
  import { useRouter } from 'vue-router';
  import {
    ClearOutlined,
    HomeOutlined,
    KeyOutlined,
    LockOutlined,
    PoweroffOutlined,
  } from '@ant-design/icons-vue';
  import { Dropdown, Menu, Modal, message } from 'ant-design-vue';
  import { LocalePicker } from '@/components/basic/locale-picker';
  import { useUserStore } from '@/store/modules/user';
  import { useKeepAliveStore } from '@/store/modules/keepAlive';
  import { useCommandPalette } from '@/composables/useCommandPalette';
  import { useLogoutConfirm } from '@/composables/useLogoutConfirm';
  import { updateAdminPassword } from '@/api/auth';
  import { LOGIN_NAME } from '@/router/constant';
  import { useI18n } from '@/hooks/useI18n';
  import { withDeployPrefix } from '@/utils/deployPath';
  import { clearAdminCache } from '@/api/adminShell';
  import { useAdminLock } from '@/composables/useAdminLock';
  import MacUnreadBell from './MacUnreadBell.vue';

  const router = useRouter();
  const userStore = useUserStore();
  const keepAliveStore = useKeepAliveStore();
  const { t } = useI18n();
  const { open: openPalette } = useCommandPalette();
  const { confirmLogout: doLogout } = useLogoutConfirm();

  const displayName = computed(
    () => userStore.userInfo.admin_name || userStore.userInfo.username || 'Admin',
  );

  /* ：顶栏「清除缓存」「锁屏」（v10 `Index::clear`/`Index::unlocked`） */
  const { lock } = useAdminLock();
  const canClearCache = computed(() => userStore.perms.includes('*') || userStore.perms.includes('cache.clear'));
  function confirmClearCache() {
    Modal.confirm({
      title: t('components.layoutGlobal.clearCacheConfirm'),
      onOk: async () => {
        try {
          await clearAdminCache();
          message.success(t('components.layoutGlobal.clearCacheDone'));
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('components.layoutGlobal.clearCacheFailed'));
        }
      },
    });
  }

  const pwdOpen = ref(false);
  const pwdSaving = ref(false);
  const pwdForm = reactive({
    old_password: '',
    new_password: '',
    confirm_password: '',
  });

  function popupToBody() {
    return document.body;
  }

  function openChangePassword() {
    Object.assign(pwdForm, { old_password: '', new_password: '', confirm_password: '' });
    pwdOpen.value = true;
  }

  async function submitChangePassword() {
    const oldPwd = String(pwdForm.old_password || '');
    const next = String(pwdForm.new_password || '');
    const confirm = String(pwdForm.confirm_password || '');
    if (!oldPwd || !next) {
      message.warning(t('components.layoutGlobal.pwdFillOldNew'));
      return;
    }
    if (next !== confirm) {
      message.warning(t('components.layoutGlobal.pwdMismatch'));
      return;
    }
    if (next.length < 8 || next.length > 72 || !/[A-Za-z]/.test(next) || !/\d/.test(next)) {
      message.warning(t('components.layoutGlobal.pwdRuleMsg'));
      return;
    }
    pwdSaving.value = true;
    try {
      await updateAdminPassword(oldPwd, next);
      pwdOpen.value = false;
      message.success(t('components.layoutGlobal.pwdUpdatedRelogin'));
      try {
        await userStore.logout();
      } catch {
        /* token 可能已失效 */
      }
      keepAliveStore.clear();
      await router.replace({ name: LOGIN_NAME });
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('components.layoutGlobal.pwdChangeFailed'));
    } finally {
      pwdSaving.value = false;
    }
  }
</script>

<template>
  <div class="mac-header__tools">
    <button
      type="button"
      class="mac-tool-btn mac-tool-btn--search"
      data-testid="mac-global-search"
      :aria-label="$t('components.layoutGlobal.globalSearchAria')"
      @click="openPalette"
    >
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
        <circle cx="11" cy="11" r="7" />
        <path d="M20 20l-3-3" />
      </svg>
      <span class="mac-tool-btn__kbd">⌘K</span>
    </button>
    <LocalePicker />
    <a
      class="mac-tool-btn"
      :href="withDeployPrefix('/')"
      target="_blank"
      rel="noopener"
      :title="$t('components.layoutGlobal.frontendHome')"
      :aria-label="$t('components.layoutGlobal.frontendHome')"
    >
      <HomeOutlined />
    </a>
    <MacUnreadBell />
    <!-- ：原「⋮ 更多操作」与头像两个下拉内容重复（修改密码/退出登录各一份），合并成头像一个下拉，腾出位置放铃铛 -->
    <Dropdown placement="bottomRight" :trigger="['click']" :get-popup-container="popupToBody">
      <button type="button" class="mac-user-chip" :aria-label="displayName" data-testid="admin-user-chip">
        {{ displayName.slice(0, 1).toUpperCase() }}
      </button>
      <template #overlay>
        <Menu>
          <Menu.Item disabled>
            {{ displayName }}
          </Menu.Item>
          <Menu.Divider />
          <Menu.Item v-if="canClearCache" key="clear-cache" data-testid="admin-clear-cache" @click="confirmClearCache">
            <ClearOutlined />
            {{ $t('components.layoutGlobal.clearCache') }}
          </Menu.Item>
          <Menu.Item key="lock" data-testid="admin-lock" @click="lock">
            <LockOutlined />
            {{ $t('components.layoutGlobal.lockScreen') }}
          </Menu.Item>
          <Menu.Item key="password" data-testid="admin-change-password" @click="openChangePassword">
            <KeyOutlined />
            {{ $t('components.layoutGlobal.changePassword') }}
          </Menu.Item>
          <Menu.Divider />
          <Menu.Item key="logout" data-testid="admin-logout" @click="doLogout">
            <PoweroffOutlined />
            {{ $t('components.layoutGlobal.logout') }}
          </Menu.Item>
        </Menu>
      </template>
    </Dropdown>

    <Modal
      v-model:open="pwdOpen"
      :title="$t('components.layoutGlobal.changeAdminPwdTitle')"
      :ok-text="$t('components.layoutGlobal.confirmChange')"
      :confirm-loading="pwdSaving"
      destroy-on-close
      data-testid="admin-password-modal"
      @ok="submitChangePassword"
    >
      <a-form layout="vertical">
        <a-form-item :label="$t('components.layoutGlobal.oldPwd')" required>
          <a-input-password v-model:value="pwdForm.old_password" data-testid="admin-old-password" />
        </a-form-item>
        <a-form-item :label="$t('components.layoutGlobal.newPwd')" required>
          <a-input-password
            v-model:value="pwdForm.new_password"
            :placeholder="$t('components.layoutGlobal.pwdRulePlaceholder')"
            data-testid="admin-new-password"
          />
        </a-form-item>
        <a-form-item :label="$t('components.layoutGlobal.confirmNewPwd')" required>
          <a-input-password v-model:value="pwdForm.confirm_password" data-testid="admin-confirm-password" />
        </a-form-item>
      </a-form>
      <p class="mac-pwd-hint">{{ $t('components.layoutGlobal.pwdChangeHint') }}</p>
    </Modal>
  </div>
</template>

<style scoped>
  .mac-pwd-hint {
    margin: 0;
    color: rgba(0, 0, 0, 0.45);
    font-size: 12px;
  }
</style>
