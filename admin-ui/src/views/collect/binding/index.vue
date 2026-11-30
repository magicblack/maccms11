<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-collect-binding__toolbar mac-flex-wrap mac-flex-wrap--8">
      <a-button @click="goBack">{{ $t('views.collect.binding.backApiList') }}</a-button>
      <div class="mac-collect-binding__actions mac-flex-wrap mac-flex-wrap--8">
        <a-button :loading="loading" data-testid="collect-binding-refresh" @click="load">{{ $t('views.collect.binding.k9f60b6') }}</a-button>
        <a-button :loading="syncing" data-testid="collect-binding-sync" @click="openSync">
          {{ $t('views.collect.binding.syncTypes') }}
        </a-button>
        <a-button :loading="autoBinding" data-testid="collect-binding-auto" @click="autoBind">
          {{ $t('views.collect.binding.autoBind') }}
        </a-button>
        <a-button type="primary" :loading="saving" data-testid="collect-binding-save" @click="saveBindings">
          {{ $t('views.collect.binding.ke57de7') }}
        </a-button>
        <a-button danger :loading="saving" @click="clearAll">{{ $t('views.collect.binding.k4b0887') }}</a-button>
      </div>
    </div>

    <a-alert
      type="info"
      show-icon
      class="mac-collect-binding__tip"
      :message="$t('views.collect.binding.keb2e93')"
    />

    <a-table
      data-testid="collect-binding-table"
      :columns="columns"
      :data-source="rows"
      row-key="remote_id"
      size="small"
      :pagination="false"
      :scroll="{ y: 520 }"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'type_id'">
          <a-select
            v-model:value="record.type_id"
            allow-clear
            show-search
            option-filter-prop="label"
            style="width: 220px"
            :placeholder="$t('views.collect.binding.k47916e')"
            :options="typeOptions"
          />
        </template>
        <template v-else-if="column.key === 'action'">
          <a @click="clearOne((record as CollectCategoryRow))">{{ $t('views.collect.binding.k4403fc') }}</a>
        </template>
      </template>
    </a-table>

    <a-modal
      v-model:open="syncOpen"
      :title="$t('views.collect.binding.syncModalTitle')"
      :ok-text="$t('views.collect.binding.syncTypes')"
      :confirm-loading="syncing"
      :width="520"
      data-testid="collect-binding-sync-modal"
      @ok="confirmSync"
    >
      <div class="mac-collect-binding__sync-toolbar mac-flex-wrap mac-flex-wrap--8">
        <a-button size="small" data-testid="collect-binding-sync-all" @click="checkAll(true)">
          {{ $t('views.collect.binding.selectAll') }}
        </a-button>
        <a-button size="small" data-testid="collect-binding-sync-none" @click="checkAll(false)">
          {{ $t('views.collect.binding.unselectAll') }}
        </a-button>
      </div>
      <a-checkbox-group v-model:value="syncPicked" class="mac-collect-binding__sync-list">
        <div v-for="item in syncOptions" :key="item.name" class="mac-collect-binding__sync-row">
          <a-checkbox :value="item.name" :disabled="item.exists" :data-testid="`collect-binding-sync-item-${item.name}`">
            {{ item.name }}
          </a-checkbox>
          <a-tag v-if="item.exists" color="default" class="mac-collect-binding__sync-exists">
            {{ $t('views.collect.binding.syncExists') }}
          </a-tag>
        </div>
      </a-checkbox-group>
    </a-modal>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import { Modal, message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import {
    autoBindCollectCategories,
    bindCollectCategories,
    fetchCollectCategories,
    fetchCollectInfo,
    syncCollectCategories,
    unbindCollectRemote,
    type CollectCategoryRow,
  } from '@/api/collect'
  import { fetchTypeList, type TypeRow } from '@/api/type'
  import { useI18n, transformI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'CollectBindingPage' })

  const route = useRoute()
  const router = useRouter()
  const loading = ref(false)
  const saving = ref(false)
  /** 「同步分类到本站」请求在途（含紧随其后的自动绑定） */
  const syncing = ref(false)
  /** 「自动绑定」请求在途 */
  const autoBinding = ref(false)
  const syncOpen = ref(false)
  const syncPicked = ref<string[]>([])
  const rows = ref<CollectCategoryRow[]>([])
  const collectMid = ref(1)
  const collectName = ref('')

  const collectId = computed(() => Number(route.query.id || 0))
  const pageTitle = computed(
    () =>
      `${transformI18n(route.meta?.title as string) || t('views.collect.binding.categoryBinding')}${collectName.value ? ` · ${collectName.value}` : ''}`,
  )

  const typeOptions = ref<{ label: string; value: number }[]>([])

  /**
   * 同步弹窗的候选项：当前已加载的远端分类。本站**同 `mid` 下名称精确相等**的
   * 标「已存在」且不可勾选（后端也会把它们计入 `skipped`）；其余默认勾选。
   */
  const syncOptions = computed(() => {
    const existing = new Set(typeOptions.value.map((option) => String(option.label).trim()))

    return rows.value.map((row) => ({
      name: String(row.name),
      exists: existing.has(String(row.name).trim()),
    }))
  })

  const columns = computed(() => [
    { title: t('views.collect.binding.kaf5805'), dataIndex: 'remote_id', key: 'remote_id', width: 100 },
    { title: t('views.collect.binding.k8ae5ad'), dataIndex: 'name', key: 'name' },
    { title: t('views.collect.binding.kec6d9e'), key: 'type_id', width: 240 },
    { title: t('views.common.action'), key: 'action', width: 80 },
  ])

  function moduleBase() {
    return `/mac/${String(route.meta?.moduleKey || '9')}`
  }

  function goBack() {
    router.push(`${moduleBase()}/collect/index`)
  }

  function flattenTypes(list: TypeRow[]): TypeRow[] {
    const out: TypeRow[] = []
    for (const row of list) {
      out.push(row)
      if (row.children?.length) out.push(...flattenTypes(row.children))
    }
    return out
  }

  async function loadTypes(mid: number) {
    const data = await fetchTypeList()
    const flat = flattenTypes(data.list || []).filter((t) => Number(t.type_mid) === mid)
    typeOptions.value = flat.map((t) => ({
      label: t.type_name,
      value: Number(t.type_id),
    }))
  }

  async function load() {
    if (!collectId.value) {
      message.warning(t('views.collect.binding.ke3a2ef'))
      return
    }
    loading.value = true
    try {
      const info = await fetchCollectInfo(collectId.value)
      collectMid.value = Number(info.info.collect_mid || 1)
      collectName.value = String(info.info.collect_name || '')
      await loadTypes(collectMid.value)
      rows.value = await fetchCollectCategories(collectId.value)
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  async function saveBindings() {
    if (!collectId.value) return
    const bindings: Record<string, number> = {}
    for (const row of rows.value) {
      if (row.type_id != null && row.type_id > 0) {
        bindings[row.remote_id] = row.type_id
      }
    }
    if (!Object.keys(bindings).length) {
      message.warning(t('views.collect.binding.k4a8e6b'))
      return
    }
    saving.value = true
    try {
      await bindCollectCategories(collectId.value, bindings)
      message.success(t('views.collect.binding.k27c7b6'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  /** 打开「同步分类到本站」弹窗：默认勾选全部「本站不存在」的远端分类（照 v10） */
  function openSync() {
    if (!collectId.value) {
      message.warning(t('views.collect.binding.ke3a2ef'))
      return
    }
    syncPicked.value = syncOptions.value.filter((item) => !item.exists).map((item) => item.name)
    syncOpen.value = true
  }

  /** 全选/全不选：只作用于可勾选（本站不存在）的项 */
  function checkAll(checked: boolean) {
    syncPicked.value = checked
      ? syncOptions.value.filter((item) => !item.exists).map((item) => item.name)
      : []
  }

  /**
   * 确认同步：至少选一项才提交；成功后按 v10 紧接着自动绑定一次，再刷新页面数据
   * （本站分类与远端分类都要重取，本页下拉里才会出现新建的分类）。
   */
  async function confirmSync() {
    if (!collectId.value) return
    if (!syncPicked.value.length) {
      message.warning(t('views.collect.binding.selectAtLeastOne'))
      return
    }
    syncing.value = true
    try {
      const result = await syncCollectCategories(collectId.value, { names: syncPicked.value })
      if (result.added > 0) message.success(result.message)
      else message.warning(result.message)
      // 与 v10 一致：同步成功后紧接着自动绑定一次
      const bound = await autoBindCollectCategories(collectId.value)
      message.success(bound.message)
      syncOpen.value = false
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      syncing.value = false
    }
  }

  /** 自动绑定（确认框）：已绑定的一律不覆盖 */
  function autoBind() {
    if (!collectId.value) {
      message.warning(t('views.collect.binding.ke3a2ef'))
      return
    }
    Modal.confirm({
      title: t('views.collect.binding.autoBindConfirm'),
      onOk: async () => {
        autoBinding.value = true
        try {
          const result = await autoBindCollectCategories(collectId.value)
          message.success(result.message)
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
        } finally {
          autoBinding.value = false
        }
      },
    })
  }

  function clearOne(record: CollectCategoryRow) {
    Modal.confirm({
      title: t('views.collect.binding.k9fc46a'),
      onOk: async () => {
        await unbindCollectRemote(collectId.value, [record.remote_id])
        record.type_id = null
        message.success(t('views.collect.binding.k59462c'))
      },
    })
  }

  function clearAll() {
    Modal.confirm({
      title: t('views.collect.binding.k8d3e99'),
      okType: 'danger',
      onOk: async () => {
        saving.value = true
        try {
          await unbindCollectRemote(collectId.value, [], true)
          message.success(t('views.collect.binding.alreadyClear'))
          await load()
        } finally {
          saving.value = false
        }
      },
    })
  }

  onMounted(load)
</script>

<style scoped>
  .mac-collect-binding__toolbar {
    justify-content: space-between;
    margin-bottom: 14px;
  }

  .mac-collect-binding__actions {
    margin-left: auto;
  }

  .mac-collect-binding__tip {
    margin-bottom: 12px;
  }

  .mac-collect-binding__sync-toolbar {
    margin-bottom: 8px;
  }

  .mac-collect-binding__sync-list {
    display: block;
    max-height: 360px;
    overflow-y: auto;
  }

  .mac-collect-binding__sync-row {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 4px 0;
  }

  .mac-collect-binding__sync-exists {
    margin-inline-start: auto;
  }
</style>
