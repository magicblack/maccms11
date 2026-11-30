<template>
  <MacPageShell :title="$t('views.system.bufferconfig.kaeb394')" :loading="loading" :saving="saving" wide @save="save" @reset="load">
    <a-alert
      type="warning"
      show-icon
      class="mac-sys-form__banner"
      :message="$t('views.system.bufferconfig.kf217a2')"
    />
    <a-form layout="vertical" class="mac-sys-form" data-testid="buffer-config-form">
      <a-form-item :label="$t('views.system.bufferconfig.k052861')">
        <a-select v-model:value="form.driver" style="width: 200px" :options="driverOptions" />
      </a-form-item>
      <a-form-item :label="$t('views.system.bufferconfig.kec484a')">
        <a-input-number v-model:value="form.interval" :min="1" style="width: 160px" />
      </a-form-item>
      <a-form-item :label="$t('views.system.bufferconfig.batchSize')">
        <a-input-number v-model:value="form.batch_size" :min="1" style="width: 160px" />
      </a-form-item>
      <a-form-item :label="$t('views.system.bufferconfig.k9a65ca')">
        <a-input-number v-model:value="form.backlog_multiplier" :min="1" style="width: 160px" />
      </a-form-item>
      <a-form-item :label="$t('views.system.bufferconfig.k454dbf')">
        <a-input-number v-model:value="form.chunk" :min="1" :max="5000" style="width: 160px" />
      </a-form-item>
      <a-form-item :label="$t('views.system.bufferconfig.k3d99d1')">
        <a-input-number v-model:value="form.max_rows" :min="1" style="width: 160px" />
      </a-form-item>
    </a-form>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, reactive, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { fetchBufferConfig, saveBufferConfig, type V11BufferConfig } from '@/api/bufferConfig'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'SystemBufferConfigPage' })

  const loading = ref(false)
  const saving = ref(false)
  const form = reactive<V11BufferConfig>({
    driver: 'valkey',
    interval: 60,
    batch_size: 500,
    backlog_multiplier: 4,
    chunk: 500,
    max_rows: 50000,
  })

  const driverOptions = computed(() => [
    { label: 'valkey', value: 'valkey' },
    { label: t('views.system.bufferconfig.k29adcf'), value: 'sync' },
  ])

  async function load() {
    loading.value = true
    try {
      Object.assign(form, await fetchBufferConfig())
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  async function save() {
    saving.value = true
    try {
      Object.assign(form, await saveBufferConfig({ ...form }))
      message.success(t('views.common.saveSuccess'))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  load()
</script>

<style lang="less" scoped>
  @import '@/styles/system-config-form.less';

  .mac-sys-form__banner {
    margin-bottom: 16px;
  }
</style>
