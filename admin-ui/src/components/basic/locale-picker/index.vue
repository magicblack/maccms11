<template>
  <Dropdown placement="bottomRight" :get-popup-container="getPopupContainer">
    <button
      type="button"
      class="mac-tool-btn mac-tool-btn--locale"
      :aria-label="$t('components.layoutGlobal.switchLocaleAria')"
    >
      <SvgIcon name="locale" />
    </button>
    <template #overlay>
      <Menu v-model:selectedKeys="selectedKeys" @click="handleMenuClick">
        <Menu.Item v-for="item in localeList" :key="item.lang">
          <span>{{ item.icon }} {{ item.label }}</span>
        </Menu.Item>
      </Menu>
    </template>
  </Dropdown>
</template>
<script lang="ts" setup>
  import { ref, watchEffect, unref } from 'vue';
  import { Dropdown, Menu, message  } from 'ant-design-vue';
  import { useLocale } from '@/locales/useLocale';
  import { type LocaleType, localeList } from '@/locales/config';
  import { updateMyLang } from '@/api/auth';
  import { useUserStore } from '@/store/modules/user';
  import { useI18n } from '@/hooks/useI18n';
    import { SvgIcon } from '@/components/basic/icon';

  const props = defineProps({
    /**
     * Whether to display text
     */
    showText: { type: Boolean, default: true },
    /**
     * Whether to refresh the interface when changing
     */
    reload: { type: Boolean },
  });

  const selectedKeys = ref<string[]>([]);

  const { changeLocale, getLocale } = useLocale();
  const { t } = useI18n();

  watchEffect(() => {
    selectedKeys.value = [unref(getLocale)];
  });

  async function toggleLocale(lang: LocaleType | string) {
    await changeLocale(lang as LocaleType);
    selectedKeys.value = [lang as string];
    // 写回后端账号（契约：PUT /admin/admins/{id} 只改自己）；未登录（登录页）跳过
    const userStore = useUserStore();
    const adminId = userStore.userInfo?.admin_id;
    if (adminId) {
      try {
        await updateMyLang(adminId, lang as LocaleType);
      } catch {
        message.warning(t('component.locale.saveLangFailed'));
      }
    }
    props.reload && location.reload();
  }

  function handleMenuClick({ key }) {
    if (unref(getLocale) === key) {
      return;
    }
    toggleLocale(key as string);
  }

  function getPopupContainer() {
    return document.body;
  }
</script>
