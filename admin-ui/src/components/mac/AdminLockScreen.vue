<!--
  后台锁屏遮罩：覆盖全部页面元素并拦截快捷键，刷新后仍锁，
  输入当前管理员密码由服务端校验后解除。
-->
<template>
  <div v-if="locked" class="mac-lock" data-testid="admin-lock-screen" @keydown.stop>
    <div class="mac-lock__card">
      <LockOutlined class="mac-lock__icon" />
      <div class="mac-lock__title">{{ $t('components.layoutGlobal.lockTitle') }}</div>
      <div class="mac-lock__user">{{ displayName }}</div>
      <a-input-password
        v-model:value="password"
        :placeholder="$t('components.layoutGlobal.lockPasswordPlaceholder')"
        autofocus
        data-testid="admin-lock-password"
        @press-enter="submit"
      />
      <a-alert v-if="errorText" type="error" :message="errorText" show-icon class="mac-lock__error" data-testid="admin-lock-error" />
      <a-button type="primary" block :loading="submitting" data-testid="admin-lock-unlock" @click="submit">
        {{ $t('components.layoutGlobal.unlock') }}
      </a-button>
      <a class="mac-lock__logout" data-testid="admin-lock-logout" @click="logout">{{ $t('components.layoutGlobal.logout') }}</a>
    </div>
  </div>
</template>

<script setup lang="ts">
  import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
  import { useRouter } from 'vue-router'
  import { LockOutlined } from '@ant-design/icons-vue'
  import { unlockAdmin } from '@/api/adminShell'
  import { useAdminLock } from '@/composables/useAdminLock'
  import { useUserStore } from '@/store/modules/user'
  import { useKeepAliveStore } from '@/store/modules/keepAlive'
  import { LOGIN_NAME } from '@/router/constant'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'AdminLockScreen' })

  const { t } = useI18n()
  const router = useRouter()
  const userStore = useUserStore()
  const keepAliveStore = useKeepAliveStore()
  const { locked, unlock } = useAdminLock()

  const password = ref('')
  const submitting = ref(false)
  const errorText = ref('')
  const displayName = computed(() => userStore.userInfo.admin_name || userStore.userInfo.username || 'Admin')

  async function submit() {
    if (!password.value || submitting.value) return
    submitting.value = true
    errorText.value = ''
    try {
      await unlockAdmin(password.value)
      password.value = ''
      unlock()
    } catch (e) {
      errorText.value = e instanceof Error ? e.message : t('components.layoutGlobal.unlockFailed')
    } finally {
      submitting.value = false
    }
  }

  async function logout() {
    unlock()
    try {
      await userStore.logout()
    } catch {
      /* 令牌可能已失效 */
    }
    keepAliveStore.clear()
    await router.replace({ name: LOGIN_NAME })
  }

  /* 锁定时拦截遮罩外的快捷键（如 ⌘K 全局搜索），遮罩内的输入不受影响 */
  function blockKeys(e: KeyboardEvent) {
    if (!locked.value) return
    const target = e.target as HTMLElement | null
    if (target?.closest('.mac-lock')) return
    e.preventDefault()
    e.stopPropagation()
  }

  onMounted(() => window.addEventListener('keydown', blockKeys, true))
  onBeforeUnmount(() => window.removeEventListener('keydown', blockKeys, true))
</script>

<style scoped lang="less">
  .mac-lock {
    position: fixed;
    inset: 0;
    z-index: 3000;
    display: flex;
    align-items: center;
    justify-content: center;
    background: rgba(15, 23, 42, 0.92);
    backdrop-filter: blur(6px);
  }

  .mac-lock__card {
    display: flex;
    flex-direction: column;
    gap: 12px;
    align-items: center;
    width: 320px;
    padding: 32px 28px;
    background: #fff;
    border-radius: 12px;
  }

  .mac-lock__icon {
    color: #40cc92;
    font-size: 36px;
  }

  .mac-lock__title {
    font-weight: 600;
    font-size: 18px;
  }

  .mac-lock__user {
    color: rgba(0, 0, 0, 0.45);
  }

  .mac-lock__error {
    width: 100%;
  }

  .mac-lock__logout {
    font-size: 12px;
  }
</style>
