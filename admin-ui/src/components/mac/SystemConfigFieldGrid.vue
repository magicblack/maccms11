<template>
  <div class="mac-sys-form__grid">
    <template v-for="field in fields" :key="field.key">
      <div v-if="isBlockField(field)" class="mac-sys-form__block">
        <p v-if="blockTitle(field)" class="mac-sys-form__subhead">{{ blockTitle(field) }}</p>
        <SystemTemplatePair
          v-if="field.type === 'template-pair' && field.templateKey && field.htmlDirKey"
          :disabled="field.disabled === true"
          :template-label="field.label"
          :template-key="field.templateKey"
          :html-dir-key="field.htmlDirKey"
          :config="config"
          :meta="meta"
          :tip="field.tip"
          @update="(k, v) => emit('update', k, v)"
        />
        <SystemPublishPermanentRow
          v-else-if="field.type === 'publish-permanent' && field.textKey && field.urlKey"
          :text-key="field.textKey"
          :url-key="field.urlKey"
          :config="config"
          :tip="field.tip"
          @update="(k, v) => emit('update', k, v)"
        />
        <SystemPublishGroupsEditor
          v-else-if="field.type === 'publish-groups'"
          :config-key="field.groupsKey || 'site.publish_groups_ui'"
          :config="config"
          :tip="field.tip"
          @update="(k, v) => emit('update', k, v)"
        />
        <SystemBrandPanel
          v-else-if="field.type === 'site-brand' || field.type === 'site-image'"
          :config="config"
          @site-image-changed="emit('reload')"
        />
        <SystemSiteBannerPanel
          v-else-if="field.type === 'site-banner'"
          :config="config"
          @site-image-changed="emit('reload')"
        />
        <PageCacheWarmPanel
          v-else-if="field.type === 'page-cache-warm'"
          :default-force-refresh="meta?.staticForceRefreshDefault === true"
        />
        <SystemInviteRewardPanel
          v-else-if="field.type === 'invite-reward'"
          :config="config"
          :tip="field.tip"
          @update="(k, v) => emit('update', k, v)"
        />
        <SystemWeixinKeywordsPanel
          v-else-if="field.type === 'weixin-keywords'"
          :config="config"
          :disabled="disabled"
          @update="(k, v) => emit('update', k, v)"
        />
        <PlayColorsEditor
          v-else-if="field.type === 'play-colors'"
          :config="config"
          :config-key="field.key"
          :label="field.label"
          :tip="field.tip"
          :disabled="disabled || field.disabled === true"
          @update="(k, v) => emit('update', k, v)"
        />
      </div>

      <div
        v-else
        class="mac-sys-form__field"
        :class="{
          'mac-sys-form__field--full': isFullWidthField(field),
          'mac-sys-form__field--new-row': field.newRow,
        }"
      >
        <FieldItem :field="field" :config="config" :meta="meta" @update="(k, v) => emit('update', k, v)" />
      </div>
    </template>
  </div>
</template>

<script lang="ts" setup>
  import SystemTemplatePair from '@/components/mac/SystemTemplatePair.vue'
  import SystemPublishPermanentRow from '@/components/mac/SystemPublishPermanentRow.vue'
  import SystemPublishGroupsEditor from '@/components/mac/SystemPublishGroupsEditor.vue'
  import SystemSiteBannerPanel from '@/components/mac/SystemSiteBannerPanel.vue'
  import SystemBrandPanel from '@/components/mac/SystemBrandPanel.vue'
  import SystemInviteRewardPanel from '@/components/mac/SystemInviteRewardPanel.vue'
  import SystemWeixinKeywordsPanel from '@/components/mac/SystemWeixinKeywordsPanel.vue'
  import PlayColorsEditor from '@/components/mac/PlayColorsEditor.vue'
  import PageCacheWarmPanel from '@/components/pageCacheWarm/PageCacheWarmPanel.vue'
  import FieldItem from '@/components/mac/SystemConfigFieldItem.vue'
  import type { ConfigField } from '@/composables/useConfigFieldHelpers'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'SystemConfigFieldGrid' })

  defineProps<{
    fields: ConfigField[]
    config: Record<string, unknown>
    meta?: Record<string, unknown>
    disabled?: boolean
  }>()

  const emit = defineEmits<{
    update: [key: string, value: unknown]
    reload: []
  }>()

  const { t } = useI18n()

  function isBlockField(field: ConfigField) {
    return (
      field.type === 'template-pair' ||
      field.type === 'publish-permanent' ||
      field.type === 'publish-groups' ||
      field.type === 'invite-reward' ||
      field.type === 'page-cache-warm' ||
      field.type === 'site-brand' ||
      field.type === 'site-image' ||
      field.type === 'site-banner' ||
      field.type === 'weixin-keywords' ||
      field.type === 'play-colors'
    )
  }

  function blockTitle(field: ConfigField) {
    if (field.type === 'invite-reward') return t(field.label)
    if (field.type === 'publish-groups' && field.label) return t(field.label)
    if (field.type === 'template-pair') return t(field.label)
    if (field.type === 'weixin-keywords' && field.label) return t(field.label)
    return ''
  }

  function isFullWidthField(field: ConfigField) {
    return field.type === 'textarea' || field.type === 'checkbox-group' || field.type === 'range'
  }
</script>
