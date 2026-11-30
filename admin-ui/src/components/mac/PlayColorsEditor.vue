<template>
  <div class="mac-play-colors" data-testid="play-colors-editor">
    <a-form-item :label="labelText">
      <div class="mac-play-colors__presets" role="group" :aria-label="t('components.configFields.playColorsPresets')">
        <button
          v-for="preset in presets"
          :key="preset.key"
          type="button"
          class="mac-play-colors__preset"
          :class="{ 'is-active': activePreset === preset.key }"
          :data-testid="`play-colors-preset-${preset.key}`"
          :disabled="disabled"
          :title="preset.name"
          @click="applyPreset(preset)"
        >
          <span class="mac-play-colors__preset-bar" aria-hidden="true">
            <i v-for="(c, i) in preset.swatches" :key="i" :style="{ background: `#${c}` }" />
          </span>
          <span class="mac-play-colors__preset-name">{{ preset.name }}</span>
        </button>
      </div>

      <div class="mac-play-colors__grid">
        <div
          v-for="(slot, idx) in slots"
          :key="idx"
          class="mac-play-colors__item"
          :data-testid="`play-colors-slot-${idx}`"
        >
          <label class="mac-play-colors__label" :for="`play-color-${idx}`">
            <span class="mac-play-colors__idx">{{ idx + 1 }}</span>
            {{ slotLabels[idx] }}
          </label>
          <div class="mac-play-colors__controls">
            <input
              :id="`play-color-${idx}`"
              type="color"
              class="mac-play-colors__swatch"
              :value="`#${slot}`"
              :disabled="disabled"
              :aria-label="slotLabels[idx]"
              @input="onPick(idx, ($event.target as HTMLInputElement).value)"
            />
            <a-input
              class="mac-play-colors__hex"
              :value="hexDisplay(idx)"
              :disabled="disabled"
              :maxlength="6"
              addon-before="#"
              @update:value="(v: string) => onHexType(idx, v)"
              @blur="onHexBlur(idx)"
            />
          </div>
        </div>
      </div>

      <p v-if="tipText" class="mac-sys-form__tip">{{ tipText }}</p>
    </a-form-item>
  </div>
</template>

<script lang="ts" setup>
  import { computed, ref, watch } from 'vue'
  import { get } from 'lodash-es'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'PlayColorsEditor' })

  const SLOT_COUNT = 15

  /** v10 setColor 预设；提交形态与历史一致（无 #、逗号分隔） */
  const PRESET_VALUES: Record<string, string> = {
    black: '000000,F6F6F6,F6F6F6,333333,666666,FFFFFF,FF0000,2c2c2c,ffffff,a3a3a3,2c2c2c,adadad,adadad,48486c,fcfcfc',
    blue: 'EFF4F7,000000,666666,E4E4E4,000000,FF0000,FF0000,DBEBFE,458CE4,DBEBFE,FFFFFF,458CE4,DBEBFE,DBEBFE,fcfcfc',
    purple: 'D8CFDF,000000,666666,E4E4E4,000000,FF0000,FF0000,D8CFDF,926C92,BEAFC9,FFFFFF,926C92,BEAFC9,BEAFC9,fcfcfc',
    green: 'D7E7B6,000000,666666,E4E4E4,000000,FF0000,FF0000,9EC14C,A3C656,BAD480,FFFFFF,A3C656,BAD480,BAD480,fcfcfc',
  }

  const props = defineProps<{
    config: Record<string, unknown>
    configKey?: string
    label?: string
    tip?: string
    disabled?: boolean
  }>()

  const emit = defineEmits<{
    update: [key: string, value: unknown]
  }>()

  const { t } = useI18n()

  const path = computed(() => props.configKey || 'play.colors')
  const labelText = computed(() => t(props.label || 'components.configFields.colorsValue'))
  const tipText = computed(() => (props.tip ? t(props.tip) : ''))

  const slotLabels = computed(() =>
    Array.from({ length: SLOT_COUNT }, (_, i) => t(`components.configFields.playColorSlot${i}`)),
  )

  const presets = computed(() =>
    (['black', 'blue', 'purple', 'green'] as const).map((key) => {
      const parts = parseSlots(PRESET_VALUES[key])
      return {
        key,
        name: t(`components.configFields.playColorPreset_${key}`),
        value: PRESET_VALUES[key],
        swatches: parts.slice(0, 5),
      }
    }),
  )

  function parseHexToken(raw: string): string {
    let h = String(raw || '')
      .replace(/^#/, '')
      .trim()
    if (!/^[0-9a-fA-F]{1,6}$/.test(h)) return '000000'
    // 历史脏数据如 FFFFF（缺一位）按末位补齐，便于色板可点
    if (h.length < 6) h = h.padEnd(6, h[h.length - 1] || '0')
    return h.toUpperCase()
  }

  function parseSlots(raw: unknown): string[] {
    const parts = String(raw ?? '')
      .split(',')
      .map((p) => p.trim())
      .filter((p) => p.length > 0)
    const out: string[] = []
    for (let i = 0; i < SLOT_COUNT; i++) {
      out.push(parseHexToken(parts[i] ?? (i === 0 ? '000000' : parts[0] || '000000')))
    }
    return out
  }

  function joinSlots(list: string[]): string {
    return list.map((c) => parseHexToken(c)).join(',')
  }

  const slots = computed(() => parseSlots(get(props.config, path.value)))
  /** 打字中的未满 6 位草稿，避免 padEnd 抢输入 */
  const hexDraft = ref<Record<number, string>>({})

  watch(
    () => get(props.config, path.value),
    () => {
      hexDraft.value = {}
    },
  )

  const activePreset = computed(() => {
    const current = joinSlots(slots.value).toUpperCase()
    for (const [key, value] of Object.entries(PRESET_VALUES)) {
      if (joinSlots(parseSlots(value)).toUpperCase() === current) return key
    }
    return null
  })

  function hexDisplay(idx: number): string {
    if (Object.prototype.hasOwnProperty.call(hexDraft.value, idx)) {
      return hexDraft.value[idx]
    }
    return slots.value[idx]
  }

  function commit(next: string[]) {
    hexDraft.value = {}
    emit('update', path.value, joinSlots(next))
  }

  function onPick(idx: number, hexWithHash: string) {
    const next = [...slots.value]
    next[idx] = parseHexToken(hexWithHash)
    commit(next)
  }

  function onHexType(idx: number, raw: string) {
    const cleaned = String(raw || '')
      .replace(/[^0-9a-fA-F]/g, '')
      .slice(0, 6)
      .toUpperCase()
    hexDraft.value = { ...hexDraft.value, [idx]: cleaned }
    if (cleaned.length === 6) {
      const next = [...slots.value]
      next[idx] = cleaned
      commit(next)
    }
  }

  function onHexBlur(idx: number) {
    if (!Object.prototype.hasOwnProperty.call(hexDraft.value, idx)) return
    const next = [...slots.value]
    next[idx] = parseHexToken(hexDraft.value[idx])
    commit(next)
  }

  function applyPreset(preset: { key: string; value: string }) {
    if (props.disabled) return
    commit(parseSlots(preset.value))
  }
</script>

<style scoped lang="less">
  .mac-play-colors {
    width: 100%;
  }

  .mac-play-colors__presets {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 12px;
  }

  .mac-play-colors__preset {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    min-height: 40px;
    padding: 6px 10px;
    border: 1px solid var(--mac-border, #e5e7eb);
    border-radius: 8px;
    background: var(--mac-surface, #fff);
    cursor: pointer;
    transition:
      border-color 0.18s ease,
      box-shadow 0.18s ease;

    &:hover:not(:disabled) {
      border-color: var(--mac-primary, #2563eb);
    }

    &.is-active {
      border-color: var(--mac-primary, #2563eb);
      box-shadow: 0 0 0 2px rgba(37, 99, 235, 0.15);
    }

    &:disabled {
      opacity: 0.5;
      cursor: not-allowed;
    }

    &:focus-visible {
      outline: 2px solid var(--mac-primary, #2563eb);
      outline-offset: 2px;
    }
  }

  .mac-play-colors__preset-bar {
    display: inline-flex;
    width: 56px;
    height: 16px;
    overflow: hidden;
    border-radius: 4px;
    border: 1px solid rgba(0, 0, 0, 0.08);

    i {
      flex: 1;
      display: block;
    }
  }

  .mac-play-colors__preset-name {
    font-size: 13px;
    color: var(--mac-text, #1e293b);
    white-space: nowrap;
  }

  .mac-play-colors__grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px 16px;
  }

  .mac-play-colors__item {
    min-width: 0;
  }

  .mac-play-colors__label {
    display: flex;
    align-items: center;
    gap: 6px;
    margin-bottom: 6px;
    font-size: 13px;
    line-height: 1.4;
    color: var(--mac-text-secondary, #475569);
    cursor: pointer;
  }

  .mac-play-colors__idx {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 18px;
    height: 18px;
    padding: 0 4px;
    border-radius: 4px;
    background: #f1f5f9;
    color: #64748b;
    font-size: 11px;
    font-variant-numeric: tabular-nums;
  }

  .mac-play-colors__controls {
    display: flex;
    align-items: center;
    gap: 8px;
  }

  .mac-play-colors__swatch {
    width: 40px;
    height: 40px;
    padding: 0;
    border: 1px solid #d0d5dd;
    border-radius: 8px;
    background: transparent;
    cursor: pointer;
    flex-shrink: 0;

    &:disabled {
      cursor: not-allowed;
      opacity: 0.5;
    }

    &::-webkit-color-swatch-wrapper {
      padding: 3px;
    }

    &::-webkit-color-swatch {
      border: none;
      border-radius: 5px;
    }
  }

  .mac-play-colors__hex {
    flex: 1;
    min-width: 0;
    font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    font-size: 13px;
  }

  @media (max-width: 768px) {
    .mac-play-colors__grid {
      grid-template-columns: 1fr;
    }
  }

  @media (prefers-reduced-motion: reduce) {
    .mac-play-colors__preset {
      transition: none;
    }
  }
</style>
