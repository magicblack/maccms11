<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <div class="mac-quality__toolbar">
      <div class="mac-flex-wrap">
        <a-select
          v-model:value="filters.mid"
          allow-clear
          :placeholder="$t('views.content_quality.module')"
          style="width: 120px"
          :options="midOptions"
          data-testid="content-quality-filter-mid"
        />
        <a-select
          v-model:value="filters.sort"
          style="width: 130px"
          :options="sortOptions"
          data-testid="content-quality-filter-sort"
        />
        <a-input-number
          v-model:value="filters.minScore"
          :min="0"
          :max="100"
          :precision="2"
          :placeholder="$t('views.content_quality.minScore')"
          style="width: 110px"
          data-testid="content-quality-filter-min"
        />
        <span class="mac-quality__muted">~</span>
        <a-input-number
          v-model:value="filters.maxScore"
          :min="0"
          :max="100"
          :precision="2"
          :placeholder="$t('views.content_quality.maxScore')"
          style="width: 110px"
          data-testid="content-quality-filter-max"
        />
        <a-button type="primary" data-testid="content-quality-search-btn" @click="search">
          {{ $t('views.common.query') }}
        </a-button>
        <a-button data-testid="content-quality-refresh-btn" :loading="loading" @click="load">
          {{ $t('views.common.refresh') }}
        </a-button>
      </div>
      <div class="mac-quality__hint">{{ $t('views.content_quality.hint') }}</div>
    </div>

    <!-- 分布：筛选范围内按 20 分一档（不受分页影响），直方图与表格同源一次请求 -->
    <a-card size="small" class="mac-quality__dist" :title="$t('views.content_quality.distribution')">
      <template #extra>
        <span class="mac-quality__muted">{{ $t('views.content_quality.total', { n: pager.total }) }}</span>
      </template>
      <!-- 分布全 0 而列表有行时**不画图**：一张全 0 的直方图会被读成"这些内容都得 0 分"，
           与旁边的表格自相矛盾。属对后端缺陷（不带 mid 时 distribution 恒 0）的临时兜底，
           后端修好后这段可删、回到只渲染 VChart。 -->
      <div v-if="distributionUnavailable" class="mac-quality__dist-empty" data-testid="content-quality-dist-unavailable">
        {{ $t('views.content_quality.distributionUnavailable') }}
      </div>
      <VChart v-else class="mac-quality__chart" :option="distributionOption" autoresize />
    </a-card>

    <!-- 表格整宽（v11 有 9 列，和侧栏并排会把「操作」这类 fixed 列挤到压住别列） -->
    <a-table
          data-testid="content-quality-table"
      :columns="columns"
      :data-source="rows"
      :pagination="pagination"
      :loading="loading"
      :row-key="rowKeyOf"
      size="small"
      :scroll="{ x: 1100 }"
      @change="onTableChange"
    >
      <template #bodyCell="{ column, record }">
        <template v-if="column.key === 'content'">
          <a-tag>{{ midLabel(record.mid) }}</a-tag>
          <span class="mac-quality__name">{{ record.name || '—' }}</span>
          <span class="mac-quality__muted">#{{ record.rid }}</span>
        </template>
        <template v-else-if="column.key === 'total_score'">
          <span class="mac-quality__total" data-testid="content-quality-row-total">{{ formatScore(record.total_score) }}</span>
          <span class="mac-quality__unit">{{ $t('views.content_quality.scoreUnit') }}</span>
        </template>
        <template v-else-if="isV10Key(column.key)">
          <span :class="{ 'mac-quality__low': scoreNeedsWork(asRow(record), String(column.key)) }">{{ formatScore(record[column.key]) }}</span>
          <span class="mac-quality__unit">{{ $t('views.content_quality.scoreUnit') }}</span>
        </template>
        <template v-else-if="column.key === 'is_cold_start'">
          <a-tag :color="Number(record.is_cold_start) === 1 ? 'orange' : 'default'" data-testid="content-quality-cold-cell">
            {{ Number(record.is_cold_start) === 1 ? $t('views.content_quality.coldStartYes') : $t('views.content_quality.coldStartNo') }}
          </a-tag>
        </template>
        <template v-else-if="column.key === 'computed_at'">{{ formatTime(record.computed_at) }}</template>
        <template v-else-if="column.key === 'action'">
          <a-space size="small">
            <a data-testid="content-quality-detail-link" @click="openDetail(asRow(record))">
              {{ $t('views.common.detail') }}
            </a>
            <a data-testid="content-quality-row-edit" @click="goEdit(asRow(record))">
              {{ $t('views.content_quality.editContent') }}
            </a>
          </a-space>
        </template>
      </template>
    </a-table>

    <!-- 两张建议名单放在表格**下方**（用户 2026-09-20 指定；v10 是右侧栏，但 v11 表格 9 列更宽，
         并排会挤坏表格）。数据用同一端点「排序 + 分页」拿到，后端无需新增接口 -->
    <a-row :gutter="16" class="mac-quality__sides">
      <a-col :span="12">
        <a-card size="small" class="mac-quality__side" :title="$t('views.content_quality.cleanListTitle')">
          <a-list size="small" :data-source="cleanList" :loading="sideLoading" data-testid="content-quality-clean-list">
            <template #renderItem="{ item }">
              <a-list-item>
                <div class="mac-quality__side-row">
                  <a-tag>{{ midLabel(item.mid) }}</a-tag>
                  <span class="mac-quality__side-name">{{ item.name || '—' }}</span>
                  <span class="mac-quality__muted">#{{ item.rid }}</span>
                  <span class="mac-quality__side-score">
                    {{ formatScore(item.total_score) }}<span class="mac-quality__unit">{{ $t('views.content_quality.scoreUnit') }}</span>
                  </span>
                  <span class="mac-quality__side-actions">
                    <a data-testid="content-quality-clean-detail" @click="openDetail(item)">{{ $t('views.common.detail') }}</a>
                    <a data-testid="content-quality-clean-edit" @click="goEdit(item)">{{ $t('views.content_quality.editContent') }}</a>
                  </span>
                </div>
              </a-list-item>
            </template>
          </a-list>
        </a-card>
      </a-col>
      <a-col :span="12">
        <a-card size="small" class="mac-quality__side" :title="$t('views.content_quality.recommendListTitle')">
          <a-list size="small" :data-source="recommendList" :loading="sideLoading" data-testid="content-quality-recommend-list">
            <template #renderItem="{ item }">
              <a-list-item>
                <div class="mac-quality__side-row">
                  <a-tag>{{ midLabel(item.mid) }}</a-tag>
                  <span class="mac-quality__side-name">{{ item.name || '—' }}</span>
                  <span class="mac-quality__muted">#{{ item.rid }}</span>
                  <span class="mac-quality__side-score">
                    {{ formatScore(item.total_score) }}<span class="mac-quality__unit">{{ $t('views.content_quality.scoreUnit') }}</span>
                  </span>
                  <span class="mac-quality__side-actions">
                    <a data-testid="content-quality-recommend-mark" @click="markRecommend(item)">{{ $t('views.content_quality.markRecommend') }}</a>
                    <a data-testid="content-quality-recommend-detail" @click="openDetail(item)">{{ $t('views.common.detail') }}</a>
                    <a data-testid="content-quality-recommend-edit" @click="goEdit(item)">{{ $t('views.content_quality.editContent') }}</a>
                  </span>
                </div>
              </a-list-item>
            </template>
          </a-list>
        </a-card>
      </a-col>
    </a-row>

    <!-- 明细：六分项 + 总分（只读预计算结果，服务端没算过的行 404） -->
    <a-modal
      v-model:open="detailOpen"
      :title="$t('views.content_quality.detailTitle', { name: detail?.name || '' })"
      :width="640"
      :footer="null"
    >
      <a-spin :spinning="detailLoading">
        <a-descriptions v-if="detail" bordered size="small" :column="2" data-testid="content-quality-detail-modal">
          <a-descriptions-item :label="$t('views.content_quality.module')">{{ midLabel(detail.mid) }}</a-descriptions-item>
          <a-descriptions-item label="ID">{{ detail.rid }}</a-descriptions-item>
          <a-descriptions-item :label="$t('views.content_quality.content')" :span="2">{{ detail.name || '—' }}</a-descriptions-item>
          <a-descriptions-item :label="$t('views.content_quality.totalScore')">
            <span class="mac-quality__total">{{ formatScore(detail.total_score) }}</span>
            <span class="mac-quality__unit">{{ $t('views.content_quality.scoreUnit') }}</span>
          </a-descriptions-item>
          <a-descriptions-item :label="$t('views.content_quality.computedAt')">{{ formatTime(detail.computed_at) }}</a-descriptions-item>
          <a-descriptions-item v-for="key in CONTENT_QUALITY_V10_KEYS" :key="key" :label="$t(`views.content_quality.${key}`)">
            <span :class="{ 'mac-quality__low': scoreNeedsWork(detail, key) }">{{ formatScore(detail[key]) }}</span>
            <span class="mac-quality__unit">{{ $t('views.content_quality.scoreUnit') }}</span>
          </a-descriptions-item>
          <a-descriptions-item :label="$t('views.content_quality.coldStart')" :span="2">
            {{ Number(detail.is_cold_start) === 1 ? $t('views.content_quality.coldStartYes') : $t('views.content_quality.coldStartNo') }}
          </a-descriptions-item>
          <a-descriptions-item :label="$t('views.content_quality.diagnostics')" :span="2">
            <span class="mac-quality__muted">{{ $t('views.content_quality.diagnosticsHint') }}</span>
          </a-descriptions-item>
          <a-descriptions-item
            v-for="key in CONTENT_QUALITY_SCORE_KEYS"
            :key="key"
            :label="$t(`views.content_quality.${key}`)"
          >
            <template v-if="key === 'score_cover'">
              <a-tag :color="Number(detail[key]) === 100 ? 'green' : 'default'">
                {{ Number(detail[key]) === 100 ? $t('views.content_quality.coverYes') : $t('views.content_quality.coverNo') }}
              </a-tag>
            </template>
            <template v-else>
              <span :class="{ 'mac-quality__low': Number(detail[key]) < SCORE_NEEDS_WORK }">{{ detail[key] }}</span>
              <span class="mac-quality__unit">{{ $t('views.content_quality.scoreUnit') }}</span>
            </template>
          </a-descriptions-item>
        </a-descriptions>
      </a-spin>
    </a-modal>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import type { TablePaginationConfig } from 'ant-design-vue'
  import VChart from 'vue-echarts'
  import { use } from 'echarts/core'
  import { CanvasRenderer } from 'echarts/renderers'
  import { BarChart } from 'echarts/charts'
  import { GridComponent, TooltipComponent } from 'echarts/components'
  import { ApiError } from '@/adapters/http'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import {
    CONTENT_QUALITY_BUCKETS,
    CONTENT_QUALITY_MIDS,
    CONTENT_QUALITY_SCORE_KEYS,
    CONTENT_QUALITY_SORTS,
    CONTENT_QUALITY_V10_KEYS,
    fetchContentQualityDetail,
    fetchContentQualityRank,
    markContentQualityRecommend,
    type ContentQualityDistribution,
    type ContentQualityScore,
    type ContentQualityMid,
    type ContentQualityV10Key,
  } from '@/api/contentQuality'
  import { useRouter } from 'vue-router'
  import { useMenuStore } from '@/store/modules/menu'
  import { useI18n } from '@/hooks/useI18n'

  use([CanvasRenderer, BarChart, GridComponent, TooltipComponent])

  const { t } = useI18n()
  const router = useRouter()
  const menuStore = useMenuStore()

  defineOptions({ name: 'ContentQualityIndexPage' })

  const pageTitle = computed(() => t('views.content_quality.pageTitle'))
  const loading = ref(false)
  const rows = ref<ContentQualityScore[]>([])
  /** 侧栏两张名单：待清理取最低 10 条、推荐位建议取最高 10 条（同端点排序 + 取前 10，照 v10 不翻页） */
  const SIDE_LIST_LIMIT = 10
  const cleanList = ref<ContentQualityScore[]>([])
  const recommendList = ref<ContentQualityScore[]>([])
  const sideLoading = ref(false)
  const distribution = ref<ContentQualityDistribution | null>(null)
  const filters = reactive({
    mid: undefined as number | undefined,
    sort: 'asc' as string,
    minScore: undefined as number | undefined,
    maxScore: undefined as number | undefined,
  })
  const pager = reactive({ page: 1, limit: 20, total: 0 })

  const detailOpen = ref(false)
  const detailLoading = ref(false)
  const detail = ref<ContentQualityScore | null>(null)

  const MID_LABEL_KEYS: Record<number, string> = {
    1: 'views.content_quality.moduleVod',
    2: 'views.content_quality.moduleArt',
    12: 'views.content_quality.moduleManga',
  }

  function midLabel(value: number | string | undefined) {
    const key = MID_LABEL_KEYS[Number(value)]
    return key ? t(key) : String(value ?? '—')
  }

  const midOptions = computed(() =>
    CONTENT_QUALITY_MIDS.map((value) => ({ label: midLabel(value), value })),
  )

  const sortOptions = computed(() =>
    CONTENT_QUALITY_SORTS.map((value) => ({
      label: value === 'asc' ? t('views.content_quality.sortLowFirst') : t('views.content_quality.sortHighFirst'),
      value,
    })),
  )

  /** 五档的配色（低分偏暖、高分偏绿），索引与 CONTENT_QUALITY_BUCKETS 一一对应 */
  const BUCKET_COLORS = [
    { from: '#ff9c8a', to: '#f5222d' },
    { from: '#ffc069', to: '#fa8c16' },
    { from: '#ffe58f', to: '#faad14' },
    { from: '#b7eb8f', to: '#73d13d' },
    { from: '#95de64', to: '#389e0d' },
  ]

  /** 直方图：五档固定，档位标签直接取契约里的键，不自己拼区间 */
  const distributionOption = computed(() => {
    const counts = CONTENT_QUALITY_BUCKETS.map((b) => Number(distribution.value?.[b] ?? 0))
    const max = Math.max(1, ...counts)
    return {
      grid: { left: 8, right: 8, top: 32, bottom: 4, containLabel: true },
      tooltip: { trigger: 'axis', axisPointer: { type: 'shadow' } },
      xAxis: {
        type: 'category',
        data: [...CONTENT_QUALITY_BUCKETS],
        axisTick: { show: false },
        axisLine: { lineStyle: { color: '#e2e8f0' } },
        axisLabel: { color: '#94a3b8', fontSize: 12 },
      },
      // 数值已标在柱顶，纵轴只在有刻度意义时保留（最高档为 0 时干脆不画）
      yAxis: { type: 'value', minInterval: 1, max, show: max > 1, splitLine: { lineStyle: { color: '#f1f5f9' } }, axisLabel: { color: '#94a3b8', fontSize: 12 } },
      series: [
        {
          type: 'bar',
          barWidth: '42%',
          // 按分数段上色：60 分以下偏暖（该改的），60 分以上偏绿（健康）——
          // 与表格里低于 60 标红同一套语义，一眼看出分数堆在哪一端
          data: counts.map((value, i) => ({
            value,
            itemStyle: {
              borderRadius: [6, 6, 0, 0],
              color: {
                type: 'linear',
                x: 0, y: 0, x2: 0, y2: 1,
                colorStops: [
                  { offset: 0, color: BUCKET_COLORS[i].from },
                  { offset: 1, color: BUCKET_COLORS[i].to },
                ],
              },
            },
          })),
          label: { show: true, position: 'top', color: '#64748b', fontSize: 12 },
        },
      ],
    }
  })

  const distributionUnavailable = computed(() => {
    const dist = distribution.value
    if (!dist || pager.total <= 0) return false
    return CONTENT_QUALITY_BUCKETS.every((b) => Number(dist[b] ?? 0) === 0)
  })

  const columns = computed(() => [
    { title: t('views.content_quality.content'), key: 'content', width: 300 },
    { title: t('views.content_quality.totalScore'), dataIndex: 'total_score', key: 'total_score', width: 90 },
    ...CONTENT_QUALITY_V10_KEYS.map((key) => ({
      title: t(`views.content_quality.${key}`),
      dataIndex: key,
      key,
      width: 90,
    })),
    { title: t('views.content_quality.coldStart'), key: 'is_cold_start', width: 80 },
    { title: t('views.content_quality.computedAt'), key: 'computed_at', width: 150 },
    { title: t('views.common.action'), key: 'action', width: 130, fixed: 'right' as const },
  ])

  const pagination = computed<TablePaginationConfig>(() => ({
    current: pager.page,
    pageSize: pager.limit,
    total: pager.total,
    showSizeChanger: true,
    showTotal: (n) => t('views.content_quality.total', { n }),
  }))

  /* 低于这个分数的分项标红：六分项的意义就是"该改哪一项"，得一眼看出来 */
  const SCORE_NEEDS_WORK = 60

  /** 内容模块 → 菜单里的 controller（编辑页路径靠它查组 id） */
  const EDIT_CONTROLLER_BY_MID: Record<number, string> = { 1: 'vod', 2: 'art', 12: 'manga' }

  /* 冷启动的行为分、互动分是「没有数据」记的 0，不是「该改」，不标红 */
  const scoreNeedsWork = (row: ContentQualityScore, key: string) =>
    !(Number(row.is_cold_start) === 1 && (key === 'score_behavior' || key === 'score_interact')) &&
    Number(row[key as ContentQualityV10Key] ?? 0) < SCORE_NEEDS_WORK

  const isV10Key = (key: unknown): key is ContentQualityV10Key => (CONTENT_QUALITY_V10_KEYS as readonly unknown[]).includes(key)

  /** 分数两位小数（v10 `decimal(5,2)`），整数也显示成 71.00 这类形式，便于列内对齐比较 */
  function formatScore(raw: number | string | null | undefined) {
    return Number(raw ?? 0).toFixed(2)
  }

  const asRow = (record: unknown) => record as ContentQualityScore

  /* 契约里 (mid, rid) 就是这张表的联合主键，直接用它做 row-key，不往行数据里塞字段 */
  const rowKeyOf = (row: ContentQualityScore) => `${row.mid}-${row.rid}`

  function formatTime(raw: string | null | undefined) {
    return raw ? String(raw).replace('T', ' ').slice(0, 19) : '—'
  }

  async function load() {
    loading.value = true
    try {
      const data = await fetchContentQualityRank({
        page: pager.page,
        limit: pager.limit,
        mid: filters.mid,
        sort: filters.sort as 'asc' | 'desc',
        minScore: filters.minScore ?? undefined,
        maxScore: filters.maxScore ?? undefined,
      })
      rows.value = data.list
      distribution.value = data.distribution
      await loadSides()
      pager.total = data.total
      pager.page = data.page
      pager.limit = data.limit
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  /* 照 v10 `ContentQuality::index`：两张名单固定最低/最高 10 条，只受模块筛选影响，不受分数区间影响、不翻页，
     排除冷启动内容（它们只有完整度与时效分，排名没有参考意义） */
  async function loadSides() {
    sideLoading.value = true
    try {
      const [low, high] = await Promise.all([
        fetchContentQualityRank({ mid: filters.mid, sort: 'asc', page: 1, limit: SIDE_LIST_LIMIT, excludeColdStart: true }),
        fetchContentQualityRank({ mid: filters.mid, sort: 'desc', page: 1, limit: SIDE_LIST_LIMIT, excludeColdStart: true }),
      ])
      cleanList.value = low.list
      recommendList.value = high.list
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      sideLoading.value = false
    }
  }

  /* 跳到该内容的编辑页：组 id 从菜单里按 controller 查，不硬编码 /mac/4 这类魔数 */
  function goEdit(row: ContentQualityScore) {
    const controller = EDIT_CONTROLLER_BY_MID[Number(row.mid)]
    if (!controller) return
    const mod = menuStore.modules.find((m) => m.items.some((it) => it.controller === controller))
    if (!mod) return
    router.push({ path: `/mac/${mod.id}/${controller}/info`, query: { id: String(row.rid) } })
  }

  /* 照 v10 `markRecommend`：服务端只确认有质量分记录、不写库，推荐位要到编辑页手动确认（提示文案即 v10 原文） */
  async function markRecommend(row: ContentQualityScore) {
    try {
      await markContentQualityRecommend(row.mid as ContentQualityMid, row.rid)
      message.success(t('views.content_quality.markRecommendOk'))
    } catch (e) {
      if (e instanceof ApiError && e.error === 'not_found') {
        message.error(t('views.content_quality.detailMissing'))
      } else {
        message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
      }
    }
  }

  function search() {
    pager.page = 1
    load()
  }

  function onTableChange(pag: TablePaginationConfig) {
    pager.page = pag.current || 1
    pager.limit = pag.pageSize || 20
    load()
  }

  async function openDetail(record: ContentQualityScore) {
    detailOpen.value = true
    detailLoading.value = true
    detail.value = null
    try {
      detail.value = await fetchContentQualityDetail(record.mid, record.rid)
    } catch (e) {
      /* 契约口径：内容不存在与「存在但没算过」都返回 404、不区分，所以按稳定字段
         `error` 走本页词条，不能直接透传后端文案（那句是泛化的，且不随界面语言）。 */
      if (e instanceof ApiError && e.error === 'not_found') {
        message.error(t('views.content_quality.detailMissing'))
      } else {
        message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
      }
      detailOpen.value = false
    } finally {
      detailLoading.value = false
    }
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-quality__toolbar {
    margin-bottom: 12px;
  }

  .mac-quality__hint {
    margin-top: 8px;
    color: rgb(0 0 0 / 45%);
    font-size: 12px;
    line-height: 1.5;
  }

  .mac-quality__dist {
    margin-bottom: 12px;
  }

  .mac-quality__chart {
    height: 160px;
  }

  .mac-quality__dist-empty {
    height: 160px;
    display: flex;
    align-items: center;
    justify-content: center;
    color: rgb(0 0 0 / 45%);
    font-size: 13px;
  }

  .mac-quality__name {
    margin: 0 6px;
  }

  .mac-quality__muted {
    color: rgb(0 0 0 / 45%);
  }

  .mac-quality__total {
    font-weight: 600;
  }

  .mac-quality__low {
    color: #d4380d;
    font-weight: 600;
  }

  .mac-quality__sides {
    margin-top: 12px;
  }

  .mac-quality__side {
    height: 100%;
  }

  /* 一条一行：名称占弹性宽度、超长省略；分数与操作靠右不折 */
  .mac-quality__side-row {
    display: flex;
    align-items: center;
    gap: 6px;
    width: 100%;
    min-width: 0;
  }

  .mac-quality__side-name {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .mac-quality__side-score,
  .mac-quality__side-actions {
    flex: none;
  }

  .mac-quality__side-actions {
    display: flex;
    gap: 10px;
    margin-left: 6px;
    font-size: 12px;
  }

  .mac-quality__side-score {
    margin-left: auto;
    font-weight: 600;
  }

  /* 单位比数值淡一档：读起来是"67 分"，不像多了一列 */
  .mac-quality__unit {
    margin-left: 2px;
    color: rgb(0 0 0 / 45%);
    font-size: 12px;
  }
</style>
