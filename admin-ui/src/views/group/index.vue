<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-group__toolbar">
      <div class="mac-flex-wrap">
        <a-input
          v-model:value="keyword"
          allow-clear
          :placeholder="$t('views.group.k3f0fa8')"
          style="width: 220px"
          data-testid="group-search-input"
          @press-enter="search"
        />
        <a-button type="primary" data-testid="group-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
        <a-button type="primary" data-testid="group-add-btn" @click="openCreate">
          <template #icon><PlusOutlined /></template>
          {{ $t('views.common.add') }}
        </a-button>
        <a-button
          danger
          data-testid="group-batch-del-btn"
          :disabled="!selectedKeys.length"
          @click="batchRemove"
        >
          {{ $t('views.group.deleteCheck') }}
        </a-button>
      </div>
    </div>

    <a-table
      :columns="columns"
      :data-source="filteredRows"
      :pagination="false"
      :row-selection="rowSelection"
      row-key="id"
      size="small"
      :scroll="{ x: 1100 }"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'status'">
          <a-switch
            v-if="!isBuiltinUserGroup(record.id)"
            :checked="Number(record.status) === 1"
            :checked-children="$t('views.group.on')"
            :un-checked-children="$t('views.group.off')"
            size="small"
            data-testid="group-status-switch"
            @change="(v: boolean) => toggleStatus((record as UserGroup), v)"
          />
          <span v-else>—</span>
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small">
            <a data-testid="group-edit-link" @click="openEdit((record as UserGroup))">{{ $t('views.common.edit') }}</a>
            <a
              v-if="!isBuiltinUserGroup(record.id)"
              class="mac-group__danger"
              data-testid="group-del-link"
              @click="removeOne((record as UserGroup))"
            >
              {{ $t('views.common.delete') }}
            </a>
          </a-space>
        </template>
      </template>
    </a-table>

    <a-alert
      class="mac-group__tip"
      type="info"
      show-icon
      :message="$t('views.group.k892737')"
      :description="$t('views.group.k09efb0')"
    />

    <a-drawer
      v-model:open="drawerOpen"
      :title="editModel.id ? $t('views.group.editGroup') : $t('views.group.addGroup')"
      width="920"
      destroy-on-close
      @close="resetDrawer"
    >
      <a-form layout="vertical" :model="editModel" data-testid="group-edit-form">
        <a-form-item :label="$t('views.common.name')" required>
          <a-input v-model:value="editModel.name" data-testid="group-name" />
        </a-form-item>
        <a-form-item v-if="!editModel.id || !isBuiltinUserGroup(editModel.id)" :label="$t('views.common.status')">
          <a-radio-group v-model:value="editModel.status" data-testid="group-status">
            <a-radio :value="1">{{ $t('views.common.enable') }}</a-radio>
            <a-radio :value="0">{{ $t('views.common.disable') }}</a-radio>
          </a-radio-group>
        </a-form-item>
        <template v-if="showPricing">
          <a-divider orientation="left">{{ $t('views.group.pricingTitle') }}</a-divider>
          <a-row :gutter="12">
            <a-col v-for="d in DURATIONS" :key="d" :span="6">
              <a-form-item :label="$t(PRICE_LABELS[d])">
                <a-input-number v-model:value="editModel.prices[d]" :min="0" :precision="0" style="width: 100%" :data-testid="`group-points-${d}`" />
              </a-form-item>
            </a-col>
          </a-row>
          <a-form-item :label="$t('views.group.activityPoints')" :extra="$t('views.group.activityTip')">
            <a-row :gutter="12">
              <a-col v-for="d in DURATIONS" :key="d" :span="6">
                <a-input-number
                  :value="nullableValue(editModel.activityPoints[d])"
                  @update:value="(v) => (editModel.activityPoints[d] = toNumberOrNull(v))"
                  :min="0"
                  :precision="0"
                  :placeholder="$t(TIER_LABELS[d])"
                  style="width: 100%"
                  :data-testid="`group-activity-points-${d}`"
                />
              </a-col>
            </a-row>
          </a-form-item>
          <a-form-item v-for="d in DURATIONS" :key="`t-${d}`" :label="$t('views.group.activityTime', { tier: $t(TIER_LABELS[d]) })">
            <a-space>
              <div :data-testid="`group-activity-start-${d}`">
                <a-date-picker
                  :value="nullableValue(editModel.activityStart[d])"
                  @update:value="(v) => (editModel.activityStart[d] = toStringOrNull(v))"
                  show-time
                  allow-clear
                  value-format="YYYY-MM-DD HH:mm:ss"
                  format="YYYY-MM-DD HH:mm"
                />
              </div>
              <span>~</span>
              <div :data-testid="`group-activity-end-${d}`">
                <a-date-picker
                  :value="nullableValue(editModel.activityEnd[d])"
                  @update:value="(v) => (editModel.activityEnd[d] = toStringOrNull(v))"
                  show-time
                  allow-clear
                  value-format="YYYY-MM-DD HH:mm:ss"
                  format="YYYY-MM-DD HH:mm"
                />
              </div>
            </a-space>
          </a-form-item>
        </template>

        <a-divider orientation="left">{{ $t('views.group.popedomTitle') }}</a-divider>
        <div class="mac-group__hint">{{ $t('views.group.popedomTip') }}</div>
        <a-space wrap class="mac-group__perm-bar">
          <a-radio-group v-model:value="midFilter" size="small" button-style="solid" data-testid="group-perm-filter">
            <a-radio-button :value="0">{{ $t('views.group.filterAll') }}</a-radio-button>
            <a-radio-button :value="1">{{ $t('views.group.midVod') }}</a-radio-button>
            <a-radio-button :value="2">{{ $t('views.group.midArt') }}</a-radio-button>
            <a-radio-button :value="12">{{ $t('views.group.midManga') }}</a-radio-button>
          </a-radio-group>
          <a-button size="small" data-testid="group-perm-check-all" @click="checkAllTypes">{{ $t('views.group.checkAll') }}</a-button>
          <a-button size="small" data-testid="group-perm-check-other" @click="invertTypes">{{ $t('views.group.checkOther') }}</a-button>
          <a-button size="small" data-testid="group-perm-batch-full" @click="batchPerm('full')">{{ $t('views.group.batchFull') }}</a-button>
          <a-button size="small" data-testid="group-perm-batch-list-detail" @click="batchPerm('listDetail')">{{ $t('views.group.batchListDetail') }}</a-button>
          <a-button size="small" data-testid="group-perm-batch-play" @click="batchPerm('play')">{{ $t('views.group.batchPlay') }}</a-button>
        </a-space>
        <div class="mac-group__perm-row mac-group__perm-row--wild">
          <a-checkbox v-model:checked="wildcard" data-testid="group-type-wildcard">{{ $t('views.group.wildcard') }}</a-checkbox>
          <template v-if="wildcard">
            <span class="mac-group__perm-label">{{ $t('views.group.popedom') }}：</span>
            <a-checkbox v-for="c in WILD_COLUMNS" :key="c" v-model:checked="wildPerm[c]" :data-testid="`group-perm-wild-${c}`">
              {{ $t(COLUMN_LABELS[c]) }}
            </a-checkbox>
          </template>
        </div>
        <div v-for="node in visibleTypes" :key="node.id" class="mac-group__perm-row" :data-testid="`group-perm-row-${node.id}`">
          <a-checkbox v-model:checked="typeChecked[node.id]" class="mac-group__perm-type" :data-testid="`group-type-${node.id}`">
            {{ node.depth ? '└ ' : '' }}{{ node.name }}
          </a-checkbox>
          <span class="mac-group__perm-label">{{ $t('views.group.popedom') }}：</span>
          <a-checkbox
            v-for="c in columnsOf(node.mid)"
            :key="c"
            v-model:checked="perm[node.id][c]"
            :data-testid="`group-perm-${node.id}-${c}`"
          >
            {{ $t(columnLabel(node.mid, c)) }}
          </a-checkbox>
        </div>
      </a-form>
      <template #footer>
        <a-space>
          <a-button @click="drawerOpen = false">{{ $t('views.common.cancel') }}</a-button>
          <a-button type="primary" data-testid="group-save-btn" :loading="saving" @click="submitDrawer">
            {{ $t('views.common.save') }}
          </a-button>
        </a-space>
      </template>
    </a-drawer>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { nullableValue, toNumberOrNull, toStringOrNull } from '@/utils/antdValue'
  import { computed, onMounted, reactive, ref } from 'vue'
  import { Modal, message } from 'ant-design-vue'
  import { PlusOutlined } from '@ant-design/icons-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import {
    createUserGroup,
    deleteUserGroups,
    fetchAllUserGroups,
    fetchUserGroup,
    isBuiltinUserGroup,
    patchUserGroupStatus,
    updateUserGroup,
    type UserGroup,
    type UserGroupWrite,
  } from '@/api/group'
  import { fetchTypeList, type TypeRow } from '@/api/type'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'GroupIndexPage' })

  const pageTitle = computed(() => t('views.group.k8835de'))
  const loading = ref(false)
  const saving = ref(false)
  const keyword = ref('')
  const rows = ref<UserGroup[]>([])
  const selectedKeys = ref<number[]>([])
  const drawerOpen = ref(false)

  type Duration = 'day' | 'week' | 'month' | 'year'
  const DURATIONS: Duration[] = ['day', 'week', 'month', 'year']
  const PRICE_LABELS: Record<Duration, string> = {
    day: 'views.group.k7fd1fe',
    week: 'views.group.ke8f118',
    month: 'views.group.k4ebc21',
    year: 'views.group.kef9602',
  }
  const TIER_LABELS: Record<Duration, string> = {
    day: 'views.group.kba1da0',
    week: 'views.group.ke08e6e',
    month: 'views.group.k98304c',
    year: 'views.group.k3f4587',
  }
  const emptyTier = <T,>(v: T): Record<Duration, T> => ({ day: v, week: v, month: v, year: v })

  const editModel = reactive({
    id: 0,
    name: '',
    status: 1 as 0 | 1,
    prices: emptyTier<number>(0),
    activityPoints: emptyTier<number | null>(null),
    activityStart: emptyTier<string | null>(null),
    activityEnd: emptyTier<string | null>(null),
  })

  /** v10 `group/info.html`：组 id>2 才有积分套餐与活动价（新建的组 id 必然 >2） */
  const showPricing = computed(() => !editModel.id || editModel.id > 2)

  // —— 分类访问与动作权限（v10 `group_type[]` + `group_popedom[type_id][1..5]`）——
  /** 列序 1 列表 2 详情 3 播放（文章/漫画为「阅读」）4 下载 5 试看，见 `UserAccessService::ACTION_COLUMNS` */
  type Column = '1' | '2' | '3' | '4' | '5'
  const WILD_COLUMNS: Column[] = ['1', '2', '3', '4', '5']
  const COLUMN_LABELS: Record<Column, string> = {
    '1': 'views.group.popedomList',
    '2': 'views.group.popedomDetail',
    '3': 'views.group.popedomPlay',
    '4': 'views.group.popedomDown',
    '5': 'views.group.popedomTrysee',
  }
  type TypeNode = { id: number; name: string; mid: number; depth: number }
  const typeNodes = ref<TypeNode[]>([])
  const midFilter = ref(0)
  const wildcard = ref(false)
  const wildPerm = reactive<Record<Column, boolean>>({ '1': false, '2': false, '3': false, '4': false, '5': false })
  const typeChecked = reactive<Record<number, boolean>>({})
  const perm = reactive<Record<number, Record<Column, boolean>>>({})
  /** 打开时的 popedom 原样保留：不在当前分类树里的 type_id（已删除的分类）保存时原样带回。
   *  值未必是布尔（v10 迁入的是字符串列号），所以按 unknown 存，保存前再归一。 */
  let loadedPopedom: Record<string, Record<string, unknown>> = {}

  function columnsOf(mid: number): Column[] {
    if (mid === 1) return ['1', '2', '3', '4', '5']
    if (mid === 2 || mid === 12) return ['1', '2', '3']
    return ['1', '2']
  }
  function columnLabel(mid: number, c: Column): string {
    return c === '3' && mid !== 1 ? 'views.group.popedomRead' : COLUMN_LABELS[c]
  }
  const visibleTypes = computed(() => typeNodes.value.filter((n) => !midFilter.value || n.mid === midFilter.value))

  function flattenTypes(list: TypeRow[], depth = 0, out: TypeNode[] = []): TypeNode[] {
    for (const row of list) {
      out.push({ id: Number(row.type_id), name: String(row.type_name), mid: Number(row.type_mid), depth })
      if (Array.isArray(row.children) && row.children.length) flattenTypes(row.children, depth + 1, out)
    }
    return out
  }

  async function loadTypes() {
    try {
      typeNodes.value = flattenTypes((await fetchTypeList()).list)
    } catch {
      typeNodes.value = []
    }
  }

  function applyPermissions(typeRules: Array<number | string>, popedom: Record<string, Record<string, boolean>>) {
    loadedPopedom = JSON.parse(JSON.stringify(popedom || {}))
    wildcard.value = typeRules.includes('*')
    for (const c of WILD_COLUMNS) wildPerm[c] = Boolean(popedom?.['*']?.[c])
    for (const node of typeNodes.value) {
      typeChecked[node.id] = typeRules.map(String).includes(String(node.id))
      const entry = popedom?.[String(node.id)] || {}
      perm[node.id] = { '1': !!entry['1'], '2': !!entry['2'], '3': !!entry['3'], '4': !!entry['4'], '5': !!entry['5'] }
    }
  }

  function checkAllTypes() {
    for (const n of visibleTypes.value) typeChecked[n.id] = true
  }
  function invertTypes() {
    for (const n of visibleTypes.value) typeChecked[n.id] = !typeChecked[n.id]
  }
  /** v10 三个快捷：模块全开 / 列表+详情 / 列表+详情+播放（阅读）；只作用于当前筛选出的分类 */
  function batchPerm(kind: 'full' | 'listDetail' | 'play') {
    for (const n of visibleTypes.value) {
      typeChecked[n.id] = true
      const cols = columnsOf(n.mid)
      for (const c of cols) {
        perm[n.id][c] = kind === 'full' || c === '1' || c === '2' || (kind === 'play' && c === '3')
      }
    }
  }

  function buildPermissions(): { type_rules: Array<number | '*'>; popedom: Record<string, Record<string, boolean>> } {
    const known = new Set(typeNodes.value.map((n) => String(n.id)))
    const typeRules: Array<number | '*'> = wildcard.value ? ['*'] : []
    const popedom: Record<string, Record<string, boolean>> = {}
    for (const [key, entry] of Object.entries(loadedPopedom)) {
      // ：已删分类原样回带时把 v10 迁入的历史值（字符串列号 "1"～"5"）收成布尔。
      // 按 v10 `!empty()` 判真假：'0'/''/0 为假——不能直接 Boolean()，那会把 '0' 当成真。
      if (key !== '*' && !known.has(key) && entry && typeof entry === 'object') {
        const normalized = Object.fromEntries(
          Object.entries(entry)
            .filter(([col]) => WILD_COLUMNS.includes(col as Column))
            .map(([col, val]) => [col, val !== '0' && Boolean(val)]),
        ) as Record<string, boolean>
        if (Object.keys(normalized).length) popedom[key] = normalized
      }
    }
    if (wildcard.value) {
      const entry = Object.fromEntries(WILD_COLUMNS.filter((c) => wildPerm[c]).map((c) => [c, true]))
      if (Object.keys(entry).length) popedom['*'] = entry
    }
    for (const node of typeNodes.value) {
      if (typeChecked[node.id]) typeRules.push(node.id)
      const entry = Object.fromEntries(columnsOf(node.mid).filter((c) => perm[node.id]?.[c]).map((c) => [c, true]))
      if (Object.keys(entry).length) popedom[String(node.id)] = entry
    }
    return { type_rules: typeRules, popedom }
  }

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 72 },
    { title: t('views.common.name'), dataIndex: 'name', key: 'name', width: 140 },
    { title: t('views.common.status'), key: 'status', width: 90 },
    { title: t('views.group.kba1da0'), dataIndex: 'points_day', key: 'points_day', width: 90 },
    { title: t('views.group.ke08e6e'), dataIndex: 'points_week', key: 'points_week', width: 90 },
    { title: t('views.group.k98304c'), dataIndex: 'points_month', key: 'points_month', width: 90 },
    { title: t('views.group.k3f4587'), dataIndex: 'points_year', key: 'points_year', width: 90 },
    { title: t('views.common.action'), key: 'action', width: 120, fixed: 'right' as const },
  ])

  const filteredRows = computed(() => {
    const q = keyword.value.trim().toLowerCase()
    if (!q) return rows.value
    return rows.value.filter((r) => String(r.name || '').toLowerCase().includes(q))
  })

  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    getCheckboxProps: (record: UserGroup) => ({
      disabled: isBuiltinUserGroup(record.id),
    }),
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => Number(k))
    },
  }))

  async function load() {
    loading.value = true
    try {
      rows.value = await fetchAllUserGroups()
      selectedKeys.value = []
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  function search() {
    /* 客户端过滤；keyword 已绑定 filteredRows */
  }

  async function toggleStatus(record: UserGroup, checked: boolean) {
    if (isBuiltinUserGroup(record.id)) return
    const next = (checked ? 1 : 0) as 0 | 1
    try {
      await patchUserGroupStatus(record.id, next)
      record.status = next
      message.success(t('views.group.alreadyUpdateStatus'))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    }
  }

  function batchRemove() {
    const ids = selectedKeys.value.filter((id) => !isBuiltinUserGroup(id))
    if (!ids.length) return
    Modal.confirm({
      title: t('views.group.kf8be0a'),
      okType: 'danger',
      onOk: async () => {
        try {
          await deleteUserGroups(ids)
          message.success(t('views.common.deleteSuccess'))
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.deleteFailed'))
        }
      },
    })
  }

  function removeOne(record: UserGroup) {
    Modal.confirm({
      title: t('views.group.confirmDeleteGroup', { name: record.name }),
      okType: 'danger',
      onOk: async () => {
        try {
          await deleteUserGroups([record.id])
          message.success(t('views.common.deleteSuccess'))
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.deleteFailed'))
        }
      },
    })
  }

  function resetDrawer() {
    Object.assign(editModel, {
      id: 0,
      name: '',
      status: 1,
      prices: emptyTier<number>(0),
      activityPoints: emptyTier<number | null>(null),
      activityStart: emptyTier<string | null>(null),
      activityEnd: emptyTier<string | null>(null),
    })
    midFilter.value = 0
    applyPermissions([], {})
  }

  function tierOf<T>(obj: unknown, map: (v: unknown) => T, fallback: T): Record<Duration, T> {
    const src = (obj && typeof obj === 'object' ? obj : {}) as Record<string, unknown>
    return Object.fromEntries(DURATIONS.map((d) => [d, d in src ? map(src[d]) : fallback])) as Record<Duration, T>
  }

  function openCreate() {
    resetDrawer()
    drawerOpen.value = true
  }

  async function openEdit(record: UserGroup) {
    resetDrawer()
    let info: UserGroup = record
    try {
      info = await fetchUserGroup(record.id)
    } catch {
      /* 读不到详情就用列表行 */
    }
    Object.assign(editModel, {
      id: info.id,
      name: info.name,
      status: info.status as 0 | 1,
      prices: { day: info.points_day, week: info.points_week, month: info.points_month, year: info.points_year },
      activityPoints: tierOf<number | null>(info.activity_points, (v) => (v == null ? null : Number(v)), null),
      activityStart: tierOf<string | null>(info.activity_start_at, (v) => (v ? String(v) : null), null),
      activityEnd: tierOf<string | null>(info.activity_end_at, (v) => (v ? String(v) : null), null),
    })
    applyPermissions(
      (info.type_rules || []) as Array<number | string>,
      (info.popedom || {}) as unknown as Record<string, Record<string, boolean>>,
    )
    drawerOpen.value = true
  }

  async function submitDrawer() {
    const name = String(editModel.name || '').trim()
    if (!name) {
      message.warning(t('views.group.pleaseFillName'))
      return
    }
    saving.value = true
    try {
      const body: UserGroupWrite = { name, ...buildPermissions() }
      if (!editModel.id || !isBuiltinUserGroup(editModel.id)) {
        body.status = editModel.status
      }
      if (showPricing.value) {
        Object.assign(body, {
          points_day: Number(editModel.prices.day || 0),
          points_week: Number(editModel.prices.week || 0),
          points_month: Number(editModel.prices.month || 0),
          points_year: Number(editModel.prices.year || 0),
          // 活动价未填的档位不提交（= 无活动价）；起止留空为 null（未设置）
          activity_points: Object.fromEntries(
            DURATIONS.filter((d) => editModel.activityPoints[d] != null).map((d) => [d, Number(editModel.activityPoints[d])]),
          ),
          activity_start_at: Object.fromEntries(DURATIONS.map((d) => [d, editModel.activityStart[d] || null])),
          activity_end_at: Object.fromEntries(DURATIONS.map((d) => [d, editModel.activityEnd[d] || null])),
        })
      }
      if (editModel.id) {
        await updateUserGroup(editModel.id, body)
      } else {
        await createUserGroup({ ...body, name })
      }
      message.success(t('views.common.saveSuccess'))
      drawerOpen.value = false
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  onMounted(() => {
    load()
    loadTypes()
  })
</script>

<style lang="less" scoped>
  .mac-group__toolbar {
    margin-bottom: 12px;
  }

  .mac-group__tip {
    margin-top: 16px;
  }

  .mac-group__danger {
    color: #ff4d4f;
  }

  .mac-group__hint {
    margin-bottom: 8px;
    color: rgba(0, 0, 0, 0.45);
    font-size: 12px;
  }

  .mac-group__perm-bar {
    margin-bottom: 8px;
  }

  .mac-group__perm-row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 4px 8px;
    padding: 6px 0;
    border-bottom: 1px solid #f0f0f0;
  }

  .mac-group__perm-type {
    min-width: 200px;
  }

  .mac-group__perm-label {
    color: rgba(0, 0, 0, 0.45);
  }
</style>
