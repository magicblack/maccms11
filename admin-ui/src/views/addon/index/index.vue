<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false" data-testid="addon-index-page">
    <a-tabs v-model:activeKey="activeTab" class="mac-addon__tabs">
      <a-tab-pane key="local" :tab="$t('views.addon.index.tabLocalApps')" />
      <a-tab-pane key="cloud" :tab="$t('views.addon.index.tabCloudMarket')" />
      <a-tab-pane key="install" :tab="$t('views.addon.index.tabLocalInstall')" />
    </a-tabs>

    <CloudMarketPanel v-if="activeTab === 'cloud'" ref="cloudPanel" @changed="loadPlugins" />

    <div v-if="activeTab === 'local'" class="mac-addon__toolbar">
      <a-input-search
        v-model:value="search"
        :placeholder="$t('views.addon.index.searchAddon')"
        style="max-width: 320px"
        allow-clear
        data-testid="addon-search"
        @search="onSearch"
      />
      <a-button data-testid="addon-audit-open" @click="openAudit">
        <template #icon><HistoryOutlined /></template>
        {{ $t('views.addon.index.pluginAuditTitle') }}
      </a-button>
    </div>

    <a-alert
      v-if="activeTab === 'local' && legacyCatalog"
      type="info"
      show-icon
      :message="$t('views.addon.index.legacyCatalogHint')"
      class="mac-addon__alert"
      data-testid="addon-legacy-hint"
    />

    <div v-if="activeTab === 'install'" class="mac-addon__install">
      <a-alert type="info" show-icon :message="$t('views.addon.index.kcdd945')" class="mac-addon__alert" />
      <a-spin :spinning="uploading">
        <a-upload-dragger
          :show-upload-list="false"
          accept=".zip"
          :before-upload="beforeUpload"
          data-testid="addon-upload"
        >
          <p>{{ $t('views.addon.index.k98c03e') }}</p>
        </a-upload-dragger>
      </a-spin>
    </div>

    <template v-else-if="activeTab === 'local'">
      <a-row :gutter="[16, 16]" data-testid="addon-card-list">
        <a-col v-for="item in displayRows" :key="item.slug" :xs="24" :sm="12" :md="8" :lg="6">
          <a-card size="small" class="mac-addon__card">
            <div class="mac-addon__card-head">
              <img v-if="item.image" :src="item.image" alt="" class="mac-addon__cover" referrerpolicy="no-referrer" />
              <div class="mac-addon__card-title" :data-testid="`addon-card-${item.slug}`">
                {{ item.name }}
                <a-tag :color="statusColor(item.status)" data-testid="addon-status">{{ statusLabel(item.status) }}</a-tag>
                <a-tag v-if="item.legacy_meta" data-testid="addon-legacy-tag">{{ $t('views.addon.index.legacyTag') }}</a-tag>
              </div>
            </div>
            <p v-if="item.intro" class="mac-addon__meta mac-addon__intro" data-testid="addon-intro">
              {{ $t('views.addon.index.intro') }}{{ item.intro }}
            </p>
            <p class="mac-addon__meta">{{ $t('views.addon.index.author') }}{{ item.author }}</p>
            <p class="mac-addon__meta">{{ $t('views.addon.index.version') }}{{ item.version }}</p>
            <p v-if="item.legacy_meta" class="mac-addon__meta">{{ $t('views.addon.index.price') }}{{ item.price }}</p>
            <p class="mac-addon__meta">{{ $t('views.addon.index.hooksLabel') }}{{ hookText(item) }}</p>
            <div class="mac-addon__actions">
              <a-button size="small" type="link" data-testid="addon-config" @click="openConfig(item)">
                {{ $t('views.addon.index.config') }}
              </a-button>
              <a-button
                v-if="item.slug === 'aivideo' && Number(item.status) !== 0"
                size="small"
                type="link"
                data-testid="addon-aivideo-board"
                @click="openAivideoBoard"
              >
                {{ $t('views.aivideo.entry') }}
              </a-button>
              <a-button
                v-if="Number(item.status) === 0"
                size="small"
                type="link"
                data-testid="addon-install"
                @click="doInstall(item)"
              >
                {{ $t('views.addon.index.install') }}
              </a-button>
              <template v-else>
                <a-button
                  v-if="Number(item.status) === 2"
                  size="small"
                  type="link"
                  data-testid="addon-stop"
                  @click="doToggle(item, false)"
                >
                  {{ $t('views.addon.index.stop') }}
                </a-button>
                <a-button
                  v-else
                  size="small"
                  type="link"
                  data-testid="addon-enable"
                  @click="doToggle(item, true)"
                >
                  {{ $t('views.common.enable') }}
                </a-button>
                <a-button size="small" type="link" danger data-testid="addon-uninstall" @click="openUninstall(item)">
                  {{ $t('views.addon.index.k81824c') }}
                </a-button>
              </template>
            </div>
          </a-card>
        </a-col>
        <a-col v-if="!displayRows.length" :span="24">
          <a-empty :description="$t('views.addon.index.k5b94bc')" />
        </a-col>
      </a-row>
      <div v-if="activeTab === 'local' && total > PAGE_SIZE" class="mac-addon__pager">
        <a-pagination
          v-model:current="page"
          :total="total"
          :page-size="PAGE_SIZE"
          :show-size-changer="false"
          size="small"
          data-testid="addon-pager"
          @change="loadPlugins"
        />
      </div>

    </template>

    <a-drawer
      v-model:open="configOpen"
      :title="configTitle"
      width="600"
      destroy-on-close
      @close="resetConfig"
    >
      <div data-testid="addon-config-drawer">
        <a-form v-if="schemaMode && schemaFields.length" layout="vertical" data-testid="addon-schema-form">
          <a-form-item
            v-for="field in schemaFields"
            :key="field.key"
            :label="field.label"
            :extra="schemaExtra(field)"
            :required="field.required"
          >
            <a-radio-group
              v-if="field.type === 'bool'"
              v-model:value="schemaText[field.key]"
              :data-testid="`addon-schema-field-${field.key}`"
            >
              <a-radio value="1">{{ $t('views.common.open') }}</a-radio>
              <a-radio value="0">{{ $t('views.common.disable') }}</a-radio>
            </a-radio-group>
            <a-input-number
              v-else-if="field.type === 'int'"
              :value="nullableValue(schemaNumber[field.key])"
              @update:value="(v) => (schemaNumber[field.key] = toNumberOrNull(v))"
              :min="field.min ?? undefined"
              :max="field.max ?? undefined"
              :precision="0"
              style="width: 200px"
              :data-testid="`addon-schema-field-${field.key}`"
            />
            <MacTypePicker
              v-else-if="field.type === 'type_id'"
              v-model="schemaText[field.key]"
              :mid="field.mid ?? 1"
              :multiple="schemaMultiple(field)"
              block
              :input-test-id="`addon-cfg-${field.key}`"
            />
            <a-radio-group
              v-else-if="field.type === 'enum' && field.options.length <= 4"
              v-model:value="schemaText[field.key]"
              :data-testid="`addon-schema-field-${field.key}`"
            >
              <a-radio v-for="opt in field.options" :key="opt.value" :value="opt.value">{{ opt.label }}</a-radio>
            </a-radio-group>
            <a-select
              v-else-if="field.type === 'enum'"
              v-model:value="schemaText[field.key]"
              :options="field.options"
              :data-testid="`addon-schema-field-${field.key}`"
            />
            <a-select
              v-else-if="field.type === 'string_list'"
              v-model:value="schemaList[field.key]"
              mode="tags"
              :token-separators="[',']"
              :open="false"
              :placeholder="$t('views.addon.index.listItemPlaceholder')"
              :data-testid="`addon-schema-field-${field.key}`"
            />
            <a-input-password
              v-else-if="field.secret"
              v-model:value="schemaText[field.key]"
              :maxlength="field.max_length ?? undefined"
              autocomplete="new-password"
              :data-testid="`addon-schema-field-${field.key}`"
            />
            <a-input
              v-else
              v-model:value="schemaText[field.key]"
              :maxlength="field.max_length ?? undefined"
              :data-testid="`addon-schema-field-${field.key}`"
            />
          </a-form-item>
        </a-form>
        <a-form v-else-if="configFields.length" layout="vertical">
          <a-form-item v-for="field in configFields" :key="field.key" :label="fieldLabel(field)">
            <a-radio-group
              v-if="field.type === 'switch'"
              v-model:value="configText[field.key]"
              :data-testid="`addon-config-${field.key}`"
            >
              <a-radio value="1">{{ $t('views.common.open') }}</a-radio>
              <a-radio value="0">{{ $t('views.common.disable') }}</a-radio>
            </a-radio-group>
            <a-input
              v-else-if="field.type === 'number'"
              v-model:value="configText[field.key]"
              :placeholder="rangeHint(field)"
              :data-testid="`addon-config-${field.key}`"
            />
            <a-radio-group
              v-else-if="field.type === 'radio'"
              v-model:value="configText[field.key]"
              :data-testid="`addon-config-${field.key}`"
            >
              <a-radio v-for="opt in radioOptions(field)" :key="opt.value" :value="opt.value">
                {{ opt.label }}
              </a-radio>
            </a-radio-group>
            <a-select
              v-else-if="field.type === 'select'"
              v-model:value="configText[field.key]"
              :options="selectOptions(field)"
              :data-testid="`addon-config-${field.key}`"
            />
            <a-checkbox-group
              v-else
              v-model:value="configList[field.key]"
              :options="selectOptions(field)"
              :data-testid="`addon-config-${field.key}`"
            />
          </a-form-item>
        </a-form>
        <a-empty v-else :description="$t('views.addon.index.configEmpty')" data-testid="addon-config-empty" />

        <div v-if="isLoginBg" class="mac-addon__images" data-testid="addon-config-images">
          <div class="mac-addon__images-head">
            <span class="mac-addon__images-title">{{ $t('views.addon.loginbg.title') }}</span>
            <a-button size="small" :loading="imageUploading" data-testid="loginbg-upload" @click="openImagePicker">
              <template #icon><UploadOutlined /></template>
              {{ $t('views.addon.loginbg.upload') }}
            </a-button>
          </div>
          <p class="mac-addon__images-hint">{{ $t('views.addon.loginbg.uploadHint') }}</p>

          <div v-for="(row, idx) in imageRows" :key="row.key" class="mac-addon__image-row">
            <div class="mac-addon__image-thumb">
              <img v-if="row.url && !brokenKeys.includes(row.key)" :src="row.url" alt="" @error="markImageBroken(row.key)" />
              <PictureOutlined v-else class="mac-addon__image-icon" />
            </div>
            <div class="mac-addon__image-fields">
              <a-input
                v-model:value="row.copyright"
                :maxlength="LOGIN_BG_COPYRIGHT_MAX"
                :placeholder="$t('views.addon.loginbg.copyrightPlaceholder')"
                :data-testid="`loginbg-copyright-${idx}`"
              />
              <div class="mac-addon__image-line">
                <a-input
                  v-model:value="row.sort"
                  style="width: 84px"
                  :placeholder="$t('views.addon.loginbg.sort')"
                  :data-testid="`loginbg-sort-${idx}`"
                />
                <a-radio-group v-model:value="row.status" size="small" :data-testid="`loginbg-status-${idx}`">
                  <a-radio value="1">{{ $t('views.common.enable') }}</a-radio>
                  <a-radio value="0">{{ $t('views.common.disable') }}</a-radio>
                </a-radio-group>
                <a-button
                  size="small"
                  type="link"
                  danger
                  :data-testid="`loginbg-remove-${idx}`"
                  @click="removeImageRow(idx)"
                >
                  {{ $t('views.common.delete') }}
                </a-button>
              </div>
            </div>
          </div>
          <a-empty v-if="!imageRows.length" :description="$t('views.addon.loginbg.empty')" />

          <input
            ref="imageFileRef"
            type="file"
            hidden
            accept="image/jpeg,image/png,image/gif,image/webp"
            @change="onImageFileChange"
          />
        </div>
      </div>
      <template #footer>
        <a-space>
          <a-button @click="configOpen = false">{{ $t('views.common.cancel') }}</a-button>
          <a-button
            type="primary"
            :loading="configSaving"
            :disabled="!editableFieldCount && !isLoginBg"
            data-testid="addon-config-save"
            @click="saveConfig"
          >
            {{ $t('views.common.save') }}
          </a-button>
        </a-space>
      </template>
    </a-drawer>

    <a-modal
      v-model:open="auditOpen"
      :title="$t('views.addon.index.pluginAuditTitle')"
      :footer="null"
      :width="720"
    >
      <div data-testid="addon-audit">
        <a-table
          :columns="auditColumns"
          :data-source="auditRows"
          :loading="auditLoading"
          :pagination="auditPagination"
          :scroll="{ y: 360 }"
          :locale="{ emptyText: $t('views.addon.index.auditEmpty') }"
          row-key="id"
          size="small"
          @change="onAuditTableChange"
        >
          <template #bodyCell="{ column, record }">
            <template v-if="column.key === 'created_at'">
              <span class="mac-addon__time">{{ record.created_at }}</span>
            </template>
            <template v-else-if="column.key === 'action'">{{ actionLabel(record.action) }}</template>
            <template v-else-if="column.key === 'result'">
              <a-tag :color="Number(record.success) === 1 ? 'green' : 'red'">
                <template #icon>
                  <CheckCircleFilled v-if="Number(record.success) === 1" />
                  <CloseCircleFilled v-else />
                </template>
                {{ Number(record.success) === 1 ? $t('views.addon.index.resultOk') : $t('views.addon.index.resultFail') }}
              </a-tag>
            </template>
          </template>
        </a-table>
      </div>
    </a-modal>

    <a-modal
      v-model:open="uninstallOpen"
      :title="$t('views.addon.index.uninstallTitle')"
      :confirm-loading="uninstallLoading"
      @ok="doUninstall"
    >
      <div data-testid="addon-uninstall-modal">
        <a-radio-group v-model:value="uninstallMode">
          <a-radio value="keep">{{ $t('views.addon.index.uninstallKeepData') }}</a-radio>
          <a-radio value="drop">{{ $t('views.addon.index.uninstallDropData') }}</a-radio>
        </a-radio-group>
        <p v-if="uninstallMode === 'drop'" class="mac-addon__danger-hint">
          {{ $t('views.addon.index.uninstallDropHint') }}
        </p>
      </div>
    </a-modal>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { nullableValue, toNumberOrNull } from '@/utils/antdValue'
  import { computed, nextTick, onMounted, ref, watch } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import { Modal, message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import MacTypePicker from '@/components/mac/MacTypePicker.vue'
  import CloudMarketPanel from './CloudMarketPanel.vue'
  import { useI18n, transformI18n } from '@/hooks/useI18n'
  import {
    CheckCircleFilled,
    CloseCircleFilled,
    HistoryOutlined,
    PictureOutlined,
    UploadOutlined,
  } from '@ant-design/icons-vue'
  import { fetchAdminAuditList } from '@/api/adminAudit'
  import type { AdminAudit } from '@/api/adminAudit'
  import {
    buildPluginConfigPayload,
    buildSchemaConfigPayload,
    disablePlugin,
    enablePlugin,
    fetchPluginConfigWithSchema,
    fetchPluginList,
    hasDedicatedConfigForm,
    installPlugin,
    installUploadedPlugin,
    PLUGIN_STATUS_KEYS,
    PLUGIN_UPLOAD_MAX_BYTES,
    pluginConfigFields,
    pluginConfigForm,
    schemaConfigForm,
    uninstallPlugin,
    updatePluginConfig,
    uploadPluginPackage,
    validatePluginConfig,
    validateSchemaConfig,
  } from '@/api/plugin'
  import type { Plugin, PluginConfigField, PluginConfigFieldSchema, UnsignedPluginUploadResponse } from '@/api/plugin'
  import { ApiError } from '@/adapters/http/types'
  import { uploadFile } from '@/api/upload'
  import { AdminLoginBgImageWriteRequestStatus } from '@/api/generated/models/adminLoginBgImageWriteRequestStatus'
  import {
    createLoginBgImage,
    deleteLoginBgImage,
    fetchLoginBgImageList,
    LOGIN_BG_ACCEPT_EXTS,
    LOGIN_BG_COPYRIGHT_MAX,
    updateLoginBgImage,
  } from '@/api/loginBg'
  import { drawerSchemaFields } from './drawerSchema'

  const { t } = useI18n()

  defineOptions({ name: 'AddonIndexPage' })

  const route = useRoute()
  const router = useRouter()
  const pageTitle = computed(() => transformI18n(route.meta?.title as string) || t('views.addon.index.k11217e'))

  const loading = ref(false)
  const activeTab = ref<'local' | 'cloud' | 'install'>('local')
  const search = ref('')
  const plugins = ref<Plugin[]>([])
  const total = ref(0)
  const page = ref(1)
  const PAGE_SIZE = 12
  const legacyCatalog = ref(false)
  const uploading = ref(false)

  const auditOpen = ref(false)
  const auditLoading = ref(false)
  const auditRows = ref<AdminAudit[]>([])
  const auditTotal = ref(0)
  const auditPage = ref(1)
  const AUDIT_PAGE_SIZE = 10
  const auditColumns = computed(() => [
    { title: t('views.addon.index.auditTime'), dataIndex: 'created_at', key: 'created_at', width: 170 },
    { title: t('views.addon.index.auditAction'), dataIndex: 'action', key: 'action', width: 110 },
    { title: t('views.addon.index.auditAdmin'), dataIndex: 'admin_username', key: 'admin_username', width: 120 },
    { title: t('views.addon.index.auditResult'), key: 'result', width: 100 },
  ])
  const auditPagination = computed(() => ({
    current: auditPage.value,
    pageSize: AUDIT_PAGE_SIZE,
    total: auditTotal.value,
    showSizeChanger: false,
    size: 'small' as const,
  }))

  const configOpen = ref(false)
  const configSaving = ref(false)
  const configTarget = ref<Plugin | null>(null)
  // 文本类（单选/短文本/下拉）与多选类分开存，模板绑定类型各自精确
  const configText = ref<Record<string, string>>({})
  const configList = ref<Record<string, string[]>>({})
  const configFields = computed<PluginConfigField[]>(() =>
    configTarget.value ? pluginConfigFields(configTarget.value.slug) : [],
  )
  // 通用表单：没有专用表单的插件按后端 schema 渲染
  const schemaMode = computed(() => !!configTarget.value && !hasDedicatedConfigForm(configTarget.value.slug))
  const schemaFields = ref<PluginConfigFieldSchema[]>([])
  const schemaText = ref<Record<string, string>>({})
  const schemaNumber = ref<Record<string, number | null>>({})
  const schemaList = ref<Record<string, string[]>>({})
  const editableFieldCount = computed(() => (schemaMode.value ? schemaFields.value.length : configFields.value.length))
  const configTitle = computed(() =>
    configTarget.value
      ? t('views.addon.index.addonConfigOf', { name: configTarget.value.name })
      : t('views.addon.index.addonConfig'),
  )

  /** 登录背景图的图片行（存在抽屉里，`id=0` 表示本次新上传、保存时才登记） */
  type ImageRow = {
    key: string
    id: number
    annex_id: number
    url: string
    copyright: string
    sort: string
    status: string
  }
  const imageRows = ref<ImageRow[]>([])
  const imageRemoved = ref<number[]>([])
  const imageUploading = ref(false)
  const imageFileRef = ref<HTMLInputElement | null>(null)
  const brokenKeys = ref<string[]>([])
  const isLoginBg = computed(() => configTarget.value?.slug === 'adminloginbg')

  const uninstallOpen = ref(false)
  const uninstallLoading = ref(false)
  const uninstallTarget = ref<Plugin | null>(null)
  const uninstallMode = ref<'keep' | 'drop'>('keep')

  const ACTION_KEYS: Record<string, string> = {
    install: 'views.addon.index.install',
    enable: 'views.common.enable',
    disable: 'views.addon.index.stop',
    uninstall: 'views.addon.index.k81824c',
  }

  const cloudPanel = ref<InstanceType<typeof CloudMarketPanel> | null>(null)

  // 本地应用的搜索与分页在服务端（slug/name/intro，同 v10 `Addon::downloaded`）；云市场页签见 CloudMarketPanel
  const displayRows = computed(() => (activeTab.value === 'local' ? plugins.value : []))

  function statusLabel(status: number) {
    const key = PLUGIN_STATUS_KEYS[Number(status)]
    return key ? t(`views.addon.index.${key}`) : String(status)
  }

  function statusColor(status: number) {
    if (Number(status) === 2) return 'green'
    if (Number(status) === 1) return 'blue'
    return 'default'
  }

  function hookText(item: Plugin) {
    return item.hooks && item.hooks.length ? item.hooks.join('、') : '—'
  }

  function actionLabel(action: string) {
    const key = ACTION_KEYS[String(action).replace(/^Plugin\//, '')]
    return key ? t(key) : action
  }

  function fieldLabel(field: PluginConfigField) {
    return t(`views.addon.index.fields.${field.labelKey}`)
  }

  function rangeHint(field: PluginConfigField) {
    return field.type === 'number' ? `${field.min}–${field.max}` : ''
  }

  function radioOptions(field: PluginConfigField) {
    if (field.type !== 'radio') return []
    return field.options.map((o) => ({ label: t(`views.addon.index.fields.${o.labelKey}`), value: o.value }))
  }

  function selectOptions(field: PluginConfigField) {
    if (field.type !== 'select' && field.type !== 'multi') return []
    return field.options.map((o) => ({ label: t(`views.addon.index.fields.${o.labelKey}`), value: o.value }))
  }

  async function loadPlugins() {
    loading.value = true
    try {
      const res = await fetchPluginList({
        search: search.value.trim(),
        offset: (page.value - 1) * PAGE_SIZE,
        limit: PAGE_SIZE,
      })
      plugins.value = res.items
      total.value = res.total
      legacyCatalog.value = res.legacy_catalog
    } catch (e) {
      message.error(t('views.addon.index.kec65c9'))
    } finally {
      loading.value = false
    }
  }

  /** 拉取插件操作记录（`target_resource=Plugin`）；没有审计读取权限时静默留空，不影响插件清单本身 */
  async function loadAudit(page = 1) {
    auditLoading.value = true
    try {
      const res = await fetchAdminAuditList({ targetResource: 'Plugin', page, limit: AUDIT_PAGE_SIZE })
      auditRows.value = res.list
      auditTotal.value = res.total
      auditPage.value = res.page
    } catch {
      auditRows.value = []
      auditTotal.value = 0
    } finally {
      auditLoading.value = false
    }
  }

  /** 点开即拉第一页（不依赖弹窗的动画完成事件，那个事件在一次 3s 等待里不一定到） */
  function openAudit() {
    auditOpen.value = true
    loadAudit(1)
  }

  function onAuditTableChange(pagination: { current?: number }) {
    loadAudit(pagination?.current || 1)
  }

  async function doInstall(item: Plugin) {
    try {
      await installPlugin(item.slug)
      message.success(t('views.addon.index.installDone'))
      await loadPlugins()
      if (auditOpen.value) await loadAudit(auditPage.value)
    } catch (e) {
      message.error(t('views.addon.index.operateFailed'))
    }
  }

  async function doToggle(item: Plugin, enable: boolean) {
    try {
      if (enable) await enablePlugin(item.slug)
      else await disablePlugin(item.slug)
      message.success(t('views.addon.index.statusAlreadyUpdate'))
      await loadPlugins()
      if (auditOpen.value) await loadAudit(auditPage.value)
    } catch (e) {
      message.error(t('views.addon.index.operateFailed'))
    }
  }

  /** AI 短视频任务台 */
  function openAivideoBoard() {
    router.push({ path: `/mac/${String(route.meta?.moduleKey || '11')}/addon/aivideo` })
  }

  function openUninstall(item: Plugin) {
    uninstallTarget.value = item
    uninstallMode.value = 'keep'
    uninstallOpen.value = true
  }

  async function doUninstall() {
    const target = uninstallTarget.value
    if (!target) return
    uninstallLoading.value = true
    try {
      await uninstallPlugin(target.slug, uninstallMode.value === 'drop')
      message.success(t('views.addon.index.k58d1fe'))
      uninstallOpen.value = false
      await loadPlugins()
      if (auditOpen.value) await loadAudit(auditPage.value)
    } catch (e) {
      message.error(t('views.addon.index.k037ee8'))
    } finally {
      uninstallLoading.value = false
    }
  }

  function onSearch() {
    page.value = 1
    loadPlugins()
  }

  let searchTimer: ReturnType<typeof setTimeout> | undefined
  watch(search, () => {
    if (searchTimer) clearTimeout(searchTimer)
    searchTimer = setTimeout(onSearch, 300)
  })

  function schemaMultiple(field: PluginConfigFieldSchema) {
    return (field as { multiple?: boolean }).multiple === true
  }

  function schemaExtra(field: PluginConfigFieldSchema) {
    if (field.help) return field.help
    if ((field.type === 'int' || field.type === 'type_id') && field.min !== null && field.max !== null) return `${field.min}–${field.max}`
    return undefined
  }

  function fillSchemaForm(schema: PluginConfigFieldSchema[], values: Record<string, unknown>) {
    const form = schemaConfigForm(schema, values)
    const text: Record<string, string> = {}
    const num: Record<string, number | null> = {}
    const list: Record<string, string[]> = {}
    for (const f of schema) {
      const v = form[f.key]
      if (f.type === 'string_list') list[f.key] = Array.isArray(v) ? v : []
      else if (f.type === 'int') num[f.key] = v === '' || Array.isArray(v) ? null : Number(v)
      else text[f.key] = typeof v === 'string' ? v : ''
    }
    schemaFields.value = drawerSchemaFields(schema)
    schemaText.value = text
    schemaNumber.value = num
    schemaList.value = list
  }

  function mergedSchemaForm() {
    const form: Record<string, string | string[]> = { ...schemaText.value, ...schemaList.value }
    for (const [k, v] of Object.entries(schemaNumber.value)) form[k] = v === null || v === undefined ? '' : String(v)
    return form
  }

  async function openConfig(item: Plugin) {
    configTarget.value = item
    configText.value = {}
    configList.value = {}
    schemaFields.value = []
    configOpen.value = true
    const fields = pluginConfigFields(item.slug)
    try {
      if (!hasDedicatedConfigForm(item.slug)) {
        const res = await fetchPluginConfigWithSchema(item.slug)
        fillSchemaForm(res.schema, res.values)
      } else if (fields.length) {
        const res = await fetchPluginConfigWithSchema(item.slug)
        splitConfigForm(fields, pluginConfigForm(fields, res.values))
      }
      if (item.slug === 'adminloginbg') {
        const page = await fetchLoginBgImageList({ page: 1, limit: 100 })
        imageRows.value = page.list.map((img) => ({
          key: `img-${img.id}`,
          id: img.id,
          annex_id: img.annex_id,
          url: img.url,
          copyright: img.copyright || '',
          sort: String(img.sort),
          status: String(img.status),
        }))
        imageRemoved.value = []
        brokenKeys.value = []
      }
    } catch (e) {
      message.error(t('views.addon.index.k49fd59'))
    }
  }

  function resetConfig() {
    configTarget.value = null
    configText.value = {}
    configList.value = {}
    schemaFields.value = []
    schemaText.value = {}
    schemaNumber.value = {}
    schemaList.value = {}
    imageRows.value = []
    imageRemoved.value = []
    brokenKeys.value = []
  }

  function markImageBroken(key: string) {
    if (!brokenKeys.value.includes(key)) brokenKeys.value = [...brokenKeys.value, key]
  }

  function openImagePicker() {
    imageFileRef.value?.click()
  }

  async function onImageFileChange() {
    const input = imageFileRef.value
    const file = input?.files && input.files.length ? input.files[0] : null
    if (input) input.value = ''
    if (!file) return
    const ext = (file.name.split('.').pop() || '').toLowerCase()
    if (!(LOGIN_BG_ACCEPT_EXTS as readonly string[]).includes(ext)) {
      message.warning(t('views.addon.loginbg.invalidFormat'))
      return
    }
    imageUploading.value = true
    try {
      const annex = await uploadFile(file, { type: 'image' })
      imageRows.value = [
        ...imageRows.value,
        {
          key: `new-${annex.id}`,
          id: 0,
          annex_id: annex.id,
          url: '',
          copyright: '',
          sort: String(imageRows.value.length + 1),
          status: '1',
        },
      ]
      message.success(t('views.addon.loginbg.uploadOk'))
    } catch (e) {
      message.error(t('views.addon.loginbg.uploadFailed'))
    } finally {
      imageUploading.value = false
    }
  }

  function removeImageRow(idx: number) {
    const row = imageRows.value[idx]
    if (row && row.id) imageRemoved.value = [...imageRemoved.value, row.id]
    imageRows.value = imageRows.value.filter((_, i) => i !== idx)
  }

  /** 保存背景图区块：先删、再逐行登记/更新（行数是个位数，不做差异比对，直接整体写回） */
  async function saveImages() {
    for (const id of imageRemoved.value) await deleteLoginBgImage(id)
    for (const row of imageRows.value) {
      const body = {
        copyright: row.copyright,
        sort: Number(row.sort),
        status:
          Number(row.status) === 1
            ? AdminLoginBgImageWriteRequestStatus.NUMBER_1
            : AdminLoginBgImageWriteRequestStatus.NUMBER_0,
      }
      if (row.id) await updateLoginBgImage(row.id, body)
      else await createLoginBgImage({ annex_id: row.annex_id, ...body })
    }
  }

  /** 拆分：多选进 configList，其余进 configText */
  function splitConfigForm(fields: PluginConfigField[], form: Record<string, string | string[]>) {
    const text: Record<string, string> = {}
    const list: Record<string, string[]> = {}
    for (const f of fields) {
      const v = form[f.key]
      if (f.type === 'multi') list[f.key] = Array.isArray(v) ? v : []
      else text[f.key] = typeof v === 'string' ? v : ''
    }
    configText.value = text
    configList.value = list
  }

  function mergedConfigForm() {
    return { ...configText.value, ...configList.value } as Record<string, string | string[]>
  }

  async function saveSchemaConfig(target: Plugin) {
    const schema = schemaFields.value
    const form = mergedSchemaForm()
    const invalid = validateSchemaConfig(schema, form)
    if (invalid) {
      const field = schema.find((f) => f.key === invalid.field)
      const label = field?.label || invalid.field
      if (invalid.reason === 'invalidNumber') message.warning(t('views.addon.index.errInvalidNumber'))
      else if (invalid.reason === 'outOfRange') message.warning(t('views.addon.index.errOutOfRange', { min: field?.min ?? '', max: field?.max ?? '' }))
      else if (invalid.reason === 'required') message.warning(t('views.addon.index.errRequired', { label }))
      else message.warning(t('views.addon.index.errTooLong', { label, max: field?.max_length ?? '' }))
      return
    }
    configSaving.value = true
    try {
      await updatePluginConfig(target.slug, buildSchemaConfigPayload(schema, form))
      message.success(t('views.addon.index.configAlreadySave'))
      configOpen.value = false
    } catch (e) {
      message.error(e instanceof ApiError ? e.message : t('views.addon.loginbg.saveFailed'))
    } finally {
      configSaving.value = false
    }
  }

  async function saveConfig() {
    const target = configTarget.value
    if (!target) return
    if (schemaMode.value) {
      await saveSchemaConfig(target)
      return
    }
    const fields = pluginConfigFields(target.slug)
    if (isLoginBg.value && imageRows.value.some((r) => !/^-?\d+$/.test(r.sort.trim()))) {
      message.warning(t('views.addon.loginbg.errSort'))
      return
    }
    const form = mergedConfigForm()
    const invalid = fields.length ? validatePluginConfig(fields, form) : null
    if (invalid) {
      const field = fields.find((f) => f.key === invalid.field)
      if (invalid.reason === 'invalidNumber') message.warning(t('views.addon.index.errInvalidNumber'))
      else if (invalid.reason === 'outOfRange') {
        const min = field && field.type === 'number' ? field.min : 0
        const max = field && field.type === 'number' ? field.max : 0
        message.warning(t('views.addon.index.errOutOfRange', { min, max }))
      } else message.warning(t('views.addon.index.errEmptyMulti'))
      return
    }
    configSaving.value = true
    try {
      if (fields.length) await updatePluginConfig(target.slug, buildPluginConfigPayload(fields, form))
      if (isLoginBg.value) await saveImages()
      message.success(t('views.addon.loginbg.saved'))
      configOpen.value = false
    } catch (e) {
      message.error(t('views.addon.loginbg.saveFailed'))
    } finally {
      configSaving.value = false
    }
  }

  /** 前端预检同后端（zip、≤10MB），不合格不发请求；返回 false 交给自己的上传流程，不走 a-upload 的默认上传 */
  function beforeUpload(file: File) {
    if (!/\.zip$/i.test(file.name)) {
      message.warning(t('views.addon.index.uploadNotZip'))
      return false
    }
    if (file.size > PLUGIN_UPLOAD_MAX_BYTES) {
      message.warning(t('views.addon.index.uploadTooLarge'))
      return false
    }
    void doUpload(file, false)
    return false
  }

  async function doUpload(file: File, confirmUnsigned: boolean) {
    uploading.value = true
    try {
      const res = await uploadPluginPackage(file, confirmUnsigned)
      askInstall(res)
    } catch (e) {
      // 站长打开了 upload_require_confirm：确认风险后带确认字面量重试
      if (e instanceof ApiError && e.error === 'plugin_upload_confirmation_required' && !confirmUnsigned) {
        Modal.confirm({
          title: t('views.addon.index.uploadConfirmUnsignedTitle'),
          content: t('views.addon.index.uploadConfirmUnsigned'),
          onOk: () => doUpload(file, true),
        })
      } else {
        message.error(e instanceof ApiError ? e.message : t('views.addon.index.uploadFailed'))
      }
    } finally {
      uploading.value = false
    }
  }

  function askInstall(res: UnsignedPluginUploadResponse) {
    Modal.confirm({
      title: t('views.addon.index.uploadInstallTitle'),
      content: t('views.addon.index.uploadInstallConfirm', { name: res.manifest.name, slug: res.slug }),
      okText: t('views.addon.index.install'),
      cancelText: t('views.addon.index.uploadInstallLater'),
      onOk: async () => {
        try {
          await installUploadedPlugin(res.slug, res.version)
          message.success(t('views.addon.index.installDone'))
          search.value = ''
          page.value = 1
          activeTab.value = 'local'
          await loadPlugins()
        } catch (e) {
          message.error(e instanceof ApiError ? e.message : t('views.addon.index.k6f5b5e'))
        }
      },
    })
  }

  watch(activeTab, async (tab) => {
    if (tab === 'local') loadPlugins()
    if (tab === 'cloud') {
      await nextTick()
      cloudPanel.value?.load()
    }
  })

  onMounted(async () => {
    await loadPlugins()
  })
</script>

<style lang="less" scoped>
  .mac-addon__tabs {
    margin-bottom: 16px;
  }

  .mac-addon__toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    margin-bottom: 16px;
  }

  .mac-addon__alert {
    margin-bottom: 16px;
  }

  .mac-addon__install {
    max-width: 520px;
  }

  .mac-addon__card-head {
    display: flex;
    align-items: center;
    gap: 8px;
  }

  .mac-addon__cover {
    flex: none;
    width: 40px;
    height: 40px;
    object-fit: cover;
    border-radius: 4px;
  }

  .mac-addon__intro {
    display: -webkit-box;
    overflow: hidden;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
  }

  .mac-addon__pager {
    display: flex;
    justify-content: flex-end;
    margin-top: 16px;
  }

  .mac-addon__card-title {
    flex-wrap: wrap;
    display: flex;
    align-items: center;
    gap: 8px;
    margin-bottom: 8px;
    font-weight: 600;
  }

  .mac-addon__meta {
    margin: 0 0 4px;
    color: rgba(0, 0, 0, 0.65);
    font-size: 12px;
  }

  .mac-addon__actions {
    margin-top: 8px;
  }

  .mac-addon__danger-hint {
    margin: 12px 0 0;
    color: #ff4d4f;
    font-size: 12px;
  }

  .mac-addon__images {
    margin-top: 16px;
    padding-top: 16px;
    border-top: 1px solid rgba(0, 0, 0, 0.06);
  }

  .mac-addon__images-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
  }

  .mac-addon__images-title {
    font-weight: 600;
  }

  .mac-addon__images-hint {
    margin: 4px 0 12px;
    color: rgba(0, 0, 0, 0.45);
    font-size: 12px;
  }

  .mac-addon__image-row {
    display: flex;
    gap: 12px;
    padding: 8px 0;
    border-bottom: 1px solid rgba(0, 0, 0, 0.04);
  }

  .mac-addon__image-thumb {
    flex: none;
    width: 96px;
    height: 54px;
    display: flex;
    align-items: center;
    justify-content: center;
    overflow: hidden;
    border-radius: 4px;
    background: rgba(0, 0, 0, 0.04);
  }

  .mac-addon__image-thumb img {
    width: 100%;
    height: 100%;
    object-fit: cover;
    display: block;
  }

  .mac-addon__image-icon {
    color: rgba(0, 0, 0, 0.25);
  }

  .mac-addon__image-fields {
    flex: 1;
    min-width: 0;
  }

  .mac-addon__image-line {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-top: 8px;
  }

  .mac-addon__time {
    color: rgba(0, 0, 0, 0.65);
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
  }
</style>
