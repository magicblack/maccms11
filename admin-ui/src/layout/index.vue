<template>
  <div v-if="pbFullscreen" class="mac-shell-pb-fullscreen">
    <TabsView />
    <AdminAssistantFab />
    <AdminLockScreen />
  </div>
  <div
    v-else
    class="mac-shell"
    :class="{
      'mac-shell--collapsed': collapsed && !isMobile,
      'mac-shell--mobile-open': mobileOpen,
    }"
  >
    <MacCommandPalette />
    <header class="mac-header">
      <div class="mac-header__logo">
        <button
          v-if="isMobile"
          type="button"
          class="mac-rail-toggle"
          :aria-label="$t('components.layoutGlobal.openMenuAria')"
          @click="mobileOpen = !mobileOpen"
        >
          <MenuUnfoldOutlined />
        </button>
        <Logo :collapsed="collapsed && !isMobile" />
      </div>
      <div class="mac-header__center">
        <MacMainNav />
      </div>
      <MacHeaderTools />
    </header>

    <button
      v-if="!isMobile"
      type="button"
      class="mac-rail-toggle"
      :aria-expanded="!collapsed"
      :aria-label="$t('components.layoutGlobal.collapseRailAria')"
      @click="collapsed = !collapsed"
    >
      <MenuFoldOutlined v-if="!collapsed" />
      <MenuUnfoldOutlined v-else />
    </button>

    <div
      v-if="isMobile && mobileOpen"
      class="mac-mobile-mask"
      aria-hidden="true"
      @click="mobileOpen = false"
    />

    <aside class="mac-side">
      <AsideMenu :collapsed="collapsed && !isMobile" theme="light" />
    </aside>

    <main class="mac-main">
      <TabsView />
    </main>

    <footer class="mac-footer">
      MacCMS Admin SPA · Vue
    </footer>

    <AdminAssistantFab />
    <AdminLockScreen />
  </div>
</template>

<script lang="ts" setup>
  import { ref, computed, onMounted, onUnmounted } from 'vue';
  import { useRoute } from 'vue-router';
  import { MenuFoldOutlined, MenuUnfoldOutlined } from '@ant-design/icons-vue';
  import Logo from './logo/index.vue';
  import { TabsView } from './tabs';
  import AsideMenu from './menu/menu.vue';
  import MacMainNav from './mac/MacMainNav.vue';
  import MacHeaderTools from './mac/MacHeaderTools.vue';
  import MacCommandPalette from '@/components/mac/MacCommandPalette.vue';
  import AdminAssistantFab from '@/components/mac/AdminAssistantFab.vue';
  import AdminLockScreen from '@/components/mac/AdminLockScreen.vue';
  import { adminHeartbeat } from '@/api/adminShell';

  /**
   * ：全局心跳（v10 后台框架页每 30 秒 checkcache），任何页面停留都保持登录；失败静默，401 由 http 层回登录页。
   *
   * 搭建器预览会同时载入大量前台资源；该页仍有保存等真实鉴权请求可续期，
   * 不再额外轮询 `/admin/auth/me`，避免无意义请求在资源队列中堆积。
   */
  const HEARTBEAT_MS = 30000;
  let heartbeatTimer: ReturnType<typeof setInterval> | undefined;

  const route = useRoute();
  const pbFullscreen = computed(() => route.matched.some((r) => r.meta?.pbFullscreen));

  const collapsed = ref(false);
  const mobileOpen = ref(false);
  const isMobile = ref(false);

  function updateMobile() {
    isMobile.value = window.innerWidth < 768;
    if (!isMobile.value) {
      mobileOpen.value = false;
    }
  }

  onMounted(() => {
    updateMobile();
    window.addEventListener('resize', updateMobile);
    heartbeatTimer = setInterval(() => {
      if (pbFullscreen.value) return;
      adminHeartbeat().catch(() => {});
    }, HEARTBEAT_MS);
  });

  onUnmounted(() => {
    window.removeEventListener('resize', updateMobile);
    if (heartbeatTimer) clearInterval(heartbeatTimer);
  });
</script>

<style scoped>
  .mac-shell-pb-fullscreen {
    height: 100vh;
    overflow: hidden;
    background: #1a1d23;
  }

  .mac-shell-pb-fullscreen :deep(.mac-tabs-view) {
    height: 100vh;
    display: flex;
    flex-direction: column;
  }

  .mac-shell-pb-fullscreen :deep(.mac-tabs-head) {
    display: none;
  }

  .mac-shell-pb-fullscreen :deep(.tabs-view-content) {
    flex: 1;
    min-height: 0;
    overflow: hidden;
    padding: 0 !important;
  }
</style>
