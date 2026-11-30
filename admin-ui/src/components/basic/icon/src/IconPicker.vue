<template>
  <a-form-item-rest>
    <a-popover
      v-model:open="visible"
      placement="bottomLeft"
      :overlay-inner-style="{ paddingTop: 0 }"
      trigger="click"
    >
      <template #title>
        <a-tabs
          v-model:activeKey="activeCateName"
          size="small"
          :tab-bar-style="{ marginBottom: '8px' }"
        >
          <a-tab-pane v-for="(_, cateName) in iconsMap" :key="cateName" :tab="cateLabel(cateName)" />
        </a-tabs>
        <a-input
          autofocus
          allow-clear
          :placeholder="$t('components.layoutGlobal.iconSearchFrom', { cate: cateLabel(activeCateName) })"
          @change="handleSearchChange"
        />
      </template>
      <template #content>
        <RecycleScroller
          class="select-box"
          :items="iconFilteredList"
          key-field="name"
          :item-size="38"
          :grid-items="9"
          :item-secondary-size="38"
        >
          <template #default="{ item }">
            <div
              :key="item.name"
              :title="item.name"
              :class="{ active: modelValue == item.name }"
              class="select-box-item"
              @click="selectIcon(item.name)"
            >
              <Icon :icon="item.name" class="text-[20px]" />
            </div>
          </template>
        </RecycleScroller>
      </template>

      <a-input v-bind="$attrs" v-model:value="modelValue" :placeholder="placeholder" allow-clear>
        <template v-if="modelValue" #prefix>
          <Icon :icon="modelValue" class="text-[20px]" />
        </template>
      </a-input>
    </a-popover>
  </a-form-item-rest>
</template>
<script lang="ts" setup>
  import { ref, computed, watch } from 'vue';
  import { Icon } from '@iconify/vue';
  import { RecycleScroller } from 'vue-virtual-scroller';
  import 'vue-virtual-scroller/dist/vue-virtual-scroller.css';
  import { useDebounceFn } from '@vueuse/core';
  import { loadFullIconCollections, type IconCollectionsMap } from './icons.data';
  import { iconPickerProps } from './props';
  import { useI18n } from '@/hooks/useI18n';

  defineOptions({
    inheritAttrs: false,
  });
  defineProps(iconPickerProps);

  const { t } = useI18n();

  const modelValue = defineModel<string>('value');

  /** 「全部」分类的内部 key，展示名走 i18n */
  const ALL_CATE_NAME = 'all';

  const visible = ref(false);
  const activeCateName = ref<string>(ALL_CATE_NAME);
  const keyword = ref('');
  const loadingFull = ref(false);
  const iconsMap = ref<Recordable<{ name: string }[]>>({
    [ALL_CATE_NAME]: [],
  });

  function buildIconsMap(icons: IconCollectionsMap) {
    return Object.entries(icons).reduce(
      (prev, [cateName, curr]) => {
        prev[cateName] = Object.keys(curr.icons).map((name) => ({ name: `${curr.prefix}:${name}` }));
        return prev;
      },
      {
        [ALL_CATE_NAME]: Object.values(icons).flatMap((item) =>
          Object.keys(item.icons).map((name) => ({ name: `${item.prefix}:${name}` })),
        ),
      } as Recordable<{ name: string }[]>,
    );
  }

  /** 打开选择器时再动态加载全量 ep + ant-design，入口不静态依赖全量 JSON */
  watch(visible, async (open) => {
    if (!open || loadingFull.value || iconsMap.value[ALL_CATE_NAME].length > 0) return;
    loadingFull.value = true;
    try {
      const icons = await loadFullIconCollections();
      iconsMap.value = buildIconsMap(icons);
    } finally {
      loadingFull.value = false;
    }
  });

  function cateLabel(cateName: string) {
    return cateName === ALL_CATE_NAME ? t('components.layoutGlobal.iconCateAll') : cateName;
  }

  const iconFilteredList = computed(() => {
    const list = iconsMap.value[activeCateName.value] ?? [];
    return list.filter((item) => item.name.includes(keyword.value));
  });

  const handleSearchChange = useDebounceFn((e: Event) => {
    keyword.value = (e.target as HTMLInputElement).value;
  }, 100);

  const selectIcon = (name: string) => {
    modelValue.value = name;
    visible.value = false;
  };
</script>

<style lang="less" scoped>
  .select-box {
    @apply h-300px min-w-350px;

    &-item {
      @apply flex m-2px p-6px;

      border: 1px solid #e5e7eb;

      &:hover,
      &.active {
        @apply border-blue-600;
      }
    }
  }
</style>
