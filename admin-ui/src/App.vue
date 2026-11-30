<template>
  <ProConfigProvider>
    <AntApp>
      <router-view #="{ Component }">
        <component :is="Component" />
      </router-view>
    </AntApp>
  </ProConfigProvider>
</template>

<script setup lang="ts">
  import { App as AntApp } from 'ant-design-vue';
  // 必须显式引入：`vite.config.ts` 里 unplugin-vue-components 排在 `vue()` 之后，
  // 自动注册不会注入 import，只靠 <ProConfigProvider> 的标签名解析会失败
  // （渲染成未知元素 → antd 主题 token 全部丢失，主色退回默认蓝）。
  import ProConfigProvider from '@/components/basic/pro-config-provider/index.vue';
</script>
