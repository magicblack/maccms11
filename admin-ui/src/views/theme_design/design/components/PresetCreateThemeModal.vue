<template>
  <a-modal
    :open="open"
    :title="$t('views.theme_design.design.presetNextModal.createSection')"
    :confirm-loading="busy"
    :ok-text="$t('views.theme_design.design.presetNextModal.wizardGenerate')"
    :cancel-text="$t('views.common.cancel')"
    :width="480"
    :mask-closable="false"
    destroy-on-close
    class="td-preset-layer"
    @ok="submit"
    @cancel="emit('cancel')"
  >
    <div class="td-preset-modal td-create-theme-modal">
      <p class="td-preset-modal__lead">{{ $t('views.theme_design.design.presetNextModal.createIntro') }}</p>
      <div class="td-create-field">
        <label>{{ $t('views.theme_design.design.components.overviewAiCard.themeName') }}</label>
        <a-input v-model:value="name" :placeholder="$t('views.theme_design.design.components.overviewAiCard.kd7b63f')" />
      </div>
      <div class="td-create-field">
        <label>{{ $t('views.theme_design.design.components.overviewAiCard.directoryName') }}</label>
        <a-input v-model:value="dir" :placeholder="$t('views.theme_design.design.components.overviewAiCard.ka5982b')" />
      </div>
      <p class="td-create-help">{{ $t('views.theme_design.design.components.overviewAiCard.k5290f2') }}</p>
    </div>
  </a-modal>
</template>

<script lang="ts" setup>
  import { ref, watch } from 'vue'
  import { message } from 'ant-design-vue'
  import { useI18n } from '@/hooks/useI18n'

  const props = defineProps<{
    open: boolean
    presetId: string
    busy?: boolean
  }>()

  const emit = defineEmits<{
    cancel: []
    submit: [payload: { new_name: string; new_dir: string }]
  }>()

  const { t } = useI18n()
  const name = ref('')
  const dir = ref('')

  watch(
    () => props.open,
    (v) => {
      if (!v) return
      name.value = ''
      const slug = String(props.presetId || 'preset-clean').replace(/^preset-/, 'site-')
      dir.value = slug
    },
  )

  function submit() {
    const newName = name.value.trim()
    const newDir = dir.value.trim().toLowerCase()
    if (!newName) {
      message.warning(t('views.theme_design.design.presetNextModal.needName'))
      return
    }
    if (!/^[a-z][a-z0-9_-]{1,31}$/.test(newDir)) {
      message.warning(t('views.theme_design.design.presetNextModal.badDir'))
      return
    }
    emit('submit', { new_name: newName, new_dir: newDir })
  }
</script>
