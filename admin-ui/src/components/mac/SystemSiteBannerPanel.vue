<template>
  <div class="mac-site-banner" :class="{ 'mac-site-banner--embedded': embedded }" data-testid="site-banner-manager">
    <div class="mac-site-banner__head">
      <span class="mac-site-banner__label">{{ $t('components.configFields.siteBannerManager') }}</span>
      <span class="mac-site-banner__count">
        {{ $t('views.system.config.siteBannerCount', { n: banners.length, max: SITE_BANNER_MAX }) }}
      </span>
    </div>

    <div class="mac-site-banner__grid" data-testid="site-banner-list">
      <MacImageUpload
        layout="tile"
        card-preset="banner"
        hide-path
        model-value=""
        upload-type="image"
        data-testid="site-banner-upload"
        :disabled="banners.length >= SITE_BANNER_MAX || saving"
        :commit-upload="commitBannerUpload"
      />
      <ImagePreviewGroup>
        <div v-for="(url, i) in banners" :key="url" class="mac-site-banner__item">
          <a-image
            root-class-name="mac-site-banner__preview"
            :src="url"
            :preview="true"
            width="100%"
            height="100%"
          />
          <a-button
            type="text"
            size="small"
            danger
            class="mac-site-banner__remove"
            :disabled="saving"
            :data-testid="`site-banner-remove-${i}`"
            :aria-label="$t('views.common.delete')"
            @click.stop="removeOne(url)"
          >
            <template #icon>
              <DeleteOutlined />
            </template>
          </a-button>
        </div>
      </ImagePreviewGroup>
    </div>

    <p v-if="!banners.length" class="mac-site-banner__hint" data-testid="site-banner-empty">
      {{ $t('views.system.config.siteBannerEmptyHint') }}
    </p>
  </div>
</template>

<script lang="ts" setup>
  import { computed, ref, watchEffect } from 'vue'
  import { DeleteOutlined } from '@ant-design/icons-vue'
  import { Image as AntImage, message } from 'ant-design-vue'
  import { get } from 'lodash-es'
  import { useI18n } from '@/hooks/useI18n'
  import MacImageUpload from '@/components/mac/MacImageUpload.vue'
  import type { Annex } from '@/api/upload'
  import { addSiteBanner, removeSiteBanner, SITE_BANNER_MAX } from '@/api/siteImage'

  const props = defineProps<{
    config: Record<string, unknown>
    /** 嵌入品牌素材统一面板时去掉额外外边距 */
    embedded?: boolean
  }>()

  const emit = defineEmits<{ 'site-image-changed': [] }>()

  const { t } = useI18n()

  const ImagePreviewGroup = AntImage.PreviewGroup

  const banners = computed<string[]>(() => {
    const raw = get(props.config, 'site.site_banner')
    return Array.isArray(raw) ? raw.map(String) : []
  })

  const saving = ref(false)

  watchEffect(() => {
    void get(props.config, 'site.site_banner')
  })

  async function commitBannerUpload(annex: Annex): Promise<string> {
    if (banners.value.length >= SITE_BANNER_MAX) {
      message.warning(t('views.system.config.siteBannerFull', { max: SITE_BANNER_MAX }))
      throw new Error('banner_full')
    }
    saving.value = true
    try {
      await addSiteBanner(annex.id)
      message.success(t('components.configFields.saveSuccess'))
      emit('site-image-changed')
      return ''
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
      throw e
    } finally {
      saving.value = false
    }
  }

  async function removeOne(url: string) {
    saving.value = true
    try {
      await removeSiteBanner(url)
      message.success(t('components.configFields.saveSuccess'))
      emit('site-image-changed')
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }
</script>

<style lang="less" scoped>
  @import '@/styles/system-config-form.less';

  .mac-site-banner {
    margin-top: 12px;
    padding-top: 20px;
  }

  .mac-site-banner--embedded {
    margin-top: 0;
    padding-top: 24px;
    border-top: 1px solid var(--mac-admin-line, #e8edf3);
  }

  .mac-site-banner--embedded .mac-site-banner__grid {
    max-width: none;
  }

  .mac-site-banner__head {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    justify-content: space-between;
    gap: 8px;
    margin-bottom: 14px;
  }

  .mac-site-banner__label {
    color: var(--mac-admin-ink, #1a2233);
    font-size: 13px;
    font-weight: 500;
  }

  .mac-site-banner__count {
    font-size: 12px;
    color: var(--mac-admin-muted, #64748b);
  }

  @banner-cell-w: 128px;
  @banner-cell-h: 72px;

  .mac-site-banner__grid {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    gap: 14px;
    max-width: 720px;
  }

  .mac-site-banner__grid > :deep(.mac-image-upload--tile),
  .mac-site-banner__grid > .mac-site-banner__item {
    flex: 0 0 @banner-cell-w;
    width: @banner-cell-w;
    height: @banner-cell-h;
  }

  .mac-site-banner__grid > :deep(.mac-image-upload--tile) {
    max-width: @banner-cell-w;
  }

  .mac-site-banner__grid > :deep(.mac-image-upload__card.is-tile) {
    width: @banner-cell-w;
    height: @banner-cell-h;
    aspect-ratio: auto;
  }

  .mac-site-banner__item {
    position: relative;
    overflow: hidden;
    background: var(--mac-admin-surface-muted, #f6f8fa);
    border: 1px solid var(--mac-admin-line, #e8edf3);
    border-radius: 8px;

    /* rootClassName → 外层 .ant-image，必须铺满格子，遮罩才全盖 */
    :deep(.mac-site-banner__preview) {
      position: absolute;
      inset: 0;
      display: block !important;
      width: 100% !important;
      height: 100% !important;
      max-width: none;
      line-height: 0;
    }

    :deep(.mac-site-banner__preview .ant-image-img) {
      display: block;
      width: 100%;
      height: 100%;
      object-fit: cover;
      vertical-align: top;
    }

    :deep(.mac-site-banner__preview .ant-image-mask) {
      inset: 0;
      width: 100%;
      height: 100%;
      border-radius: 8px;
    }

    :deep(.mac-site-banner__preview .ant-image-mask-info) {
      font-size: 12px;
    }
  }

  .mac-site-banner__remove {
    position: absolute;
    top: 4px;
    right: 4px;
    z-index: 2;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 28px;
    height: 28px;
    min-width: 28px;
    padding: 0;
    border-radius: 6px;
    background: rgba(255, 255, 255, 0.92);
    box-shadow: 0 2px 8px rgba(15, 23, 42, 0.12);

    :deep(.anticon) {
      font-size: 14px;
    }
  }

  .mac-site-banner__hint {
    margin: 10px 0 0;
    font-size: 12px;
    line-height: 1.5;
    color: var(--mac-admin-muted, #64748b);
  }
</style>
