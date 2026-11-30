import { lookupOrFallback } from '@/composables/lookupForbiddenNotice'
import { computed, onMounted, ref } from 'vue'
import { fetchVodConfigList } from '@/api/vodConfig'
import { useI18n } from '@/hooks/useI18n'

export type PlayConfigOption = { from: string; show: string }

function mapRows(list: { from: string; show: string; status?: number | string }[]): PlayConfigOption[] {
  return (list || [])
    .filter((row) => Number(row.status ?? 1) === 1)
    .map((row) => ({
      from: row.from,
      show: row.show || row.from,
    }))
}

export function useVodPlayConfigOptions(autoLoad = true) {
  const { t } = useI18n()
  /** 「默认」是前端合成项（后端不返回 from=no 的记录），取词放在 computed 里，切语言即时生效 */
  const defaultServer = computed<PlayConfigOption>(() => ({
    from: 'no',
    show: t('components.configFields.defaultPlayServer'),
  }))
  const players = ref<PlayConfigOption[]>([])
  const remoteServers = ref<PlayConfigOption[]>([])
  const servers = computed<PlayConfigOption[]>(() => [defaultServer.value, ...remoteServers.value])
  const downloaders = ref<PlayConfigOption[]>([])

  async function loadPlayConfigOptions() {
    const [playerRes, serverRes, downerRes] = await Promise.all([
      lookupOrFallback(fetchVodConfigList('vodplayer'), { list: [] }),
      lookupOrFallback(fetchVodConfigList('vodserver'), { list: [] }),
      lookupOrFallback(fetchVodConfigList('voddowner'), { list: [] }),
    ])
    const playerList = mapRows(playerRes.list || [])
    players.value = playerList.length ? playerList : [{ from: 'm3u8', show: 'm3u8' }]
    remoteServers.value = mapRows(serverRes.list || [])
    const downerList = mapRows(downerRes.list || [])
    downloaders.value = downerList.length ? downerList : [{ from: 'http', show: 'http' }]
  }

  if (autoLoad) {
    onMounted(loadPlayConfigOptions)
  }

  return { players, servers, downloaders, loadPlayConfigOptions }
}
