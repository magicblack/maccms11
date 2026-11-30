<template>
  <div class="td-step" data-testid="td-footer-step">
    <div class="td-card">
      <h3>{{ $t('views.theme_design.design.steps.footerStep.catsTitle') }}</h3>
      <div class="td-tip">{{ $t('views.theme_design.design.steps.footerStep.catsTip') }}</div>
      <a-spin :spinning="loadingTypes">
        <TdCatPicker :tree="tree" :selected="typeIds" @update="onTypeIds" />
      </a-spin>
    </div>

    <div class="td-card">
      <h3>{{ $t('views.theme_design.design.steps.footerStep.linksTitle') }}</h3>
      <div class="td-tip">{{ $t('views.theme_design.design.steps.footerStep.tip') }}</div>
      <div v-for="(link, index) in links" :key="index" class="td-link-row">
        <a-input
          :value="link.text"
          :placeholder="$t('views.theme_design.design.steps.footerStep.linkTextPh')"
          @update:value="(v: string) => patchLink(index, 'text', v)"
        />
        <a-input
          :value="link.url"
          :placeholder="$t('views.theme_design.design.steps.footerStep.linkUrlPh')"
          @update:value="(v: string) => patchLink(index, 'url', v)"
        />
        <a-button type="link" danger @click="removeLink(index)">{{ $t('views.common.delete') }}</a-button>
      </div>
      <a-button size="small" data-testid="td-footer-add" @click="addLink">{{ $t('views.theme_design.design.steps.footerStep.addLink') }}</a-button>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import { onMounted, ref, watch } from 'vue'
  import { message } from 'ant-design-vue'
  import { adminTypeList } from '@/api/generated/endpoints/admin-type'
  import type { ThemeDesignConfigFooter } from '@/api/generated/models'
  import { useI18n } from '@/hooks/useI18n'
  import TdCatPicker, { type TdCatNode } from '../components/TdCatPicker.vue'

  defineOptions({ name: 'ThemeDesignFooterStep' })

  type FooterLink = { text: string; url: string }

  const props = defineProps<{
    links: FooterLink[]
    typeIds: number[]
  }>()

  const emit = defineEmits<{ update: [footer: ThemeDesignConfigFooter] }>()

  const { t } = useI18n()
  const tree = ref<TdCatNode[]>([])
  const loadingTypes = ref(false)
  const typeIds = ref<number[]>([])
  const links = ref<FooterLink[]>([])

  watch(
    () => props.typeIds,
    (v) => {
      const next = (v || []).map(Number).filter((n) => n > 0)
      if (JSON.stringify(next) !== JSON.stringify(typeIds.value)) typeIds.value = next
    },
    { immediate: true, deep: true },
  )

  watch(
    () => props.links,
    (v) => {
      links.value = (v || []).map((l) => ({ text: l.text || '', url: l.url || '' }))
    },
    { immediate: true, deep: true },
  )

  function emitFooter() {
    emit('update', {
      type_ids: [...typeIds.value],
      links: links.value.map((l) => ({ text: l.text, url: l.url })),
    })
  }

  function onTypeIds(ids: number[]) {
    typeIds.value = ids
    emitFooter()
  }

  function patchLink(index: number, key: 'text' | 'url', value: string) {
    links.value = links.value.map((link, i) => (i === index ? { ...link, [key]: value } : link))
    emitFooter()
  }

  function removeLink(index: number) {
    links.value = links.value.filter((_, i) => i !== index)
    emitFooter()
  }

  function addLink() {
    links.value = [...links.value, { text: '', url: '' }]
    emitFooter()
  }

  onMounted(async () => {
    loadingTypes.value = true
    try {
      const res = (await adminTypeList()) as unknown as { items: TdCatNode[] }
      tree.value = (res.items || []).map((node) => ({
        ...node,
        id: Number(node.id),
        children: (node.children || []).map((c) => ({ ...c, id: Number(c.id) })),
      }))
      // v10：未配置时默认勾选全部顶级分类（仅展示；用户改动后再写入）
      if (typeIds.value.length === 0 && tree.value.length) {
        typeIds.value = tree.value.map((g) => Number(g.id))
        emitFooter()
      }
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.theme_design.design.steps.footerStep.tip'))
    } finally {
      loadingTypes.value = false
    }
  })
</script>
