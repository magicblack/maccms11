<!--
  互动与社交配置面板：原独立页面收敛而来，作为「会员互动」页的第二个 tab（不再占菜单项）。
  保存/重置由宿主页底栏统一驱动，通过 defineExpose 暴露 load / save。
-->
<template>
  <div class="mac-social-panel">
    <a-tabs
      v-model:activeKey="activeScope"
      data-testid="social-config-tabs"
      @change="onScopeChange"
    >
      <template #rightExtra>
        <a-button data-testid="social-data-open-btn" @click="dataOpen = true">{{ $t('components.configFields.socialData') }}</a-button>
      </template>
      <a-tab-pane v-for="scope in SCOPES" :key="scope.key" :tab="t(scope.label)" />
    </a-tabs>

    <div data-testid="social-config-form">
      <SystemConfigFields
        group-layout="layui-field"
        :sections="activeSections"
        :fields="activeFields"
        :config="form"
        @update="setVal"
      />
    </div>

    <!--
      社交数据：关注/私信/动态/分享四个只读列表收敛在这里，用抽屉 + tab 展示。
      它们各自仍是独立数据域，但没必要各占一个菜单项。
    -->
    <a-drawer v-model:open="dataOpen" :title="$t('components.configFields.socialData')" width="1100" destroy-on-close>
      <a-tabs v-model:activeKey="dataTab" destroy-inactive-tab-pane>
        <a-tab-pane key="follow" :tab="$t('components.configFields.followRelation')">
          <FollowPanel v-if="dataTab === 'follow'" />
        </a-tab-pane>
        <a-tab-pane key="pm" :tab="$t('components.configFields.pmRecords')">
          <PmPanel v-if="dataTab === 'pm'" />
        </a-tab-pane>
        <a-tab-pane key="feed" :tab="$t('components.configFields.feedList')">
          <FeedPanel v-if="dataTab === 'feed'" />
        </a-tab-pane>
        <a-tab-pane key="share" :tab="$t('components.configFields.shareLog')">
          <SharePanel v-if="dataTab === 'share'" />
        </a-tab-pane>
        <a-tab-pane key="invite" :tab="$t('components.panels.invite.tab')">
          <InvitePanel v-if="dataTab === 'invite'" />
        </a-tab-pane>
        <a-tab-pane key="reward" :tab="$t('components.panels.reward.tab')">
          <RewardPanel v-if="dataTab === 'reward'" />
        </a-tab-pane>
      </a-tabs>
    </a-drawer>
  </div>
</template>

<script lang="ts" setup>
  import { computed, reactive, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import SystemConfigFields from '@/components/mac/SystemConfigFields.vue'
  import FollowPanel from '@/components/social/FollowPanel.vue'
  import PmPanel from '@/components/social/PmPanel.vue'
  import FeedPanel from '@/components/social/FeedPanel.vue'
  import SharePanel from '@/components/social/SharePanel.vue'
  import InvitePanel from '@/components/social/InvitePanel.vue'
  import RewardPanel from '@/components/social/RewardPanel.vue'
  import type { ConfigField, ConfigSectionDef } from '@/composables/useConfigFieldHelpers'
  import { fetchSocialConfigScope, saveSocialConfigScope, type SocialConfigScope } from '@/api/socialConfig'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'SocialConfigPanel' })

  const { t } = useI18n()

  /** 表单里统一用字符串（与 SystemConfigFields 的取值/回写约定一致），保存时按 kind 还原类型 */
  type Kind = 'bool' | 'number' | 'select' | 'words'

  type FieldDef = {
    key: string
    label: string
    kind: Kind
    min?: number
    max?: number
    /** 额外提示 i18n key；数值字段会与取值范围拼在一起 */
    tip?: string
    options?: { label: string; value: string }[]
  }

  const ON_OFF = [
    { label: 'components.configFields.close', value: '0' },
    { label: 'components.configFields.open', value: '1' },
  ]

  const SCOPES: { key: SocialConfigScope; label: string }[] = [
    { key: 'comment', label: 'components.configFields.scopeComment' },
    { key: 'social', label: 'components.configFields.scopeSensitiveWords' },
    { key: 'gbook', label: 'components.configFields.scopeGbook' },
    { key: 'danmaku', label: 'components.configFields.scopeDanmaku' },
    { key: 'chatroom', label: 'components.configFields.scopeChatroom' },
    { key: 'pm', label: 'components.configFields.scopePm' },
    { key: 'follow', label: 'components.configFields.scopeFollow' },
    { key: 'share', label: 'components.configFields.scopeShare' },
    { key: 'sse', label: 'SSE' },
  ]

  const TAB_FIELDS: Record<SocialConfigScope, FieldDef[]> = {
    comment: [
      { key: 'status', label: 'components.configFields.featureSwitch', kind: 'bool' },
      { key: 'audit', label: 'components.configFields.auditFirst', kind: 'bool' },
      { key: 'login', label: 'components.configFields.loginRequired', kind: 'bool' },
      { key: 'verify', label: 'components.configFields.commentCaptcha', kind: 'bool' },
      { key: 'pagesize', label: 'components.configFields.defaultPagesize', kind: 'number', min: 1, max: 100 },
      { key: 'timespan', label: 'components.configFields.submitIntervalSec', kind: 'number', min: 0, max: 86400 },
      {
        key: 'updown_start',
        label: 'components.configFields.updownStartHour',
        kind: 'number',
        min: 0,
        max: 24,
        tip: 'components.configFields.updownHourTip',
      },
      {
        key: 'updown_end',
        label: 'components.configFields.updownEndHour',
        kind: 'number',
        min: 0,
        max: 24,
        tip: 'components.configFields.updownHourTip',
      },
      { key: 'report_max', label: 'components.configFields.reportMax', kind: 'number', min: 1 },
      { key: 'report_window', label: 'components.configFields.reportWindowSec', kind: 'number', min: 1 },
    ],
    social: [
      {
        key: 'strategy',
        label: 'components.configFields.hitStrategy',
        kind: 'select',
        options: [
          { label: 'components.configFields.rejectSubmit', value: 'reject' },
          { label: 'components.configFields.replaceEqualLen', value: 'replace' },
        ],
      },
      { key: 'words', label: 'components.configFields.scopeSensitiveWords', kind: 'words' },
      // ：v10 不过滤昵称，出厂关闭
      {
        key: 'filter_guest_name',
        label: 'components.configFields.filterGuestName',
        kind: 'bool',
        tip: 'components.configFields.filterGuestNameTip',
      },
    ],
    gbook: [
      { key: 'status', label: 'components.configFields.featureSwitch', kind: 'bool' },
      { key: 'audit', label: 'components.configFields.auditFirst', kind: 'bool' },
      { key: 'login', label: 'components.configFields.loginRequired', kind: 'bool' },
      { key: 'verify', label: 'components.configFields.gbookCaptcha', kind: 'bool' },
      { key: 'pagesize', label: 'components.configFields.defaultPagesize', kind: 'number', min: 1, max: 100 },
      { key: 'timespan', label: 'components.configFields.submitIntervalSec', kind: 'number', min: 0, max: 86400 },
      { key: 'content_max_len', label: 'components.configFields.contentMaxLen', kind: 'number', min: 0, max: 1000 },
      // ：v10 没有，出厂关闭
      {
        key: 'reply_notify',
        label: 'components.configFields.gbookReplyNotify',
        kind: 'bool',
        tip: 'components.configFields.gbookReplyNotifyTip',
      },
      // ：旧入口 api.php/gbook/submit 开关，出厂开启（v10 行为）
      {
        key: 'legacy_submit',
        label: 'components.configFields.gbookLegacySubmit',
        kind: 'bool',
        tip: 'components.configFields.gbookLegacySubmitTip',
      },
    ],
    danmaku: [
      { key: 'status', label: 'components.configFields.featureSwitch', kind: 'bool' },
      { key: 'audit', label: 'components.configFields.auditFirst', kind: 'bool' },
      { key: 'login', label: 'components.configFields.loginRequired', kind: 'bool' },
      { key: 'timespan', label: 'components.configFields.submitIntervalSec', kind: 'number', min: 0, max: 86400 },
      { key: 'max_length', label: 'components.configFields.maxLength', kind: 'number', min: 1, max: 500 },
      { key: 'pull_limit_default', label: 'components.configFields.pullLimitDefault', kind: 'number', min: 1, max: 2000 },
      { key: 'pull_limit_max', label: 'components.configFields.pullLimitMax', kind: 'number', min: 1, max: 2000 },
      { key: 'report_max', label: 'components.configFields.reportMax', kind: 'number', min: 1 },
      { key: 'report_window', label: 'components.configFields.reportWindowSec', kind: 'number', min: 1 },
    ],
    chatroom: [
      { key: 'status', label: 'components.configFields.featureSwitch', kind: 'bool' },
      { key: 'login', label: 'components.configFields.loginRequired', kind: 'bool' },
      { key: 'timespan', label: 'components.configFields.submitIntervalSec', kind: 'number', min: 0, max: 86400 },
      { key: 'max_length', label: 'components.configFields.maxLength', kind: 'number', min: 1, max: 500 },
      { key: 'history_limit_default', label: 'components.configFields.historyLimitDefault', kind: 'number', min: 1, max: 100 },
      { key: 'history_limit_max', label: 'components.configFields.historyLimitMax', kind: 'number', min: 1, max: 100 },
      {
        key: 'retain_days',
        label: 'components.configFields.chatRetainDays',
        kind: 'number',
        min: 0,
        max: 3650,
        tip: 'components.configFields.chatRetainDaysTip',
      },
      { key: 'report_max', label: 'components.configFields.reportMax', kind: 'number', min: 1 },
      { key: 'report_window', label: 'components.configFields.reportWindowSec', kind: 'number', min: 1 },
      { key: 'mute_default_minutes', label: 'components.configFields.muteDefaultMinutes', kind: 'number', min: 1, max: 43200 },
    ],
    pm: [
      { key: 'enabled', label: 'components.configFields.featureSwitch', kind: 'bool' },
      { key: 'rate_max', label: 'components.configFields.rateMax', kind: 'number', min: 1 },
      { key: 'rate_window', label: 'components.configFields.rateWindowSec', kind: 'number', min: 1 },
      { key: 'pagesize', label: 'components.configFields.defaultPagesize', kind: 'number', min: 1, max: 100 },
      { key: 'allow_stranger', label: 'components.configFields.pmAllowStranger', kind: 'bool' },
    ],
    follow: [
      {
        key: 'timespan',
        label: 'components.configFields.submitIntervalSec',
        kind: 'number',
        min: 0,
        max: 86400,
        tip: 'components.configFields.followTimespanTip',
      },
    ],
    share: [{ key: 'timespan', label: 'components.configFields.requestIntervalSec', kind: 'number', min: 0, max: 86400 }],
    sse: [
      { key: 'enabled', label: 'components.configFields.featureSwitch', kind: 'bool' },
      { key: 'max_connections', label: 'components.configFields.maxConnections', kind: 'number', min: 1, max: 100000 },
      { key: 'max_lifetime_sec', label: 'components.configFields.sseMaxLifetimeSec', kind: 'number', min: 30, max: 86400 },
      { key: 'window_size', label: 'components.configFields.sseWindowSize', kind: 'number', min: 1, max: 10000 },
      { key: 'window_ttl_sec', label: 'components.configFields.sseWindowTtlSec', kind: 'number', min: 60, max: 604800 },
      { key: 'heartbeat_sec', label: 'components.configFields.heartbeatSec', kind: 'number', min: 1, max: 300 },
    ],
  }

  const dataOpen = ref(false)
  const dataTab = ref('follow')
  const activeScope = ref<SocialConfigScope>('comment')
  const form = reactive<Record<string, string>>({})

  const activeDefs = computed(() => TAB_FIELDS[activeScope.value] || [])

  /** 各 scope 内 fieldset 分块（与主题配置 / 会员参数同款） */
  const SCOPE_SECTIONS: Partial<Record<SocialConfigScope, ConfigSectionDef[]>> = {
    comment: [
      {
        id: 'basic',
        label: 'views.system.configuser.socialSections.basic',
        keys: ['status', 'audit', 'login', 'verify', 'pagesize', 'timespan'],
      },
      {
        id: 'vote',
        label: 'views.system.configuser.socialSections.voteWindow',
        keys: ['updown_start', 'updown_end'],
      },
      {
        id: 'report',
        label: 'views.system.configuser.socialSections.report',
        keys: ['report_max', 'report_window'],
      },
    ],
    gbook: [
      {
        id: 'basic',
        label: 'views.system.configuser.socialSections.basic',
        keys: ['status', 'audit', 'login', 'verify', 'pagesize', 'timespan', 'content_max_len', 'reply_notify', 'legacy_submit'],
      },
    ],
    danmaku: [
      {
        id: 'basic',
        label: 'views.system.configuser.socialSections.basic',
        keys: ['status', 'audit', 'login', 'timespan', 'max_length'],
      },
      {
        id: 'pull',
        label: 'views.system.configuser.socialSections.pull',
        keys: ['pull_limit_default', 'pull_limit_max'],
      },
      {
        id: 'report',
        label: 'views.system.configuser.socialSections.report',
        keys: ['report_max', 'report_window'],
      },
    ],
    chatroom: [
      {
        id: 'basic',
        label: 'views.system.configuser.socialSections.basic',
        keys: ['status', 'login', 'timespan', 'max_length', 'mute_default_minutes'],
      },
      {
        id: 'history',
        label: 'views.system.configuser.socialSections.history',
        keys: ['history_limit_default', 'history_limit_max', 'retain_days'],
      },
      {
        id: 'report',
        label: 'views.system.configuser.socialSections.report',
        keys: ['report_max', 'report_window'],
      },
    ],
    sse: [
      {
        id: 'basic',
        label: 'views.system.configuser.socialSections.sseConn',
        keys: ['enabled', 'max_connections', 'max_lifetime_sec', 'heartbeat_sec'],
      },
      {
        id: 'buffer',
        label: 'views.system.configuser.socialSections.sseBuffer',
        keys: ['window_size', 'window_ttl_sec'],
      },
    ],
    pm: [
      {
        id: 'basic',
        label: 'views.system.configuser.socialSections.basic',
        keys: ['enabled', 'rate_max', 'rate_window', 'pagesize', 'allow_stranger'],
      },
    ],
    social: [
      {
        id: 'basic',
        label: 'views.system.configuser.socialSections.sensitive',
        keys: ['strategy', 'words', 'filter_guest_name'],
      },
    ],
    share: [
      {
        id: 'basic',
        label: 'views.system.configuser.socialSections.basic',
        keys: ['timespan'],
      },
    ],
    follow: [
      {
        id: 'basic',
        label: 'views.system.configuser.socialSections.basic',
        keys: ['timespan'],
      },
    ],
  }

  const activeSections = computed<ConfigSectionDef[]>(
    () => SCOPE_SECTIONS[activeScope.value] || [],
  )

  /** 渲染用字段定义：bool 用单选（同宿主页「会员参数配置」的关闭/开启样式） */
  const activeFields = computed<ConfigField[]>(() =>
    activeDefs.value.map((def) => {
      const base = {
        key: def.key,
        name: def.key,
        label: def.label,
        testid: `social-field-${activeScope.value}-${def.key}`,
      }
      if (def.kind === 'bool') return { ...base, type: 'radio', options: ON_OFF, tip: def.tip }
      // 数值走短文本（口径：不用 a-input-number）；tip 必须是 i18n key（FieldItem 会再 t()）
      if (def.kind === 'number') {
        const range = def.min !== undefined && def.max !== undefined ? `${def.min}–${def.max}` : ''
        return { ...base, type: 'text', tip: def.tip || range || undefined }
      }
      if (def.kind === 'select') return { ...base, type: 'select', options: def.options }
      return { ...base, type: 'textarea', rows: 6, tip: 'components.configFields.oneWordPerLine' }
    }),
  )

  function setVal(key: string, value: unknown) {
    form[key] = String(value ?? '')
  }

  /** v11 值 → 表单字符串 */
  function applyRemote(data: Record<string, unknown>) {
    Object.keys(form).forEach((k) => delete form[k])
    for (const def of activeDefs.value) {
      const raw = data[def.key]
      if (def.kind === 'bool') form[def.key] = raw ? '1' : '0'
      else if (def.kind === 'words') form[def.key] = Array.isArray(raw) ? (raw as string[]).join('\n') : ''
      else form[def.key] = raw === undefined || raw === null ? '' : String(raw)
    }
  }

  /** 表单字符串 → v11 值 */
  function buildBody(): Record<string, unknown> {
    const body: Record<string, unknown> = {}
    for (const def of activeDefs.value) {
      const raw = form[def.key] ?? ''
      if (def.kind === 'bool') body[def.key] = raw === '1'
      else if (def.kind === 'number') body[def.key] = raw === '' ? 0 : Number(raw)
      else if (def.kind === 'words') {
        body[def.key] = raw
          .split(/\r?\n/)
          .map((s) => s.trim())
          .filter(Boolean)
      } else body[def.key] = raw
    }
    return body
  }

  async function load(): Promise<void> {
    try {
      applyRemote(await fetchSocialConfigScope<Record<string, unknown>>(activeScope.value))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('components.configFields.loadFailed'))
    }
  }

  async function save(): Promise<void> {
    const data = await saveSocialConfigScope(activeScope.value, buildBody())
    applyRemote(data as Record<string, unknown>)
    message.success(t('components.configFields.saveSuccess'))
  }

  function onScopeChange() {
    load()
  }

  load()

  defineExpose({ load, save })
</script>

<style lang="less" scoped>
  @import '@/styles/system-config-form.less';

  .mac-social-panel {
    :deep(.ant-tabs-nav) {
      margin-bottom: 16px;
    }
  }
</style>
