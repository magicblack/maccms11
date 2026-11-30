<template>
  <MacPageShell :title="$t('views.tag.tagManage')" :loading="loading" :show-footer="false">
    <div class="mac-flex-wrap" style="margin-bottom: 12px; gap: 8px">
      <a-input
        v-model:value="keyword"
        allow-clear
        :placeholder="$t('views.tag.searchTagName')"
        style="width: 220px"
        data-testid="tag-search-input"
        @press-enter="search"
      />
      <a-button type="primary" data-testid="tag-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
      <a-button type="primary" data-testid="tag-add-btn" @click="openCreate">
        <template #icon><PlusOutlined /></template>
        {{ $t('views.common.add') }}
      </a-button>
      <a-button danger data-testid="tag-batch-del-btn" :disabled="!selectedKeys.length" @click="batchRemove">
        {{ $t('views.tag.deleteCheck') }}
      </a-button>
    </div>

    <a-table
      data-testid="tag-table"
      :columns="columns"
      :data-source="displayRows"
      :pagination="pagination"
      :row-selection="rowSelection"
      row-key="tag_id"
      size="small"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'action'">
          <a-space size="small">
            <a @click="openEdit((record as TagRow))">{{ $t('views.common.edit') }}</a>
            <a class="mac-tag__danger" @click="removeOne((record as TagRow))">{{ $t('views.common.delete') }}</a>
          </a-space>
        </template>
      </template>
    </a-table>

    <a-drawer
      v-model:open="drawerOpen"
      :title="editModel.tag_id ? $t('views.tag.editTag') : $t('views.tag.addTag')"
      width="420"
      destroy-on-close
      @close="resetDrawer"
    >
      <a-form layout="vertical" :model="editModel" data-testid="tag-edit-form">
        <a-form-item :label="$t('views.tag.tagName')" required>
          <a-input v-model:value="editModel.tag_name" data-testid="tag-name" />
        </a-form-item>
      </a-form>
      <template #footer>
        <a-space>
          <a-button @click="drawerOpen = false">{{ $t('views.common.cancel') }}</a-button>
          <a-button type="primary" data-testid="tag-save-btn" :loading="saving" @click="submitDrawer">{{ $t('views.common.save') }}</a-button>
        </a-space>
      </template>
    </a-drawer>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { Modal, message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import { PlusOutlined } from '@ant-design/icons-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { deleteTags, fetchTagList, saveTag, type TagRow } from '@/api/tag'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'TagIndexPage' })

  const loading = ref(false)
  const saving = ref(false)
  const rows = ref<TagRow[]>([])
  const selectedKeys = ref<number[]>([])
  const drawerOpen = ref(false)
  const keyword = ref('')

  const editModel = reactive({ tag_id: 0, tag_name: '' })

  const pager = reactive({ page: 1, limit: 20, total: 0 })

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'tag_id', key: 'tag_id', width: 72 },
    { title: t('views.common.name'), dataIndex: 'tag_name', key: 'tag_name' },
    { title: 'Slug', dataIndex: 'tag_slug', key: 'tag_slug', width: 160 },
    { title: t('views.tag.k373f31'), dataIndex: 'tag_use_count', key: 'tag_use_count', width: 88 },
    { title: t('views.common.action'), key: 'action', width: 120 },
  ])

  const displayRows = computed(() => {
    const wd = keyword.value.trim().toLowerCase()
    if (!wd) return rows.value
    return rows.value.filter((row) => String(row.tag_name || '').toLowerCase().includes(wd))
  })

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.tag.total', { n }),
  }))

  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => Number(k))
    },
  }))

  async function load() {
    loading.value = true
    try {
      const data = await fetchTagList({ page: pager.page, limit: pager.limit })
      rows.value = data.list || []
      pager.total = data.total || 0
      selectedKeys.value = []
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  function search() {
    pager.page = 1
    load()
  }

  function onTableChange(pag: TablePaginationConfig) {
    pager.page = pag.current || 1
    pager.limit = pag.pageSize || 20
    load()
  }

  function resetDrawer() {
    Object.assign(editModel, { tag_id: 0, tag_name: '' })
  }

  function openCreate() {
    resetDrawer()
    drawerOpen.value = true
  }

  function openEdit(record: TagRow) {
    Object.assign(editModel, { tag_id: record.tag_id, tag_name: record.tag_name })
    drawerOpen.value = true
  }

  async function submitDrawer() {
    if (!String(editModel.tag_name || '').trim()) {
      message.warning(t('views.tag.pleaseFillTagName'))
      return
    }
    saving.value = true
    try {
      await saveTag({ ...editModel })
      message.success(t('views.common.saveSuccess'))
      drawerOpen.value = false
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  function removeOne(record: TagRow) {
    Modal.confirm({
      title: t('views.tag.confirmDeleteTag', { name: record.tag_name }),
      okType: 'danger',
      onOk: async () => {
        await deleteTags([record.tag_id])
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  function batchRemove() {
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    Modal.confirm({
      title: t('views.tag.confirmDeleteSelectedTag'),
      okType: 'danger',
      onOk: async () => {
        await deleteTags(ids)
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-tag__danger {
    color: #ff4d4f;
  }
</style>
