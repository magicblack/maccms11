<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-seckill__toolbar">
      <div class="mac-flex-wrap">
        <a-select
          v-model:value="filters.status"
          allow-clear
          :placeholder="$t('views.common.status')"
          style="width: 120px"
          :options="SECKILL_STATUS_OPTIONS"
          data-testid="seckill-filter-status"
        />
        <a-input
          v-model:value="filters.wd"
          allow-clear
          :placeholder="$t('views.seckill.searchName')"
          style="width: 220px"
          data-testid="seckill-search-input"
          @press-enter="search"
        />
        <a-button type="primary" data-testid="seckill-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
        <a-button data-testid="seckill-reset-btn" @click="reset">{{ $t('views.common.reset') }}</a-button>
      </div>
      <div class="mac-flex-wrap">
        <a-button type="primary" data-testid="seckill-add-btn" @click="openCreate">{{ $t('views.seckill.kf99666') }}</a-button>
        <a-button :disabled="!selectedKeys.length" data-testid="seckill-batch-on-btn" @click="batchStatus(1)">{{ $t('views.seckill.batchOnline') }}</a-button>
        <a-button :disabled="!selectedKeys.length" data-testid="seckill-batch-off-btn" @click="batchStatus(0)">{{ $t('views.seckill.batchOffline') }}</a-button>
        <a-button danger :disabled="!selectedKeys.length" data-testid="seckill-batch-del-btn" @click="batchRemove">{{ $t('views.seckill.batchDelete') }}</a-button>
        <a-button :loading="loading" data-testid="seckill-refresh-btn" @click="load">{{ $t('views.common.refresh') }}</a-button>
      </div>
      <div class="mac-seckill__hint">
        {{ $t('views.seckill.k8e62e7') }}
      </div>
    </div>

    <a-table
      data-testid="seckill-table"
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :row-selection="rowSelection"
      row-key="id"
      size="small"
      :scroll="{ x: 1080 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'target'">
          {{ groupName(record.target_id) }} · {{ seckillLongLabel(record.target_long) }}
        </template>
        <template v-else-if="column.key === 'price'">
          <span class="mac-seckill__price">{{ record.price_points }}</span>
          <span class="mac-seckill__muted"> {{ $t('views.seckill.originPriceSuffix', { n: record.origin_points }) }}</span>
        </template>
        <template v-else-if="column.key === 'stock'">{{ record.sold }}/{{ record.total }}</template>
        <template v-else-if="column.key === 'per_user'">{{ record.per_user }} {{ $t('views.seckill.k2a5da6') }}</template>
        <template v-else-if="column.key === 'period'">{{ periodLabel(record) }}</template>
        <template v-else-if="column.key === 'status'">
          <a-tooltip :title="$t('views.seckill.toggleStatusTip')">
            <a-tag
              :color="Number(record.status) === 1 ? 'green' : 'default'"
              class="mac-seckill__status"
              data-testid="seckill-status-tag"
              @click="toggleStatus(record)"
            >
              {{ Number(record.status) === 1 ? $t('views.common.enable') : $t('views.seckill.stopped') }}
            </a-tag>
          </a-tooltip>
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small" wrap>
            <a data-testid="seckill-edit-link" @click="openEdit(record)">{{ $t('views.common.edit') }}</a>
            <a class="mac-seckill__danger" data-testid="seckill-del-link" @click="removeOne(record)">{{ $t('views.common.delete') }}</a>
          </a-space>
        </template>
      </template>
    </a-table>

    <a-drawer
      v-model:open="formOpen"
      :title="editId ? $t('views.seckill.editSeckill', { id: editId }) : $t('views.seckill.kf99666')"
      width="560"
      destroy-on-close
    >
      <a-form layout="vertical" data-testid="seckill-edit-form">
        <a-form-item :label="$t('views.common.name')" required>
          <a-input v-model:value="form.name" :maxlength="100" data-testid="seckill-name" />
        </a-form-item>
        <a-form-item :label="$t('views.seckill.kb3d4ff')" required>
          <a-select
            v-model:value="form.target_id"
            :options="groupOptions"
            style="width: 100%"
            :placeholder="$t('views.seckill.k11c17e')"
            data-testid="seckill-target"
          />
        </a-form-item>
        <a-form-item :label="$t('views.seckill.k047932')" required>
          <a-radio-group
            v-model:value="form.target_long"
            :options="SECKILL_LONG_OPTIONS"
            data-testid="seckill-long"
          />
        </a-form-item>
        <a-form-item :label="$t('views.seckill.ka8cb7b')" required>
          <a-input v-model:value="form.origin_points" style="width: 200px" data-testid="seckill-origin" />
        </a-form-item>
        <a-form-item :label="$t('views.seckill.k78a542')" required>
          <a-input
            v-model:value="form.price_points"
            style="width: 200px"
            :placeholder="$t('views.seckill.k3894e6')"
            data-testid="seckill-price"
          />
        </a-form-item>
        <a-form-item :label="$t('views.seckill.k71f64f')" required>
          <a-input v-model:value="form.total" style="width: 200px" data-testid="seckill-total" />
        </a-form-item>
        <a-form-item :label="$t('views.seckill.k343488')">
          <span data-testid="seckill-per-user">1</span>
        </a-form-item>
        <a-form-item :label="$t('views.seckill.startTime')" :extra="$t('views.seckill.timeOptionalTip')">
          <div data-testid="seckill-start">
            <a-date-picker
              v-model:value="form.start_at"
              allow-clear
              show-time
              value-format="YYYY-MM-DD HH:mm:ss"
              format="YYYY-MM-DD HH:mm"
              style="width: 100%"
            />
          </div>
        </a-form-item>
        <a-form-item :label="$t('views.seckill.endTime')" :extra="$t('views.seckill.timeOptionalTip')">
          <div data-testid="seckill-end">
            <a-date-picker
              v-model:value="form.end_at"
              allow-clear
              show-time
              value-format="YYYY-MM-DD HH:mm:ss"
              format="YYYY-MM-DD HH:mm"
              style="width: 100%"
            />
          </div>
        </a-form-item>
        <a-form-item :label="$t('views.common.status')">
          <a-radio-group v-model:value="form.status" :options="SECKILL_STATUS_OPTIONS" data-testid="seckill-status" />
        </a-form-item>
      </a-form>
      <template #footer>
        <a-space>
          <a-button @click="formOpen = false">{{ $t('views.common.cancel') }}</a-button>
          <a-button type="primary" :loading="saving" data-testid="seckill-save-btn" @click="submit">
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
  import type { TablePaginationConfig } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { fetchAllUserGroups, type UserGroup } from '@/api/group'
  import {
    SECKILL_LONG_OPTIONS,
    SECKILL_STATUS_OPTIONS,
    createSeckill,
    deleteSeckill,
    deleteSeckills,
    fetchSeckillList,
    setSeckillStatus,
    seckillLongLabel,
    seckillToForm,
    updateSeckill,
    type Seckill,
    type SeckillForm,
  } from '@/api/seckill'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'SeckillIndexPage' })

  const pageTitle = computed(() => t('views.seckill.k55c758'))
  const loading = ref(false)
  const saving = ref(false)
  const formOpen = ref(false)
  const editId = ref<number | null>(null)
  const rows = ref<Seckill[]>([])
  const selectedKeys = ref<number[]>([])
  const groups = ref<UserGroup[]>([])
  const pager = reactive({ page: 1, limit: 20, total: 0 })

  /** 列表筛选（值均为字符串，空值/未选不下发；status 枚举口径见 api 层） */
  const filters = reactive({
    status: undefined as string | undefined,
    wd: '',
  })

  const form = reactive<SeckillForm>({
    name: '',
    target_id: '',
    target_long: 'month',
    origin_points: '',
    price_points: '',
    total: '',
    start_at: '',
    end_at: '',
    status: '1',
  })

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 72 },
    { title: t('views.common.name'), dataIndex: 'name', key: 'name', width: 180 },
    { title: t('views.seckill.k73e825'), key: 'target', width: 190 },
    { title: t('views.seckill.kf85676'), key: 'price', width: 150 },
    { title: t('views.seckill.k046714'), key: 'stock', width: 110 },
    { title: t('views.seckill.k343488'), key: 'per_user', width: 96 },
    { title: t('views.seckill.k26f34f'), key: 'period', width: 240 },
    { title: t('views.common.status'), key: 'status', width: 84 },
    { title: t('views.common.action'), key: 'action', width: 120, fixed: 'right' as const },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.seckill.total', { n }),
  }))

  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => Number(k))
    },
  }))

  const groupOptions = computed(() =>
    groups.value.filter((g) => Number(g.id) > 2).map((g) => ({ label: g.name, value: String(g.id) })),
  )

  function groupName(id: number | string | undefined) {
    const hit = groups.value.find((g) => String(g.id) === String(id))
    return hit ? hit.name : t('views.seckill.groupName', { id: id ?? '—' })
  }

  function periodLabel(row: Record<string, unknown>) {
    // 起止为空 = 不限（v10 `seckill_start_time=0`）
    const start = row.start_at ? String(row.start_at).slice(0, 16) : t('views.seckill.unlimited')
    const end = row.end_at ? String(row.end_at).slice(0, 16) : t('views.seckill.unlimited')
    return `${start} ~ ${end}`
  }

  async function loadGroups() {
    try {
      groups.value = await fetchAllUserGroups()
    } catch {
      groups.value = []
    }
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchSeckillList({
        page: pager.page,
        limit: pager.limit,
        status: filters.status,
        wd: filters.wd,
      })
      rows.value = data.list
      pager.total = data.total
      pager.page = data.page
      pager.limit = data.limit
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

  /** 清空筛选控件（清空后 `search()` 会以空参数重新拉列表） */
  function reset() {
    filters.status = undefined
    filters.wd = ''
    search()
  }

  function onTableChange(pag: TablePaginationConfig) {
    pager.page = pag.current || 1
    pager.limit = pag.pageSize || 20
    load()
  }

  function openCreate() {
    editId.value = null
    Object.assign(form, seckillToForm({}))
    formOpen.value = true
  }

  function openEdit(record: Record<string, unknown>) {
    const row = record as unknown as Seckill
    editId.value = row.id
    Object.assign(form, seckillToForm(row))
    formOpen.value = true
  }

  function validate(): string {
    if (!form.name.trim()) return t('views.seckill.pleaseFillName')
    if (!form.target_id) return t('views.seckill.k188e1c')
    const origin = Number(form.origin_points)
    const price = Number(form.price_points)
    if (!Number.isInteger(origin) || origin < 1) return t('views.seckill.k44cdb7')
    if (!Number.isInteger(price) || price < 1) return t('views.seckill.k3da3ca')
    const total = Number(form.total)
    if (!Number.isInteger(total) || total < 1) return t('views.seckill.k7118f9')
    return ''
  }

  async function submit() {
    const invalid = validate()
    if (invalid) {
      message.warning(invalid)
      return
    }
    saving.value = true
    try {
      if (editId.value) await updateSeckill(editId.value, { ...form })
      else await createSeckill({ ...form })
      message.success(t('views.common.saveSuccess'))
      formOpen.value = false
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  /** 点状态徽章切换上下架（v10 列表点状态一键切换） */
  async function toggleStatus(record: Record<string, unknown>) {
    const next = Number(record.status) === 1 ? 0 : 1
    try {
      await setSeckillStatus([Number(record.id)], next)
      message.success(t('views.common.saveSuccess'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    }
  }

  async function batchStatus(status: 0 | 1) {
    const ids = [...selectedKeys.value]
    if (!ids.length) {
      message.warning(t('views.seckill.selectFirst'))
      return
    }
    try {
      const changed = await setSeckillStatus(ids, status)
      message.success(t('views.seckill.batchStatusDone', { n: changed }))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    }
  }

  function batchRemove() {
    const ids = [...selectedKeys.value]
    if (!ids.length) {
      message.warning(t('views.seckill.selectFirst'))
      return
    }
    Modal.confirm({
      title: t('views.seckill.confirmBatchDelete', { n: ids.length }),
      okType: 'danger',
      onOk: async () => {
        try {
          await deleteSeckills(ids)
          message.success(t('views.common.deleteSuccess'))
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.deleteFailed'))
        }
      },
    })
  }

  function removeOne(record: Record<string, unknown>) {
    const row = record as unknown as Seckill
    Modal.confirm({
      title: t('views.seckill.confirmDeleteSeckill', { name: row.name }),
      okType: 'danger',
      onOk: async () => {
        try {
          await deleteSeckill(row.id)
          message.success(t('views.common.deleteSuccess'))
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.deleteFailed'))
        }
      },
    })
  }

  onMounted(async () => {
    await loadGroups()
    await load()
  })
</script>

<style lang="less" scoped>
  .mac-seckill__toolbar {
    margin-bottom: 12px;
  }

  .mac-seckill__hint {
    margin-top: 8px;
    color: rgb(0 0 0 / 45%);
    font-size: 12px;
    line-height: 1.5;
  }

  .mac-seckill__price {
    color: #ff4d4f;
  }

  .mac-seckill__muted {
    color: rgb(0 0 0 / 45%);
  }

  .mac-seckill__danger {
    color: #ff4d4f;
  }

  .mac-seckill__status {
    cursor: pointer;
  }
</style>
