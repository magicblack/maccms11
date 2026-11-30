<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-role__toolbar">
      <div class="mac-flex-wrap mac-role__filters">
        <a-select
          v-model:value="filters.status"
          allow-clear
          :placeholder="$t('views.role.auditStatus')"
          style="width: 120px"
          :options="ROLE_STATUS_OPTIONS"
          data-testid="role-filter-status"
        />
        <a-select
          v-model:value="filters.level"
          allow-clear
          :placeholder="$t('views.role.recommend')"
          style="width: 120px"
          :options="ROLE_LEVEL_OPTIONS"
          data-testid="role-filter-level"
        />
        <a-select
          v-model:value="filters.pic"
          allow-clear
          :placeholder="$t('views.role.image')"
          style="width: 120px"
          :options="ROLE_PIC_OPTIONS"
          data-testid="role-filter-pic"
        />
        <a-input
          v-model:value="filters.rid"
          allow-clear
          :placeholder="$t('views.role.videoId')"
          style="width: 100px"
          data-testid="role-filter-rid"
        />
        <a-input
          v-model:value="filters.wd"
          allow-clear
          :placeholder="$t('views.role.searchRoleName')"
          style="width: 220px"
          data-testid="role-search-input"
          @press-enter="search"
        />
        <a-button type="primary" data-testid="role-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
      </div>

      <div class="mac-flex-wrap mac-role__actions">
        <ImageLocalizeButton :mid="9" testid-prefix="role" />
        <a-button type="primary" data-testid="role-add-btn" @click="openCreate">
          <template #icon><PlusOutlined /></template>
          {{ $t('views.common.add') }}
        </a-button>
        <a-button danger data-testid="role-batch-del-btn" :disabled="!selectedKeys.length" @click="batchRemove">
          {{ $t('views.role.deleteCheck') }}
        </a-button>
        <a-button :disabled="!selectedKeys.length" @click="batchStatus('1')">{{ $t('views.role.auditPass') }}</a-button>
        <a-button :disabled="!selectedKeys.length" @click="batchStatus('0')">{{ $t('views.role.cancelAudit') }}</a-button>
        <a-dropdown :disabled="!selectedKeys.length">
          <a-button :disabled="!selectedKeys.length" data-testid="role-row-field-menu">
            {{ $t('components.rowFields.menu') }} <DownOutlined />
          </a-button>
          <template #overlay>
            <a-menu @click="onRowFieldMenu">
              <a-menu-item v-for="k in ROLE_ROW_FIELDS" :key="k" :data-testid="`role-row-field-${k}`">
                {{ k === 'hits' ? $t('components.rowFields.popularity') : $t(`components.rowFields.${k}`) }}
              </a-menu-item>
            </a-menu>
          </template>
        </a-dropdown>
        <RowFieldModal
          v-model:open="rowFieldOpen"
          :kind="rowFieldKind"
          :title="rowFieldTitle"
          :on-submit="submitRowField"
        />
      </div>
    </div>

    <a-table
      data-testid="role-table"
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :row-selection="rowSelection"
      row-key="role_id"
      size="small"
      :scroll="{ x: 1000 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'vod_name'">
          <a v-if="record.vod_link" :href="record.vod_link" target="_blank" rel="noopener" data-testid="role-vod-link">[{{ record.vod_name }}]</a>
          <span v-else>{{ record.vod_name || '—' }}</span>
        </template>
        <template v-else-if="column.key === 'role_name'">
          <span>{{ record.role_name }}</span>
          <a-tag v-if="Number(record.role_status) === 0" color="red" style="margin-left: 6px">{{ $t('views.role.unAudit') }}</a-tag>
        </template>
        <template v-else-if="column.key === 'role_level'">
          <a-tag color="orange">{{ record.role_level }}</a-tag>
        </template>
        <template v-else-if="column.key === 'role_time'">
          {{ formatTime(record.role_time) }}
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small">
            <a @click="openEdit((record as RoleRow))">{{ $t('views.common.edit') }}</a>
            <a class="mac-role__danger" data-testid="role-del-link" @click="removeOne((record as RoleRow))">{{ $t('views.common.delete') }}</a>
          </a-space>
        </template>
      </template>
    </a-table>

    <a-drawer
      v-model:open="drawerOpen"
      :title="editModel.role_id ? $t('views.role.editRole') : $t('views.role.addRole')"
      width="720"
      destroy-on-close
      @close="resetDrawer"
    >
      <a-tabs v-model:active-key="drawerTab">
      <a-tab-pane key="base" :tab="$t('views.role.editRole')">
      <a-form layout="vertical" :model="editModel" data-testid="role-edit-form">
        <a-form-item :label="$t('views.role.belongVideoId')" required>
          <a-input v-model:value="editModel.role_rid" data-testid="role-rid" />
        </a-form-item>
        <a-form-item v-if="editModel.vod_name" :label="$t('views.role.belongVideoName')">
          <a-input :value="editModel.vod_name" readonly data-testid="role-vod-name" />
        </a-form-item>
        <a-form-item :label="$t('views.role.roleName')" required>
          <a-input v-model:value="editModel.role_name" data-testid="role-name" />
        </a-form-item>
        <a-form-item :label="$t('views.role.playedActor')">
          <a-input v-model:value="editModel.role_actor" data-testid="role-actor" />
        </a-form-item>
        <a-row :gutter="16">
          <a-col :span="8">
            <a-form-item :label="$t('views.common.status')">
              <div
                data-testid="role-status"
                :data-option-labels="ROLE_STATUS_OPTIONS.map((o) => o.label).join('|')"
              >
                <a-select v-model:value="editModel.role_status" :options="ROLE_STATUS_OPTIONS" style="width: 100%" />
              </div>
            </a-form-item>
          </a-col>
          <a-col :span="8">
            <a-form-item :label="$t('views.role.recommend')">
              <div
                data-testid="role-level"
                :data-option-labels="ROLE_LEVEL_OPTIONS.map((o) => o.label).join('|')"
              >
                <a-select v-model:value="editModel.role_level" :options="ROLE_LEVEL_OPTIONS" style="width: 100%" />
              </div>
            </a-form-item>
          </a-col>
          <a-col :span="8">
            <a-form-item :label="$t('views.role.lock')">
              <div
                data-testid="role-lock"
                :data-option-labels="ROLE_LOCK_OPTIONS.map((o) => o.label).join('|')"
              >
                <a-select v-model:value="editModel.role_lock" :options="ROLE_LOCK_OPTIONS" style="width: 100%" />
              </div>
            </a-form-item>
          </a-col>
        </a-row>
        <a-form-item :label="$t('views.role.coverImage')">
          <a-input v-model:value="editModel.role_pic" />
        </a-form-item>
        <a-form-item :label="$t('views.role.intro')">
          <a-textarea v-model:value="editModel.role_blurb" :rows="3" />
        </a-form-item>
      </a-form>
      </a-tab-pane>
      <a-tab-pane key="i18n" :tab="$t('components.contentI18n.tabTitle')">
        <ContentI18nPane v-model="i18nModel" type="role" :source="i18nSource" test-id-prefix="role" />
      </a-tab-pane>
      </a-tabs>
      <template #footer>
        <a-space>
          <a-button @click="drawerOpen = false">{{ $t('views.common.cancel') }}</a-button>
          <a-checkbox v-if="editModel.role_id" v-model:checked="uptimeChecked" data-testid="role-uptime">{{ $t('views.common.updateTime') }}</a-checkbox>
          <a-button type="primary" data-testid="role-save-btn" :loading="saving" @click="submitDrawer">{{ $t('views.common.save') }}</a-button>
        </a-space>
      </template>
    </a-drawer>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { useRoute } from 'vue-router'
  import { Modal, message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import { DownOutlined, PlusOutlined } from '@ant-design/icons-vue'
  import RowFieldModal, { type RowFieldKind, type RowFieldPayload } from '@/components/rowFields/RowFieldModal.vue'
  import { useRowField } from '@/components/rowFields/useRowField'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import ImageLocalizeButton from '@/components/imageLocalize/ImageLocalizeButton.vue'
  import {
    ROLE_LEVEL_OPTIONS,
    ROLE_LOCK_OPTIONS,
    ROLE_PIC_OPTIONS,
    ROLE_STATUS_OPTIONS,
    deleteRoles,
    fetchRoleInfo,
    fetchRoleList,
    patchRoleField,
    saveRole,
    type RoleRow,
  } from '@/api/role'
  import { useI18n } from '@/hooks/useI18n'
  import ContentI18nPane from '@/components/mac/ContentI18nPane.vue'
  import { changedI18n, cloneI18n, normalizeI18n, type ContentI18nMap } from '@/api/contentI18n'

  const { t } = useI18n()

  defineOptions({ name: 'RoleIndexPage' })

  const pageTitle = computed(() => t('views.role.roleLib'))
  const loading = ref(false)
  const saving = ref(false)
  const rows = ref<RoleRow[]>([])
  const selectedKeys = ref<number[]>([])
  const drawerOpen = ref(false)

  // ：v10「更新时间」勾选，缺省勾选；不勾选时保存不刷新更新时间。
  const uptimeChecked = ref(true)
  const editModel = reactive({
    role_id: 0,
    role_rid: 0,
    role_name: '',
    role_actor: '',
    role_status: 1,
    role_level: 0,
    role_lock: 0,
    role_pic: '',
    role_blurb: '',
    role_en: '',
    vod_name: '',
  })

  // ：抽屉的多语言页签；保存只提交与加载时不同的语言
  const drawerTab = ref('base')
  const i18nModel = ref<ContentI18nMap>({})
  let i18nOriginal: ContentI18nMap = {}
  const roleContent = ref('')
  const i18nSource = computed(() => ({
    name: editModel.role_name,
    remarks: editModel.role_blurb,
    content: roleContent.value,
  }))

  const route = useRoute()

  const filters = reactive({
    status: undefined as string | undefined,
    level: undefined as string | undefined,
    pic: undefined as string | undefined,
    rid: '',
    wd: '',
  })

  const pager = reactive({ page: 1, limit: 20, total: 0 })

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'role_id', key: 'role_id', width: 72 },
    { title: t('views.role.video'), key: 'vod_name', width: 160 },
    { title: t('views.role.role'), key: 'role_name', width: 180 },
    { title: t('views.role.actor'), dataIndex: 'role_actor', key: 'role_actor', width: 120 },
    { title: t('views.role.popularity'), dataIndex: 'role_hits', key: 'role_hits', width: 80 },
    { title: t('views.role.recommend'), key: 'role_level', width: 72 },
    { title: t('views.role.updateTime'), key: 'role_time', width: 160 },
    { title: t('views.common.action'), key: 'action', width: 120, fixed: 'right' as const },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.role.total', { n }),
  }))

  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => Number(k))
    },
  }))

  function formatTime(ts?: number) {
    if (!ts) return '-'
    const d = new Date(ts * 1000)
    const pad = (n: number) => String(n).padStart(2, '0')
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}`
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchRoleList({
        page: pager.page,
        limit: pager.limit,
        wd: filters.wd.trim(),
        status: filters.status,
        level: filters.level,
        pic: filters.pic,
        rid: filters.rid.trim() || undefined,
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
    drawerTab.value = 'base'
    i18nOriginal = {}
    i18nModel.value = {}
    roleContent.value = ''
    Object.assign(editModel, {
      role_id: 0,
      role_rid: 0,
      role_name: '',
      role_actor: '',
      role_status: 1,
      role_level: 0,
      role_lock: 0,
      role_pic: '',
      role_blurb: '',
      role_en: '',
      vod_name: '',
    })
  }

  /** 路由查询参数 `rid`（v10 `role/info?rid=5`）：新建时预填所属影片 */
  function routeRid(): number {
    const rid = Number(route.query.rid ?? 0)
    return Number.isInteger(rid) && rid > 0 ? rid : 0
  }

  function openCreate() {
    resetDrawer()
    uptimeChecked.value = true
    editModel.role_rid = routeRid()
    drawerOpen.value = true
  }

  async function openEdit(record: RoleRow) {
    resetDrawer()
    try {
      const data = await fetchRoleInfo(record.role_id)
      Object.assign(editModel, data.info || record)
      i18nOriginal = normalizeI18n('role', data.i18n)
      i18nModel.value = cloneI18n(i18nOriginal)
      roleContent.value = data.content ?? ''
    } catch {
      Object.assign(editModel, record)
    }
    uptimeChecked.value = true
    drawerOpen.value = true
  }

  async function submitDrawer() {
    if (!String(editModel.role_name || '').trim()) {
      message.warning(t('views.role.pleaseFillRoleName'))
      return
    }
    saving.value = true
    try {
      await saveRole({ ...editModel, uptime: uptimeChecked.value ? 1 : 0, i18n: changedI18n('role', i18nOriginal, i18nModel.value) })
      message.success(t('views.common.saveSuccess'))
      drawerOpen.value = false
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  function batchRemove() {
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    Modal.confirm({
      title: t('views.role.confirmDeleteSelectedRole'),
      okType: 'danger',
      onOk: async () => {
        await deleteRoles(ids)
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  function removeOne(record: RoleRow) {
    Modal.confirm({
      title: t('views.role.confirmDeleteRole', { name: record.role_name }),
      okType: 'danger',
      onOk: async () => {
        await deleteRoles([record.role_id])
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  // ：勾选行快捷修改推荐与人气（v10 `Role.php:116-142`；状态已有按钮）
  const ROLE_ROW_FIELDS: RowFieldKind[] = ['level', 'hits']
  const { rowFieldOpen, rowFieldKind, rowFieldTitle, onRowFieldMenu } = useRowField('popularity')
  async function submitRowField(p: RowFieldPayload) {
    await patchRoleField([...selectedKeys.value], rowFieldKind.value === 'hits' ? 'role_hits' : 'role_level', p.value, p.range)
    await load()
  }

  async function batchStatus(status: '0' | '1') {
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    try {
      await patchRoleField(ids, 'role_status', status)
      message.success(status === '1' ? t('views.role.alreadyAudit') : t('views.role.alreadyCancelAudit'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    }
  }

  onMounted(() => {
    // `?rid=5`：列表只看该影片的角色；`&action=create`：直接打开新建并预填（v10 `role/info?rid=5` 的等价入口）
    const rid = routeRid()
    if (rid > 0) filters.rid = String(rid)
    load()
    if (rid > 0 && route.query.action === 'create') openCreate()
  })
</script>

<style lang="less" scoped>
  .mac-role__toolbar {
    display: flex;
    flex-direction: column;
    gap: 12px;
    margin-bottom: 12px;
  }

  .mac-role__danger {
    color: #ff4d4f;
  }
</style>
