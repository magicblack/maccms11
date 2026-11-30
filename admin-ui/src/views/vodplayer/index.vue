<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-vodcfg__toolbar">
      <div class="mac-flex-wrap">
        <a-button type="primary" :data-testid="`${testIdPrefix}-add-btn`" @click="openCreate">
          <template #icon><PlusOutlined /></template>
          {{ $t('views.common.add') }}
        </a-button>
        <a-button :data-testid="`${testIdPrefix}-import-btn`" @click="onImport">{{ $t('views.vodplayer.import') }}</a-button>
        <a-button :disabled="!selectedKeys.length" @click="batchField('status', '1')">{{ $t('views.common.enable') }}</a-button>
        <a-button :disabled="!selectedKeys.length" @click="batchField('status', '0')">{{ $t('views.common.disable') }}</a-button>
        <a-button :disabled="!selectedKeys.length" @click="batchField('ps', '1')">{{ $t('views.vodplayer.k3e2741') }}</a-button>
        <a-button :disabled="!selectedKeys.length" @click="batchField('ps', '0')">{{ $t('views.vodplayer.k32b112') }}</a-button>
        <a-button :disabled="!selectedKeys.length" :data-testid="`${testIdPrefix}-batch-parse-btn`" @click="parseUrlOpen = true">
          {{ $t('components.configFields.dictBatchParseUrl') }}
        </a-button>
        <a-button :disabled="!selectedKeys.length" danger :data-testid="`${testIdPrefix}-batch-delete-btn`" @click="batchRemove">
          {{ $t('components.configFields.dictBatchDelete') }}
        </a-button>
        <a-button :type="sortDirty ? 'primary' : 'default'" :data-testid="`${testIdPrefix}-save-sorts-btn`" @click="saveSorts">
          {{ $t('components.configFields.dictSaveSorts') }}
        </a-button>
        <a-button v-if="v11Api" data-testid="vod-replace-flag-btn" @click="openReplaceFlag">
          {{ $t('views.vodplayer.kb8252e') }}
        </a-button>
      </div>
    </div>

    <a-table
      :columns="columns"
      :data-source="rows"
      :pagination="false"
      :row-selection="rowSelection"
      row-key="from"
      size="small"
      :scroll="{ x: 1280 }"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'sort'">
          <a-input-number
            :value="sortValue((record as VodConfigRow))"
            :min="0"
            :max="65535"
            size="small"
            style="width: 90px"
            :data-testid="`${testIdPrefix}-sort-${record.from}`"
            @update:value="(v) => setSortDraft((record as VodConfigRow), toNumberOrNull(v))"
          />
        </template>
        <template v-else-if="column.key === 'status'">
          <a-tag :color="Number(record.status) === 1 ? 'green' : 'default'">
            {{ statusTag(record.status) }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'ps'">
          <a-tag :color="Number(record.ps) === 1 ? 'green' : 'default'">
            {{ statusTag(record.ps) }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'target'">
          <a-tag :color="record.target !== '_blank' ? 'green' : 'default'">
            {{ targetLabel(record.target) }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small">
            <a-dropdown>
              <a :data-testid="`${testIdPrefix}-export-${record.from}`">{{ $t('views.vodplayer.export') }}</a>
              <template #overlay>
                <a-menu>
                  <a-menu-item key="v10" :data-testid="`${testIdPrefix}-export-v10-${record.from}`" @click="onExport((record as VodConfigRow), 'v10')">
                    {{ $t('components.configFields.dictExportV10') }}
                  </a-menu-item>
                  <a-menu-item key="v11" @click="onExport((record as VodConfigRow), 'v11')">{{ $t('components.configFields.dictExportV11') }}</a-menu-item>
                </a-menu>
              </template>
            </a-dropdown>
            <a @click="openEdit((record as VodConfigRow))">{{ $t('views.common.edit') }}</a>
            <a class="mac-vodcfg__danger" @click="removeOne((record as VodConfigRow))">{{ $t('views.common.delete') }}</a>
          </a-space>
        </template>
      </template>
    </a-table>

    <a-drawer
      v-model:open="drawerOpen"
      :title="isEdit ? $t('views.vodplayer.editPlayer') : $t('views.vodplayer.addPlayer')"
      width="640"
      destroy-on-close
      @close="resetDrawer"
    >
      <a-tabs v-model:active-key="drawerTab">
        <a-tab-pane key="base" :tab="$t('views.vodplayer.tabBasic')">
          <a-form layout="vertical" :model="editModel" :data-testid="`${testIdPrefix}-edit-form`">
            <a-form-item :label="$t('views.common.status')">
              <a-radio-group v-model:value="editModel.status" :data-testid="`${testIdPrefix}-status`">
                <a-radio :value="0">{{ $t('views.common.disable') }}</a-radio>
                <a-radio :value="1">{{ $t('views.common.enable') }}</a-radio>
              </a-radio-group>
            </a-form-item>
            <a-form-item :label="$t('views.vodplayer.code')" required>
              <a-input v-model:value="editModel.from" :readonly="isEdit" :data-testid="`${testIdPrefix}-from`" />
            </a-form-item>
            <a-form-item :label="$t('views.vodplayer.k5e68f5')">
              <a-radio-group v-model:value="editModel.target" :data-testid="`${testIdPrefix}-target`">
                <a-radio value="_self">{{ $t('views.vodplayer.current') }}</a-radio>
                <a-radio value="_blank">{{ $t('views.vodplayer.k3b50a2') }}</a-radio>
              </a-radio-group>
            </a-form-item>
            <a-form-item :label="$t('views.vodplayer.kdb5fb2')">
              <a-radio-group v-model:value="editModel.ps" :data-testid="`${testIdPrefix}-ps`">
                <a-radio :value="0">{{ $t('views.common.disable') }}</a-radio>
                <a-radio :value="1">{{ $t('views.common.enable') }}</a-radio>
              </a-radio-group>
            </a-form-item>
            <a-form-item :label="$t('views.vodplayer.k2b3e9e')">
              <a-input v-model:value="editModel.parse" :data-testid="`${testIdPrefix}-parse`" />
            </a-form-item>
            <a-form-item :label="$t('views.common.sort')">
              <a-input-number v-model:value="editModel.sort" :min="0" style="width: 140px" />
            </a-form-item>
            <a-form-item :label="$t('views.common.name')" required>
              <a-input v-model:value="editModel.show" :data-testid="`${testIdPrefix}-show`" />
            </a-form-item>
            <a-form-item :label="$t('views.common.remark')">
              <a-input v-model:value="editModel.des" />
            </a-form-item>
            <a-form-item :label="$t('views.common.tip')">
              <a-textarea v-model:value="editModel.tip" :rows="3" />
            </a-form-item>
          </a-form>
        </a-tab-pane>
        <a-tab-pane key="i18n" :tab="$t('components.configFields.dictTabI18n')">
          <VodConfigI18nPane
            v-model="editModel.i18n"
            :module="MODULE"
            :source="{ show: editModel.show, des: editModel.des, tip: editModel.tip }"
            :test-id-prefix="testIdPrefix"
          />
        </a-tab-pane>
        <a-tab-pane key="code" :tab="$t('views.vodplayer.tabCode')">
          <a-textarea
            v-model:value="editModel.code"
            :rows="16"
            :placeholder="$t('views.vodplayer.codePlaceholder', { code: $t('views.vodplayer.code') })"
            :data-testid="`${testIdPrefix}-code`"
          />
        </a-tab-pane>
      </a-tabs>
      <template #footer>
        <a-space>
          <a-button @click="drawerOpen = false">{{ $t('views.common.cancel') }}</a-button>
          <a-button type="primary" :data-testid="`${testIdPrefix}-save-btn`" :loading="saving" @click="submitDrawer">
            {{ $t('views.common.save') }}
          </a-button>
        </a-space>
      </template>
    </a-drawer>

    <a-modal
      v-model:open="parseUrlOpen"
      :title="$t('components.configFields.dictBatchParseUrl')"
      :cancel-text="$t('views.common.cancel')"
      @ok="submitParseUrl"
    >
      <a-input
        v-model:value="parseUrlValue"
        :placeholder="$t('components.configFields.dictParseUrlPlaceholder')"
        :data-testid="`${testIdPrefix}-batch-parse-input`"
      />
    </a-modal>

    <MacTextImportModal
      v-model:open="importOpen"
      v-model:text="importText"
      :title="$t('views.vodplayer.k418409')"
      :ok-text="$t('views.vodplayer.import')"
      :cancel-text="$t('views.common.cancel')"
      :confirm-loading="importing"
      :paste-placeholder="$t('views.vodplayer.k3ccd87')"
      :drag-hint="$t('views.vodplayer.k00d7a6')"
      test-id="vodplayer-import-text"
      @ok="submitImport"
      @download-template="downloadTemplate"
    />

    <a-modal
      v-model:open="replaceFlagOpen"
      :title="$t('views.vodplayer.kd77c23')"
      :ok-text="$t('views.vodplayer.execute')"
      :cancel-text="$t('views.common.cancel')"
      :confirm-loading="replaceFlagSaving"
      data-testid="vod-replace-flag-modal"
      @ok="submitReplaceFlag"
    >
      <a-alert
        type="info"
        show-icon
        style="margin-bottom: 12px"
        :message="$t('views.vodplayer.k2480ee')"
      />
      <a-form layout="vertical">
        <a-form-item :label="$t('views.vodplayer.k721bc4')" required>
          <a-input v-model:value="replaceFlagForm.old" data-testid="vod-replace-flag-old" />
        </a-form-item>
        <a-form-item :label="$t('views.vodplayer.k014778')" required>
          <a-input v-model:value="replaceFlagForm.new" data-testid="vod-replace-flag-new" />
        </a-form-item>
        <a-form-item :label="$t('views.vodplayer.range')">
          <a-select v-model:value="replaceFlagForm.scope" :options="replaceFlagScopeOptions" />
        </a-form-item>
      </a-form>
    </a-modal>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { toNumberOrNull } from '@/utils/antdValue'
  import { computed, reactive, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import { PlusOutlined } from '@ant-design/icons-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import MacTextImportModal from '@/components/mac/MacTextImportModal.vue'
  import VodConfigI18nPane from '@/components/mac/VodConfigI18nPane.vue'
  import { replaceVodSourceFlag } from '@/api/vod'
  import { useVodConfigImportExport } from '@/composables/useVodConfigImportExport'
  import { useVodConfigList } from '@/composables/useVodConfigList'
  import type { VodConfigRow } from '@/api/vodConfig'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'VodplayerIndexPage' })

  const MODULE = 'vodplayer' as const

  const {
    pageTitle,
    testIdPrefix,
    loading,
    load,
    saving,
    rows,
    selectedKeys,
    drawerOpen,
    drawerTab,
    editModel,
    isEdit,
    columns,
    rowSelection,
    statusTag,
    targetLabel,
    openCreate,
    openEdit,
    submitDrawer,
    removeOne,
    batchField,
    batchRemove,
    sortValue,
    setSortDraft,
    sortDirty,
    saveSorts,
    parseUrlOpen,
    parseUrlValue,
    submitParseUrl,
    resetDrawer,
  } = useVodConfigList({
    module: MODULE,
    pageTitle: () => t('views.vodplayer.k0eda7c'),
    testIdPrefix: 'vodplayer',
    mode: 'extended',
  })

  const v11Api = true
  const {
    importOpen,
    importText,
    importing,
    onImport,
    submitImport,
    downloadTemplate,
    onExport,
  } = useVodConfigImportExport('vodplayer', load)
  const replaceFlagOpen = ref(false)
  const replaceFlagSaving = ref(false)
  const replaceFlagForm = reactive({
    old: '',
    new: '',
    scope: 'both' as 'play' | 'down' | 'both',
  })
  const replaceFlagScopeOptions = computed(() => [
    { label: t('views.vodplayer.kce1fd2'), value: 'both' },
    { label: t('views.vodplayer.k8da385'), value: 'play' },
    { label: t('views.vodplayer.kac98c0'), value: 'down' },
  ])

  function openReplaceFlag() {
    replaceFlagForm.old = ''
    replaceFlagForm.new = ''
    replaceFlagForm.scope = 'both'
    replaceFlagOpen.value = true
  }

  async function submitReplaceFlag() {
    const oldCode = replaceFlagForm.old.trim()
    const newCode = replaceFlagForm.new.trim()
    if (!oldCode || !newCode) {
      message.warning(t('views.vodplayer.k4d438f'))
      return
    }
    if (oldCode === newCode) {
      message.warning(t('views.vodplayer.kad1381'))
      return
    }
    replaceFlagSaving.value = true
    try {
      const res = await replaceVodSourceFlag(oldCode, newCode, replaceFlagForm.scope)
      const play = res.play ?? 0
      const down = res.down ?? 0
      message.success(t('views.vodplayer.syncLineResult', { play, down }))
      replaceFlagOpen.value = false
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.vodplayer.kb31327'))
    } finally {
      replaceFlagSaving.value = false
    }
  }
</script>

<style lang="less" scoped>
  .mac-vodcfg__toolbar {
    margin-bottom: 12px;
  }

  .mac-vodcfg__danger {
    color: #ff4d4f;
  }
</style>
