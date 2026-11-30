<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <a-alert
      type="info"
      show-icon
      class="mac-template-ads__tip"
      :message="$t('views.template.ads.k2231d1')"
    />

    <div class="mac-flex-wrap mac-template-ads__toolbar">
      <a-select
        v-model:value="selectedDir"
        :placeholder="$t('views.template.ads.selectPackage')"
        style="min-width: 200px"
        :options="packageOptions"
        data-testid="template-ads-package-select"
        @change="load"
      />
      <a-tag data-testid="template-ads-dir">{{ $t('views.template.ads.adsDir') }}：asset/{{ adsDir }}</a-tag>
      <a-button
        type="primary"
        size="small"
        :disabled="!selectedDir"
        data-testid="template-ads-new-btn"
        @click="openCreate"
      >
        {{ $t('views.template.ads.newAd') }}
      </a-button>
    </div>

    <a-table
      data-testid="template-ads-table"
      :columns="columns"
      :data-source="rows"
      :pagination="false"
      row-key="name"
      size="small"
      :scroll="{ x: 1600 }"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'size'">
          {{ formatByteSize(record.size) }}
        </template>
        <template v-else-if="column.key === 'url'">
          <a-input :value="record.url || $t('views.template.ads.noUrl')" readonly size="small" />
        </template>
        <template v-else-if="column.key === 'call_code'">
          <a-input :value="record.call_code" readonly size="small" />
        </template>
        <template v-else-if="column.key === 'script'">
          <a-input :value="record.script" readonly size="small" data-testid="template-ads-v10-script" />
        </template>
        <template v-else-if="column.key === 'mtime'">
          {{ formatMtime(record.mtime) }}
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space>
            <a-button size="small" type="link" @click="copyCode(record.call_code)">
              {{ $t('views.template.ads.k224996') }}
            </a-button>
            <a-button size="small" type="link" @click="copyCode(record.script)">
              {{ $t('views.template.ads.copyV10') }}
            </a-button>
            <a-button size="small" type="link" @click="openEdit((record as AdsRow))">
              {{ $t('views.common.edit') }}
            </a-button>
            <a-button size="small" type="link" danger @click="confirmDelete((record as AdsRow))">
              {{ $t('views.common.delete') }}
            </a-button>
          </a-space>
        </template>
      </template>
    </a-table>

    <div v-if="selectedDir" class="mac-template-ads__footer">
      {{
        $t('views.template.ads.dirStats', {
          path: `asset/${adsDir}`,
          files: rows.length,
          size: formatByteSize(totalBytes),
        })
      }}
    </div>

    <a-drawer
      v-model:open="drawerOpen"
      :title="editIsCreate ? $t('views.template.ads.newAd') : $t('views.template.ads.editAd')"
      width="640"
      destroy-on-close
      data-testid="template-ads-drawer"
    >
      <a-form layout="vertical" :model="editModel">
        <a-form-item :label="$t('views.template.ads.adName')">
          <a-input
            v-model:value="editModel.name"
            :readonly="!editIsCreate"
            :placeholder="$t('views.template.ads.adNamePlaceholder')"
            data-testid="template-ads-name"
          />
        </a-form-item>
        <a-form-item :label="$t('views.template.index.content')">
          <a-textarea v-model:value="editModel.content" :rows="16" data-testid="template-ads-content" />
        </a-form-item>
      </a-form>
      <template #footer>
        <a-space>
          <a-button @click="drawerOpen = false">{{ $t('views.common.cancel') }}</a-button>
          <a-button type="primary" :loading="saving" data-testid="template-ads-save-btn" @click="submitEdit">
            {{ $t('views.common.save') }}
          </a-button>
        </a-space>
      </template>
    </a-drawer>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { Modal, message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { fetchTemplates } from '@/api/templateActive'
  import {
    ADS_NAME_PATTERN,
    adsCallCode,
    deleteTemplateAd,
    fetchTemplateAds,
    saveTemplateAd,
  } from '@/api/templateAds'
  import { fetchTemplateFile, formatByteSize, formatMtime } from '@/api/templateFiles'
  import type { TemplateAdsEntry } from '@/api/generated/models/templateAdsEntry'
  import { useI18n } from '@/hooks/useI18n'

  type AdsRow = TemplateAdsEntry & { call_code: string }

  const { t } = useI18n()

  defineOptions({ name: 'TemplateAdsPage' })

  const pageTitle = computed(() => t('views.template.ads.adsSlotManage'))
  const loading = ref(false)
  const saving = ref(false)
  const selectedDir = ref('')
  const packages = ref<{ name: string; is_active: boolean }[]>([])
  const rows = ref<AdsRow[]>([])
  const adsDir = ref('ads')
  const drawerOpen = ref(false)
  const editIsCreate = ref(true)
  const editModel = reactive({ name: '', content: '' })

  const packageOptions = computed(() =>
    packages.value.map((p) => ({ label: p.name, value: p.name })),
  )
  const totalBytes = computed(() => rows.value.reduce((s, r) => s + (r.size || 0), 0))

  const columns = computed(() => [
    { title: t('views.template.ads.fileName'), dataIndex: 'name', key: 'name', width: 140 },
    { title: t('views.template.ads.publicUrl'), key: 'url', width: 280 },
    { title: t('views.template.ads.size'), key: 'size', width: 100 },
    { title: t('views.template.ads.modifyTime'), key: 'mtime', width: 170 },
    { title: t('views.template.ads.v10Script'), key: 'script', width: 320 },
    { title: t('views.template.ads.k38c314'), key: 'call_code', width: 320 },
    { title: t('views.common.action'), key: 'action', width: 280 },
  ])

  async function loadPackages() {
    const items = await fetchTemplates()
    packages.value = items
    if (!selectedDir.value) {
      const active = items.find((i) => i.is_active)
      selectedDir.value = active?.name || items[0]?.name || ''
    }
  }

  async function load() {
    loading.value = true
    try {
      if (!packages.value.length) await loadPackages()
      if (!selectedDir.value) {
        rows.value = []
        return
      }
      const { items, adsDir: dir } = await fetchTemplateAds(selectedDir.value)
      adsDir.value = dir
      rows.value = items.map((item) => ({ ...item, call_code: adsCallCode(item) }))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.template.ads.loadFailed'))
      rows.value = []
    } finally {
      loading.value = false
    }
  }

  async function copyCode(text: string) {
    try {
      await navigator.clipboard.writeText(text)
      message.success(t('views.template.ads.alreadyCopy'))
    } catch {
      message.error(t('views.template.ads.copyFailed'))
    }
  }

  function openCreate() {
    if (!selectedDir.value) {
      message.warning(t('views.template.ads.pleaseSelectPackage'))
      return
    }
    editIsCreate.value = true
    editModel.name = ''
    editModel.content = ''
    drawerOpen.value = true
  }

  async function openEdit(record: AdsRow) {
    if (!selectedDir.value) return
    editIsCreate.value = false
    editModel.name = record.name
    loading.value = true
    try {
      const file = await fetchTemplateFile(selectedDir.value, record.path)
      editModel.content = file.content ?? ''
      drawerOpen.value = true
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  async function submitEdit() {
    if (!selectedDir.value) return
    const name = editModel.name.trim()
    if (!ADS_NAME_PATTERN.test(name)) {
      message.warning(t('views.template.ads.invalidName'))
      return
    }
    saving.value = true
    try {
      await saveTemplateAd(selectedDir.value, name, editModel.content)
      message.success(t('views.common.saveSuccess'))
      drawerOpen.value = false
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  function confirmDelete(record: AdsRow) {
    if (!selectedDir.value) return
    Modal.confirm({
      title: t('views.template.ads.confirmDelete'),
      okType: 'danger',
      onOk: async () => {
        try {
          await deleteTemplateAd(selectedDir.value, record.name)
          message.success(t('views.common.deleteSuccess'))
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.deleteFailed'))
        }
      },
    })
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-template-ads__tip {
    margin-bottom: 16px;
  }

  .mac-template-ads__toolbar {
    margin-bottom: 12px;
    gap: 8px;
    align-items: center;
  }

  .mac-template-ads__footer {
    margin-top: 12px;
    color: rgba(0, 0, 0, 0.55);
    font-size: 13px;
  }
</style>
