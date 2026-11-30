<template>
  <!--
    ：v10 结构化广告位（`theme.html:2578-2700`、`:3079-` 的 ad_slots 动态表格）。五个位固定，每位的列照 v10；
    空行（网址、图片、代码、文字、名称、备注都空）由后端在保存时丢弃，`area` 由后端固定为该位的值。
  -->
  <div class="mac-tpl-ad-slots" data-testid="tpl-ad-slots">
    <p class="mac-tpl-ad-slots__tip">{{ K('adSlotsTip') }}</p>
    <a-tabs v-model:activeKey="active">
      <a-tab-pane v-for="slot in SLOTS" :key="slot" :tab="K(`slot_${slot}`)">
        <p class="mac-tpl-ad-slots__tip">{{ K(`slotTip_${slot}`) }}</p>
        <a-table
          size="small"
          :data-source="rowsOf(slot)"
          :columns="columnsOf(slot)"
          :scroll="{ x: scrollXOf(slot) }"
          :pagination="false"
          :row-key="(_: unknown, index: number) => `${slot}-${index}`"
          :locale="{ emptyText: K('emptyAd') }"
          :data-testid="`tpl-ad-slot-${slot}`"
          @resize-column="onResizeColumn"
        >
          <template #bodyCell="{ column, record, index }">
            <template v-if="column.key === 'active'">
              <a-switch
                :checked="record.active === 'on'"
                :data-testid="`tpl-ad-${slot}-${index}-active`"
                @update:checked="(v: boolean) => patchRow(slot, index, 'active', v ? 'on' : 'off')"
              />
            </template>
            <template v-else-if="column.key === 'action'">
              <a-button type="link" danger size="small" @click="removeRow(slot, index)">{{ t('views.common.delete') }}</a-button>
            </template>
            <template v-else-if="column.key === 'image'">
              <div class="mac-tpl-ad-slots__pics">
                <div class="mac-tpl-ad-slots__pic">
                  <span class="mac-tpl-ad-slots__pic-label">{{ K('col_image_pc') }}</span>
                  <MacImageUpload
                    :model-value="String(record.image ?? '')"
                    upload-type="image"
                    @update:model-value="(v: string) => patchRow(slot, index, 'image', v)"
                  />
                </div>
                <div class="mac-tpl-ad-slots__pic">
                  <span class="mac-tpl-ad-slots__pic-label">{{ K('col_image_mobile') }}</span>
                  <MacImageUpload
                    :model-value="String(record.image_mobile ?? '')"
                    upload-type="image"
                    @update:model-value="(v: string) => patchRow(slot, index, 'image_mobile', v)"
                  />
                </div>
              </div>
            </template>
            <template v-else-if="column.key === 'code'">
              <a-textarea
                :value="record.code"
                :rows="3"
                :data-testid="`tpl-ad-${slot}-${index}-code`"
                @update:value="(v: string) => patchRow(slot, index, 'code', v)"
              />
            </template>
            <template v-else>
              <a-input
                :value="record[column.key as AdField]"
                :placeholder="column.key === 'date' ? 'YYYY-mm-dd HH:ii:ss' : column.key === 'height' ? '90px' : ''"
                :data-testid="`tpl-ad-${slot}-${index}-${String(column.key)}`"
                @update:value="(v: string) => patchRow(slot, index, column.key as AdField, v)"
              />
            </template>
          </template>
        </a-table>
        <a-space class="mac-tpl-ad-slots__toolbar">
          <a-button size="small" type="primary" :data-testid="`tpl-ad-${slot}-add`" @click="addRow(slot)">{{ K('addAd') }}</a-button>
          <a-button size="small" @click="exportSlot(slot)">{{ K('exportAd') }}</a-button>
          <a-button size="small" @click="pickImport(slot)">{{ K('importAd') }}</a-button>
          <a-button size="small" danger @click="clearSlot(slot)">{{ K('clearAd') }}</a-button>
        </a-space>
      </a-tab-pane>
    </a-tabs>
    <input ref="fileRef" type="file" accept="application/json,.json" class="mac-tpl-ad-slots__file" @change="onImportFile" />
  </div>
</template>

<script lang="ts" setup>
  import { reactive, ref } from 'vue'
  import { Modal, message } from 'ant-design-vue'
  import MacImageUpload from '@/components/mac/MacImageUpload.vue'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'ThemeAdSlotsPanel' })

  const SLOTS = ['banner1', 'banner_swiper', 'icon1', 'bottom', 'sitejs'] as const
  type Slot = (typeof SLOTS)[number]
  const FIELDS = ['id', 'area', 'order', 'name', 'url', 'image', 'image_mobile', 'height', 'text', 'code', 'active', 'date', 'note'] as const
  type AdField = (typeof FIELDS)[number]
  type AdRow = Record<AdField, string>
  type AdSlot = { ad_type_id: number | string | null; ad_data: AdRow[] }
  type AdCol = { key: string; title: string; width: number; minWidth: number; resizable: true }

  /** v10 `theme.html` 各位的列；`image` 列内叠放 PC/移动双上传。 */
  const SLOT_COLUMNS: Record<Slot, AdField[]> = {
    banner1: ['order', 'url', 'image', 'height', 'date', 'note'],
    banner_swiper: ['order', 'url', 'image', 'date', 'note'],
    icon1: ['order', 'url', 'image', 'text', 'date', 'note'],
    bottom: ['order', 'url', 'image', 'date', 'note', 'code'],
    sitejs: ['order', 'url', 'image', 'note', 'code'],
  }
  const AREA: Record<Slot, string> = { banner1: 'hengfu1', banner_swiper: 'lunbo', icon1: 'tubiao1', bottom: 'dipiao', sitejs: 'js' }
  const TYPE_ID: Record<Slot, number | null> = { banner1: 1, banner_swiper: 4, icon1: 2, bottom: 3, sitejs: null }

  const props = defineProps<{ value: Record<string, unknown> }>()
  const emit = defineEmits<{ update: [value: Record<string, AdSlot>] }>()

  const { t } = useI18n()
  const K = (key: string) => t(`views.tpl_config.theme.v10Keys.${key}`)
  const active = ref<Slot>('banner1')
  const fileRef = ref<HTMLInputElement | null>(null)
  /** antd Table `resizable` + `@resizeColumn`：拖拽后的列宽覆盖默认值。 */
  const colWidths = reactive<Record<string, number>>({})
  let importTarget: Slot = 'banner1'

  function slotOf(slot: Slot): AdSlot {
    const raw = props.value?.[slot] as Partial<AdSlot> | undefined
    return {
      ad_type_id: raw && raw.ad_type_id !== undefined ? raw.ad_type_id : TYPE_ID[slot],
      ad_data: Array.isArray(raw?.ad_data) ? raw.ad_data.map((row) => ({ ...emptyRow(slot), ...row })) : [],
    }
  }

  function rowsOf(slot: Slot) {
    return slotOf(slot).ad_data
  }

  /** 列宽：图片列要放下缩略图 + 路径输入 + 上传按钮（PC/移动双行）；网址列要能看清 URL。 */
  function fieldWidth(field: AdField): number {
    switch (field) {
      case 'order':
        return 72
      case 'url':
        return 280
      case 'image':
        return 360
      case 'height':
        return 96
      case 'text':
        return 140
      case 'date':
        return 150
      case 'note':
        return 160
      case 'code':
        return 240
      default:
        return 140
    }
  }

  function fieldMinWidth(field: string): number {
    switch (field) {
      case 'order':
        return 56
      case 'url':
        return 140
      case 'image':
        return 220
      case 'height':
        return 72
      case 'active':
      case 'action':
        return 56
      default:
        return 80
    }
  }

  function colWidth(key: string, fallback: number): number {
    return colWidths[key] ?? fallback
  }

  function columnsOf(slot: Slot): AdCol[] {
    const labelKey: Partial<Record<AdField, string>> = { order: 'col_order', url: 'col_url', image: 'col_image', height: 'col_height', text: 'col_text', date: 'col_date', note: 'col_note' }
    const cols: AdCol[] = SLOT_COLUMNS[slot].map((field) => ({
      key: field,
      title: field === 'code' ? K(slot === 'sitejs' ? 'col_js' : 'col_code') : K(labelKey[field] ?? field),
      width: colWidth(field, fieldWidth(field)),
      minWidth: fieldMinWidth(field),
      resizable: true,
    }))
    cols.push(
      { key: 'active', title: K('col_active'), width: colWidth('active', 72), minWidth: fieldMinWidth('active'), resizable: true },
      { key: 'action', title: K('col_action'), width: colWidth('action', 80), minWidth: fieldMinWidth('action'), resizable: true },
    )
    return cols
  }

  function scrollXOf(slot: Slot) {
    return columnsOf(slot).reduce((sum, col) => sum + col.width, 0)
  }

  function onResizeColumn(width: number, col: { key?: string | number }) {
    const key = col?.key != null ? String(col.key) : ''
    if (!key) return
    colWidths[key] = Math.max(fieldMinWidth(key), Math.round(width))
  }

  function emptyRow(slot: Slot): AdRow {
    const row = Object.fromEntries(FIELDS.map((f) => [f, ''])) as AdRow
    row.area = AREA[slot]
    row.active = 'on'
    return row
  }

  function commit(slot: Slot, next: AdSlot) {
    const all: Record<string, AdSlot> = {}
    for (const s of SLOTS) all[s] = s === slot ? next : slotOf(s)
    emit('update', all)
  }

  function patchRow(slot: Slot, index: number, field: AdField, value: string) {
    const cur = slotOf(slot)
    cur.ad_data[index] = { ...cur.ad_data[index], [field]: value }
    commit(slot, cur)
  }

  function addRow(slot: Slot) {
    const cur = slotOf(slot)
    cur.ad_data.push(emptyRow(slot))
    commit(slot, cur)
  }

  function removeRow(slot: Slot, index: number) {
    const cur = slotOf(slot)
    cur.ad_data.splice(index, 1)
    commit(slot, cur)
  }

  function clearSlot(slot: Slot) {
    Modal.confirm({
      title: K('clearConfirm'),
      onOk: () => commit(slot, { ...slotOf(slot), ad_data: [] }),
    })
  }

  /** v10 导出：该位的 `{ad_type_id, ad_data}` JSON 文件 */
  function exportSlot(slot: Slot) {
    const blob = new Blob([JSON.stringify(slotOf(slot), null, 2)], { type: 'application/json;charset=utf-8' })
    const a = document.createElement('a')
    a.href = URL.createObjectURL(blob)
    a.download = `ad_slots_${slot}.json`
    a.click()
    URL.revokeObjectURL(a.href)
  }

  function pickImport(slot: Slot) {
    importTarget = slot
    fileRef.value?.click()
  }

  async function onImportFile(e: Event) {
    const input = e.target as HTMLInputElement
    const file = input.files?.[0]
    input.value = ''
    if (!file) return
    try {
      const parsed = JSON.parse(await file.text()) as Partial<AdSlot>
      if (!parsed || !Array.isArray(parsed.ad_data)) throw new Error('bad')
      const slot = importTarget
      commit(slot, {
        ad_type_id: parsed.ad_type_id === undefined ? slotOf(slot).ad_type_id : parsed.ad_type_id,
        ad_data: parsed.ad_data.map((row) => {
          const r = { ...emptyRow(slot) }
          for (const f of FIELDS) {
            const v = (row as Record<string, unknown>)?.[f]
            if (v !== undefined && v !== null) r[f] = String(v)
          }
          r.area = AREA[slot]
          return r
        }),
      })
    } catch {
      message.error(K('importBad'))
    }
  }
</script>

<style lang="less" scoped>
  .mac-tpl-ad-slots__tip {
    margin-bottom: 10px;
    color: rgba(0, 0, 0, 0.55);
  }

  .mac-tpl-ad-slots__toolbar {
    margin-top: 10px;
  }

  .mac-tpl-ad-slots__file {
    display: none;
  }

  .mac-tpl-ad-slots__pics {
    display: flex;
    flex-direction: column;
    gap: 8px;
    min-width: 320px;
  }

  .mac-tpl-ad-slots__pic {
    display: flex;
    flex-direction: column;
    gap: 4px;
    min-width: 0;
  }

  .mac-tpl-ad-slots__pic-label {
    font-size: 12px;
    color: rgba(0, 0, 0, 0.45);
  }

  /* 单元格内输入铺满列宽，避免网址/路径被挤成窄条 */
  .mac-tpl-ad-slots :deep(.ant-table-cell) {
    .ant-input,
    .ant-input-affix-wrapper,
    .ant-input-textarea {
      width: 100%;
    }

    .mac-image-upload {
      min-width: 0;
    }
  }
</style>
