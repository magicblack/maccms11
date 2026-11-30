<template>
  <a-button :data-testid="`relation-pick-${testid}`" @click="openModal">
    {{ $t('components.contentRelation.pick') }}
  </a-button>
  <a-modal
    v-model:open="open"
    :title="$t(`components.contentRelation.title_${module}`)"
    width="90%"
    :ok-text="$t('components.contentRelation.confirm')"
    :ok-button-props="{ 'data-testid': `relation-confirm-${testid}` } as any"
    destroy-on-close
    @ok="confirm"
  >
    <div :data-testid="`relation-modal-${testid}`">
      <a-space wrap style="margin-bottom: 12px">
        <a-select
          v-model:value="filter.type"
          allow-clear
          style="width: 180px"
          :placeholder="$t('components.contentRelation.type')"
          :options="typeOptions"
          @change="search(1)"
        />
        <a-select
          v-model:value="filter.status"
          allow-clear
          style="width: 140px"
          :placeholder="$t('components.contentRelation.status')"
          :options="statusOptions"
          @change="search(1)"
        />
        <a-input-search
          v-model:value="filter.wd"
          style="width: 260px"
          allow-clear
          :placeholder="$t('components.contentRelation.keyword')"
          :data-testid="`relation-keyword-${testid}`"
          @search="search(1)"
        />
      </a-space>
      <a-table
        row-key="id"
        size="small"
        :loading="loading"
        :columns="columns"
        :data-source="rows"
        :row-selection="{ selectedRowKeys: selected, onChange: onSelect, preserveSelectedRowKeys: true }"
        :pagination="{ current: page, pageSize: limit, total, showSizeChanger: false, onChange: search }"
        :scroll="{ y: '55vh' }"
      />
    </div>
  </a-modal>
</template>

<script lang="ts" setup>
  /**
   * 关联内容「查询数据」。
   * 弹层是对应模块的后台列表（分类、状态、关键字筛选与分页），多选后「选择返回」把 ID 按 v10 `onSelectResult`
   * 规则追加进输入框；取消 / 关闭不改输入框，零勾选只提示、不写。
   */
  import { computed, reactive, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import { useI18n } from '@/hooks/useI18n'
  import { fetchArtList } from '@/api/art'
  import { fetchMangaList } from '@/api/manga'
  import { fetchTypeList } from '@/api/type'
  import { fetchVodList } from '@/api/vod'
  import { appendRelationIds } from '@/utils/contentRelations'

  type Module = 'vod' | 'art' | 'manga'
  type Row = { id: number; name: string; type_id: number; status: number }

  const MID: Record<Module, number> = { vod: 1, art: 2, manga: 12 }

  const props = defineProps<{ module: Module; value?: string; testid: string }>()
  const emit = defineEmits<{ (e: 'update:value', value: string): void }>()
  const { t } = useI18n()

  const open = ref(false)
  const loading = ref(false)
  const rows = ref<Row[]>([])
  const total = ref(0)
  const page = ref(1)
  const limit = 20
  const selected = ref<number[]>([])
  const filter = reactive<{ wd: string; type?: number; status?: string }>({ wd: '' })
  const typeOptions = ref<{ value: number; label: string }[]>([])

  const statusOptions = computed(() => [
    { value: '1', label: t('components.contentRelation.statusOn') },
    { value: '0', label: t('components.contentRelation.statusOff') },
  ])
  const columns = computed(() => [
    { title: 'ID', dataIndex: 'id', width: 90 },
    { title: t('components.contentRelation.name'), dataIndex: 'name' },
    {
      title: t('components.contentRelation.type'),
      dataIndex: 'type_id',
      width: 180,
      // 列表行只有 type_id（`/admin/vods` 等不带分类名），分类名取筛选下拉已加载的同一份分类。
      customRender: ({ value }: { value: number }) => typeOptions.value.find((o) => o.value === Number(value))?.label || String(value || ''),
    },
    {
      title: t('components.contentRelation.status'),
      dataIndex: 'status',
      width: 100,
      customRender: ({ value }: { value: number }) =>
        Number(value) === 1 ? t('components.contentRelation.statusOn') : t('components.contentRelation.statusOff'),
    },
  ])

  async function loadTypes() {
    if (typeOptions.value.length) return
    try {
      const res = await fetchTypeList({ mid: MID[props.module] })
      typeOptions.value = (res.list || []).map((r) => ({ value: Number(r.type_id), label: r.type_name }))
    } catch {
      typeOptions.value = []
    }
  }

  async function search(p = 1) {
    page.value = p
    loading.value = true
    try {
      const params = {
        page: p,
        limit,
        wd: filter.wd || undefined,
        type: filter.type ? String(filter.type) : undefined,
        status: filter.status,
      }
      if (props.module === 'vod') {
        const res = await fetchVodList(params)
        rows.value = res.list.map((r) => ({ id: r.vod_id, name: r.vod_name, type_id: Number(r.type_id || 0), status: Number(r.vod_status) }))
        total.value = res.total
      } else if (props.module === 'art') {
        const res = await fetchArtList(params)
        rows.value = res.list.map((r) => ({ id: r.art_id, name: r.art_name, type_id: Number(r.type_id || 0), status: Number(r.art_status) }))
        total.value = res.total
      } else {
        const res = await fetchMangaList(params)
        rows.value = res.list.map((r) => ({ id: r.manga_id, name: r.manga_name, type_id: Number(r.type_id || 0), status: Number(r.manga_status) }))
        total.value = res.total
      }
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('components.contentRelation.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  function onSelect(keys: (string | number)[]) {
    selected.value = keys.map((k) => Number(k))
  }

  function openModal() {
    selected.value = []
    filter.wd = ''
    filter.type = undefined
    filter.status = undefined
    open.value = true
    void loadTypes().then(() => search(1))
  }

  function confirm() {
    if (selected.value.length === 0) {
      // 零勾选：不写入、不清掉原值，弹层留着让站长继续选（v10 无论勾没勾都提示「添加成功」，这里改成明确提示）。
      message.warning(t('components.contentRelation.noneSelected'))
      return
    }
    const { value, added } = appendRelationIds(props.value || '', selected.value)
    emit('update:value', value)
    open.value = false
    message.success(added > 0 ? t('components.contentRelation.added', { n: added }) : t('components.contentRelation.allExist'))
  }
</script>
