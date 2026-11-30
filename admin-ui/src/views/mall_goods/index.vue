<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-mall__toolbar">
      <div class="mac-flex-wrap">
        <a-select v-model:value="filters.status" allow-clear :placeholder="$t('views.common.status')" style="width: 120px" :options="MALL_STATUS_OPTIONS" data-testid="mall-filter-status" />
        <a-select v-model:value="filters.type" allow-clear :placeholder="$t('views.mall_goods.goodsType')" style="width: 160px" :options="MALL_TYPE_OPTIONS" data-testid="mall-filter-type" />
        <a-input v-model:value="filters.wd" allow-clear :placeholder="$t('views.mall_goods.searchName')" style="width: 200px" data-testid="mall-search-input" @press-enter="search" />
        <a-button type="primary" data-testid="mall-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
        <a-button data-testid="mall-reset-btn" @click="reset">{{ $t('views.common.reset') }}</a-button>
      </div>
      <div class="mac-flex-wrap">
        <a-button type="primary" data-testid="mall-add-btn" @click="openCreate">{{ $t('views.mall_goods.onlineGoods') }}</a-button>
        <a-button :loading="loading" data-testid="mall-refresh-btn" @click="load">{{ $t('views.common.refresh') }}</a-button>
        <a-button danger :disabled="!selectedIds.length" data-testid="mall-batch-del-btn" @click="removeSelected">
          {{ $t('views.mall_goods.batchDelete') }}{{ selectedIds.length ? ` (${selectedIds.length})` : '' }}
        </a-button>
        <a-button data-testid="mallorder-open-btn" @click="orderOpen = true">{{ $t('views.mall_goods.k8e09cc') }}</a-button>
      </div>
      <div class="mac-mall__hint">
        {{ $t('views.mall_goods.kb50e9e') }}
      </div>
    </div>

    <a-table
      data-testid="mall-table"
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      row-key="id"
      :row-selection="{ selectedRowKeys: selectedIds, onChange: onSelect }"
      size="small"
      :scroll="{ x: 1000 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'type'">{{ mallTypeLabel(record.type) }}</template>
        <template v-else-if="column.key === 'points'">{{ record.points }} {{ $t('views.mall_goods.points') }}</template>
        <template v-else-if="column.key === 'ext'">{{ extLabel(record) }}</template>
        <template v-else-if="column.key === 'status'">
          <a-tag :color="Number(record.status) === 1 ? 'green' : 'default'">
            {{ Number(record.status) === 1 ? $t('views.mall_goods.online') : $t('views.mall_goods.offline') }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small" wrap>
            <a data-testid="mall-edit-link" @click="openEdit(record)">{{ $t('views.common.edit') }}</a>
            <a class="mac-mall__danger" data-testid="mall-del-link" @click="removeOne(record)">{{ $t('views.common.delete') }}</a>
          </a-space>
        </template>
      </template>
    </a-table>

    <a-drawer
      v-model:open="formOpen"
      :title="editId ? $t('views.mall_goods.editGoods', { id: editId }) : $t('views.mall_goods.onlineGoods')"
      width="560"
      destroy-on-close
    >
      <a-form layout="vertical" data-testid="mall-edit-form">
        <a-form-item :label="$t('views.common.name')" required>
          <a-input v-model:value="form.name" :maxlength="100" data-testid="mall-name" />
        </a-form-item>
        <a-form-item :label="$t('views.mall_goods.goodsType')" required>
          <a-radio-group v-model:value="form.type" :options="MALL_TYPE_OPTIONS" data-testid="mall-type" />
        </a-form-item>
        <a-form-item :label="$t('views.mall_goods.k4fbe22')" required>
          <a-input v-model:value="form.points" style="width: 200px" data-testid="mall-points" />
        </a-form-item>
        <a-form-item :label="$t('views.mall_goods.k0eac88')" required>
          <a-input v-model:value="form.stock" style="width: 200px" data-testid="mall-stock" />
        </a-form-item>
        <template v-if="form.type === 'vip'">
          <a-form-item :label="$t('views.mall_goods.kaa3a3f')" required>
            <a-select
              v-model:value="form.group_id"
              :options="groupOptions"
              style="width: 100%"
              :placeholder="$t('views.mall_goods.ked80a4')"
              data-testid="mall-group"
            />
          </a-form-item>
          <a-form-item :label="$t('views.mall_goods.k824b0f')" required>
            <a-input-number
              v-model:value="form.days"
              :min="1"
              :max="MALL_MAX_VIP_DAYS"
              :precision="0"
              string-mode
              style="width: 200px"
              data-testid="mall-days"
            />
          </a-form-item>
        </template>
        <template v-else-if="form.type === 'card'">
          <a-form-item :label="$t('views.mall_goods.cardMode')" required>
            <a-radio-group v-model:value="form.card_mode" :options="MALL_CARD_MODE_OPTIONS" data-testid="mall-card-mode" />
          </a-form-item>
          <a-form-item :label="$t('views.mall_goods.cardMoney')">
            <a-input v-model:value="form.card_money" style="width: 200px" data-testid="mall-card-money" />
          </a-form-item>
          <a-form-item :label="$t('views.mall_goods.cardPoints')" required>
            <a-input v-model:value="form.card_points" style="width: 200px" data-testid="mall-card-points" />
          </a-form-item>
          <template v-if="form.card_mode !== 'assign'">
            <a-form-item :label="$t('views.mall_goods.cardRoleNo')">
              <a-radio-group v-model:value="form.role_no" :options="cardRoleOptions" data-testid="mall-card-role-no" />
            </a-form-item>
            <a-form-item :label="$t('views.mall_goods.cardRolePwd')" :extra="$t('views.mall_goods.cardRolePwdTip')">
              <a-radio-group v-model:value="form.role_pwd" :options="cardRoleOptions" data-testid="mall-card-role-pwd" />
            </a-form-item>
          </template>
        </template>
        <template v-else-if="form.type === 'download_quota'">
          <a-form-item :label="$t('views.mall_goods.downloadQuota')" required>
            <a-input v-model:value="form.quota" style="width: 200px" data-testid="mall-quota" />
          </a-form-item>
        </template>
        <a-form-item v-else-if="form.type === 'entity'" :label="$t('views.mall_goods.kc161c7')">
          <a-textarea
            v-model:value="form.extText"
            :rows="5"
            :placeholder="$t('views.mall_goods.extHint', { example: EXT_EXAMPLE_TEXT })"
            data-testid="mall-ext"
          />
        </a-form-item>
        <a-form-item :label="$t('views.common.sort')">
          <a-input v-model:value="form.sort" style="width: 200px" :placeholder="$t('views.mall_goods.kf70f86')" data-testid="mall-sort" />
        </a-form-item>
        <a-form-item :label="$t('views.common.status')">
          <a-radio-group v-model:value="form.status" :options="MALL_STATUS_OPTIONS" data-testid="mall-status" />
        </a-form-item>
      </a-form>
      <template #footer>
        <a-space>
          <a-button @click="formOpen = false">{{ $t('views.common.cancel') }}</a-button>
          <a-button type="primary" :loading="saving" data-testid="mall-save-btn" @click="submit">{{ $t('views.common.save') }}</a-button>
        </a-space>
      </template>
    </a-drawer>

    <!-- 兑换订单：本页的下钻视图，用抽屉而不是新占菜单项 -->
    <a-drawer v-model:open="orderOpen" :title="$t('views.mall_goods.k8e09cc')" width="1040" destroy-on-close>
      <MallOrderPanel />
    </a-drawer>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { Modal, message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import MallOrderPanel from '@/components/mall/MallOrderPanel.vue'
  import { fetchAllUserGroups, type UserGroup } from '@/api/group'
  import {
    MALL_CARD_MODE_OPTIONS,
    MALL_MAX_VIP_DAYS,
    MALL_STATUS_OPTIONS,
    MALL_TYPE_OPTIONS,
    createMallGoods,
    deleteMallGoods,
    deleteMallGoodsBatch,
    fetchMallGoodsList,
    mallGoodsToForm,
    mallTypeLabel,
    mallVipDays,
    updateMallGoods,
    type MallGoods,
    type MallGoodsForm,
  } from '@/api/mall'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'MallGoodsIndexPage' })

  /** 扩展信息输入框的 JSON 示例：花括号不能进语包（vue-i18n 会当插值解析），故作为插值参数传入 */
  const EXT_EXAMPLE_TEXT = computed(() => JSON.stringify({ spec: t('views.mall_goods.extExampleSpec') }))

  const pageTitle = computed(() => t('views.mall_goods.pointsMall'))
  const loading = ref(false)
  const saving = ref(false)
  const formOpen = ref(false)
  const orderOpen = ref(false)
  const editId = ref<number | null>(null)
  const rows = ref<MallGoods[]>([])
  const groups = ref<UserGroup[]>([])
  const pager = reactive({ page: 1, limit: 20, total: 0 })
  const filters = reactive({
    status: undefined as string | undefined,
    type: undefined as string | undefined,
    wd: '',
  })

  const form = reactive<MallGoodsForm>({
    name: '',
    type: 'vip',
    points: '',
    stock: '',
    sort: '0',
    status: '1',
    group_id: '',
    days: '30',
    card_mode: 'generate',
    card_money: '0',
    card_points: '',
    role_no: '',
    role_pwd: '',
    quota: '',
    extText: '',
  })

  const selectedIds = ref<number[]>([])

  /** 卡号/口令字符集单选项 */
  const cardRoleOptions = computed(() => [
    { label: t('views.mall_goods.roleMixed'), value: '' },
    { label: t('views.mall_goods.roleLetter'), value: 'letter' },
    { label: t('views.mall_goods.roleNum'), value: 'num' },
  ])

  function onSelect(keys: (string | number)[]) {
    selectedIds.value = keys.map((k) => Number(k))
  }

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 72 },
    { title: t('views.common.name'), dataIndex: 'name', key: 'name', width: 200 },
    { title: t('views.mall_goods.type'), key: 'type', width: 150 },
    { title: t('views.mall_goods.k6870f4'), key: 'points', width: 110 },
    { title: t('views.mall_goods.k0eac88'), dataIndex: 'stock', key: 'stock', width: 80 },
    { title: t('views.mall_goods.k0a1ba3'), key: 'ext', width: 200 },
    { title: t('views.common.sort'), dataIndex: 'sort', key: 'sort', width: 72 },
    { title: t('views.common.status'), key: 'status', width: 84 },
    { title: t('views.common.action'), key: 'action', width: 120, fixed: 'right' as const },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.mall_goods.total', { n }),
  }))

  const groupOptions = computed(() =>
    groups.value.filter((g) => Number(g.id) > 2).map((g) => ({ label: g.name, value: String(g.id) })),
  )

  function extLabel(row: Record<string, unknown>) {
    const ext = (row.ext || {}) as Record<string, unknown>
    if (row.type === 'vip') {
      const group = groups.value.find((g) => String(g.id) === String(ext.group_id))
      const days = mallVipDays(ext)
      const long = days === null ? String(ext.duration ?? '') : t('views.mall_goods.daysN', { n: days })
      return `${group ? group.name : t('views.mall_goods.groupName', { id: ext.group_id })} · ${long}`
    }
    const keys = Object.keys(ext)
    return keys.length ? keys.map((k) => `${k}:${String(ext[k])}`).join(' ') : '—'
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
      const data = await fetchMallGoodsList({
        page: pager.page,
        limit: pager.limit,
        status: filters.status,
        type: filters.type,
        wd: filters.wd.trim(),
      })
      rows.value = data.list
      pager.total = data.total
      pager.page = data.page
      pager.limit = data.limit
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

  function reset() {
    filters.status = undefined
    filters.type = undefined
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
    Object.assign(form, mallGoodsToForm({}))
    formOpen.value = true
  }

  function openEdit(record: Record<string, unknown>) {
    const row = record as unknown as MallGoods
    editId.value = row.id
    Object.assign(form, mallGoodsToForm(row))
    formOpen.value = true
  }

  function validate(): string {
    if (!form.name.trim()) return t('views.mall_goods.pleaseFillName')
    const points = Number(form.points)
    if (!Number.isInteger(points) || points < 0) return t('views.mall_goods.k5fb1c3')
    const stock = Number(form.stock)
    if (!Number.isInteger(stock) || stock < 0) return t('views.mall_goods.k394f31')
    if (form.type === 'vip') {
      if (!form.group_id) return t('views.mall_goods.k16358b')
      const days = Number(form.days)
      if (!Number.isInteger(days) || days < 1 || days > MALL_MAX_VIP_DAYS) return t('views.mall_goods.daysRequired')
    } else if (form.type === 'card') {
      const cp = Number(form.card_points)
      if (form.card_mode !== 'assign' && (!Number.isFinite(cp) || cp < 1)) {
        return t('views.mall_goods.cardPointsRequired')
      }
    } else if (form.type === 'download_quota') {
      const q = Number(form.quota)
      if (!Number.isInteger(q) || q < 1) return t('views.mall_goods.quotaRequired')
    } else if (form.extText.trim()) {
      try {
        JSON.parse(form.extText)
      } catch {
        return t('views.mall_goods.ka41399')
      }
    }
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
      if (editId.value) await updateMallGoods(editId.value, { ...form })
      else await createMallGoods({ ...form })
      message.success(t('views.common.saveSuccess'))
      formOpen.value = false
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  function removeOne(record: Record<string, unknown>) {
    const row = record as unknown as MallGoods
    Modal.confirm({
      title: t('views.mall_goods.confirmDeleteGoods', { name: row.name }),
      okType: 'danger',
      onOk: async () => {
        try {
          await deleteMallGoods(row.id)
          message.success(t('views.common.deleteSuccess'))
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.deleteFailed'))
        }
      },
    })
  }

  /** 批量删除勾选的商品 */
  function removeSelected() {
    const ids = [...selectedIds.value]
    if (!ids.length) return
    Modal.confirm({
      title: t('views.mall_goods.confirmBatchDelete', { n: ids.length }),
      okType: 'danger',
      onOk: async () => {
        try {
          await deleteMallGoodsBatch(ids)
          message.success(t('views.common.deleteSuccess'))
          selectedIds.value = []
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
  .mac-mall__toolbar {
    margin-bottom: 12px;
  }

  .mac-mall__hint {
    margin-top: 8px;
    color: rgb(0 0 0 / 45%);
    font-size: 12px;
    line-height: 1.5;
  }

  .mac-mall__danger {
    color: #ff4d4f;
  }
</style>
