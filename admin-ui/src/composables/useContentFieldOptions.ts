import { noticeLookupForbidden } from '@/composables/lookupForbiddenNotice'
import { onMounted, ref } from 'vue'
import { fetchOptions, type OptionKey } from '@/api/options'

function toAutoOptions(values: string[]) {
  return values.map((value) => ({ value }))
}

export function useContentFieldOptions(kind: 'art' | 'actor', autoLoad = true) {
  const options = ref<{ value: string }[]>([])
  const optionKey: OptionKey = kind === 'art' ? 'art_class' : 'actor_area'

  async function loadOptions() {
    try {
      const values = await fetchOptions(optionKey)
      options.value = toAutoOptions(values)
    } catch (e) {
      noticeLookupForbidden(e)
      options.value = []
    }
  }

  if (autoLoad) {
    onMounted(loadOptions)
  }

  return { options, loadOptions }
}
