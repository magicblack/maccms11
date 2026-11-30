<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <a-form layout="vertical" class="mac-website-batch" data-testid="website-batch-form" @finish="submit">
      <BatchTaskProgress :task="task" />
      <a-card :title="$t('views.website.batch.filterItem')" size="small" class="mac-website-batch__card">
        <div class="mac-flex-wrap">
          <a-select
            v-model:value="filters.type"
            allow-clear
            :placeholder="$t('views.website.batch.category')"
            style="width: 150px"
            :options="typeOptions"
            data-testid="website-batch-type"
          />
          <a-select
            v-model:value="filters.status"
            allow-clear
            :placeholder="$t('views.common.status')"
            style="width: 120px"
            :options="WEBSITE_STATUS_OPTIONS"
          />
          <a-select
            v-model:value="filters.level"
            allow-clear
            :placeholder="$t('views.website.batch.recommend')"
            style="width: 120px"
            :options="WEBSITE_LEVEL_OPTIONS"
          />
          <a-select
            v-model:value="filters.lock"
            allow-clear
            :placeholder="$t('views.website.batch.lock')"
            style="width: 120px"
            :options="WEBSITE_LOCK_OPTIONS"
          />
          <a-select
            v-model:value="filters.pic"
            allow-clear
            :placeholder="$t('views.website.batch.image')"
            style="width: 120px"
            :options="WEBSITE_PIC_OPTIONS"
          />
          <a-input
            v-model:value="filters.wd"
            allow-clear
            :placeholder="$t('views.website.batch.searchName')"
            style="width: 220px"
            data-testid="website-batch-wd"
          />
        </div>
      </a-card>

      <a-card :title="$t('views.website.batch.batchDelete')" size="small" class="mac-website-batch__card">
        <a-checkbox v-model:checked="ops.ck_del">{{ $t('views.website.batch.kf57102') }}</a-checkbox>
      </a-card>

      <a-card :title="$t('views.website.batch.batchSet')" size="small" class="mac-website-batch__card">
        <a-space direction="vertical" :size="16" style="width: 100%">
          <div>
            <a-checkbox v-model:checked="ops.ck_level">{{ $t('views.website.batch.recommend') }}</a-checkbox>
            <a-select
              v-model:value="ops.val_level"
              style="width: 140px; margin-left: 12px"
              :options="WEBSITE_LEVEL_OPTIONS"
              data-testid="website-batch-level"
            />
          </div>
          <div>
            <a-checkbox v-model:checked="ops.ck_status">{{ $t('views.common.status') }}</a-checkbox>
            <a-select
              v-model:value="ops.val_status"
              style="width: 140px; margin-left: 12px"
              :options="WEBSITE_STATUS_OPTIONS"
            />
          </div>
          <div>
            <a-checkbox v-model:checked="ops.ck_lock">{{ $t('views.website.batch.lock') }}</a-checkbox>
            <a-select
              v-model:value="ops.val_lock"
              style="width: 140px; margin-left: 12px"
              :options="WEBSITE_LOCK_OPTIONS"
            />
          </div>
          <div>
            <a-checkbox v-model:checked="ops.ck_hits">{{ $t('views.website.batch.kfbf1b2') }}</a-checkbox>
            <a-input-number v-model:value="ops.val_hits_min" :min="0" style="width: 120px; margin-left: 12px" />
            <span style="margin: 0 8px">—</span>
            <a-input-number v-model:value="ops.val_hits_max" :min="0" style="width: 120px" />
          </div>
        </a-space>
      </a-card>

      <a-button type="primary" html-type="submit" :loading="submitting" data-testid="website-batch-submit">
        {{ $t('views.website.batch.startExecute') }}
      </a-button>
    </a-form>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { useRoute } from 'vue-router'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import {
    WEBSITE_LEVEL_OPTIONS,
    WEBSITE_LOCK_OPTIONS,
    WEBSITE_PIC_OPTIONS,
    WEBSITE_STATUS_OPTIONS,
    buildV11WebsiteBatchFilter,
    fetchWebsiteList,
    runWebsiteBatch,
    type WebsiteTypeTreeNode,
  } from '@/api/website'
  import { useI18n, transformI18n } from '@/hooks/useI18n'
  import BatchTaskProgress from '@/components/contentBatch/BatchTaskProgress.vue'
  import { useContentBatchRun } from '@/components/contentBatch/useContentBatchRun'

  const { t } = useI18n()

  defineOptions({ name: 'WebsiteBatchPage' })

  const route = useRoute()
  const { task, onProgress, confirmPurge } = useContentBatchRun('website')
  const loading = ref(false)
  const submitting = ref(false)
  const typeTree = ref<WebsiteTypeTreeNode[]>([])

  const pageTitle = computed(() => transformI18n(route.meta?.title as string) || t('views.website.batchUrls'))

  const filters = reactive({
    type: undefined as string | undefined,
    status: undefined as string | undefined,
    level: undefined as string | undefined,
    lock: undefined as string | undefined,
    pic: undefined as string | undefined,
    wd: '',
  })

  const ops = reactive({
    ck_del: false,
    ck_level: false,
    ck_status: false,
    ck_lock: false,
    ck_hits: false,
    val_level: 0,
    val_status: 1,
    val_lock: 0,
    val_hits_min: 100,
    val_hits_max: 1000,
  })

  const typeOptions = computed(() => {
    const out: { label: string; value: number }[] = []
    for (const node of typeTree.value) {
      if (node.type_mid !== 11) continue
      out.push({ label: node.type_name, value: node.type_id })
      for (const ch of node.child || []) {
        out.push({ label: `　├ ${ch.type_name}`, value: ch.type_id })
      }
    }
    return out
  })

  async function loadMeta() {
    loading.value = true
    try {
      const data = await fetchWebsiteList({ page: 1, limit: 1 })
      typeTree.value = data.type_tree || []
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  async function submit() {
    const hasOp =
      ops.ck_del || ops.ck_level || ops.ck_status || ops.ck_lock || ops.ck_hits
    if (!hasOp) {
      message.warning(t('views.website.batch.k1b3a7b'))
      return
    }
    // 彻底删除照 v10 命中全部行（含非回收站）：先取命中数二次确认
    if (ops.ck_del && !(await confirmPurge({ filter: buildV11WebsiteBatchFilter({ ...filters }), delete: true }))) {
      return
    }
    await runBatch()
  }

  async function runBatch() {
    submitting.value = true
    try {
      const payload: Record<string, unknown> = {
        ...filters,
        ck_del: ops.ck_del ? 1 : 0,
        ck_level: ops.ck_level ? 1 : 0,
        ck_status: ops.ck_status ? 1 : 0,
        ck_lock: ops.ck_lock ? 1 : 0,
        ck_hits: ops.ck_hits ? 1 : 0,
        val_level: ops.val_level,
        val_status: ops.val_status,
        val_lock: ops.val_lock,
        val_hits_min: ops.val_hits_min,
        val_hits_max: ops.val_hits_max,
      }
      const res = await runWebsiteBatch(payload, onProgress)
      message.success(res?.message || t('views.website.batch.batchActionDone'))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.website.batch.executeFailed'))
    } finally {
      submitting.value = false
    }
  }

  onMounted(loadMeta)
</script>

<style scoped>
  .mac-website-batch__card {
    margin-bottom: 16px;
  }
</style>
