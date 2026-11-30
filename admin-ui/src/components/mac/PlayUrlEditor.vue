<template>
  <div class="mac-play-url-editor" data-testid="play-url-editor">
    <div v-for="(row, idx) in rows" :key="idx" class="mac-play-url-editor__row">
      <a-card size="small" :title="`${resolvedTitlePrefix}${idx + 1}`">
        <template #extra>
          <a-space size="small">
            <a-button size="small" :disabled="idx === 0" @click="move(idx, -1)">{{ $t('components.panels.playUrlEditor.moveUp') }}</a-button>
            <a-button size="small" :disabled="idx >= rows.length - 1" @click="move(idx, 1)">{{ $t('components.panels.playUrlEditor.moveDown') }}</a-button>
            <a-button size="small" danger @click="remove(idx)">{{ $t('components.panels.common.delete') }}</a-button>
          </a-space>
        </template>
        <a-form layout="vertical" :colon="false" class="mac-play-url-editor__form">
          <a-row :gutter="12">
            <a-col :span="6">
              <a-form-item :label="$t('components.panels.playUrlEditor.playerLabel')">
                <a-select
                  :value="row.from"
                  :options="playerOptions"
                  allow-clear
                  :placeholder="$t('components.panels.playUrlEditor.playerPlaceholder')"
                  @update:value="(v: string) => patch(idx, 'from', v)"
                />
              </a-form-item>
            </a-col>
            <a-col :span="6">
              <a-form-item :label="$t('components.panels.playUrlEditor.serverLabel')">
                <a-select
                  :value="row.server"
                  :options="serverOptions"
                  allow-clear
                  :placeholder="$t('components.panels.playUrlEditor.serverPlaceholder')"
                  @update:value="(v: string) => patch(idx, 'server', v)"
                />
              </a-form-item>
            </a-col>
            <a-col :span="12">
              <a-form-item :label="$t('components.panels.common.remark')">
                <a-input
                  :value="row.note"
                  :placeholder="$t('components.panels.common.remark')"
                  @update:value="(v: string) => patch(idx, 'note', v)"
                />
              </a-form-item>
            </a-col>
          </a-row>
          <a-form-item :label="$t('components.panels.playUrlEditor.urlLabel')">
            <a-textarea
              :value="row.url"
              :rows="4"
              :placeholder="$t('components.panels.playUrlEditor.urlPlaceholder')"
              :data-testid="`play-url-text-${idx}`"
              @update:value="(v: string) => patchUrl(idx, v)"
            />
            <a-button
              v-if="uploadable"
              size="small"
              class="mac-play-url-editor__upload"
              :loading="uploadingIdx === idx"
              :disabled="uploadingIdx !== null && uploadingIdx !== idx"
              :data-testid="`play-url-upload-${idx}`"
              @click="pickFile(idx)"
              >{{ $t('components.panels.playUrlEditor.upload') }}</a-button
            >
          </a-form-item>
        </a-form>
      </a-card>
    </div>
    <a-button type="dashed" block @click="addRow">{{ $t('components.panels.playUrlEditor.addRow') }}</a-button>
    <input
      v-if="uploadable"
      ref="fileInput"
      type="file"
      hidden
      :accept="UPLOAD_ACCEPT"
      data-testid="play-url-upload-input"
      @change="onFilePicked"
    />
  </div>
</template>

<script lang="ts" setup>
  import { computed, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import { playUrlStringToEntries } from '@/api/vod'
  import { acceptOf, uploadFile } from '@/api/upload'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'PlayUrlEditor' })

  export type PlayUrlUrlEntry = {
    name: string
    url: string
    /** v11 线路内集序号，编辑地址串时按行序保留 */
    nid?: number
  }

  export type PlayUrlRow = {
    from: string
    server: string
    note: string
    url: string
    /** v11 播放/下载线路 sid，mac 路径可忽略 */
    sid?: number
    url_entries?: PlayUrlUrlEntry[]
  }

  const props = defineProps<{
    modelValue: PlayUrlRow[]
    titlePrefix?: string
    players?: { from: string; show: string }[]
    servers?: { from: string; show: string }[]
    /** 每组地址框旁显示「上传」 */
    uploadable?: boolean
  }>()

  const { t } = useI18n()

  const DEFAULT_PLAYERS = [{ from: 'm3u8', show: 'M3U8' }, { from: 'dplayer', show: 'DPlayer' }]

  const emit = defineEmits<{
    'update:modelValue': [PlayUrlRow[]]
  }>()

  const rows = computed(() => props.modelValue || [])
  const resolvedTitlePrefix = computed(() => props.titlePrefix || t('components.panels.playUrlEditor.defaultTitlePrefix'))

  const playerOptions = computed(() =>
    (props.players || DEFAULT_PLAYERS).map((p) => ({ label: p.show, value: p.from })),
  )
  const serverOptions = computed(() =>
    (props.servers || [{ from: 'no', show: t('components.panels.playUrlEditor.defaultServerLabel') }]).map((s) => ({
      label: s.show,
      value: s.from,
    })),
  )

  function emitRows(next: PlayUrlRow[]) {
    emit('update:modelValue', next)
  }

  function patch(idx: number, key: keyof PlayUrlRow, value: string) {
    const next = rows.value.map((r, i) => (i === idx ? { ...r, [key]: value } : r))
    emitRows(next)
  }

  function mergeUrlEntries(row: PlayUrlRow, newUrl: string): PlayUrlUrlEntry[] {
    const parsed = playUrlStringToEntries(newUrl)
    const prev: PlayUrlUrlEntry[] =
      row.url_entries?.length
        ? row.url_entries
        : playUrlStringToEntries(row.url).map((e) => ({ name: e.name, url: e.url }))
    return parsed.map((e, i) => ({
      name: e.name,
      url: e.url,
      nid: prev[i]?.nid,
    }))
  }

  function patchUrl(idx: number, value: string) {
    const next = rows.value.map((r, i) => {
      if (i !== idx) return r
      return { ...r, url: value, url_entries: mergeUrlEntries(r, value) }
    })
    emitRows(next)
  }

  /** v10 `exts: 'mp4|mp3|mkv|torrent|zip|txt|rar'`；前三项是媒体，其余是附件。 */
  const MEDIA_EXTS = ['mp4', 'mp3', 'mkv']
  const UPLOAD_ACCEPT = acceptOf([...MEDIA_EXTS, 'torrent', 'zip', 'txt', 'rar'])

  const fileInput = ref<HTMLInputElement | null>(null)
  const uploadingIdx = ref<number | null>(null)
  let pickIdx = -1

  function pickFile(idx: number) {
    pickIdx = idx
    fileInput.value?.click()
  }

  /** 上传成功把公开地址追加到该组地址末尾：v10 非空时先加换行，v11 地址串以 `#` 分集，故用 `#`，结果同样是新增一集。 */
  async function onFilePicked(e: Event) {
    const input = e.target as HTMLInputElement
    const file = input.files?.[0]
    input.value = ''
    const idx = pickIdx
    if (!file || idx < 0) return
    const ext = (file.name.split('.').pop() || '').toLowerCase()
    uploadingIdx.value = idx
    try {
      const annex = await uploadFile(file, { type: MEDIA_EXTS.includes(ext) ? 'media' : 'attachment' })
      if (!annex.url) throw new Error(t('components.panels.playUrlEditor.uploadFailed'))
      const current = (rows.value[idx]?.url || '').trim()
      patchUrl(idx, current ? `${current}#${annex.url}` : annex.url)
    } catch (err) {
      message.error(err instanceof Error && err.message ? err.message : t('components.panels.playUrlEditor.uploadFailed'))
    } finally {
      uploadingIdx.value = null
    }
  }

  function addRow() {
    emitRows([...rows.value, { from: '', server: 'no', note: '', url: '' }])
  }

  function remove(idx: number) {
    emitRows(rows.value.filter((_, i) => i !== idx))
  }

  function move(idx: number, delta: number) {
    const next = [...rows.value]
    const target = idx + delta
    if (target < 0 || target >= next.length) return
    const tmp = next[idx]
    next[idx] = next[target]
    next[target] = tmp
    emitRows(next)
  }
</script>

<style lang="less" scoped>
  .mac-play-url-editor__row {
    margin-bottom: 12px;
  }

  .mac-play-url-editor__upload {
    margin-top: 6px;
  }

  .mac-play-url-editor__form {
    :deep(.ant-form-item) {
      margin-bottom: 12px;
    }

    :deep(.ant-form-item-label) {
      padding: 0 0 4px;
      text-align: left;
    }

    :deep(.ant-form-item-label > label) {
      justify-content: flex-start;
      color: var(--mac-admin-ink, #1a2233);
      font-size: 13px;
      font-weight: 600;
    }
  }
</style>
