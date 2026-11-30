<template>
  <div class="mac-annex-browser" data-testid="annex-browser">
    <div class="mac-annex-browser__main">
      <div v-if="!items.length" class="mac-annex-browser__empty">
        <InboxOutlined class="mac-annex-browser__empty-icon" />
        <p>{{ $t('views.annex.browserEmpty') }}</p>
      </div>
      <div v-else class="mac-annex-browser__grid" role="list">
        <button
          v-for="row in items"
          :key="row.id"
          type="button"
          role="listitem"
          class="mac-annex-browser__card"
          :class="{
            'is-active': activeId === row.id,
            'is-checked': selectedIds.includes(row.id),
          }"
          :data-testid="`annex-card-${row.id}`"
          :aria-pressed="activeId === row.id"
          @click="onCardActivate(row)"
        >
          <label class="mac-annex-browser__check" @click.stop>
            <input
              type="checkbox"
              :checked="selectedIds.includes(row.id)"
              :aria-label="$t('views.annex.selectFile', { name: row.original_name || row.path })"
              @change="onCheckToggle(row.id, ($event.target as HTMLInputElement).checked)"
            />
          </label>
          <div class="mac-annex-browser__thumb" :class="{ 'is-image': isImageRow(row) }">
            <img
              v-if="isImageRow(row) && !brokenIds.has(row.id)"
              :src="previewUrl(row)"
              alt=""
              loading="lazy"
              @error="onThumbError(row.id)"
            />
            <component :is="iconFor(row)" v-else class="mac-annex-browser__file-icon" />
          </div>
          <span class="mac-annex-browser__name" :title="row.original_name || row.path">
            {{ row.original_name || row.path }}
          </span>
          <span class="mac-annex-browser__meta">{{ formatSize(row.size) }} · {{ row.ext }}</span>
        </button>
      </div>
      <div v-if="pagination" class="mac-annex-browser__pager">
        <a-pagination v-bind="pagination" @change="onPageChange" />
      </div>
    </div>

    <aside class="mac-annex-browser__inspector" aria-live="polite">
      <template v-if="activeRow">
        <div class="mac-annex-browser__preview" data-testid="annex-browser-preview">
          <img
            v-if="isImageRow(activeRow) && !brokenIds.has(activeRow.id)"
            :src="previewUrl(activeRow)"
            alt=""
            class="mac-annex-browser__preview-img"
            @error="onThumbError(activeRow.id)"
          />
          <div v-else class="mac-annex-browser__preview-placeholder">
            <component :is="iconFor(activeRow)" class="mac-annex-browser__preview-icon" />
            <span>{{ activeRow.ext?.toUpperCase() || 'FILE' }}</span>
          </div>
        </div>
        <h3 class="mac-annex-browser__inspector-title">
          {{ activeRow.original_name || activeRow.path }}
        </h3>
        <dl class="mac-annex-browser__meta-list">
          <div>
            <dt>{{ $t('views.annex.fileSize') }}</dt>
            <dd>{{ formatSize(activeRow.size) }}</dd>
          </div>
          <div>
            <dt>{{ $t('views.annex.type') }}</dt>
            <dd>{{ activeRow.mime || '—' }}</dd>
          </div>
          <div>
            <dt>{{ $t('views.annex.k9b66f7') }}</dt>
            <dd>{{ referenceText(activeRow.mid, activeRow.rid) }}</dd>
          </div>
          <div>
            <dt>{{ $t('views.annex.uploadTime') }}</dt>
            <dd>{{ formatTime(activeRow.created_at) }}</dd>
          </div>
          <div class="mac-annex-browser__meta-path">
            <dt>{{ $t('views.annex.k20ab32') }}</dt>
            <dd :title="activeRow.path">{{ activeRow.path }}</dd>
          </div>
        </dl>
        <div class="mac-annex-browser__inspector-actions">
          <a-button type="primary" block @click="emit('open', activeRow)">
            {{ $t('views.annex.openFile') }}
          </a-button>
          <a-button block @click="emit('detail', activeRow)">{{ $t('views.common.detail') }}</a-button>
          <a-button danger block @click="emit('remove', activeRow)">{{ $t('views.common.delete') }}</a-button>
        </div>
      </template>
      <div v-else class="mac-annex-browser__inspector-empty">
        <PictureOutlined class="mac-annex-browser__inspector-empty-icon" />
        <p>{{ $t('views.annex.previewEmpty') }}</p>
      </div>
    </aside>
  </div>
</template>

<script lang="ts" setup>
  import { computed, ref, watch } from 'vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import {
    FileImageOutlined,
    FileOutlined,
    FileTextOutlined,
    FileZipOutlined,
    InboxOutlined,
    PictureOutlined,
    PlaySquareOutlined,
  } from '@ant-design/icons-vue'
  import dayjs from 'dayjs'
  import type { Annex } from '@/api/annex'
  import { annexReferenceText } from '@/api/annex'
  import { formatSize, resolveUploadPreviewUrl } from '@/api/upload'
  import { useI18n } from '@/hooks/useI18n'

  const props = defineProps<{
    items: Annex[]
    selectedIds: number[]
    activeId: number | null
    pagination: TablePaginationConfig | null
  }>()

  const emit = defineEmits<{
    (e: 'update:selectedIds', value: number[]): void
    (e: 'update:activeId', value: number | null): void
    (e: 'page-change', page: number, pageSize: number): void
    (e: 'open', row: Annex): void
    (e: 'detail', row: Annex): void
    (e: 'remove', row: Annex): void
  }>()

  const { t } = useI18n()
  const brokenIds = ref(new Set<number>())

  const activeRow = computed(() => props.items.find((r) => r.id === props.activeId) ?? null)

  watch(
    () => props.items,
    () => {
      brokenIds.value = new Set()
    },
  )

  const IMAGE_EXT = new Set(['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'svg'])

  function isImageRow(row: Annex) {
    if (row.mime?.startsWith('image/')) return true
    const ext = String(row.ext || '').toLowerCase()
    return IMAGE_EXT.has(ext)
  }

  function previewUrl(row: Annex) {
    return resolveUploadPreviewUrl(row.path)
  }

  function iconFor(row: Annex) {
    const ext = String(row.ext || '').toLowerCase()
    const mime = String(row.mime || '').toLowerCase()
    if (mime.startsWith('video/') || ['mp4', 'webm', 'mkv', 'mov'].includes(ext)) return PlaySquareOutlined
    if (['zip', 'rar', '7z', 'tar', 'gz'].includes(ext)) return FileZipOutlined
    if (mime.startsWith('text/') || ['txt', 'srt', 'vtt', 'ass'].includes(ext)) return FileTextOutlined
    if (isImageRow(row)) return FileImageOutlined
    return FileOutlined
  }

  function formatTime(value?: string | null) {
    if (!value) return '—'
    const d = dayjs(value)
    return d.isValid() ? d.format('YYYY-MM-DD HH:mm') : value
  }

  function referenceText(mid: number | null, rid: number | null) {
    return annexReferenceText(mid, rid, t('views.annex.notReferenced'))
  }

  function onThumbError(id: number) {
    brokenIds.value = new Set(brokenIds.value).add(id)
  }

  function onCardActivate(row: Annex) {
    emit('update:activeId', row.id)
  }

  function onCheckToggle(id: number, checked: boolean) {
    const next = new Set(props.selectedIds)
    if (checked) next.add(id)
    else next.delete(id)
    emit('update:selectedIds', [...next])
    if (checked) emit('update:activeId', id)
  }

  function onPageChange(page: number, pageSize: number) {
    emit('page-change', page, pageSize)
  }
</script>

<style lang="less" scoped>
  .mac-annex-browser {
    display: flex;
    gap: 0;
    min-height: 520px;
    border: 1px solid #f0f0f0;
    border-radius: 8px;
    background: #fff;
    overflow: hidden;
  }

  .mac-annex-browser__main {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    padding: 16px;
  }

  .mac-annex-browser__grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(132px, 1fr));
    gap: 12px;
    align-content: start;
    flex: 1;
    overflow: auto;
    padding: 2px;
  }

  .mac-annex-browser__card {
    position: relative;
    display: flex;
    flex-direction: column;
    align-items: stretch;
    padding: 10px 10px 8px;
    margin: 0;
    border: 1px solid #f0f0f0;
    border-radius: 8px;
    background: #fafafa;
    cursor: pointer;
    text-align: left;
    transition:
      border-color 0.18s ease,
      background-color 0.18s ease,
      box-shadow 0.18s ease;

    &:hover {
      border-color: #d9d9d9;
      background: #fff;
    }

    &.is-active {
      border-color: #1677ff;
      background: #fff;
      box-shadow: 0 0 0 1px #1677ff;
    }

    &.is-checked .mac-annex-browser__check input {
      opacity: 1;
    }
  }

  .mac-annex-browser__check {
    position: absolute;
    top: 8px;
    left: 8px;
    z-index: 1;
    margin: 0;
    line-height: 1;

    input {
      width: 16px;
      height: 16px;
      cursor: pointer;
      accent-color: #1677ff;
    }
  }

  .mac-annex-browser__thumb {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 100%;
    aspect-ratio: 1;
    margin-bottom: 8px;
    border-radius: 6px;
    background: #f5f5f5;
    overflow: hidden;

    &.is-image img {
      width: 100%;
      height: 100%;
      object-fit: cover;
    }
  }

  .mac-annex-browser__file-icon {
    font-size: 36px;
    color: rgba(0, 0, 0, 0.35);
  }

  .mac-annex-browser__name {
    display: block;
    font-size: 12px;
    line-height: 18px;
    color: rgba(0, 0, 0, 0.88);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .mac-annex-browser__meta {
    margin-top: 2px;
    font-size: 11px;
    line-height: 16px;
    color: rgba(0, 0, 0, 0.45);
  }

  .mac-annex-browser__pager {
    margin-top: 12px;
    padding-top: 12px;
    border-top: 1px solid #f0f0f0;
    display: flex;
    justify-content: flex-end;
  }

  .mac-annex-browser__empty {
    flex: 1;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 8px;
    color: rgba(0, 0, 0, 0.45);
    font-size: 14px;
  }

  .mac-annex-browser__empty-icon {
    font-size: 40px;
    opacity: 0.35;
  }

  .mac-annex-browser__inspector {
    width: 300px;
    flex-shrink: 0;
    border-left: 1px solid #f0f0f0;
    padding: 16px;
    background: #fafafa;
    overflow: auto;
  }

  .mac-annex-browser__preview {
    width: 100%;
    aspect-ratio: 4 / 3;
    border-radius: 8px;
    background: #fff;
    border: 1px solid #f0f0f0;
    overflow: hidden;
    display: flex;
    align-items: center;
    justify-content: center;
    margin-bottom: 12px;
  }

  .mac-annex-browser__preview-img {
    max-width: 100%;
    max-height: 100%;
    object-fit: contain;
  }

  .mac-annex-browser__preview-placeholder {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 8px;
    color: rgba(0, 0, 0, 0.45);
    font-size: 12px;
  }

  .mac-annex-browser__preview-icon {
    font-size: 48px;
    opacity: 0.4;
  }

  .mac-annex-browser__inspector-title {
    margin: 0 0 12px;
    font-size: 14px;
    font-weight: 600;
    line-height: 20px;
    word-break: break-all;
    color: rgba(0, 0, 0, 0.88);
  }

  .mac-annex-browser__meta-list {
    margin: 0 0 16px;
    padding: 0;

    div {
      display: grid;
      grid-template-columns: 72px 1fr;
      gap: 8px;
      margin-bottom: 8px;
      font-size: 12px;
      line-height: 18px;
    }

    dt {
      margin: 0;
      color: rgba(0, 0, 0, 0.45);
    }

    dd {
      margin: 0;
      color: rgba(0, 0, 0, 0.88);
      word-break: break-all;
    }
  }

  .mac-annex-browser__meta-path dd {
    font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    font-size: 11px;
  }

  .mac-annex-browser__inspector-actions {
    display: flex;
    flex-direction: column;
    gap: 8px;
  }

  .mac-annex-browser__inspector-empty {
    height: 100%;
    min-height: 200px;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 8px;
    text-align: center;
    color: rgba(0, 0, 0, 0.45);
    font-size: 13px;
    padding: 24px 8px;
  }

  .mac-annex-browser__inspector-empty-icon {
    font-size: 40px;
    opacity: 0.35;
  }

  @media (max-width: 992px) {
    .mac-annex-browser {
      flex-direction: column;
    }

    .mac-annex-browser__inspector {
      width: 100%;
      border-left: none;
      border-top: 1px solid #f0f0f0;
    }
  }
</style>
