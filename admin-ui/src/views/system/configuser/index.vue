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
    <template v-if="activeTab === 'user_main'">
      <div class="mac-user-cfg" data-testid="configuser-member-sections">
        <SystemConfigFields
          group-layout="layui-field"
          :sections="userSections"
          :fields="v11UserFields"
          :config="v11Form"
          @update="setV11Val"
        />
        <SystemConfigFields
          group-layout="layui-field"
          :sections="inviteSections"
          :fields="inviteFields"
          :config="inviteForm"
          @update="setInviteVal"
        />
        <SystemConfigFields
          group-layout="layui-field"
          :sections="cashSections"
          :fields="cashFields"
          :config="cashForm"
          @update="setCashVal"
        />
        <SystemConfigFields
          v-if="legacyUserFields.length"
          class="mac-user-cfg__legacy"
          group-layout="layui-field"
          default-group-label="views.system.configuser.sections.legacy"
          :fields="legacyUserFields"
          :config="config"
          disabled
          @update="setVal"
        />
      </div>
    </template>

    <SocialConfigPanel v-else ref="socialRef" />
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { set } from 'lodash-es'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import SystemConfigFields from '@/components/mac/SystemConfigFields.vue'
  import SocialConfigPanel from '@/components/social/SocialConfigPanel.vue'
  import {
    USER_CONFIG_FIELDS,
    type ConfigField,
    type ConfigSectionDef,
  } from '@/composables/useConfigFieldHelpers'
  import {
    fetchAdminConfigScope,
    linesToList,
    listToLines,
    saveAdminConfigScope,
    type V11CashConfig,
    type V11InviteConfig,
    type V11UserConfig,
  } from '@/api/adminScopedConfig'
  import { useI18n } from '@/hooks/useI18n'
  import { duplicateCountsInJson } from '@/utils/inviteMilestoneTiers'

  const { t } = useI18n()

  defineOptions({ name: 'SystemConfiguserPage' })

  const primaryTabs = computed(() => [
    { id: 'user_main', label: t('views.system.configuser.memberParamConfig') },
    { id: 'social', label: t('views.system.configuser.k4049ff') },
  ])

  const activeTab = ref('user_main')
  const socialRef = ref<InstanceType<typeof SocialConfigPanel> | null>(null)
  const loading = ref(false)
  const saving = ref(false)
  const config = ref<Record<string, unknown>>({})

  /**
   * 会员注册与审核走 `config.user`（19R/19M/19N 键已并入 v11 表单）；邀请/提现分别走
   * `invite` / `cash`；`USER_CONFIG_FIELDS` 里尚未接 v11 的项仍留在 legacy 区只读展示。
   */
  const v11Form = reactive<Record<string, unknown>>({
    trysee: '0',
    status: '1',
    reg_open: '1',
    reg_status: '1',
    auth_external_url: '',
    reg_points: '0',
    reg_num: '0',
    filter_wordsText: '',
    reg_verify: '0',
    login_verify: '0',
    reg_phone_sms: '0',
    reg_email_sms: '0',
    email_white_hostsText: '',
    email_black_hostsText: '',
    portrait_status: '1',
    portrait_size: '100x100',
    vod_points_type: '0',
    art_points_type: '0',
    manga_points_type: '0',
  })
  const v11Loaded = ref<Record<string, unknown>>({})

  const boolField = (
    key: string,
    name: string,
    testid: string,
    label: string,
    tip?: string,
    newRow = false,
  ): ConfigField => ({
    key,
    name,
    testid,
    label,
    type: 'radio',
    options: [
      { label: 'components.configFields.close', value: '0' },
      { label: 'components.configFields.open', value: '1' },
    ],
    ...(tip ? { tip } : {}),
    ...(newRow ? { newRow } : {}),
  })

  /** 与主题配置同款 fieldset 分块（legend 文案见 views.system.configuser.sections.*） */
  const userSections = computed<ConfigSectionDef[]>(() => [
    {
      id: 'module_reg',
      label: 'views.system.configuser.sections.moduleReg',
      keys: ['status', 'reg_open', 'reg_status', 'auth_external_url'],
    },
    {
      id: 'reg_rules',
      label: 'views.system.configuser.sections.regRules',
      keys: ['reg_points', 'reg_num', 'filter_wordsText'],
    },
    {
      id: 'verify',
      label: 'views.system.configuser.sections.verify',
      keys: [
        'reg_verify',
        'login_verify',
        'reg_phone_sms',
        'reg_email_sms',
        'email_white_hostsText',
        'email_black_hostsText',
      ],
    },
    {
      id: 'profile',
      label: 'views.system.configuser.sections.profile',
      keys: ['trysee', 'portrait_status', 'portrait_size'],
    },
    {
      id: 'points',
      label: 'views.system.configuser.sections.points',
      keys: ['vod_points_type', 'art_points_type', 'manga_points_type'],
    },
  ])

  const inviteSections = computed<ConfigSectionDef[]>(() => [
    {
      id: 'invite',
      label: 'views.system.configuser.sections.invite',
      keys: ['invite_reg_points', 'invite_visit_points', 'invite_visit_daily_limit', 'invite_reward'],
    },
  ])

  const cashSections = computed<ConfigSectionDef[]>(() => [
    {
      id: 'cash',
      label: 'views.system.configuser.sections.cash',
      keys: ['cash_status', 'cash_ratio', 'cash_min'],
    },
  ])

  const v11UserFields = computed<ConfigField[]>(() => [
    boolField('status', 'status', 'user-config-status', t('components.configFields.memberModule')),
    boolField('reg_open', 'reg_open', 'user-config-reg-open', t('components.configFields.userRegOpen'), undefined, true),
    boolField(
      'reg_status',
      'reg_status',
      'user-config-reg-status',
      t('components.configFields.userRegStatus'),
      t('components.configFields.userRegStatusTip'),
      true,
    ),
    {
      key: 'auth_external_url',
      name: 'auth_external_url',
      testid: 'user-config-auth-external-url',
      label: t('components.configFields.userAuthExternalUrl'),
      type: 'text',
      tip: t('components.configFields.userAuthExternalUrlTip'),
      newRow: true,
    },
    {
      key: 'reg_points',
      name: 'reg_points',
      testid: 'user-config-reg-points',
      label: t('components.configFields.userRegPoints'),
      type: 'text',
      tip: t('components.configFields.userRegPointsTip'),
      newRow: true,
    },
    {
      key: 'reg_num',
      name: 'reg_num',
      testid: 'user-config-reg-num',
      label: t('components.configFields.perIpLimit'),
      type: 'text',
      tip: t('components.configFields.userRegNumTip'),
    },
    {
      key: 'filter_wordsText',
      name: 'filter_words',
      testid: 'user-config-filter-words',
      label: t('components.configFields.usernameFilter'),
      type: 'textarea',
      rows: 4,
      tip: t('components.configFields.usernameFilterTip'),
      newRow: true,
    },
    boolField('reg_verify', 'reg_verify', 'user-config-reg-verify', t('components.configFields.userRegVerify'), undefined, true),
    boolField(
      'login_verify',
      'login_verify',
      'user-config-login-verify',
      t('components.configFields.userLoginVerify'),
      undefined,
      true,
    ),
    boolField('reg_phone_sms', 'reg_phone_sms', 'user-config-reg-phone-sms', t('components.configFields.userRegPhoneSms'), undefined, true),
    boolField('reg_email_sms', 'reg_email_sms', 'user-config-reg-email-sms', t('components.configFields.userRegEmailSms'), undefined, true),
    {
      key: 'email_white_hostsText',
      name: 'email_white_hosts',
      testid: 'user-config-email-white',
      label: t('components.configFields.userEmailWhiteHosts'),
      type: 'textarea',
      rows: 3,
      tip: t('components.configFields.userEmailWhiteHostsTip'),
      newRow: true,
    },
    {
      key: 'email_black_hostsText',
      name: 'email_black_hosts',
      testid: 'user-config-email-black',
      label: t('components.configFields.userEmailBlackHosts'),
      type: 'textarea',
      rows: 3,
      tip: t('components.configFields.userEmailBlackHostsTip'),
      newRow: true,
    },
    {
      key: 'trysee',
      name: 'trysee',
      testid: 'user-config-trysee',
      label: t('components.configFields.trySeeDuration'),
      type: 'text',
      tip: t('components.configFields.userTryseeTip'),
      newRow: true,
    },
    boolField('portrait_status', 'portrait_status', 'user-config-portrait-status', t('components.configFields.avatarUpload'), undefined, true),
    {
      key: 'portrait_size',
      name: 'portrait_size',
      testid: 'user-config-portrait-size',
      label: t('components.configFields.userPortraitSize'),
      type: 'text',
      tip: t('components.configFields.userPortraitSizeTip'),
    },
    {
      key: 'vod_points_type',
      name: 'vod_points_type',
      testid: 'user-config-vod-points-type',
      label: t('components.configFields.vodChargeMethod'),
      type: 'radio',
      options: [
        { label: t('components.configFields.perEpisode'), value: '0' },
        { label: t('components.configFields.perData'), value: '1' },
      ],
      newRow: true,
    },
    {
      key: 'art_points_type',
      name: 'art_points_type',
      testid: 'user-config-art-points-type',
      label: t('components.configFields.artChargeMethod'),
      type: 'radio',
      options: [
        { label: t('components.configFields.perPage'), value: '0' },
        { label: t('components.configFields.perData'), value: '1' },
      ],
      newRow: true,
    },
    {
      key: 'manga_points_type',
      name: 'manga_points_type',
      testid: 'user-config-manga-points-type',
      label: t('components.configFields.mangaPointsDeduct'),
      type: 'radio',
      options: [
        { label: t('components.configFields.byChapterDeduct'), value: '0' },
        { label: t('components.configFields.byVolumeDeduct'), value: '1' },
      ],
      newRow: true,
    },
  ])

  /**
   * 邀请积分 + 三级分销 + 邀请人数里程碑（`config.invite` 整组，阶段 19I-1/19I-2）。
   * 比例与开关走普通字段，档位表由 `invite-reward` 区块渲染成 v10 那套表格。
   */
  const inviteForm = reactive<Record<string, unknown>>({
    invite_reg_points: '0',
    invite_visit_points: '0',
    invite_visit_daily_limit: '1',
    reward_status: '0',
    reward_ratio: '0',
    reward_ratio_2: '0',
    reward_ratio_3: '0',
    milestone_status: '0',
    milestone_tiers: '[]',
  })
  const inviteLoaded = ref<Record<string, unknown>>({})

  const inviteFields = computed<ConfigField[]>(() => [
    {
      key: 'invite_reg_points',
      name: 'invite_reg_points',
      testid: 'invite-reg-points',
      label: t('components.configFields.userInviteRegPoints'),
      type: 'text',
      tip: t('components.configFields.userInviteRegPointsTip'),
    },
    {
      key: 'invite_visit_points',
      name: 'invite_visit_points',
      testid: 'invite-visit-points',
      label: t('components.configFields.userInviteVisitPoints'),
      type: 'text',
      tip: t('components.configFields.userInviteVisitPointsTip'),
      newRow: true,
    },
    {
      key: 'invite_visit_daily_limit',
      name: 'invite_visit_daily_limit',
      testid: 'invite-visit-limit',
      label: t('components.configFields.userInviteVisitNum'),
      type: 'text',
      tip: t('components.configFields.userInviteVisitNumTip'),
    },
    {
      key: 'invite_reward',
      name: 'invite_reward',
      testid: 'invite-reward-panel',
      label: t('components.configFields.inviteRewardPanel'),
      type: 'invite-reward',
      tip: t('components.configFields.inviteTiersTip'),
    },
  ])

  /**
   * 提现（`config.cash`，阶段 11E）：`CashService::apply()` 判总开关与门槛、按比例
   * 折算积分。v10 把这三个键放在会员参数里，这里保持同位置。
   */
  const cashForm = reactive<Record<string, unknown>>({
    cash_status: '0',
    cash_ratio: '10',
    cash_min: '100',
  })
  const cashLoaded = ref<Record<string, unknown>>({})

  const cashFields = computed<ConfigField[]>(() => [
    boolField('cash_status', 'cash_status', 'cash-status', t('components.configFields.withdrawStatus'), undefined, true),
    {
      key: 'cash_ratio',
      name: 'cash_ratio',
      testid: 'cash-ratio',
      label: t('components.configFields.payScale'),
      type: 'text',
      tip: t('components.configFields.userCashRatioTip'),
      newRow: true,
    },
    {
      key: 'cash_min',
      name: 'cash_min',
      testid: 'cash-min',
      label: t('components.configFields.userCashMin'),
      type: 'text',
      tip: t('components.configFields.userCashMinTip'),
    },
  ])

  /**
   * v11 已接的键（`config.user`）不在遗留区重复渲染——否则同一个概念会出两个
   * 控件，其中一个（走 v10 接口的那个）在 v11 后端上是空操作，容易误以为没保存。
   */
  const V11_BACKED_USER_KEYS = [
    'user.status',
    'user.reg_open',
    'user.reg_status',
    'user.auth_external_url',
    'user.reg_points',
    'user.reg_num',
    'user.filter_words',
    'user.trysee',
    'user.reg_verify',
    'user.login_verify',
    'user.reg_phone_sms',
    'user.reg_email_sms',
    'user.email_white_hosts',
    'user.email_black_hosts',
    'user.portrait_status',
    'user.portrait_size',
    'user.vod_points_type',
    'user.art_points_type',
    'user.manga_points_type',
    'user.cash_status',
    'user.cash_ratio',
    'user.cash_min',
  ]
  const legacyUserFields = computed<ConfigField[]>(() =>
    USER_CONFIG_FIELDS.filter((f) => !V11_BACKED_USER_KEYS.includes(f.key)),
  )

  function setVal(key: string, value: unknown) {
    set(config.value, key, value)
  }

  function setV11Val(key: string, value: unknown) {
    v11Form[key] = value
  }

  function setInviteVal(key: string, value: unknown) {
    inviteForm[key] = value
  }

  function setCashVal(key: string, value: unknown) {
    cashForm[key] = value
  }

  function userToUi(data: V11UserConfig): Record<string, unknown> {
    return {
      trysee: String(data.trysee),
      status: data.status ? '1' : '0',
      reg_open: data.reg_open ? '1' : '0',
      reg_status: data.reg_status ? '1' : '0',
      auth_external_url: String(data.auth_external_url ?? ''),
      reg_points: String(data.reg_points),
      reg_num: String(data.reg_num),
      filter_wordsText: listToLines(data.filter_words),
      reg_verify: data.reg_verify ? '1' : '0',
      login_verify: data.login_verify ? '1' : '0',
      reg_phone_sms: data.reg_phone_sms ? '1' : '0',
      reg_email_sms: data.reg_email_sms ? '1' : '0',
      email_white_hostsText: listToLines(data.email_white_hosts),
      email_black_hostsText: listToLines(data.email_black_hosts),
      portrait_status: data.portrait_status ? '1' : '0',
      portrait_size: String(data.portrait_size ?? ''),
      vod_points_type: data.vod_points_type ? '1' : '0',
      art_points_type: data.art_points_type ? '1' : '0',
      manga_points_type: data.manga_points_type ? '1' : '0',
    }
  }

  /** 只提交改动过的键；布尔转 boolean、数值转 number、名单转 string[] */
  function userToPatch(
    current: Record<string, unknown>,
    baseline: Record<string, unknown>,
  ): Partial<V11UserConfig> {
    const patch: Partial<V11UserConfig> = {}
    for (const key of [
      'status',
      'reg_open',
      'reg_status',
      'reg_verify',
      'login_verify',
      'reg_phone_sms',
      'reg_email_sms',
      'portrait_status',
      'vod_points_type',
      'art_points_type',
      'manga_points_type',
    ] as const) {
      if (current[key] !== baseline[key]) patch[key] = String(current[key]) === '1'
    }
    for (const key of ['trysee', 'reg_points', 'reg_num'] as const) {
      if (current[key] !== baseline[key]) patch[key] = Number(current[key] || 0)
    }
    if (current.filter_wordsText !== baseline.filter_wordsText) {
      patch.filter_words = linesToList(String(current.filter_wordsText || ''))
    }
    if (current.email_white_hostsText !== baseline.email_white_hostsText) {
      patch.email_white_hosts = linesToList(String(current.email_white_hostsText || ''))
    }
    if (current.email_black_hostsText !== baseline.email_black_hostsText) {
      patch.email_black_hosts = linesToList(String(current.email_black_hostsText || ''))
    }
    if (current.portrait_size !== baseline.portrait_size) {
      patch.portrait_size = String(current.portrait_size ?? '')
    }
    if (current.auth_external_url !== baseline.auth_external_url) {
      patch.auth_external_url = String(current.auth_external_url ?? '')
    }
    return patch
  }

  async function loadV11User() {
    const data = await fetchAdminConfigScope<V11UserConfig>('user')
    const ui = userToUi(data)
    Object.assign(v11Form, ui)
    v11Loaded.value = { ...ui }
  }

  function inviteToUi(data: V11InviteConfig): Record<string, unknown> {
    return {
      invite_reg_points: String(data.invite_reg_points),
      invite_visit_points: String(data.invite_visit_points),
      invite_visit_daily_limit: String(data.invite_visit_daily_limit),
      reward_status: data.reward_status ? '1' : '0',
      reward_ratio: String(data.reward_ratio),
      reward_ratio_2: String(data.reward_ratio_2),
      reward_ratio_3: String(data.reward_ratio_3),
      milestone_status: data.milestone_status ? '1' : '0',
      milestone_tiers: data.milestone_tiers || '[]',
    }
  }

  function inviteInt(key: string): number {
    const n = Number(inviteForm[key])
    return Number.isInteger(n) && n > 0 ? n : 0
  }

  /** 只提交改动过的键；布尔转 boolean、数值转 number、档位表按规范 JSON 原样提交 */
  function inviteToPatch(
    current: Record<string, unknown>,
    baseline: Record<string, unknown>,
  ): Partial<V11InviteConfig> {
    const patch: Partial<V11InviteConfig> = {}
    for (const key of ['reward_status', 'milestone_status'] as const) {
      if (current[key] !== baseline[key]) patch[key] = String(current[key]) === '1'
    }
    for (const key of [
      'invite_reg_points',
      'invite_visit_points',
      'invite_visit_daily_limit',
      'reward_ratio',
      'reward_ratio_2',
      'reward_ratio_3',
    ] as const) {
      if (current[key] !== baseline[key]) patch[key] = inviteInt(key)
    }
    if (current.milestone_tiers !== baseline.milestone_tiers) {
      patch.milestone_tiers = String(current.milestone_tiers || '[]')
    }
    return patch
  }

  /**
   * 后端对越界整数一律 422（错误信息只到 `validation_failed` 一级），所以先在前端
   * 把会踩红线的取值挑出来说清楚：提成比例 0-100、访问次数最小 1、提现兑换比例与
   * 最低提现最小 1。档位表的邀请人数重复由区块自己标红，这里再挡一次保存。
   */
  function inviteInvalid(): string {
    for (const key of ['reward_ratio', 'reward_ratio_2', 'reward_ratio_3'] as const) {
      const n = Number(inviteForm[key])
      if (!Number.isInteger(n) || n < 0 || n > 100) return t('views.system.configuser.inviteRatioRange')
    }
    if (inviteInt('invite_visit_daily_limit') < 1) return t('views.system.configuser.inviteVisitLimitMin')
    if (duplicateCountsInJson(inviteForm.milestone_tiers).length) {
      return t('components.configFields.inviteTiersDuplicate')
    }
    const ratio = Number(cashForm.cash_ratio)
    if (!Number.isInteger(ratio) || ratio < 1) return t('views.system.configuser.cashPositiveInt')
    if (!/^\d+(\.\d{1,2})?$/.test(String(cashForm.cash_min).trim())) {
      return t('views.system.configuser.cashMinDecimal')
    }
    return ''
  }

  async function loadInvite() {
    const data = await fetchAdminConfigScope<V11InviteConfig>('invite')
    const ui = inviteToUi(data)
    Object.assign(inviteForm, ui)
    inviteLoaded.value = { ...ui }
  }

  function cashToUi(data: V11CashConfig): Record<string, unknown> {
    return {
      cash_status: data.cash_status ? '1' : '0',
      cash_ratio: String(data.cash_ratio),
      cash_min: String(data.cash_min),
    }
  }

  /** 只提交改动过的键；开关转 boolean、两个金额转 number */
  function cashToPatch(
    current: Record<string, unknown>,
    baseline: Record<string, unknown>,
  ): Partial<V11CashConfig> {
    const patch: Partial<V11CashConfig> = {}
    if (current.cash_status !== baseline.cash_status) patch.cash_status = String(current.cash_status) === '1'
    if (current.cash_ratio !== baseline.cash_ratio) {
      const n = Number(current.cash_ratio)
      patch.cash_ratio = Number.isInteger(n) && n > 0 ? n : 0
    }
    if (current.cash_min !== baseline.cash_min) {
      const raw = String(current.cash_min).trim()
      patch.cash_min = /^\d+(\.\d{1,2})?$/.test(raw) ? Number(raw) : 0
    }
    return patch
  }

  async function loadCash() {
    const data = await fetchAdminConfigScope<V11CashConfig>('cash')
    const ui = cashToUi(data)
    Object.assign(cashForm, ui)
    cashLoaded.value = { ...ui }
  }

  async function load() {
    if (activeTab.value === 'social') {
      await socialRef.value?.load()
      return
    }
    loading.value = true
    try {
      await Promise.all([loadV11User(), loadInvite(), loadCash()])
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  async function save() {
    if (activeTab.value === 'social') {
      await socialRef.value?.save()
      return
    }
    const invalid = inviteInvalid()
    if (invalid) {
      message.error(invalid)
      return
    }
    const userPatch = userToPatch(v11Form, v11Loaded.value)
    const invitePatch = inviteToPatch(inviteForm, inviteLoaded.value)
    const cashPatch = cashToPatch(cashForm, cashLoaded.value)
    if (!Object.keys(userPatch).length && !Object.keys(invitePatch).length && !Object.keys(cashPatch).length) {
      message.info(t('views.system.configanalytics.noChange'))
      return
    }
    saving.value = true
    try {
      if (Object.keys(userPatch).length) await saveAdminConfigScope('user', userPatch)
      if (Object.keys(invitePatch).length) await saveAdminConfigScope('invite', invitePatch)
      if (Object.keys(cashPatch).length) await saveAdminConfigScope('cash', cashPatch)
      message.success(t('components.configFields.saveSuccess'))
      await Promise.all([loadV11User(), loadInvite(), loadCash()])
    } catch (e) {
      // 失败不回读：baseline 保持原值，修掉报错再点保存仍会重提交同一批改动
      message.error(e instanceof Error ? e.message : t('components.configFields.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  @import '@/styles/system-config-form.less';

  /* 多块 SystemConfigFields 共用 layui fieldset：去掉 surface 额外顶距，靠 fieldset 间距 */
  .mac-user-cfg {
    :deep(.mac-sys-form__surface + .mac-sys-form__surface) {
      margin-top: 0;
    }
  }

  .mac-user-cfg__legacy {
    margin-top: 0;
  }
</style>
