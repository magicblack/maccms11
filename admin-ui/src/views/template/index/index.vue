<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <a-space class="mac-template-index__shortcuts" data-testid="template-shortcuts">
      <a-button size="small" data-testid="template-shortcut-current" @click="gotoCurrent">
        {{ $t('views.template.index.shortcutCurrent') }}
      </a-button>
      <a-button size="small" data-testid="template-shortcut-label" @click="gotoLabel">
        {{ $t('views.template.index.shortcutLabel') }}
      </a-button>
      <a-button size="small" data-testid="template-shortcut-ads" @click="gotoAds">
        {{ $t('views.template.index.shortcutAds') }}
      </a-button>
    </a-space>
    <a-tabs v-model:activeKey="activeTab" @change="onTabChange">
      <a-tab-pane key="templates" :tab="$t('views.template.index.tabTemplateDir')">
        <a-table
          :columns="tplColumns"
          :data-source="templates"
          row-key="dir"
          size="small"
          :pagination="false"
          data-testid="template-index-table"
        >
          <template #bodyCell="{ column, record }">
            <template v-if="column.key === 'active'">
              <a-tag :color="record.active ? 'green' : 'default'">
                {{ record.active ? $t('views.template.index.tagCurrent') : '—' }}
              </a-tag>
            </template>
            <template v-else-if="column.key === 'siteChanges'">
              <span v-if="!record.siteChanges">—</span>
              <a-space v-else :size="4" wrap :data-testid="`template-site-changes-${record.dir}`">
                <a-popover :title="$t('views.template.index.colSiteChanges')" placement="bottomLeft">
                  <template #content>
                    <!-- 弹层挂在 body 下，scoped 样式够不着，用内联样式 -->
                    <div style="max-height: 320px; overflow-y: auto; line-height: 26px">
                      <div v-for="f in record.siteChanges.files" :key="f.path">
                        <a-tag :color="changeColor(f.change)">{{ changeLabel(f.change) }}</a-tag>
                        <code>{{ f.path }}</code>
                      </div>
                    </div>
                  </template>
                  <a-tag color="blue">
                    {{ $t('views.template.index.siteChangesCount', { n: record.siteChanges.files.length }) }}
                  </a-tag>
                </a-popover>
                <a-tooltip v-if="record.siteChanges.mode === 'copy'" :title="$t('views.template.index.siteChangesCopyTip')">
                  <a-tag color="orange" :data-testid="`template-site-copy-${record.dir}`">
                    {{ $t('views.template.index.siteChangesCopy') }}
                  </a-tag>
                </a-tooltip>
              </a-space>
            </template>
            <template v-else-if="column.key === 'action'">
              <a-space>
                <a-button size="small" type="link" :disabled="record.active" @click="activate(record.dir)">
                  {{ $t('views.common.enable') }}
                </a-button>
                <a-button size="small" type="link" @click="browsePackage(record.dir)">
                  {{ $t('views.template.index.browsePackage') }}
                </a-button>
                <a-button
                  v-if="record.builtin && record.siteChanges"
                  size="small"
                  type="link"
                  :data-testid="`template-restore-builtin-${record.dir}`"
                  @click="confirmRestoreBuiltin(record.dir)"
                >
                  {{ $t('views.template.index.restoreBuiltin') }}
                </a-button>
                <a-tooltip :title="deleteBlockedReason(record)">
                  <a-button
                    size="small"
                    type="link"
                    danger
                    :disabled="deleteBlockedReason(record) !== ''"
                    :data-testid="`template-delete-${record.dir}`"
                    @click="confirmDeleteTemplate(record.dir)"
                  >
                    {{ $t('views.common.delete') }}
                  </a-button>
                </a-tooltip>
              </a-space>
            </template>
          </template>
        </a-table>
      </a-tab-pane>
      <a-tab-pane key="files" :tab="$t('views.template.index.tabFileBrowse')">
        <div class="mac-flex-wrap mac-template-index__toolbar">
          <a-select
            v-model:value="selectedDir"
            :placeholder="$t('views.template.index.selectPackage')"
            style="min-width: 200px"
            :options="packageOptions"
            data-testid="template-package-select"
            @change="onPackageChange"
          />
          <a-button v-if="curPath" size="small" @click="openPath(parentPath)">
            {{ $t('views.template.index.k649a2b') }}
          </a-button>
          <a-button
            size="small"
            type="primary"
            :disabled="!selectedDir"
            data-testid="template-new-btn"
            @click="openCreate"
          >
            {{ $t('views.template.index.ke48a71') }}
          </a-button>
          <a-tag v-if="selectedDir">{{ $t('views.template.index.current') }}{{ displayPath }}</a-tag>
        </div>
        <a-table
          :columns="fileColumns"
          :data-source="files"
          row-key="path"
          size="small"
          :pagination="false"
          data-testid="template-files-table"
        >
          <template #bodyCell="{ column, record }">
            <template v-if="column.key === 'name'">
              <a-button v-if="record.type === 'dir'" type="link" size="small" @click="openPath(record.path)">
                {{ record.name }}
              </a-button>
              <span v-else>{{ record.name }}</span>
            </template>
            <template v-else-if="column.key === 'type'">
              {{ record.type === 'dir' ? $t('views.template.index.dir') : $t('views.template.index.file') }}
            </template>
            <template v-else-if="column.key === 'mtime'">
              {{ formatMtime(record.mtime) }}
            </template>
            <template v-else-if="column.key === 'action'">
              <a-space v-if="record.type === 'file'">
                <a-button
                  size="small"
                  type="link"
                  :disabled="!record.editable"
                  data-testid="template-edit-link"
                  @click="openEdit((record as TemplateFileRow))"
                >
                  {{ $t('views.common.edit') }}
                </a-button>
                <a-button
                  size="small"
                  type="link"
                  :disabled="!record.editable"
                  @click="openHistory((record as TemplateFileRow))"
                >
                  {{ $t('views.template.index.history') }}
                </a-button>
                <a-button
                  size="small"
                  type="link"
                  danger
                  :disabled="!record.editable"
                  @click="confirmDelete((record as TemplateFileRow))"
                >
                  {{ $t('views.common.delete') }}
                </a-button>
              </a-space>
            </template>
          </template>
        </a-table>
        <div v-if="selectedDir" class="mac-template-index__footer">
          {{
            $t('views.template.index.dirStats', {
              dirs: meta.num_path,
              files: meta.num_file,
              size: meta.sum_size,
            })
          }}
        </div>
      </a-tab-pane>
    </a-tabs>

    <a-drawer
      v-model:open="drawerOpen"
      :title="$t('views.template.index.editTemplateFile')"
      width="720"
      destroy-on-close
      data-testid="template-edit-drawer"
    >
      <a-alert
        type="warning"
        show-icon
        class="mac-template-index__tip"
        :message="$t('views.template.index.securityFilterTip', { filter: editModel.filter || 'eval( / assert( / system(' })"
      />
      <a-form layout="vertical" :model="editModel" data-testid="template-edit-form">
        <a-form-item :label="$t('views.template.index.k4f35e8')">
          <a-input v-model:value="editModel.fpath" readonly data-testid="template-fpath" />
        </a-form-item>
        <a-form-item :label="$t('views.template.index.fileName')">
          <a-input
            v-model:value="editModel.fname"
            :readonly="editReadonlyName"
            :placeholder="$t('views.template.index.kbaa337')"
            data-testid="template-fname"
          />
        </a-form-item>
        <a-form-item :label="$t('views.template.index.content')">
          <a-textarea v-model:value="editModel.fcontent" :rows="18" data-testid="template-fcontent" />
        </a-form-item>
      </a-form>
      <template #footer>
        <a-space>
          <a-button @click="drawerOpen = false">{{ $t('views.common.cancel') }}</a-button>
          <a-button type="primary" :loading="saving" data-testid="template-save-btn" @click="submitEdit">
            {{ $t('views.common.save') }}
          </a-button>
        </a-space>
      </template>
    </a-drawer>

    <a-drawer
      v-model:open="historyOpen"
      :title="$t('views.template.index.historyTitle')"
      width="480"
      destroy-on-close
      data-testid="template-history-drawer"
    >
      <p class="mac-template-index__hist-path">{{ historyPath }}</p>
      <a-table
        :columns="historyColumns"
        :data-source="historyRows"
        row-key="timestamp"
        size="small"
        :pagination="false"
        :loading="historyLoading"
      >
        <template #bodyCell="{ column, record }">
          <template v-if="column.key === 'size'">
            {{ formatByteSize(record.size) }}
          </template>
          <template v-else-if="column.key === 'action'">
            <a-button size="small" type="link" :loading="rollingBack === record.timestamp" @click="doRollback(record.timestamp)">
              {{ $t('views.template.index.rollback') }}
            </a-button>
          </template>
        </template>
      </a-table>
    </a-drawer>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref, watch } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import { Modal, message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import {
    deleteTemplate,
    fetchTemplates,
    restoreBuiltinTemplate,
    setActiveTemplate,
    type TemplateSiteChanges,
  } from '@/api/templateActive'
  import {
    deleteTemplateFile,
    fetchTemplateFile,
    fetchTemplateFileHistory,
    fetchTemplateFileTree,
    formatByteSize,
    formatMtime,
    groupTemplateEntriesAtPrefix,
    joinTemplatePath,
    parentDirPath,
    rollbackTemplateFile,
    saveTemplateFile,
  } from '@/api/templateFiles'
  import type { TemplateFileEntry } from '@/api/generated/models/templateFileEntry'
  import type { TemplateFileHistoryEntry } from '@/api/generated/models/templateFileHistoryEntry'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'TemplateIndexPage' })

  type TemplateFileRow = {
    name: string
    type: 'file' | 'dir'
    size: string
    path: string
    editable: boolean
    bytes: number
    mtime: string
  }

  type TemplateRow = {
    dir: string
    name: string
    active: boolean
    builtin: boolean
    inUse: boolean
    siteChanges: TemplateSiteChanges | null
  }

  const route = useRoute()
  const router = useRouter()

  const pageTitle = computed(() => t('views.template.index.websiteTemplate'))
  const loading = ref(false)
  const saving = ref(false)
  const activeTab = ref('templates')
  const templates = ref<TemplateRow[]>([])
  const selectedDir = ref('')
  const allEntries = ref<TemplateFileEntry[]>([])
  const files = ref<TemplateFileRow[]>([])
  const curPath = ref('')
  const parentPath = computed(() => parentDirPath(curPath.value))
  const displayPath = computed(() => {
    const pack = selectedDir.value
    if (!pack) return ''
    return curPath.value ? `${pack}/${curPath.value}` : pack
  })
  const drawerOpen = ref(false)
  const editReadonlyName = ref(false)
  const meta = ref({ num_path: 0, num_file: 0, sum_size: '' })
  const editModel = reactive({
    fpath: '',
    fname: '',
    fcontent: '',
    filter: 'eval( / assert( / system(',
  })
  const historyOpen = ref(false)
  const historyPath = ref('')
  const historyRows = ref<TemplateFileHistoryEntry[]>([])
  const historyLoading = ref(false)
  const rollingBack = ref('')

  const packageOptions = computed(() =>
    templates.value.map((item) => ({ label: item.name, value: item.dir })),
  )

  const tplColumns = computed(() => [
    { title: t('views.common.name'), dataIndex: 'name', key: 'name' },
    { title: t('views.common.status'), key: 'active' },
    { title: t('views.template.index.colSiteChanges'), key: 'siteChanges' },
    { title: t('views.common.action'), key: 'action', width: 340 },
  ])

  const fileColumns = computed(() => [
    { title: t('views.common.name'), key: 'name' },
    { title: t('views.template.index.type'), key: 'type', width: 100 },
    { title: t('views.template.index.size'), dataIndex: 'size', key: 'size', width: 120 },
    { title: t('views.template.index.colMtime'), key: 'mtime', width: 180 },
    { title: t('views.common.action'), key: 'action', width: 220 },
  ])

  const historyColumns = computed(() => [
    { title: t('views.template.index.timestamp'), dataIndex: 'timestamp', key: 'timestamp' },
    { title: t('views.template.index.size'), key: 'size', width: 100 },
    { title: t('views.common.action'), key: 'action', width: 100 },
  ])

  function rebuildView() {
    const { dirs, files: fileEntries } = groupTemplateEntriesAtPrefix(allEntries.value, curPath.value)
    const dirRows: TemplateFileRow[] = dirs.map((d) => ({
      name: d.name,
      type: 'dir',
      path: d.path,
      size: formatByteSize(d.size),
      editable: false,
      bytes: d.size,
      mtime: d.mtime,
    }))
    const fileRows: TemplateFileRow[] = fileEntries.map((e) => {
      const name = e.path.includes('/') ? e.path.slice(e.path.lastIndexOf('/') + 1) : e.path
      return {
        name,
        type: 'file',
        path: e.path,
        size: formatByteSize(e.size),
        editable: e.editable,
        bytes: e.size,
        mtime: e.mtime,
      }
    })
    files.value = [...dirRows, ...fileRows]
    const under = allEntries.value.filter((e) => {
      if (!curPath.value) return true
      return e.path === curPath.value || e.path.startsWith(`${curPath.value  }/`)
    })
    meta.value = {
      num_path: dirs.length,
      num_file: fileEntries.length,
      sum_size: formatByteSize(under.reduce((s, e) => s + e.size, 0)),
    }
  }

  async function loadTemplates() {
    const items = await fetchTemplates()
    templates.value = items.map((item) => ({
      dir: item.name,
      name: item.name,
      active: item.is_active,
      builtin: item.builtin,
      inUse: item.in_use,
      siteChanges: item.site_changes ?? null,
    }))
    if (!selectedDir.value) {
      const active = items.find((i) => i.is_active)
      selectedDir.value = active?.name || items[0]?.name || ''
    }
  }

  async function loadFiles() {
    if (!selectedDir.value) {
      allEntries.value = []
      files.value = []
      return
    }
    loading.value = true
    try {
      allEntries.value = await fetchTemplateFileTree(selectedDir.value)
      rebuildView()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.template.index.loadFilesFailed'))
      allEntries.value = []
      files.value = []
    } finally {
      loading.value = false
    }
  }

  async function load() {
    loading.value = true
    try {
      await loadTemplates()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.template.index.kb089cb'))
    } finally {
      loading.value = false
    }
  }

  function openPath(path: string) {
    curPath.value = path || ''
    rebuildView()
  }

  function browsePackage(dir: string) {
    selectedDir.value = dir
    curPath.value = ''
    activeTab.value = 'files'
    loadFiles()
  }

  /** 快捷入口（照 v10 模板页顶部的 current / label / ads）：都以当前生效模板为准 */
  async function openActivePack(): Promise<boolean> {
    const active = templates.value.find((item) => item.active)
    if (!active) {
      message.warning(t('views.template.index.pleaseSelectPackage'))
      return false
    }
    if (selectedDir.value !== active.dir || !allEntries.value.length) {
      selectedDir.value = active.dir
      await loadFiles()
    }
    activeTab.value = 'files'
    return true
  }

  async function gotoCurrent() {
    if (await openActivePack()) openPath('')
  }

  async function gotoLabel() {
    if (!(await openActivePack())) return
    const dir = ['html/label', 'label'].find((p) => allEntries.value.some((e) => e.path.startsWith(`${p}/`)))
    if (!dir) {
      message.warning(t('views.template.index.labelDirMissing'))
      return
    }
    openPath(dir)
  }

  function gotoAds() {
    router.push({ path: route.path.replace(/template\/index$/, 'template/ads') })
  }

  function onPackageChange() {
    curPath.value = ''
    loadFiles()
  }

  function onTabChange(key: string | number) {
    if (key === 'files') {
      if (!selectedDir.value) {
        message.warning(t('views.template.index.pleaseSelectPackage'))
        return
      }
      loadFiles()
    }
  }

  /** ：不能删的原因（空串 = 可以删），同时用作按钮的悬停提示 */
  function deleteBlockedReason(record: unknown): string {
    const row = record as TemplateRow
    if (row.builtin) return t('views.template.index.deleteBlockedBuiltin')
    if (row.inUse || row.active) return t('views.template.index.deleteBlockedInUse')
    return ''
  }

  /** ：站点改动的类型标签 */
  function changeLabel(change: string): string {
    if (change === 'added') return t('views.template.index.changeAdded')
    if (change === 'removed') return t('views.template.index.changeRemoved')
    return t('views.template.index.changeModified')
  }

  function changeColor(change: string): string {
    if (change === 'added') return 'green'
    if (change === 'removed') return 'red'
    return 'blue'
  }

  /**  / #1964：清空对象存储站点数据，回落磁盘内建 */
  function confirmRestoreBuiltin(dir: string) {
    Modal.confirm({
      title: t('views.template.index.confirmRestoreBuiltin', { name: dir }),
      content: t('views.template.index.confirmRestoreBuiltinTip'),
      okType: 'danger',
      onOk: async () => {
        try {
          const result = await restoreBuiltinTemplate(dir)
          message.success(t('views.template.index.restoreBuiltinSuccess', { n: result?.deleted_objects ?? 0 }))
          await loadTemplates()
          if (selectedDir.value === dir) {
            await loadFiles()
          }
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.template.index.restoreBuiltinFailed'))
        }
      },
    })
  }

  function confirmDeleteTemplate(dir: string) {
    Modal.confirm({
      title: t('views.template.index.confirmDeleteTemplate', { name: dir }),
      content: t('views.template.index.confirmDeleteTemplateTip'),
      okType: 'danger',
      onOk: async () => {
        try {
          await deleteTemplate(dir)
          message.success(t('views.common.deleteSuccess'))
          if (selectedDir.value === dir) {
            selectedDir.value = ''
          }
          await loadTemplates()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.deleteFailed'))
        }
      },
    })
  }

  async function activate(dir: string) {
    try {
      await setActiveTemplate(dir)
      message.success(t('views.template.index.templateAlreadySwitch'))
      await loadTemplates()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.template.index.switchFailed'))
      try {
        await loadTemplates()
      } catch {
        /* ignore */
      }
    }
  }

  function openCreate() {
    if (!selectedDir.value) {
      message.warning(t('views.template.index.pleaseSelectPackage'))
      return
    }
    editReadonlyName.value = false
    editModel.fpath = curPath.value || ''
    editModel.fname = ''
    editModel.fcontent = ''
    drawerOpen.value = true
  }

  async function openEdit(record: TemplateFileRow) {
    if (!selectedDir.value || !record.editable) {
      message.warning(t('views.template.index.notEditable'))
      return
    }
    const parts = String(record.path || '').split('/')
    const fname = parts.pop() || record.name
    const fpath = parts.join('/')
    editReadonlyName.value = true
    loading.value = true
    try {
      const data = await fetchTemplateFile(selectedDir.value, record.path)
      editModel.fpath = fpath
      editModel.fname = fname
      editModel.fcontent = data.content ?? ''
      drawerOpen.value = true
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  async function submitEdit() {
    if (!selectedDir.value) {
      message.warning(t('views.template.index.pleaseSelectPackage'))
      return
    }
    if (!editModel.fname.trim()) {
      message.warning(t('views.template.index.pleaseFillFileName'))
      return
    }
    const relpath = editReadonlyName.value
      ? joinTemplatePath(editModel.fpath, editModel.fname)
      : joinTemplatePath(curPath.value, editModel.fname.trim())
    if (!/\.(twig|css|js|xml)$/i.test(relpath)) {
      message.warning(t('views.template.index.fileExtTip'))
      return
    }
    saving.value = true
    try {
      await saveTemplateFile(selectedDir.value, relpath, editModel.fcontent)
      message.success(t('views.common.saveSuccess'))
      drawerOpen.value = false
      await loadFiles()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  function confirmDelete(record: TemplateFileRow) {
    if (!selectedDir.value || !record.editable) return
    Modal.confirm({
      title: t('views.template.index.confirmDeleteFile'),
      okType: 'danger',
      onOk: async () => {
        try {
          await deleteTemplateFile(selectedDir.value, record.path)
          message.success(t('views.common.deleteSuccess'))
          await loadFiles()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.deleteFailed'))
        }
      },
    })
  }

  async function openHistory(record: TemplateFileRow) {
    if (!selectedDir.value || !record.editable) return
    historyPath.value = record.path
    historyOpen.value = true
    historyLoading.value = true
    try {
      historyRows.value = await fetchTemplateFileHistory(selectedDir.value, record.path)
    } catch (e) {
      historyRows.value = []
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      historyLoading.value = false
    }
  }

  function doRollback(timestamp: string) {
    if (!selectedDir.value || !historyPath.value) return
    Modal.confirm({
      title: t('views.template.index.confirmRollback'),
      onOk: async () => {
        rollingBack.value = timestamp
        try {
          await rollbackTemplateFile(selectedDir.value, historyPath.value, timestamp)
          message.success(t('views.common.operateSuccess'))
          historyRows.value = await fetchTemplateFileHistory(selectedDir.value, historyPath.value)
          await loadFiles()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
        } finally {
          rollingBack.value = ''
        }
      },
    })
  }

  watch(activeTab, (key) => {
    if (key === 'files' && selectedDir.value && !allEntries.value.length) {
      loadFiles()
    }
  })

  onMounted(() => load())
</script>

<style lang="less" scoped>
  .mac-template-index__shortcuts {
    margin-bottom: 12px;
  }

  .mac-template-index__toolbar {
    margin-bottom: 12px;
    gap: 8px;
    align-items: center;
  }

  .mac-template-index__footer {
    margin-top: 12px;
  }

  .mac-template-index__tip {
    margin-bottom: 12px;
  }

  .mac-template-index__hist-path {
    margin-bottom: 12px;
    color: rgba(0, 0, 0, 0.55);
    word-break: break-all;
  }
</style>
