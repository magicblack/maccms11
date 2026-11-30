<template>
  <MacPageShell :title="$t('views.art.batchActionArticle')" :loading="loading" :show-footer="false">
    <a-form layout="vertical" class="mac-art-batch" data-testid="art-batch-form">
      <BatchTaskProgress :task="task" />
      <a-card :title="$t('views.art.filterItem')" size="small" style="margin-bottom: 16px">
        <a-row :gutter="16">
          <a-col :span="6">
            <a-form-item :label="$t('views.art.category')">
              <a-select
                v-model:value="filters.type"
                allow-clear
                :placeholder="$t('views.common.all')"
                :options="typeOptions"
                data-testid="art-batch-type"
              />
            </a-form-item>
          </a-col>
          <a-col :span="6">
            <a-form-item :label="$t('views.art.auditStatus')">
              <a-select
                v-model:value="filters.status"
                allow-clear
                :placeholder="$t('views.common.all')"
                :options="ART_STATUS_OPTIONS"
                data-testid="art-batch-status"
              />
            </a-form-item>
          </a-col>
          <a-col :span="6">
            <a-form-item :label="$t('views.art.recommend')">
              <a-select
                v-model:value="filters.level"
                allow-clear
                :placeholder="$t('views.common.all')"
                :options="ART_LEVEL_OPTIONS"
                data-testid="art-batch-level"
              />
            </a-form-item>
          </a-col>
          <a-col :span="6">
            <a-form-item :label="$t('views.art.lock')">
              <a-select
                v-model:value="filters.lock"
                allow-clear
                :placeholder="$t('views.common.all')"
                :options="ART_LOCK_OPTIONS"
                data-testid="art-batch-lock"
              />
            </a-form-item>
          </a-col>
        </a-row>
        <a-form-item :label="$t('views.art.searchName')">
          <a-input v-model:value="filters.wd" allow-clear data-testid="art-batch-wd" />
        </a-form-item>
      </a-card>

      <a-card :title="$t('views.art.batchDelete')" size="small" style="margin-bottom: 16px">
        <a-radio-group v-model:value="batchDelMode">
          <a-radio value="1">{{ $t('views.art.k1e96a9') }}</a-radio>
          <a-radio value="4">{{ $t('views.art.k96d2b7') }}</a-radio>
        </a-radio-group>
        <div style="margin-top: 12px">
          <a-button danger data-testid="art-batch-del-run" :loading="running" @click="runBatchDelete">
            {{ $t('views.art.batchDelete') }}
          </a-button>
        </div>
      </a-card>

      <a-card :title="$t('views.art.batchSet')" size="small" style="margin-bottom: 16px">
        <a-space direction="vertical" style="width: 100%" :size="16">
          <div class="mac-art-batch__row">
            <a-checkbox v-model:checked="ops.level" data-testid="art-batch-op-level">
              {{ $t('views.art.modifyRecommend') }}
            </a-checkbox>
            <a-select v-model:value="vals.level" :options="ART_LEVEL_OPTIONS" :disabled="!ops.level" style="width: 168px" />
          </div>
          <div class="mac-art-batch__row">
            <a-checkbox v-model:checked="ops.status" data-testid="art-batch-op-status">
              {{ $t('views.art.modifyAudit') }}
            </a-checkbox>
            <a-select v-model:value="vals.status" :options="ART_STATUS_OPTIONS" :disabled="!ops.status" style="width: 168px" />
          </div>
          <div class="mac-art-batch__row">
            <a-checkbox v-model:checked="ops.lock" data-testid="art-batch-op-lock">
              {{ $t('views.art.modifyLock') }}
            </a-checkbox>
            <a-select v-model:value="vals.lock" :options="ART_LOCK_OPTIONS" :disabled="!ops.lock" style="width: 168px" />
          </div>
          <div class="mac-art-batch__row">
            <a-checkbox v-model:checked="ops.type" data-testid="art-batch-op-type">
              {{ $t('views.art.modifyCategory') }}
            </a-checkbox>
            <a-select v-model:value="vals.type" :options="typeOptions" :disabled="!ops.type" style="width: 200px" />
          </div>
          <div class="mac-art-batch__row">
            <span class="mac-art-batch__label">{{ $t('views.art.kb269f0') }}</span>
            <a-input-number v-model:value="batchLimit" :min="1" :max="500" data-testid="art-batch-limit" />
            <a-button type="primary" :loading="running" data-testid="art-batch-run" @click="runBatchSet">
              {{ $t('views.art.startExecute') }}
            </a-button>
          </div>
        </a-space>
      </a-card>

      <a-card :title="$t('views.art.k17a9aa')" size="small">
        <a-space wrap>
          <a-select
            v-model:value="vals.replaceField"
            :options="ART_BATCH_REPLACE_FIELDS"
            style="width: 160px"
            data-testid="art-batch-replace-field"
          />
          <a-input
            v-model:value="vals.replaceSearch"
            :placeholder="$t('views.art.kdc5d07')"
            style="width: 200px"
            data-testid="art-batch-replace-search"
          />
          <a-input
            v-model:value="vals.replaceWith"
            :placeholder="$t('views.art.k160570')"
            style="width: 200px"
            data-testid="art-batch-replace-with"
          />
          <a-button :loading="running" data-testid="art-batch-replace-run" @click="runBatchReplace">
            {{ $t('views.art.startExecute') }}
          </a-button>
        </a-space>
      </a-card>

      <a-alert
        v-if="result"
        :message="result"
        type="info"
        show-icon
        class="mac-art-batch__result"
        data-testid="art-batch-result"
      />
    </a-form>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import {
    ART_BATCH_REPLACE_FIELDS,
    ART_LEVEL_OPTIONS,
    ART_LOCK_OPTIONS,
    ART_STATUS_OPTIONS,
    buildV11ArtBatchBody,
    fetchArtList,
    runArtBatch,
  } from '@/api/art'
  import { artTypeOptions } from '@/views/art/artForm'
  import BatchTaskProgress from '@/components/contentBatch/BatchTaskProgress.vue'
  import { useContentBatchRun } from '@/components/contentBatch/useContentBatchRun'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'ArtBatchPage' })

  const loading = ref(false)
  const running = ref(false)
  const result = ref('')
  const batchDelMode = ref<'1' | '4'>('1')
  const batchLimit = ref(20)

  const { task, onProgress, confirmPurge } = useContentBatchRun('art')
  const typeTree = ref<Parameters<typeof artTypeOptions>[0]>([])
  const typeOptions = computed(() => artTypeOptions(typeTree.value))

  const filters = reactive({
    type: undefined as string | undefined,
    status: undefined as string | undefined,
    level: undefined as string | undefined,
    lock: undefined as string | undefined,
    wd: '',
  })

  const ops = reactive({ level: false, status: false, lock: false, type: false })

  const vals = reactive({
    level: 9,
    status: '1',
    lock: '1',
    type: '1',
    replaceField: ART_BATCH_REPLACE_FIELDS[0]?.value ?? 'art_name',
    replaceSearch: '',
    replaceWith: '',
  })

  /** v11 的 `/admin/arts/batch` 一次调用即完成（返回 `done`），payload 与列表页弹窗同形 */
  async function run(payload: Record<string, unknown>, successKey: string) {
    running.value = true
    result.value = ''
    try {
      const body = { ...filters, ...payload, limit: batchLimit.value } as Parameters<typeof runArtBatch>[0]
      // 彻底删除照 v10 命中全部行（含非回收站）：先取命中数二次确认
      if (Number(payload.ck_del) === 4 && !(await confirmPurge(buildV11ArtBatchBody(body)))) return
      const res = await runArtBatch(body, onProgress)
      result.value = res.message || t('views.art.batchActionDone')
      message.success(t('views.art.batchActionDone'))
      void successKey
    } catch (e) {
      const msg = e instanceof Error ? e.message : t('views.art.batchActionFailed')
      result.value = msg
      message.error(msg)
    } finally {
      running.value = false
    }
  }

  function runBatchDelete() {
    return run({ ck_del: Number(batchDelMode.value) }, 'views.art.batchActionDone')
  }

  function runBatchSet() {
    const payload: Record<string, unknown> = {
      ck_level: ops.level ? 1 : undefined,
      val_level: vals.level,
      ck_status: ops.status ? 1 : undefined,
      val_status: vals.status,
      ck_lock: ops.lock ? 1 : undefined,
      val_lock: vals.lock,
      ck_type: ops.type ? 1 : undefined,
      val_type: vals.type,
    }
    if (!ops.level && !ops.status && !ops.lock && !ops.type) {
      message.warning(t('views.art.batchSet'))
      return Promise.resolve()
    }
    return run(payload, 'views.art.batchActionDone')
  }

  function runBatchReplace() {
    const search = vals.replaceSearch.trim()
    if (!search) {
      message.warning(t('views.art.kdc5d07'))
      return Promise.resolve()
    }
    return run(
      {
        ck_replace: 1,
        replace_field: vals.replaceField,
        replace_search: search,
        replace_with: vals.replaceWith,
      },
      'views.art.batchActionDone',
    )
  }

  onMounted(async () => {
    loading.value = true
    try {
      // 分类下拉需要分类树；列表接口随响应带回 type_tree（与列表页同一来源）
      const data = await fetchArtList({ page: 1, limit: 1 })
      typeTree.value = data.type_tree || []
    } catch {
      // 拿不到分类树不影响其余批量操作
    } finally {
      loading.value = false
    }
  })
</script>

<style lang="less" scoped>
  .mac-art-batch__row {
    display: flex;
    gap: 12px;
    align-items: center;
  }

  .mac-art-batch__label {
    color: rgb(0 0 0 / 65%);
  }

  .mac-art-batch__result {
    margin-top: 16px;
  }
</style>
