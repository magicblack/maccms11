<template>
  <div class="mac-vodcfg-i18n" :data-testid="`${testIdPrefix}-i18n`">
    <a-alert type="info" show-icon :message="$t('components.configFields.dictI18nHint')" style="margin-bottom: 12px" />
    <a-empty v-if="!langs.length" :description="$t('components.configFields.dictI18nNoLang')" />
    <a-card v-for="lang in langs" :key="lang" size="small" :title="langLabel(lang)" class="mac-vodcfg-i18n__card">
      <a-form layout="vertical">
        <a-form-item v-for="field in FIELDS" :key="field" :label="fieldLabel(field)">
          <div class="mac-vodcfg-i18n__row">
            <a-textarea
              v-if="field === 'tip'"
              :value="entryOf(lang)[field]"
              :rows="2"
              :data-testid="`${testIdPrefix}-i18n-${lang}-${field}`"
              @update:value="(v: string) => setField(lang, field, v)"
            />
            <a-input
              v-else
              :value="entryOf(lang)[field]"
              :data-testid="`${testIdPrefix}-i18n-${lang}-${field}`"
              @update:value="(v: string) => setField(lang, field, v)"
            />
            <a-button
              :loading="translating === `${lang}:${field}`"
              :data-testid="`${testIdPrefix}-i18n-${lang}-${field}-translate`"
              @click="translate(lang, field)"
            >
              {{ $t('components.configFields.dictTranslate') }}
            </a-button>
          </div>
        </a-form-item>
      </a-form>
    </a-card>
  </div>
</template>

<script lang="ts" setup>
  /**
   * 播放器 / 服务器组 / 下载器编辑抽屉的「多语言」页签：
   * 站点启用语言里每个非默认语言一组 show/des/tip，翻译按钮把默认语言的同名字段译过来（不入库，保存时随表单提交）。
   */
  import { onMounted, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import { TYPE_I18N_LANGS } from '@/api/type'
  import { fetchContentLangs, translateDictText, type VodConfigLangEntry, type VodConfigModule } from '@/api/vodConfig'
  import { useI18n } from '@/hooks/useI18n'

  type Field = 'show' | 'des' | 'tip'
  const FIELDS: Field[] = ['show', 'des', 'tip']

  const props = defineProps<{
    modelValue: Record<string, VodConfigLangEntry>
    module: VodConfigModule
    /** 默认语言的 show/des/tip（翻译的原文） */
    source: VodConfigLangEntry
    testIdPrefix: string
  }>()
  const emit = defineEmits<{ (e: 'update:modelValue', value: Record<string, VodConfigLangEntry>): void }>()

  const { t } = useI18n()
  const langs = ref<string[]>([])
  const defaultLang = ref('zh-Hans')
  const translating = ref('')

  onMounted(async () => {
    const config = await fetchContentLangs()
    defaultLang.value = config.default
    langs.value = config.enabled.filter((lang) => lang !== config.default)
  })

  function langLabel(lang: string) {
    return TYPE_I18N_LANGS.find((item) => item.code === lang)?.label ?? lang
  }

  function fieldLabel(field: Field) {
    return t(`components.configFields.dictField${field[0].toUpperCase()}${field.slice(1)}`)
  }

  function entryOf(lang: string): VodConfigLangEntry {
    return props.modelValue?.[lang] ?? {}
  }

  function setField(lang: string, field: Field, value: string) {
    emit('update:modelValue', { ...(props.modelValue || {}), [lang]: { ...entryOf(lang), [field]: value } })
  }

  async function translate(lang: string, field: Field) {
    const text = String(props.source[field] ?? '').trim()
    if (!text) {
      message.warning(t('components.configFields.dictTranslateEmpty'))
      return
    }
    translating.value = `${lang}:${field}`
    try {
      setField(lang, field, await translateDictText(text, lang, defaultLang.value, props.module))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('components.configFields.dictTranslateFailed'))
    } finally {
      translating.value = ''
    }
  }
</script>

<style lang="less" scoped>
  .mac-vodcfg-i18n__card {
    margin-bottom: 12px;
  }

  .mac-vodcfg-i18n__row {
    display: flex;
    gap: 8px;
    align-items: flex-start;
  }
</style>
