<template>
  <MacPageShell :title="$t('views.vod.batch.batchActionVideo')" :loading="loading" :show-footer="false">
    <a-form layout="vertical" class="mac-vod-batch" data-testid="vod-batch-form">
      <BatchTaskProgress :task="task" />
      <a-card :title="$t('views.vod.batch.filterItem')" size="small" style="margin-bottom: 16px">
        <a-row :gutter="16">
          <a-col :span="6">
            <a-form-item :label="$t('views.vod.batch.category')">
              <a-select v-model:value="filters.type" allow-clear :placeholder="$t('views.common.all')" :options="typeOptions" />
            </a-form-item>
          </a-col>
          <a-col :span="6">
            <a-form-item :label="$t('views.vod.batch.auditStatus')">
              <a-select v-model:value="filters.status" allow-clear :placeholder="$t('views.common.all')" :options="VOD_STATUS_OPTIONS" />
            </a-form-item>
          </a-col>
          <a-col :span="6">
            <a-form-item :label="$t('views.vod.batch.recommend')">
              <a-select v-model:value="filters.level" allow-clear :placeholder="$t('views.common.all')" :options="VOD_LEVEL_OPTIONS" />
            </a-form-item>
          </a-col>
          <a-col :span="6">
            <a-form-item :label="$t('views.vod.batch.lock')">
              <a-select v-model:value="filters.lock" allow-clear :placeholder="$t('views.common.all')" :options="lockOptions" />
            </a-form-item>
          </a-col>
        </a-row>
        <a-row :gutter="16">
          <a-col :span="6">
            <a-form-item :label="$t('views.vod.batch.cover')">
              <a-select v-model:value="filters.pic" allow-clear :placeholder="$t('views.common.all')" :options="VOD_PIC_OPTIONS" />
            </a-form-item>
          </a-col>
          <a-col :span="12">
            <a-form-item :label="$t('views.vod.batch.keyword')">
              <a-input v-model:value="filters.wd" allow-clear :placeholder="$t('views.vod.batch.searchName')" data-testid="vod-batch-wd" />
            </a-form-item>
          </a-col>
        </a-row>
      </a-card>

      <a-card :title="$t('views.vod.batch.batchDelete')" size="small" style="margin-bottom: 16px">
        <a-radio-group v-model:value="batchDelMode">
          <a-radio value="1">{{ $t('views.vod.batch.k1e96a9') }}</a-radio>
          <a-radio value="4">{{ $t('views.vod.batch.k96d2b7') }}</a-radio>
        </a-radio-group>
        <div style="margin-top: 12px">
          <a-button danger data-testid="vod-batch-del-run" :loading="running" @click="runBatchDelete">
            {{ $t('views.vod.batch.executeDelete') }}
          </a-button>
        </div>
      </a-card>

      <a-card :title="$t('views.vod.batch.batchSet')" size="small">
        <a-space direction="vertical" style="width: 100%" :size="16">
          <div class="mac-vod-batch__row">
            <a-checkbox v-model:checked="ops.level">{{ $t('views.vod.batch.k2aa1e9') }}</a-checkbox>
            <a-select v-model:value="vals.level" style="width: 140px" :options="VOD_LEVEL_OPTIONS" />
          </div>
          <div class="mac-vod-batch__row">
            <a-checkbox v-model:checked="ops.status">{{ $t('views.vod.batch.auditStatus') }}</a-checkbox>
            <a-select v-model:value="vals.status" style="width: 140px" :options="VOD_STATUS_OPTIONS" data-testid="vod-batch-status" />
            <a-input
              v-if="Number(vals.status) === 2"
              v-model:value="vals.remark"
              :maxlength="255"
              :placeholder="$t('components.rowFields.remark')"
              style="width: 260px"
              data-testid="vod-batch-remark"
            />
            <a-date-picker
              v-if="Number(vals.status) === 4"
              v-model:value="vals.publishedAt"
              show-time
              value-format="YYYY-MM-DD HH:mm:ss"
              format="YYYY-MM-DD HH:mm"
              :placeholder="$t('components.rowFields.publishedAt')"
              data-testid="vod-batch-published-at"
            />
          </div>
          <div class="mac-vod-batch__row">
            <a-checkbox v-model:checked="ops.lock">{{ $t('views.vod.batch.lock') }}</a-checkbox>
            <a-select v-model:value="vals.lock" style="width: 140px" :options="lockOptions" />
          </div>
          <div class="mac-vod-batch__row">
            <a-checkbox v-model:checked="ops.hits">{{ $t('views.vod.batch.kfbf1b2') }}</a-checkbox>
            <a-input-number v-model:value="vals.hitsMin" :min="0" :placeholder="$t('views.vod.batch.k5e02aa')" style="width: 120px" />
            <a-input-number v-model:value="vals.hitsMax" :min="0" :placeholder="$t('views.vod.batch.kf98b9a')" style="width: 120px" />
          </div>
          <div class="mac-vod-batch__row">
            <a-checkbox v-model:checked="ops.type">{{ $t('views.vod.batch.category') }}</a-checkbox>
            <a-select v-model:value="vals.type" style="width: 140px" :options="typeOptions" />
          </div>
          <div class="mac-vod-batch__row">
            <a-checkbox v-model:checked="ops.play" data-testid="vod-batch-ck-play">{{ $t('components.contentBatch.renamePlay') }}</a-checkbox>
            <a-select
              v-model:value="vals.playFrom"
              show-search
              style="width: 160px"
              :options="playerOptions"
              :placeholder="$t('components.contentBatch.playFrom')"
              data-testid="vod-batch-play-from"
            />
            <a-select
              v-model:value="vals.playTo"
              show-search
              style="width: 160px"
              :options="playerOptions"
              :placeholder="$t('components.contentBatch.playTo')"
              data-testid="vod-batch-play-to"
            />
          </div>
          <div class="mac-vod-batch__row">
            <a-checkbox v-model:checked="ops.replace">{{ $t('views.vod.batch.ka87c13') }}</a-checkbox>
            <a-select v-model:value="vals.replaceField" style="width: 140px" :options="VOD_BATCH_REPLACE_FIELDS" />
            <a-input v-model:value="vals.replaceSearch" :placeholder="$t('views.vod.batch.kdc5d07')" style="width: 160px" />
            <a-input v-model:value="vals.replaceWith" :placeholder="$t('views.vod.batch.k160570')" style="width: 160px" />
          </div>
        </a-space>
        <div style="margin-top: 16px">
          <a-button type="primary" data-testid="vod-batch-run" :loading="running" @click="runBatchSet">
            {{ $t('views.vod.batch.startExecute') }}
          </a-button>
        </div>
      </a-card>
    </a-form>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import dayjs from 'dayjs'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { useVodTypeOptions } from '@/composables/useVodTypeOptions'
  import { fetchVodConfigList } from '@/api/vodConfig'
  import BatchTaskProgress from '@/components/contentBatch/BatchTaskProgress.vue'
  import { useContentBatchRun } from '@/components/contentBatch/useContentBatchRun'
  import {
    VOD_BATCH_REPLACE_FIELDS,
    VOD_LEVEL_OPTIONS,
    VOD_PIC_OPTIONS,
    VOD_STATUS_OPTIONS,
    buildV11VodBatchBody,
    submitVodBatch,
  } from '@/api/vod'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'VodBatchPage' })

  const loading = ref(false)
  const running = ref(false)
  const batchDelMode = ref<'1' | '4'>('1')

  const { typeOptions } = useVodTypeOptions()
  const { task, onProgress, confirmPurge } = useContentBatchRun('vod')
  const playerOptions = ref<{ label: string; value: string }[]>([])
  onMounted(async () => {
    try {
      const { list } = await fetchVodConfigList('vodplayer')
      playerOptions.value = list.map((row) => ({ label: `${row.show || row.from} (${row.from})`, value: String(row.from) }))
    } catch {
      playerOptions.value = []
    }
  })
  const lockOptions = computed(() => [
    { label: t('views.vod.batch.unlock'), value: '0' },
    { label: t('views.vod.batch.lock'), value: '1' },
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
    play: false,
    replace: false,
  })

  const vals = reactive({
    level: 0,
    status: '1',
    lock: '0',
    hitsMin: 100,
    hitsMax: 9999,
    remark: '',
    publishedAt: undefined as string | undefined,
    type: '1',
    playFrom: undefined as string | undefined,
    playTo: undefined as string | undefined,
    replaceField: 'vod_name',
    replaceSearch: '',
    replaceWith: '',
  })

  async function runBatchDelete() {
    running.value = true
    try {
      const payload = { ...filters, ck_del: batchDelMode.value }
      // 彻底删除照 v10 命中全部行（含非回收站）：先取命中数二次确认
      if (batchDelMode.value === '4' && !(await confirmPurge(buildV11VodBatchBody(payload)))) return
      const res = await submitVodBatch(payload, onProgress)
      message.success(res.message || t('views.vod.batch.actionDone'))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    } finally {
      running.value = false
    }
  }

  async function runBatchSet() {
    // 照 v10 `Vod.php` field()：驳回必填理由、定时必填晚于当前的发布时间
    if (ops.status && Number(vals.status) === 2 && vals.remark.trim() === '') {
      message.error(t('components.rowFields.remarkRequired'))
      return
    }
    if (ops.status && Number(vals.status) === 4 && !(vals.publishedAt && dayjs(vals.publishedAt).isAfter(dayjs()))) {
      message.error(t(vals.publishedAt ? 'components.rowFields.publishedAtFuture' : 'components.rowFields.publishedAtRequired'))
      return
    }
    running.value = true
    try {
      const payload: Record<string, unknown> = { ...filters }
      if (ops.level) {
        payload.ck_level = 1
        payload.val_level = vals.level
      }
      if (ops.status) {
        payload.ck_status = 1
        payload.val_status = vals.status
        payload.val_remark = vals.remark.trim()
        payload.val_published_at = vals.publishedAt ?? ''
      }
      if (ops.lock) {
        payload.ck_lock = 1
        payload.val_lock = vals.lock
      }
      if (ops.hits) {
        payload.ck_hits = 1
        payload.val_hits_min = vals.hitsMin
        payload.val_hits_max = vals.hitsMax
      }
      if (ops.type) {
        payload.ck_type = 1
        payload.val_type = vals.type
      }
      if (ops.play) {
        if (!vals.playFrom || !vals.playTo || vals.playFrom === vals.playTo) {
          message.error(t('components.contentBatch.playRequired'))
          return
        }
        payload.ck_play = 1
        payload.val_play_from = vals.playFrom
        payload.val_play_to = vals.playTo
      }
      if (ops.replace) {
        payload.ck_replace = 1
        payload.replace_field = vals.replaceField
        payload.replace_search = vals.replaceSearch
        payload.replace_with = vals.replaceWith
      }
      const res = await submitVodBatch(payload, onProgress)
      message.success(res.message || t('views.vod.batch.batchSetDone'))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
    } finally {
      running.value = false
    }
  }
</script>

<style lang="less" scoped>
  .mac-vod-batch__row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 12px;
  }
</style>
