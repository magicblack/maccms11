<template>
  <header class="td-pb-header">
    <div class="td-pb-header-left">
      <button type="button" class="td-pb-back" @click="emit('back')">← {{ $t('views.theme_design.pageBuilder.pbStudioHeader.back') }}</button>
      <span class="td-pb-title">{{ title }}</span>
      <PbPagePicker v-if="pageGroups" :route="route" :groups="pageGroups" @change="emit('route-change', $event)" />
      <span v-else-if="routeLabel" class="td-pb-route-label">{{ routeLabel }}</span>
      <span v-if="showMemberMock" class="td-pb-member-mock">
        <span class="td-pb-member-mock__label">{{ $t('views.theme_design.pageBuilder.pbStudioHeader.memberMock') }}</span>
        <select class="td-pb-member-mock__select" :value="memberMock" @change="onMemberMockChange">
          <option value="guest">{{ $t('views.theme_design.pageBuilder.pbStudioHeader.memberMockGuest') }}</option>
          <option value="member">{{ $t('views.theme_design.pageBuilder.pbStudioHeader.memberMockMember') }}</option>
          <option value="vip">{{ $t('views.theme_design.pageBuilder.pbStudioHeader.memberMockVip') }}</option>
        </select>
      </span>
      <span class="td-pb-theme">{{ theme }}</span>
    </div>
    <div class="td-pb-header-center">
      <button type="button" class="td-pb-btn" disabled :title="$t('views.theme_design.pageBuilder.pbStudioHeader.kf2a6a0')">
        <span class="td-pb-ico">↑</span>
      </button>
      <button type="button" class="td-pb-btn" disabled :title="$t('views.theme_design.pageBuilder.pbStudioHeader.kf2a6a0')">
        <span class="td-pb-ico">↓</span>
      </button>
      <span class="td-pb-divider" />
      <button
        type="button"
        class="td-pb-btn td-pb-view"
        :class="{ active: viewport === 'desktop' }"
        :title="$t('views.theme_design.pageBuilder.pbStudioHeader.kc6ce01')"
        @click="viewport = 'desktop'"
      >
        PC
      </button>
      <button
        type="button"
        class="td-pb-btn td-pb-view"
        :class="{ active: viewport === 'mobile' }"
        :title="$t('views.theme_design.pageBuilder.pbStudioHeader.mobileWidth')"
        @click="viewport = 'mobile'"
      >
        {{ $t('views.theme_design.pageBuilder.pbStudioHeader.move') }}
      </button>
    </div>
    <div class="td-pb-header-right">
      <button type="button" class="td-pb-btn" :disabled="initting" @click="emit('init-page')">
        {{ $t('views.theme_design.pageBuilder.pbStudioHeader.initPage') }}
      </button>
      <button type="button" class="td-pb-btn" :disabled="refreshing" @click="emit('refresh')">
        {{ $t('views.theme_design.pageBuilder.pbStudioHeader.k367409') }}
      </button>
      <button type="button" class="td-pb-btn td-pb-btn-primary" :disabled="saving" @click="emit('save')">
        {{ saving ? $t('views.theme_design.pageBuilder.pbStudioHeader.saving') : $t('views.common.save') }}
      </button>
    </div>
  </header>
</template>

<script lang="ts" setup>
  import { ref, watch } from 'vue'
  import PbPagePicker, { type PbPagePickerGroups } from './PbPagePicker.vue'

  defineOptions({ name: 'PbStudioHeader' })

  defineProps<{
    title: string
    theme: string
    route: string
    routeLabel?: string
    pageGroups?: PbPagePickerGroups
    saving?: boolean
    refreshing?: boolean
    initting?: boolean
    showMemberMock?: boolean
    memberMock?: string
  }>()

  const emit = defineEmits<{
    back: []
    save: []
    refresh: []
    'init-page': []
    viewport: [mode: 'desktop' | 'mobile']
    'route-change': [route: string]
    'member-mock-change': [mode: string]
  }>()

  const viewport = ref<'desktop' | 'mobile'>('desktop')

  watch(viewport, (v) => emit('viewport', v))

  function onMemberMockChange(e: Event) {
    const v = (e.target as HTMLSelectElement).value
    emit('member-mock-change', v)
  }
</script>
