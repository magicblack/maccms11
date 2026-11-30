<template>
  <ProConfigProvider :theme="btnTheme">
    <component :is="h(Button, { ...$attrs, ...props, type: buttonType }, $slots)" />
  </ProConfigProvider>
</template>
<script lang="ts" setup>
  import { computed, h } from 'vue';
  import { Button } from 'ant-design-vue';
  import { buttonProps, buttonColorPrimary, aButtonTypes } from './button';
  // 显式引入：自动注册插件在本仓库不生效（见 App.vue 注释），靠标签名解析会把主题 provider 丢掉
  import ProConfigProvider from '@/components/basic/pro-config-provider/index.vue';
  import type { ButtonType, AButtonType } from './button';

  defineOptions({
    name: 'AButton',
  });

  const props = defineProps({
    ...buttonProps(),
    type: {
      type: String as PropType<ButtonType>,
    },
    // 自定义按钮颜色
    color: String,
  });

  const isCustomType = computed(() => Reflect.has(buttonColorPrimary, props.type!));

  const buttonType = computed<AButtonType>(() => {
    if (props.type && aButtonTypes.includes(props.type)) {
      return props.type as AButtonType;
    } else if (props.color || isCustomType.value) {
      return 'primary';
    }
    return 'default';
  });

  const btnTheme = computed(() => {
    const type = props.type!;
    if (props.color || isCustomType.value) {
      return {
        token: {
          colorPrimary: props.color || buttonColorPrimary[type],
        },
      };
    }
    return undefined;
  });
</script>
