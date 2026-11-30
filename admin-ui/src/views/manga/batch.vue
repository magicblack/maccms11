<template>
  <MacPageShell :title="$t('views.manga.batch.batchSetManga')" :loading="loading" :show-footer="false">
    <a-form layout="vertical" class="mac-manga-batch" data-testid="manga-batch-form">
      <BatchTaskProgress :task="task" />
      <a-card :title="$t('views.manga.batch.filterItem')" size="small" style="margin-bottom: 16px">
        <a-row :gutter="16">
          <a-col :span="6">
            <a-form-item :label="$t('views.manga.batch.category')">
              <a-select v-model:value="filters.type" allow-clear :placeholder="$t('views.common.all')" :options="typeOptions" />
            </a-form-item>
          </a-col>
          <a-col :span="6">
            <a-form-item :label="$t('views.manga.batch.auditStatus')">
              <a-select v-model:value="filters.status" allow-clear :placeholder="$t('views.common.all')" :options="statusOptions" />
            </a-form-item>
          </a-col>
          <a-col :span="6">
            <a-form-item :label="$t('views.manga.batch.recommend')">
              <a-select v-model:value="filters.level" allow-clear :placeholder="$t('views.common.all')" :options="MANGA_LEVEL_OPTIONS" />
            </a-form-item>
          </a-col>
          <a-col :span="6">
            <a-form-item :label="$t('views.manga.batch.lock')">
              <a-select v-model:value="filters.lock" allow-clear :placeholder="$t('views.common.all')" :options="lockOptions" />
            </a-form-item>
          </a-col>
        </a-row>
        <a-row :gutter="16">
          <a-col :span="6">
            <a-form-item :label="$t('views.manga.batch.cover')">
              <a-select v-model:value="filters.pic" allow-clear :placeholder="$t('views.common.all')" :options="MANGA_PIC_OPTIONS" />
            </a-form-item>
          </a-col>
          <a-col :span="12">
            <a-form-item :label="$t('views.manga.batch.keyword')">
              <a-input v-model:value="filters.wd" allow-clear :placeholder="$t('views.manga.batch.searchName')" data-testid="manga-batch-wd" />
            </a-form-item>
          </a-col>
        </a-row>
      </a-card>

      <a-card :title="$t('views.manga.batch.batchDelete')" size="small" style="margin-bottom: 16px">
        <a-radio-group v-model:value="batchDelMode">
          <a-radio value="1">{{ $t('views.manga.batch.k1e96a9') }}</a-radio>
          <a-radio value="4">{{ $t('views.manga.batch.k96d2b7') }}</a-radio>
        </a-radio-group>
        <div style="margin-top: 12px">
          <a-button danger data-testid="manga-batch-del-run" :loading="running" @click="runBatchDelete">
            {{ $t('views.manga.batch.executeDelete') }}
          </a-button>
        </div>
      </a-card>

      <a-card :title="$t('views.manga.batch.batchSet')" size="small">
        <a-space direction="vertical" style="width: 100%" :size="16">
          <div class="mac-manga-batch__row">
            <a-checkbox v-model:checked="ops.level">{{ $t('views.manga.batch.k2aa1e9') }}</a-checkbox>
            <a-select
              v-model:value="vals.level"
              style="width: 140px"
              :options="MANGA_LEVEL_OPTIONS"
              data-testid="manga-batch-level"
            />
          </div>
          <div class="mac-manga-batch__row">
            <a-checkbox v-model:checked="ops.status">{{ $t('views.manga.batch.auditStatus') }}</a-checkbox>
            <a-select
              v-model:value="vals.status"
              style="width: 140px"
              :options="statusOptions"
              data-testid="manga-batch-status"
            />
          </div>
          <div class="mac-manga-batch__row">
            <a-checkbox v-model:checked="ops.lock">{{ $t('views.manga.batch.lock') }}</a-checkbox>
            <a-select v-model:value="vals.lock" style="width: 140px" :options="lockOptions" />
          </div>
          <div class="mac-manga-batch__row">
            <a-checkbox v-model:checked="ops.hits">{{ $t('views.manga.batch.kfbf1b2') }}</a-checkbox>
            <a-input-number v-model:value="vals.hitsMin" :min="0" :placeholder="$t('views.manga.batch.k5e02aa')" style="width: 120px" />
            <a-input-number v-model:value="vals.hitsMax" :min="0" :placeholder="$t('views.manga.batch.kf98b9a')" style="width: 120px" />
          </div>
          <div class="mac-manga-batch__row">
            <a-checkbox v-model:checked="ops.type">{{ $t('views.manga.batch.category') }}</a-checkbox>
            <a-select v-model:value="vals.type" style="width: 140px" :options="typeOptions" />
          </div>
          <div class="mac-manga-batch__row">
            <a-checkbox v-model:checked="ops.replace">{{ $t('views.manga.batch.ka87c13') }}</a-checkbox>
            <a-select v-model:value="vals.replaceField" style="width: 140px" :options="replaceFieldOptions" />
            <a-input v-model:value="vals.replaceSearch" :placeholder="$t('views.manga.batch.kdc5d07')" style="width: 160px" />
            <a-input v-model:value="vals.replaceWith" :placeholder="$t('views.manga.batch.k160570')" style="width: 160px" />
          </div>
        </a-space>
        <div style="margin-top: 16px">
          <a-button type="primary" data-testid="manga-batch-run" :loading="running" @click="runBatchSet">
            {{ $t('views.manga.batch.startExecute') }}
          </a-button>
        </div>
      </a-card>
    </a-form>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, reactive, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { MANGA_LEVEL_OPTIONS, MANGA_PIC_OPTIONS, buildV11MangaBatchBody, submitMangaBatch } from '@/api/manga'
  import BatchTaskProgress from '@/components/contentBatch/BatchTaskProgress.vue'
  import { useContentBatchRun } from '@/components/contentBatch/useContentBatchRun'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'MangaBatchPage' })

  const loading = ref(false)
  const running = ref(false)
  const batchDelMode = ref<'1' | '4'>('1')

  const typeOptions = computed(() => [{ label: t('views.manga.batch.manga'), value: '5' }])
  const statusOptions = computed(() => [
    { label: t('views.manga.batch.unAudit'), value: '0' },
    { label: t('views.manga.batch.alreadyAudit'), value: '1' },
  ])
  const lockOptions = computed(() => [
    { label: t('views.manga.batch.unlock'), value: '0' },
    { label: t('views.manga.batch.lock'), value: '1' },
  ])
  const { task, onProgress, confirmPurge } = useContentBatchRun('manga')
  const replaceFieldOptions = computed(() => [
    { label: t('views.common.name'), value: 'manga_name' },
    { label: t('views.manga.batch.k72cf37'), value: 'manga_sub' },
    { label: t('views.manga.batch.k6d20e5'), value: 'manga_en' },
    { label: t('views.manga.batch.author'), value: 'manga_author' },
    { label: t('views.manga.batch.source'), value: 'manga_from' },
    { label: t('views.manga.batch.intro'), value: 'manga_blurb' },
    { label: t('views.common.remark'), value: 'manga_remarks' },
    { label: t('views.manga.batch.content'), value: 'manga_content' },
  ])

  const filters = reactive({
    type: undefined as string | undefined,
    status: undefined as string | undefined,
    level: undefined as string | undefined,
    lock: undefined as string | undefined,
    pic: undefined as string | undefined,
    wd: '',
  })

  const ops = reactive({
    level: false,
    status: false,
    lock: false,
    hits: false,
    type: false,
    replace: false,
  })

  const vals = reactive({
    level: 0,
    status: '1',
    lock: '0',
    hitsMin: 100,
    hitsMax: 9999,
    type: '5',
    replaceField: 'manga_name',
    replaceSearch: '',
    replaceWith: '',
  })

  function buildFilterPayload() {
    return {
      type: filters.type,
      status: filters.status,
      level: filters.level,
      lock: filters.lock,
      pic: filters.pic,
      wd: filters.wd.trim(),
    }
  }

  async function runBatchDelete() {
    running.value = true
    try {
      const payload = { ...buildFilterPayload(), ck_del: batchDelMode.value }
      // 彻底删除照 v10 命中全部行（含非回收站）：先取命中数二次确认
      if (String(batchDelMode.value) === '4' && !(await confirmPurge(buildV11MangaBatchBody(payload)))) return
      await submitMangaBatch(payload, onProgress)
      message.success(t('views.manga.batch.deleteDone'))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    } finally {
      running.value = false
    }
  }

  async function runBatchSet() {
    if (!ops.level && !ops.status && !ops.lock && !ops.hits && !ops.type && !ops.replace) {
      message.warning(t('views.manga.batch.ke081f6'))
      return
    }
    running.value = true
    try {
      await submitMangaBatch({
        ...buildFilterPayload(),
        ck_level: ops.level ? 1 : 0,
        val_level: vals.level,
        ck_status: ops.status ? 1 : 0,
        val_status: vals.status,
        ck_lock: ops.lock ? 1 : 0,
        val_lock: vals.lock,
        ck_hits: ops.hits ? 1 : 0,
        val_hits_min: vals.hitsMin,
        val_hits_max: vals.hitsMax,
        ck_type: ops.type ? 1 : 0,
        val_type: vals.type,
        ck_replace: ops.replace ? 1 : 0,
        replace_field: vals.replaceField,
        replace_search: vals.replaceSearch,
        replace_with: vals.replaceWith,
      }, onProgress)
      message.success(t('views.manga.batch.batchSetDone'))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    } finally {
      running.value = false
    }
  }
</script>

<style lang="less" scoped>
  .mac-manga-batch__row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 12px;
  }
</style>
