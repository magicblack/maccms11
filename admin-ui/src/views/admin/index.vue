<template>
  <MacPageShell :title="$t('views.admin.admin')" :loading="loading" :show-footer="false">
    <div class="mac-admin__toolbar">
      <div class="mac-flex-wrap">
        <a-input
          v-model:value="filters.name"
          allow-clear
          :placeholder="$t('views.admin.searchAccount')"
          style="width: 200px"
          data-testid="admin-search-input"
          @press-enter="search"
        />
        <a-select
          v-model:value="filters.status"
          allow-clear
          :placeholder="$t('views.admin.accountStatus')"
          style="width: 120px"
          :options="ADMIN_STATUS_OPTIONS"
          data-testid="admin-filter-status"
          @change="search"
        />
        <a-button type="primary" data-testid="admin-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
        <a-button type="primary" data-testid="admin-add-btn" @click="openCreate">
          <template #icon><PlusOutlined /></template>
          {{ $t('views.common.create') }}
        </a-button>
        <a-button
          danger
          data-testid="admin-batch-del-btn"
          :disabled="!selectedKeys.length"
          @click="batchRemove"
        >
          {{ $t('views.admin.deleteCheck') }}
        </a-button>
      </div>
    </div>

    <a-table
      data-testid="admin-table"
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :row-selection="rowSelection"
      row-key="admin_id"
      size="small"
      :scroll="{ x: 1140 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'admin_status'">
          <a-switch
            :checked="Number(record.admin_status) === 1"
            :disabled="record.admin_id === currentAdminId"
            @change="(v: boolean) => toggleStatus(asRow(record), v)"
          />
        </template>
        <template v-else-if="column.key === 'admin_auth'">
          <span v-if="isSuperAuth(record.admin_auth)">{{ $t('views.admin.allPermission') }}</span>
          <span v-else-if="!record.admin_auth.length" class="mac-admin__muted">{{ $t('views.admin.k72cc45') }}</span>
          <template v-else>
            <a-tag v-for="code in record.admin_auth.slice(0, 2)" :key="code">{{ code }}</a-tag>
            <span v-if="record.admin_auth.length > 2" class="mac-admin__muted">
              {{ $t('views.admin.authMoreCount', { n: record.admin_auth.length }) }}
            </span>
          </template>
        </template>
        <template v-else-if="column.key === 'admin_last_login_time'">
          {{ formatTime(record.admin_last_login_time) }}
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small">
            <a data-testid="admin-edit-link" @click="openEdit(asRow(record))">{{ $t('views.common.edit') }}</a>
            <a
              class="mac-admin__danger"
              data-testid="admin-del-link"
              :disabled="record.admin_id === currentAdminId"
              @click="removeOne(asRow(record))"
            >
              {{ $t('views.common.delete') }}
            </a>
          </a-space>
        </template>
      </template>
    </a-table>

    <a-drawer
      v-model:open="drawerOpen"
      :title="editModel.admin_id ? $t('views.admin.editAdmin') : $t('views.admin.addAdmin')"
      width="560"
      destroy-on-close
      @close="resetDrawer"
    >
      <a-form layout="vertical" :model="editModel" data-testid="admin-edit-form">
        <a-form-item :label="$t('views.admin.account')" required>
          <a-input v-model:value="editModel.admin_name" data-testid="admin-name" />
        </a-form-item>
        <a-form-item :label="editModel.admin_id ? $t('views.admin.newPassword') : $t('views.admin.password')" :required="!editModel.admin_id">
          <a-input-password
            v-model:value="password"
            :placeholder="editModel.admin_id ? $t('views.admin.keepPasswordHint') : adminPasswordRule()"
            data-testid="admin-pwd"
          />
        </a-form-item>
        <a-form-item :label="$t('views.common.status')">
          <a-radio-group
            v-model:value="editModel.admin_status"
            :disabled="editModel.admin_id === currentAdminId"
            data-testid="admin-status"
          >
            <a-radio v-for="opt in ADMIN_STATUS_OPTIONS" :key="opt.value" :value="opt.value">
              {{ opt.label }}
            </a-radio>
          </a-radio-group>
        </a-form-item>
        <a-form-item :label="$t('views.admin.k00d6c1')" data-testid="admin-auth">
          <a-checkbox
            v-model:checked="authAll"
            :disabled="editModel.admin_id === currentAdminId"
            data-testid="admin-auth-all"
          >
            {{ $t('views.admin.allPermission') }}
          </a-checkbox>
          <template v-if="!authAll">
            <a-input-search
              v-model:value="authSearch"
              allow-clear
              class="mac-admin__auth-search"
              :placeholder="$t('views.admin.searchPermission')"
              data-testid="admin-auth-search"
            />
            <div class="mac-admin__muted">
              {{ $t('views.admin.selectedPermissionCount', { n: checkedPoints.length, total: permissionTotal }) }}
            </div>
            <a-tree
              :checked-keys="treeCheckedKeys"
              checkable
              check-strictly
              :tree-data="permissionTree"
              :disabled="editModel.admin_id === currentAdminId"
              :height="360"
              class="mac-admin__auth-tree"
              data-testid="admin-auth-tree"
              @check="onTreeCheck"
            />
          </template>
        </a-form-item>
      </a-form>
      <template #footer>
        <a-space>
          <a-button @click="drawerOpen = false">{{ $t('views.common.cancel') }}</a-button>
          <a-button type="primary" data-testid="admin-save-btn" :loading="saving" @click="submitDrawer">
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
  import { PlusOutlined } from '@ant-design/icons-vue'
  import dayjs from 'dayjs'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import {
    adminPasswordRule,
    ADMIN_STATUS_OPTIONS,
    createAdmin,
    fetchAdminList,
    fetchCurrentAdmin,
    removeAdmin,
    updateAdmin,
    updateAdminPassword,
    updateAdminStatus,
    fetchPermissionCatalog,
    type AdminRow,
    type PermissionGroup,
  } from '@/api/admin'
  import { useI18n } from '@/hooks/useI18n'
  import { useLocaleStoreWithOut } from '@/store/modules/locale'

  const { t } = useI18n()

  defineOptions({ name: 'AdminIndexPage' })

  const loading = ref(false)
  const saving = ref(false)
  const rows = ref<AdminRow[]>([])
  const selectedKeys = ref<number[]>([])
  const drawerOpen = ref(false)
  const password = ref('')
  const currentAdminId = ref(0)

  // 权限勾选树：模块 → 权限点。
  const permissionGroups = ref<PermissionGroup[]>([])
  const permissionTotal = ref(0)
  const authAll = ref(false)
  const authSearch = ref('')
  /**
   * 已选权限点。不用 a-tree 自带的父子联动：搜索过滤后树里只剩匹配项，联动会按「当前可见的树」重算勾选结果，
   * 把被过滤掉的已选点一并丢掉。这里自己维护集合，点击时只增删可见的点（`onTreeCheck`），树用 check-strictly 只负责显示。
   */
  const checkedPoints = ref<string[]>([])
  /** 不在目录里的旧值（目录加载失败或历史遗留）原样保留，不因为树里没有就被静默丢掉。 */
  const unknownAuth = ref<string[]>([])
  const groupKey = (key: string) => `group:${key}`
  const permissionTree = computed(() => {
    const keyword = authSearch.value.trim().toLowerCase()
    return permissionGroups.value
      .map((group) => ({
        title: group.name,
        key: groupKey(group.key),
        children: group.points
          .filter((p) => !keyword || p.name.toLowerCase().includes(keyword) || p.point.includes(keyword))
          .map((p) => ({ title: `${p.name}（${p.point}）`, key: p.point })),
      }))
      .filter((group) => group.children.length > 0)
  })
  const treeCheckedKeys = computed(() => {
    const selected = new Set(checkedPoints.value)
    const checked: string[] = []
    const halfChecked: string[] = []
    for (const group of permissionTree.value) {
      const hit = group.children.filter((c) => selected.has(c.key)).length
      if (hit > 0 && hit === group.children.length) checked.push(group.key)
      else if (hit > 0) halfChecked.push(group.key)
      checked.push(...group.children.filter((c) => selected.has(c.key)).map((c) => c.key))
    }
    return { checked, halfChecked }
  })

  function onTreeCheck(_keys: unknown, info: { node: { key: string | number } }) {
    const key = String(info.node.key)
    const group = permissionTree.value.find((g) => g.key === key)
    const targets = group ? group.children.map((c) => c.key) : [key]
    const selected = new Set(checkedPoints.value)
    const allOn = targets.every((k) => selected.has(k))
    for (const k of targets) {
      if (allOn) selected.delete(k)
      else selected.add(k)
    }
    checkedPoints.value = [...selected]
  }

  const filters = reactive({ name: '', status: undefined as number | undefined })
  const pager = reactive({ page: 1, limit: 20, total: 0 })

  const editModel = reactive<AdminRow>({
    admin_id: 0,
    admin_name: '',
    admin_status: 1,
    admin_auth: [],
    admin_lang: '',
    admin_last_login_time: null,
    admin_last_login_ip: '',
    admin_login_num: 0,
  })

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'admin_id', key: 'admin_id', width: 72 },
    { title: t('views.admin.account'), dataIndex: 'admin_name', key: 'admin_name', width: 160 },
    { title: t('views.common.status'), key: 'admin_status', width: 90 },
    { title: t('views.admin.k00d6c1'), key: 'admin_auth', width: 260 },
    { title: t('views.admin.k39b4f2'), key: 'admin_last_login_time', width: 170 },
    { title: t('views.admin.k5f6d5e'), dataIndex: 'admin_last_login_ip', key: 'admin_last_login_ip', width: 140 },
    { title: t('views.admin.k0f06f4'), dataIndex: 'admin_login_num', key: 'admin_login_num', width: 90 },
    { title: t('views.common.action'), key: 'action', width: 120, fixed: 'right' as const },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.admin.total', { n }),
  }))

  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    getCheckboxProps: (record: AdminRow) => ({
      disabled: record.admin_id === currentAdminId.value,
    }),
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => Number(k))
    },
  }))

  /** 表格插槽给出的 record 是宽松类型，这里收敛成行类型 */
  const asRow = (record: unknown) => record as AdminRow

  /** `*` 表示全部权限 */
  function isSuperAuth(auth: string[]) {
    return Array.isArray(auth) && auth.includes('*')
  }

  function formatTime(value?: string | null) {
    if (!value) return '—'
    const d = dayjs(value)
    return d.isValid() ? d.format('YYYY-MM-DD HH:mm:ss') : value
  }

  async function loadPermissions() {
    try {
      const lang = useLocaleStoreWithOut().getLocale
      const catalog = await fetchPermissionCatalog(lang)
      permissionGroups.value = catalog.groups
      permissionTotal.value = catalog.total
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.admin.loadPermissionFailed'))
    }
  }

  function collectAuth(): string[] {
    if (authAll.value) return ['*']
    return Array.from(new Set([...checkedPoints.value, ...unknownAuth.value]))
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchAdminList({
        page: pager.page,
        per_page: pager.limit,
        name: filters.name.trim(),
        status: filters.status,
      })
      rows.value = data.items
      pager.total = data.total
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

  async function toggleStatus(record: AdminRow, enabled: boolean) {
    try {
      await updateAdminStatus(record.admin_id, enabled ? 1 : 0)
      message.success(t('views.admin.alreadyUpdate'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    }
  }

  function removeOne(record: AdminRow) {
    Modal.confirm({
      title: t('views.admin.confirmDeleteAdmin', { name: record.admin_name }),
      okType: 'danger',
      onOk: async () => {
        await removeAdmin(record.admin_id)
        message.success(t('views.admin.alreadyDelete'))
        await load()
      },
    })
  }

  function batchRemove() {
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    Modal.confirm({
      title: t('views.admin.confirmDeleteSelectedAdmin', { n: ids.length }),
      okType: 'danger',
      onOk: async () => {
        await Promise.all(ids.map((id) => removeAdmin(id)))
        message.success(t('views.admin.alreadyDelete'))
        await load()
      },
    })
  }

  function resetDrawer() {
    password.value = ''
    authAll.value = false
    authSearch.value = ''
    checkedPoints.value = []
    unknownAuth.value = []
    Object.assign(editModel, {
      admin_id: 0,
      admin_name: '',
      admin_status: 1,
      admin_auth: [],
      admin_lang: '',
      admin_last_login_time: null,
      admin_last_login_ip: '',
      admin_login_num: 0,
    })
  }

  function openCreate() {
    resetDrawer()
    drawerOpen.value = true
  }

  function openEdit(record: AdminRow) {
    resetDrawer()
    Object.assign(editModel, record)
    editModel.admin_auth = [...record.admin_auth]
    authAll.value = isSuperAuth(record.admin_auth)
    const known = new Set(permissionGroups.value.flatMap((g) => g.points.map((p) => p.point)))
    checkedPoints.value = record.admin_auth.filter((code) => known.has(code))
    unknownAuth.value = record.admin_auth.filter((code) => code !== '*' && !known.has(code))
    drawerOpen.value = true
  }

  async function submitDrawer() {
    const name = editModel.admin_name.trim()
    if (!name) {
      message.warning(t('views.admin.pleaseFillAccount'))
      return
    }
    if (!editModel.admin_id && !password.value) {
      message.warning(t('views.admin.pleaseFillPassword'))
      return
    }
    const auth = collectAuth()
    saving.value = true
    try {
      if (editModel.admin_id) {
        const isSelf = editModel.admin_id === currentAdminId.value
        await updateAdmin(editModel.admin_id, isSelf ? { name } : { name, auth })
        if (!isSelf) await updateAdminStatus(editModel.admin_id, editModel.admin_status)
        if (password.value) await updateAdminPassword(editModel.admin_id, password.value)
      } else {
        await createAdmin({
          name,
          password: password.value,
          status: editModel.admin_status,
          auth,
        })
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

  onMounted(async () => {
    try {
      const me = await fetchCurrentAdmin()
      currentAdminId.value = me.id
    } catch {
      /* 拿不到自身信息不影响列表展示 */
    }
    await Promise.all([load(), loadPermissions()])
  })
</script>

<style lang="less" scoped>
  .mac-admin__toolbar {
    margin-bottom: 12px;
  }

  .mac-admin__danger {
    color: #ff4d4f;
  }

  .mac-admin__muted {
    color: var(--mac-admin-muted);
  }

  .mac-admin__auth-search {
    margin: 8px 0 4px;
  }

  .mac-admin__auth-tree {
    margin-top: 6px;
    border: 1px solid var(--mac-admin-border, #f0f0f0);
    border-radius: 6px;
    padding: 4px;
  }
</style>
