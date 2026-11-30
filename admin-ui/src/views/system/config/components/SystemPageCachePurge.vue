<template>
  <div class="mac-purge" data-testid="page-cache-purge">
    <header class="mac-purge__head">
      <h3 class="mac-purge__title">{{ $t('views.system.config.components.systemPageCachePurge.kb9127f') }}</h3>
      <p class="mac-purge__intro">{{ $t('views.system.config.components.systemPageCachePurge.kdfa073') }}</p>
    </header>
    <div class="mac-purge__row">
      <a-input
        v-model:value="tagsText"
        class="mac-purge__input"
        data-testid="page-cache-purge-tags"
        :placeholder="$t('views.system.config.components.systemPageCachePurge.kca1855')"
        :disabled="pending"
        @press-enter="purgeByTags"
      />
      <a-button data-testid="page-cache-purge-tags-btn" :loading="pending" @click="purgeByTags">{{ $t('views.system.config.components.systemPageCachePurge.k908573') }}</a-button>
      <a-button data-testid="page-cache-purge-all-btn" danger :loading="pending" @click="purgeAll">{{ $t('views.system.config.components.systemPageCachePurge.kf6202e') }}</a-button>
    </div>
    <div class="mac-purge__row">
      <a-button data-testid="cache-ping-btn" :loading="pinging" @click="ping">{{ $t('views.system.config.components.systemPageCachePurge.cachePing') }}</a-button>
      <span v-if="pingResult" class="mac-purge__intro" data-testid="cache-ping-result">{{ pingResult }}</span>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import { ref } from 'vue'
  import { message } from 'ant-design-vue'
  import { pingCache, purgePageCache } from '@/api/pageCache'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'SystemPageCachePurge' })

  const tagsText = ref('')
  const pending = ref(false)

  /** ：v10「测试缓存」，只 ping 已部署的 Valkey */
  const pinging = ref(false)
  const pingResult = ref('')
  async function ping() {
    pinging.value = true
    try {
      const r = await pingCache()
      pingResult.value = r.ok
        ? t('views.system.config.components.systemPageCachePurge.cachePingOk', { ms: r.latency_ms })
        : t('views.system.config.components.systemPageCachePurge.cachePingFail', { ms: r.latency_ms, reason: r.reason })
    } catch (e) {
      pingResult.value = e instanceof Error ? e.message : t('views.common.operateFailed')
    } finally {
      pinging.value = false
    }
  }

  function parseTags(): string[] | null {
    const tags = tagsText.value
      .split(/[,，\n;；\s]+/)
      .map((item) => item.trim())
      .filter(Boolean)
    if (!tags.length) {
      message.warning(t('views.system.config.components.systemPageCachePurge.k757c1e'))
      return null
    }
    return tags
  }

  async function run(body: { tags?: string[]; all?: boolean }) {
    pending.value = true
    try {
      const result = await purgePageCache(body)
      message.success(t('views.system.config.components.systemPageCachePurge.purgedCount', { count: result.purged }))
      if (result.mode === 'tags') tagsText.value = ''
    } catch (e) {
      message.error(e instanceof Error && e.message ? e.message : t('views.system.config.components.systemPageCachePurge.k77e716'))
    } finally {
      pending.value = false
    }
  }

  function purgeByTags() {
    const tags = parseTags()
    if (tags) void run({ tags })
  }

  function purgeAll() {
    void run({ all: true })
  }
</script>

<style lang="less" scoped>
  .mac-purge {
    margin-top: 20px;
    padding: 16px;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
    background: #f8fafc;
  }

  .mac-purge__title {
    margin: 0 0 4px;
    color: var(--mac-admin-ink, #1a2233);
    font-size: 15px;
    font-weight: 600;
    line-height: 1.4;
  }

  .mac-purge__intro {
    margin: 0 0 12px;
    color: var(--mac-admin-muted, #64748b);
    font-size: 12px;
    line-height: 1.55;
  }

  .mac-purge__row {
    display: flex;
    gap: 12px;
    align-items: center;
  }

  .mac-purge__input {
    max-width: 480px;
  }

  @media (max-width: 768px) {
    .mac-purge__row {
      flex-wrap: wrap;
    }
  }
</style>
