<script setup lang="ts">
  import { computed, unref } from 'vue';
  import {
    DownOutlined,
    ReloadOutlined,
    CloseOutlined,
    VerticalRightOutlined,
    VerticalLeftOutlined,
    ColumnWidthOutlined,
    MinusOutlined,
  } from '@ant-design/icons-vue';
  import { useRoute, useRouter, type RouteLocationNormalizedLoaded } from 'vue-router';
  import { isFunction } from 'lodash-es';
  import { message, Dropdown, Menu } from 'ant-design-vue';
  import { REDIRECT_NAME } from '@/router/constant';
  import { TitleI18n } from '@/components/basic/title-i18n';
  import { isDevMode } from '@/constants/env';
  import { useTabsViewStore } from '@/store/modules/tabsView';
  import { useI18n } from '@/hooks/useI18n';

  defineOptions({
    name: 'TabOperator',
  });

  const { t } = useI18n();

  const props = defineProps({
    tabItem: {
      type: Object as PropType<RouteLocationNormalizedLoaded>,
      required: true,
    },
    isExtra: Boolean,
  });

  const route = useRoute();
  const router = useRouter();
  const tabsViewStore = useTabsViewStore();

  const activeKey = computed(() => tabsViewStore.getCurrentTab?.fullPath);
  const tabsList = computed(() => tabsViewStore.getTabsList);

  const isCurrentRoute = (target: RouteLocationNormalizedLoaded) => {
    return router.currentRoute.value.matched.some((item) => item.name === target.name);
  };

  const removeTab = () => {
    if (tabsList.value.length === 1) {
      return message.warning(t('components.layoutGlobal.lastTabCloseWarning'));
    }
    tabsViewStore.closeCurrentTab(props.tabItem);
  };

  const reloadPage = () => {
    router.replace({
      name: REDIRECT_NAME,
      params: {
        path: unref(route).fullPath,
      },
    });
  };

  const closeLeft = () => {
    tabsViewStore.closeLeftTabs(props.tabItem);
    if (!isCurrentRoute(props.tabItem)) {
      router.replace(props.tabItem.fullPath);
    }
  };

  const closeRight = () => {
    tabsViewStore.closeRightTabs(props.tabItem);
    if (!isCurrentRoute(props.tabItem)) {
      router.replace(props.tabItem.fullPath);
    }
  };

  const closeOther = () => {
    tabsViewStore.closeOtherTabs(props.tabItem);
    if (!isCurrentRoute(props.tabItem)) {
      router.replace(props.tabItem.fullPath);
    }
  };

  const closeAll = () => {
    tabsViewStore.closeAllTabs();
    router.replace('/');
  };

  const openPageFile = async () => {
    if (!isDevMode) {
      console.warn('仅在开发环境有效');
      return;
    }

    const routes = router.getRoutes();
    const target = routes.find((n) => n.name === props.tabItem.name);
    if (target) {
      const comp = target.components?.default;
      // @ts-ignore
      let __file = comp?.__file as string;
      if (isFunction(comp)) {
        try {
          // @ts-ignore
          const res = await comp();
          __file = res?.default?.__file;
        } catch (error) {
          console.log(error);
        }
      }
      if (__file) {
        const filePath = `/__open-in-editor?file=${__file}`;
        fetch(filePath);
      }
    }
  };

  function getPopupContainer() {
    return document.body;
  }

  defineExpose({
    removeTab,
  });
</script>

<template>
  <Dropdown
    :trigger="[isExtra ? 'click' : 'contextmenu']"
    :get-popup-container="getPopupContainer"
  >
    <button v-if="isExtra" type="button" class="mac-tabs-tool" :aria-label="$t('components.layoutGlobal.tabOpsAria')" @click.prevent>
      <DownOutlined />
    </button>
    <div v-else class="mac-tab-label">
      <TitleI18n :title="tabItem.meta?.title" />
    </div>
    <template #overlay>
      <Menu style="user-select: none">
        <Menu.Item key="1" :disabled="activeKey !== tabItem.fullPath" @click="reloadPage">
          <ReloadOutlined />
          {{ $t('layout.multipleTab.reload') }}
        </Menu.Item>
        <Menu.Item key="2" @click="removeTab">
          <CloseOutlined />
          {{ $t('layout.multipleTab.close') }}
        </Menu.Item>
        <Menu.Divider />
        <Menu.Item key="3" @click="closeLeft">
          <VerticalRightOutlined />
          {{ $t('layout.multipleTab.closeLeft') }}
        </Menu.Item>
        <Menu.Item key="4" @click="closeRight">
          <VerticalLeftOutlined />
          {{ $t('layout.multipleTab.closeRight') }}
        </Menu.Item>
        <Menu.Divider />
        <Menu.Item key="5" @click="closeOther">
          <ColumnWidthOutlined />
          {{ $t('layout.multipleTab.closeOther') }}
        </Menu.Item>
        <Menu.Item key="6" @click="closeAll">
          <MinusOutlined />
          {{ $t('layout.multipleTab.closeAll') }}
        </Menu.Item>
        <template v-if="isDevMode">
          <Menu.Divider />
          <Menu.Item key="7" @click="openPageFile">
            <ColumnWidthOutlined />
            {{ $t('components.layoutGlobal.openPageFile') }}
          </Menu.Item>
        </template>
      </Menu>
    </template>
  </Dropdown>
</template>
