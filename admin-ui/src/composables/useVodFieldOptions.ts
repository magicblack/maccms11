import { lookupOrFallback } from '@/composables/lookupForbiddenNotice'
import { onMounted, ref } from 'vue'
import { fetchOptions, type OptionKey } from '@/api/options'
import { fetchTagNameOptions } from '@/api/tag'

function toAutoOptions(values: string[]) {
  return values.map((value) => ({ value }))
}

export function useVodFieldOptions(autoLoad = true) {
  const areaOptions = ref<{ value: string }[]>([])
  const langOptions = ref<{ value: string }[]>([])
  const yearOptions = ref<{ value: string }[]>([])
  const classOptions = ref<{ value: string }[]>([])
  const tagOptions = ref<{ value: string }[]>([])

  async function loadFieldOptions() {
    const keys: OptionKey[] = ['vod_area', 'vod_lang', 'vod_year', 'vod_class', 'vod_state', 'vod_version']
    const results = await Promise.all(keys.map((key) => lookupOrFallback(fetchOptions(key), [] as string[])))
    areaOptions.value = toAutoOptions(results[0] || [])
    langOptions.value = toAutoOptions(results[1] || [])
    yearOptions.value = toAutoOptions(results[2] || [])
    classOptions.value = toAutoOptions(results[3] || [])
    tagOptions.value = await fetchTagNameOptions()
  }

  if (autoLoad) {
    onMounted(loadFieldOptions)
  }

  return { areaOptions, langOptions, yearOptions, classOptions, tagOptions, loadFieldOptions }
}
