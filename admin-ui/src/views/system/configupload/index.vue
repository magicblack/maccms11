<template>
  <MacPageShell
    :loading="loading"
    :saving="saving"
    wide
    v-model:primary-tab="activeTab"
    :primary-tabs="primaryTabs"
    @save="save"
    @reset="load"
  >
    <template v-if="activeTab === 'up_upload'">
      <div data-testid="configupload-upload-sections">
        <a-alert
          v-if="IMAGE_HOST_MODES.includes(String(uploadForm.mode ?? ''))"
          type="warning"
          show-icon
          class="mac-configupload-play__tip"
          data-testid="configupload-imagehost-tip"
          :message="$t('views.system.configupload.imageHostTip')"
        />
        <SystemConfigFields
          group-layout="layui-field"
          :sections="uploadSections"
          :fields="v11UploadFields"
          :config="uploadForm"
          @update="setUploadVal"
        />
        <div class="mac-sys-form__section-title" data-testid="configupload-image-sections">{{ $t('views.system.configupload.sections.imageProcess') }}</div>
        <SystemConfigFields :fields="imageFields" :config="imageForm" @update="setImageVal" />
        <!-- ：图片水印（watermark.mode=image）上传水印图，存台账 id 到 watermark.image_annex_id -->
        <div v-if="imageForm.watermark.mode === 'image'" class="mac-configupload__wm-image" data-testid="watermark-image">
          <div class="mac-configupload__wm-image-label">{{ $t('components.configFields.watermarkImage') }}</div>
          <MacImageUpload
            v-model="watermarkImagePath"
            read-only-path
            :path-allow-clear="false"
            :commit-upload="commitWatermarkImage"
            data-testid="watermark-image-upload"
          />
          <div class="mac-configupload__wm-image-tip">{{ $t('components.configFields.watermarkImageTip') }}</div>
        </div>
      </div>
    </template>

    <template v-else>
      <div data-testid="configupload-play-form">
        <a-alert
          type="info"
          show-icon
          class="mac-configupload-play__tip"
          data-testid="configupload-play-tip"
          :message="$t('views.system.configupload.playTip')"
        />
        <SystemConfigFields
          group-layout="layui-field"
          :sections="playSections"
          :fields="playFields"
          :config="playForm"
          @update="setPlayVal"
        />
      </div>
    </template>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref, watch } from 'vue'
  import { set } from 'lodash-es'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import SystemConfigFields from '@/components/mac/SystemConfigFields.vue'
  import MacImageUpload from '@/components/mac/MacImageUpload.vue'
  import type { Annex } from '@/api/upload'
  import { fetchAnnexDetail } from '@/api/annex'
  import {
    PLAY_FIELDS,
    UPLOAD_V10_FIELDS,
    type ConfigField,
    type ConfigSectionDef,
  } from '@/composables/useConfigFieldHelpers'
  import {
    fetchAdminConfigScope,
    linesToList,
    listToLines,
    saveAdminConfigScope,
    type V11PlayConfig,
    type V11UploadConfig,
    type V11WatermarkConfig,
  } from '@/api/adminScopedConfig'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'SystemConfiguploadPage' })

  const primaryTabs = computed(() => [
    { id: 'up_upload', label: t('views.system.configupload.attachmentParamConfig') },
    { id: 'up_play', label: t('views.system.configupload.k8b215d') },
  ])

  const activeTab = ref('up_upload')
  const playFields = PLAY_FIELDS
  const loading = ref(false)
  const saving = ref(false)

  const uploadForm = reactive<Record<string, unknown>>({})
  const uploadLoaded = ref<Record<string, unknown>>({})

  /** 缩略图 / 外链图代理 / 协议（`upload`）与文字水印（`watermark`）， */
  const imageFields = UPLOAD_V10_FIELDS
  const IMAGE_UPLOAD_KEYS = ['thumb', 'thumb_size', 'thumb_type', 'img_key', 'img_api', 'protocol'] as const
  const WATERMARK_KEYS = ['enabled', 'mode', 'image_annex_id', 'location', 'content', 'size', 'color'] as const
  const IMAGE_BOOL_KEYS = ['thumb', 'enabled']
  const IMAGE_INT_KEYS = ['thumb_type', 'location', 'size', 'image_annex_id']

  /** 图片水印预览用的台账 path（由 `image_annex_id` 现查）；上传新图后改 `image_annex_id`，保存时随水印一起提交 */
  const watermarkImagePath = ref('')

  async function commitWatermarkImage(annex: Annex): Promise<string> {
    imageForm.watermark.image_annex_id = String(annex.id)
    return annex.path
  }

  async function loadWatermarkImage(id: string) {
    watermarkImagePath.value = ''
    if (!id || id === '0') return
    try {
      watermarkImagePath.value = (await fetchAnnexDetail(id)).path
    } catch {
      watermarkImagePath.value = ''
    }
  }
  const imageForm = reactive<Record<string, Record<string, string>>>({ upload: {}, watermark: {} })
  const imageLoaded = ref<Record<string, Record<string, string>>>({ upload: {}, watermark: {} })

  function toStr(v: unknown): string {
    return typeof v === 'boolean' ? (v ? '1' : '0') : v === null || v === undefined ? '' : String(v)
  }

  function setImageVal(key: string, value: unknown) {
    set(imageForm, key, toStr(value))
  }

  function imagePatch(scope: 'upload' | 'watermark', keys: readonly string[]): Record<string, unknown> {
    const patch: Record<string, unknown> = {}
    for (const k of keys) {
      const v = imageForm[scope][k] ?? ''
      if (v === (imageLoaded.value[scope][k] ?? '')) continue
      patch[k] = IMAGE_BOOL_KEYS.includes(k) ? v === '1' : IMAGE_INT_KEYS.includes(k) ? Number(v) : v
    }
    return patch
  }

  const playForm = reactive<Record<string, unknown>>({ play: {} })
  const playLoaded = ref<Record<string, unknown>>({ play: {} })

  const PLAY_BOOL_KEYS = ['autofull', 'showtop', 'showlist', 'flag'] as const
  const PLAY_STRING_KEYS = [
    'width',
    'height',
    'widthmob',
    'heightmob',
    'widthpop',
    'heightpop',
    'prestrain',
    'buffer',
    'parse',
    'colors',
  ] as const

  /** ：v10 `upload.mode` 取值（`local`/`remote` 之外是上传驱动，`admin/view_new/system/configupload.html`） */
  const UPLOAD_MODES = [
    ['local', 'modeLocal'],
    ['remote', 'modeRemote'],
    ['ftp', 'modeFtp'],
    ['qiniu', 'modeQiniu'],
    ['upyun', 'modeUpyun'],
    ['s3', 'modeS3'],
    ['weibo', 'modeWeibo'],
    ['uomg', 'modeUomg'],
    ['alibaba', 'modeAlibaba'],
  ] as const

  /**
   * 各上传驱动的字段（v10 `admin/view_new/extend/upload/<驱动>.html`），只在选中该驱动时显示：ftp、qiniu、upyun、
   * s3、weibo / uomg。
   * 键 = `api_<驱动>_<字段>`，文案 = `views.system.configupload.<驱动>.<字段>` 与 `<字段>Tip`；`secret` 读回是掩码，不改或留空都不提交；
   * `select` 的取值照 v10 下拉，选项文案 = `views.system.configupload.<驱动>.<字段>Options.<取值>`。
   */
  type DriverFieldKind = 'text' | 'int' | 'secret' | 'select'
  const DRIVER_FIELDS: Record<string, [string, DriverFieldKind, string[]?][]> = {
    ftp: [['host', 'text'], ['port', 'int'], ['user', 'text'], ['pwd', 'secret'], ['path', 'text'], ['url', 'text']],
    qiniu: [['bucket', 'text'], ['accesskey', 'text'], ['secretkey', 'secret'], ['url', 'text']],
    upyun: [['bucket', 'text'], ['username', 'text'], ['pwd', 'secret'], ['url', 'text']],
    s3: [
      ['bucket', 'text'],
      ['accesskey', 'text'],
      ['secretkey', 'secret'],
      ['region', 'text'],
      ['endpoint', 'text'],
      ['basepath', 'text'],
      ['domain', 'text'],
    ],
    weibo: [
      ['user', 'text'],
      ['pwd', 'secret'],
      ['size', 'select', ['large', 'bmiddle', 'small', 'mw2048', 'mw1024', 'mw690', 'orj480', 'orj360', 'thumb150', 'square']],
      ['cookie', 'secret'],
    ],
    uomg: [
      ['openid', 'text'],
      ['key', 'secret'],
      ['type', 'select', ['ali', 'baidu', 'sina', 'sogou', 'juejin', '360', 'jd']],
    ],
  }
  /** ：第三方公共图床，选中时提示可用性不受本站控制 */
  const IMAGE_HOST_MODES = ['weibo', 'uomg', 'alibaba']
  const DRIVER_KEYS = Object.entries(DRIVER_FIELDS).flatMap(([driver, fields]) =>
    fields.map(([field, kind, options]) => ({ driver, field, kind, options, key: `api_${driver}_${field}` })),
  )
  const SECRET_MASK = '********'

  /** 与主题配置 / 会员互动同款 fieldset 分块；`remoteurl` 只在远程访问时、`keep_local` 只在驱动模式下显示（同 v10，见 v11UploadFields） */
  const uploadSections = computed<ConfigSectionDef[]>(() => [
    {
      id: 'storage',
      label: 'views.system.configupload.sections.storage',
      keys: ['mode', 'remoteurl', 'keep_local', ...DRIVER_KEYS.map((d) => d.key)],
    },
    {
      id: 'image',
      label: 'views.system.configupload.sections.image',
      keys: ['image_extsText', 'image_max_size', 'image_quality'],
    },
    {
      id: 'video_cover',
      label: 'views.system.configupload.sections.videoCover',
      keys: ['video_cover_extsText', 'video_cover_max_size'],
    },
    {
      id: 'subtitle',
      label: 'views.system.configupload.sections.subtitle',
      keys: ['subtitle_extsText', 'subtitle_max_size'],
    },
    {
      id: 'attachment',
      label: 'views.system.configupload.sections.attachment',
      keys: ['attachment_extsText', 'attachment_max_size'],
    },
    {
      id: 'media',
      label: 'views.system.configupload.sections.media',
      keys: ['media_extsText', 'media_max_size'],
    },
    {
      id: 'presign',
      label: 'views.system.configupload.sections.presign',
      keys: ['presign_enabled', 'presign_max_size'],
    },
    {
      id: 'cleanup',
      label: 'views.system.configupload.sections.cleanup',
      keys: ['retain_days'],
    },
  ])

  const playSections = computed<ConfigSectionDef[]>(() => [
    {
      id: 'size',
      label: 'views.system.configupload.sections.playSize',
      keys: [
        'play.width',
        'play.height',
        'play.widthmob',
        'play.heightmob',
        'play.widthpop',
        'play.heightpop',
      ],
    },
    {
      id: 'preload',
      label: 'views.system.configupload.sections.playPreload',
      keys: ['play.second', 'play.prestrain', 'play.buffer', 'play.parse'],
    },
    {
      id: 'ui',
      label: 'views.system.configupload.sections.playUi',
      keys: ['play.autofull', 'play.showtop', 'play.showlist', 'play.flag'],
    },
    {
      id: 'colors',
      label: 'views.system.configupload.sections.playColors',
      keys: ['play.colors'],
    },
  ])

  /** 不在当前模式下生效的字段不渲染（SystemConfigFields 会把 sections 之外的字段归进「其余」组，所以在字段层过滤） */
  const v11UploadFields = computed<ConfigField[]>(() => {
    const mode = String(uploadForm.mode ?? 'local')
    const isDriver = mode !== 'local' && mode !== 'remote'
    return allUploadFields.value.filter(
      (f) =>
        (f.key !== 'remoteurl' || mode === 'remote') &&
        (f.key !== 'keep_local' || isDriver) &&
        DRIVER_KEYS.every((d) => d.key !== f.key || d.driver === mode),
    )
  })

  const allUploadFields = computed<ConfigField[]>(() => [
    {
      key: 'mode',
      name: 'mode',
      testid: 'upload-mode',
      label: t('views.system.configupload.storageMode'),
      type: 'select',
      options: UPLOAD_MODES.map(([value, label]) => ({ value, label: t(`views.system.configupload.${label}`) })),
      tip: t('views.system.configupload.storageModeTip'),
    },
    {
      key: 'remoteurl',
      name: 'remoteurl',
      testid: 'upload-remoteurl',
      label: t('views.system.configupload.remoteurl'),
      type: 'text',
      tip: t('views.system.configupload.remoteurlTip'),
    },
    {
      key: 'keep_local',
      name: 'keep_local',
      testid: 'upload-keep-local',
      label: t('views.system.configupload.keepLocal'),
      type: 'radio',
      options: [
        { label: t('views.common.close'), value: '0' },
        { label: t('views.common.open'), value: '1' },
      ],
      tip: t('views.system.configupload.keepLocalTip'),
    },
    ...DRIVER_KEYS.map(
      (d): ConfigField => ({
        key: d.key,
        name: d.key,
        testid: `upload-${d.key.replace(/_/g, '-')}`,
        label: t(`views.system.configupload.${d.driver}.${d.field}`),
        type: d.kind === 'select' ? 'select' : 'text',
        ...(d.options
          ? {
              options: d.options.map((value) => ({
                value,
                label: t(`views.system.configupload.${d.driver}.${d.field}Options.${value}`),
              })),
            }
          : {}),
        secret: d.kind === 'secret',
        tip: t(`views.system.configupload.${d.driver}.${d.field}Tip`),
      }),
    ),
    {
      key: 'image_extsText',
      name: 'image_exts',
      testid: 'upload-image-exts',
      label: t('views.system.configupload.imageExts'),
      type: 'textarea',
      rows: 2,
      tip: t('views.system.configupload.extsTip'),
    },
    {
      key: 'image_max_size',
      name: 'image_max_size',
      testid: 'upload-image-max-size',
      label: t('views.system.configupload.imageMaxSize'),
      type: 'text',
      tip: t('views.system.configupload.bytesTip'),
    },
    {
      key: 'video_cover_extsText',
      name: 'video_cover_exts',
      testid: 'upload-video-cover-exts',
      label: t('views.system.configupload.videoCoverExts'),
      type: 'textarea',
      rows: 2,
    },
    {
      key: 'video_cover_max_size',
      name: 'video_cover_max_size',
      testid: 'upload-video-cover-max-size',
      label: t('views.system.configupload.videoCoverMaxSize'),
      type: 'text',
    },
    {
      key: 'subtitle_extsText',
      name: 'subtitle_exts',
      testid: 'upload-subtitle-exts',
      label: t('views.system.configupload.subtitleExts'),
      type: 'textarea',
      rows: 2,
    },
    {
      key: 'subtitle_max_size',
      name: 'subtitle_max_size',
      testid: 'upload-subtitle-max-size',
      label: t('views.system.configupload.subtitleMaxSize'),
      type: 'text',
    },
    {
      key: 'attachment_extsText',
      name: 'attachment_exts',
      testid: 'upload-attachment-exts',
      label: t('views.system.configupload.attachmentExts'),
      type: 'textarea',
      rows: 2,
    },
    {
      key: 'attachment_max_size',
      name: 'attachment_max_size',
      testid: 'upload-attachment-max-size',
      label: t('views.system.configupload.attachmentMaxSize'),
      type: 'text',
    },
    {
      key: 'media_extsText',
      name: 'media_exts',
      testid: 'upload-media-exts',
      label: t('views.system.configupload.mediaExts'),
      type: 'textarea',
      rows: 2,
      tip: t('views.system.configupload.mediaExtsTip'),
    },
    {
      key: 'media_max_size',
      name: 'media_max_size',
      testid: 'upload-media-max-size',
      label: t('views.system.configupload.mediaMaxSize'),
      type: 'text',
    },
    {
      key: 'presign_enabled',
      name: 'presign_enabled',
      testid: 'upload-presign-enabled',
      label: t('views.system.configupload.presignEnabled'),
      type: 'radio',
      options: [
        { label: t('views.common.close'), value: '0' },
        { label: t('views.common.open'), value: '1' },
      ],
    },
    {
      key: 'presign_max_size',
      name: 'presign_max_size',
      testid: 'upload-presign-max-size',
      label: t('views.system.configupload.presignMaxSize'),
      type: 'text',
    },
    {
      key: 'retain_days',
      name: 'retain_days',
      testid: 'upload-retain-days',
      label: t('views.system.configupload.retainDays'),
      type: 'text',
      tip: t('views.system.configupload.retainDaysTip'),
    },
    {
      key: 'image_quality',
      name: 'image_quality',
      testid: 'upload-image-quality',
      label: t('views.system.configupload.imageQuality'),
      type: 'text',
      tip: t('views.system.configupload.imageQualityTip'),
    },
  ])

  function setUploadVal(key: string, value: unknown) {
    uploadForm[key] = value
  }

  function setPlayVal(key: string, value: unknown) {
    set(playForm, key, value)
  }

  function uploadToUi(data: V11UploadConfig) {
    return {
      image_extsText: listToLines(data.image_exts),
      image_max_size: String(data.image_max_size),
      video_cover_extsText: listToLines(data.video_cover_exts),
      video_cover_max_size: String(data.video_cover_max_size),
      subtitle_extsText: listToLines(data.subtitle_exts),
      subtitle_max_size: String(data.subtitle_max_size),
      attachment_extsText: listToLines(data.attachment_exts),
      attachment_max_size: String(data.attachment_max_size),
      media_extsText: listToLines(data.media_exts),
      media_max_size: String(data.media_max_size),
      presign_enabled: data.presign_enabled ? '1' : '0',
      presign_max_size: String(data.presign_max_size),
      retain_days: String(data.retain_days),
      image_quality: String(data.image_quality),
      mode: String(data.mode ?? 'local'),
      remoteurl: String(data.remoteurl ?? ''),
      keep_local: data.keep_local ? '1' : '0',
      ...Object.fromEntries(DRIVER_KEYS.map((d) => [d.key, String((data as Record<string, unknown>)[d.key] ?? '')])),
    }
  }

  function uploadToPatch(current: Record<string, unknown>, baseline: Record<string, unknown>): Partial<V11UploadConfig> {
    const patch: Partial<V11UploadConfig> = {}
    type UploadListKey = 'image_exts' | 'video_cover_exts' | 'subtitle_exts' | 'attachment_exts' | 'media_exts'
    const listKeys: [string, UploadListKey][] = [
      ['image_extsText', 'image_exts'],
      ['video_cover_extsText', 'video_cover_exts'],
      ['subtitle_extsText', 'subtitle_exts'],
      ['attachment_extsText', 'attachment_exts'],
      ['media_extsText', 'media_exts'],
    ]
    for (const [uiKey, apiKey] of listKeys) {
      if (current[uiKey] !== baseline[uiKey]) patch[apiKey] = linesToList(String(current[uiKey] || ''))
    }
    if (current.presign_enabled !== baseline.presign_enabled) {
      patch.presign_enabled = String(current.presign_enabled) === '1'
    }
    if (current.keep_local !== baseline.keep_local) {
      patch.keep_local = String(current.keep_local) === '1'
    }
    for (const key of ['mode', 'remoteurl'] as const) {
      if (current[key] !== baseline[key]) patch[key] = String(current[key] ?? '')
    }
    const driverPatch = patch as Record<string, unknown>
    for (const d of DRIVER_KEYS) {
      const value = String(current[d.key] ?? '')
      if (value === String(baseline[d.key] ?? '')) continue
      // 密钥读回是掩码：没改或清空都视为不修改（只写不读）
      if (d.kind === 'secret' && (value === '' || value === SECRET_MASK)) continue
      driverPatch[d.key] = d.kind === 'int' ? Number(value) : value
    }
    for (const key of [
      'image_max_size',
      'video_cover_max_size',
      'subtitle_max_size',
      'attachment_max_size',
      'media_max_size',
      'presign_max_size',
      'retain_days',
      'image_quality',
    ] as const) {
      if (current[key] !== baseline[key]) patch[key] = Number(current[key])
    }
    return patch
  }

  function playToUi(data: V11PlayConfig): Record<string, unknown> {
    const play: Record<string, string> = {}
    for (const k of PLAY_STRING_KEYS) play[k] = String(data[k] ?? '')
    play.second = String(data.second ?? 0)
    for (const k of PLAY_BOOL_KEYS) play[k] = data[k] ? '1' : '0'
    return { play }
  }

  function playToPatch(current: Record<string, unknown>, baseline: Record<string, unknown>): Partial<V11PlayConfig> {
    const cur = (current.play || {}) as Record<string, string>
    const base = (baseline.play || {}) as Record<string, string>
    const patch: Partial<V11PlayConfig> = {}
    for (const k of PLAY_STRING_KEYS) {
      if (String(cur[k] ?? '') !== String(base[k] ?? '')) patch[k] = String(cur[k] ?? '')
    }
    if (String(cur.second ?? '') !== String(base.second ?? '')) patch.second = Number(cur.second || 0)
    for (const k of PLAY_BOOL_KEYS) {
      if (String(cur[k] ?? '') !== String(base[k] ?? '')) patch[k] = String(cur[k]) === '1'
    }
    return patch
  }

  async function loadUpload() {
    const [data, watermark] = await Promise.all([
      fetchAdminConfigScope<V11UploadConfig>('upload'),
      fetchAdminConfigScope<V11WatermarkConfig>('watermark'),
    ])
    Object.assign(uploadForm, uploadToUi(data))
    uploadLoaded.value = { ...uploadForm }
    const up: Record<string, string> = {}
    for (const k of IMAGE_UPLOAD_KEYS) up[k] = toStr(data[k])
    const wm: Record<string, string> = {}
    for (const k of WATERMARK_KEYS) wm[k] = toStr(watermark[k])
    imageForm.upload = { ...up }
    imageForm.watermark = { ...wm }
    imageLoaded.value = { upload: { ...up }, watermark: { ...wm } }
    await loadWatermarkImage(wm.image_annex_id ?? '')
  }

  async function loadPlay() {
    const data = await fetchAdminConfigScope<V11PlayConfig>('play')
    const ui = playToUi(data)
    Object.assign(playForm, ui)
    playLoaded.value = JSON.parse(JSON.stringify(ui))
  }

  async function load() {
    loading.value = true
    try {
      if (activeTab.value === 'up_upload') await loadUpload()
      else await loadPlay()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  async function save() {
    if (activeTab.value === 'up_play') {
      const patch = playToPatch(playForm, playLoaded.value)
      if (!Object.keys(patch).length) {
        message.info(t('views.system.configanalytics.noChange'))
        return
      }
      saving.value = true
      try {
        await saveAdminConfigScope('play', patch)
        message.success(t('components.configFields.saveSuccess'))
        await loadPlay()
      } catch (e) {
        message.error(e instanceof Error ? e.message : t('components.configFields.saveFailed'))
      } finally {
        saving.value = false
      }
      return
    }
    const patch = { ...uploadToPatch(uploadForm, uploadLoaded.value), ...imagePatch('upload', IMAGE_UPLOAD_KEYS) }
    const watermarkPatch = imagePatch('watermark', WATERMARK_KEYS)
    if (!Object.keys(patch).length && !Object.keys(watermarkPatch).length) {
      message.info(t('views.system.configanalytics.noChange'))
      return
    }
    saving.value = true
    try {
      if (Object.keys(patch).length) await saveAdminConfigScope('upload', patch)
      if (Object.keys(watermarkPatch).length) await saveAdminConfigScope('watermark', watermarkPatch)
      message.success(t('components.configFields.saveSuccess'))
      await loadUpload()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('components.configFields.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  onMounted(load)

  watch(activeTab, () => {
    load()
  })
</script>

<style lang="less" scoped>
  .mac-configupload__wm-image {
    margin: 4px 0 16px;
  }

  .mac-configupload__wm-image-label {
    margin-bottom: 6px;
    font-size: 13px;
    font-weight: 600;
  }

  .mac-configupload__wm-image-tip {
    margin-top: 4px;
    color: var(--mac-admin-muted, #8a94a6);
    font-size: 12px;
  }

  @import '@/styles/system-config-form.less';

  .mac-configupload-play__tip {
    margin-bottom: 16px;
  }

  .mac-sys-form__section-title {
    margin: 20px 0 12px;
    color: var(--mac-admin-ink, #1a2233);
    font-size: 14px;
    font-weight: 600;
  }
</style>
