<template>
  <div class="td-step" data-testid="td-publish-step">
    <div class="td-card">
      <h3>{{ $t('views.theme_design.design.steps.publishStep.k645dbc') }}</h3>
      <div class="td-tip">{{ $t('views.theme_design.design.steps.publishStep.kbc5bba') }}</div>
      <TdLivePreviewCard
        :iframe-src="iframeSrc"
        :loading="previewLoading"
        :status-text="previewStatus"
        :preview-url="previewUrl"
        @refresh="emit('refresh-preview')"
      />
    </div>

    <div class="td-card">
      <h3>{{ $t('views.theme_design.design.steps.publishStep.publish') }}</h3>
      <div class="td-tip">{{ $t('views.theme_design.design.steps.publishStep.k4444e0') }}</div>
      <p style="margin-bottom: 12px">
        <span v-if="hasPublished" class="td-badge-pub yes">{{ $t('views.theme_design.design.steps.publishStep.k2fcc81') }}</span>
        <span v-else class="td-badge-pub no">{{ $t('views.theme_design.design.steps.publishStep.k2a3b62') }}</span>
      </p>
      <a-descriptions bordered size="small" :column="1" style="margin-bottom: 16px">
        <a-descriptions-item :label="$t('views.theme_design.design.steps.publishStep.currentTheme')">{{ dir }}</a-descriptions-item>
        <a-descriptions-item :label="$t('views.theme_design.design.steps.publishStep.kc6354f')">
          {{ enabledCount }} / {{ draft.homepage?.sections?.length || 0 }}
        </a-descriptions-item>
        <a-descriptions-item :label="$t('views.theme_design.design.steps.publishStep.kfbae87')">
          {{ draft.attributes?.colors?.accent || '—' }}
        </a-descriptions-item>
      </a-descriptions>
      <a-space wrap>
        <a-button type="primary" :loading="publishing" data-testid="td-publish" @click="emit('publish')">
          {{ $t('views.theme_design.design.steps.publishStep.publishTheme') }}
        </a-button>
        <a-button :loading="saving" data-testid="td-save" @click="emit('save')">
          {{ $t('views.theme_design.design.steps.publishStep.draft') }}
        </a-button>
      </a-space>
    </div>

    <div class="td-card">
      <h3>{{ $t('views.theme_design.design.steps.publishStep.publishNew') }}</h3>
      <div class="td-tip">{{ $t('views.theme_design.design.steps.publishStep.publishNewTip') }}</div>
      <div class="td-form-row">
        <div class="td-field-label">{{ $t('views.theme_design.design.steps.publishStep.newName') }}</div>
        <a-input v-model:value="newName" :placeholder="$t('views.theme_design.design.steps.publishStep.newName')" />
      </div>
      <div class="td-form-row">
        <div class="td-field-label">{{ $t('views.theme_design.design.steps.publishStep.newDir') }}</div>
        <a-input v-model:value="newDir" placeholder="mytheme" />
        <span class="td-tip" style="display: inline; margin-left: 8px">{{ $t('views.theme_design.design.steps.publishStep.newDirHelp') }}</span>
      </div>
      <div class="td-form-row">
        <div class="td-field-label">{{ $t('views.theme_design.design.steps.publishStep.newIntro') }}</div>
        <a-input v-model:value="newIntro" :placeholder="$t('views.theme_design.design.steps.publishStep.newIntroPh')" />
      </div>
      <a-button :loading="publishingNew" @click="confirmPublishNew">{{ $t('views.theme_design.design.steps.publishStep.publishNew') }}</a-button>
    </div>

    <div class="td-card">
      <h3>{{ $t('views.theme_design.design.steps.publishStep.history') }}</h3>
      <div class="td-tip">{{ $t('views.theme_design.design.steps.publishStep.historyTip') }}</div>
      <a-empty v-if="history.length === 0" :description="$t('views.theme_design.design.steps.publishStep.historyEmpty')" />
      <div v-for="item in history" :key="item.ts" class="td-history-row" :data-testid="`td-history-${item.ts}`">
        <span>{{ item.time }}</span>
        <a-button size="small" @click="confirmRollback(item.ts)">
          {{ $t('views.theme_design.design.steps.publishStep.rollback') }}
        </a-button>
      </div>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref } from 'vue'
  import { Modal } from 'ant-design-vue'
  import TdLivePreviewCard from '../components/TdLivePreviewCard.vue'
  import type { ThemeDesignConfig, ThemeDesignHistoryEntry } from '@/api/generated/models'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'ThemeDesignPublishStep' })

  const props = defineProps<{
    dir: string
    draft: ThemeDesignConfig
    hasPublished: boolean
    iframeSrc: string
    previewUrl: string
    previewLoading?: boolean
    previewStatus?: string
    saving?: boolean
    publishing?: boolean
    publishingNew?: boolean
    history: ThemeDesignHistoryEntry[]
  }>()

  const emit = defineEmits<{
    save: []
    publish: []
    'publish-new': [payload: { dir: string; name: string; intro: string }]
    rollback: [ts: string]
    'refresh-preview': []
    'refresh-history': []
  }>()

  const { t } = useI18n()
  const newName = ref('')
  const newDir = ref('')
  const newIntro = ref('')

  const enabledCount = computed(() => (props.draft.homepage?.sections || []).filter((s) => s.enabled).length)

  function confirmRollback(ts: string) {
    Modal.confirm({
      title: t('views.theme_design.design.steps.publishStep.rollback'),
      content: t('views.theme_design.design.steps.publishStep.confirmRollback'),
      onOk: () => emit('rollback', ts),
    })
  }

  function confirmPublishNew() {
    if (newName.value.trim() === '' || newDir.value.trim() === '') return
    Modal.confirm({
      title: t('views.theme_design.design.steps.publishStep.publishNew'),
      content: t('views.theme_design.design.steps.publishStep.confirmPublishNew'),
      onOk: () => emit('publish-new', { dir: newDir.value.trim(), name: newName.value.trim(), intro: newIntro.value.trim() }),
    })
  }

  onMounted(() => emit('refresh-history'))
</script>
