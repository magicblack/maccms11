<template>
  <div class="mac-sitemap" data-testid="sitemap-panel">
    <SystemConfigFields :fields="SEO_SITEMAP_FIELDS" :config="config" @update="(k, v) => emit('update', k, v)" />

    <div class="mac-sitemap__bar">
      <h3 class="mac-sitemap__title">{{ $t('views.system.config.components.systemSitemapPanel.k0dec6e') }}</h3>
      <div class="mac-sitemap__actions">
        <a-button data-testid="sitemap-refresh" :loading="loading" @click="refresh">{{ $t('views.common.refresh') }}</a-button>
        <a-button data-testid="sitemap-build" type="primary" :loading="building" @click="build">{{ $t('views.system.config.components.systemSitemapPanel.nowGenerate') }}</a-button>
      </div>
    </div>
    <p class="mac-sitemap__intro">{{ $t('views.system.config.components.systemSitemapPanel.kf39eac') }}</p>
    <a-table
      :columns="columns"
      :data-source="items"
      :loading="loading"
      :pagination="false"
      row-key="domain"
      size="small"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'bind_type'">{{ bindTypeLabel((record as SitemapManifestEntry).bind_type) }}</template>
        <template v-else-if="column.key === 'generated'">
          <a-tag :color="(record as SitemapManifestEntry).generated ? 'green' : 'default'">
            {{ (record as SitemapManifestEntry).generated ? $t('views.system.config.components.systemSitemapPanel.generated') : $t('views.system.config.components.systemSitemapPanel.notGenerated') }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'generated_at'">{{ formatTime((record as SitemapManifestEntry).generated_at) }}</template>
        <template v-else-if="column.key === 'url_count'">{{ (record as SitemapManifestEntry).url_count }}</template>
        <template v-else-if="column.key === 'shard_count'">{{ (record as SitemapManifestEntry).shard_count }}</template>
      </template>
    </a-table>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import dayjs from 'dayjs'
  import SystemConfigFields from '@/components/mac/SystemConfigFields.vue'
  import { buildSitemap, fetchSitemapList } from '@/api/sitemap'
  import type { SitemapManifestEntry } from '@/api/sitemap'
  import { SEO_SITEMAP_FIELDS } from '@/composables/useConfigFieldHelpers'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'SystemSitemapPanel' })

  defineProps<{
    config: Record<string, unknown>
  }>()

  const emit = defineEmits<{
    update: [key: string, value: unknown]
  }>()

  const columns = computed(() => [
    { title: t('views.system.config.components.systemSitemapPanel.k190980'), dataIndex: 'domain', key: 'domain' },
    { title: t('views.system.config.components.systemSitemapPanel.k9fc68e'), key: 'bind_type', width: 110 },
    { title: t('views.common.status'), key: 'generated', width: 100 },
    { title: t('views.system.config.components.systemSitemapPanel.kafed3a'), key: 'generated_at', width: 180 },
    { title: t('views.system.config.components.systemSitemapPanel.k9123f5'), key: 'url_count', width: 90, align: 'right' as const },
    { title: t('views.system.config.components.systemSitemapPanel.kd42b5b'), key: 'shard_count', width: 90, align: 'right' as const },
  ])

  const BIND_TYPE_LABELS = computed<Record<string, string>>(() => ({
    site: t('views.system.config.components.systemSitemapPanel.k4d3e3b'),
    type: t('views.system.config.components.systemSitemapPanel.k16b98d'),
    topic: t('views.system.config.components.systemSitemapPanel.kb12131'),
  }))

  function bindTypeLabel(value: string): string {
    return BIND_TYPE_LABELS.value[value] || value
  }

  function formatTime(value: string | null): string {
    if (!value) return '—'
    const d = dayjs(value)
    return d.isValid() ? d.format('YYYY-MM-DD HH:mm:ss') : value
  }

  const items = ref<SitemapManifestEntry[]>([])
  const loading = ref(false)
  const building = ref(false)

  async function refresh() {
    loading.value = true
    try {
      items.value = await fetchSitemapList()
    } catch (e) {
      message.error(e instanceof Error && e.message ? e.message : t('views.system.config.components.systemSitemapPanel.kd721fd'))
    } finally {
      loading.value = false
    }
  }

  async function build() {
    building.value = true
    try {
      await buildSitemap()
      message.success(t('views.system.config.components.systemSitemapPanel.kdf59b3'))
    } catch (e) {
      message.error(e instanceof Error && e.message ? e.message : t('views.system.config.components.systemSitemapPanel.ke03c91'))
    } finally {
      building.value = false
    }
  }

  onMounted(refresh)
</script>

<style lang="less" scoped>
  .mac-sitemap {
    margin-top: 8px;
  }

  .mac-sitemap__bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-top: 20px;
  }

  .mac-sitemap__title {
    margin: 0;
    color: var(--mac-admin-ink, #1a2233);
    font-size: 15px;
    font-weight: 600;
    line-height: 1.4;
  }

  .mac-sitemap__actions {
    display: flex;
    gap: 12px;
  }

  .mac-sitemap__intro {
    margin: 4px 0 12px;
    color: var(--mac-admin-muted, #64748b);
    font-size: 12px;
    line-height: 1.55;
  }
</style>
