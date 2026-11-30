<template>
  <div
    class="mac-image-upload"
    v-bind="$attrs"
    :class="{
      'mac-image-upload--card': layout === 'card',
      'mac-image-upload--tile': layout === 'tile',
      'is-disabled': disabled,
    }"
  >
    <!-- 站点图等：大预览卡片，不展示 URL 输入框 -->
    <template v-if="layout === 'card' || layout === 'tile'">
      <div
        class="mac-image-upload__card"
        :class="{
          'is-empty': !modelValue,
          'is-loading': uploading,
          'is-tile': layout === 'tile',
          [`mac-image-upload__card--${cardPreset}`]: layout === 'card' && cardPreset,
        }"
        role="button"
        tabindex="0"
        :aria-label="$t('components.panels.macImageUpload.uploadBtn')"
        :aria-disabled="disabled || uploading"
        @click="onCardActivate"
        @keydown.enter.prevent="onCardActivate"
        @keydown.space.prevent="onCardActivate"
      >
        <a-image
          v-if="previewSrc && !previewBroken && imagePreviewEnabled"
          root-class-name="mac-image-upload__card-preview-root"
          :src="previewSrc"
          :preview="true"
          width="100%"
          height="100%"
          @click.stop
        />
        <img
          v-else-if="previewSrc && !previewBroken"
          class="mac-image-upload__card-img"
          :src="previewSrc"
          alt=""
          @error="onPreviewError"
        />
        <div v-else class="mac-image-upload__card-empty">
          <PlusOutlined v-if="layout === 'tile'" class="mac-image-upload__card-plus" />
          <PictureOutlined v-else class="mac-image-upload__card-icon" />
          <span v-if="layout === 'card' && showCardHint" class="mac-image-upload__card-hint">
            {{ $t('components.panels.macImageUpload.cardHint') }}
          </span>
        </div>
        <span v-if="isFallbackPreview" class="mac-image-upload__fallback-tag">
          {{ $t('components.panels.macImageUpload.fallbackPreview') }}
        </span>
        <div v-if="uploading" class="mac-image-upload__card-mask">
          <a-spin />
        </div>
      </div>
      <div v-if="layout === 'card'" class="mac-image-upload__card-actions" :class="{ 'is-dormant': !previewSrc }">
        <a-button size="small" :disabled="disabled || uploading || !previewSrc" @click.stop="openPicker">
          {{ $t('components.panels.macImageUpload.cardReplace') }}
        </a-button>
        <a-button
          v-if="commitClear"
          size="small"
          danger
          :disabled="disabled || uploading || !modelValue"
          @click.stop="doClear"
        >
          {{ $t('views.common.delete') }}
        </a-button>
        <a-button
          v-else-if="modelValue"
          size="small"
          danger
          :disabled="disabled || uploading"
          @click.stop="clearValue"
        >
          {{ $t('views.common.delete') }}
        </a-button>
      </div>
    </template>

    <!-- 视频封面等：横排缩略图 + 路径 + 上传 -->
    <div v-else class="mac-image-upload__row">
      <div class="mac-image-upload__thumb" :class="{ 'is-empty': !modelValue }">
        <a-image
          v-if="previewSrc && !previewBroken && imagePreviewEnabled"
          class="mac-image-upload__thumb-preview"
          :src="previewSrc"
          :width="inlineControlHeight"
          :height="inlineControlHeight"
          :preview="true"
        />
        <img
          v-else-if="previewSrc && !previewBroken"
          :src="previewSrc"
          alt=""
          @error="onPreviewError"
        />
        <PictureOutlined v-else class="mac-image-upload__thumb-icon" />
      </div>
      <a-input
        v-if="!hidePath"
        class="mac-image-upload__path"
        :value="modelValue"
        :title="pathTitle"
        :placeholder="resolvedPlaceholder"
        :readonly="readOnlyPath"
        :disabled="disabled"
        :allow-clear="pathClearEnabled"
        @update:value="onPathInput"
      />
      <a-button class="mac-image-upload__btn" :loading="uploading" :disabled="disabled" @click="openPicker">
        {{ $t('components.panels.macImageUpload.uploadBtn') }}
      </a-button>
    </div>

    <input
      ref="fileRef"
      type="file"
      hidden
      tabindex="-1"
      aria-hidden="true"
      accept="image/*"
      @change="onFileChange"
    />

  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, onUnmounted, ref, watch, type PropType } from 'vue'
  import { PictureOutlined, PlusOutlined } from '@ant-design/icons-vue'
  import { message } from 'ant-design-vue'
  import { preloadUploadLimits, resolveUploadPreviewUrl, uploadFile, type Annex } from '@/api/upload'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'MacImageUpload', inheritAttrs: false })

  const { t } = useI18n()

  const props = defineProps({
    modelValue: { type: String, default: '' },
    uploadType: {
      type: String as () => 'image' | 'video_cover' | 'subtitle' | 'attachment',
      default: 'image',
    },
    placeholder: { type: String, default: '' },
    /** inline：表单横排（默认）；card：站点图大预览；tile：Banner 网格追加格 */
    layout: {
      type: String as () => 'inline' | 'card' | 'tile',
      default: 'inline',
    },
    /** card 布局固定比例，避免上传后预览撑高布局 */
    cardPreset: {
      type: String as () => 'logo' | 'square' | 'portrait' | 'banner',
      default: 'logo',
    },
    disabled: { type: Boolean, default: false },
    /** 只展示缩略图 + 上传按钮（如 Banner 追加） */
    hidePath: { type: Boolean, default: false },
    /** 禁止手改路径/URL，仅上传或清空 */
    readOnlyPath: { type: Boolean, default: false },
    /** 上传成功后由调用方持久化（如站点图 `setSiteImage(annex_id)`），返回值写入 modelValue */
    commitUpload: {
      type: Function as PropType<((annex: Annex) => Promise<string>) | undefined>,
      default: undefined,
    },
    /** 输入框清空时由调用方删除远端值（如 `clearSiteImage`） */
    commitClear: {
      type: Function as PropType<(() => Promise<void>) | undefined>,
      default: undefined,
    },
    /** 使用 Ant Design 图片预览（缩放、旋转）；关闭则仅展示缩略图 */
    imagePreviewEnabled: { type: Boolean, default: true },
    /** inline：路径框悬停浮层预览（已弃用，预览见左侧缩略图） */
    pathHoverPreview: { type: Boolean, default: false },
    /** 路径框右侧清空按钮（affix 包装易撑高表单行，主题配置等默认关闭） */
    pathAllowClear: { type: Boolean, default: true },
    /**
     * 上传时带 `thumb=1`：服务端生成了缩略图时发出 `thumb`
     * 事件，参数是第一张的存库值，调用方填进 `*_pic_thumb`（v10 回调直接覆盖）。
     */
    thumb: { type: Boolean, default: false },
    /** 无 modelValue 时用于卡片预览（如主题自带 logo），上传后仍以 modelValue 为准 */
    fallbackPreview: { type: String, default: '' },
  })

  const resolvedPlaceholder = computed(() => props.placeholder || t('components.panels.macImageUpload.placeholder'))

  const pathTitle = computed(() => {
    const path = (props.modelValue || '').trim()
    return path || undefined
  })

  const pathClearEnabled = computed(
    () => props.pathAllowClear && (!props.readOnlyPath || !!props.commitClear),
  )

  const inlineControlHeight = 36

  /** 窄比例卡仅显示图标，避免空态文案被裁切 */
  const showCardHint = computed(
    () => props.layout === 'card' && (props.cardPreset === 'logo' || props.cardPreset === 'banner'),
  )

  const emit = defineEmits<{ 'update:modelValue': [value: string]; thumb: [value: string] }>()

  const fileRef = ref<HTMLInputElement | null>(null)
  const uploading = ref(false)
  const previewBroken = ref(false)
  const blobByPath = new Map<string, string>()
  const serverUrlByPath = new Map<string, string>()

  const hasCustomValue = computed(() => (props.modelValue || '').trim() !== '')

  const isFallbackPreview = computed(
    () => !hasCustomValue.value && (props.fallbackPreview || '').trim() !== '',
  )

  const previewSrc = computed(() => {
    const path = (props.modelValue || '').trim() || (props.fallbackPreview || '').trim()
    if (!path) return ''
    if (blobByPath.has(path)) return blobByPath.get(path) || ''
    if (serverUrlByPath.has(path)) return serverUrlByPath.get(path) || ''
    return resolveUploadPreviewUrl(path)
  })

  onMounted(() => {
    void preloadUploadLimits()
  })

  watch(
    () => [props.modelValue, props.fallbackPreview],
    () => {
      previewBroken.value = false
    },
  )

  async function onPathInput(v: string) {
    if (props.readOnlyPath && v !== '' && v !== props.modelValue) {
      return
    }
    if (v === '' && props.modelValue && props.commitClear) {
      uploading.value = true
      try {
        await props.commitClear()
        emit('update:modelValue', '')
      } catch (err) {
        message.error(err instanceof Error ? err.message : t('components.panels.macImageUpload.uploadFailed'))
      } finally {
        uploading.value = false
      }
      return
    }
    if (props.readOnlyPath) return
    emit('update:modelValue', v)
  }

  function openPicker() {
    if (props.disabled || uploading.value) return
    fileRef.value?.click()
  }

  function onCardActivate() {
    if (props.disabled || uploading.value) return
    if (props.layout === 'tile' || !hasCustomValue.value) {
      openPicker()
    }
  }

  function clearValue() {
    if (props.disabled || uploading.value || !props.modelValue) return
    emit('update:modelValue', '')
  }

  async function doClear() {
    if (!props.modelValue || !props.commitClear || props.disabled) return
    uploading.value = true
    try {
      await props.commitClear()
      emit('update:modelValue', '')
    } catch (err) {
      message.error(err instanceof Error ? err.message : t('components.panels.macImageUpload.uploadFailed'))
    } finally {
      uploading.value = false
    }
  }

  async function onFileChange(e: Event) {
    const input = e.target as HTMLInputElement
    const file = input.files?.[0]
    input.value = ''
    if (!file) return
    if (!file.type.startsWith('image/')) {
      message.warning(t('components.panels.macImageUpload.notImage'))
      return
    }

    const blobUrl = URL.createObjectURL(file)
    uploading.value = true
    try {
      const data = await uploadFile(file, { type: props.uploadType, thumb: props.thumb })
      // ：存库用 `file`（上传驱动推送成功时是驱动地址的 mac: 形态，否则同 path）
      const path = data.file || data.path || ''
      if (!path) throw new Error(t('components.panels.macImageUpload.noPath'))
      blobByPath.set(path, blobUrl)
      if (data.url) {
        serverUrlByPath.set(path, data.url)
      }
      if (props.commitUpload) {
        const next = await props.commitUpload(data)
        emit('update:modelValue', next)
      } else {
        emit('update:modelValue', path)
        message.success(t('components.panels.macImageUpload.uploadSuccess'))
      }
      const thumbFile = data.thumbs?.[0]?.file
      if (thumbFile) emit('thumb', thumbFile)
    } catch (err) {
      URL.revokeObjectURL(blobUrl)
      message.error(err instanceof Error ? err.message : t('components.panels.macImageUpload.uploadFailed'))
    } finally {
      uploading.value = false
    }
  }

  function onPreviewError() {
    previewBroken.value = true
  }

  onUnmounted(() => {
    blobByPath.forEach((url) => URL.revokeObjectURL(url))
    blobByPath.clear()
  })
</script>

<style lang="less" scoped>
  .mac-image-upload {
    width: 100%;
    min-width: 0;
  }

  .mac-image-upload__row {
    display: flex;
    flex-flow: row nowrap;
    align-items: center;
    gap: 8px;
    width: 100%;
    min-width: 0;
  }

  .mac-image-upload__thumb {
    display: flex;
    flex: 0 0 36px;
    align-items: center;
    justify-content: center;
    width: 36px;
    height: 36px;
    overflow: hidden;
    border: 1px solid var(--mac-admin-line, #e8edf3);
    border-radius: var(--mac-admin-radius-sm, 8px);
    background: #f8fafc;
  }

  .mac-image-upload__thumb img {
    display: block;
    width: 100%;
    height: 100%;
    object-fit: contain;
  }

  .mac-image-upload__thumb.is-empty {
    color: var(--mac-admin-faint, #94a3b8);
  }

  .mac-image-upload__thumb-icon {
    font-size: 16px;
  }

  .mac-image-upload__path {
    flex: 1 1 0;
    min-width: 0;
    width: 100%;
    max-width: 100%;
  }

  /* class 在 a-input 根上（allow-clear 时为 affix-wrapper）：用 CSS 变量，暗色宿主可覆盖 */
  .mac-image-upload__path.ant-input,
  .mac-image-upload__path.ant-input-affix-wrapper {
    background: var(--mac-image-upload-field-bg, #fff) !important;
    background-color: var(--mac-image-upload-field-bg, #fff) !important;
    border-color: var(--mac-image-upload-field-border, var(--mac-admin-line, #e2e8f0)) !important;
    color: var(--mac-image-upload-field-color, inherit) !important;
    box-shadow: none !important;
  }

  .mac-image-upload__path.ant-input-affix-wrapper > input.ant-input,
  .mac-image-upload__path :deep(input.ant-input) {
    background: transparent !important;
    background-color: transparent !important;
    color: inherit !important;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .mac-image-upload__path.ant-input::placeholder,
  .mac-image-upload__path :deep(input::placeholder) {
    color: var(--mac-image-upload-placeholder, var(--mac-admin-faint, #94a3b8)) !important;
  }

  .mac-image-upload__btn {
    flex: 0 0 auto;
    height: 36px;
    padding-inline: 10px;
    font-size: 13px;
    white-space: nowrap;
    border: 1px solid var(--mac-image-upload-btn-border, var(--mac-admin-line, #e2e8f0));
    border-radius: var(--mac-admin-radius-sm, 8px);
    color: var(--mac-image-upload-btn-color, inherit);
    background: var(--mac-image-upload-btn-bg, #fff);
  }

  .mac-image-upload.is-disabled {
    opacity: 0.55;
    cursor: not-allowed;
  }

  .mac-image-upload--card,
  .mac-image-upload--tile {
    display: flex;
    flex-direction: column;
    gap: 10px;
    align-items: center;
  }

  .mac-image-upload__card {
    position: relative;
    display: block;
    flex-shrink: 0;
    width: 100%;
    margin-inline: auto;
    overflow: hidden;
    cursor: pointer;
    background: var(--mac-admin-surface-muted, #f6f8fa);
    border: 1px dashed var(--mac-admin-line, #d8e0ea);
    border-radius: var(--mac-admin-radius-sm, 8px);
    transition:
      border-color var(--mac-admin-duration-fast, 150ms) ease,
      background-color var(--mac-admin-duration-fast, 150ms) ease;

    &:hover:not(.is-loading) {
      border-color: var(--mac-admin-brand, #40cc92);
      background: var(--mac-admin-brand-soft, #eefbf4);
    }

    &:focus-visible {
      outline: 2px solid var(--mac-admin-brand, #40cc92);
      outline-offset: 2px;
    }

    &.is-tile {
      aspect-ratio: 16 / 9;
      min-height: 0;
    }

    &:not(.is-tile):not(.is-empty) {
      border-style: solid;
    }
  }

  /* card：固定外框尺寸，避免 flex 压扁或 aspect-ratio 与绝对定位子元素打架 */
  .mac-image-upload__card--logo {
    width: 100%;
    max-width: 320px;
    aspect-ratio: 3 / 1;
    min-height: 88px;
  }

  .mac-image-upload__card--square {
    width: 120px;
    height: 120px;
  }

  .mac-image-upload__card--portrait {
    width: 108px;
    height: 192px;
  }

  .mac-image-upload__card--banner {
    width: 100%;
    aspect-ratio: 16 / 9;
    min-height: 72px;
  }

  .mac-image-upload__card-img {
    position: absolute;
    inset: 0;
    z-index: 1;
    display: block;
    width: 100%;
    height: 100%;
    margin: 0;
    padding: 10px;
    object-fit: contain;
    box-sizing: border-box;
  }

  .mac-image-upload__card :deep(.mac-image-upload__card-preview-root) {
    position: absolute;
    inset: 0;
    z-index: 1;
    display: block !important;
    width: 100% !important;
    height: 100% !important;
    max-width: none;
    line-height: 0;
  }

  .mac-image-upload__card :deep(.mac-image-upload__card-preview-root .ant-image-img) {
    display: block;
    width: 100%;
    height: 100%;
    padding: 10px;
    object-fit: contain;
    box-sizing: border-box;
    vertical-align: top;
  }

  .mac-image-upload__card :deep(.mac-image-upload__card-preview-root .ant-image-mask) {
    inset: 0;
    width: 100%;
    height: 100%;
  }

  .mac-image-upload__thumb-preview {
    display: block;
    flex: 0 0 36px;
    width: 36px;
    height: 36px;
    line-height: 0;

    :deep(.ant-image) {
      display: block !important;
      width: 36px !important;
      height: 36px !important;
      line-height: 0;
    }

    :deep(.ant-image-img) {
      width: 36px !important;
      height: 36px !important;
      max-height: 36px;
      object-fit: contain;
      vertical-align: top;
    }

    :deep(.ant-image-mask) {
      font-size: 12px;
    }
  }

  .mac-image-upload__card-empty {
    position: absolute;
    inset: 0;
    z-index: 0;
    display: flex;
    flex-direction: column;
    gap: 6px;
    align-items: center;
    justify-content: center;
    padding: 12px;
    color: var(--mac-admin-muted, #64748b);
    text-align: center;
    box-sizing: border-box;
  }

  .mac-image-upload__card-icon {
    font-size: 28px;
    color: var(--mac-admin-faint, #94a3b8);
  }

  .mac-image-upload__card-plus {
    font-size: 22px;
    color: var(--mac-admin-brand-deep, #2db87d);
  }

  .mac-image-upload__card-hint {
    font-size: 12px;
    line-height: 1.4;
  }

  .mac-image-upload__card-mask {
    position: absolute;
    inset: 0;
    z-index: 2;
    display: flex;
    align-items: center;
    justify-content: center;
    background: rgba(255, 255, 255, 0.72);
  }

  .mac-image-upload__fallback-tag {
    position: absolute;
    top: 8px;
    left: 8px;
    z-index: 3;
    max-width: calc(100% - 16px);
    padding: 2px 8px;
    font-size: 11px;
    line-height: 1.35;
    color: var(--mac-admin-muted, #64748b);
    background: rgba(255, 255, 255, 0.92);
    border: 1px solid var(--mac-admin-line, #e8edf3);
    border-radius: 6px;
    pointer-events: none;
  }

  .mac-image-upload__card-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    min-height: 32px;
    align-items: center;
    justify-content: center;
    width: 100%;
  }

  .mac-image-upload__card-actions.is-dormant {
    visibility: hidden;
    pointer-events: none;
  }
</style>
