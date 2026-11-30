<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-coupon__toolbar">
      <div class="mac-flex-wrap">
        <a-select
          v-model:value="filters.status"
          allow-clear
          :placeholder="$t('views.common.status')"
          style="width: 120px"
          :options="COUPON_STATUS_OPTIONS"
          data-testid="coupon-filter-status"
        />
        <a-select
          v-model:value="filters.scene"
          allow-clear
          :placeholder="$t('views.coupon.k901c0d')"
          style="width: 140px"
          :options="COUPON_SCENE_OPTIONS"
          data-testid="coupon-filter-scene"
        />
        <a-select
          v-model:value="filters.type"
          allow-clear
          :placeholder="$t('views.coupon.type')"
          style="width: 120px"
          :options="COUPON_TYPE_OPTIONS"
          data-testid="coupon-filter-type"
        />
        <a-select
          v-model:value="filters.validity"
          allow-clear
          :placeholder="$t('views.coupon.validityFilter')"
          style="width: 120px"
          :options="COUPON_VALIDITY_OPTIONS"
          data-testid="coupon-filter-validity"
        />
        <a-input
          v-model:value="filters.wd"
          allow-clear
          :placeholder="$t('views.coupon.searchName')"
          style="width: 220px"
          data-testid="coupon-search-input"
          @press-enter="search"
        />
        <a-button type="primary" data-testid="coupon-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
        <a-button data-testid="coupon-reset-btn" @click="reset">{{ $t('views.common.reset') }}</a-button>
      </div>
      <div class="mac-flex-wrap">
        <a-button type="primary" data-testid="coupon-add-btn" @click="openCreate">{{ $t('views.coupon.addCoupon') }}</a-button>
        <a-button danger :disabled="!selectedKeys.length" data-testid="coupon-batch-del-btn" @click="batchRemove">{{ $t('views.coupon.batchDelete') }}</a-button>
        <a-button :loading="loading" data-testid="coupon-refresh-btn" @click="load">{{ $t('views.common.refresh') }}</a-button>
      </div>
      <div class="mac-coupon__hint">
        {{ $t('views.coupon.hintRule') }}
      </div>
    </div>

    <a-table
      data-testid="coupon-table"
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
        <template v-if="column.key === 'type'">{{ couponTypeLabel(record.type) }}</template>
        <template v-else-if="column.key === 'value'">{{ couponValueLabel(record) }}</template>
        <template v-else-if="column.key === 'min_price'">{{ formatAmount(record.min_price) }} {{ $t('views.coupon.kc16655') }}</template>
        <template v-else-if="column.key === 'scene'">{{ couponSceneLabel(record.scene) }}</template>
        <template v-else-if="column.key === 'quota'">
          {{ Number(record.total) === 0 ? $t('views.coupon.unlimited') : `${record.received}/${record.total}` }}
          <span class="mac-coupon__muted">{{ $t('views.coupon.usedCount', { n: record.used }) }}</span>
        </template>
        <template v-else-if="column.key === 'per_user'">{{ $t('views.coupon.perUserPieces', { n: record.per_user }) }}</template>
        <template v-else-if="column.key === 'period'">{{ periodLabel(record) }}</template>
        <template v-else-if="column.key === 'status'">
          <a-tag :color="Number(record.status) === 1 ? 'green' : 'default'">
            {{ Number(record.status) === 1 ? $t('views.common.enable') : $t('views.coupon.stopped') }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small" wrap>
            <a data-testid="coupon-edit-link" @click="openEdit(record)">{{ $t('views.common.edit') }}</a>
            <a class="mac-coupon__danger" data-testid="coupon-del-link" @click="removeOne(record)">{{ $t('views.common.delete') }}</a>
          </a-space>
        </template>
      </template>
    </a-table>

    <a-drawer
      v-model:open="formOpen"
      :title="editId ? $t('views.coupon.editCoupon', { id: editId }) : $t('views.coupon.addCoupon')"
      width="560"
      destroy-on-close
    >
      <a-form layout="vertical" data-testid="coupon-edit-form">
        <a-form-item :label="$t('views.common.name')" required>
          <a-input v-model:value="form.name" :maxlength="100" data-testid="coupon-name" />
        </a-form-item>
        <a-form-item :label="$t('views.coupon.type')" required>
          <a-radio-group v-model:value="form.type" :options="COUPON_TYPE_OPTIONS" data-testid="coupon-type" />
        </a-form-item>
        <a-form-item :label="form.type === 'discount' ? $t('views.coupon.discountRatioLabel') : $t('views.coupon.reduceAmountLabel')" required>
          <a-input
            v-model:value="form.value"
            style="width: 200px"
            :placeholder="form.type === 'discount' ? $t('views.coupon.egDiscount') : $t('views.coupon.egAmount')"
            data-testid="coupon-value"
          />
        </a-form-item>
        <a-form-item :label="$t('views.coupon.kfc599c')">
          <a-input v-model:value="form.min_price" style="width: 200px" placeholder="0" data-testid="coupon-min-price" />
        </a-form-item>
        <a-form-item :label="$t('views.coupon.k901c0d')">
          <a-radio-group v-model:value="form.scene" :options="COUPON_SCENE_OPTIONS" data-testid="coupon-scene" />
        </a-form-item>
        <a-form-item v-if="form.scene === 'recharge'" :label="$t('views.coupon.k4c6cab')">
          <a-input
            v-model:value="form.target"
            :placeholder="$t('views.coupon.k303688')"
            data-testid="coupon-target"
          />
        </a-form-item>
        <template v-else-if="form.scene === 'vip'">
          <a-form-item :label="$t('views.coupon.vipGroups')" :extra="$t('views.coupon.vipGroupsPh')">
            <a-checkbox-group v-model:value="form.vip_groups" :options="vipGroupOptions" data-testid="coupon-vip-groups" />
          </a-form-item>
          <a-form-item :label="$t('views.coupon.vipLongs')" :extra="$t('views.coupon.vipLongsPh')">
            <a-checkbox-group v-model:value="form.vip_longs" :options="SECKILL_LONG_OPTIONS" data-testid="coupon-vip-longs" />
          </a-form-item>
        </template>
        <a-form-item :label="$t('views.coupon.k5898df')">
          <a-input v-model:value="form.total" style="width: 200px" :placeholder="$t('views.coupon.unlimitedZeroHint')" data-testid="coupon-total" />
        </a-form-item>
        <a-form-item :label="$t('views.coupon.k5deb50')">
          <span data-testid="coupon-per-user">1</span>
        </a-form-item>
        <a-form-item :label="$t('views.coupon.startTime')" required>
          <div data-testid="coupon-start">
            <a-date-picker
              v-model:value="form.start_at"
              show-time
              value-format="YYYY-MM-DD HH:mm:ss"
              format="YYYY-MM-DD HH:mm"
              style="width: 100%"
            />
          </div>
        </a-form-item>
        <a-form-item :label="$t('views.coupon.endTime')" required>
          <div data-testid="coupon-end">
            <a-date-picker
              v-model:value="form.end_at"
              show-time
              value-format="YYYY-MM-DD HH:mm:ss"
              format="YYYY-MM-DD HH:mm"
              style="width: 100%"
            />
          </div>
        </a-form-item>
        <a-form-item :label="$t('views.common.status')">
          <a-radio-group v-model:value="form.status" :options="COUPON_STATUS_OPTIONS" data-testid="coupon-status" />
        </a-form-item>
      </a-form>
      <template #footer>
        <a-space>
          <a-button @click="formOpen = false">{{ $t('views.common.cancel') }}</a-button>
          <a-button type="primary" :loading="saving" data-testid="coupon-save-btn" @click="submit">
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
  import {
    COUPON_SCENE_OPTIONS,
    COUPON_STATUS_OPTIONS,
    COUPON_TYPE_OPTIONS,
    COUPON_VALIDITY_OPTIONS,
    couponSceneLabel,
    couponToForm,
    formatAmount,
    couponTypeLabel,
    couponValueLabel,
    createCoupon,
    deleteCoupon,
    deleteCoupons,
    fetchCouponList,
    updateCoupon,
    type Coupon,
    type CouponForm,
  } from '@/api/coupon'
  import { fetchAllUserGroups } from '@/api/group'
  import { SECKILL_LONG_OPTIONS } from '@/api/seckill'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'CouponIndexPage' })

  const pageTitle = computed(() => t('views.coupon.coupon'))
  const loading = ref(false)
  const saving = ref(false)
  const formOpen = ref(false)
  const editId = ref<number | null>(null)
  const rows = ref<Coupon[]>([])
  const selectedKeys = ref<number[]>([])
  const pager = reactive({ page: 1, limit: 20, total: 0 })

  /** 列表筛选（值均为字符串，空值/未选不下发；枚举口径见 api 层 toV11CouponListQuery） */
  const filters = reactive({
    status: undefined as string | undefined,
    scene: undefined as string | undefined,
    type: undefined as string | undefined,
    validity: undefined as string | undefined,
    wd: '',
  })

  const form = reactive<CouponForm>({
    name: '',
    type: 'amount',
    value: '',
    min_price: '0',
    scene: 'all',
    target: '',
    vip_groups: [],
    vip_longs: [],
    total: '0',
    start_at: '',
    end_at: '',
    status: '1',
  })

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 72 },
    { title: t('views.common.name'), dataIndex: 'name', key: 'name', width: 180 },
    { title: t('views.coupon.type'), key: 'type', width: 80 },
    { title: t('views.coupon.k7a4a56'), key: 'value', width: 100 },
    { title: t('views.coupon.k25ad97'), key: 'min_price', width: 100 },
    { title: t('views.coupon.k901c0d'), key: 'scene', width: 110 },
    { title: t('views.coupon.k7a8dbe'), key: 'quota', width: 150 },
    { title: t('views.coupon.kddb320'), key: 'per_user', width: 96 },
    { title: t('views.coupon.kbb114a'), key: 'period', width: 190 },
    { title: t('views.common.status'), key: 'status', width: 84 },
    { title: t('views.common.action'), key: 'action', width: 120, fixed: 'right' as const },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.coupon.total', { n }),
  }))

  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => Number(k))
    },
  }))

  function periodLabel(row: Record<string, unknown>) {
    const start = row.start_at ? String(row.start_at).slice(0, 16) : t('views.coupon.immediately')
    const end = row.end_at ? String(row.end_at).slice(0, 16) : t('views.coupon.neverExpire')
    return `${start} ~ ${end}`
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchCouponList({
        page: pager.page,
        limit: pager.limit,
        status: filters.status,
        scene: filters.scene,
        type: filters.type,
        validity: filters.validity,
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
    filters.scene = undefined
    filters.type = undefined
    filters.validity = undefined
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
    Object.assign(form, couponToForm({}))
    formOpen.value = true
  }

  function openEdit(record: Record<string, unknown>) {
    const row = record as unknown as Coupon
    editId.value = row.id
    Object.assign(form, couponToForm(row))
    formOpen.value = true
  }

  function validate(): string {
    if (!form.name.trim()) return t('views.coupon.pleaseFillName')
    const value = Number(form.value)
    if (!Number.isFinite(value) || value <= 0) return t('views.coupon.k621611')
    if (form.type === 'discount' && value >= 1) return t('views.coupon.k54a97a')
    const total = Number(form.total)
    if (!Number.isInteger(total) || total < 0) return t('views.coupon.k9b3f19')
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
      const allowed = vipGroupOptions.value.map((o) => o.value)
      if (editId.value) await updateCoupon(editId.value, { ...form }, allowed)
      else await createCoupon({ ...form }, allowed)
      message.success(t('views.common.saveSuccess'))
      formOpen.value = false
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  function batchRemove() {
    const ids = [...selectedKeys.value]
    if (!ids.length) {
      message.warning(t('views.coupon.selectFirst'))
      return
    }
    Modal.confirm({
      title: t('views.coupon.confirmBatchDelete', { n: ids.length }),
      okType: 'danger',
      onOk: async () => {
        try {
          await deleteCoupons(ids)
          message.success(t('views.common.deleteSuccess'))
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.deleteFailed'))
        }
      },
    })
  }

  function removeOne(record: Record<string, unknown>) {
    const row = record as unknown as Coupon
    Modal.confirm({
      title: t('views.coupon.confirmDeleteCoupon', { name: row.name }),
      okType: 'danger',
      onOk: async () => {
        try {
          await deleteCoupon(row.id)
          message.success(t('views.common.deleteSuccess'))
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.deleteFailed'))
        }
      },
    })
  }

  /** 适用组：只列 id≥3 的启用组（v10 `Coupon::info()` 的 `$vip_groups`），显示组名 */
  const vipGroupOptions = ref<{ label: string; value: number }[]>([])
  async function loadVipGroups() {
    try {
      const groups = await fetchAllUserGroups()
      vipGroupOptions.value = groups
        .filter((g) => Number(g.id) >= 3 && Number(g.status) === 1)
        .map((g) => ({ label: g.name, value: Number(g.id) }))
    } catch {
      vipGroupOptions.value = []
    }
  }

  onMounted(() => {
    load()
    loadVipGroups()
  })
</script>

<style lang="less" scoped>
  .mac-coupon__toolbar {
    margin-bottom: 12px;
  }

  .mac-coupon__hint {
    margin-top: 8px;
    color: rgb(0 0 0 / 45%);
    font-size: 12px;
    line-height: 1.5;
  }

  .mac-coupon__muted {
    color: rgb(0 0 0 / 45%);
  }

  .mac-coupon__danger {
    color: #ff4d4f;
  }
</style>
