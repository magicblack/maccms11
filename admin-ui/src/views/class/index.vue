<template>
  <MacPageShell :title="$t('views.class.kf92860')" :loading="loading" :show-footer="false">
    <div class="mac-flex-wrap" style="margin-bottom: 12px; gap: 8px">
      <a-select
        v-model:value="filters.mid"
        style="width: 160px"
        :options="CLASS_MID_OPTIONS"
        data-testid="class-filter-mid"
        @change="search"
      />
      <a-input
        v-model:value="keyword"
        allow-clear
        :placeholder="$t('views.class.searchName')"
        style="width: 220px"
        data-testid="class-search-input"
        @press-enter="search"
      />
      <a-button type="primary" data-testid="class-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
      <a-button type="primary" data-testid="class-add-btn" @click="openCreate">
        <template #icon><PlusOutlined /></template>
        {{ $t('views.common.add') }}
      </a-button>
      <a-button danger data-testid="class-batch-del-btn" :disabled="!selectedKeys.length" @click="batchRemove">
        {{ $t('views.class.deleteCheck') }}
      </a-button>
    </div>

    <a-table
      data-testid="class-table"
      :columns="columns"
      :data-source="displayRows"
      :pagination="pagination"
      :row-selection="rowSelection"
      row-key="class_id"
      size="small"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'class_mid'">
          {{ midLabel(record.class_mid) }}
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small">
            <a @click="openEdit((record as ClassRow))">{{ $t('views.common.edit') }}</a>
            <a class="mac-class__danger" @click="removeOne((record as ClassRow))">{{ $t('views.common.delete') }}</a>
          </a-space>
        </template>
      </template>
    </a-table>

    <a-drawer
      v-model:open="drawerOpen"
      :title="editModel.class_id ? $t('views.class.editClass') : $t('views.class.addClass')"
      width="420"
      destroy-on-close
      @close="resetDrawer"
    >
      <a-form layout="vertical" :model="editModel" data-testid="class-edit-form">
        <a-form-item :label="$t('views.class.k51ab2a')" required>
          <a-select
            v-model:value="editModel.class_mid"
            :options="CLASS_MID_OPTIONS.filter((o) => o.value !== 0)"
            data-testid="class-mid"
          />
        </a-form-item>
        <a-form-item :label="$t('views.common.name')" required>
          <a-input v-model:value="editModel.class_name" data-testid="class-name" />
        </a-form-item>
      </a-form>
      <template #footer>
        <a-space>
          <a-button @click="drawerOpen = false">{{ $t('views.common.cancel') }}</a-button>
          <a-button type="primary" data-testid="class-save-btn" :loading="saving" @click="submitDrawer">{{ $t('views.common.save') }}</a-button>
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
  import {
    CLASS_MID_OPTIONS,
    deleteClasses,
    fetchClassList,
    saveClass,
    type ClassRow,
  } from '@/api/class'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'ClassIndexPage' })

  const loading = ref(false)
  const saving = ref(false)
  const rows = ref<ClassRow[]>([])
  const selectedKeys = ref<number[]>([])
  const drawerOpen = ref(false)
  const keyword = ref('')

  const filters = reactive({ mid: 1 as number })
  const editModel = reactive({ class_id: 0, class_name: '', class_mid: 1 })

  const pager = reactive({ page: 1, limit: 20, total: 0 })

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'class_id', key: 'class_id', width: 72 },
    { title: t('views.common.name'), dataIndex: 'class_name', key: 'class_name' },
    { title: t('views.class.kfac54c'), key: 'class_mid', width: 100 },
    { title: t('views.class.k373f31'), dataIndex: 'class_use_count', key: 'class_use_count', width: 88 },
    { title: t('views.common.action'), key: 'action', width: 120 },
  ])

  function midLabel(mid: number | string) {
    return CLASS_MID_OPTIONS.find((o) => o.value === Number(mid))?.label || String(mid)
  }

  const displayRows = computed(() => {
    const wd = keyword.value.trim().toLowerCase()
    if (!wd) return rows.value
    return rows.value.filter((row) => String(row.class_name || '').toLowerCase().includes(wd))
  })

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.class.total', { n }),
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
      const data = await fetchClassList({
        page: pager.page,
        limit: pager.limit,
        mid: filters.mid,
      })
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
    Object.assign(editModel, { class_id: 0, class_name: '', class_mid: filters.mid || 1 })
  }

  function openCreate() {
    resetDrawer()
    drawerOpen.value = true
  }

  function openEdit(record: ClassRow) {
    Object.assign(editModel, {
      class_id: record.class_id,
      class_name: record.class_name,
      class_mid: Number(record.class_mid),
    })
    drawerOpen.value = true
  }

  async function submitDrawer() {
    if (!String(editModel.class_name || '').trim()) {
      message.warning(t('views.class.pleaseFillName'))
      return
    }
    saving.value = true
    try {
      await saveClass({ ...editModel })
      message.success(t('views.common.saveSuccess'))
      drawerOpen.value = false
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  function removeOne(record: ClassRow) {
    Modal.confirm({
      title: t('views.class.confirmDeleteClass', { name: record.class_name }),
      okType: 'danger',
      onOk: async () => {
        await deleteClasses([record.class_id])
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  function batchRemove() {
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    Modal.confirm({
      title: t('views.class.k987bf2'),
      okType: 'danger',
      onOk: async () => {
        await deleteClasses(ids)
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-class__danger {
    color: #ff4d4f;
  }
</style>
