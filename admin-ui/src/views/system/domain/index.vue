<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false" data-testid="site-page">
    <div class="mac-flex-wrap mac-site__toolbar">
      <a-button type="primary" data-testid="site-add-btn" @click="openCreate">
        {{ $t('views.system.domain.addSite') }}
      </a-button>
      <a-button :loading="loading" data-testid="site-refresh-btn" @click="load">
        {{ $t('views.common.refresh') }}
      </a-button>
      <a-button :loading="exporting" data-testid="site-export-btn" @click="doExport">
        {{ $t('views.system.domain.export') }}
      </a-button>
      <a-button data-testid="site-import-btn" @click="openImport">
        {{ $t('views.system.domain.import') }}
      </a-button>
    </div>

    <a-alert
      v-if="errorText"
      type="error"
      show-icon
      class="mac-site__alert"
      :message="errorText"
      data-testid="site-error"
    />

    <a-table
      v-if="rows.length"
      :columns="columns"
      :data-source="rows"
      :pagination="false"
      row-key="id"
      size="small"
      :scroll="{ x: 1400 }"
      data-testid="site-table"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'status'">
          <a-tag :color="Number(record.status) === 1 ? 'green' : 'default'">
            {{ Number(record.status) === 1 ? $t('views.system.domain.enabled') : $t('views.system.domain.disabled') }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space>
            <a-button size="small" type="link" data-testid="site-edit-btn" @click="openEdit(record as Site)">
              {{ $t('views.common.edit') }}
            </a-button>
            <a-button size="small" type="link" data-testid="site-toggle-btn" @click="toggleStatus(record as Site)">
              {{ Number(record.status) === 1 ? $t('views.system.domain.disable') : $t('views.system.domain.enable') }}
            </a-button>
            <a-button size="small" type="link" danger data-testid="site-delete-btn" @click="removeSite(record as Site)">
              {{ $t('views.common.delete') }}
            </a-button>
          </a-space>
        </template>
      </template>
    </a-table>
    <a-empty v-else-if="!loading" :description="$t('views.system.domain.empty')" class="mac-site__empty" data-testid="site-empty" />

    <a-modal
      v-model:open="importOpen"
      :title="$t('views.system.domain.importTitle')"
      :width="640"
      destroy-on-close
    >
      <a-form layout="vertical" data-testid="site-import-form">
        <a-form-item :label="$t('views.system.domain.importFile')">
          <a-space wrap>
            <a-upload
              :file-list="[]"
              accept=".txt,text/plain"
              :before-upload="onPickFile"
              data-testid="site-import-file"
            >
              <a-button>{{ $t('views.system.domain.importPick') }}</a-button>
            </a-upload>
            <a-button type="link" @click="downloadSiteImportTemplate">
              <template #icon><DownloadOutlined /></template>
              {{ $t('components.configFields.downloadTemplate') }}
            </a-button>
          </a-space>
          <span v-if="importFile" class="mac-site__picked">{{ importFile.name }}</span>
          <p class="mac-site__hint">{{ $t('views.system.domain.importFileTip') }}</p>
        </a-form-item>
        <a-form-item :label="$t('views.system.domain.importMode')">
          <a-radio-group v-model:value="importMode" data-testid="site-import-mode" @change="runPreview">
            <a-radio value="replace">{{ $t('views.system.domain.importModeReplace') }}</a-radio>
            <a-radio value="merge">{{ $t('views.system.domain.importModeMerge') }}</a-radio>
          </a-radio-group>
          <p class="mac-site__hint">{{ $t('views.system.domain.importModeTip') }}</p>
        </a-form-item>
      </a-form>

      <a-spin :spinning="importLoading">
        <template v-if="preview">
          <a-descriptions :column="{ xs: 1, sm: 2 }" size="small" data-testid="site-import-preview">
            <a-descriptions-item :label="$t('views.system.domain.importTotal')">{{ preview.total_lines }}</a-descriptions-item>
            <a-descriptions-item :label="$t('views.system.domain.importCreate')">{{ actionCount('create') }}</a-descriptions-item>
            <a-descriptions-item :label="$t('views.system.domain.importUpdate')">{{ actionCount('update') }}</a-descriptions-item>
            <a-descriptions-item :label="$t('views.system.domain.importConflict')">{{ actionCount('conflict') }}</a-descriptions-item>
            <a-descriptions-item :label="$t('views.system.domain.importDuplicate')">{{ preview.duplicate_lines.length }}</a-descriptions-item>
            <a-descriptions-item :label="$t('views.system.domain.importWillDelete')">{{ preview.deletions.length }}</a-descriptions-item>
          </a-descriptions>

          <a-table
            v-if="preview.rows.length"
            :columns="previewColumns"
            :data-source="preview.rows"
            :pagination="false"
            row-key="line"
            size="small"
            :scroll="{ y: 240 }"
            class="mac-site__preview-table"
            data-testid="site-import-rows"
          >
            <template #bodyCell="{ column, record }">
              <template v-if="column.key === 'action'">
                <a-tag :color="record.action === 'create' ? 'green' : record.action === 'update' ? 'blue' : 'red'">
                  {{ $t(`views.system.domain.importAction.${record.action}`) }}
                </a-tag>
              </template>
              <template v-else-if="column.key === 'reason'">
                <span class="mac-site__muted">{{ conflictReasonText(record.conflict_reason) }}</span>
              </template>
            </template>
          </a-table>

          <a-alert
            v-if="preview.deletions.length"
            type="warning"
            show-icon
            class="mac-site__alert"
            :message="$t('views.system.domain.importDeleteWarn', { n: preview.deletions.length })"
          />
        </template>

        <a-descriptions
          v-if="applied"
          :column="{ xs: 1, sm: 2 }"
          size="small"
          class="mac-site__applied"
          data-testid="site-import-result"
        >
          <a-descriptions-item :label="$t('views.system.domain.importCreated')">{{ applied.created }}</a-descriptions-item>
          <a-descriptions-item :label="$t('views.system.domain.importUpdated')">{{ applied.updated }}</a-descriptions-item>
          <a-descriptions-item :label="$t('views.system.domain.importSkipped')">{{ applied.skipped }}</a-descriptions-item>
          <a-descriptions-item :label="$t('views.system.domain.importDeleted')">{{ applied.deleted }}</a-descriptions-item>
        </a-descriptions>
      </a-spin>

      <template #footer>
        <a-space>
          <a-button @click="importOpen = false">{{ $t('views.common.close') }}</a-button>
          <a-button
            type="primary"
            data-testid="site-import-apply"
            :loading="applying"
            :disabled="!importFile || !preview"
            @click="doImport"
          >
            {{ $t('views.system.domain.importApply') }}
          </a-button>
        </a-space>
      </template>
    </a-modal>

    <a-drawer
      v-model:open="drawerOpen"
      :title="editId ? $t('views.system.domain.editSite', { id: editId }) : $t('views.system.domain.addSite')"
      width="640"
      destroy-on-close
    >
      <a-form layout="vertical" :model="form" data-testid="site-form">
        <a-form-item :label="$t('views.system.domain.siteName')" required>
          <a-input v-model:value="form.name" :maxlength="100" data-testid="site-name" />
        </a-form-item>
        <a-form-item :label="$t('views.system.domain.keyword')">
          <a-input v-model:value="form.keywords" :maxlength="255" data-testid="site-keywords" />
        </a-form-item>
        <a-form-item :label="$t('views.system.domain.desc')">
          <a-textarea v-model:value="form.description" :rows="3" :maxlength="500" data-testid="site-description" />
        </a-form-item>

        <a-row :gutter="16">
          <a-col :xs="24" :md="12">
            <a-form-item :label="$t('views.system.domain.pcTemplate')">
              <a-select v-model:value="form.template_dir" :options="templateOptions" data-testid="site-template-dir" />
            </a-form-item>
          </a-col>
          <a-col :xs="24" :md="12">
            <a-form-item :label="$t('views.system.domain.moveTemplate')">
              <a-select v-model:value="form.mob_template_dir" :options="templateOptions" data-testid="site-mob-template-dir" />
            </a-form-item>
          </a-col>
        </a-row>
        <a-row :gutter="16">
          <a-col :xs="24" :md="8">
            <a-form-item :label="$t('views.system.domain.adsDirectory')">
              <a-input v-model:value="form.ads_dir" data-testid="site-ads-dir" />
            </a-form-item>
          </a-col>
          <a-col :xs="24" :md="8">
            <a-form-item :label="$t('views.system.domain.k5b5990')">
              <a-input v-model:value="form.map_dir" data-testid="site-map-dir" />
            </a-form-item>
          </a-col>
          <a-col :xs="24" :md="8">
            <a-form-item :label="$t('views.system.domain.htmlDirectory')">
              <a-input v-model:value="form.html_dir" data-testid="site-html-dir" />
              <p class="mac-site__hint">{{ $t('views.system.domain.htmlDirTip') }}</p>
            </a-form-item>
          </a-col>
        </a-row>

        <a-form-item :label="$t('views.system.domain.bindDomain')">
          <a-input v-model:value="form.site_url" :placeholder="$t('views.system.domain.bindDomainPlaceholder')" data-testid="site-url" />
          <p class="mac-site__hint">{{ $t('views.system.domain.bindDomainTip') }}</p>
        </a-form-item>
        <a-form-item :label="$t('views.system.domain.bindWapDomain')">
          <a-input v-model:value="form.site_wapurl" :placeholder="$t('views.system.domain.bindDomainPlaceholder')" data-testid="site-wapurl" />
        </a-form-item>

        <a-row :gutter="16">
          <a-col :xs="24" :md="12">
            <a-form-item :label="$t('views.common.status')">
              <a-radio-group v-model:value="form.status" data-testid="site-status">
                <a-radio value="1">{{ $t('views.system.domain.enabled') }}</a-radio>
                <a-radio value="0">{{ $t('views.system.domain.disabled') }}</a-radio>
              </a-radio-group>
            </a-form-item>
          </a-col>
          <a-col :xs="24" :md="12">
            <a-form-item :label="$t('views.system.domain.sort')">
              <a-input v-model:value="form.sort" style="max-width: 160px" data-testid="site-sort" />
            </a-form-item>
          </a-col>
        </a-row>
      </a-form>

      <template v-if="editId">
        <a-divider>{{ $t('views.system.domain.boundDomains') }}</a-divider>
        <a-table
          v-if="domains.length"
          :columns="domainColumns"
          :data-source="domains"
          :pagination="false"
          row-key="id"
          size="small"
          data-testid="site-domain-table"
        >
          <template #bodyCell="{ column, record }">
            <template v-if="column.key === 'bindType'">
              {{ record.bind_type === 'mobile' ? $t('views.system.domain.wapAddress') : $t('views.system.domain.pcAddress') }}
            </template>
            <template v-else-if="column.key === 'domainStatus'">
              <a-tag :color="Number((record as Domain).status) === 1 ? 'green' : 'default'">
                {{ Number((record as Domain).status) === 1 ? $t('components.configFields.open') : $t('components.configFields.close') }}
              </a-tag>
            </template>
            <template v-else-if="column.key === 'action'">
              <a-space>
                <a-button size="small" type="link" :data-testid="`site-domain-edit-${record.id}`" @click="beginEditDomain(record as Domain)">
                  {{ $t('views.common.edit') }}
                </a-button>
                <a-button size="small" type="link" :data-testid="`site-domain-status-${record.id}`" @click="toggleDomainStatus(record as Domain)">
                  {{ Number((record as Domain).status) === 1 ? $t('components.configFields.close') : $t('components.configFields.open') }}
                </a-button>
                <a-button size="small" type="link" danger :data-testid="`site-unbind-${record.id}`" @click="unbind(record as Domain)">
                  {{ $t('views.system.domain.unbind') }}
                </a-button>
              </a-space>
            </template>
          </template>
        </a-table>
        <a-empty v-else :description="$t('views.system.domain.noDomain')" class="mac-site__empty" />

        <a-space class="mac-site__domain-add" data-testid="site-domain-add-row">
          <a-select v-model:value="domainForm.bindType" style="width: 110px" :options="domainBindOptions" data-testid="site-domain-bind-type" />
          <a-input
            v-model:value="domainForm.domain"
            :placeholder="$t('views.system.domain.domainPlaceholder')"
            style="width: 220px"
            data-testid="site-domain-input"
            @press-enter="submitDomain"
          />
          <a-button :loading="domainSaving" data-testid="site-domain-submit" @click="submitDomain">
            {{ editingDomainId ? $t('views.common.save') : $t('views.system.domain.addDomain') }}
          </a-button>
          <a-button v-if="editingDomainId" @click="cancelEditDomain">{{ $t('views.common.cancel') }}</a-button>
        </a-space>
        <p class="mac-site__hint">{{ $t('views.system.domain.unbindTip') }}</p>
      </template>

      <template #footer>
        <a-space>
          <a-button @click="drawerOpen = false">{{ $t('views.common.cancel') }}</a-button>
          <a-button type="primary" :loading="saving" data-testid="site-save-btn" @click="submit">
            {{ $t('views.common.save') }}
          </a-button>
        </a-space>
      </template>
    </a-drawer>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { useRoute } from 'vue-router'
  import { Modal, message } from 'ant-design-vue'
  import { DownloadOutlined } from '@ant-design/icons-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { ApiError } from '@/adapters/http'
  import { adminDomainCreate, adminDomainUpdate, adminDomainUpdateStatus } from '@/api/generated/endpoints/admin-domain'
  import { useI18n, transformI18n } from '@/hooks/useI18n'
  import {
    SITE_EXPORT_FILENAME,
    applySiteImport,
    createSite,
    deleteSite,
    exportSites,
    fetchSiteDomains,
    fetchSiteList,
    fetchSiteTemplateOptions,
    previewSiteImport,
    unbindDomain,
    updateSite,
    updateSiteStatus,
    type Domain,
    type Site,
    type SiteImportApplyResult,
    type SiteImportMode,
    type SiteImportPreviewResult,
  } from '@/api/site'
  import { downloadImportTemplate, getSiteImportTemplate } from '@/utils/importTemplates'

  const { t } = useI18n()
  defineOptions({ name: 'SystemDomainPage' })

  const route = useRoute()
  const pageTitle = computed(() => transformI18n(route.meta?.title as string) || t('views.system.domain.siteGroup'))

  const loading = ref(false)
  const saving = ref(false)
  const rows = ref<Site[]>([])
  const errorText = ref('')
  const drawerOpen = ref(false)
  const editId = ref<number | null>(null)
  const domains = ref<Domain[]>([])

  /** 模板清单来自 `GET /admin/templates`（不再写死 default），空值表示不指定 */
  const templateOptions = computed(() => [
    { label: t('views.system.domain.selectTemplate'), value: '' },
    ...templateOptionsRaw.value,
  ])
  const templateOptionsRaw = ref<{ label: string; value: string }[]>([])

  const form = reactive({
    name: '',
    keywords: '',
    description: '',
    template_dir: '',
    mob_template_dir: '',
    ads_dir: '',
    map_dir: '',
    html_dir: '',
    site_url: '',
    site_wapurl: '',
    status: '1',
    sort: '0',
  })

  const columns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 64 },
    { title: t('views.system.domain.siteName'), dataIndex: 'name', key: 'name', width: 180 },
    { title: t('views.system.domain.pcTemplate'), dataIndex: 'template_dir', key: 'template_dir', width: 110 },
    { title: t('views.system.domain.moveTemplate'), dataIndex: 'mob_template_dir', key: 'mob_template_dir', width: 110 },
    { title: t('views.system.domain.adsDirectory'), dataIndex: 'ads_dir', key: 'ads_dir', width: 100 },
    { title: t('views.system.domain.k5b5990'), dataIndex: 'map_dir', key: 'map_dir', width: 100 },
    { title: t('views.system.domain.htmlDirectory'), dataIndex: 'html_dir', key: 'html_dir', width: 100 },
    { title: t('views.common.status'), key: 'status', width: 90 },
    { title: t('views.system.domain.sort'), dataIndex: 'sort', key: 'sort', width: 80 },
    { title: t('views.common.action'), key: 'action', width: 220, fixed: 'right' as const },
  ])

  const domainColumns = computed(() => [
    { title: t('views.system.domain.boundDomain'), dataIndex: 'domain', key: 'domain' },
    { title: t('views.system.domain.bindType'), key: 'bindType', width: 110 },
    { title: t('views.common.status'), key: 'domainStatus', width: 80 },
    { title: t('views.common.action'), key: 'action', width: 170 },
  ])

  /** 域名行内添加/编辑（POST/PUT /admin/domains）与启停（PUT …/status） */
  const editingDomainId = ref<number | null>(null)
  const domainSaving = ref(false)
  const domainForm = reactive({ domain: '', bindType: 'site' as 'site' | 'mobile' })
  const domainBindOptions = computed(() => [
    { value: 'site', label: t('views.system.domain.pcAddress') },
    { value: 'mobile', label: t('views.system.domain.wapAddress') },
  ])

  function beginEditDomain(record: Domain) {
    editingDomainId.value = Number(record.id)
    domainForm.domain = String(record.domain || '')
    domainForm.bindType = record.bind_type === 'mobile' ? 'mobile' : 'site'
  }

  function cancelEditDomain() {
    editingDomainId.value = null
    domainForm.domain = ''
    domainForm.bindType = 'site'
  }

  async function reloadDomainDrawer() {
    if (editId.value) domains.value = await fetchSiteDomains(editId.value)
  }

  async function submitDomain() {
    const host = domainForm.domain.trim()
    if (!host) {
      message.warning(t('views.system.domain.domainPlaceholder'))
      return
    }
    domainSaving.value = true
    try {
      if (editingDomainId.value) {
        await adminDomainUpdate(editingDomainId.value, { domain: host, bind_type: domainForm.bindType, bind_id: editId.value ?? undefined })
        message.success(t('views.common.save'))
      } else {
        await adminDomainCreate({ domain: host, bind_type: domainForm.bindType, bind_id: editId.value ?? undefined })
        message.success(t('views.system.domain.addDomain'))
      }
      cancelEditDomain()
      await reloadDomainDrawer()
    } catch (e) {
      message.error(e instanceof ApiError ? e.message : t('views.common.loadFailed'))
    } finally {
      domainSaving.value = false
    }
  }

  async function toggleDomainStatus(record: Domain) {
    const next = Number(record.status) === 1 ? 0 : 1
    try {
      await adminDomainUpdateStatus(Number(record.id), { status: next })
      await reloadDomainDrawer()
    } catch (e) {
      message.error(e instanceof ApiError ? e.message : t('views.common.loadFailed'))
    }
  }

  function resetForm() {
    Object.assign(form, {
      name: '',
      keywords: '',
      description: '',
      template_dir: '',
      mob_template_dir: '',
      ads_dir: '',
      map_dir: '',
      html_dir: '',
      site_url: '',
      site_wapurl: '',
      status: '1',
      sort: '0',
    })
  }

  /* ── 18W-2 导入导出 ── */
  const exporting = ref(false)
  const importOpen = ref(false)
  const importFile = ref<File | null>(null)
  const importMode = ref<SiteImportMode>('replace')
  const importLoading = ref(false)
  const applying = ref(false)
  const preview = ref<SiteImportPreviewResult | null>(null)
  const applied = ref<SiteImportApplyResult | null>(null)

  const previewColumns = computed(() => [
    { title: t('views.system.domain.importLine'), dataIndex: 'line', key: 'line', width: 60 },
    { title: t('views.system.domain.k190980'), dataIndex: 'site_url', key: 'site_url' },
    { title: t('views.system.domain.importActionLabel'), key: 'action', width: 100 },
    { title: t('views.system.domain.importReason'), key: 'reason' },
  ])

  function actionCount(action: string) {
    return (preview.value?.rows || []).filter((r) => r.action === action).length
  }

  /** 冲突原因：能翻的翻，翻不了的原样显示（服务端有时会复用字段校验的错误码） */
  function conflictReasonText(reason: unknown) {
    if (!reason) return '—'
    const key = `views.system.domain.importReason_.${String(reason)}`
    const text = t(key)
    return text === key ? String(reason) : text
  }

  async function doExport() {
    exporting.value = true
    try {
      const { blob, filename } = await exportSites()
      const url = URL.createObjectURL(blob)
      const a = document.createElement('a')
      a.href = url
      a.download = filename || SITE_EXPORT_FILENAME
      document.body.appendChild(a)
      a.click()
      document.body.removeChild(a)
      URL.revokeObjectURL(url)
      message.success(t('views.system.domain.exported'))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    } finally {
      exporting.value = false
    }
  }

  function openImport() {
    importFile.value = null
    importMode.value = 'replace'
    preview.value = null
    applied.value = null
    importOpen.value = true
  }

  function downloadSiteImportTemplate() {
    downloadImportTemplate(getSiteImportTemplate())
  }

  /** 选文件后立刻本地预览一次（只解析不写库），站长确认了才提交 */
  function onPickFile(file: File) {
    importFile.value = file
    applied.value = null
    runPreview()
    return false
  }

  async function runPreview() {
    if (!importFile.value) return
    importLoading.value = true
    applied.value = null
    try {
      preview.value = await previewSiteImport(importFile.value, importMode.value)
    } catch (e) {
      preview.value = null
      message.error(e instanceof Error ? e.message : t('views.system.domain.importPreviewFailed'))
    } finally {
      importLoading.value = false
    }
  }

  async function doImport() {
    if (!importFile.value) return
    const replaceMode = importMode.value === 'replace'
    Modal.confirm({
      title: t('views.system.domain.importApply'),
      content: replaceMode
        ? t('views.system.domain.importConfirmReplace', { n: preview.value?.deletions.length ?? 0 })
        : t('views.system.domain.importConfirmMerge'),
      okType: replaceMode ? 'danger' : 'primary',
      onOk: async () => {
        applying.value = true
        try {
          applied.value = await applySiteImport(importFile.value as File, importMode.value)
          message.success(t('views.system.domain.imported'))
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.system.domain.importFailed'))
        } finally {
          applying.value = false
        }
      },
    })
  }

  async function load() {
    loading.value = true
    errorText.value = ''
    try {
      const [{ items }, templates] = await Promise.all([
        fetchSiteList({ page: 1, per_page: 100 }),
        fetchSiteTemplateOptions().catch(() => []),
      ])
      rows.value = items
      if (templates.length) templateOptionsRaw.value = templates
    } catch (e) {
      errorText.value = e instanceof ApiError ? e.message : t('views.common.loadFailed')
    } finally {
      loading.value = false
    }
  }

  function openCreate() {
    editId.value = null
    domains.value = []
    resetForm()
    drawerOpen.value = true
  }

  async function openEdit(record: Site) {
    editId.value = record.id
    Object.assign(form, {
      name: record.name || '',
      keywords: record.keywords || '',
      description: record.description || '',
      template_dir: record.template_dir || '',
      mob_template_dir: record.mob_template_dir || '',
      ads_dir: record.ads_dir || '',
      map_dir: record.map_dir || '',
      html_dir: record.html_dir || '',
      site_url: '',
      site_wapurl: '',
      status: String(record.status ?? 1),
      sort: String(record.sort ?? 0),
    })
    drawerOpen.value = true
    try {
      domains.value = await fetchSiteDomains(record.id)
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    }
  }

  async function submit() {
    if (!form.name.trim()) {
      message.warning(t('views.system.domain.nameRequired'))
      return
    }
    const sort = Number(form.sort || 0)
    if (!Number.isInteger(sort) || sort < 0 || sort > 65535) {
      message.warning(t('views.system.domain.sortInvalid'))
      return
    }
    saving.value = true
    try {
      const body = {
        name: form.name.trim(),
        keywords: form.keywords.trim(),
        description: form.description.trim(),
        template_dir: form.template_dir.trim(),
        mob_template_dir: form.mob_template_dir.trim(),
        ads_dir: form.ads_dir.trim(),
        map_dir: form.map_dir.trim(),
        html_dir: form.html_dir.trim(),
        status: Number(form.status) as 0 | 1,
        sort,
        // 便捷字段：只在填了的时候提交，空串即「这次不动域名绑定」
        ...(form.site_url.trim() ? { site_url: form.site_url.trim() } : {}),
        ...(form.site_wapurl.trim() ? { site_wapurl: form.site_wapurl.trim() } : {}),
      }
      if (editId.value) {
        await updateSite(editId.value, body)
        message.success(t('views.system.domain.updated'))
      } else {
        await createSite(body)
        message.success(t('views.system.domain.created'))
      }
      drawerOpen.value = false
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.system.domain.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  async function toggleStatus(record: Site) {
    const next = Number(record.status) === 1 ? 0 : 1
    try {
      await updateSiteStatus(record.id, next as 0 | 1)
      message.success(t('views.system.domain.statusUpdated'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    }
  }

  /** 删除站点：后端同一事务删掉绑定它的 PC/手机域名，确认框里先说清楚。 */
  function removeSite(record: Site) {
    Modal.confirm({
      title: t('views.common.delete'),
      content: t('views.system.domain.confirmDelete', { name: record.name }),
      okType: 'danger',
      onOk: async () => {
        try {
          await deleteSite(record.id)
          message.success(t('views.common.deleteSuccess'))
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
        }
      },
    })
  }

  function unbind(record: Domain) {
    Modal.confirm({
      title: t('views.system.domain.unbind'),
      content: t('views.system.domain.confirmUnbind', { domain: record.domain }),
      okType: 'danger',
      onOk: async () => {
        try {
          await unbindDomain(record.id)
          message.success(t('views.system.domain.unbound'))
          if (editId.value) domains.value = await fetchSiteDomains(editId.value)
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
        }
      },
    })
  }

  onMounted(load)
</script>

<style scoped>
  .mac-site__toolbar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 12px;
    margin: 4px 0 16px;
  }

  .mac-site__alert {
    margin-bottom: 12px;
  }

  .mac-site__empty {
    margin-top: 16px;
  }

  .mac-site__picked {
    margin-left: 8px;
    font-size: 12px;
  }

  .mac-site__muted {
    color: rgba(0, 0, 0, 0.45);
    font-size: 12px;
  }

  .mac-site__preview-table {
    margin: 12px 0;
  }

  .mac-site__applied {
    margin-top: 12px;
  }

  .mac-site__hint {
    margin: 6px 0 0;
    color: rgba(0, 0, 0, 0.45);
    font-size: 12px;
  }

  .mac-site__domain-add {
    margin-top: 12px;
  }
</style>
