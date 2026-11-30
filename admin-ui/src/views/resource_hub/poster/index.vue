<template>
  <MacPageShell :title="$t('views.resource_hub.poster.title')" :loading="loading" :show-footer="false">
    <div class="mac-poster__toolbar mac-flex-wrap">
      <a-radio-group v-model:value="filter" button-style="solid" data-testid="poster-filter" @change="reload(1)">
        <a-radio-button value="all">{{ $t('views.resource_hub.poster.filterAll') }}</a-radio-button>
        <a-radio-button value="recommended">{{ $t('views.resource_hub.poster.filterRecommended') }}</a-radio-button>
        <a-radio-button value="not_recommended">{{ $t('views.resource_hub.poster.filterNotRecommended') }}</a-radio-button>
      </a-radio-group>
      <span class="mac-poster__count" data-testid="poster-recommended-count">
        {{ $t('views.resource_hub.poster.recommendedCount', { n: recommendedCount }) }}
      </span>
      <span class="mac-poster__spacer" />
      <span class="mac-poster__selected">{{ $t('views.resource_hub.poster.selected', { n: selected.length }) }}</span>
      <a-select v-model:value="level" style="width: 120px" data-testid="poster-level">
        <a-select-option v-for="n in 9" :key="n" :value="n">{{ $t('views.resource_hub.poster.levelN', { n }) }}</a-select-option>
      </a-select>
      <a-button type="primary" :disabled="!selected.length" :loading="saving" data-testid="poster-set" @click="apply(level)">
        {{ $t('views.resource_hub.poster.setRecommend') }}
      </a-button>
      <a-button :disabled="!selected.length" :loading="saving" data-testid="poster-unset" @click="apply(0)">
        {{ $t('views.resource_hub.poster.unsetRecommend') }}
      </a-button>
    </div>

    <a-empty v-if="!loading && !items.length" :description="$t('views.resource_hub.poster.empty')" />
    <div v-else class="mac-poster__grid" data-testid="poster-grid">
      <div
        v-for="item in items"
        :key="item.id"
        class="mac-poster__card"
        :class="{ 'is-selected': selected.includes(item.id) }"
        :data-testid="`poster-card-${item.id}`"
        @click="toggle(item.id)"
      >
        <div class="mac-poster__img">
          <img :src="resolveUploadPreviewUrl(item.pic)" :alt="item.name" loading="lazy" />
          <a-tag v-if="item.level > 0" color="green" class="mac-poster__level">
            {{ $t('views.resource_hub.poster.levelN', { n: item.level }) }}
          </a-tag>
          <a-checkbox class="mac-poster__check" :checked="selected.includes(item.id)" @click.stop="toggle(item.id)" />
        </div>
        <div class="mac-poster__name" :title="item.name">{{ item.name }}</div>
        <div class="mac-poster__meta">{{ $t('views.resource_hub.poster.hits', { n: item.hits }) }}</div>
      </div>
    </div>

    <div class="mac-poster__pager">
      <a-pagination
        v-model:current="page"
        v-model:page-size="perPage"
        :total="total"
        :page-size-options="['40', '80', '120', '200']"
        show-size-changer
        @change="reload"
      />
    </div>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { onMounted, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { fetchVodPosters, type VodPosterFilter, type VodPosterItem } from '@/api/vodPoster'
  import { patchVodField } from '@/api/vod'
  import { resolveUploadPreviewUrl } from '@/api/upload'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'ResourceHubPosterPage' })

  const { t } = useI18n()

  const loading = ref(false)
  const saving = ref(false)
  const filter = ref<VodPosterFilter>('all')
  const page = ref(1)
  const perPage = ref(40)
  const total = ref(0)
  const recommendedCount = ref(0)
  const items = ref<VodPosterItem[]>([])
  const selected = ref<number[]>([])
  /** v10 `setRecommend` 缺省等级 9 */
  const level = ref(9)

  async function reload(toPage?: number) {
    if (typeof toPage === 'number') page.value = toPage
    loading.value = true
    try {
      const res = await fetchVodPosters(filter.value, page.value, perPage.value)
      items.value = res.items
      total.value = res.pagination.total
      recommendedCount.value = res.recommended_count
      selected.value = []
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  function toggle(id: number) {
    selected.value = selected.value.includes(id) ? selected.value.filter((x) => x !== id) : [...selected.value, id]
  }

  async function apply(value: number) {
    if (!selected.value.length) return
    saving.value = true
    try {
      await patchVodField(selected.value, 'vod_level', value)
      message.success(t('views.common.saveSuccess'))
      await reload()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  onMounted(() => reload(1))
</script>

<style lang="less" scoped>
  .mac-poster__toolbar {
    display: flex;
    align-items: center;
    gap: 12px;
    margin-bottom: 16px;
  }
  .mac-poster__spacer {
    flex: 1;
  }
  .mac-poster__count,
  .mac-poster__selected {
    color: var(--mac-text-secondary, #666);
  }
  .mac-poster__grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(140px, 1fr));
    gap: 16px;
  }
  .mac-poster__card {
    cursor: pointer;
    border: 2px solid transparent;
    border-radius: 8px;
    padding: 4px;
    &.is-selected {
      border-color: var(--ant-color-primary, #1677ff);
    }
  }
  /* 封面框按图片实际方向自适应：
     原先写死 aspect-ratio: 3/4 + object-fit: cover，横版海报(16:9)被硬塞进竖版框，
     要么裁掉主体要么拉变形。改为容器定高 + contain，横竖版均由图片自身比例决定。 */
  .mac-poster__img {
    position: relative;
    height: 180px;
    display: flex;
    align-items: center;
    justify-content: center;
    background: #f2f2f2;
    border-radius: 6px;
    overflow: hidden;
    img {
      /* 宽高都交给图片自然比例，由 max-* 约束到容器内；
         触到哪个方向的边界就按那个方向填满，另一个方向留白，永不变形 */
      max-width: 100%;
      max-height: 100%;
      width: auto;
      height: auto;
      object-fit: contain;
      display: block;
    }
  }
  .mac-poster__level {
    position: absolute;
    left: 6px;
    top: 6px;
  }
  .mac-poster__check {
    position: absolute;
    right: 6px;
    top: 6px;
  }
  .mac-poster__name {
    margin-top: 6px;
    font-size: 13px;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }
  .mac-poster__meta {
    font-size: 12px;
    color: var(--mac-text-secondary, #888);
  }
  .mac-poster__pager {
    margin-top: 16px;
    text-align: right;
  }
</style>
