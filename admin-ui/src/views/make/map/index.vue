<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false" data-testid="make-map-page">
    <a-card size="small" class="mac-make-map__card">
      <a-alert type="info" show-icon :message="$t('views.make.map.tip')" class="mac-make-map__tip" />

      <a-space class="mac-make-map__actions">
        <a-button type="primary" :loading="running" data-testid="make-map-run" @click="submit">
          {{ $t('views.make.map.generate') }}
        </a-button>
        <a-button :loading="loading" data-testid="make-map-refresh" @click="load">
          {{ $t('views.make.map.refresh') }}
        </a-button>
      </a-space>

      <a-table
        :columns="columns"
        :data-source="rows"
        :loading="loading"
        :pagination="false"
        row-key="domain"
        size="small"
        data-testid="make-map-table"
      >
        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'generated'">
            <a-tag :color="record.generated ? 'green' : 'default'">
              {{ record.generated ? $t('views.make.map.generated') : $t('views.make.map.notGenerated') }}
            </a-tag>
          </template>
          <template v-else-if="column.key === 'generated_at'">
            {{ record.generated_at || '—' }}
          </template>
        </template>
      </a-table>
    </a-card>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { buildSitemap, fetchSitemapList } from '@/api/sitemap'
  import type { SitemapManifestEntry } from '@/api/sitemap'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'MakeMapPage' })

  const pageTitle = computed(() => t('views.make.map.title'))
  const loading = ref(false)
  const running = ref(false)
  const rows = ref<SitemapManifestEntry[]>([])

  const columns = computed(() => [
    { title: t('views.make.map.columnDomain'), dataIndex: 'domain', key: 'domain' },
    { title: t('views.make.map.columnGenerated'), key: 'generated', width: 120 },
    { title: t('views.make.map.columnGeneratedAt'), key: 'generated_at', width: 190 },
    { title: t('views.make.map.columnUrlCount'), dataIndex: 'url_count', key: 'url_count', width: 110 },
    { title: t('views.make.map.columnShardCount'), dataIndex: 'shard_count', key: 'shard_count', width: 110 },
  ])

  async function load() {
    loading.value = true
    try {
      rows.value = await fetchSitemapList()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  /** 生成是入队异步的：提示"已提交"，结果靠刷新看（不暗示已完成）；失败也刷新一次，让用户看到当前状态 */
  async function submit() {
    running.value = true
    try {
      await buildSitemap()
      message.success(t('views.make.map.queued'))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.make.map.failed'))
    } finally {
      running.value = false
      await load()
    }
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-make-map__card {
    margin-bottom: 16px;
  }

  .mac-make-map__tip {
    margin-bottom: 16px;
  }

  .mac-make-map__actions {
    margin-bottom: 16px;
  }
</style>
