<!--
  推送批次面板：Web 推送配置的下钻视图，由配置页的按钮 + 抽屉打开（不占菜单项）。
-->
<template>
  <div class="mac-pushqueue">
    <div class="mac-pushqueue__toolbar">
      <a-button type="primary" data-testid="pushqueue-add-btn" @click="formOpen = true">
        {{ $t('components.panels.pushQueue.create') }}
      </a-button>
      <a-button :loading="loading" @click="load">{{ $t('components.panels.common.refresh') }}</a-button>
    </div>

    <a-table
      data-testid="pushqueue-table"
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      row-key="id"
      size="small"
      :scroll="{ x: 940 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'content'">
          <div class="mac-pushqueue__title">{{ record.title }}</div>
          <div class="mac-pushqueue__body">{{ record.body }}</div>
        </template>
        <template v-else-if="column.key === 'progress'">
          {{ $t('components.panels.pushQueue.progressStat', { sent: record.sent, failed: record.failed }) }}
          <span class="mac-pushqueue__muted">{{ $t('components.panels.pushQueue.cursor', { id: record.last_id }) }}</span>
        </template>
        <template v-else-if="column.key === 'status'">
          <a-tag :color="pushQueueStatusColor(record.status)">{{ statusLabel(record.status) }}</a-tag>
        </template>
        <template v-else-if="column.key === 'updated_at'">{{ formatTime(record.updated_at) }}</template>
      </template>
    </a-table>

    <a-modal
      v-model:open="formOpen"
      :title="$t('components.panels.pushQueue.create')"
      :ok-text="$t('components.panels.pushQueue.submitBtn')"
      :confirm-loading="saving"
      @ok="submit"
    >
      <a-form layout="vertical" data-testid="pushqueue-create-form">
        <a-form-item :label="$t('components.panels.pushQueue.titleLabel')" required>
          <a-input v-model:value="form.title" :maxlength="255" data-testid="pushqueue-title" />
        </a-form-item>
        <a-form-item :label="$t('components.panels.common.content')" required>
          <a-input v-model:value="form.body" :maxlength="255" data-testid="pushqueue-body" />
        </a-form-item>
        <a-form-item :label="$t('components.panels.pushQueue.urlLabel')">
          <a-input
            v-model:value="form.url"
            :placeholder="$t('components.panels.pushQueue.urlPlaceholder')"
            data-testid="pushqueue-url"
          />
        </a-form-item>
        <a-form-item :label="$t('components.panels.pushQueue.iconLabel')">
          <a-input
            v-model:value="form.icon"
            :placeholder="$t('components.panels.pushQueue.iconPlaceholder')"
            data-testid="pushqueue-icon"
          />
        </a-form-item>
      </a-form>
    </a-modal>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import {
    PUSH_QUEUE_STATUS_OPTIONS,
    createPushQueue,
    fetchPushQueueList,
    pushQueueStatusColor,
    type PushQueue,
  } from '@/api/webpushConfig'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'PushQueuePanel' })

  const { t } = useI18n()

  const STATUS_LABEL_KEYS: Record<string, string> = {
    0: 'components.panels.pushQueue.statusQueued',
    1: 'components.panels.pushQueue.statusRunning',
    2: 'components.panels.pushQueue.statusDone',
    '-1': 'components.panels.pushQueue.statusFailed',
  }
  const statusLabel = (v: number | string | undefined) => {
    const key = STATUS_LABEL_KEYS[String(v)]
    if (key) return t(key)
    return PUSH_QUEUE_STATUS_OPTIONS.find((o) => o.value === Number(v))?.label ?? String(v ?? '—')
  }

  const loading = ref(false)
  const saving = ref(false)
  const formOpen = ref(false)
  const rows = ref<PushQueue[]>([])
  const pager = reactive({ page: 1, limit: 20, total: 0 })
  const form = reactive({ title: '', body: '', url: '', icon: '' })

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 72 },
    { title: t('components.panels.common.content'), key: 'content' },
    { title: t('components.panels.pushQueue.colProgress'), key: 'progress', width: 220 },
    { title: t('components.panels.common.status'), key: 'status', width: 100 },
    { title: t('components.panels.pushQueue.colUpdatedAt'), key: 'updated_at', width: 150 },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (total) => t('components.panels.common.totalCount', { n: total }),
  }))

  function formatTime(raw: string | null | undefined) {
    return raw ? String(raw).slice(0, 16) : '—'
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchPushQueueList({ page: pager.page, limit: pager.limit })
      rows.value = data.list
      pager.total = data.total
      pager.page = data.page
      pager.limit = data.limit
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('components.panels.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  function onTableChange(pag: TablePaginationConfig) {
    pager.page = pag.current || 1
    pager.limit = pag.pageSize || 20
    load()
  }

  async function submit() {
    if (!form.title.trim() || !form.body.trim()) {
      message.warning(t('components.panels.pushQueue.formRequired'))
      return
    }
    saving.value = true
    try {
      await createPushQueue({ ...form })
      message.success(t('components.panels.pushQueue.submitted'))
      formOpen.value = false
      form.title = ''
      form.body = ''
      form.url = ''
      form.icon = ''
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('components.panels.common.submitFailed'))
    } finally {
      saving.value = false
    }
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-pushqueue__toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 12px;
  }

  .mac-pushqueue__title {
    font-weight: 600;
  }

  .mac-pushqueue__body {
    color: rgb(0 0 0 / 65%);
    font-size: 12px;
  }

  .mac-pushqueue__muted {
    color: rgb(0 0 0 / 45%);
  }
</style>
