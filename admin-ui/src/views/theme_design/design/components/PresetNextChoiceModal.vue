<template>
  <a-modal
    :open="open"
    :title="title"
    :footer="null"
    :width="680"
    :mask-closable="false"
    destroy-on-close
    class="td-preset-layer"
    @cancel="emit('cancel')"
  >
    <div class="td-preset-modal">
      <p v-if="showLead" class="td-preset-modal__lead">{{ lead }}</p>
      <label v-if="showKeepOptions" class="td-preset-modal__check">
        <input v-model="keepHomepage" type="checkbox" />
        <span>{{ $t('views.theme_design.design.presetNextModal.keepHomepageDraft') }}</span>
      </label>
      <label v-if="showKeepOptions" class="td-preset-modal__check">
        <input v-model="keepChrome" type="checkbox" />
        <span>{{ $t('views.theme_design.design.presetNextModal.keepChrome') }}</span>
      </label>
      <div
        class="td-preset-modal__actions"
        :class="{ 'td-preset-modal__actions--triple': mode === 'next' && isPbTheme }"
        :style="mode === 'new_only' || !isPbTheme ? { gridTemplateColumns: '1fr' } : undefined"
      >
        <button
          v-if="mode !== 'new_only' && isPbTheme"
          type="button"
          class="td-preset-modal__btn is-primary"
          :disabled="busy"
          @click="emit('apply', keepHomepage)"
        >
          <b>{{ $t('views.theme_design.design.presetNextModal.applyCurrent') }}</b>
          <em>{{ $t('views.theme_design.design.presetNextModal.applyCurrentHint') }}</em>
        </button>
        <button type="button" class="td-preset-modal__btn is-secondary" :disabled="busy" @click="emit('create-new')">
          <b>{{ $t('views.theme_design.design.presetNextModal.createTheme') }}</b>
          <em>{{ $t('views.theme_design.design.presetNextModal.createThemeHint') }}</em>
        </button>
        <button
          v-if="mode !== 'new_only' && isPbTheme"
          type="button"
          class="td-preset-modal__btn is-warn"
          :disabled="busy"
          @click="emit('reset', keepChrome)"
        >
          <b>{{ $t('views.theme_design.design.presetNextModal.resetCurrent') }}</b>
          <em>{{ $t('views.theme_design.design.presetNextModal.resetCurrentHint') }}</em>
        </button>
      </div>
    </div>
  </a-modal>
</template>

<script lang="ts" setup>
  import { computed, ref, watch } from 'vue'
  import { useI18n } from '@/hooks/useI18n'

  const props = defineProps<{
    open: boolean
    mode: 'next' | 'new_only'
    pbTheme?: boolean
    busy?: boolean
  }>()

  const emit = defineEmits<{
    cancel: []
    apply: [keepHomepage: boolean]
    'create-new': []
    reset: [keepChrome: boolean]
  }>()

  const { t } = useI18n()
  const keepHomepage = ref(true)
  const keepChrome = ref(true)

  watch(
    () => props.open,
    (v) => {
      if (v) {
        keepHomepage.value = true
        keepChrome.value = true
      }
    },
  )

  const title = computed(() =>
    props.mode === 'new_only'
      ? t('views.theme_design.design.presetNextModal.createSection')
      : t('views.theme_design.design.presetNextModal.nextTitle'),
  )

  /** 仅当父组件传入 `pb_theme === true` 时展示 PB 沿用/重置与说明文案 */
  const isPbTheme = computed(() => props.pbTheme === true)
  const showKeepOptions = computed(() => props.mode !== 'new_only' && isPbTheme.value)
  const showLead = computed(() => props.mode === 'new_only' || isPbTheme.value)

  const lead = computed(() =>
    props.mode === 'new_only'
      ? t('views.theme_design.design.presetNextModal.createIntro')
      : t('views.theme_design.design.presetNextModal.applyOverwriteTip'),
  )
</script>
