<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <a-tabs v-model:active-key="activeTab">
      <a-tab-pane key="base" :tab="$t('views.type.info.tabBase')">
        <a-form layout="vertical" :model="editModel" data-testid="type-edit-form">
          <a-row :gutter="12">
            <a-col :span="6">
              <a-form-item :label="$t('views.type.info.kfac54c')" required>
                <div
                  data-testid="type-mid"
                  :data-option-labels="TYPE_MID_OPTIONS.map((o) => o.label).join('|')"
                >
                  <a-select
                    v-model:value="editModel.type_mid"
                    :options="TYPE_MID_OPTIONS"
                    :disabled="midLocked"
                    style="width: 100%"
                    @change="onMidChange"
                  />
                </div>
              </a-form-item>
            </a-col>
            <a-col :span="6">
              <a-form-item :label="$t('views.type.info.k2af07f')">
                <a-select
                  v-model:value="editModel.type_pid"
                  :options="parentOptions"
                  :disabled="midLocked"
                  style="width: 100%"
                  data-testid="type-pid"
                />
              </a-form-item>
            </a-col>
            <a-col :span="6">
              <a-form-item :label="$t('views.common.status')">
                <a-radio-group v-model:value="editModel.type_status" data-testid="type-status">
                  <a-radio :value="1">{{ $t('views.common.enable') }}</a-radio>
                  <a-radio :value="0">{{ $t('views.common.disable') }}</a-radio>
                </a-radio-group>
              </a-form-item>
            </a-col>
            <a-col :span="6">
              <a-form-item :label="$t('views.common.sort')">
                <a-input v-model:value="editModel.type_sort" placeholder="0-65535" data-testid="type-sort" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row :gutter="12">
            <a-col :span="12">
              <a-form-item :label="$t('views.common.name')" required>
                <a-input v-model:value="editModel.type_name" data-testid="type-name" />
              </a-form-item>
            </a-col>
            <a-col :span="12">
              <a-form-item :label="$t('views.type.info.k6dc7a7')">
                <a-input v-model:value="editModel.type_en" data-testid="type-en" :placeholder="$t('views.type.info.k2461b9')" />
              </a-form-item>
            </a-col>
          </a-row>
          <a-divider orientation="left" data-testid="type-extend-section">{{ $t('views.type.info.extendSection') }}</a-divider>
          <a-alert type="info" show-icon :message="$t('views.type.info.extendTip')" style="margin-bottom: 12px" />
          <a-row :gutter="12">
            <a-col v-for="key in extendFormKeys" :key="key" :span="12">
              <a-form-item :label="extendLabel(key)">
                <a-input v-model:value="editModel.type_extend[key]" :data-testid="`type-extend-${key}`" />
              </a-form-item>
            </a-col>
          </a-row>
          <a-row :gutter="12">
            <a-col :span="12">
              <a-form-item :label="$t('views.type.info.coverRatio')">
                <a-input
                  v-model:value="coverRatioDraft"
                  allow-clear
                  :placeholder="$t('views.type.info.coverRatioInherit')"
                  style="width: 100%"
                  data-testid="type-extend-cover"
                  @blur="onCoverRatioBlur"
                  @clear="onCoverRatioClear"
                />
                <div class="mac-type__cover-presets" data-testid="type-extend-cover-presets">
                  <button
                    v-for="opt in TYPE_COVER_RATIO_OPTIONS"
                    :key="opt.value"
                    type="button"
                    class="mac-type__cover-preset"
                    :class="{ 'is-active': editModel.type_extend.cover === opt.value }"
                    :data-testid="`type-extend-cover-preset-${opt.value}`"
                    @click="applyCoverPreset(opt.value)"
                  >
                    {{ opt.label }}
                  </button>
                </div>
                <div class="mac-type__cover-hint" data-testid="type-extend-cover-hint">
                  {{ $t('views.type.info.coverRatioTip') }}
                  <template v-if="coverOrientHint"> · {{ coverOrientHint }}</template>
                </div>
              </a-form-item>
            </a-col>
          </a-row>
          <a-row v-if="isArtType" :gutter="12">
            <a-col :span="12">
              <a-form-item :label="$t('views.type.info.layout')" data-testid="type-extend-layout">
                <a-select
                  :value="editModel.type_extend.layout ?? ''"
                  :options="layoutOptions"
                  @update:value="(v: string) => (editModel.type_extend.layout = v)"
                  style="width: 100%"
                  data-testid="type-extend-layout-select"
                />
                <div class="mac-type__cover-hint" data-testid="type-extend-layout-hint">
                  {{ $t('views.type.info.layoutTip') }}
                </div>
              </a-form-item>
            </a-col>
          </a-row>
        </a-form>
      </a-tab-pane>

      <a-tab-pane key="tpl" :tab="$t('views.type.info.tabTemplate')">
        <a-form layout="vertical" :model="editModel" data-testid="type-tpl-form">
          <a-row :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.type.info.categoryTemplate')" required>
                <a-input
                  v-model:value="editModel.type_tpl"
                  :placeholder="TYPE_TPL_DEFAULTS.type_tpl"
                  data-testid="type-tpl"
                />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.type.info.filterTemplate')">
                <a-input
                  v-model:value="editModel.type_tpl_list"
                  :placeholder="TYPE_TPL_DEFAULTS.type_tpl_list"
                  data-testid="type-tpl-list"
                />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.type.info.k6bc730')">
                <a-input
                  v-model:value="editModel.type_tpl_detail"
                  :placeholder="TYPE_TPL_DEFAULTS.type_tpl_detail"
                  data-testid="type-tpl-detail"
                />
              </a-form-item>
            </a-col>
          </a-row>

          <a-row v-if="isVod" :gutter="12">
            <a-col :span="8">
              <a-form-item :label="$t('views.type.info.k9f3446')">
                <a-input v-model:value="editModel.type_tpl_play" data-testid="type-tpl-play" />
              </a-form-item>
            </a-col>
            <a-col :span="8">
              <a-form-item :label="$t('views.type.info.downloadTemplate')">
                <a-input v-model:value="editModel.type_tpl_down" data-testid="type-tpl-down" />
              </a-form-item>
            </a-col>
          </a-row>
        </a-form>
      </a-tab-pane>

      <a-tab-pane key="info" :tab="$t('views.type.info.tabOther')">
        <a-form layout="vertical" :model="editModel" data-testid="type-info-form">
          <a-row :gutter="12">
            <a-col :span="12">
              <a-form-item label="Logo">
                <a-input v-model:value="editModel.type_logo" data-testid="type-logo" />
              </a-form-item>
            </a-col>
            <a-col :span="12">
              <a-form-item :label="$t('views.type.info.cover')">
                <a-input v-model:value="editModel.type_pic" data-testid="type-pic" />
              </a-form-item>
            </a-col>
          </a-row>

          <a-form-item :label="$t('views.type.info.ke44a63')">
            <a-input v-model:value="editModel.type_jumpurl" data-testid="type-jumpurl" />
          </a-form-item>

          <a-form-item :label="$t('views.type.info.seoTitle')">
            <a-input v-model:value="editModel.type_title" data-testid="type-seo-title" />
          </a-form-item>

          <a-form-item :label="$t('views.type.info.seoKeyword')">
            <a-input v-model:value="editModel.type_key" data-testid="type-seo-key" />
          </a-form-item>

          <a-form-item :label="$t('views.type.info.seoDesc')">
            <a-textarea v-model:value="editModel.type_des" :rows="2" data-testid="type-seo-des" />
          </a-form-item>
        </a-form>
      </a-tab-pane>

      <a-tab-pane v-if="isEdit" key="i18n" :tab="$t('views.type.info.tabLang')">
        <ContentI18nPane v-model="i18nModel" type="type" :source="i18nSource" test-id-prefix="type" />
        <a-button type="primary" :loading="i18nSaving" data-testid="type-i18n-save-btn" @click="saveI18n">
          {{ $t('views.common.save') }}
        </a-button>
      </a-tab-pane>

      <a-tab-pane v-if="isEdit" key="extend" :tab="$t('views.type.info.tabExtend')">
        <a-spin :spinning="extendLoading">
          <a-empty v-if="!extendKeys.length" :description="$t('views.type.info.k9f5bfd')" />
          <div v-for="key in extendKeys" :key="key" class="mac-type__extend-block">
            <div class="mac-type__extend-title">{{ extendLabel(key) }}</div>
            <a-tag v-for="opt in extendData.extend[key]" :key="opt" style="margin-bottom: 6px">
              {{ opt }}
            </a-tag>
          </div>
        </a-spin>
      </a-tab-pane>
    </a-tabs>

    <div class="mac-type-info__footer">
      <a-space>
        <a-button @click="goBack">{{ $t('views.type.info.backList') }}</a-button>
        <a-button type="primary" data-testid="type-save-btn" :loading="saving" @click="submit">
          {{ $t('views.common.save') }}
        </a-button>
      </a-space>
    </div>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref, watch } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import ContentI18nPane from '@/components/mac/ContentI18nPane.vue'
  import { changedI18n, cloneI18n, normalizeI18n, type ContentI18nMap } from '@/api/contentI18n'
  import {
    TYPE_MID_OPTIONS,
    fetchTypeExtend,
    fetchTypeInfo,
    fetchTypeList,
    saveType,
    saveTypeI18n,
    type TypeRow,
  } from '@/api/type'
  import {
    TYPE_COVER_RATIO_OPTIONS,
    TYPE_TPL_DEFAULTS,
    applyTypeInfo,
    applyTypeTplDefaults,
    coverOrientFromRatio,
    parseCoverRatioWh,
    emptyTypeModel,
    typeHasChildren,
    typeParentOptions,
    typeRouteBase,
    withTypeTplDefaults,
    type TypeEditModel,
    typeExtendFormKeys,
  } from '../typeForm'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'TypeInfoPage' })

  /** 扩展选项 key → 页面文案（与旧版表单字段名一致） */
  const EXTEND_LABELS = computed<Record<string, string>>(() => ({
    class: t('views.type.info.kf92860'),
    area: t('views.type.info.k2560b3'),
    lang: t('views.type.info.language'),
    year: t('views.type.info.k8f30e9'),
    star: t('views.type.info.k0bcf06'),
    director: t('views.type.info.director'),
    state: t('views.common.status'),
    version: t('views.type.info.version'),
  }))

  const route = useRoute()
  const router = useRouter()
  const loading = ref(false)
  const saving = ref(false)
  const i18nSaving = ref(false)
  const extendLoading = ref(false)
  const activeTab = ref('base')
  const typeList = ref<TypeRow[]>([])
  const extendData = reactive({ mid: 0, extend: {} as Record<string, string[]> })
  const editModel = reactive<TypeEditModel>(emptyTypeModel())
  // ：多语言页签改用通用组件（加翻译按钮）；分类译文仍逐语言 `PUT /admin/types/{id}/i18n/{lang}`，只存改动过的语言
  const i18nModel = ref<ContentI18nMap>({})
  let i18nOriginal: ContentI18nMap = {}
  const i18nSource = computed(() => ({
    name: editModel.type_name,
    seo_title: editModel.type_title,
    seo_key: editModel.type_key,
    seo_des: editModel.type_des,
  }))

  const isEdit = computed(() => Number(route.query.id || 0) > 0)
  const isVod = computed(() => Number(editModel.type_mid) === 1)
  // 分类呈现形态（type.extend.layout）只对文章/小说（mid=2）生效；空值 = 跟随父级
  const isArtType = computed(() => Number(editModel.type_mid) === 2)
  const layoutOptions = computed(() => [
    { value: '', label: t('views.type.info.layoutInherit') },
    { value: 'cover', label: t('views.type.info.layoutCover') },
    { value: 'text', label: t('views.type.info.layoutText') },
  ])
  /** 已有子分类时模块与父分类都不能改，避免子分类的模块跟父级不一致 */
  const midLocked = computed(() => isEdit.value && typeHasChildren(typeList.value, editModel.type_id))
  const parentOptions = computed(() =>
    typeParentOptions(typeList.value, { type_id: editModel.type_id, type_mid: editModel.type_mid }),
  )
  const extendKeys = computed(() => Object.keys(extendData.extend || {}))
  const extendFormKeys = computed(() => typeExtendFormKeys(editModel.type_mid))
  /** 独立封面比例：真输入框 + 预设快捷；空=继承；blur 约分落库 w-h；非法不落库并回显已存值 */
  const coverRatioDraft = ref('')
  function coverTokenToDisplay(token: string): string {
    const t = String(token ?? '').trim()
    if (!t) return ''
    return t.includes('-') ? t.replace('-', ':') : t
  }
  function syncCoverRatioDraftFromModel() {
    coverRatioDraft.value = coverTokenToDisplay(String(editModel.type_extend.cover || ''))
  }
  watch(
    () => editModel.type_extend.cover,
    () => {
      syncCoverRatioDraftFromModel()
    },
    { immediate: true },
  )
  function onCoverRatioClear() {
    delete editModel.type_extend.cover
    coverRatioDraft.value = ''
  }
  function onCoverRatioBlur() {
    const q = String(coverRatioDraft.value ?? '').trim()
    if (!q) {
      delete editModel.type_extend.cover
      coverRatioDraft.value = ''
      return
    }
    const wh = parseCoverRatioWh(q)
    if (!wh) {
      // 非法：不落库，回显已存合法值（或空）
      syncCoverRatioDraftFromModel()
      return
    }
    editModel.type_extend.cover = `${wh[0]}-${wh[1]}`
    coverRatioDraft.value = `${wh[0]}:${wh[1]}`
  }
  function applyCoverPreset(value: string) {
    const wh = parseCoverRatioWh(value)
    if (!wh) return
    editModel.type_extend.cover = `${wh[0]}-${wh[1]}`
    coverRatioDraft.value = `${wh[0]}:${wh[1]}`
  }
  const coverOrientHint = computed(() => {
    const orient = coverOrientFromRatio(String(editModel.type_extend.cover || ''))
    if (orient === 'h') return t('views.type.info.coverOrientH')
    if (orient === 'v') return t('views.type.info.coverOrientV')
    return ''
  })
  const pageTitle = computed(() => {
    if (isEdit.value) return t('views.type.info.editCategory')
    if (Number(route.query.pid || 0) > 0) return t('views.type.info.kcc17b5')
    return t('views.type.info.addCategory')
  })

  function extendLabel(key: string) {
    return EXTEND_LABELS.value[key] || key
  }

  function goBack() {
    router.push(`${typeRouteBase(route.meta?.moduleKey)}/type/index`)
  }

  async function loadExtend(typeId: number) {
    extendLoading.value = true
    try {
      const data = await fetchTypeExtend(typeId)
      extendData.mid = data.mid
      extendData.extend = data.extend || {}
    } catch {
      extendData.mid = 0
      extendData.extend = {}
    } finally {
      extendLoading.value = false
    }
  }

  async function load() {
    const id = Number(route.query.id || 0)
    const pid = Number(route.query.pid || 0)
    const mid = Number(route.query.mid || 0)
    loading.value = true
    try {
      const [data, types] = await Promise.all([
        fetchTypeInfo(id > 0 ? { id } : { pid: pid || undefined }),
        fetchTypeList().catch(() => ({ list: [] })),
      ])
      typeList.value = types.list || []
      i18nOriginal = {}
      i18nModel.value = {}
      extendData.mid = 0
      extendData.extend = {}
      if (id > 0) {
        applyTypeInfo(editModel, data.info || {})
        syncCoverRatioDraftFromModel()
        i18nOriginal = normalizeI18n('type', data.i18n)
        i18nModel.value = cloneI18n(i18nOriginal)
        await loadExtend(id)
      } else {
        applyTypeInfo(editModel, { ...(data.info || {}), type_id: 0, type_pid: pid })
        syncCoverRatioDraftFromModel()
        if (mid > 0) editModel.type_mid = mid
        applyTypeTplDefaults(editModel, editModel.type_mid)
      }
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  function onMidChange(mid: number) {
    applyTypeTplDefaults(editModel, mid)
    if (Number(editModel.type_pid) > 0) editModel.type_pid = 0
  }

  async function saveI18n() {
    if (!editModel.type_id) return
    const changed = changedI18n('type', i18nOriginal, i18nModel.value)
    if (!Object.keys(changed).length) {
      message.info(t('views.type.info.languageNoChange'))
      return
    }
    i18nSaving.value = true
    try {
      for (const [lang, entry] of Object.entries(changed)) {
        await saveTypeI18n(editModel.type_id, lang, {
          name: String(entry.name ?? ''),
          seo_key: String(entry.seo_key ?? ''),
          seo_des: String(entry.seo_des ?? ''),
          seo_title: String(entry.seo_title ?? ''),
        })
        i18nOriginal = { ...i18nOriginal, [lang]: cloneI18n({ [lang]: entry })[lang] }
      }
      message.success(t('views.type.info.languageAlreadySave'))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      i18nSaving.value = false
    }
  }

  async function submit() {
    if (!String(editModel.type_name || '').trim()) {
      message.warning(t('views.type.info.pleaseFillName'))
      return
    }
    // 保存前先把手输比例规范化进 model（避免未 blur 就点保存）
    onCoverRatioBlur()
    Object.assign(editModel, withTypeTplDefaults(editModel))
    saving.value = true
    try {
      await saveType({ ...editModel })
      message.success(t('views.common.saveSuccess'))
      goBack()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  onMounted(load)

  watch(
    () => [route.query.id, route.query.pid, route.query.mid],
    () => {
      activeTab.value = 'base'
      load()
    },
  )
</script>

<style lang="less" scoped>
  .mac-type-info__footer {
    margin-top: 16px;
    padding-top: 16px;
    border-top: 1px solid #f0f0f0;
  }

  .mac-type__extend-block {
    margin-bottom: 16px;
  }

  .mac-type__extend-title {
    font-weight: 600;
    margin-bottom: 8px;
  }

  .mac-type__cover-presets {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-top: 8px;
  }

  .mac-type__cover-preset {
    appearance: none;
    border: 1px solid #d9d9d9;
    background: #fff;
    color: rgba(0, 0, 0, 0.88);
    border-radius: 4px;
    padding: 0 8px;
    height: 24px;
    line-height: 22px;
    font-size: 12px;
    cursor: pointer;
  }

  .mac-type__cover-preset:hover {
    border-color: #1677ff;
    color: #1677ff;
  }

  .mac-type__cover-preset.is-active {
    border-color: #1677ff;
    background: #e6f4ff;
    color: #1677ff;
  }

  .mac-type__cover-hint {
    margin-top: 6px;
    color: rgba(0, 0, 0, 0.45);
    font-size: 12px;
    line-height: 1.5;
  }
</style>
