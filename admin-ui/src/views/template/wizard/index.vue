<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <a-alert type="info" show-icon :message="$t('views.template.wizard.tip')" class="mac-tpl-wizard__tip" />

    <a-form layout="vertical" data-testid="template-wizard-form">
      <a-form-item :label="$t('views.template.wizard.outputMode')">
        <a-radio-group v-model:value="outputMode" button-style="solid" data-testid="template-wizard-mode">
          <a-radio-button value="v10">{{ $t('views.template.wizard.modeV10') }}</a-radio-button>
          <a-radio-button value="twig">{{ $t('views.template.wizard.modeTwig') }}</a-radio-button>
          <a-radio-button value="script">{{ $t('views.template.wizard.modeScript') }}</a-radio-button>
        </a-radio-group>
      </a-form-item>

      <template v-if="outputMode === 'v10'">
        <a-form-item :label="$t('views.template.wizard.kb555ff')">
          <a-radio-group v-model:value="v10Category" button-style="solid" data-testid="template-wizard-v10-category">
            <a-radio-button v-for="cat in v10Categories" :key="cat" :value="cat">
              {{ cat }}({{ $t(`views.template.wizard.categories.${cat}`) }})
            </a-radio-button>
          </a-radio-group>
        </a-form-item>

        <a-card
          size="small"
          :title="$t('views.template.wizard.categoryParams', { label: $t(`views.template.wizard.categories.${v10Category}`) })"
          class="mac-tpl-wizard__panel"
        >
          <a-alert type="warning" show-icon :message="$t('views.template.wizard.v10Tip')" class="mac-tpl-wizard__tip" />
          <a-row :gutter="12">
            <a-col v-for="def in v10Defs" :key="def.name" :span="6">
              <a-form-item :label="v10ParamLabel(def.name)">
                <template v-if="def.kind === 'select'">
                  <a-select
                    v-model:value="v10Values[def.name]"
                    :options="selectOptions(def)"
                    :data-testid="`wizard-v10-${def.name}`"
                  />
                  <a-input
                    v-if="def.custom && v10Values[def.name] === V10_CUSTOM"
                    v-model:value="v10Custom[def.name]"
                    placeholder="1,2,3"
                    class="mac-tpl-wizard__custom"
                    :data-testid="`wizard-v10-${def.name}-custom`"
                  />
                </template>
                <a-input v-else v-model:value="v10Values[def.name]" :data-testid="`wizard-v10-${def.name}`" />
              </a-form-item>
            </a-col>
          </a-row>
        </a-card>
      </template>

      <a-form-item v-if="outputMode !== 'v10'" :label="$t('views.template.wizard.kb555ff')">
        <a-radio-group v-model:value="category" button-style="solid" data-testid="template-wizard-category">
          <a-radio-button v-for="cat in categories" :key="cat.key" :value="cat.key">
            {{ $t(`views.template.wizard.${cat.labelKey}`) }}
          </a-radio-button>
        </a-radio-group>
      </a-form-item>

      <a-card
        v-if="outputMode !== 'v10'"
        size="small"
        :title="$t('views.template.wizard.categoryParams', { label: currentLabel })"
        class="mac-tpl-wizard__panel"
      >
        <a-row :gutter="12">
          <a-col v-if="showListOrder" :span="8">
            <a-form-item :label="$t('views.template.wizard.k6c8001')">
              <a-select v-model:value="params.order" :options="orderFieldOptions" data-testid="wizard-order" />
            </a-form-item>
          </a-col>
          <a-col v-if="showPerPage" :span="8">
            <a-form-item :label="$t('views.template.wizard.ka6f7f1')">
              <a-input-number
                v-model:value="params.perPage"
                :min="1"
                :max="100"
                style="width: 100%"
                data-testid="wizard-per-page"
              />
            </a-form-item>
          </a-col>
          <a-col v-if="showPage" :span="8">
            <a-form-item :label="$t('views.template.wizard.page')">
              <a-input-number v-model:value="params.page" :min="1" style="width: 100%" data-testid="wizard-page" />
            </a-form-item>
          </a-col>
          <a-col v-if="showTypeId" :span="8">
            <a-form-item :label="$t('views.template.wizard.typeId')">
              <a-input-number :value="nullableValue(params.typeId)" @update:value="(v) => (params.typeId = toNumberOrNull(v))" :min="0" style="width: 100%" data-testid="wizard-type-id" />
            </a-form-item>
          </a-col>
          <a-col v-if="showLevel" :span="8">
            <a-form-item :label="$t('views.template.wizard.level')">
              <a-input-number
                :value="nullableValue(params.level)"
                @update:value="(v) => (params.level = toNumberOrNull(v))"
                :min="0"
                :max="9"
                style="width: 100%"
                data-testid="wizard-level"
              />
            </a-form-item>
          </a-col>
          <a-col v-if="showLinkType" :span="8">
            <a-form-item :label="$t('views.template.wizard.linkType')">
              <a-select
                :value="nullableValue(params.linkType)"
                @update:value="(v) => (params.linkType = v === 0 || v === 1 ? v : null)"
                allow-clear
                :options="linkTypeOptions"
                data-testid="wizard-link-type"
              />
            </a-form-item>
          </a-col>
          <a-col v-if="showMid" :span="8">
            <a-form-item :label="$t('views.template.wizard.mid')">
              <a-input-number :value="nullableValue(params.mid)" @update:value="(v) => (params.mid = toNumberOrNull(v))" :min="0" style="width: 100%" data-testid="wizard-mid" />
            </a-form-item>
          </a-col>
          <a-col v-if="showRid" :span="8">
            <a-form-item :label="$t('views.template.wizard.rid')">
              <a-input-number :value="nullableValue(params.rid)" @update:value="(v) => (params.rid = toNumberOrNull(v))" :min="0" style="width: 100%" data-testid="wizard-rid" />
            </a-form-item>
          </a-col>
        </a-row>
      </a-card>

      <a-form-item :label="$t('views.template.wizard.generateResult')">
        <a-textarea
          :value="generated"
          :rows="14"
          readonly
          data-testid="template-wizard-output"
          class="mac-tpl-wizard__output"
        />
      </a-form-item>

      <a-space>
        <a-button type="primary" data-testid="template-wizard-generate" @click="generate">
          {{ $t('views.template.wizard.generateTag') }}
        </a-button>
        <a-button data-testid="template-wizard-copy" @click="copySnippet">
          {{ $t('views.template.wizard.copy') }}
        </a-button>
      </a-space>
    </a-form>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { nullableValue, toNumberOrNull } from '@/utils/antdValue'
  import { computed, reactive, ref, watch } from 'vue'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { useI18n } from '@/hooks/useI18n'
  import { useLocaleStoreWithOut } from '@/store/modules/locale'
  import {
    V10_CUSTOM,
    V10_WIZARD_CATEGORIES,
    buildV10Label,
    v10OptionLabel,
    v10ParamDefs,
    type V10ParamDef,
    type V10WizardCategory,
  } from '@/utils/templateWizardV10'
  import {
    WIZARD_CATEGORIES,
    WIZARD_LIST_ORDER_FIELDS,
    buildWizardSnippet,
    snippetContainsForbiddenTaglib,
    type WizardCategoryKey,
    type WizardListOrderField,
    type WizardOutputMode,
  } from '@/utils/templateWizardSnippets'

  const { t } = useI18n()

  defineOptions({ name: 'TemplateWizardPage' })

  const loading = ref(false)
  const pageTitle = computed(() => t('views.template.wizard.tagWizard'))
  const category = ref<WizardCategoryKey>('vod')
  const outputMode = ref<WizardOutputMode | 'v10'>('v10')
  const v10Categories = V10_WIZARD_CATEGORIES
  const v10Category = ref<V10WizardCategory>('link')
  const v10Values = reactive<Record<string, string>>({})
  const v10Custom = reactive<Record<string, string>>({})
  const v10Defs = computed(() => v10ParamDefs(v10Category.value, new Date().getFullYear()))
  /** 中日文说明直接拼接（v10 原样），其它语言用空格分开 */
  const joiner = computed(() => (/^(zh|ja)/i.test(String(useLocaleStoreWithOut().getLocale)) ? '' : ' '))

  const V10_PARAM_LABEL_KEYS: Record<string, string> = {
    order: 'v10Order',
    by: 'v10By',
    ids: 'v10Ids',
    tag: 'v10Tag',
  }

  function v10Label(key: string): string {
    return t(`views.template.wizard.v10.${key}`)
  }

  function optionLabel(keys: string[]): string {
    return v10OptionLabel(keys, v10Label, joiner.value)
  }

  function selectOptions(def: V10ParamDef): { value: string; label: string }[] {
    return def.kind === 'select' ? def.options.map((o) => ({ value: o.value, label: optionLabel(o.labelKeys) })) : []
  }

  function v10ParamLabel(name: string): string {
    if (name === 'type' && v10Category.value === 'vod') return t('views.template.wizard.v10Type')
    const own = V10_PARAM_LABEL_KEYS[name]
    if (own) return t(`views.template.wizard.${own}`)
    const shared: Record<string, string> = { type: 'genre', mid: 'model', num: 'quantity', paging: 'paging', level: 'level', start: 'start', end: 'end' }
    return v10Label(shared[name] ?? name)
  }

  /** 切换类别时照 v10 页面的默认值重置（select 取第一项，输入框取 v10 预填值） */
  function resetV10Values() {
    for (const key of Object.keys(v10Values)) delete v10Values[key]
    for (const key of Object.keys(v10Custom)) delete v10Custom[key]
    for (const def of v10Defs.value) {
      v10Values[def.name] = def.kind === 'select' ? (def.options[0]?.value ?? '') : def.defaultValue
    }
  }

  function v10Output(): string {
    const values: Record<string, string> = {}
    for (const def of v10Defs.value) {
      const raw = v10Values[def.name] ?? ''
      values[def.name] = (raw === V10_CUSTOM ? (v10Custom[def.name] ?? '') : raw).trim()
    }
    return buildV10Label(v10Category.value, values, v10Label, joiner.value)
  }
  const generated = ref('')
  const categories = WIZARD_CATEGORIES

  const params = reactive({
    order: 'time' as WizardListOrderField,
    perPage: 12,
    page: 1,
    typeId: null as number | null,
    level: null as number | null,
    linkType: null as 0 | 1 | null,
    mid: 1 as number | null,
    rid: 1 as number | null,
  })

  const currentMeta = computed(() => categories.find((c) => c.key === category.value))
  const currentLabel = computed(() =>
    currentMeta.value ? t(`views.template.wizard.${currentMeta.value.labelKey}`) : '',
  )

  const showListOrder = computed(() => ['vod', 'art', 'topic'].includes(category.value))
  const showPerPage = computed(() => ['vod', 'art', 'topic', 'gbook', 'comment'].includes(category.value))
  const showPage = computed(() => showPerPage.value)
  const showTypeId = computed(() => ['vod', 'art'].includes(category.value))
  const showLevel = computed(() => ['vod', 'art', 'topic'].includes(category.value))
  const showLinkType = computed(() => category.value === 'link')
  const showMid = computed(() => category.value === 'type' || category.value === 'comment')
  const showRid = computed(() => category.value === 'gbook' || category.value === 'comment')

  const orderFieldOptions = computed(() =>
    WIZARD_LIST_ORDER_FIELDS.map((value) => ({
      value,
      label: t(`views.template.wizard.orderFields.${value}`),
    })),
  )

  const linkTypeOptions = computed(() => [
    { value: 0, label: t('views.template.wizard.linkTypeFont') },
    { value: 1, label: t('views.template.wizard.linkTypeLogo') },
  ])

  function refreshOutput() {
    if (outputMode.value === 'v10') {
      generated.value = v10Output()
      return
    }
    const text = buildWizardSnippet(category.value, outputMode.value, {
      order: params.order,
      perPage: params.perPage,
      page: params.page,
      typeId: params.typeId,
      level: params.level,
      linkType: params.linkType,
      mid: params.mid,
      rid: params.rid,
    })
    if (snippetContainsForbiddenTaglib(text)) {
      generated.value = ''
      message.error(t('views.template.wizard.forbiddenTaglib'))
      return
    }
    generated.value = text
  }

  function generate() {
    refreshOutput()
    message.success(t('views.template.wizard.tagAlreadyGenerate'))
  }

  async function copySnippet() {
    if (!generated.value) refreshOutput()
    try {
      await navigator.clipboard.writeText(generated.value)
      message.success(t('views.template.wizard.alreadyCopy'))
    } catch {
      message.error(t('views.template.wizard.copyFailed'))
    }
  }

  watch([category, outputMode], () => {
    if (category.value === 'comment' && (!params.mid || params.mid < 1)) params.mid = 1
    if (category.value === 'comment' && (!params.rid || params.rid < 1)) params.rid = 1
    refreshOutput()
  })

  watch(params, () => refreshOutput(), { deep: true })

  watch(
    v10Category,
    () => {
      resetV10Values()
      refreshOutput()
    },
    { immediate: true },
  )
  watch([v10Values, v10Custom], () => refreshOutput(), { deep: true })

  refreshOutput()
</script>

<style lang="less" scoped>
  .mac-tpl-wizard__tip {
    margin-bottom: 16px;
  }

  .mac-tpl-wizard__panel {
    margin-bottom: 16px;
  }

  .mac-tpl-wizard__custom {
    margin-top: 8px;
  }

  .mac-tpl-wizard__output {
    font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, 'Liberation Mono', 'Courier New', monospace;
    font-size: 12px;
  }
</style>
