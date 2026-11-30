<template>
  <div class="mac-logo">
    <img
      src="@/assets/images/logo-mac.png"
      alt="MacCMS"
      width="28"
      height="28"
      decoding="async"
    />
    <span v-show="!collapsed" class="mac-logo__title">
      {{ $t('components.layoutGlobal.logoTitle') }}
    </span>
  </div>
</template>

<script setup lang="ts">
  defineProps({
    collapsed: {
      type: Boolean,
      default: false,
    },
  });
</script>
