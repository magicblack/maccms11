<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-type__toolbar">
      <div class="mac-flex-wrap">
        <a-button type="primary" data-testid="type-add-btn" @click="goCreate()">
          <template #icon><PlusOutlined /></template>
          {{ $t('views.common.add') }}
        </a-button>
        <a-button
          data-testid="type-batch-save-btn"
          :disabled="!selectedKeys.length"
          :loading="batchSaving"
          @click="batchSave"
        >
          {{ $t('views.type.saveCheck') }}
        </a-button>
        <a-button
          danger
          data-testid="type-batch-del-btn"
          :disabled="!selectedKeys.length"
          @click="batchRemove"
        >
          {{ $t('views.type.deleteCheck') }}
        </a-button>
        <a-button data-testid="type-move-btn" :disabled="!selectedKeys.length" @click="openMove">
          {{ $t('views.type.moveCheck') }}
        </a-button>
        <a-button :disabled="!selectedKeys.length" @click="batchStatus('1')">{{ $t('views.common.enable') }}</a-button>
        <a-button :disabled="!selectedKeys.length" @click="batchStatus('0')">{{ $t('views.common.disable') }}</a-button>
        <a-button :loading="dupLoading" data-testid="type-duplicates-btn" @click="openDuplicates">
          {{ $t('views.type.duplicatesTitle') }}
        </a-button>
      </div>
    </div>

    <a-modal
      v-model:open="moveOpen"
      :title="$t('views.type.moveTitle')"
      :confirm-loading="moving"
      data-testid="type-move-modal"
      @ok="runMove"
    >
      <a-alert type="info" show-icon :message="$t('views.type.moveHint')" style="margin-bottom: 12px" />
      <a-form layout="vertical">
        <a-form-item :label="$t('views.type.moveTarget')">
          <a-select
            v-model:value="moveTarget"
            data-testid="type-move-target"
            show-search
            option-filter-prop="label"
            :options="moveTargetOptions"
          />
        </a-form-item>
      </a-form>
    </a-modal>

    <a-modal
      v-model:open="dupOpen"
      :title="$t('views.type.duplicatesTitle')"
      width="880"
      :confirm-loading="dupCleaning"
      :ok-text="$t('views.type.duplicatesRun')"
      :ok-button-props="{ danger: true, disabled: dupGroups.length === 0 }"
      @ok="runDuplicates"
    >
      <div data-testid="type-duplicates-modal">
        <a-alert type="warning" show-icon :message="$t('views.type.duplicatesHint')" class="mac-type__dup-hint" />
        <a-empty v-if="!dupLoading && !dupGroups.length" :description="$t('views.type.duplicatesEmpty')" />
        <div v-for="(group, gi) in dupGroups" :key="`dup-${gi}`" class="mac-type__dup-group">
          <div class="mac-type__dup-head">
            <b>{{ group.name }}</b>
            <span class="mac-type__dup-meta">{{ midLabel(group.mid) }} · {{ $t('views.type.duplicatesParent', { pid: group.pid }) }} · {{ $t('views.type.duplicatesCount', { n: group.items.length }) }}</span>
          </div>
          <a-table
            :columns="dupColumns"
            :data-source="group.items"
            :pagination="false"
            row-key="id"
            size="small"
            :data-testid="`type-duplicates-group-${gi}`"
          >
            <template #bodyCell="{ column, record }">
              <template v-if="column.key === 'keep'">
                <a-radio :checked="dupKeep[gi] === record.id" @change="dupKeep[gi] = record.id" />
              </template>
              <template v-else-if="column.key === 'maintained'">
                <a-tag v-if="record.maintained" color="green">{{ $t('views.type.duplicatesMaintained') }}</a-tag>
                <span v-else>—</span>
              </template>
              <template v-else-if="column.key === 'recommend'">
                <a-tag v-if="record.id === group.recommended_keep" color="blue">{{ $t('views.type.duplicatesRecommend') }}</a-tag>
              </template>
            </template>
          </a-table>
        </div>
      </div>
    </a-modal>

    <a-table
      :columns="columns"
      :data-source="treeRows"
      :pagination="false"
      :row-selection="rowSelection"
      :expanded-row-keys="expandedKeys"
      row-key="type_id"
      size="small"
      :scroll="{ x: 1280 }"
      children-column-name="children"
      @expand="onExpand"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'label'">
          <span class="mac-type__label">
            {{ record.type_id }}、{{ record.type_name }}
            <a-tag color="blue">{{ record.cc ?? 0 }}</a-tag>
          </span>
        </template>
        <template v-else-if="column.key === 'type_status'">
          <a-switch
            :checked="Number(record.type_status) === 1"
            :checked-children="$t('views.type.onText')"
            :un-checked-children="$t('views.type.offText')"
            size="small"
            @change="(v: boolean) => toggleStatus((record as EditableType), v)"
          />
        </template>
        <template v-else-if="column.key === 'type_mid'">
          <a-tag>{{ midLabel(record.type_mid) }}</a-tag>
        </template>
        <template v-else-if="column.key === 'type_sort'">
          <a-input-number v-model:value="record.type_sort" :min="0" size="small" style="width: 72px" />
        </template>
        <template v-else-if="column.key === 'type_name'">
          <a-input v-model:value="record.type_name" size="small" />
        </template>
        <template v-else-if="column.key === 'type_en'">
          <a-input v-model:value="record.type_en" size="small" />
        </template>
        <template v-else-if="column.key === 'type_tpl'">
          <a-input
            v-model:value="record.type_tpl"
            size="small"
            :placeholder="TYPE_TPL_DEFAULTS.type_tpl"
          />
        </template>
        <template v-else-if="column.key === 'type_tpl_list'">
          <a-input
            v-model:value="record.type_tpl_list"
            size="small"
            :placeholder="TYPE_TPL_DEFAULTS.type_tpl_list"
          />
        </template>
        <template v-else-if="column.key === 'type_tpl_detail'">
          <a-input
            v-model:value="record.type_tpl_detail"
            size="small"
            :placeholder="TYPE_TPL_DEFAULTS.type_tpl_detail"
          />
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small">
            <a @click="goEdit((record as EditableType))">{{ $t('views.common.edit') }}</a>
            <a v-if="Number(record.type_pid) === 0" @click="goCreate(record.type_id, Number(record.type_mid))">{{ $t('views.type.ka0a960') }}</a>
            <a class="mac-type__danger" @click="removeOne((record as EditableType))">{{ $t('views.common.delete') }}</a>
          </a-space>
        </template>
      </template>
    </a-table>

  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import { Modal, message } from 'ant-design-vue'
  import { PlusOutlined } from '@ant-design/icons-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import {
    batchSaveTypes,
    cleanTypeDuplicates,
    deleteTypes,
    fetchTypeDuplicates,
    fetchTypeList,
    midLabel,
    moveTypeContent,
    patchTypeStatus,
    type TypeDuplicateGroup,
    type TypeRow,
  } from '@/api/type'
  import { TYPE_TPL_DEFAULTS, typeRouteBase, withTypeTplDefaults } from './typeForm'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'TypeIndexPage' })

  type EditableType = TypeRow & {
    type_sort: number
    type_mid: number
    type_status: number
    type_pid: number
    children?: EditableType[]
  }

  const route = useRoute()
  const router = useRouter()
  const pageTitle = computed(() => t('views.type.categoryManage'))
  const loading = ref(false)
  const batchSaving = ref(false)
  const treeRows = ref<EditableType[]>([])
  const selectedKeys = ref<number[]>([])
  const expandedKeys = ref<(string | number)[]>([])

  const columns = computed(() => [
    { title: t('views.type.category'), key: 'label', width: 220 },
    { title: t('views.common.status'), key: 'type_status', width: 90 },
    { title: t('views.type.kfac54c'), key: 'type_mid', width: 80 },
    { title: t('views.common.sort'), key: 'type_sort', width: 90 },
    { title: t('views.common.name'), key: 'type_name', width: 140 },
    { title: t('views.type.k6dc7a7'), key: 'type_en', width: 120 },
    { title: t('views.type.categoryTemplate'), key: 'type_tpl', width: 120 },
    { title: t('views.type.filterTemplate'), key: 'type_tpl_list', width: 120 },
    { title: t('views.type.k6bc730'), key: 'type_tpl_detail', width: 120 },
    { title: t('views.common.action'), key: 'action', width: 180, fixed: 'right' as const },
  ])

  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    checkStrictly: false,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => Number(k))
    },
  }))

  function normalizeRow(row: TypeRow): EditableType {
    const children = (row.children || []).map(normalizeRow)
    const base: EditableType = withTypeTplDefaults({
      ...row,
      type_id: Number(row.type_id),
      type_pid: Number(row.type_pid || 0),
      type_sort: Number(row.type_sort || 0),
      type_mid: Number(row.type_mid || 1),
      type_status: Number(row.type_status ?? 1),
      type_name: String(row.type_name || ''),
      type_en: String(row.type_en || ''),
      type_tpl: String(row.type_tpl || ''),
      type_tpl_list: String(row.type_tpl_list || ''),
      type_tpl_detail: String(row.type_tpl_detail || ''),
      type_tpl_play: String(row.type_tpl_play || ''),
      type_tpl_down: String(row.type_tpl_down || ''),
      type_logo: String(row.type_logo || ''),
      type_pic: String(row.type_pic || ''),
      type_jumpurl: String(row.type_jumpurl || ''),
      cc: Number(row.cc || 0),
    }) as EditableType
    // 空 children 会导致 Table 树形行为异常，叶子节点不挂该字段
    if (children.length) base.children = children
    return base
  }

  function flatten(rows: EditableType[]): EditableType[] {
    const out: EditableType[] = []
    for (const row of rows) {
      out.push(row)
      if (row.children?.length) out.push(...flatten(row.children))
    }
    return out
  }

  function collectExpandKeys(rows: EditableType[]): number[] {
    const keys: number[] = []
    for (const row of rows) {
      if (row.children?.length) {
        keys.push(row.type_id)
        keys.push(...collectExpandKeys(row.children))
      }
    }
    return keys
  }

  function onExpand(expanded: boolean, record: EditableType) {
    const id = record.type_id
    if (expanded) {
      if (!expandedKeys.value.includes(id)) expandedKeys.value = [...expandedKeys.value, id]
    } else {
      expandedKeys.value = expandedKeys.value.filter((k) => Number(k) !== id)
    }
  }

  /** 重复分类清理（两步：预览 → 按组选保留项 → 执行；后端把被删与重指向统计写 type_clean_backup） */
  const dupOpen = ref(false)
  const dupLoading = ref(false)
  const dupCleaning = ref(false)
  const dupGroups = ref<TypeDuplicateGroup[]>([])
  const dupKeep = ref<Record<number, number>>({})

  const dupColumns = computed(() => [
    { title: '', key: 'keep', width: 48 },
    { title: 'ID', dataIndex: 'id', key: 'id', width: 70 },
    { title: t('views.common.name'), dataIndex: 'en', key: 'en', width: 140 },
    { title: t('views.common.sort'), dataIndex: 'sort', key: 'sort', width: 70 },
    { title: t('views.type.duplicatesContent'), dataIndex: 'content_count', key: 'content_count', width: 90 },
    { title: t('views.type.duplicatesChildren'), dataIndex: 'child_count', key: 'child_count', width: 90 },
    { title: t('views.type.duplicatesMaintainedCol'), key: 'maintained', width: 90 },
    { title: t('views.type.duplicatesRecommendCol'), key: 'recommend', width: 90 },
  ])

  async function openDuplicates() {
    dupOpen.value = true
    dupLoading.value = true
    dupGroups.value = []
    dupKeep.value = {}
    try {
      const groups = await fetchTypeDuplicates()
      dupGroups.value = groups
      const keep: Record<number, number> = {}
      groups.forEach((g, i) => {
        keep[i] = g.recommended_keep
      })
      dupKeep.value = keep
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      dupLoading.value = false
    }
  }

  async function runDuplicates() {
    const actions = dupGroups.value
      .map((g, i) => ({
        keep_id: dupKeep.value[i],
        delete_ids: g.items.map((it) => it.id).filter((id) => id !== dupKeep.value[i]),
      }))
      .filter((a) => a.delete_ids.length > 0)
    if (!actions.length) {
      dupOpen.value = false
      return
    }
    // 契约上限：一次最多 100 个 action、每个 action 的 delete_ids 最多 100 个，超了整体 422。
    // 先把超长 delete_ids 拆成同 keep_id 的多个 action，再按 100 个一批依次提交；
    // 每批各自一个事务、各自一份备份，所以中途失败时前面的批次已生效，finally 里照常重载列表。
    const CLEAN_LIMIT = 100
    const split: typeof actions = []
    for (const a of actions) {
      for (let i = 0; i < a.delete_ids.length; i += CLEAN_LIMIT) {
        split.push({ keep_id: a.keep_id, delete_ids: a.delete_ids.slice(i, i + CLEAN_LIMIT) })
      }
    }
    dupCleaning.value = true
    const total = { deleted: 0, content: 0, children: 0 }
    const backups: number[] = []
    let finished = false
    try {
      for (let i = 0; i < split.length; i += CLEAN_LIMIT) {
        const res = await cleanTypeDuplicates(split.slice(i, i + CLEAN_LIMIT))
        total.deleted += res.deleted
        total.content += res.repointed_content
        total.children += res.repointed_children
        backups.push(res.backup_id)
      }
      finished = true
      message.success(
        t('views.type.duplicatesDone', {
          deleted: total.deleted,
          content: total.content,
          children: total.children,
          backup: backups.join(','),
        }),
      )
      dupOpen.value = false
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      dupCleaning.value = false
      // 失败时若已有批次生效，列表也要刷新，否则界面还显示已被清掉的分类
      if (finished || backups.length) await load()
    }
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchTypeList()
      treeRows.value = (data.list || []).map(normalizeRow)
      expandedKeys.value = collectExpandKeys(treeRows.value)
      selectedKeys.value = []
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  function selectedRows() {
    const set = new Set(selectedKeys.value)
    return flatten(treeRows.value).filter((row) => set.has(row.type_id))
  }

  async function batchSave() {
    const list = selectedRows()
    if (!list.length) return
    batchSaving.value = true
    try {
      await batchSaveTypes(list.map((row) => withTypeTplDefaults(row)))
      message.success(t('views.common.saveSuccess'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      batchSaving.value = false
    }
  }

  /** 转移内容：目标只能是与所选分类同模块、且不在所选里的分类 */
  const moveOpen = ref(false)
  const moving = ref(false)
  const moveTarget = ref<number | undefined>(undefined)
  const moveTargetOptions = computed(() => {
    const picked = selectedRows()
    const mids = new Set(picked.map((row) => row.type_mid))
    const ids = new Set(picked.map((row) => row.type_id))
    return flatten(treeRows.value)
      .filter((row) => mids.size === 1 && mids.has(row.type_mid) && !ids.has(row.type_id))
      .map((row) => ({ value: row.type_id, label: `${row.type_pid ? '├ ' : ''}${row.type_name} (#${row.type_id})` }))
  })

  function openMove() {
    moveTarget.value = undefined
    moveOpen.value = true
  }

  async function runMove() {
    if (!moveTarget.value) {
      message.warning(t('views.type.moveNeedTarget'))
      return
    }
    moving.value = true
    try {
      const res = await moveTypeContent([...selectedKeys.value], moveTarget.value)
      message.success(t('views.type.moveDone', { n: res.moved }))
      moveOpen.value = false
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      moving.value = false
    }
  }

  function batchRemove() {
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    Modal.confirm({
      title: t('views.type.k81119d'),
      okType: 'danger',
      onOk: async () => {
        await deleteTypes(ids)
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  function removeOne(record: EditableType) {
    Modal.confirm({
      title: t('views.type.confirmDeleteOne', { name: record.type_name }),
      okType: 'danger',
      onOk: async () => {
        await deleteTypes([record.type_id])
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  async function toggleStatus(record: EditableType, checked: boolean) {
    const next = checked ? '1' : '0'
    try {
      await patchTypeStatus([record.type_id], next)
      record.type_status = Number(next)
      message.success(t('views.type.alreadyUpdateStatus'))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    }
  }

  async function batchStatus(status: '0' | '1') {
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    try {
      await patchTypeStatus(ids, status)
      message.success(t('views.common.operateSuccess'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    }
  }

  function goCreate(pid = 0, mid?: number) {
    router.push({
      path: `${typeRouteBase(route.meta?.moduleKey)}/type/info`,
      query: {
        ...(pid ? { pid: String(pid) } : {}),
        ...(mid ? { mid: String(mid) } : {}),
      },
    })
  }

  function goEdit(record: EditableType) {
    router.push({
      path: `${typeRouteBase(route.meta?.moduleKey)}/type/info`,
      query: { id: String(record.type_id) },
    })
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-type__dup-hint {
    margin-bottom: 12px;
  }

  .mac-type__dup-group {
    margin-bottom: 18px;
  }

  .mac-type__dup-head {
    display: flex;
    align-items: baseline;
    gap: 8px;
    margin-bottom: 8px;
  }

  .mac-type__dup-meta {
    color: var(--mac-admin-muted, #64748b);
    font-size: 12px;
  }

  .mac-type__toolbar {
    margin-bottom: 12px;
  }

  .mac-type__label {
    display: inline-flex;
    gap: 6px;
    align-items: center;
  }

  .mac-type__danger {
    color: #ff4d4f;
  }
</style>
