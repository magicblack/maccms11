<template>
  <div class="td-step">
    <OverviewAiCard
      :theme="draft.theme || ''"
      :preset-id="presetId"
      @created="(dir: string) => emit('theme-created', dir)"
    />

    <div class="td-card">
      <h3>{{ $t('views.theme_design.design.steps.overviewStep.k17957c') }}</h3>
      <div class="td-tip">
        {{ $t('views.theme_design.design.steps.overviewStep.k13701f') }}
      </div>
      <p v-if="!layoutPresets.length" class="td-tip" style="color: #c45c5c">
        {{ $t('views.theme_design.design.steps.overviewStep.layoutPresetsEmpty') }}
      </p>
      <div v-else class="td-preset-grid" data-testid="td-preset-grid">
        <div
          v-for="preset in layoutPresets"
          :key="preset.id"
          class="td-preset-card"
          :class="{ active: presetId === preset.id }"
          :data-testid="`td-preset-${preset.id}`"
          @click="emit('select-preset', preset.id)"
        >
          <div class="td-preset-swatch" :class="swatchClass(preset.swatch)" />
          <b>{{ preset.label }}</b>
          <em v-if="preset.desc">{{ preset.desc }}</em>
        </div>
      </div>
      <div class="td-tip">{{ $t('views.theme_design.design.steps.overviewStep.kd31e4d') }}</div>
    </div>

    <div class="td-card">
      <h3>{{ $t('views.theme_design.design.steps.overviewStep.k9e0ac4') }}</h3>
      <div class="td-tip">{{ $t('views.theme_design.design.steps.overviewStep.k7956c1') }}</div>
      <div class="td-theme-grid" data-testid="td-theme-grid">
        <div
          v-for="theme in themes"
          :key="theme.dir"
          class="td-theme-card"
          :class="{ active: theme.selected }"
          :data-testid="`td-theme-${theme.dir}`"
          @click="emit('select-theme', theme.dir)"
        >
          <span class="td-theme-ico">
            <AppstoreOutlined />
          </span>
          <div class="td-theme-meta">
            <div class="td-theme-name">{{ theme.name }}</div>
            <span class="td-theme-dir">{{ theme.dir }}/</span>
            <div v-if="theme.intro" class="td-theme-intro">{{ theme.intro }}</div>
            <div class="td-theme-tags">
              <span v-if="theme.active" class="td-tag green">{{ $t('views.theme_design.design.steps.overviewStep.currentEnable') }}</span>
            </div>
          </div>
          <CheckOutlined class="td-theme-check" />
        </div>
      </div>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import { AppstoreOutlined, CheckOutlined } from '@ant-design/icons-vue'
  import OverviewAiCard from '../components/OverviewAiCard.vue'
  import type { ThemeDesignConfig, ThemeDesignThemeEntry } from '@/api/generated/models'

  defineOptions({ name: 'ThemeDesignOverviewStep' })

  type LayoutPreset = { id: string; label: string; desc?: string; swatch?: string; selected?: boolean }

  defineProps<{
    draft: ThemeDesignConfig
    themes: ThemeDesignThemeEntry[]
    layoutPresets: LayoutPreset[]
    presetId: string
  }>()

  const emit = defineEmits<{
    'select-theme': [dir: string]
    'select-preset': [id: string]
    'theme-created': [dir: string]
  }>()

  function swatchClass(s?: string) {
    if (s === 'sidebar') return 'is-sidebar'
    if (s === 'np2') return 'is-np2'
    if (s === 'nav') return 'is-nav'
    return 'is-clean'
  }
</script>
