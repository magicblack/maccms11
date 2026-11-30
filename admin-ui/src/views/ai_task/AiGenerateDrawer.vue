<template>
  <a-drawer
    :open="open"
    :title="$t('views.ai_task.generateTitle')"
    :width="720"
    destroy-on-close
    data-testid="ai-generate-drawer"
    @update:open="(v: boolean) => emit('update:open', v)"
  >
    <a-tabs v-model:active-key="tab">
      <!-- 单条生成：照 v10 插件 `view/admin/generate.html` -->
      <a-tab-pane key="single" :tab="$t('views.ai_task.generateSingle')">
        <a-form layout="vertical" data-testid="ai-generate-form">
          <a-form-item :label="$t('views.ai_task.contentType')">
            <a-select v-model:value="form.contentType" :options="typeOptions" data-testid="ai-generate-type" />
          </a-form-item>
          <a-form-item :label="$t('views.ai_task.fieldTitle')" required>
            <a-input v-model:value="form.title" :maxlength="255" data-testid="ai-generate-title" />
          </a-form-item>
          <template v-if="form.contentType === 'video'">
            <a-form-item :label="$t('views.ai_task.fieldGenre')">
              <a-input v-model:value="form.type" :maxlength="255" :placeholder="$t('views.ai_task.fieldGenrePlaceholder')" data-testid="ai-generate-genre" />
            </a-form-item>
            <a-row :gutter="12">
              <a-col :span="8">
                <a-form-item :label="$t('views.ai_task.fieldYear')">
                  <a-input v-model:value="form.year" :maxlength="10" data-testid="ai-generate-year" />
                </a-form-item>
              </a-col>
              <a-col :span="16">
                <a-form-item :label="$t('views.ai_task.fieldArea')">
                  <a-input v-model:value="form.area" :maxlength="255" data-testid="ai-generate-area" />
                </a-form-item>
              </a-col>
            </a-row>
            <a-form-item :label="$t('views.ai_task.fieldActor')">
              <a-input v-model:value="form.actor" :maxlength="255" :placeholder="$t('views.ai_task.fieldActorPlaceholder')" data-testid="ai-generate-actor" />
            </a-form-item>
            <a-form-item :label="$t('views.ai_task.fieldDirector')">
              <a-input v-model:value="form.director" :maxlength="255" data-testid="ai-generate-director" />
            </a-form-item>
          </template>
          <a-form-item v-else :label="$t('views.ai_task.fieldCategory')">
            <a-input v-model:value="form.type" :maxlength="255" data-testid="ai-generate-genre" />
          </a-form-item>
          <a-button type="primary" :loading="generating" data-testid="ai-generate-submit" @click="runGenerate">
            {{ $t('views.ai_task.generateSubmit') }}
          </a-button>
        </a-form>

        <div v-if="result" class="mac-ai-gen__result" data-testid="ai-generate-result">
          <a-divider />
          <a-form layout="vertical">
            <a-form-item :label="$t('views.ai_task.kindSeoTitle')">
              <a-input :value="result.seo_title" readonly data-testid="ai-generate-result-seo-title" />
            </a-form-item>
            <a-form-item :label="$t('views.ai_task.kindSummary')">
              <a-textarea :value="result.description" readonly :rows="6" data-testid="ai-generate-result-description" />
            </a-form-item>
            <a-form-item :label="$t('views.ai_task.kindTag')">
              <a-input :value="result.tags.join(', ')" readonly data-testid="ai-generate-result-tags" />
            </a-form-item>
          </a-form>
          <a-button data-testid="ai-generate-copy" @click="copyAll">{{ $t('views.ai_task.copyAll') }}</a-button>
        </div>
      </a-tab-pane>

      <!-- 批量生成：照 v10 插件 `Api::batch` -->
      <a-tab-pane key="batch" :tab="$t('views.ai_task.generateBatch')">
        <a-form layout="vertical">
          <a-form-item :label="$t('views.ai_task.contentType')">
            <a-select v-model:value="batchType" :options="typeOptions" data-testid="ai-batch-type" />
          </a-form-item>
          <a-form-item :label="$t('views.ai_task.batchIds')" :extra="$t('views.ai_task.batchIdsTip')">
            <a-input v-model:value="batchIds" data-testid="ai-batch-ids" />
          </a-form-item>
          <a-button type="primary" :loading="batching" data-testid="ai-batch-submit" @click="runBatch">
            {{ $t('views.ai_task.generateSubmit') }}
          </a-button>
        </a-form>

        <template v-if="batchResult">
          <a-divider />
          <div class="mac-ai-gen__summary" data-testid="ai-batch-summary">
            {{ $t('views.ai_task.batchSummary', { n: batchResult.processed, s: batchResult.succeeded }) }}
          </div>
          <a-table :columns="batchColumns" :data-source="batchResult.items" row-key="id" size="small" :pagination="false" data-testid="ai-batch-table">
            <template #bodyCell="{ column, record }">
              <template v-if="column.key === 'success'">
                <a-tag :color="record.success ? 'green' : 'red'">
                  {{ record.success ? $t('views.ai_task.statusDone') : $t('views.ai_task.statusFailed') }}
                </a-tag>
              </template>
              <template v-else-if="column.key === 'result'">
                <template v-if="record.success && record.result">
                  <div><b>{{ $t('views.ai_task.kindSeoTitle') }}：</b>{{ record.result.seo_title || '—' }}</div>
                  <div class="mac-ai-gen__desc"><b>{{ $t('views.ai_task.kindSummary') }}：</b>{{ record.result.description || '—' }}</div>
                  <div><b>{{ $t('views.ai_task.kindTag') }}：</b>{{ record.result.tags.join(', ') || '—' }}</div>
                </template>
                <span v-else class="mac-ai-gen__err">{{ reasonLabel(record.error) }}</span>
              </template>
            </template>
          </a-table>
        </template>
      </a-tab-pane>
    </a-tabs>
  </a-drawer>
</template>

<script lang="ts" setup>
  import { computed, reactive, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import {
    AI_CONTENT_TYPES,
    batchGenerateAiContent,
    copyAllText,
    generateAiContent,
    parseIdList,
    type AiContentBatchResult,
    type AiContentGenerateResult,
    type AiContentType,
  } from '@/api/aiContentGenerate'
  import { useI18n } from '@/hooks/useI18n'

  defineProps<{ open: boolean }>()
  const emit = defineEmits<{ (e: 'update:open', v: boolean): void; (e: 'generated'): void }>()

  const { t } = useI18n()

  const TYPE_KEYS: Record<AiContentType, string> = {
    video: 'views.ai_task.midVod',
    article: 'views.ai_task.midArt',
    topic: 'views.ai_task.midTopic',
  }
  const typeOptions = computed(() => AI_CONTENT_TYPES.map((v) => ({ label: t(TYPE_KEYS[v]), value: v })))

  const tab = ref<'single' | 'batch'>('single')
  const form = reactive({ contentType: 'video' as AiContentType, title: '', type: '', year: '', area: '', actor: '', director: '' })
  const generating = ref(false)
  const result = ref<AiContentGenerateResult | null>(null)

  async function runGenerate() {
    if (!form.title.trim()) {
      message.warning(t('views.ai_task.titleRequired'))
      return
    }
    const data = form.contentType === 'video'
      ? { title: form.title, type: form.type, year: form.year, area: form.area, actor: form.actor, director: form.director }
      : { title: form.title, type: form.type }
    generating.value = true
    result.value = null
    try {
      result.value = await generateAiContent(form.contentType, data)
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.ai_task.generateFailed'))
    } finally {
      generating.value = false
    }
  }

  /** 非安全上下文（http）下没有 `navigator.clipboard`，退回 textarea + execCommand（同 v10 的回退思路） */
  async function writeClipboard(text: string): Promise<boolean> {
    try {
      if (navigator.clipboard && window.isSecureContext) {
        await navigator.clipboard.writeText(text)
        return true
      }
    } catch {
      // 落到下面的回退
    }
    const el = document.createElement('textarea')
    el.value = text
    el.setAttribute('readonly', '')
    el.style.position = 'fixed'
    el.style.opacity = '0'
    document.body.appendChild(el)
    el.select()
    const ok = document.execCommand('copy')
    el.remove()
    return ok
  }

  async function copyAll() {
    if (!result.value) return
    const text = copyAllText(
      {
        seoTitle: t('views.ai_task.copySeoTitle'),
        description: t('views.ai_task.copyDescription'),
        tags: t('views.ai_task.copyTags'),
      },
      result.value,
    )
    if (await writeClipboard(text)) message.success(t('views.ai_task.copied'))
    else message.error(t('views.ai_task.copyFailed'))
  }

  const batchType = ref<AiContentType>('video')
  const batchIds = ref('')
  const batching = ref(false)
  const batchResult = ref<AiContentBatchResult | null>(null)
  const batchColumns = computed(() => [
    { title: 'ID', dataIndex: 'id', key: 'id', width: 72 },
    { title: t('views.ai_task.content'), dataIndex: 'name', key: 'name', width: 160 },
    { title: t('views.common.status'), key: 'success', width: 90 },
    { title: t('views.ai_task.output'), key: 'result' },
  ])

  const REASONS = ['client_error', 'server_error', 'timeout', 'connection_failed', 'blocked', 'invalid_response', 'invalid_prompt']
  const reasonLabel = (r: string | undefined) => (r && REASONS.includes(r) ? t(`views.ai_task.reasons.${r}`) : r || '—')

  async function runBatch() {
    const ids = parseIdList(batchIds.value)
    if (!ids) {
      message.warning(t('views.ai_task.batchIdsInvalid'))
      return
    }
    batching.value = true
    batchResult.value = null
    try {
      batchResult.value = await batchGenerateAiContent(batchType.value, ids)
      emit('generated')
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.ai_task.generateFailed'))
    } finally {
      batching.value = false
    }
  }
</script>

<style lang="less" scoped>
  .mac-ai-gen__result {
    margin-top: 8px;
  }

  .mac-ai-gen__summary {
    margin-bottom: 8px;
  }

  .mac-ai-gen__desc {
    white-space: pre-wrap;
    word-break: break-word;
  }

  .mac-ai-gen__err {
    color: #ff4d4f;
  }
</style>
