<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-live-cate__toolbar">
      <div class="mac-flex-wrap">
        <a-button type="primary" data-testid="live-cate-add-btn" @click="openCreate">
          <template #icon><PlusOutlined /></template>
          {{ $t('views.common.add') }}
        </a-button>
        <a-button danger data-testid="live-cate-batch-del-btn" :disabled="!selectedKeys.length" @click="batchRemove">
          {{ $t('views.live.category.deleteCheck') }}
        </a-button>
      </div>
    </div>

    <a-table
      data-testid="live-cate-table"
      :columns="columns"
      :data-source="rows"
      :pagination="false"
      :row-selection="rowSelection"
      row-key="cate_id"
      size="small"
      :scroll="{ x: 800 }"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'cate_status'">
          <a-tag :color="Number(record.cate_status) === 1 ? 'green' : 'default'">
            {{ Number(record.cate_status) === 1 ? $t('views.common.enable') : $t('views.common.disable') }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small">
            <a @click="openEdit((record as LiveCateRow))">{{ $t('views.common.edit') }}</a>
            <a class="mac-live-cate__danger" @click="removeOne((record as LiveCateRow))">{{ $t('views.common.delete') }}</a>
          </a-space>
        </template>
      </template>
    </a-table>

    <a-drawer
      v-model:open="drawerOpen"
      :title="editModel.cate_id ? $t('views.live.category.editCategory') : $t('views.live.category.addCategory')"
      width="480"
      destroy-on-close
      @close="resetDrawer"
    >
      <a-form layout="vertical" :model="editModel" data-testid="live-cate-edit-form">
        <a-form-item :label="$t('views.common.name')" required>
          <a-input v-model:value="editModel.cate_name" data-testid="live-cate-name" />
        </a-form-item>
        <a-form-item :label="$t('views.live.category.k6d20e5')">
          <a-input v-model:value="editModel.cate_en" data-testid="live-cate-en" />
        </a-form-item>
        <a-form-item :label="$t('views.live.category.coverImage')">
          <MacImageUpload v-model="editModel.cate_pic" data-testid="live-cate-pic" />
        </a-form-item>
        <a-form-item :label="$t('views.common.sort')">
          <a-input-number v-model:value="editModel.cate_sort" :min="0" style="width: 140px" />
        </a-form-item>
        <a-form-item :label="$t('views.common.status')">
          <a-select v-model:value="editModel.cate_status" :options="liveStatusOptions" />
        </a-form-item>
      </a-form>
      <template #footer>
        <a-space>
          <a-button @click="drawerOpen = false">{{ $t('views.common.cancel') }}</a-button>
          <a-button type="primary" data-testid="live-cate-save-btn" :loading="saving" @click="submitDrawer">
            {{ $t('views.common.save') }}
          </a-button>
        </a-space>
      </template>
    </a-drawer>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { useRoute } from 'vue-router'
  import { Modal, message } from 'ant-design-vue'
  import { PlusOutlined } from '@ant-design/icons-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import MacImageUpload from '@/components/mac/MacImageUpload.vue'
  import {
    LIVE_STATUS_OPTIONS,
    deleteLiveCategories,
    fetchLiveCategoryInfo,
    fetchLiveCategoryList,
    saveLiveCategory,
    type LiveCateRow,
  } from '@/api/live'
  import { useI18n, transformI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  const liveStatusOptions = computed(() =>
    LIVE_STATUS_OPTIONS.map((o) => ({ ...o, label: o.value === 1 ? t('views.common.enable') : t('views.common.disable') })),
  )

  defineOptions({ name: 'LiveCategoryPage' })

  const route = useRoute()
  const loading = ref(false)
  const saving = ref(false)
  const rows = ref<LiveCateRow[]>([])
  const selectedKeys = ref<number[]>([])
  const drawerOpen = ref(false)

  const pageTitle = computed(
    () => transformI18n(route.meta?.title as string) || transformI18n('views.live.category.pageTitle'),
)

  const editModel = reactive({
    cate_id: 0,
    cate_name: '',
    cate_en: '',
    cate_pic: '',
    cate_sort: 0,
    cate_status: 1,
  })

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'cate_id', key: 'cate_id', width: 72 },
    { title: t('views.common.sort'), dataIndex: 'cate_sort', key: 'cate_sort', width: 80 },
    { title: t('views.common.name'), dataIndex: 'cate_name', key: 'cate_name' },
    { title: t('views.live.category.k6d20e5'), dataIndex: 'cate_en', key: 'cate_en', width: 120 },
    { title: t('views.common.status'), key: 'cate_status', width: 80 },
    { title: t('views.common.action'), key: 'action', width: 120 },
  ])

  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => Number(k))
    },
  }))

  async function load() {
    loading.value = true
    try {
      const data = await fetchLiveCategoryList()
      rows.value = data.list || []
      selectedKeys.value = []
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  function resetDrawer() {
    editModel.cate_id = 0
    editModel.cate_name = ''
    editModel.cate_en = ''
    editModel.cate_pic = ''
    editModel.cate_sort = 0
    editModel.cate_status = 1
  }

  function openCreate() {
    resetDrawer()
    drawerOpen.value = true
  }

  async function openEdit(record: LiveCateRow) {
    const data = await fetchLiveCategoryInfo(record.cate_id)
    const info = data.info || {}
    editModel.cate_id = Number(info.cate_id || record.cate_id)
    editModel.cate_name = String(info.cate_name || '')
    editModel.cate_en = String(info.cate_en || '')
    editModel.cate_pic = String(info.cate_pic || '')
    editModel.cate_sort = Number(info.cate_sort || 0)
    editModel.cate_status = Number(info.cate_status ?? 1)
    drawerOpen.value = true
  }

  async function submitDrawer() {
    if (!editModel.cate_name.trim()) {
      message.warning(t('views.live.category.pleaseFillCategoryName'))
      return
    }
    saving.value = true
    try {
      await saveLiveCategory({ ...editModel })
      message.success(t('views.common.saveSuccess'))
      drawerOpen.value = false
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  function removeOne(record: LiveCateRow) {
    Modal.confirm({
      title: t('views.live.category.ka52e2d'),
      content: t('views.live.category.deleteMovesChannels'),
      onOk: async () => {
        await deleteLiveCategories([record.cate_id])
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  function batchRemove() {
    Modal.confirm({
      title: t('views.live.category.confirmDeleteSelectedCategory', { n: selectedKeys.value.length }),
      content: t('views.live.category.deleteMovesChannels'),
      onOk: async () => {
        await deleteLiveCategories(selectedKeys.value)
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  onMounted(load)
</script>

<style scoped>
  .mac-live-cate__toolbar {
    margin-bottom: 16px;
  }

  .mac-live-cate__danger {
    color: #ff4d4f;
  }
</style>
