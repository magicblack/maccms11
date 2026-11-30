<template>
  <div class="mac-tabs-view tabs-view">
    <div class="mac-tabs-head">
      <a-tabs
        :active-key="activeKey"
        hide-add
        type="editable-card"
        class="mac-tabs-head__strip tabs"
        @change="changePage"
        @edit="editTabItem"
      >
        <a-tab-pane v-for="tabItem in tabsViewStore.getTabsList" :key="tabItem.fullPath">
          <template #tab>
            <TabsOperator
              :ref="(ins: TabsOperatorInstance) => (itemRefs[tabItem.fullPath] = ins)"
              :tab-item="tabItem"
            />
          </template>
        </a-tab-pane>
      </a-tabs>
      <div class="mac-tabs-toolbar">
        <button
          type="button"
          class="mac-tabs-tool"
          :title="$t('components.layoutGlobal.refreshCurrentPage')"
          :aria-label="$t('components.layoutGlobal.refreshCurrentPage')"
          @click="reloadCurrent"
        >
          <ReloadOutlined />
        </button>
        <TabsOperator :tab-item="route" :is-extra="true" />
      </div>
    </div>
    <div class="tabs-view-content" :style="{ overflow }">
      <router-view v-slot="{ Component }">
        <template v-if="Component">
          <Suspense>
            <Transition
              :name="transitionName"
              mode="out-in"
              appear
              @before-leave="overflow = 'hidden'"
              @after-leave="overflow = 'auto'"
            >
              <keep-alive :include="keepAliveComponents">
                <component :is="Component" :key="route.fullPath" />
              </keep-alive>
            </Transition>
            <template #fallback>{{ $t('components.layoutGlobal.loadingPage') }} </template>
          </Suspense>
        </template>
      </router-view>
    </div>
  </div>
</template>

<script setup lang="ts">
  import { computed, ref, unref } from 'vue';
  import { ReloadOutlined } from '@ant-design/icons-vue';
  import { useRoute, useRouter } from 'vue-router';
  import TabsOperator from './tabs-operator.vue';
  import { useTabsViewStore } from '@/store/modules/tabsView';
  import { useKeepAliveStore } from '@/store/modules/keepAlive';
  import { REDIRECT_NAME } from '@/router/constant';

  type TabsOperatorInstance = InstanceType<typeof TabsOperator>;

  const route = useRoute();
  const router = useRouter();
  const tabsViewStore = useTabsViewStore();
  const keepAliveStore = useKeepAliveStore();

  const itemRefs: Recordable<TabsOperatorInstance | null> = {};

  const overflow = ref('auto');
  const activeKey = computed(() => tabsViewStore.getCurrentTab?.fullPath);
  const keepAliveComponents = computed(() => keepAliveStore.list);
  const transitionName = computed(() => {
    const name = route.meta?.transitionName;
    if (name === false) {
      return '';
    }
    return name ?? 'fade-slide';
  });

  const editTabItem = (targetKey: string, action: string) => {
    if (action == 'remove') {
      itemRefs[targetKey]?.removeTab();
    }
  };

  const changePage = (key: string) => {
    Object.is(route.fullPath, key) || router.push(key);
  };

  function reloadCurrent() {
    router.replace({
      name: REDIRECT_NAME,
      params: {
        path: unref(route).fullPath,
      },
    });
  }
</script>

<style lang="less" scoped>
  /* 页面内边距由 mac-shell.css 的 .mac-tabs-view .tabs-view-content 统一提供 */
  .tabs-view-content {
    display: flex;
    flex-direction: column;
  }

  .tabs-view-content > * {
    flex: 1 1 auto;
    min-width: 0;
    min-height: 0;
  }

  .mac-tabs-view :deep(.tabs) {
    .ant-tabs-tabpane {
      display: none;
    }

    .ant-tabs-tab-remove {
      display: flex;
      margin: 0;
      padding: 0;
    }
  }
</style>
