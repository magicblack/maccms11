<template>
  <div class="mac-annex-folder" data-testid="annex-folder">
    <div class="mac-annex-folder__bar">
      <a-breadcrumb data-testid="annex-folder-crumbs">
        <a-breadcrumb-item v-for="crumb in crumbs" :key="crumb.path">
          <a :data-testid="`annex-folder-crumb-${crumb.path || 'root'}`" @click="open(crumb.path)">{{ crumb.name }}</a>
        </a-breadcrumb-item>
      </a-breadcrumb>
      <span v-if="listing" class="mac-annex-folder__summary" data-testid="annex-folder-summary">
        {{
          $t('views.annex.folderSummary', {
            dirs: listing.stats.dir_count,
            files: listing.stats.file_count,
            size: formatSize(listing.stats.total_size),
          })
        }}
      </span>
    </div>

    <a-alert v-if="listing?.truncated" type="warning" show-icon :message="$t('views.annex.folderTruncated')" class="mac-annex-folder__tip" />

    <a-table
      data-testid="annex-folder-table"
      :columns="columns"
      :data-source="entries"
      :loading="loading"
      :pagination="false"
      row-key="path"
      size="small"
      :locale="{ emptyText: $t('views.annex.folderEmpty') }"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'name'">
          <a v-if="record.isDir" :data-testid="`annex-folder-dir-${record.name}`" @click="open(record.path)">
            <FolderOutlined /> {{ record.name }}
          </a>
          <a v-else :href="previewUrl(record.path)" target="_blank" rel="noopener noreferrer">
            <FileOutlined /> {{ record.name }}
          </a>
        </template>
        <template v-else-if="column.key === 'size'">{{ record.isDir ? '' : formatSize(record.size) }}</template>
        <template v-else-if="column.key === 'time'">{{ record.isDir ? '' : formatTime(record.modified_at) }}</template>
        <template v-else-if="column.key === 'action'">
          <a-tooltip v-if="!record.isDir && record.annex_id == null" :title="$t('views.annex.folderNotInLedger')">
            <span class="mac-annex-folder__muted">{{ $t('views.common.delete') }}</span>
          </a-tooltip>
          <a
            v-else-if="!record.isDir"
            class="mac-annex__danger"
            :data-testid="`annex-folder-del-${record.name}`"
            @click="$emit('remove-path', record.path)"
          >
            {{ $t('views.common.delete') }}
          </a>
        </template>
      </template>
    </a-table>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import { FileOutlined, FolderOutlined } from '@ant-design/icons-vue'
  import dayjs from 'dayjs'
  import { fetchAnnexFiles, type AnnexDirectoryListing } from '@/api/annex'
  import { formatSize, resolveUploadPreviewUrl } from '@/api/upload'
  import { useI18n } from '@/hooks/useI18n'

  /** ：照 v10 `Annex::file()` 逐层浏览上传目录（`upload/` v10 迁来、`uploads/` v11 上传） */
  defineOptions({ name: 'AnnexFolderView' })
  defineEmits<{ (e: 'remove-path', path: string): void }>()

  const { t } = useI18n()
  const loading = ref(false)
  const listing = ref<AnnexDirectoryListing | null>(null)

  type Entry = {
    isDir: boolean
    name: string
    path: string
    size?: number
    modified_at?: string | null
    annex_id?: number | null
  }

  const entries = computed<Entry[]>(() => {
    if (!listing.value) return []
    return [
      ...listing.value.dirs.map((d) => ({ isDir: true, name: d.name, path: d.path })),
      ...listing.value.files.map((f) => ({ isDir: false, ...f })),
    ]
  })

  const crumbs = computed(() => {
    const list = [{ name: t('views.annex.folderRoot'), path: '' }]
    const current = listing.value?.path ?? ''
    let acc = ''
    for (const segment of current.split('/').filter(Boolean)) {
      acc += `${segment}/`
      list.push({ name: segment, path: acc })
    }
    return list
  })

  const columns = computed(() => [
    { title: t('views.annex.fileName'), key: 'name' },
    { title: t('views.annex.size'), key: 'size', width: 120 },
    { title: t('views.annex.time'), key: 'time', width: 170 },
    { title: t('views.common.action'), key: 'action', width: 90 },
  ])

  function previewUrl(path: string) {
    return resolveUploadPreviewUrl(path)
  }

  function formatTime(value?: string | null) {
    if (!value) return '—'
    const d = dayjs(value)
    return d.isValid() ? d.format('YYYY-MM-DD HH:mm') : value
  }

  async function open(path: string) {
    loading.value = true
    try {
      listing.value = await fetchAnnexFiles(path)
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  /** 删除后由父组件调用，重新列当前目录 */
  function reload() {
    return open(listing.value?.path ?? '')
  }

  defineExpose({ reload })
  onMounted(() => open(''))
</script>

<style lang="less" scoped>
  .mac-annex-folder__bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 12px;
  }

  .mac-annex-folder__summary {
    color: var(--mac-text-secondary, #8c8c8c);
    font-size: 12px;
  }

  .mac-annex-folder__tip {
    margin-bottom: 12px;
  }

  .mac-annex-folder__muted {
    color: var(--mac-text-disabled, #bfbfbf);
    cursor: not-allowed;
  }
</style>
