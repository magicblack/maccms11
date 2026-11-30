<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-actor__toolbar">
      <div class="mac-flex-wrap mac-actor__filters">
        <a-select
          v-model:value="filters.type"
          allow-clear
          :placeholder="$t('views.actor.category')"
          style="width: 120px"
          :options="typeOptions"
          data-testid="actor-filter-type"
        />
        <a-select
          v-model:value="filters.status"
          allow-clear
          :placeholder="$t('views.actor.auditStatus')"
          style="width: 120px"
          :options="ACTOR_STATUS_OPTIONS"
          data-testid="actor-filter-status"
        />
        <a-select
          v-model:value="filters.level"
          allow-clear
          :placeholder="$t('views.actor.recommend')"
          style="width: 120px"
          :options="ACTOR_LEVEL_OPTIONS"
          data-testid="actor-filter-level"
        />
        <a-select
          v-model:value="filters.pic"
          allow-clear
          :placeholder="$t('views.actor.image')"
          style="width: 120px"
          :options="ACTOR_PIC_OPTIONS"
          data-testid="actor-filter-pic"
        />
        <a-input
          v-model:value="filters.wd"
          allow-clear
          :placeholder="$t('views.actor.searchName')"
          style="width: 220px"
          data-testid="actor-search-input"
          @press-enter="search"
        />
        <a-button type="primary" data-testid="actor-search-btn" @click="search">{{ $t('views.common.search') }}</a-button>
      </div>

      <div class="mac-flex-wrap mac-actor__actions">
        <ImageLocalizeButton :mid="8" testid-prefix="actor" />
        <a-button type="primary" data-testid="actor-add-btn" @click="openCreate">
          <template #icon><PlusOutlined /></template>
          {{ $t('views.common.add') }}
        </a-button>
        <a-button danger data-testid="actor-batch-del-btn" :disabled="!selectedKeys.length" @click="batchRemove">
          {{ $t('views.actor.deleteCheck') }}
        </a-button>
        <a-button :disabled="!selectedKeys.length" @click="batchStatus('1')">{{ $t('views.actor.auditPass') }}</a-button>
        <a-button :disabled="!selectedKeys.length" @click="batchStatus('0')">{{ $t('views.actor.cancelAudit') }}</a-button>
      </div>
    </div>

    <a-table
      data-testid="actor-table"
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :row-selection="rowSelection"
      row-key="id"
      size="small"
      :scroll="{ x: 1000 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'name'">
          <div class="mac-list-page__name-cell">
            <span
              v-if="listType(record.type_id)"
              class="mac-list-page__type-pill"
              :title="listType(record.type_id)"
            >
              {{ listType(record.type_id) }}
            </span>
            <span class="mac-list-page__name-text">{{ record.name }}</span>
            <a-tag v-if="Number(record.status) === 0" color="red">{{ $t('views.actor.unAudit') }}</a-tag>
          </div>
        </template>
        <template v-else-if="column.key === 'level'">
          <a-tag color="orange">{{ record.level }}</a-tag>
        </template>
        <template v-else-if="column.key === 'updated_at'">
          {{ formatUpdatedAt(record.updated_at) }}
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small">
            <a @click="openEdit(record)">{{ $t('views.common.edit') }}</a>
            <a class="mac-actor__danger" data-testid="actor-del-link" @click="removeOne(record)">{{ $t('views.common.delete') }}</a>
          </a-space>
        </template>
      </template>
    </a-table>

    <a-drawer
      v-model:open="drawerOpen"
      :title="editModel.id ? $t('views.actor.editActor') : $t('views.actor.addActor')"
      width="720"
      destroy-on-close
      @close="resetDrawer"
    >
      <a-tabs v-model:active-key="drawerTab">
      <a-tab-pane key="base" :tab="$t('views.actor.editActor')">
      <a-form layout="vertical" :model="editModel" data-testid="actor-edit-form">
        <a-form-item :label="$t('views.actor.category')" required>
          <a-select
            v-model:value="editModel.type_id"
            :options="typeOptions"
            :not-found-content="$t('views.actor.noActorType')"
            data-testid="actor-type"
          />
        </a-form-item>
        <a-form-item :label="$t('views.common.name')" required>
          <a-input v-model:value="editModel.name" data-testid="actor-name" />
        </a-form-item>
        <a-row :gutter="16">
          <a-col :span="6">
            <a-form-item :label="$t('views.common.status')">
              <div
                data-testid="actor-status"
                :data-option-labels="ACTOR_STATUS_OPTIONS.map((o) => o.label).join('|')"
              >
                <a-select v-model:value="editModel.status" :options="ACTOR_STATUS_OPTIONS" style="width: 100%" />
              </div>
            </a-form-item>
          </a-col>
          <a-col :span="6">
            <a-form-item :label="$t('views.actor.recommend')">
              <div
                data-testid="actor-level"
                :data-option-labels="ACTOR_LEVEL_OPTIONS.map((o) => o.label).join('|')"
              >
                <a-select v-model:value="editModel.level" :options="ACTOR_LEVEL_OPTIONS" style="width: 100%" />
              </div>
            </a-form-item>
          </a-col>
          <a-col :span="6">
            <a-form-item :label="$t('views.actor.lock')">
              <div
                data-testid="actor-lock"
                :data-option-labels="ACTOR_LOCK_OPTIONS.map((o) => o.label).join('|')"
              >
                <a-select v-model:value="editModel.is_locked" :options="ACTOR_LOCK_OPTIONS" style="width: 100%" />
              </div>
            </a-form-item>
          </a-col>
          <a-col :span="6">
            <a-form-item :label="$t('views.actor.k787b56')">
              <div
                data-testid="actor-sex"
                :data-option-labels="ACTOR_SEX_OPTIONS.map((o) => o.label).join('|')"
              >
                <a-select
                  v-model:value="editModel.sex"
                  :options="ACTOR_SEX_OPTIONS"
                  allow-clear
                  style="width: 100%"
                />
              </div>
            </a-form-item>
          </a-col>
        </a-row>
        <a-form-item :label="$t('views.actor.k2560b3')">
          <a-auto-complete v-model:value="editModel.area" :options="actorAreaOptions" data-testid="actor-area" />
        </a-form-item>
        <a-form-item :label="$t('views.actor.coverImage')">
          <a-input v-model:value="editModel.pic" data-testid="actor-pic" />
        </a-form-item>
        <a-form-item :label="$t('views.actor.intro')">
          <a-textarea v-model:value="editModel.blurb" :rows="3" data-testid="actor-blurb" />
        </a-form-item>
        <a-row :gutter="16">
          <a-col v-for="field in ACTOR_TEXT_FIELDS" :key="field" :span="12">
            <a-form-item :label="$t(`views.actor.field.${field}`)">
              <a-input v-model:value="editModel[field]" :data-testid="`actor-${field}`" />
            </a-form-item>
          </a-col>
        </a-row>
        <a-form-item :label="$t('views.actor.field.content')">
          <a-textarea v-model:value="editModel.content" :rows="6" data-testid="actor-content" />
        </a-form-item>
      </a-form>
      </a-tab-pane>
      <a-tab-pane key="i18n" :tab="$t('components.contentI18n.tabTitle')">
        <ContentI18nPane v-model="i18nModel" type="actor" :source="i18nSource" test-id-prefix="actor" />
      </a-tab-pane>
      </a-tabs>
      <template #footer>
        <a-space>
          <a-checkbox v-if="editModel.id" v-model:checked="uptimeChecked" data-testid="actor-uptime">{{ $t('views.common.updateTime') }}</a-checkbox>
          <a-button @click="drawerOpen = false">{{ $t('views.common.cancel') }}</a-button>
          <a-button type="primary" data-testid="actor-save-btn" :loading="saving" @click="submitDrawer">{{ $t('views.common.save') }}</a-button>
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
  import ContentI18nPane from '@/components/mac/ContentI18nPane.vue'
  import { changedI18n, cloneI18n, normalizeI18n, type ContentI18nMap } from '@/api/contentI18n'
  import ImageLocalizeButton from '@/components/imageLocalize/ImageLocalizeButton.vue'
  import { fetchTypeList, type TypeRow } from '@/api/type'
  import { useContentFieldOptions } from '@/composables/useContentFieldOptions'
  import {
    ACTOR_LEVEL_OPTIONS,
    ACTOR_LOCK_OPTIONS,
    ACTOR_PIC_OPTIONS,
    ACTOR_SEX_OPTIONS,
    ACTOR_STATUS_OPTIONS,
    buildActorWritePayload,
    deleteActors,
    fetchActor,
    fetchActorList,
    batchSetActorField,
    saveActor,
    type Actor,
    type ActorListItem,
    type ActorWriteRequest,
  } from '@/api/actor'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'ActorIndexPage' })

  const pageTitle = computed(() => t('views.actor.actorLib'))
  const { options: actorAreaOptions } = useContentFieldOptions('actor')
  const loading = ref(false)
  const saving = ref(false)
  const rows = ref<ActorListItem[]>([])
  const selectedKeys = ref<number[]>([])
  const drawerOpen = ref(false)
  const loadedDetail = ref<Actor | null>(null)
  // ：抽屉的多语言页签；保存只提交与加载时不同的语言
  const drawerTab = ref('base')
  const i18nModel = ref<ContentI18nMap>({})
  let i18nOriginal: ContentI18nMap = {}

  /** 演员分类下拉：取真实分类（mid=8）。此前硬编码 id=10，库里没有该分类时保存必然 422 actor_type_invalid */
  const actorTypes = ref<TypeRow[]>([])

  const typeOptions = computed(() => {
    const opts: { label: string; value: number }[] = []
    const walk = (nodes: TypeRow[], prefix = '') => {
      for (const node of nodes) {
        if (Number(node.type_mid) !== 8) continue
        opts.push({ label: `${prefix}${node.type_name}`, value: node.type_id })
        if (node.children?.length) walk(node.children, `${prefix}　├ `)
      }
    }
    walk(actorTypes.value)
    return opts
  })

  async function loadActorTypes() {
    try {
      actorTypes.value = (await fetchTypeList()).list || []
    } catch {
      actorTypes.value = []
    }
  }

  // ：抽屉补齐 `ActorService` 白名单里的单行文本字段（v10 `view_new/actor/info.html` 全字段可编辑）。
  const ACTOR_TEXT_FIELDS = [
    'en', 'alias', 'color', 'letter', 'remarks', 'height', 'weight', 'birthday',
    'birth_area', 'blood', 'starsign', 'school', 'works', 'tpl', 'jump_url',
  ] as const
  type ActorTextField = (typeof ACTOR_TEXT_FIELDS)[number]

  function emptyTextFields(): Record<ActorTextField, string> {
    return Object.fromEntries(ACTOR_TEXT_FIELDS.map((f) => [f, ''])) as Record<ActorTextField, string>
  }

  // ：v10「更新时间」勾选，缺省勾选；不勾选时保存不刷新更新时间。
  const uptimeChecked = ref(true)

  // 默认语言当前值（多语言页签「翻译」的原文）；标签/扩展分类表单里不可编辑，取详情
  const i18nSource = computed(() => ({
    name: editModel.name,
    alias: editModel.alias,
    area: editModel.area,
    birth_area: editModel.birth_area,
    starsign: editModel.starsign,
    school: editModel.school,
    remarks: editModel.remarks,
    works: editModel.works,
    tag: (loadedDetail.value?.tags ?? []).join(','),
    class: (loadedDetail.value?.classes ?? []).join(','),
    blurb: editModel.blurb,
    content: editModel.content,
  }))

  function i18nPatch(): { i18n?: ActorWriteRequest['i18n'] } {
    const changed = changedI18n('actor', i18nOriginal, i18nModel.value)
    return Object.keys(changed).length ? { i18n: changed as ActorWriteRequest['i18n'] } : {}
  }

  const editModel = reactive({
    id: 0,
    type_id: 0,
    name: '',
    status: 1 as 0 | 1,
    level: 0,
    is_locked: 0 as 0 | 1,
    sex: '' as string,
    pic: '',
    blurb: '',
    area: '',
    content: '',
    ...emptyTextFields(),
  })

  const filters = reactive({
    type: undefined as string | undefined,
    status: undefined as string | undefined,
    level: undefined as string | undefined,
    pic: undefined as string | undefined,
    wd: '',
  })

  const pager = reactive({ page: 1, limit: 20, total: 0 })

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 72 },
    { title: t('views.common.name'), key: 'name', width: 240 },
    { title: t('views.actor.popularity'), dataIndex: 'hits', key: 'hits', width: 80 },
    { title: t('views.actor.recommend'), key: 'level', width: 72 },
    { title: t('views.actor.updateTime'), key: 'updated_at', width: 160 },
    { title: t('views.common.action'), key: 'action', width: 120, fixed: 'right' as const },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.actor.total', { n }),
  }))

  const rowSelection = computed(() => ({
    selectedRowKeys: selectedKeys.value,
    onChange: (keys: (string | number)[]) => {
      selectedKeys.value = keys.map((k) => Number(k))
    },
  }))

  function typeLabel(typeId: number) {
    return typeOptions.value.find((o) => o.value === typeId)?.label || '—'
  }

  function listType(typeId: number) {
    const label = typeLabel(typeId)
    return label === '—' ? '' : label
  }

  function formatUpdatedAt(value?: string | null) {
    if (!value) return '-'
    const d = new Date(value)
    if (Number.isNaN(d.getTime())) return value
    const pad = (n: number) => String(n).padStart(2, '0')
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}`
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchActorList({
        page: pager.page,
        limit: pager.limit,
        wd: filters.wd.trim(),
        type: filters.type,
        status: filters.status,
        level: filters.level,
        pic: filters.pic,
      })
      rows.value = data.items || []
      pager.total = data.pagination?.total ?? 0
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
    loadedDetail.value = null
    drawerTab.value = 'base'
    i18nOriginal = {}
    i18nModel.value = {}
    uptimeChecked.value = true
    Object.assign(editModel, {
      ...emptyTextFields(),
      content: '',
      id: 0,
      type_id: 0,
      name: '',
      status: 1,
      level: 0,
      is_locked: 0,
      sex: '',
      pic: '',
      blurb: '',
      area: '',
    })
  }

  function openCreate() {
    resetDrawer()
    drawerOpen.value = true
  }

  async function openEdit(raw: Record<string, unknown>) {
    const record = raw as unknown as ActorListItem
    resetDrawer()
    try {
      const detail = await fetchActor(record.id)
      loadedDetail.value = detail
      i18nOriginal = normalizeI18n('actor', detail.i18n)
      i18nModel.value = cloneI18n(i18nOriginal)
      Object.assign(editModel, {
        id: detail.id,
        type_id: detail.type_id,
        name: detail.name,
        status: detail.status,
        level: detail.level,
        is_locked: detail.is_locked ?? 0,
        sex: detail.sex || '',
        pic: detail.pic,
        blurb: detail.blurb,
        area: detail.area,
        content: detail.content ?? '',
        ...Object.fromEntries(ACTOR_TEXT_FIELDS.map((f) => [f, String(detail[f] ?? '')])),
      })
    } catch {
      Object.assign(editModel, {
        id: record.id,
        type_id: record.type_id,
        name: record.name,
        status: record.status,
        level: record.level,
        is_locked: 0,
        sex: '',
        pic: record.pic,
        blurb: '',
        area: '',
      })
    }
    drawerOpen.value = true
  }

  async function submitDrawer() {
    if (!String(editModel.name || '').trim()) {
      message.warning(t('views.actor.pleaseFillName'))
      return
    }
    saving.value = true
    try {
      const payload = buildActorWritePayload(
        {
          type_id: editModel.type_id,
          name: editModel.name.trim(),
          status: editModel.status,
          level: editModel.level,
          is_locked: editModel.is_locked,
          sex: editModel.sex || '',
          pic: editModel.pic,
          blurb: editModel.blurb,
          area: editModel.area,
          content: editModel.content,
          ...Object.fromEntries(ACTOR_TEXT_FIELDS.map((f) => [f, editModel[f].trim()])),
          ...(editModel.id > 0 ? { uptime: uptimeChecked.value } : {}),
          ...i18nPatch(),
        },
        loadedDetail.value,
      )
      const id = editModel.id > 0 ? editModel.id : undefined
      await saveActor(id, payload)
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
      title: t('views.actor.confirmDeleteSelectedActor'),
      okType: 'danger',
      onOk: async () => {
        await deleteActors(ids)
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  function removeOne(raw: Record<string, unknown>) {
    const record = raw as unknown as ActorListItem
    Modal.confirm({
      title: t('views.actor.confirmDeleteActor', { name: record.name }),
      okType: 'danger',
      onOk: async () => {
        await deleteActors([record.id])
        message.success(t('views.common.deleteSuccess'))
        await load()
      },
    })
  }

  async function batchStatus(status: '0' | '1') {
    const ids = [...selectedKeys.value]
    if (!ids.length) return
    try {
      await batchSetActorField(ids, 'status', Number(status))
      message.success(status === '1' ? t('views.actor.alreadyAudit') : t('views.actor.alreadyCancelAudit'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    }
  }

  onMounted(async () => {
    await loadActorTypes()
    await load()
  })
</script>

<style lang="less" scoped>
  .mac-actor__toolbar {
    display: flex;
    flex-direction: column;
    gap: 12px;
    margin-bottom: 12px;
  }

  .mac-actor__danger {
    color: #ff4d4f;
  }
</style>
