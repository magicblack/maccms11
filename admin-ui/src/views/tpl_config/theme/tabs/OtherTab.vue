<template>
  <ThemeColorPanel :config="config" @update="(k, v) => emit('update', k, v)" />
  <SystemConfigFields
    group-layout="layui-field"
    :sections="titleSections"
    :fields="titleFields"
    :config="config"
    @update="(k, v) => emit('update', k, v)"
  />
</template>

<script lang="ts" setup>
  import { computed } from 'vue'
  import SystemConfigFields from '@/components/mac/SystemConfigFields.vue'
  import ThemeColorPanel from '../ThemeColorPanel.vue'
  import { tplThemeFields, tplThemeSections } from '../tplThemeFields'

  defineOptions({ name: 'TplThemeOtherTab' })

  defineProps<{ config: Record<string, unknown> }>()
  const emit = defineEmits<{ update: [key: string, value: unknown] }>()

  const titleFields = computed(() =>
    tplThemeFields('other').filter((f) => f.key === 'gbook.title' || f.key === 'user.title'),
  )
  const titleSections = computed(() =>
    tplThemeSections('other').filter((s) => s.id === 'pageTitles'),
  )
</script>
