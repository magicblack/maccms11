<template>
  <div class="mac-404">
    <div class="mac-404__card">
      <!-- 装饰插画：纯 SVG（不用位图/emoji） -->
      <svg
        class="mac-404__art"
        viewBox="0 0 240 140"
        aria-hidden="true"
        fill="none"
        xmlns="http://www.w3.org/2000/svg"
      >
        <rect x="1" y="1" width="238" height="138" rx="14" fill="#f2fbf7" stroke="#d6efe3" stroke-width="2" />
        <path
          d="M52 44h44l10 12h82a10 10 0 0 1 10 10v40a10 10 0 0 1-10 10H52a10 10 0 0 1-10-10V54a10 10 0 0 1 10-10Z"
          fill="#ffffff"
          stroke="#40cc92"
          stroke-width="3"
          stroke-linejoin="round"
        />
        <path d="M96 44v12H52" stroke="#40cc92" stroke-width="3" stroke-linejoin="round" />
        <circle cx="118" cy="86" r="20" stroke="#2db87d" stroke-width="3.5" />
        <path d="m133 101 14 14" stroke="#2db87d" stroke-width="3.5" stroke-linecap="round" />
        <path d="M110 86h16" stroke="#2db87d" stroke-width="3.5" stroke-linecap="round" />
      </svg>

      <p class="mac-404__code">404</p>
      <h1 class="mac-404__title">{{ $t('views.error.404.k509d3d') }}</h1>
      <p class="mac-404__desc">{{ $t('views.error.404.k93fa42') }}</p>
      <p v-if="currentPath" class="mac-404__path">
        <span class="mac-404__path-label">{{ $t('views.error.404.ke40772') }}</span>
        <code>{{ currentPath }}</code>
      </p>

      <div class="mac-404__actions">
        <a-button type="primary" size="large" data-testid="notfound-home-btn" @click="goHome">
          {{ $t('views.error.404.k5a1367') }}
        </a-button>
        <a-button size="large" data-testid="notfound-back-btn" @click="goBack">{{ $t('views.error.404.k27e0ca') }}</a-button>
      </div>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import { computed } from 'vue'
  import { useRoute, useRouter } from 'vue-router'

  defineOptions({ name: 'NotFound' })

  const route = useRoute()
  const router = useRouter()

  /** 回显出错的路径，便于直接看出是哪个地址写错了 */
  const currentPath = computed(() => String(route.fullPath || '').slice(0, 200))

  function goHome() {
    router.replace('/')
  }

  function goBack() {
    // 直接输地址进来时没有可回退的历史，退到首页避免点了没反应
    if (window.history.length > 1) router.back()
    else router.replace('/')
  }
</script>

<style lang="less" scoped>
  /* 撑满内容区，高度交给后台壳体的 flex 布局决定，不写死视口高度 */
  .mac-404 {
    display: flex;
    min-height: 0;
    box-sizing: border-box;
  }

  .mac-404__card {
    width: 100%;
    max-width: 520px;
    /* 用 auto margin 居中：窗口过矮时退化为 0，不会把卡片顶部裁掉 */
    margin: auto;
    padding: 40px 32px 32px;
    background: #fff;
    border: 1px solid #e8edf3;
    border-radius: 12px;
    box-shadow: 0 6px 24px rgb(15 43 32 / 6%);
    text-align: center;
  }

  .mac-404__art {
    display: block;
    width: 200px;
    height: 117px;
    margin: 0 auto 20px;
  }

  .mac-404__code {
    margin: 0;
    color: #40cc92;
    font-weight: 700;
    font-size: 40px;
    line-height: 1.1;
    letter-spacing: 2px;
  }

  .mac-404__title {
    margin: 8px 0 0;
    color: #1f2d3d;
    font-weight: 600;
    font-size: 20px;
    line-height: 1.5;
  }

  .mac-404__desc {
    margin: 8px 0 0;
    color: #5a6b7b;
    font-size: 14px;
    line-height: 1.6;
  }

  .mac-404__path {
    margin: 16px 0 0;
    padding: 8px 12px;
    background: #f6f8f7;
    border-radius: 6px;
    color: #5a6b7b;
    font-size: 12px;
    line-height: 1.6;
    word-break: break-all;
  }

  .mac-404__path-label {
    margin-right: 6px;
    color: #8a97a4;
  }

  .mac-404__actions {
    margin-top: 24px;
  }

  .mac-404__actions :deep(.ant-btn + .ant-btn) {
    margin-left: 12px;
  }

  @media (max-width: 480px) {
    .mac-404__card {
      padding: 28px 20px 24px;
    }

    .mac-404__art {
      width: 160px;
      height: 94px;
    }

    /* 窄屏竖排，避免两个按钮并排换行后错位 */
    .mac-404__actions :deep(.ant-btn) {
      display: block;
      width: 100%;
    }

    .mac-404__actions :deep(.ant-btn + .ant-btn) {
      margin-top: 12px;
      margin-left: 0;
    }
  }
</style>
