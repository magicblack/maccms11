<template>
  <div class="td-step" data-testid="td-homepage-step">
    <div class="td-card">
      <h3>{{ $t('views.theme_design.design.steps.homepageStep.title') }}</h3>
      <div class="td-tip">{{
        pbActive
          ? $t('views.theme_design.design.steps.homepageStep.pbOnlyTip')
          : $t('views.theme_design.design.steps.homepageStep.tip')
      }}</div>
      <ul v-if="!pbActive" class="td-section-list" data-testid="td-section-list">
        <li
          v-for="(section, index) in model"
          :key="section.key"
          class="td-sec-item"
          :class="{ 'td-sec-custom': section.custom }"
          :data-testid="`td-section-${section.key}`"
        >
          <div class="td-sec-row">
            <a-switch
              :checked="section.enabled"
              size="small"
              :data-testid="`td-section-toggle-${section.key}`"
              @change="(checked: unknown) => toggle(index, Boolean(checked))"
            />
            <span
              class="td-sec-label"
              :class="{ 'has-props': kindOf(section) }"
              @click="kindOf(section) && toggleProps(section.key)"
            >
              <span class="td-sec-name">{{ labelOf(section) }}</span>
              <span v-if="!section.custom" class="td-sec-key">({{ section.key }})</span>
              <span v-if="kindOf(section)" class="td-sec-gear">⚙</span>
            </span>
            <span class="td-sec-meta">{{ metaOf(section) }}</span>
            <span class="td-sec-ops">
              <a-button
                v-if="section.custom"
                size="small"
                danger
                @click="removeCustom(index)"
              >{{ $t('views.common.delete') }}</a-button>
              <a-button
                size="small"
                :disabled="section.key === 'hero' || index === 0"
                :data-testid="`td-section-up-${section.key}`"
                @click="move(index, -1)"
              >{{ $t('views.theme_design.pageBuilder.blockNavigator.k315eac') }}</a-button>
              <a-button
                size="small"
                :disabled="section.key === 'hero' || index === model.length - 1"
                :data-testid="`td-section-down-${section.key}`"
                @click="move(index, 1)"
              >{{ $t('views.theme_design.pageBuilder.blockNavigator.k17acd2') }}</a-button>
            </span>
          </div>
          <div v-if="kindOf(section) && openKeys.has(section.key)" class="td-sec-props">
            <template v-if="section.custom">
              <label class="td-sec-pf">
                <span>{{ $t('views.theme_design.design.steps.homepageStep.blockTitle') }}</span>
                <a-input
                  :value="section.title || ''"
                  :placeholder="$t('views.theme_design.design.steps.homepageStep.customBlock')"
                  @update:value="(v: string) => patchField(index, 'title', v)"
                />
              </label>
              <label class="td-sec-pf">
                <span>{{ $t('views.theme_design.design.steps.homepageStep.contentType') }}</span>
                <a-select
                  :value="section.content_type || 'vod'"
                  style="width: 100%"
                  :options="contentTypeOptions"
                  @update:value="(v: string) => patchField(index, 'content_type', v)"
                />
              </label>
            </template>
            <label class="td-sec-pf">
              <span>{{ $t('views.theme_design.design.steps.homepageStep.category') }}</span>
              <a-select
                :value="section.type_id || undefined"
                allow-clear
                style="width: 100%"
                :placeholder="$t('views.theme_design.design.steps.homepageStep.catAll')"
                :options="catOptions(section)"
                @update:value="(v: number | undefined) => patchField(index, 'type_id', v || undefined)"
              />
            </label>
            <label class="td-sec-pf">
              <span>{{ $t('views.theme_design.design.steps.homepageStep.itemsCount') }}</span>
              <a-input-number
                :value="nullableValue(section.num ?? null)"
                :min="1"
                :max="30"
                style="width: 100%"
                :placeholder="$t('views.theme_design.design.steps.homepageStep.itemsDefault')"
                @update:value="(v) => patchNumberField(index, v)"
              />
            </label>
            <label v-if="kindOf(section) === 'hero'" class="td-sec-pf">
              <span>{{ $t('views.theme_design.design.steps.homepageStep.sortBy') }}</span>
              <a-select
                :value="section.by || 'hits'"
                style="width: 100%"
                :options="sortOptions"
                @update:value="(v: string) => patchField(index, 'by', v)"
              />
            </label>
            <label v-else-if="kindOf(section) === 'rank'" class="td-sec-pf">
              <span>{{ $t('views.theme_design.design.steps.homepageStep.period') }}</span>
              <a-select
                :value="section.period || 'week'"
                style="width: 100%"
                :options="periodOptions"
                @update:value="(v: string) => patchField(index, 'period', v)"
              />
            </label>
            <label v-else class="td-sec-pf">
              <span>{{ $t('views.theme_design.design.steps.homepageStep.displayMethod') }}</span>
              <a-select
                :value="section.layout || undefined"
                allow-clear
                style="width: 100%"
                :placeholder="$t('views.theme_design.design.steps.homepageStep.layoutDefault')"
                :options="layoutOptions"
                @update:value="(v: string | undefined) => patchField(index, 'layout', v || undefined)"
              />
            </label>
          </div>
        </li>
      </ul>
      <a-button
        v-if="!pbActive"
        size="small"
        data-testid="td-section-add-custom"
        style="margin-top: 8px"
        @click="addCustom"
      >
        + {{ $t('views.theme_design.design.steps.homepageStep.addCustom') }}
      </a-button>
    </div>

    <div class="td-card" data-testid="td-builder-card">
      <h3>{{ $t('views.theme_design.pageBuilder.kedb66b') }}</h3>
      <div class="td-tip">{{ $t('views.theme_design.design.steps.homepageStep.builderTip') }}</div>
      <a-button type="primary" class="td-btn-pb-open" :loading="opening" data-testid="td-open-builder" @click="emit('open-builder')">
        <template #icon><BuildOutlined /></template>
        {{ $t('views.theme_design.design.steps.homepageStep.openBuilder') }}
      </a-button>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref } from 'vue'
  import { BuildOutlined } from '@ant-design/icons-vue'
  import { adminTypeList } from '@/api/generated/endpoints/admin-type'
  import type { ThemeDesignSection, ThemeDesignSectionCatalogEntry } from '@/api/generated/models'
  import { useI18n } from '@/hooks/useI18n'
  import { nullableValue, toNumberOrNull } from '@/utils/antdValue'

  defineOptions({ name: 'ThemeDesignHomepageStep' })

  /** OpenAPI key 枚举不含 custom_N，UI 用宽松 key */
  type SectionRow = Omit<ThemeDesignSection, 'key'> & { key: string }

  const LAYOUT_SECTIONS = new Set(['vod_hot', 'vod_latest', 'art_list', 'manga_list'])

  /** 内建 default 不消费的历史键：目录已裁掉，草稿里若残留也不展示 */
  const DEAD_SECTION_KEYS = new Set(['rank_week', 'website_list', 'gbook_list'])

  const props = defineProps<{
    sections: ThemeDesignSection[]
    catalog: ThemeDesignSectionCatalogEntry[]
    opening?: boolean
    /** 草稿含 pages（可视化搭建）时 sections 开关对前台不生效 */
    pbActive?: boolean
  }>()

  const emit = defineEmits<{ update: [sections: ThemeDesignSection[]]; 'open-builder': [] }>()

  const { t } = useI18n()
  const openKeys = ref(new Set<string>())
  const flatCats = ref<{ id: number; name: string; mid: number }[]>([])

  const contentTypeOptions = computed(() => [
    { value: 'vod', label: t('views.theme_design.design.steps.homepageStep.ctVod') },
    { value: 'art', label: t('views.theme_design.design.steps.homepageStep.ctArt') },
    { value: 'manga', label: t('views.theme_design.design.steps.homepageStep.ctManga') },
    { value: 'rank', label: t('views.theme_design.design.steps.homepageStep.ctRank') },
  ])

  const sortOptions = computed(() => [
    { value: 'hits', label: t('views.theme_design.design.steps.homepageStep.sortHits') },
    { value: 'time', label: t('views.theme_design.design.steps.homepageStep.sortTime') },
    { value: 'score', label: t('views.theme_design.design.steps.homepageStep.sortScore') },
  ])

  const periodOptions = computed(() => [
    { value: 'day', label: t('views.theme_design.design.steps.homepageStep.periodDay') },
    { value: 'week', label: t('views.theme_design.design.steps.homepageStep.periodWeek') },
    { value: 'month', label: t('views.theme_design.design.steps.homepageStep.periodMonth') },
    { value: 'all', label: t('views.theme_design.design.steps.homepageStep.periodAll') },
  ])

  const layoutOptions = computed(() => [
    { value: 'slider', label: t('views.theme_design.design.steps.homepageStep.layoutSlider') },
    { value: 'grid', label: t('views.theme_design.design.steps.homepageStep.layoutGrid') },
    { value: 'list', label: t('views.theme_design.design.steps.homepageStep.layoutList') },
  ])

  /** v10 buildSectionModel：已保存顺序优先，目录里缺的追加在末尾（启用）；丢弃无效历史键。 */
  const model = computed<SectionRow[]>(() => {
    const seen = new Set<string>()
    const out: SectionRow[] = []
    for (const section of props.sections || []) {
      if (!section?.key || seen.has(section.key)) continue
      if (!section.custom && DEAD_SECTION_KEYS.has(String(section.key))) continue
      seen.add(section.key)
      out.push({ ...section, key: String(section.key), enabled: Boolean(section.enabled) })
    }
    for (const item of props.catalog || []) {
      if (seen.has(item.key) || DEAD_SECTION_KEYS.has(item.key)) continue
      seen.add(item.key)
      out.push({ key: item.key, enabled: true })
    }
    return out
  })

  const catalogMap = computed(() => new Map((props.catalog || []).map((item) => [item.key, item.label])))

  function kindOf(s: SectionRow): 'hero' | 'list' | 'rank' | null {
    if (s.custom) return s.content_type === 'rank' ? 'rank' : 'list'
    if (s.key === 'hero') return 'hero'
    if (LAYOUT_SECTIONS.has(s.key)) return 'list'
    return null
  }

  function sectionMid(s: SectionRow): number {
    if (s.custom) {
      if (s.content_type === 'art') return 2
      if (s.content_type === 'manga') return 12
      return 1
    }
    if (s.key === 'art_list') return 2
    if (s.key === 'manga_list') return 12
    return 1
  }

  function labelOf(s: SectionRow): string {
    if (s.custom) return s.title || t('views.theme_design.design.steps.homepageStep.customBlock')
    return catalogMap.value.get(s.key) || s.key
  }

  function catName(id: number | undefined): string {
    if (!id) return ''
    return flatCats.value.find((c) => c.id === id)?.name || String(id)
  }

  function layoutLabel(v?: string) {
    if (v === 'slider') return t('views.theme_design.design.steps.homepageStep.layoutSlider')
    if (v === 'grid') return t('views.theme_design.design.steps.homepageStep.layoutGrid')
    if (v === 'list') return t('views.theme_design.design.steps.homepageStep.layoutList')
    return v || ''
  }

  function sortLabel(v?: string) {
    if (v === 'time') return t('views.theme_design.design.steps.homepageStep.sortTime')
    if (v === 'score') return t('views.theme_design.design.steps.homepageStep.sortScore')
    if (v === 'hits') return t('views.theme_design.design.steps.homepageStep.sortHits')
    return v || ''
  }

  function periodLabel(v?: string) {
    if (v === 'day') return t('views.theme_design.design.steps.homepageStep.periodDay')
    if (v === 'month') return t('views.theme_design.design.steps.homepageStep.periodMonth')
    if (v === 'all') return t('views.theme_design.design.steps.homepageStep.periodAll')
    if (v === 'week') return t('views.theme_design.design.steps.homepageStep.periodWeek')
    return v || ''
  }

  function metaOf(s: SectionRow): string {
    if (!kindOf(s)) return ''
    const parts: string[] = []
    if (s.type_id) parts.push(catName(s.type_id))
    if (s.num) parts.push(String(s.num))
    if (s.layout) parts.push(layoutLabel(s.layout))
    if (s.by) parts.push(sortLabel(s.by))
    if (s.period) parts.push(periodLabel(s.period))
    return parts.join(' · ')
  }

  function catOptions(s: SectionRow) {
    const mid = sectionMid(s)
    return flatCats.value
      .filter((c) => !c.mid || c.mid === mid)
      .map((c) => ({ value: c.id, label: c.name }))
  }

  function emitModel(next: SectionRow[]) {
    emit('update', next as ThemeDesignSection[])
  }

  function toggle(index: number, enabled: boolean) {
    emitModel(model.value.map((section, i) => (i === index ? { ...section, enabled } : section)))
  }

  function move(index: number, delta: number) {
    const next = [...model.value]
    const target = index + delta
    if (target < 0 || target >= next.length) return
    if (next[index].key === 'hero' || next[target].key === 'hero') return
    ;[next[index], next[target]] = [next[target], next[index]]
    emitModel(next)
  }

  function patchField(index: number, key: string, value: unknown) {
    const next = model.value.map((section, i) => {
      if (i !== index) return section
      const row: SectionRow = { ...section }
      if (value === undefined || value === null || value === '') {
        delete (row as Record<string, unknown>)[key]
      } else {
        ;(row as Record<string, unknown>)[key] = value
      }
      // 切换 content_type=rank 时清掉 layout，反之清 period
      if (key === 'content_type') {
        if (value === 'rank') delete row.layout
        else delete row.period
      }
      return row
    })
    emitModel(next)
  }

  function patchNumberField(index: number, value: unknown) {
    const num = toNumberOrNull(value)
    patchField(index, 'num', num && num > 0 ? num : undefined)
  }

  function toggleProps(key: string) {
    const next = new Set(openKeys.value)
    if (next.has(key)) next.delete(key)
    else next.add(key)
    openKeys.value = next
  }

  function removeCustom(index: number) {
    emitModel(model.value.filter((_, i) => i !== index))
  }

  function addCustom() {
    let seq = 0
    for (const s of model.value) {
      const m = /^custom_(\d+)$/.exec(s.key)
      if (m) seq = Math.max(seq, Number(m[1]))
    }
    seq += 1
    const row: SectionRow = {
      key: `custom_${seq}`,
      enabled: true,
      custom: true,
      content_type: 'vod',
      layout: 'grid',
      title: '',
    }
    emitModel([...model.value, row])
    openKeys.value = new Set([...openKeys.value, row.key])
  }

  onMounted(async () => {
    try {
      const res = (await adminTypeList()) as unknown as {
        items: { id: number; name: string; mid?: number; children?: { id: number; name: string; mid?: number }[] }[]
      }
      const flat: { id: number; name: string; mid: number }[] = []
      for (const g of res.items || []) {
        flat.push({ id: Number(g.id), name: g.name, mid: Number(g.mid || 1) })
        for (const c of g.children || []) {
          flat.push({ id: Number(c.id), name: `　├ ${c.name}`, mid: Number(c.mid || g.mid || 1) })
        }
      }
      flatCats.value = flat
    } catch {
      flatCats.value = []
    }
  })
</script>
