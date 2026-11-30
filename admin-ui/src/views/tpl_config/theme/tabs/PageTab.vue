<template>
  <SystemConfigFields
    group-layout="layui-field"
    :sections="sections"
    :fields="fields"
    :config="config"
    @update="(k, v) => emit('update', k, v)"
  />
</template>

<script lang="ts" setup>
  import { computed } from 'vue'
  import SystemConfigFields from '@/components/mac/SystemConfigFields.vue'
  import { tplThemeFields, tplThemeSections } from '../tplThemeFields'

  defineOptions({ name: 'TplThemePageTab' })

  defineProps<{ config: Record<string, unknown> }>()
  const emit = defineEmits<{ update: [key: string, value: unknown] }>()

  const fields = computed(() => tplThemeFields('page'))
  const sections = computed(() => tplThemeSections('page'))
</script>
