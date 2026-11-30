<script setup lang="ts">
  import { computed, onMounted, onUnmounted } from 'vue';
  import { useRouter } from 'vue-router';
  import { BellOutlined } from '@ant-design/icons-vue';
  import { Badge, Dropdown, Menu, message } from 'ant-design-vue';
  import { useUnreadStore } from '@/store/modules/unread';
  import { useMenuStore } from '@/store/modules/menu';
  import { macLeafPath } from '@/adapters/mac/macMenuToRoutes';
  import type { UnreadKind } from '@/api/adminUnread';
  import { useI18n } from '@/hooks/useI18n';

  /**
   * ：顶栏未读提醒（v10 `ea0234b3` 顶栏铃铛）。60 秒轮询 + 窗口聚焦立即刷新；接口失败静默（见 unread store）。
   * 点击某类跳到对应列表，列表加载成功后自己调「已读」（同 v10「打开列表即已读」）。
   */
  const POLL_MS = 60000;

  /** kind → 后台菜单叶子（controller/action）与跳转时带的查询；留言页按 type 区分普通留言 / 视频报错。 */
  const TARGETS: Record<UnreadKind, { controller: string; action: string; query?: Record<string, string> }> = {
    comment: { controller: 'comment', action: 'data' },
    gbook: { controller: 'gbook', action: 'data', query: { type: '1' } },
    report: { controller: 'gbook', action: 'data', query: { type: '2' } },
    playfail: { controller: 'vodplayfail', action: 'index' },
  };
  const ORDER: UnreadKind[] = ['comment', 'gbook', 'report', 'playfail'];

  const router = useRouter();
  const unreadStore = useUnreadStore();
  const menuStore = useMenuStore();
  const { t } = useI18n();

  const entries = computed(() =>
    ORDER.filter((kind) => unreadStore.counts[kind] !== undefined).map((kind) => ({
      kind,
      count: unreadStore.counts[kind] ?? 0,
      label: t(`components.layoutGlobal.unreadKind_${kind}`),
    })),
  );

  function popupToBody() {
    return document.body;
  }

  async function refresh() {
    const added = await unreadStore.refresh();
    if (added > 0) {
      message.info(t('components.layoutGlobal.unreadNew', { n: added }));
    }
  }

  /* SPA 路由挂在 /mac/{组 id}/ 下：组 id 从菜单里按 controller/action 查，不硬编码（同 useResourceCheckBatch） */
  function open(kind: UnreadKind) {
    const target = TARGETS[kind];
    for (const mod of menuStore.modules) {
      const leaf = mod.items.find((it) => it.controller === target.controller && it.action === target.action);
      if (leaf) {
        void router.push({ path: `/mac/${mod.id}/${macLeafPath(leaf)}`, query: target.query });
        return;
      }
    }
  }

  let timer: ReturnType<typeof setInterval> | undefined;
  onMounted(() => {
    void refresh();
    timer = setInterval(() => void refresh(), POLL_MS);
    window.addEventListener('focus', refresh);
  });
  onUnmounted(() => {
    if (timer) clearInterval(timer);
    window.removeEventListener('focus', refresh);
  });
</script>

<template>
  <Dropdown placement="bottomRight" :trigger="['click']" :get-popup-container="popupToBody">
    <button
      type="button"
      class="mac-tool-btn"
      data-testid="admin-unread-bell"
      :title="$t('components.layoutGlobal.unreadTitle')"
      :aria-label="$t('components.layoutGlobal.unreadTitle')"
    >
      <Badge :count="unreadStore.total" :overflow-count="99" size="small" data-testid="admin-unread-badge">
        <BellOutlined />
      </Badge>
    </button>
    <template #overlay>
      <Menu data-testid="admin-unread-menu">
        <Menu.Item disabled>{{ $t('components.layoutGlobal.unreadTitle') }}</Menu.Item>
        <Menu.Divider />
        <template v-if="unreadStore.total > 0">
          <Menu.Item
            v-for="item in entries"
            :key="item.kind"
            :data-testid="`admin-unread-${item.kind}`"
            @click="open(item.kind)"
          >
            <span class="mac-unread__row">
              <span>{{ item.label }}</span>
              <Badge :count="item.count" :overflow-count="99" :show-zero="true" :number-style="item.count ? undefined : { backgroundColor: '#d9d9d9' }" />
            </span>
          </Menu.Item>
        </template>
        <Menu.Item v-else key="empty" disabled data-testid="admin-unread-empty">
          {{ $t('components.layoutGlobal.unreadEmpty') }}
        </Menu.Item>
      </Menu>
    </template>
  </Dropdown>
</template>

<style scoped>
  .mac-unread__row {
    display: inline-flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    min-width: 160px;
  }
</style>
