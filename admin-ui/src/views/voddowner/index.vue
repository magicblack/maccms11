<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-vodcfg__toolbar">
      <div class="mac-flex-wrap">
        <a-button type="primary" :data-testid="`${testIdPrefix}-add-btn`" @click="openCreate">
          <template #icon><PlusOutlined /></template>
          {{ $t('views.common.add') }}
        </a-button>
        <a-button :data-testid="`${testIdPrefix}-import-btn`" @click="onImport">{{ $t('views.voddowner.import') }}</a-button>
        <a-button :disabled="!selectedKeys.length" @click="batchField('status', '1')">{{ $t('views.common.enable') }}</a-button>
        <a-button :disabled="!selectedKeys.length" @click="batchField('status', '0')">{{ $t('views.common.disable') }}</a-button>
        <a-button :disabled="!selectedKeys.length" @click="batchField('ps', '1')">{{ $t('views.vodplayer.k3e2741') }}</a-button>
        <a-button :disabled="!selectedKeys.length" @click="batchField('ps', '0')">{{ $t('views.vodplayer.k32b112') }}</a-button>
        <a-button :disabled="!selectedKeys.length" danger :data-testid="`${testIdPrefix}-batch-delete-btn`" @click="batchRemove">
          {{ $t('components.configFields.dictBatchDelete') }}
        </a-button>
        <a-button :type="sortDirty ? 'primary' : 'default'" :data-testid="`${testIdPrefix}-save-sorts-btn`" @click="saveSorts">
          {{ $t('components.configFields.dictSaveSorts') }}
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
      :scroll="{ x: 960 }"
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
        <template v-else-if="column.key === 'action'">
          <a-space size="small">
            <a-dropdown>
              <a :data-testid="`${testIdPrefix}-export-${record.from}`">{{ $t('views.voddowner.export') }}</a>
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
      :title="isEdit ? $t('views.voddowner.editDownloader') : $t('views.voddowner.addDownloader')"
      width="560"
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
            <a-form-item :label="$t('views.voddowner.code')" required>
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
              <a-textarea v-model:value="editModel.tip" :rows="3" :data-testid="`${testIdPrefix}-tip`" />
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

    <MacTextImportModal
      v-model:open="importOpen"
      v-model:text="importText"
      :title="$t('views.voddowner.k61e640')"
      :ok-text="$t('views.voddowner.import')"
      :cancel-text="$t('views.common.cancel')"
      :confirm-loading="importing"
      :paste-placeholder="$t('views.voddowner.k0ebe4d')"
      :drag-hint="$t('views.voddowner.kf47098')"
      @ok="submitImport"
      @download-template="downloadTemplate"
    />
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { toNumberOrNull } from '@/utils/antdValue'
  import { PlusOutlined } from '@ant-design/icons-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import MacTextImportModal from '@/components/mac/MacTextImportModal.vue'
  import VodConfigI18nPane from '@/components/mac/VodConfigI18nPane.vue'
  import { useVodConfigImportExport } from '@/composables/useVodConfigImportExport'
  import { useVodConfigList } from '@/composables/useVodConfigList'
  import type { VodConfigRow } from '@/api/vodConfig'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'VoddownerIndexPage' })

  const MODULE = 'voddowner' as const

  const {
    pageTitle,
    testIdPrefix,
    loading,
    load,
    saving,
    rows,
    drawerOpen,
    editModel,
    isEdit,
    columns,
    statusTag,
    openCreate,
    openEdit,
    submitDrawer,
    removeOne,
    resetDrawer,
    rowSelection,
    selectedKeys,
    drawerTab,
    batchField,
    batchRemove,
    sortValue,
    setSortDraft,
    sortDirty,
    saveSorts,
  } = useVodConfigList({
    module: MODULE,
    pageTitle: () => t('views.voddowner.k7613bc'),
    testIdPrefix: 'voddowner',
    mode: 'simple',
  })

  const {
    importOpen,
    importText,
    importing,
    onImport,
    submitImport,
    downloadTemplate,
    onExport,
  } = useVodConfigImportExport('voddowner', load)
</script>

<style lang="less" scoped>
  .mac-vodcfg__toolbar {
    margin-bottom: 12px;
  }

  .mac-vodcfg__danger {
    color: #ff4d4f;
  }
</style>
