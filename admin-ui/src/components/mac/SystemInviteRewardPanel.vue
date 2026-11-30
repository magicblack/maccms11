<template>
  <div class="mac-invite-reward" data-testid="invite-reward-panel">
    <a-form-item :label="$t('components.configFields.userRewardStatus')">
      <a-radio-group
        data-testid="invite-reward-status"
        :value="strVal('reward_status')"
        @update:value="(v: string) => emit('update', 'reward_status', v)"
      >
        <a-radio value="0">{{ $t('components.configFields.close') }}</a-radio>
        <a-radio value="1">{{ $t('components.configFields.open') }}</a-radio>
      </a-radio-group>
    </a-form-item>

    <!-- 一/二/三级比例同一行（v10 后台即一行三格），单位百分比，与后端 0-100 整数口径一致 -->
    <div class="mac-invite-reward__ratios">
      <a-form-item v-for="item in ratioFields" :key="item.key" :label="$t(item.label)">
        <a-input
          class="mac-sys-form__control"
          :data-testid="item.testid"
          suffix="%"
          :maxlength="3"
          :value="strVal(item.key)"
          @update:value="(v: string) => setRatio(item.key, v)"
        />
      </a-form-item>
    </div>
    <p class="mac-sys-form__tip">{{ $t('components.configFields.userRewardRatioTip') }}</p>

    <a-form-item class="mac-invite-reward__milestone" :label="$t('components.configFields.userInviteRewardStatus')">
      <a-radio-group
        data-testid="invite-milestone-status"
        :value="strVal('milestone_status')"
        @update:value="(v: string) => emit('update', 'milestone_status', v)"
      >
        <a-radio value="0">{{ $t('components.configFields.close') }}</a-radio>
        <a-radio value="1">{{ $t('components.configFields.open') }}</a-radio>
      </a-radio-group>
    </a-form-item>

    <!-- 档位是固定几行（v10 口径），表格不提供增删 -->
    <div class="mac-invite-reward__table-wrap">
      <table class="mac-invite-reward__tiers" data-testid="invite-tiers">
        <thead>
          <tr>
            <th class="mac-invite-reward__col-count">{{ $t('components.configFields.inviteTiersCount') }}</th>
            <th class="mac-invite-reward__col-group">{{ $t('components.configFields.inviteTiersGroup') }}</th>
            <th class="mac-invite-reward__col-duration">{{ $t('components.configFields.inviteTiersDuration') }}</th>
            <th class="mac-invite-reward__col-points">{{ $t('components.configFields.inviteTiersPoints') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="(row, idx) in rows" :key="idx">
            <td>
              <a-input
                class="mac-sys-form__control"
                :data-testid="`invite-tier-count-${idx}`"
                :maxlength="6"
                :status="duplicates.includes(row.count) ? 'error' : ''"
                :value="row.count"
                @update:value="(v: string) => setCell(idx, 'count', v, 6)"
              />
            </td>
            <td>
              <!-- 选项没到位前不渲染 select，避免出现"空白下拉"这种像坏了的中间态；
                   占位块与 select 同高同宽，换回来时不跳版 -->
              <div
                v-if="groupsLoading"
                class="mac-invite-reward__cell-skeleton"
                :data-testid="`invite-tier-group-loading-${idx}`"
              />
              <a-select
                v-else
                class="mac-sys-form__control"
                :data-testid="`invite-tier-group-${idx}`"
                :value="row.group_id"
                :options="groupOptions"
                @update:value="(v: number) => patch(idx, 'group_id', v)"
              />
            </td>
            <td>
              <a-select
                class="mac-sys-form__control"
                :data-testid="`invite-tier-duration-${idx}`"
                :value="row.duration"
                :options="durationOptions"
                @update:value="(v: TierDuration) => patch(idx, 'duration', v)"
              />
            </td>
            <td>
              <a-input
                class="mac-sys-form__control"
                :data-testid="`invite-tier-points-${idx}`"
                :maxlength="8"
                :value="row.points"
                @update:value="(v: string) => setCell(idx, 'points', v, 8)"
              />
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <p v-if="duplicates.length" class="mac-invite-reward__error">{{ $t('components.configFields.inviteTiersDuplicate') }}</p>
    <p v-if="tip" class="mac-sys-form__tip">{{ t(tip) }}</p>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref, watch } from 'vue'
  import { message } from 'ant-design-vue'
  import { fetchAllUserGroups, type UserGroup } from '@/api/group'
  import {
    TIER_DURATIONS,
    digitsOnly,
    duplicateTierCounts,
    rowsFromTiers,
    parseTiers,
    tiersToJson,
    type TierDuration,
    type TierRow,
  } from '@/utils/inviteMilestoneTiers'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'SystemInviteRewardPanel' })

  const props = defineProps<{
    config: Record<string, unknown>
    tip?: string
  }>()

  const emit = defineEmits<{
    update: [key: string, value: unknown]
  }>()

  const { t } = useI18n()

  const ratioFields = [
    { key: 'reward_ratio', label: 'components.configFields.userRewardRatio', testid: 'invite-ratio-1' },
    { key: 'reward_ratio_2', label: 'components.configFields.userRewardRatio2', testid: 'invite-ratio-2' },
    { key: 'reward_ratio_3', label: 'components.configFields.userRewardRatio3', testid: 'invite-ratio-3' },
  ]

  /**
   * 只写「天/周/月/年」看不出实际送多久，这里按后端 `GroupUpgradeService::DURATIONS`
   * 的换算把天数写进选项（day=1 / week=7 / month=30 / year=365）。枚举本身在 v11
   * 契约里只有这四档、没有倍数位（"送 3 个月"表达不了），选项只能列到这一层。
   */
  const durationOptions = TIER_DURATIONS.map((value) => ({
    value,
    label: t(`views.system.configuser.tier${value.charAt(0).toUpperCase()}${value.slice(1)}`),
  }))

  const groups = ref<UserGroup[]>([])
  /**
   * 会员组列表是异步拉的（`/admin/user-groups`）。选项没到位之前，下拉会显示成一个
   * **空白框**——看起来像控件坏了（用户实际就这么反馈过一次）。所以加载期间不渲染
   * select，改用等宽占位，等 groups 就绪再换回来。
   */
  const groupsLoading = ref(true)

  /** 只列付费组（1 游客 / 2 默认会员不可赠送）；0 = 该档不提权、只发积分 */
  const groupOptions = computed(() => [
    { value: 0, label: t('components.configFields.inviteTiersNoGroup') },
    ...groups.value.filter((g) => Number(g.id) > 2).map((g) => ({ value: Number(g.id), label: g.name })),
  ])

  function strVal(key: string) {
    const v = props.config[key]
    return v == null ? '0' : String(v)
  }

  const rows = ref<TierRow[]>([])
  const duplicates = computed(() => duplicateTierCounts(rows.value))

  /**
   * 表格以本地 `rows` 为编辑态：每次改动都写回规范 JSON（跳过空行、按 count 升序、
   * 固定键序），但只有**外部**（加载 / 重置 / 保存回读）改动的字符串才重建行——
   * 否则边输人数边重排会让行跳到别的位次。`lastEmitted` 即"上次自己写出去的那串"，
   * 读回来必然一模一样，故等值时直接跳过。
   */
  const lastEmitted = ref('')
  watch(
    () => strVal('milestone_tiers'),
    (value) => {
      if (value === lastEmitted.value) return
      rows.value = rowsFromTiers(parseTiers(value))
      lastEmitted.value = value
    },
    { immediate: true },
  )

  function commit() {
    const json = tiersToJson(rows.value)
    lastEmitted.value = json
    emit('update', 'milestone_tiers', json)
  }

  function patch<K extends keyof TierRow>(idx: number, key: K, value: TierRow[K]) {
    rows.value[idx][key] = value
    commit()
  }

  /** 数字列只收数字：负号 / 小数 / 全角字符不进编辑态，不靠后端 422 兜底 */
  function setCell(idx: number, key: 'count' | 'points', value: string, max: number) {
    patch(idx, key, digitsOnly(value, max))
  }

  function setRatio(key: string, value: string) {
    emit('update', key, digitsOnly(value, 3))
  }

  onMounted(async () => {
    try {
      groups.value = await fetchAllUserGroups()
    } catch (e) {
      // 拉不到组列表不该拦住整页表单（用户组页可能没权限），退化成"不赠送会员组"一项
      groups.value = []
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      groupsLoading.value = false
    }
  })
</script>

<style lang="less" scoped>
  .mac-invite-reward__ratios {
    display: flex;
    flex-wrap: wrap;
    gap: 0 16px;
    margin-bottom: 4px;
  }

  .mac-invite-reward__ratios :deep(.ant-form-item) {
    flex: 1 1 160px;
    margin-bottom: 12px;
  }

  .mac-invite-reward__milestone {
    margin-top: 12px;
  }

  .mac-invite-reward__table-wrap {
    overflow-x: auto;
  }

  /* 列宽按内容给死，表格不再撑满整行——否则会员组那一列会吃掉所有余量，
     在宽屏上变成一大片空白 */
  .mac-invite-reward__tiers {
    width: auto;
    table-layout: fixed;
    border-collapse: collapse;
    margin-bottom: 10px;
  }

  .mac-invite-reward__tiers th {
    padding: 0 8px 8px;
    color: var(--mac-admin-muted, #64748b);
    font-size: 12px;
    font-weight: 500;
    text-align: left;
  }

  .mac-invite-reward__tiers td {
    padding: 0 8px 10px;
    vertical-align: top;
  }

  .mac-invite-reward__tiers th:first-child,
  .mac-invite-reward__tiers td:first-child {
    padding-left: 0;
  }

  .mac-invite-reward__tiers th:last-child,
  .mac-invite-reward__tiers td:last-child {
    padding-right: 0;
  }

  .mac-invite-reward__col-count {
    width: 120px;
  }

  /* 贴着控件宽度走（下拉只有 60 多 px 宽），给太长会在列里留一大片空白，
     看着像"这里本该有个东西但没渲染出来" */
  .mac-invite-reward__col-group {
    width: 96px;
  }

  .mac-invite-reward__col-duration {
    width: 110px;
  }

  .mac-invite-reward__col-points {
    width: 120px;
  }

  /* 会员组下拉的加载占位：与 select 同高，换回来时不跳版 */
  .mac-invite-reward__cell-skeleton {
    width: 100%;
    height: 40px;
    border-radius: 8px;
    background: var(--mac-admin-skeleton, #f1f3f6);
  }

  .mac-invite-reward__error {
    margin: 0 0 6px;
    color: var(--mac-admin-danger, #d4380d);
    font-size: 12px;
    line-height: 1.55;
  }
</style>
