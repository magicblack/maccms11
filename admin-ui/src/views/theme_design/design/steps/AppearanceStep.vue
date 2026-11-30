<template>
  <div class="td-step" data-testid="td-appearance-step">
    <div class="td-card">
      <h3>{{ $t('views.theme_design.design.steps.appearanceStep.colorTitle') }}</h3>
      <div class="td-tip">{{ $t('views.theme_design.design.steps.appearanceStep.colorTip') }}</div>
      <div class="td-scheme-grid">
        <div
          v-for="scheme in schemes"
          :key="scheme.key"
          class="td-scheme-card"
          :class="{ active: draft.attributes?.color_scheme === scheme.key }"
          @click="applyScheme(scheme.key, scheme.colors || {})"
        >
          <div class="td-scheme-name">{{ scheme.name }}</div>
          <div class="td-scheme-bar">
            <span
              v-for="(c, i) in schemeBar(scheme.colors || {})"
              :key="i"
              :style="{ background: c }"
            />
          </div>
        </div>
      </div>

      <h3 style="margin-top: 10px">{{ $t('views.theme_design.design.steps.appearanceStep.customColor') }}</h3>
      <div class="td-color-grid">
        <div v-for="field in COLOR_FIELDS" :key="field.key" class="td-color-item">
          <label>{{ $t(field.label) }}</label>
          <input
            type="color"
            class="td-cp"
            :data-testid="`td-color-${field.key}`"
            :value="normHex(colors[field.key] || field.fallback)"
            @input="onColorPick(field.key, ($event.target as HTMLInputElement).value)"
          />
          <a-input
            class="td-color-hex"
            :value="String(colors[field.key] || field.fallback)"
            @update:value="(v: string) => patch({ colors: { ...colors, [field.key]: v } })"
          />
        </div>
      </div>
    </div>

    <div class="td-card">
      <h3>{{ $t('views.theme_design.design.steps.visualStep.k8456bc') }}</h3>
      <div class="td-form-row">
        <div class="td-field-label">{{ $t('views.theme_design.design.steps.visualStep.k76053e') }}</div>
        <a-select
          data-testid="td-font-select"
          :value="draft.attributes?.font_family || fonts[0]?.value"
          style="width: 320px"
          :options="fontOptions"
          @update:value="(v: string) => patch({ font_family: v })"
        />
      </div>
      <div class="td-form-row">
        <div class="td-field-label">{{ $t('views.theme_design.design.steps.visualStep.k1c2b58') }}</div>
        <a-slider
          :value="draft.attributes?.font_size ?? 16"
          :min="12"
          :max="22"
          style="max-width: 300px"
          @update:value="(v: number) => patch({ font_size: v })"
        />
        <span class="td-tip" style="display: inline; margin-left: 8px">{{ draft.attributes?.font_size ?? 16 }} px</span>
      </div>
    </div>

    <div class="td-card">
      <h3>{{ $t('views.theme_design.design.steps.appearanceStep.k983661') }}</h3>
      <div class="td-tip">{{ $t('views.theme_design.design.steps.appearanceStep.k3d4699') }}</div>

      <ThemeDesignAssetField
        :model-value="draft.attributes?.logo || ''"
        :title="$t('views.theme_design.design.steps.appearanceStep.logoAddress')"
        :hint="$t('views.theme_design.design.steps.appearanceStep.logoAssetHint')"
        :fallback-preview="themeLogo"
        card-preset="logo"
        test-id="td-attr-logo"
        :disabled="aiBusy !== ''"
        @update:model-value="(v: string) => patch({ logo: v })"
      >
        <template #ai>
          <a-input
            v-model:value="aiMessage.logo"
            :maxlength="600"
            :placeholder="$t('views.theme_design.design.steps.appearanceStep.aiImgMsgPh')"
            data-testid="td-ai-img-logo-msg"
          />
          <a-button
            :loading="aiBusy === 'logo'"
            :disabled="aiBusy !== ''"
            data-testid="td-ai-img-logo"
            @click="runAiImage('logo')"
          >
            {{ $t('views.theme_design.design.steps.appearanceStep.aiImgGen') }}
          </a-button>
          <p v-if="aiError.logo" class="td-tip td-ai-img-err" data-testid="td-ai-img-logo-err">{{ aiError.logo }}</p>
        </template>
      </ThemeDesignAssetField>

      <div class="td-form-row td-form-row--copyright">
        <div class="td-field-label">{{ $t('views.theme_design.design.steps.appearanceStep.footerCopyright') }}</div>
        <a-input
          :value="draft.attributes?.footer_copyright || ''"
          :placeholder="copyrightPh"
          data-testid="td-attr-copyright"
          @update:value="(v: string) => patch({ footer_copyright: v })"
        />
      </div>

      <ThemeDesignAssetField
        :model-value="draft.attributes?.default_avatar || ''"
        :title="$t('views.theme_design.design.steps.appearanceStep.defaultAvatar')"
        :hint="$t('views.theme_design.design.steps.appearanceStep.avatarAssetHint')"
        :fallback-preview="themeAvatar"
        card-preset="square"
        test-id="td-attr-avatar"
        :disabled="aiBusy !== ''"
        @update:model-value="(v: string) => patch({ default_avatar: v })"
      >
        <template #ai>
          <a-input
            v-model:value="aiMessage.default_avatar"
            :maxlength="600"
            :placeholder="$t('views.theme_design.design.steps.appearanceStep.aiImgMsgPh')"
            data-testid="td-ai-img-avatar-msg"
          />
          <a-button
            :loading="aiBusy === 'default_avatar'"
            :disabled="aiBusy !== ''"
            data-testid="td-ai-img-avatar"
            @click="runAiImage('default_avatar')"
          >
            {{ $t('views.theme_design.design.steps.appearanceStep.aiImgGen') }}
          </a-button>
          <p v-if="aiError.default_avatar" class="td-tip td-ai-img-err" data-testid="td-ai-img-avatar-err">{{ aiError.default_avatar }}</p>
        </template>
      </ThemeDesignAssetField>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onBeforeUnmount, reactive, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import { ApiError } from '@/adapters/http'
  import { adminThemeAiGenerateImage, adminThemeAiTask } from '@/api/generated/endpoints/admin-theme-ai'
  import type { ThemeDesignConfig, ThemeDesignConfigAttributes, ThemeDesignScheme } from '@/api/generated/models'
  import ThemeDesignAssetField from '../components/ThemeDesignAssetField.vue'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'ThemeDesignAppearanceStep' })

  const props = defineProps<{
    draft: ThemeDesignConfig
    schemes: ThemeDesignScheme[]
    fonts: { value: string; label: string }[]
    themeLogo: string
    themeAvatar: string
    copyrightPh: string
  }>()

  const emit = defineEmits<{ patch: [patch: ThemeDesignConfigAttributes]; 'refresh-preview': [] }>()

  const { t } = useI18n()

  const COLOR_FIELDS = [
    { key: 'accent', label: 'views.theme_design.design.steps.appearanceStep.colorAccent', fallback: '#4f46e5' },
    { key: 'accent_ink', label: 'views.theme_design.design.steps.appearanceStep.colorAccentInk', fallback: '#ffffff' },
    { key: 'bg', label: 'views.theme_design.design.steps.appearanceStep.colorBg', fallback: '#f4f6f9' },
    { key: 'surface', label: 'views.theme_design.design.steps.appearanceStep.colorSurface', fallback: '#ffffff' },
    { key: 'surface_2', label: 'views.theme_design.design.steps.appearanceStep.colorSurface2', fallback: '#eef1f6' },
    { key: 'text', label: 'views.theme_design.design.steps.appearanceStep.colorText', fallback: '#1a1d23' },
    { key: 'text_muted', label: 'views.theme_design.design.steps.appearanceStep.colorTextMuted', fallback: '#6b7280' },
    { key: 'border', label: 'views.theme_design.design.steps.appearanceStep.colorBorder', fallback: '#e5e8ee' },
  ] as const

  const colors = computed<Record<string, string>>(() => (props.draft.attributes?.colors as Record<string, string>) || {})
  const fontOptions = computed(() => props.fonts.map((f) => ({ value: f.value, label: f.label })))

  function patch(next: ThemeDesignConfigAttributes) {
    emit('patch', next)
  }

  function applyScheme(key: string, schemeColors: Record<string, string>) {
    patch({ color_scheme: key, colors: { ...colors.value, ...schemeColors } as ThemeDesignConfigAttributes['colors'] })
  }

  function patchColor(key: string, value: string) {
    patch({ colors: { ...colors.value, [key]: value } as ThemeDesignConfigAttributes['colors'] })
  }

  function onColorPick(key: string, value: string) {
    patchColor(key, value)
  }

  function normHex(v: string) {
    return /^#[0-9a-fA-F]{6}$/.test(v) ? v : '#ffffff'
  }

  function schemeBar(schemeColors: Record<string, string>): string[] {
    return ['accent', 'surface', 'bg', 'text', 'border'].map((k) => schemeColors[k] || '#ffffff')
  }

  /**
   * AI 生成 logo / 默认头像（v10 `gen_image`，）：`generate-image` 入队 → 每 3 秒轮询任务
   * （上限 100 次 ≈ 5 分钟）→ 成功把图片地址回填字段（随「保存草稿」写进草稿），失败显示原因。
   * 限流（每管理员 5 次/分、50 次/时，与生成设计共用计数）由服务端判定，429 时提示稍候再试。
   */
  type AiImageField = 'logo' | 'default_avatar'

  const aiBusy = ref<'' | AiImageField>('')
  const aiMessage = reactive<Record<AiImageField, string>>({ logo: '', default_avatar: '' })
  const aiError = reactive<Record<AiImageField, string>>({ logo: '', default_avatar: '' })
  let aiTimer: ReturnType<typeof setTimeout> | null = null
  let aiEpoch = 0

  onBeforeUnmount(() => {
    aiEpoch++
    if (aiTimer) clearTimeout(aiTimer)
  })

  function aiImageFailed(field: AiImageField, reason: string) {
    aiBusy.value = ''
    aiError[field] = reason
    message.error(reason)
  }

  function pollAiImage(field: AiImageField, taskId: number, attempt: number, epoch: number) {
    if (epoch !== aiEpoch) return
    if (attempt >= 100) {
      aiImageFailed(field, t('views.theme_design.design.steps.appearanceStep.aiImgFailed'))
      return
    }
    aiTimer = setTimeout(async () => {
      try {
        const task = (await adminThemeAiTask(taskId)) as unknown as {
          state: string
          result?: { url?: string } | null
          error?: string | null
        }
        if (epoch !== aiEpoch) return
        if (task.state === 'done') {
          const url = String(task.result?.url || '')
          if (url === '') {
            aiImageFailed(field, t('views.theme_design.design.steps.appearanceStep.aiImgFailed'))
            return
          }
          aiBusy.value = ''
          patch({ [field]: url })
          message.success(t('views.theme_design.design.steps.appearanceStep.aiImgDone'))
          return
        }
        if (task.state === 'failed') {
          const failed = t('views.theme_design.design.steps.appearanceStep.aiImgFailed')
          aiImageFailed(field, task.error ? `${failed}：${task.error}` : failed)
          return
        }
        pollAiImage(field, taskId, attempt + 1, epoch)
      } catch (e) {
        if (epoch !== aiEpoch) return
        aiImageFailed(field, e instanceof Error && e.message ? e.message : t('views.theme_design.design.steps.appearanceStep.aiImgFailed'))
      }
    }, 3000)
  }

  async function runAiImage(field: AiImageField) {
    if (aiBusy.value !== '') return
    aiBusy.value = field
    aiError[field] = ''
    const epoch = ++aiEpoch
    try {
      const created = (await adminThemeAiGenerateImage({
        kind: field === 'logo' ? 'logo' : 'avatar',
        message: aiMessage[field].trim() || undefined,
      })) as unknown as { task_id?: number }
      if (!created?.task_id) throw new Error(t('views.theme_design.design.steps.appearanceStep.aiImgFailed'))
      pollAiImage(field, created.task_id, 0, epoch)
    } catch (e) {
      if (e instanceof ApiError && e.error === 'too_many_requests') {
        aiImageFailed(field, t('views.theme_design.design.steps.appearanceStep.aiImgRateLimit'))
        return
      }
      aiImageFailed(field, e instanceof Error && e.message ? e.message : t('views.theme_design.design.steps.appearanceStep.aiImgFailed'))
    }
  }
</script>

<style lang="less" scoped>
  .td-form-row--copyright {
    margin-top: 4px;
    padding-top: 16px;
    border-top: 1px solid #eef5f1;
  }
</style>
