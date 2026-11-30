<template>
  <MacPageShell
    :loading="loading"
    :saving="saving"
    wide
    v-model:primary-tab="activeTab"
    :primary-tabs="primaryTabs"
    @save="save"
    @reset="load"
  >
    <template v-if="activeTab === 'acc_collect'">
      <a-form layout="vertical">
        <a-form-item
          :label="$t('views.system.configcollect.pageIntervalSeconds')"
          :extra="$t('views.system.configcollect.pageIntervalSecondsTip')"
        >
          <a-input-number
            :value="numberField(cv.page_interval_seconds)"
            @update:value="(v) => (cv.page_interval_seconds = toNumberOrNull(v))"
            :precision="0"
            data-testid="collect-page-interval-seconds"
          />
        </a-form-item>
        <!-- ：照 v10 `configcollect.html` 七个类型页签 + 采集词库页签，字段、顺序、文案同 v10 -->
        <a-tabs v-model:activeKey="collectTab">
          <a-tab-pane v-for="tab in COLLECT_TABS" :key="tab" :tab="v10(`tab_${tab}`)">
            <a-form-item :label="v10('status')">
              <a-radio-group v-model:value="cv[`status_${tab}`]" :data-testid="`cfg-status_${tab}`">
                <a-radio :value="0">{{ v10('reviewedNot') }}</a-radio>
                <a-radio :value="1">{{ v10('reviewed') }}</a-radio>
              </a-radio-group>
            </a-form-item>
            <a-form-item v-for="pair in rangePairs(tab)" :key="pair.label" :label="v10(pair.label)">
              <a-space>
                <a-input-number
                  :value="numberField(cv[pair.start])"
                  @update:value="(v) => (cv[pair.start] = toNumberOrNull(v))"
                  :precision="0"
                  :placeholder="v10('minVal')"
                  :data-testid="`cfg-${pair.start}`"
                />
                <span>-</span>
                <a-input-number
                  :value="numberField(cv[pair.end])"
                  @update:value="(v) => (cv[pair.end] = toNumberOrNull(v))"
                  :precision="0"
                  :placeholder="v10('maxVal')"
                  :data-testid="`cfg-${pair.end}`"
                />
              </a-space>
            </a-form-item>
            <a-form-item v-for="sw in switches(tab)" :key="sw.key" :label="v10(sw.label)" :extra="sw.tip ? v10(sw.tip) : undefined">
              <a-switch :checked="cv[sw.key] === true" :data-testid="`cfg-${sw.key}`" @update:checked="(v) => (cv[sw.key] = v === true)" />
            </a-form-item>
            <a-form-item v-if="tab === 'vod'" :label="v10('urlrole')" :extra="v10('urlroleTip')">
              <a-radio-group v-model:value="cv.urlrole" data-testid="cfg-urlrole">
                <a-radio :value="0">{{ v10('replace') }}</a-radio>
                <a-radio :value="1">{{ v10('merge') }}</a-radio>
              </a-radio-group>
            </a-form-item>
            <a-form-item :label="v10('inrule')" :extra="inruleTip(tab)">
              <a-checkbox-group
                v-model:value="collectUi.rules[tab].inrule"
                :options="ruleOptions(COLLECT_INRULE[tab])"
                :data-testid="`cfg-ingest_inrule_${tab}`"
              />
            </a-form-item>
            <a-form-item :label="v10('uprule')" :extra="v10('rulesGlobalTip')">
              <a-checkbox-group
                v-model:value="collectUi.rules[tab].uprule"
                :options="ruleOptions(COLLECT_UPRULE[tab])"
                :data-testid="`cfg-ingest_uprule_${tab}`"
              />
            </a-form-item>
            <a-form-item :label="v10('filter')" :extra="v10('filterTip')">
              <a-input
                :value="textField(cv[`filter_${tab}`])"
                :data-testid="`cfg-filter_${tab}`"
                @update:value="(v) => (cv[`filter_${tab}`] = v)"
              />
            </a-form-item>
          </a-tab-pane>
          <a-tab-pane key="words" :tab="v10('wordsTab')">
            <p class="mac-sys-form__tip mac-collect__pre">{{ v10('wordsTip') }}</p>
            <a-form-item v-for="key in COLLECT_WORDS_KEYS" :key="key" :label="v10(key)">
              <a-textarea :value="textField(cv[key])" :rows="5" :data-testid="`cfg-${key}`" @update:value="(v) => (cv[key] = v)" />
            </a-form-item>
          </a-tab-pane>
        </a-tabs>
      </a-form>
    </template>

    <template v-else-if="activeTab === 'acc_legacy'">
      <a-tabs v-model:activeKey="legacyType">
        <a-tab-pane v-for="mod in LEGACY_TYPES" :key="mod" :tab="$t(`views.system.configcollect.legacyTypes.${mod}`)">
          <a-form layout="vertical">
            <a-form-item :label="$t('views.system.configcollect.legacyStatus')">
              <a-radio-group
                v-model:value="legacyUi[mod].status"
                :data-testid="`legacy-status-${mod}`"
              >
                <a-radio :value="false">{{ $t('components.configFields.close') }}</a-radio>
                <a-radio :value="true">{{ $t('components.configFields.open') }}</a-radio>
              </a-radio-group>
            </a-form-item>
            <a-form-item :label="$t('views.system.configcollect.legacyCharge')">
              <a-radio-group
                v-model:value="legacyUi[mod].charge"
                :data-testid="`legacy-charge-${mod}`"
              >
                <a-radio :value="false">{{ $t('components.configFields.close') }}</a-radio>
                <a-radio :value="true">{{ $t('components.configFields.open') }}</a-radio>
              </a-radio-group>
            </a-form-item>
            <a-form-item :label="$t('views.system.configcollect.legacyAuth')">
              <a-textarea
                v-model:value="legacyUi[mod].auth"
                :rows="2"
                :disabled="!legacyUi[mod].charge"
                :placeholder="$t('views.system.configcollect.legacyAuthPlaceholder')"
                :data-testid="`legacy-auth-${mod}`"
              />
              <p class="mac-sys-form__tip">{{ $t('views.system.configcollect.legacyAuthTip') }}</p>
            </a-form-item>
            <a-form-item :label="$t('views.system.configcollect.legacyDatafilter')">
              <a-textarea
                v-model:value="legacyUi[mod].datafilter"
                :rows="3"
                :placeholder="$t('views.system.configcollect.legacyDatafilterPlaceholder')"
                :data-testid="`legacy-datafilter-${mod}`"
              />
              <p class="mac-sys-form__tip">{{ $t('views.system.configcollect.legacyDatafilterTip') }}</p>
            </a-form-item>
            <a-form-item :label="$t('views.system.configcollect.legacyImgurl')">
              <a-input
                v-model:value="legacyUi[mod].imgurl"
                placeholder="https://img.example.com/"
                :data-testid="`legacy-imgurl-${mod}`"
              />
              <p class="mac-sys-form__tip">{{ $t('views.system.configcollect.legacyImgurlTip') }}</p>
            </a-form-item>
            <a-form-item :label="$t('views.system.configcollect.legacyCachetime')">
              <a-input-number
                v-model:value="legacyUi[mod].cachetime"
                :min="0"
                :precision="0"
                style="width: 160px"
                :data-testid="`legacy-cachetime-${mod}`"
              />
              <p class="mac-sys-form__tip">{{ $t('views.system.configcollect.legacyCachetimeTip') }}</p>
            </a-form-item>
            <a-form-item :label="$t('views.system.configcollect.legacyPagesize')">
              <a-input-number
                v-model:value="legacyUi[mod].pagesize"
                :min="1"
                :precision="0"
                style="width: 160px"
                :data-testid="`legacy-pagesize-${mod}`"
              />
              <p class="mac-sys-form__tip">{{ $t('views.system.configcollect.legacyPagesizeTip') }}</p>
            </a-form-item>
            <a-form-item v-if="LEGACY_TYPEFILTER_MIDS[mod]" :label="$t('views.system.configcollect.legacyTypefilter')">
              <MacTypePicker
                v-model="legacyUi[mod].typefilter"
                :mid="LEGACY_TYPEFILTER_MIDS[mod]"
                multiple
                block
                :input-test-id="`legacy-typefilter-${mod}`"
              />
              <p class="mac-sys-form__tip">{{ $t('views.system.configcollect.legacyTypefilterTip') }}</p>
            </a-form-item>
            <a-form-item v-if="mod === 'vod'" :label="$t('views.system.configcollect.legacyDetailIncHits')">
              <a-radio-group v-model:value="legacyDetailIncHits" data-testid="legacy-detail-inc-hits">
                <a-radio :value="false">{{ $t('components.configFields.close') }}</a-radio>
                <a-radio :value="true">{{ $t('components.configFields.open') }}</a-radio>
              </a-radio-group>
              <p class="mac-sys-form__tip">{{ $t('views.system.configcollect.legacyDetailIncHitsTip') }}</p>
            </a-form-item>
            <a-form-item v-if="mod === 'vod'" :label="$t('views.system.configcollect.legacyFrom')">
              <a-input
                v-model:value="legacyFrom"
                :placeholder="$t('views.system.configcollect.legacyFromPlaceholder')"
                data-testid="legacy-from-vod"
              />
              <p class="mac-sys-form__tip">{{ $t('views.system.configcollect.legacyFromTip') }}</p>
            </a-form-item>
          </a-form>
        </a-tab-pane>
      </a-tabs>

      <a-divider>{{ $t('views.system.configcollect.legacyReceiveDivider') }}</a-divider>
      <a-form layout="vertical" class="mac-collect__legacy-receive">
        <a-form-item :label="$t('views.system.configcollect.legacyReceiveStatus')">
          <a-radio-group v-model:value="legacyReceiveStatus" data-testid="legacy-receive-status">
            <a-radio :value="false">{{ $t('components.configFields.close') }}</a-radio>
            <a-radio :value="true">{{ $t('components.configFields.open') }}</a-radio>
          </a-radio-group>
          <p class="mac-sys-form__tip">{{ $t('views.system.configcollect.legacyReceiveStatusTip') }}</p>
        </a-form-item>
        <a-form-item :label="$t('views.system.configcollect.legacyReceivePass')">
          <a-input-password
            v-model:value="legacyReceivePass"
            autocomplete="new-password"
            :placeholder="$t('views.system.configcollect.legacyReceivePassPlaceholder')"
            data-testid="legacy-receive-pass"
          />
          <p class="mac-sys-form__tip">{{ $t('views.system.configcollect.legacyReceivePassTip') }}</p>
        </a-form-item>
      </a-form>

      <a-divider>{{ $t('views.system.configcollect.legacyPublicapiDivider') }}</a-divider>
      <a-form layout="vertical" class="mac-collect__legacy-publicapi">
        <p class="mac-sys-form__tip">{{ $t('views.system.configcollect.legacyPublicapiTip') }}</p>
        <a-form-item :label="$t('views.system.configcollect.legacyStatus')">
          <a-radio-group v-model:value="legacyPublicapi.status" data-testid="legacy-publicapi-status">
            <a-radio :value="false">{{ $t('components.configFields.close') }}</a-radio>
            <a-radio :value="true">{{ $t('components.configFields.open') }}</a-radio>
          </a-radio-group>
        </a-form-item>
        <a-form-item :label="$t('views.system.configcollect.legacyCharge')">
          <a-radio-group v-model:value="legacyPublicapi.charge" data-testid="legacy-publicapi-charge">
            <a-radio :value="false">{{ $t('components.configFields.close') }}</a-radio>
            <a-radio :value="true">{{ $t('components.configFields.open') }}</a-radio>
          </a-radio-group>
        </a-form-item>
        <a-form-item :label="$t('views.system.configcollect.legacyAuth')">
          <a-textarea
            v-model:value="legacyPublicapi.auth"
            :rows="2"
            :placeholder="$t('views.system.configcollect.legacyAuthPlaceholder')"
            data-testid="legacy-publicapi-auth"
          />
          <p class="mac-sys-form__tip">{{ $t('views.system.configcollect.legacyAuthTip') }}</p>
        </a-form-item>
      </a-form>
    </template>

    <template v-else-if="activeTab === 'acc_api'">
      <a-tabs v-model:activeKey="apiMod">
        <a-tab-pane v-for="mod in modules" :key="mod.key" :tab="mod.label">
          <a-form layout="vertical">
            <a-form-item :label="$t('views.system.configcollect.k280a2a')">
              <a-switch v-model:checked="provideUi[mod.key].enabled" />
            </a-form-item>
            <a-form-item :label="$t('views.system.configcollect.kcb8caf')">
              <a-switch v-model:checked="provideUi[mod.key].auth" />
            </a-form-item>
            <a-form-item :label="$t('views.system.configcollect.k468e4b')">
              <a-input-password
                v-model:value="provideUi[mod.key].token"
                autocomplete="new-password"
                :placeholder="$t('views.system.configcollect.k5b97bb')"
              />
            </a-form-item>
            <a-form-item :label="$t('views.system.configcollect.cacheMinutes')">
              <a-input-number v-model:value="provideUi[mod.key].cache_minutes" :min="0" :max="1440" style="width: 160px" />
            </a-form-item>
            <a-form-item :label="$t('views.system.configcollect.typeWhitelist')">
              <a-textarea v-model:value="provideUi[mod.key].type_ids" :rows="6" />
            </a-form-item>
          </a-form>
        </a-tab-pane>
      </a-tabs>
    </template>

    <template v-else>
      <a-tabs v-model:activeKey="ingestMod">
        <a-tab-pane v-for="mod in modules" :key="mod.key" :tab="mod.label">
          <a-form layout="vertical">
            <a-form-item :label="$t('views.system.configcollect.k4f1282')">
              <a-input-password v-model:value="provideUi[mod.key].ingest_token" autocomplete="new-password" />
            </a-form-item>
            <a-form-item :label="$t('views.system.configcollect.kec463c')">
              <a-radio-group v-model:value="provideUi[mod.key].ingest_opt">
                <a-radio :value="0">{{ $t('views.system.configcollect.kdf40c6') }}</a-radio>
                <a-radio :value="1">{{ $t('views.system.configcollect.k694c85') }}</a-radio>
                <a-radio :value="2">{{ $t('views.system.configcollect.k80fabd') }}</a-radio>
              </a-radio-group>
            </a-form-item>
          </a-form>
        </a-tab-pane>
      </a-tabs>

      <!-- ：v10「站外入库配置」（`configinterface.html:33-53`）的五个分类转换表，存 `legacy.receive_type_map_<t>` -->
      <a-divider>{{ v10('typeMapDivider') }}</a-divider>
      <p class="mac-sys-form__tip mac-collect__pre">{{ v10('typeMapTip') }}</p>
      <a-form layout="vertical">
        <a-form-item v-for="type in RECEIVE_TYPE_MAP_TYPES" :key="type" :label="v10(`typeMap_${type}`)">
          <a-textarea v-model:value="typeMaps[type]" :rows="6" :data-testid="`cfg-receive_type_map_${type}`" />
        </a-form-item>
      </a-form>
    </template>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { nullableValue, toNumberOrNull } from '@/utils/antdValue'
  import { computed, onMounted, reactive, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import MacTypePicker from '@/components/mac/MacTypePicker.vue'
  import {
    COLLECT_INRULE,
    COLLECT_TAB_FIELDS,
    COLLECT_TABS,
    COLLECT_UPRULE,
    COLLECT_WORDS_KEYS,
    fetchCollectConfig,
    saveCollectConfig,
    type CollectConfigUi,
    type CollectFormValue,
    type CollectRuleOption,
    type CollectTab,
  } from '@/api/collectConfig'
  import {
    fetchProvideConfig,
    saveProvideConfig,
    type ProvideConfigUi,
  } from '@/api/provideConfig'
  import { useI18n } from '@/hooks/useI18n'
  import {
    LEGACY_TYPES,
    LEGACY_TYPEFILTER_MIDS,
    fetchLegacyConfig,
    legacyProvideRow,
    legacyProvidePatch,
    legacySecretPatch,
    type LegacyProvideUi,
    type LegacyType,
  } from '@/api/legacyConfig'

  const { t } = useI18n()

  defineOptions({ name: 'SystemConfigcollectPage' })

  const primaryTabs = computed(() => [
    { id: 'acc_collect', label: t('views.system.configcollect.collectParam') },
    { id: 'acc_api', label: t('views.system.configcollect.k76d600') },
    { id: 'acc_legacy', label: t('views.system.configcollect.legacyTab') },
    { id: 'acc_if', label: t('views.system.configcollect.keb5e9e') },
  ])

  const modules = computed(() => [
    { key: 'vod' as const, label: t('views.system.configcollect.video') },
    { key: 'art' as const, label: t('views.system.configcollect.article') },
    { key: 'manga' as const, label: t('views.system.configcollect.manga') },
  ])

  /** v10 原文案（`views.system.configcollect.v10.*`，取自 v10 九种语言包） */
  function v10(key: string, params?: Record<string, unknown>) {
    return t(`views.system.configcollect.v10.${key}`, params ?? {})
  }

  function ruleOptions(opts: CollectRuleOption[]) {
    return opts.map((o) => ({
      value: o.value,
      disabled: o.fixed,
      label: o.labels.map((l) => (l === 'TAG' ? 'TAG' : v10(`letter.${l}`))).join(' '),
    }))
  }

  function inruleTip(tab: CollectTab) {
    const extra = tab === 'role' ? v10('inruleTipRole') : tab === 'comment' ? v10('inruleTipComment') : ''
    return [extra, v10('rulesGlobalTip')].filter(Boolean).join(' ')
  }

  function rangePairs(tab: CollectTab) {
    const f = COLLECT_TAB_FIELDS[tab]
    const pairs: Array<{ label: string; start: string; end: string }> = []
    if (f.hits) pairs.push({ label: 'hitsRnd', start: `hits_start_${tab}`, end: `hits_end_${tab}` })
    if (f.updown) pairs.push({ label: 'updownRnd', start: `updown_start_${tab}`, end: `updown_end_${tab}` })
    return pairs
  }

  /** 各类型的开关项，顺序照 v10 页面 */
  function switches(tab: CollectTab) {
    const f = COLLECT_TAB_FIELDS[tab]
    const list: Array<{ key: string; label: string; tip?: string }> = []
    if (f.score) list.push({ key: `score_${tab}`, label: 'scoreRnd' })
    if (f.pic) list.push({ key: `sync_pic_${tab}`, label: 'syncPic' })
    if (f.tag) list.push({ key: `tag_${tab}`, label: 'autoTag' })
    if (tab === 'vod') {
      list.push({ key: 'class_filter_vod', label: 'classFilter', tip: 'classFilterTip' })
      list.push({ key: 'psename_vod', label: 'psename', tip: 'psenameTip' })
    }
    if (f.pse) {
      list.push({ key: `psernd_${tab}`, label: 'psernd' })
      list.push({ key: `psesyn_${tab}`, label: 'psesyn' })
    }
    if (tab === 'vod') {
      list.push({ key: 'pseplayer_vod', label: 'pseplayer' })
      list.push({ key: 'psearea_vod', label: 'psearea' })
      list.push({ key: 'pselang_vod', label: 'pselang' })
    }
    return list
  }

  /** v10「站外入库配置」的五个分类转换表（`legacy.receive_type_map_<t>`） */
  const RECEIVE_TYPE_MAP_TYPES = ['vod', 'art', 'actor', 'website', 'manga'] as const
  const typeMaps = reactive<Record<string, string>>({ vod: '', art: '', actor: '', website: '', manga: '' })

  const loading = ref(false)
  const saving = ref(false)
  const activeTab = ref(primaryTabs.value[0].id)
  const collectTab = ref<CollectTab | 'words'>('vod')
  const apiMod = ref('vod')
  const ingestMod = ref('vod')

  /* ── 旧地址兼容（v10「开放API配置」+「站外入库」的 legacy scope 键）── */
  const legacyType = ref<LegacyType>('vod')
  const legacyUi = reactive<Record<LegacyType, LegacyProvideUi>>({
    vod: { status: true, charge: false, auth: '', datafilter: '', imgurl: '', cachetime: 0, pagesize: 20, typefilter: '' },
    art: { status: true, charge: false, auth: '', datafilter: '', imgurl: '', cachetime: 0, pagesize: 20, typefilter: '' },
    actor: { status: true, charge: false, auth: '', datafilter: '', imgurl: '', cachetime: 0, pagesize: 20, typefilter: '' },
    role: { status: true, charge: false, auth: '', datafilter: '', imgurl: '', cachetime: 0, pagesize: 20, typefilter: '' },
    website: { status: true, charge: false, auth: '', datafilter: '', imgurl: '', cachetime: 0, pagesize: 20, typefilter: '' },
    manga: { status: true, charge: false, auth: '', datafilter: '', imgurl: '', cachetime: 0, pagesize: 20, typefilter: '' },
  })
  const legacyFrom = ref('')
  const legacyReceiveStatus = ref(false)
  const legacyReceivePass = ref('')
  const legacyDetailIncHits = ref(true)
  const legacyPublicapi = reactive({ status: true, charge: false, auth: '' })
  let legacyLoaded: Record<string, unknown> = {}

  function applyLegacy(cfg: Record<string, unknown>) {
    legacyLoaded = { ...cfg }
    for (const mod of LEGACY_TYPES) {
      Object.assign(legacyUi[mod], legacyProvideRow(cfg as never, mod))
    }
    legacyFrom.value = String(cfg.from_vod ?? '')
    legacyReceiveStatus.value = Boolean(cfg.receive_status)
    legacyReceivePass.value = String(cfg.receive_pass ?? '')
    legacyDetailIncHits.value = Boolean(cfg.detail_inc_hits)
    legacyPublicapi.status = Boolean(cfg.publicapi_status)
    legacyPublicapi.charge = Boolean(cfg.publicapi_charge)
    legacyPublicapi.auth = String(cfg.publicapi_auth ?? '')
    for (const type of RECEIVE_TYPE_MAP_TYPES) typeMaps[type] = String(cfg[`receive_type_map_${type}`] ?? '')
  }

  function typeMapPatch(): Record<string, unknown> {
    const patch: Record<string, unknown> = {}
    for (const type of RECEIVE_TYPE_MAP_TYPES) {
      const key = `receive_type_map_${type}`
      if (typeMaps[type] !== String(legacyLoaded[key] ?? '')) patch[key] = typeMaps[type]
    }
    return patch
  }

  function legacyPatch(): Record<string, unknown> {
    const patch: Record<string, unknown> = {}
    for (const mod of LEGACY_TYPES) {
      legacyProvidePatch(mod, legacyUi[mod], legacyProvideRow(legacyLoaded as never, mod), patch)
    }
    if (legacyFrom.value !== String(legacyLoaded.from_vod ?? '')) patch.from_vod = legacyFrom.value
    if (legacyReceiveStatus.value !== Boolean(legacyLoaded.receive_status)) {
      patch.receive_status = legacyReceiveStatus.value
    }
    legacySecretPatch('receive_pass', legacyReceivePass.value, String(legacyLoaded.receive_pass ?? ''), patch)
    if (legacyDetailIncHits.value !== Boolean(legacyLoaded.detail_inc_hits)) patch.detail_inc_hits = legacyDetailIncHits.value
    if (legacyPublicapi.status !== Boolean(legacyLoaded.publicapi_status)) patch.publicapi_status = legacyPublicapi.status
    if (legacyPublicapi.charge !== Boolean(legacyLoaded.publicapi_charge)) patch.publicapi_charge = legacyPublicapi.charge
    if (legacyPublicapi.auth !== String(legacyLoaded.publicapi_auth ?? '')) patch.publicapi_auth = legacyPublicapi.auth
    return patch
  }

  const collectUi = reactive<CollectConfigUi>({
    values: {},
    rules: Object.fromEntries(COLLECT_TABS.map((tab) => [tab, { inrule: [], uprule: [] }])) as unknown as CollectConfigUi['rules'],
  })
  const cv = collectUi.values
  // ：`cv` 的值是数字/布尔/文本的联合（见 `v11CollectToUi()`，按字段种类各自确定），绑定到控件时按种类取出。
  const numberField = (v: CollectFormValue) => nullableValue(typeof v === 'number' ? v : null)
  const textField = (v: CollectFormValue) => (typeof v === 'string' ? v : String(v ?? ''))

  const provideUi = reactive<ProvideConfigUi>({
    vod: defaultScope(),
    art: defaultScope(),
    manga: defaultScope(),
  })

  function defaultScope() {
    return {
      enabled: true,
      auth: true,
      token: '',
      ingest_token: '',
      cache_minutes: 5,
      type_ids: '',
      ingest_opt: 0,
    }
  }

  function applyProvide(cfg: ProvideConfigUi) {
    for (const mod of modules.value) {
      Object.assign(provideUi[mod.key], cfg[mod.key])
    }
  }

  async function load() {
    loading.value = true
    try {
      const [c, p, legacy] = await Promise.all([fetchCollectConfig(), fetchProvideConfig(), fetchLegacyConfig()])
      Object.assign(collectUi.values, c.values)
      Object.assign(collectUi.rules, c.rules)
      applyProvide(p)
      applyLegacy(legacy)
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  async function save() {
    saving.value = true
    try {
      if (activeTab.value === 'acc_collect') {
        await saveCollectConfig(collectUi)
      } else if (activeTab.value === 'acc_legacy') {
        const patch = legacyPatch()
        if (!Object.keys(patch).length) {
          message.info(t('views.system.configanalytics.noChange'))
          return
        }
        await import('@/api/legacyConfig').then(({ saveLegacyConfig }) => saveLegacyConfig(patch))
      } else {
        await saveProvideConfig({ ...provideUi })
        if (activeTab.value === 'acc_if') {
          const patch = typeMapPatch()
          if (Object.keys(patch).length) {
            await import('@/api/legacyConfig').then(({ saveLegacyConfig }) => saveLegacyConfig(patch))
          }
        }
      }
      message.success(t('views.common.saveSuccess'))
      await load()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  @import '@/styles/system-config-form.less';

  .mac-collect__pre {
    white-space: pre-line;
  }
</style>
