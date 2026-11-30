<template>
  <div class="mac-site-image" data-testid="site-image-manager">
    <div
      v-for="f in fields"
      :key="f.key"
      class="mac-site-image__item"
      :class="`mac-site-image__item--${f.key}`"
      :data-testid="`site-image-cell-${f.key}`"
    >
      <div class="mac-site-image__head">
        <p class="mac-site-image__label">{{ $t(f.label) }}</p>
        <p class="mac-sys-form__tip mac-site-image__tip">
          {{ f.tip ? $t(f.tip) : '\u00a0' }}
        </p>
      </div>
      <div class="mac-site-image__body">
        <MacImageUpload
          layout="card"
          :card-preset="f.preset"
          :model-value="values[f.key]"
          upload-type="image"
          :disabled="saving !== '' && saving !== f.key"
          :data-testid="`site-image-upload-${f.key}`"
          :commit-upload="(annex) => commitUpload(f.key, annex)"
          :commit-clear="() => commitClear(f.key)"
          @update:model-value="(v) => (values[f.key] = v)"
        />
      </div>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import { reactive, ref, watchEffect } from 'vue'
  import { message } from 'ant-design-vue'
  import { get } from 'lodash-es'
  import { useI18n } from '@/hooks/useI18n'
  import MacImageUpload from '@/components/mac/MacImageUpload.vue'
  import { resolveUploadPreviewUrl, type Annex } from '@/api/upload'
  import { clearSiteImage, setSiteImage, SITE_IMAGE_FIELDS, type SiteImageField } from '@/api/siteImage'

  const props = defineProps<{ config: Record<string, unknown> }>()

  const emit = defineEmits<{ 'site-image-changed': [] }>()

  const { t } = useI18n()

  const fields = SITE_IMAGE_FIELDS.map((key) => ({
    key,
    preset:
      key === 'site_logo'
        ? ('logo' as const)
        : key === 'site_waplogo'
          ? ('square' as const)
          : ('portrait' as const),
    label:
      key === 'site_logo'
        ? 'components.configFields.defaultLogo'
        : key === 'site_waplogo'
          ? 'components.configFields.siteSiteWaplogo'
          : 'components.configFields.siteSiteAppLaunchImage',
    tip:
      key === 'site_logo'
        ? 'components.configFields.siteLogoUploadTip'
        : key === 'site_waplogo'
          ? 'components.configFields.siteSiteWaplogoTip'
          : 'components.configFields.siteSiteAppLaunchImageTip',
  }))

  const values = reactive<Record<string, string>>({
    site_logo: '',
    site_waplogo: '',
    site_app_launch_image: '',
  })
  const saving = ref<SiteImageField | ''>('')

  function syncFromConfig() {
    for (const f of SITE_IMAGE_FIELDS) {
      values[f] = String(get(props.config, `site.${f}`) ?? '')
    }
  }

  watchEffect(syncFromConfig)

  async function commitUpload(field: SiteImageField, annex: Annex): Promise<string> {
    saving.value = field
    try {
      const url = await setSiteImage(field, annex.id)
      message.success(t('components.configFields.saveSuccess'))
      emit('site-image-changed')
      return url || resolveUploadPreviewUrl(annex.path)
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
      throw e
    } finally {
      saving.value = ''
    }
  }

  async function commitClear(field: SiteImageField) {
    saving.value = field
    try {
      await clearSiteImage(field)
      message.success(t('components.configFields.saveSuccess'))
      emit('site-image-changed')
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
      throw e
    } finally {
      saving.value = ''
    }
  }
</script>

<style lang="less" scoped>
  @import '@/styles/system-config-form.less';

  .mac-site-image {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 20px 24px;
    align-items: start;
    width: 100%;
  }

  .mac-site-image__item {
    display: flex;
    flex-direction: column;
    align-items: center;
    min-width: 0;
    text-align: center;
  }

  .mac-site-image__head {
    flex: 0 0 auto;
    width: 100%;
    min-height: 72px;
    margin-bottom: 12px;
  }

  .mac-site-image__label {
    margin: 0 0 4px;
    color: var(--mac-admin-ink, #1a2233);
    font-size: 13px;
    font-weight: 500;
    line-height: 20px;
  }

  .mac-site-image__tip {
    margin: 0;
    min-height: 40px;
    line-height: 1.55;
    text-align: center;
  }

  .mac-site-image__body {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: flex-start;
    width: 100%;
  }

  /* 预览区固定高度，三种比例卡片在同一水平中线对齐 */
  .mac-site-image__body :deep(.mac-image-upload--card) {
    display: grid;
    grid-template-rows: 200px auto;
    gap: 10px;
    justify-items: center;
    width: 100%;
    max-width: 100%;
  }

  .mac-site-image__body :deep(.mac-image-upload__card) {
    align-self: center;
    justify-self: center;
  }

  .mac-site-image__body :deep(.mac-image-upload__card-actions) {
    justify-content: center;
    width: 100%;
  }

  .mac-site-image__item--site_logo :deep(.mac-image-upload__card--logo) {
    width: min(100%, 240px);
    max-width: 240px;
    min-height: 80px;
    aspect-ratio: 3 / 1;
  }

  .mac-site-image__item--site_waplogo :deep(.mac-image-upload__card--square) {
    width: 120px;
    height: 120px;
    aspect-ratio: auto;
  }

  .mac-site-image__item--site_app_launch_image :deep(.mac-image-upload__card--portrait) {
    width: 108px;
    height: 192px;
    aspect-ratio: auto;
  }

  @media (max-width: 768px) {
    .mac-site-image {
      grid-template-columns: 1fr;
      gap: 28px;
    }

    .mac-site-image__item {
      align-items: stretch;
      text-align: left;
    }

    .mac-site-image__head {
      min-height: 0;
    }

    .mac-site-image__tip {
      min-height: 0;
      text-align: left;
    }

    .mac-site-image__body :deep(.mac-image-upload--card) {
      justify-items: start;
    }

    .mac-site-image__body :deep(.mac-image-upload__card-actions) {
      justify-content: flex-start;
    }

    .mac-site-image__item--site_logo :deep(.mac-image-upload__card--logo) {
      width: 100%;
      max-width: 320px;
    }
  }
</style>
