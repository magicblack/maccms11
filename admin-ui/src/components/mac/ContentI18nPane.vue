<template>
  <div class="mac-content-i18n" :data-testid="`${testIdPrefix}-i18n`">
    <a-alert type="info" show-icon :message="$t('components.contentI18n.hint')" class="mac-content-i18n__hint" />
    <a-alert
      v-if="!translateAvailable"
      type="warning"
      show-icon
      :message="$t('components.contentI18n.translateUnavailable')"
      class="mac-content-i18n__hint"
      :data-testid="`${testIdPrefix}-i18n-translate-unavailable`"
    />
    <a-empty v-if="!langs.length" :description="$t('components.contentI18n.noLang')" />
    <a-tabs v-else v-model:active-key="activeLang" type="card" size="small" destroy-inactive-tab-pane>
      <a-tab-pane v-for="lang in langs" :key="lang">
        <template #tab>
          <span :data-testid="`${testIdPrefix}-i18n-tab-${lang}`">
            {{ langLabel(lang) }}
            <a-badge
              :status="isTranslated(lang) ? 'success' : 'default'"
              :text="isTranslated(lang) ? $t('components.contentI18n.translated') : $t('components.contentI18n.untranslated')"
              class="mac-content-i18n__badge"
            />
          </span>
        </template>
        <a-form layout="vertical">
          <a-form-item v-for="field in fields" :key="field.key" :label="fieldLabel(field.key)">
            <div class="mac-content-i18n__row" :class="{ 'mac-content-i18n__row--rich': field.kind === 'rich' }">
              <UeditorPlusEditor
                v-if="field.kind === 'rich'"
                :model-value="textOf(lang, field.key)"
                :height="240"
                :data-testid="`${testIdPrefix}-i18n-${lang}-${field.key}`"
                @update:model-value="(v: string) => setField(lang, field.key, v)"
              />
              <a-textarea
                v-else-if="field.kind === 'textarea'"
                :value="textOf(lang, field.key)"
                :rows="3"
                :data-testid="`${testIdPrefix}-i18n-${lang}-${field.key}`"
                @update:value="(v: string) => setField(lang, field.key, v)"
              />
              <a-input
                v-else
                :value="textOf(lang, field.key)"
                :data-testid="`${testIdPrefix}-i18n-${lang}-${field.key}`"
                @update:value="(v: string) => setField(lang, field.key, v)"
              />
              <a-tooltip :title="translateAvailable ? '' : $t('components.contentI18n.translateUnavailable')">
                <a-button
                  :disabled="!translateAvailable"
                  :loading="translating === `${lang}:${field.key}`"
                  :data-testid="`${testIdPrefix}-i18n-${lang}-${field.key}-translate`"
                  @click="translateField(lang, field.key)"
                >
                  {{ $t('components.contentI18n.translate') }}
                </a-button>
              </a-tooltip>
            </div>
          </a-form-item>

          <template v-if="withPages">
            <div class="mac-content-i18n__pages-head">
              <span>{{ $t('components.contentI18n.pages') }}</span>
              <a-button size="small" :data-testid="`${testIdPrefix}-i18n-${lang}-page-add`" @click="addPage(lang)">
                {{ $t('components.contentI18n.addPage') }}
              </a-button>
            </div>
            <a-empty v-if="!pagesOf(lang).length" :description="$t('components.contentI18n.noPages')" />
            <a-card
              v-for="(page, idx) in pagesOf(lang)"
              :key="idx"
              size="small"
              :title="$t('components.contentI18n.pageN', { n: idx + 1 })"
              class="mac-content-i18n__page"
            >
              <template #extra>
                <a-button size="small" danger @click="removePage(lang, idx)">{{ $t('components.contentI18n.removePage') }}</a-button>
              </template>
              <a-form-item v-for="key in PAGE_KEYS" :key="key" :label="fieldLabel(`page_${key}`)">
                <div class="mac-content-i18n__row" :class="{ 'mac-content-i18n__row--rich': key === 'content' }">
                  <UeditorPlusEditor
                    v-if="key === 'content'"
                    :model-value="page.content"
                    :height="240"
                    :data-testid="`${testIdPrefix}-i18n-${lang}-page${idx + 1}-content`"
                    @update:model-value="(v: string) => setPageField(lang, idx, key, v)"
                  />
                  <a-input
                    v-else
                    :value="page[key]"
                    :data-testid="`${testIdPrefix}-i18n-${lang}-page${idx + 1}-${key}`"
                    @update:value="(v: string) => setPageField(lang, idx, key, v)"
                  />
                  <a-tooltip :title="translateAvailable ? '' : $t('components.contentI18n.translateUnavailable')">
                    <a-button
                      :disabled="!translateAvailable"
                      :loading="translating === `${lang}:page${idx}:${key}`"
                      :data-testid="`${testIdPrefix}-i18n-${lang}-page${idx + 1}-${key}-translate`"
                      @click="translatePageField(lang, idx, key)"
                    >
                      {{ $t('components.contentI18n.translate') }}
                    </a-button>
                  </a-tooltip>
                </div>
              </a-form-item>
            </a-card>
          </template>
        </a-form>
      </a-tab-pane>
    </a-tabs>
  </div>
</template>

<script lang="ts" setup>
  /**
   * 内容编辑页「多语言」页签：站点启用语言里每个非默认语言一栏，
   * 可译字段逐个编辑；「翻译」按钮把默认语言的当前值（`source`）译过来，译文不入库，随表单保存。
   * 翻译服务未配置（或无 `content_i18n.translate` 权限）时按钮禁用。本组件只编辑，保存由页面按 `changedI18n()` 只提交改动的语言。
   */
  import { computed, onMounted, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import UeditorPlusEditor from '@/components/basic/ueditor-plus/index.vue'
  import { TYPE_I18N_LANGS } from '@/api/type'
  import { fetchContentLangs } from '@/api/vodConfig'
  import {
    CONTENT_I18N_FIELDS,
    emptyI18nEntry,
    fetchTranslateAvailable,
    hasPages,
    translateContentText,
    type ContentI18nEntry,
    type ContentI18nMap,
    type ContentI18nPage,
    type ContentI18nType,
  } from '@/api/contentI18n'
  import { useI18n } from '@/hooks/useI18n'

  type PageKey = keyof ContentI18nPage
  const PAGE_KEYS: PageKey[] = ['title', 'note', 'content']

  defineOptions({ name: 'ContentI18nPane' })

  const props = defineProps<{
    type: ContentI18nType
    modelValue: ContentI18nMap
    /** 默认语言的当前值（翻译的原文），键同可译字段 */
    source: Record<string, unknown>
    /** 文章：默认语言的分页（按页翻译的原文） */
    sourcePages?: ContentI18nPage[]
    testIdPrefix: string
  }>()
  const emit = defineEmits<{ (e: 'update:modelValue', value: ContentI18nMap): void }>()

  const { t } = useI18n()
  const langs = ref<string[]>([])
  const defaultLang = ref('zh-Hans')
  const activeLang = ref('')
  const translateAvailable = ref(false)
  const translating = ref('')

  const fields = computed(() => CONTENT_I18N_FIELDS[props.type])
  const withPages = computed(() => hasPages(props.type))

  onMounted(async () => {
    const [config, available] = await Promise.all([fetchContentLangs(), fetchTranslateAvailable()])
    defaultLang.value = config.default
    langs.value = config.enabled.filter((lang) => lang !== config.default)
    activeLang.value = langs.value[0] ?? ''
    translateAvailable.value = available
  })

  function langLabel(lang: string) {
    return TYPE_I18N_LANGS.find((item) => item.code === lang)?.label ?? lang
  }

  function fieldLabel(key: string) {
    return t(`components.contentI18n.field.${key}`)
  }

  function entryOf(lang: string): ContentI18nEntry {
    return props.modelValue?.[lang] ?? emptyI18nEntry(props.type)
  }

  function textOf(lang: string, key: string): string {
    const value = entryOf(lang)[key]
    return typeof value === 'string' ? value : ''
  }

  function pagesOf(lang: string): ContentI18nPage[] {
    const value = entryOf(lang).pages
    return Array.isArray(value) ? value : []
  }

  /** v10 以名称是否已译作标记（`art/info.html:171-175`） */
  function isTranslated(lang: string) {
    return textOf(lang, 'name').trim() !== ''
  }

  function setEntry(lang: string, entry: ContentI18nEntry) {
    emit('update:modelValue', { ...(props.modelValue || {}), [lang]: entry })
  }

  function setField(lang: string, key: string, value: string) {
    setEntry(lang, { ...entryOf(lang), [key]: value })
  }

  function setPages(lang: string, pages: ContentI18nPage[]) {
    setEntry(lang, { ...entryOf(lang), pages })
  }

  function setPageField(lang: string, idx: number, key: PageKey, value: string) {
    setPages(lang, pagesOf(lang).map((page, i) => (i === idx ? { ...page, [key]: value } : page)))
  }

  function addPage(lang: string) {
    setPages(lang, [...pagesOf(lang), { title: '', note: '', content: '' }])
  }

  function removePage(lang: string, idx: number) {
    setPages(lang, pagesOf(lang).filter((_, i) => i !== idx))
  }

  async function runTranslate(lang: string, marker: string, text: string, apply: (value: string) => void) {
    if (!text.trim()) {
      message.warning(t('components.contentI18n.translateEmpty'))
      return
    }
    translating.value = marker
    try {
      apply(await translateContentText(text, lang, defaultLang.value, props.type))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('components.contentI18n.translateFailed'))
    } finally {
      translating.value = ''
    }
  }

  function translateField(lang: string, key: string) {
    return runTranslate(lang, `${lang}:${key}`, String(props.source?.[key] ?? ''), (value) => setField(lang, key, value))
  }

  function translatePageField(lang: string, idx: number, key: PageKey) {
    const text = String(props.sourcePages?.[idx]?.[key] ?? '')
    return runTranslate(lang, `${lang}:page${idx}:${key}`, text, (value) => setPageField(lang, idx, key, value))
  }
</script>

<style lang="less" scoped>
  .mac-content-i18n__hint {
    margin-bottom: 12px;
  }

  .mac-content-i18n__badge {
    margin-left: 6px;
  }

  .mac-content-i18n__row {
    display: flex;
    gap: 8px;
    align-items: flex-start;
  }

  .mac-content-i18n__row--rich {
    flex-direction: column;
  }

  .mac-content-i18n__pages-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin: 8px 0 12px;
    font-weight: 600;
  }

  .mac-content-i18n__page {
    margin-bottom: 12px;
  }
</style>
