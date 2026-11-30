<template>
  <MacPageShell
    wide
    workspace
    :show-footer="false"
    :title="pageTitle"
    :description="pageDesc"
    :loading="loading"
    :sections="workspaceSections"
    :section-tab="sectionTab"
    @update:section-tab="onSectionTab"
  >
    <template #headerExtra>
      <a-button data-testid="user-back-btn" @click="goBack">{{ $t('views.user.info.backList') }}</a-button>
    </template>

    <div class="mac-user-info" data-testid="user-edit-form-wrap">
      <header v-if="!creating" class="mac-user-info__summary" data-testid="user-summary">
        <a-avatar class="mac-user-info__avatar" :size="40" :src="portraitUrl || undefined">
          {{ avatarInitial }}
        </a-avatar>
        <div class="mac-user-info__summary-body">
          <div class="mac-user-info__summary-title">
            <span class="mac-user-info__name">{{ editModel.name || '—' }}</span>
            <a-tag :color="statusColor(editModel.status)" data-testid="user-summary-status">
              {{ statusLabel(editModel.status) }}
            </a-tag>
            <span v-if="editModel.nick_name" class="mac-user-info__nick">{{ editModel.nick_name }}</span>
          </div>
          <div class="mac-user-info__facts" role="list">
            <span class="mac-user-info__fact" role="listitem">
              <span class="mac-user-info__fact-k">ID</span>
              <span class="mac-user-info__fact-v">{{ editModel.id }}</span>
            </span>
            <span class="mac-user-info__fact-sep" aria-hidden="true" />
            <span class="mac-user-info__fact" role="listitem">
              <span class="mac-user-info__fact-k">{{ $t('views.user.data.k8835de') }}</span>
              <span class="mac-user-info__fact-v">{{ formatGroupNames(editModel.group_ids) }}</span>
            </span>
            <span class="mac-user-info__fact-sep" aria-hidden="true" />
            <span class="mac-user-info__fact" role="listitem" data-testid="user-summary-points">
              <span class="mac-user-info__fact-k">{{ $t('views.user.data.points') }}</span>
              <span class="mac-user-info__fact-v">{{ editModel.points }}</span>
            </span>
            <span class="mac-user-info__fact-sep" aria-hidden="true" />
            <span class="mac-user-info__fact" role="listitem">
              <span class="mac-user-info__fact-k">{{ $t('views.user.data.vipPeriod') }}</span>
              <span class="mac-user-info__fact-v">{{ editModel.vip_end_at || '—' }}</span>
            </span>
          </div>
        </div>
      </header>

      <a-form layout="vertical" :model="editModel" class="mac-user-info__form" data-testid="user-edit-form">
        <section
          class="mac-user-info__panel"
          data-workspace-section="profile"
          data-testid="user-section-profile"
        >
          <div class="mac-user-info__panel-head">
            <h3 class="mac-user-info__panel-title">{{ $t('views.user.info.sectionProfile') }}</h3>
            <p class="mac-user-info__panel-desc">{{ $t('views.user.info.sectionProfileDesc') }}</p>
          </div>
          <a-row :gutter="[16, 8]">
            <a-col :xs="24" :md="12">
              <a-form-item
                :label="$t('views.user.data.account')"
                :extra="creating ? undefined : $t('views.user.info.accountReadonlyHint')"
                required
              >
                <a-input
                  :value="editModel.name"
                  :disabled="!creating"
                  data-testid="user-name"
                  autocomplete="username"
                  @update:value="(v: string) => (editModel.name = v)"
                />
              </a-form-item>
            </a-col>
            <a-col v-if="creating" :xs="24" :md="12">
              <a-form-item
                :label="$t('views.user.data.initialPassword')"
                :extra="$t('views.user.data.pwdCreateHint')"
                required
              >
                <a-input-password
                  v-model:value="editModel.new_password"
                  :placeholder="$t('views.user.data.pwdCreateHint')"
                  data-testid="user-create-password"
                  autocomplete="new-password"
                />
              </a-form-item>
            </a-col>
            <a-col :xs="24" :md="12">
              <a-form-item :label="$t('views.user.data.k23eb0e')">
                <a-input
                  v-model:value="editModel.nick_name"
                  :maxlength="30"
                  show-count
                  data-testid="user-nick-name"
                />
              </a-form-item>
            </a-col>
            <a-col :xs="24" :md="12">
              <a-form-item :label="$t('views.user.data.qq')">
                <a-input v-model:value="editModel.qq" data-testid="user-qq" />
              </a-form-item>
            </a-col>
            <a-col :xs="24" :md="12">
              <a-form-item :label="$t('views.user.data.email')">
                <a-input
                  v-model:value="editModel.email"
                  type="email"
                  inputmode="email"
                  data-testid="user-email"
                  autocomplete="email"
                />
              </a-form-item>
            </a-col>
            <a-col :xs="24" :md="12">
              <a-form-item :label="$t('views.user.data.phone')">
                <a-input
                  v-model:value="editModel.phone"
                  type="tel"
                  inputmode="tel"
                  data-testid="user-phone"
                  autocomplete="tel"
                />
              </a-form-item>
            </a-col>
          </a-row>
        </section>

        <template v-if="!creating">
          <section
            class="mac-user-info__panel"
            data-workspace-section="membership"
            data-testid="user-section-membership"
          >
            <div class="mac-user-info__panel-head">
              <h3 class="mac-user-info__panel-title">{{ $t('views.user.info.sectionMembership') }}</h3>
              <p class="mac-user-info__panel-desc">{{ $t('views.user.info.sectionMembershipDesc') }}</p>
            </div>
            <a-row :gutter="[16, 8]">
              <a-col :span="24">
                <a-form-item :label="$t('views.common.status')" :extra="$t('views.user.info.statusExtra')">
                  <a-radio-group
                    v-model:value="editModel.status"
                    button-style="solid"
                    data-testid="user-status"
                    :data-option-labels="userStatusOptions.map((o) => o.label).join('|')"
                  >
                    <a-radio-button :value="0">{{ $t('views.user.data.kae9d4e') }}</a-radio-button>
                    <a-radio-button :value="1">{{ $t('views.user.data.kfd6e80') }}</a-radio-button>
                    <a-radio-button :value="2">{{ $t('views.user.data.kb08d38') }}</a-radio-button>
                  </a-radio-group>
                </a-form-item>
              </a-col>
              <a-col :xs="24" :md="12">
                <a-form-item :label="$t('views.user.data.k8835de')" :extra="$t('views.user.data.k011e27')">
                  <a-select
                    v-model:value="editModel.group_ids"
                    mode="multiple"
                    :options="assignableGroupOptions"
                    style="width: 100%"
                    :placeholder="$t('views.user.data.k011e27')"
                    data-testid="user-groups"
                  />
                </a-form-item>
              </a-col>
              <a-col :xs="24" :md="12">
                <a-form-item :label="$t('views.user.data.k9c44f6')" :extra="$t('views.user.data.k595c6f')">
                  <a-select
                    v-model:value="editModel.primary_group_id"
                    allow-clear
                    :options="primaryGroupOptions"
                    style="width: 100%"
                    :placeholder="$t('views.user.data.k595c6f')"
                    data-testid="user-primary-group"
                  />
                </a-form-item>
              </a-col>
              <a-col :xs="24" :md="12">
                <a-form-item :label="$t('views.user.data.vipPeriod')" :extra="$t('views.user.data.keacad9')">
                  <div data-testid="user-vip-end">
                    <a-date-picker
                      v-model:value="editModel.vip_end_at"
                      show-time
                      value-format="YYYY-MM-DD HH:mm:ss"
                      format="YYYY-MM-DD HH:mm"
                      style="width: 100%"
                      :placeholder="$t('views.user.data.keacad9')"
                    />
                  </div>
                </a-form-item>
              </a-col>
            </a-row>
          </section>

          <section
            class="mac-user-info__panel"
            data-workspace-section="security"
            data-testid="user-section-security"
          >
            <div class="mac-user-info__panel-head">
              <h3 class="mac-user-info__panel-title">{{ $t('views.user.info.sectionSecurity') }}</h3>
              <p class="mac-user-info__panel-desc">{{ $t('views.user.info.sectionSecurityDesc') }}</p>
            </div>
            <a-row :gutter="[16, 8]">
              <a-col :xs="24" :md="12">
                <a-form-item :label="$t('views.user.data.resetPassword')" :extra="$t('views.user.data.pwdResetHint')">
                  <a-input-password
                    v-model:value="editModel.new_password"
                    :placeholder="$t('views.user.data.pwdResetHint')"
                    data-testid="user-password"
                    autocomplete="new-password"
                  />
                </a-form-item>
              </a-col>
            </a-row>
          </section>

          <section
            class="mac-user-info__panel"
            data-workspace-section="points"
            data-testid="user-section-points"
          >
            <div class="mac-user-info__panel-head">
              <h3 class="mac-user-info__panel-title">{{ $t('views.user.info.sectionPoints') }}</h3>
              <p class="mac-user-info__panel-desc">{{ $t('views.user.info.sectionPointsDesc') }}</p>
            </div>

            <a-form-item :label="$t('views.user.data.balance')">
              <a-space>
                <span data-testid="user-points">{{ editModel.points }}</span>
                <a-button data-testid="user-points-adjust-btn" @click="openAdjust">
                  {{ $t('views.user.data.k09e9a9') }}
                </a-button>
              </a-space>
            </a-form-item>

            <a-form-item :label="$t('views.user.data.kdd182d')" class="mac-user-info__ledger">
              <a-table
                data-testid="user-points-ledger"
                :columns="ledgerColumns"
                :data-source="ledgerRows"
                :loading="ledgerLoading"
                row-key="id"
                size="small"
                :pagination="false"
                :locale="{ emptyText: $t('views.user.data.noLedger') }"
              >
                <template #bodyCell="{ column, record }">
                  <template v-if="column.key === 'delta'">
                    <span :class="Number(record.delta) >= 0 ? 'mac-user-info__plus' : 'mac-user-info__minus'">
                      {{ Number(record.delta) >= 0 ? '+' : '' }}{{ record.delta }}
                    </span>
                  </template>
                  <template v-else-if="column.key === 'biz_type'">{{
                    pointsBizTypeLabel(t, record.biz_type, record.commission_level)
                  }}</template>
                  <template v-else-if="column.key === 'created_ts'">{{ formatLedgerTime(record.created_ts) }}</template>
                </template>
              </a-table>
            </a-form-item>
          </section>

          <section
            class="mac-user-info__panel"
            data-workspace-section="insights"
            data-testid="user-section-insights"
          >
            <div class="mac-user-info__panel-head">
              <h3 class="mac-user-info__panel-title">{{ $t('views.user.info.sectionInsights') }}</h3>
              <p class="mac-user-info__panel-desc">{{ $t('views.user.info.sectionInsightsDesc') }}</p>
            </div>

            <div class="mac-user-info__insight-block">
              <h4 class="mac-user-info__insight-title">{{ $t('views.user.data.profileTitle') }}</h4>
              <div v-if="!profile" class="mac-user-info__empty" data-testid="user-profile-empty">
                {{ $t('views.user.data.profileEmpty') }}
              </div>
              <a-descriptions
                v-else
                size="small"
                :column="{ xs: 1, sm: 2 }"
                bordered
                data-testid="user-profile"
              >
                <a-descriptions-item :label="$t('views.user.data.profileCompletion')">
                  <span data-testid="user-profile-completion">{{ completionPct }}%</span>
                </a-descriptions-item>
                <a-descriptions-item :label="$t('views.user.data.profileActivity')">
                  <span data-testid="user-profile-activity">{{ activityLabel }}</span>
                </a-descriptions-item>
                <a-descriptions-item :label="$t('views.user.data.profileWatchCnt')">
                  <span data-testid="user-profile-watch">{{ profile.watch_cnt_window }}</span>
                </a-descriptions-item>
                <a-descriptions-item :label="$t('views.user.data.profilePayAmount')">
                  <span data-testid="user-profile-pay">{{ profile.pay_amount_window }}</span>
                </a-descriptions-item>
                <a-descriptions-item :label="$t('views.user.data.profilePreferTypes')" :span="2">
                  <template v-if="preferLabels.length">
                    <a-space wrap :size="4" data-testid="user-profile-types">
                      <a-tag v-for="row in preferLabels" :key="row.type_id">{{ row.label }}</a-tag>
                    </a-space>
                  </template>
                  <span v-else class="mac-user-info__muted" data-testid="user-profile-types">—</span>
                </a-descriptions-item>
              </a-descriptions>
            </div>

            <div class="mac-user-info__insight-block">
              <div class="mac-user-info__risk-head">
                <h4 class="mac-user-info__insight-title">{{ $t('views.user.data.accessRelation') }}</h4>
                <a-tag v-if="relation" :color="riskTone.color" data-testid="user-risk-level">{{ riskTone.label }}</a-tag>
              </div>
              <div v-if="!relation" class="mac-user-info__muted">{{ $t('views.user.data.relationNone') }}</div>
              <div v-else class="mac-user-info__risk" data-testid="user-access-relation">
                <div class="mac-user-info__risk-summary">
                  <span>{{ $t('views.user.info.riskAccounts', { n: relation.related_accounts.length }) }}</span>
                  <span class="mac-user-info__fact-sep" aria-hidden="true" />
                  <span>{{ $t('views.user.info.riskIps', { n: relation.related_ips.length }) }}</span>
                  <template v-if="blockedIpCount">
                    <span class="mac-user-info__fact-sep" aria-hidden="true" />
                    <span>{{ $t('views.user.info.riskBlockedIps', { n: blockedIpCount }) }}</span>
                  </template>
                </div>

                <div class="mac-user-info__risk-grid">
                  <div class="mac-user-info__risk-col">
                    <div class="mac-user-info__risk-col-title">{{ $t('views.user.data.relationAccounts') }}</div>
                    <div v-if="!relation.related_accounts.length" class="mac-user-info__muted">
                      {{ $t('views.user.data.relationNone') }}
                    </div>
                    <ul v-else class="mac-user-info__risk-list">
                      <li v-for="acc in relation.related_accounts" :key="acc.user_id" class="mac-user-info__risk-item">
                        <span class="mac-user-info__risk-name">{{ acc.name }}</span>
                        <span class="mac-user-info__risk-id">#{{ acc.user_id }}</span>
                        <a-tag :color="viaColor(acc.via)" class="mac-user-info__via-tag">{{ viaLabel(acc.via) }}</a-tag>
                      </li>
                    </ul>
                  </div>
                  <div class="mac-user-info__risk-col">
                    <div class="mac-user-info__risk-col-title">{{ $t('views.user.data.relationIps') }}</div>
                    <div v-if="!relation.related_ips.length" class="mac-user-info__muted">
                      {{ $t('views.user.data.relationNone') }}
                    </div>
                    <ul v-else class="mac-user-info__risk-list">
                      <li v-for="item in relation.related_ips" :key="item.ip" class="mac-user-info__risk-item">
                        <span class="mac-user-info__risk-name">{{ item.ip }}</span>
                        <span class="mac-user-info__risk-id">{{ $t('views.user.info.ipHitCount', { n: item.count }) }}</span>
                        <a-tag v-if="item.is_blocked" color="red">{{ $t('views.user.data.relationBlocked') }}</a-tag>
                      </li>
                    </ul>
                  </div>
                </div>
              </div>
            </div>
          </section>
        </template>
      </a-form>

      <div class="mac-user-info__footer" data-testid="user-action-bar">
        <a-space>
          <a-button data-testid="user-cancel-btn" @click="goBack">{{ $t('views.common.cancel') }}</a-button>
          <a-button type="primary" data-testid="user-save-btn" :loading="saving" @click="submit">
            {{ creating ? $t('views.user.data.createUser') : $t('views.common.save') }}
          </a-button>
        </a-space>
      </div>
    </div>

    <a-modal
      v-model:open="adjustOpen"
      :title="$t('views.user.data.k09e9a9')"
      :ok-text="$t('views.user.data.k1571d8')"
      :cancel-text="$t('views.common.cancel')"
      :width="420"
      :confirm-loading="adjustSaving"
      destroy-on-close
      @ok="submitAdjust"
    >
      <a-form layout="vertical" data-testid="user-points-adjust-form">
        <a-form-item :label="$t('views.user.data.member')">
          <a-input :value="`[${editModel.id}] ${editModel.name}`" disabled />
        </a-form-item>
        <a-form-item :label="$t('views.user.data.k80affe')" :extra="$t('views.user.data.kf071ab')">
          <a-input
            v-model:value="adjustForm.delta"
            data-testid="user-points-adjust-delta"
            :placeholder="$t('views.user.data.kf071ab')"
          />
        </a-form-item>
        <a-form-item :label="$t('views.common.remark')">
          <a-input
            v-model:value="adjustForm.remark"
            data-testid="user-points-adjust-remark"
            :maxlength="100"
            show-count
            :placeholder="$t('views.user.data.remarkLimitHint')"
          />
        </a-form-item>
        <a-alert type="info" show-icon :message="$t('views.user.data.k23d0f0')" />
      </a-form>
    </a-modal>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { fetchAllUserGroups, type UserGroup } from '@/api/group'
  import { toPickerDateTimeValue } from '@/utils/dateUtil'
  import { vipEndAtAcceptable } from '../vipEndCheck'
  import {
    USER_STATUS_OPTIONS,
    createUser,
    fetchUserAccessRelations,
    fetchUserDetail,
    resetUserPassword,
    updateUserGroups,
    updateUserProfile,
    updateUserStatus,
    type AccessRelation,
  } from '@/api/user'
  import { fetchTypeList, type TypeRow } from '@/api/type'
  import type { AdminUserProfile } from '@/api/generated/models/adminUserProfile'
  import {
    adjustUserPoints,
    fetchUserPointsLedger,
    newIdempotencyKey,
    pointsBizTypeLabel,
    type PointsLedgerRow,
  } from '@/api/points'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'UserInfoPage' })

  const route = useRoute()
  const router = useRouter()

  const USER_STATUS_LABEL_KEYS: Record<string, string> = {
    '0': 'views.user.data.kae9d4e',
    '1': 'views.user.data.kfd6e80',
    '2': 'views.user.data.kb08d38',
  }
  const userStatusOptions = computed(() =>
    USER_STATUS_OPTIONS.map((o) => ({ ...o, label: t(USER_STATUS_LABEL_KEYS[String(o.value)] ?? '') || o.label })),
  )

  const loading = ref(false)
  const saving = ref(false)
  const groupList = ref<UserGroup[]>([])
  const creating = computed(() => Number(route.query.id || 0) <= 0)
  const pageTitle = computed(() =>
    creating.value ? t('views.user.data.createUser') : t('views.user.data.manageMember'),
  )
  const pageDesc = computed(() =>
    creating.value ? t('views.user.info.pageDescCreate') : t('views.user.info.pageDescEdit'),
  )
  const sectionTab = ref('profile')
  const workspaceSections = computed(() => {
    if (creating.value) return []
    return [
      { id: 'profile', label: 'views.user.info.sectionProfile' },
      { id: 'membership', label: 'views.user.info.sectionMembership' },
      { id: 'security', label: 'views.user.info.sectionSecurity' },
      { id: 'points', label: 'views.user.info.sectionPoints' },
      { id: 'insights', label: 'views.user.info.sectionInsights' },
    ]
  })

  function onSectionTab(id: string) {
    sectionTab.value = id
  }

  /** 校验失败时跳到区块：只改高亮不够，需主动滚（左侧点击才由 MacFormWorkspace 滚动） */
  function jumpToSection(id: string) {
    sectionTab.value = id
    nextTick(() => {
      const formEl = document.querySelector('.mac-workspace__form') as HTMLElement | null
      const target = formEl?.querySelector(
        `[data-workspace-section="${CSS.escape(id)}"]`,
      ) as HTMLElement | null
      if (!formEl || !target) return
      const formRect = formEl.getBoundingClientRect()
      const targetRect = target.getBoundingClientRect()
      formEl.scrollTo({
        top: Math.max(0, formEl.scrollTop + (targetRect.top - formRect.top) - 8),
        behavior: 'auto',
      })
    })
  }

  const relation = ref<AccessRelation | null>(null)
  const profile = ref<AdminUserProfile | null>(null)
  const portraitUrl = ref('')
  const typeNames = ref<Record<number, string>>({})
  let typeNamesLoaded = false
  let sectionSpy: IntersectionObserver | null = null

  const ledgerLoading = ref(false)
  const ledgerRows = ref<PointsLedgerRow[]>([])
  const ledgerColumns = computed(() => [
    { title: t('views.user.data.k34d019'), key: 'delta', width: 90 },
    { title: t('views.user.data.balance'), dataIndex: 'balance_after', key: 'balance_after', width: 90 },
    { title: t('views.user.data.type'), key: 'biz_type', width: 110 },
    { title: t('views.common.remark'), dataIndex: 'remark', key: 'remark' },
    { title: t('views.user.data.time'), key: 'created_ts', width: 160 },
  ])

  const adjustOpen = ref(false)
  const adjustSaving = ref(false)
  const adjustForm = reactive({
    delta: '' as string | number,
    remark: '',
    idempotencyKey: '',
  })

  const editModel = reactive({
    id: 0,
    name: '',
    status: 1 as 0 | 1 | 2,
    group_ids: [] as number[],
    primary_group_id: undefined as number | undefined,
    vip_end_at: '' as string,
    points: 0,
    new_password: '',
    nick_name: '',
    qq: '',
    email: '',
    phone: '',
  })

  const avatarInitial = computed(() => {
    const raw = String(editModel.name || editModel.nick_name || '?').trim()
    return raw ? raw.slice(0, 1).toUpperCase() : '?'
  })

  const groupNameMap = computed(() => {
    const map = new Map<number, string>()
    for (const g of groupList.value) map.set(g.id, g.name)
    return map
  })

  const activityLevel = computed(() => Math.min(3, Math.max(0, Number(profile.value?.activity_level ?? 0))))
  const activityLabel = computed(() => t(`views.user.data.profileLevel${activityLevel.value}`))
  const completionPct = computed(() => Math.round(Number(profile.value?.avg_completion_rate || 0) * 10000) / 100)

  const preferLabels = computed(() => {
    const list = profile.value?.prefer_types || []
    return list.map((pt) => ({
      type_id: Number(pt.type_id),
      label: typeNames.value[Number(pt.type_id)] || `#${pt.type_id}`,
    }))
  })

  const blockedIpCount = computed(
    () => relation.value?.related_ips.filter((ip) => ip.is_blocked).length || 0,
  )

  const riskTone = computed(() => {
    const accounts = relation.value?.related_accounts.length || 0
    const both = relation.value?.related_accounts.filter((a) => a.via === 'both').length || 0
    const blocked = blockedIpCount.value
    if (both > 0 || blocked > 0) {
      return { color: 'red', label: t('views.user.info.riskHigh') }
    }
    if (accounts >= 3) {
      return { color: 'orange', label: t('views.user.info.riskMedium') }
    }
    if (accounts > 0 || (relation.value?.related_ips.length || 0) > 0) {
      return { color: 'blue', label: t('views.user.info.riskLow') }
    }
    return { color: 'default', label: t('views.user.info.riskNone') }
  })

  function viaColor(via: 'ip' | 'ua' | 'both') {
    if (via === 'both') return 'red'
    if (via === 'ip') return 'orange'
    return 'blue'
  }

  function viaLabel(via: 'ip' | 'ua' | 'both') {
    return t(`views.user.info.via_${via}`)
  }

  function teardownSectionSpy() {
    sectionSpy?.disconnect()
    sectionSpy = null
  }

  function setupSectionSpy() {
    teardownSectionSpy()
    if (creating.value) return
    nextTick(() => {
      const formEl = document.querySelector('.mac-workspace__form') as HTMLElement | null
      if (!formEl) return
      const panels = Array.from(formEl.querySelectorAll<HTMLElement>('[data-workspace-section]'))
      if (!panels.length) return
      let spyRaf = 0
      sectionSpy = new IntersectionObserver(
        (entries) => {
          if (spyRaf) return
          spyRaf = requestAnimationFrame(() => {
            spyRaf = 0
            const visible = entries
              .filter((e) => e.isIntersecting)
              .sort((a, b) => a.boundingClientRect.top - b.boundingClientRect.top)
            const top = visible[0]?.target as HTMLElement | undefined
            const id = top?.dataset.workspaceSection
            if (id && id !== sectionTab.value) sectionTab.value = id
          })
        },
        { root: formEl, rootMargin: '-10% 0px -65% 0px', threshold: 0 },
      )
      panels.forEach((el) => sectionSpy?.observe(el))
    })
  }

  const assignableGroupOptions = computed(() =>
    groupList.value
      .filter((g) => g.id !== 1 && Number(g.status) === 1)
      .map((g) => ({ label: g.name, value: g.id })),
  )

  const primaryGroupOptions = computed(() => {
    const ids = [...editModel.group_ids]
    const primary = editModel.primary_group_id
    if (primary != null && primary !== 1 && !ids.includes(primary)) ids.push(primary)
    return ids.map((id) => ({
      label: groupNameMap.value.get(id) || t('views.user.data.groupName', { id }),
      value: id,
    }))
  })

  function userRouteBase(moduleKey: unknown) {
    return `/mac/${String(moduleKey || '6')}`
  }

  function goBack() {
    router.push(`${userRouteBase(route.meta?.moduleKey)}/user/data`)
  }

  function statusColor(status: number) {
    if (Number(status) === 2) return 'red'
    if (Number(status) === 0) return 'orange'
    return 'green'
  }

  function statusLabel(status: number) {
    return t(USER_STATUS_LABEL_KEYS[String(status)] || '') || String(status)
  }

  function formatGroupNames(ids: number[] | undefined) {
    if (!ids?.length) return '—'
    return ids.map((id) => groupNameMap.value.get(id) || String(id)).join('、')
  }

  function resetModel() {
    Object.assign(editModel, {
      id: 0,
      name: '',
      status: 1,
      group_ids: [],
      primary_group_id: undefined,
      vip_end_at: '',
      points: 0,
      new_password: '',
      nick_name: '',
      qq: '',
      email: '',
      phone: '',
    })
    ledgerRows.value = []
    relation.value = null
    profile.value = null
    portraitUrl.value = ''
    sectionTab.value = 'profile'
  }

  async function ensureTypeNames() {
    if (typeNamesLoaded) return
    typeNamesLoaded = true
    try {
      const walk = (list: TypeRow[], out: Record<number, string>) => {
        for (const r of list) {
          out[Number(r.type_id)] = String(r.type_name)
          if (r.children?.length) walk(r.children, out)
        }
        return out
      }
      typeNames.value = walk((await fetchTypeList()).list, {})
    } catch {
      typeNamesLoaded = false
    }
  }

  async function ensureGroups() {
    if (groupList.value.length) return
    groupList.value = await fetchAllUserGroups()
  }

  function normalizeAssignedGroupIds(groupIds: number[] | undefined, primary?: number | null) {
    const ids = [...(groupIds || [])].map(Number).filter((id) => id !== 1)
    const p = primary != null ? Number(primary) : 0
    if (p > 1 && !ids.includes(p)) ids.unshift(p)
    return ids
  }

  function resolvePrimaryGroupId(groupIds: number[], primary?: number | null) {
    const p = primary != null ? Number(primary) : 0
    if (p > 1 && groupIds.includes(p)) return p
    return groupIds[0]
  }

  function formatLedgerTime(ts: number | string) {
    const n = Number(ts)
    if (!n) return '—'
    const d = new Date(n * 1000)
    const pad = (v: number) => String(v).padStart(2, '0')
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}`
  }

  async function loadLedger(userId: number) {
    ledgerLoading.value = true
    try {
      const data = await fetchUserPointsLedger(userId, { page: 1, limit: 10 })
      ledgerRows.value = data.list || []
    } catch {
      ledgerRows.value = []
    } finally {
      ledgerLoading.value = false
    }
  }

  function openAdjust() {
    if (!editModel.id) return
    adjustForm.delta = ''
    adjustForm.remark = ''
    adjustForm.idempotencyKey = newIdempotencyKey(editModel.id)
    adjustOpen.value = true
  }

  async function submitAdjust() {
    if (!editModel.id || adjustSaving.value) return
    const delta = Number(adjustForm.delta)
    if (!Number.isInteger(delta) || delta === 0) {
      message.warning(t('views.user.data.k5c554a'))
      return
    }
    adjustSaving.value = true
    try {
      const result = await adjustUserPoints(editModel.id, {
        delta,
        remark: adjustForm.remark,
        idempotencyKey: adjustForm.idempotencyKey,
      })
      if (result.idempotent_replay) {
        message.info(t('views.user.data.ke318aa'))
      } else {
        message.success(t('views.user.data.adjustSuccess', { balance: result.balance_after }))
      }
      editModel.points = result.balance_after
      adjustOpen.value = false
      await loadLedger(editModel.id)
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.user.data.k6610b3'))
    } finally {
      adjustSaving.value = false
    }
  }

  async function load() {
    resetModel()
    loading.value = true
    try {
      await ensureGroups()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.user.data.k081c57'))
    }

    const id = Number(route.query.id || 0)
    if (id <= 0) {
      loading.value = false
      return
    }

    try {
      const detail = await fetchUserDetail(id)
      profile.value = (detail.profile ?? null) as AdminUserProfile | null
      if (profile.value?.prefer_types.length) ensureTypeNames()
      const detailExtra = detail as typeof detail & { portrait?: string; portrait_thumb?: string }
      portraitUrl.value = String(detailExtra.portrait_thumb || detailExtra.portrait || '').trim()
      const groupIds = normalizeAssignedGroupIds(detail.group_ids, detail.primary_group_id)
      Object.assign(editModel, {
        id: detail.id,
        name: detail.name,
        status: detail.status as 0 | 1 | 2,
        group_ids: groupIds,
        primary_group_id: resolvePrimaryGroupId(groupIds, detail.primary_group_id),
        vip_end_at: toPickerDateTimeValue(detail.vip_end_at),
        points: detail.points,
        new_password: '',
        nick_name: String(detail.nick_name ?? ''),
        qq: String(detail.qq ?? ''),
        email: String(detail.email ?? ''),
        phone: String(detail.phone ?? ''),
      })
      await loadLedger(editModel.id)
      fetchUserAccessRelations(editModel.id)
        .then((r) => (relation.value = r))
        .catch(() => (relation.value = null))
      setupSectionSpy()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  async function submit() {
    if (saving.value) return
    if (creating.value) {
      const name = editModel.name.trim()
      const pwd = String(editModel.new_password || '')
      if (!name) {
        message.warning(t('views.user.data.nameRequired'))
        jumpToSection('profile')
        return
      }
      if (pwd.length < 8 || !/[A-Za-z]/.test(pwd) || !/\d/.test(pwd)) {
        message.warning(t('views.user.data.k2d2d40'))
        return
      }
      saving.value = true
      try {
        await createUser({
          name,
          password: pwd,
          ...(editModel.nick_name.trim() ? { nick_name: editModel.nick_name.trim() } : {}),
          ...(editModel.qq.trim() ? { qq: editModel.qq.trim() } : {}),
          ...(editModel.email.trim() ? { email: editModel.email.trim() } : {}),
          ...(editModel.phone.trim() ? { phone: editModel.phone.trim() } : {}),
        })
        message.success(t('views.user.data.createSuccess'))
        goBack()
      } catch (e) {
        message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
      } finally {
        saving.value = false
      }
      return
    }

    if (!editModel.id) return
    if (!vipEndAtAcceptable(editModel.group_ids, editModel.vip_end_at)) {
      message.warning(t('views.user.data.k409782'))
      jumpToSection('membership')
      return
    }
    const pwd = String(editModel.new_password || '').trim()
    if (pwd && (pwd.length < 8 || !/[A-Za-z]/.test(pwd) || !/\d/.test(pwd))) {
      message.warning(t('views.user.data.k2d2d40'))
      jumpToSection('security')
      return
    }

    saving.value = true
    try {
      const groupsBody: {
        group_ids: number[]
        primary_group_id?: number
        vip_end_at?: string | null
      } = {
        group_ids: [...editModel.group_ids],
      }
      if (editModel.primary_group_id && editModel.group_ids.includes(editModel.primary_group_id)) {
        groupsBody.primary_group_id = editModel.primary_group_id
      }
      const vip = String(editModel.vip_end_at || '').trim()
      groupsBody.vip_end_at = vip || null
      await updateUserGroups(editModel.id, groupsBody)
      await updateUserProfile(editModel.id, {
        name: editModel.name.trim(),
        nick_name: editModel.nick_name.trim(),
        qq: editModel.qq.trim(),
        email: editModel.email.trim(),
        phone: editModel.phone.trim(),
      })
      await updateUserStatus(editModel.id, editModel.status)
      if (pwd) {
        await resetUserPassword(editModel.id, pwd)
      }
      message.success(t('views.common.saveSuccess'))
      goBack()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  watch(
    () => route.query.id,
    () => {
      void load()
    },
  )

  onMounted(() => {
    void load()
  })

  onBeforeUnmount(() => {
    teardownSectionSpy()
  })
</script>

<style lang="less" scoped>
  .mac-user-info {
    display: flex;
    flex-direction: column;
    gap: 0;
    min-height: 100%;
  }

  .mac-user-info__summary {
    display: flex;
    gap: 12px;
    align-items: flex-start;
    margin-bottom: 4px;
    padding: 12px 14px;
    background: rgba(0, 0, 0, 0.02);
    border: 1px solid rgba(0, 0, 0, 0.06);
    border-radius: 8px;
  }

  .mac-user-info__avatar {
    flex-shrink: 0;
    color: #1677ff;
    background: #e6f4ff;
    font-weight: 600;
  }

  .mac-user-info__summary-body {
    flex: 1;
    min-width: 0;
  }

  .mac-user-info__summary-title {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
  }

  .mac-user-info__name {
    font-size: 15px;
    font-weight: 600;
    line-height: 1.3;
    color: rgba(0, 0, 0, 0.88);
  }

  .mac-user-info__nick {
    font-size: 12px;
    color: rgba(0, 0, 0, 0.45);
  }

  .mac-user-info__facts {
    display: flex;
    flex-wrap: wrap;
    gap: 0;
    align-items: center;
    margin-top: 8px;
  }

  .mac-user-info__fact {
    display: inline-flex;
    gap: 6px;
    align-items: baseline;
    max-width: 100%;
  }

  .mac-user-info__fact-k {
    font-size: 12px;
    color: rgba(0, 0, 0, 0.45);
  }

  .mac-user-info__fact-v {
    overflow: hidden;
    font-size: 13px;
    color: rgba(0, 0, 0, 0.88);
    text-overflow: ellipsis;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
  }

  .mac-user-info__fact-sep {
    flex-shrink: 0;
    width: 1px;
    height: 12px;
    margin: 0 10px;
    background: rgba(0, 0, 0, 0.12);
  }

  .mac-user-info__form {
    flex: 1;
    min-width: 0;
  }

  .mac-user-info__panel {
    padding: 18px 0 4px;
    scroll-margin-top: 12px;
    border-top: 1px solid rgba(0, 0, 0, 0.06);
  }

  .mac-user-info__panel:first-of-type {
    border-top: 0;
  }

  .mac-user-info__panel-head {
    margin-bottom: 14px;
  }

  .mac-user-info__panel-title {
    margin: 0;
    font-size: 14px;
    font-weight: 600;
    line-height: 1.4;
    color: rgba(0, 0, 0, 0.88);
  }

  .mac-user-info__panel-desc {
    margin: 4px 0 0;
    font-size: 12px;
    line-height: 1.5;
    color: rgba(0, 0, 0, 0.45);
  }

  .mac-user-info__ledger {
    margin-bottom: 0;
  }

  .mac-user-info__insight-block + .mac-user-info__insight-block {
    margin-top: 16px;
  }

  .mac-user-info__insight-title {
    margin: 0 0 8px;
    font-size: 13px;
    font-weight: 600;
    color: rgba(0, 0, 0, 0.88);
  }

  .mac-user-info__empty,
  .mac-user-info__muted {
    color: rgba(0, 0, 0, 0.45);
  }

  .mac-user-info__plus {
    color: #52c41a;
    font-variant-numeric: tabular-nums;
  }

  .mac-user-info__minus {
    color: #ff4d4f;
    font-variant-numeric: tabular-nums;
  }

  .mac-user-info__footer {
    position: sticky;
    bottom: 0;
    z-index: 2;
    margin-top: 8px;
    padding: 12px 0 4px;
    background: linear-gradient(180deg, rgba(255, 255, 255, 0) 0%, #fff 28%);
    border-top: 1px solid rgba(0, 0, 0, 0.06);
  }

  .mac-user-info__risk-head {
    display: flex;
    gap: 8px;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 8px;
  }

  .mac-user-info__risk-head .mac-user-info__insight-title {
    margin: 0;
  }

  .mac-user-info__risk-summary {
    display: flex;
    flex-wrap: wrap;
    gap: 0;
    align-items: center;
    margin-bottom: 12px;
    font-size: 13px;
    color: rgba(0, 0, 0, 0.65);
  }

  .mac-user-info__risk {
    display: flex;
    flex-direction: column;
    gap: 4px;
  }

  .mac-user-info__risk-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px 20px;
  }

  .mac-user-info__risk-col {
    min-width: 0;
    padding: 10px 12px;
    background: rgba(0, 0, 0, 0.02);
    border: 1px solid rgba(0, 0, 0, 0.06);
    border-radius: 6px;
  }

  .mac-user-info__risk-col-title {
    margin-bottom: 8px;
    font-size: 12px;
    color: rgba(0, 0, 0, 0.45);
  }

  .mac-user-info__risk-list {
    display: flex;
    flex-direction: column;
    gap: 6px;
    margin: 0;
    padding: 0;
    list-style: none;
  }

  .mac-user-info__risk-item {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
  }

  .mac-user-info__risk-name {
    font-size: 13px;
    font-weight: 500;
    color: rgba(0, 0, 0, 0.88);
  }

  .mac-user-info__risk-id {
    font-size: 12px;
    color: rgba(0, 0, 0, 0.45);
    font-variant-numeric: tabular-nums;
  }

  .mac-user-info__via-tag {
    margin-inline-end: 0;
  }

  @media (max-width: 768px) {
    .mac-user-info__risk-grid {
      grid-template-columns: 1fr;
    }

    .mac-user-info__fact-sep {
      margin: 0 8px;
    }
  }
</style>
