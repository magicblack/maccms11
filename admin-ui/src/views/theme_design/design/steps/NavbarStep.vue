<template>
  <div class="td-step" data-testid="td-navbar-step">
    <div class="td-card">
      <h3>{{ $t('views.theme_design.design.steps.navbarStep.title') }}</h3>
      <div class="td-tip">{{ $t('views.theme_design.design.steps.navbarStep.tip') }}</div>
      <a-spin :spinning="loading">
        <TdCatPicker :tree="tree" :selected="selected" @update="onTypes" />
      </a-spin>
    </div>

    <div class="td-card">
      <h3>{{ $t('views.theme_design.design.steps.navbarStep.linksTitle') }}</h3>
      <div class="td-tip">{{ $t('views.theme_design.design.steps.navbarStep.linksTip') }}</div>
      <div v-for="(link, index) in links" :key="index" class="td-nav-link-group" :data-testid="`td-navbar-link-group-${index}`">
        <div class="td-link-row">
          <a-input
            :value="link.text"
            :placeholder="$t('views.theme_design.design.steps.navbarStep.linkTextPh')"
            :data-testid="`td-navbar-link-text-${index}`"
            @update:value="(v: string) => patchLink(index, 'text', v)"
          />
          <a-input
            :value="link.url"
            :placeholder="$t('views.theme_design.design.steps.navbarStep.linkUrlPh')"
            :data-testid="`td-navbar-link-url-${index}`"
            @update:value="(v: string) => patchLink(index, 'url', v)"
          />
          <a-button
            size="small"
            type="link"
            :data-testid="`td-navbar-add-child-${index}`"
            :disabled="(link.children?.length || 0) >= MAX_CHILDREN"
            @click="addChild(index)"
          >
            {{ $t('views.theme_design.design.steps.navbarStep.addChild') }}
          </a-button>
          <a-button type="link" danger :data-testid="`td-navbar-remove-link-${index}`" @click="removeLink(index)">
            {{ $t('views.common.delete') }}
          </a-button>
        </div>
        <div
          v-for="(child, cIdx) in link.children || []"
          :key="`${index}-${cIdx}`"
          class="td-link-row td-link-row--child"
        >
          <a-input
            :value="child.text"
            :placeholder="$t('views.theme_design.design.steps.navbarStep.childTextPh')"
            :data-testid="`td-navbar-link-child-text-${index}-${cIdx}`"
            @update:value="(v: string) => patchChild(index, cIdx, 'text', v)"
          />
          <a-input
            :value="child.url"
            :placeholder="$t('views.theme_design.design.steps.navbarStep.childUrlPh')"
            :data-testid="`td-navbar-link-child-url-${index}-${cIdx}`"
            @update:value="(v: string) => patchChild(index, cIdx, 'url', v)"
          />
          <a-button type="link" danger :data-testid="`td-navbar-remove-child-${index}-${cIdx}`" @click="removeChild(index, cIdx)">
            {{ $t('views.common.delete') }}
          </a-button>
        </div>
      </div>
      <a-button
        size="small"
        data-testid="td-navbar-add-link"
        :disabled="links.length >= MAX_LINKS"
        @click="addLink"
      >
        {{ $t('views.theme_design.design.steps.navbarStep.addLink') }}
      </a-button>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import { onMounted, ref, watch } from 'vue'
  import { message } from 'ant-design-vue'
  import { adminTypeList } from '@/api/generated/endpoints/admin-type'
  import type { ThemeDesignConfigNavbar } from '@/api/generated/models'
  import { useI18n } from '@/hooks/useI18n'
  import TdCatPicker, { type TdCatNode } from '../components/TdCatPicker.vue'

  defineOptions({ name: 'ThemeDesignNavbarStep' })

  type NavChild = { text: string; url: string }
  type NavLink = { text: string; url: string; children?: NavChild[] }

  const MAX_LINKS = 8
  const MAX_CHILDREN = 24

  const props = defineProps<{
    selected: number[]
    links: NavLink[]
  }>()
  const emit = defineEmits<{ update: [navbar: ThemeDesignConfigNavbar] }>()

  const { t } = useI18n()
  const tree = ref<TdCatNode[]>([])
  const loading = ref(false)
  const typeIds = ref<number[]>([])
  const links = ref<NavLink[]>([])

  function normalizeLink(l: NavLink): NavLink {
    const children = (l.children || [])
      .map((c) => ({ text: c.text || '', url: c.url || '' }))
      .slice(0, MAX_CHILDREN)
    const row: NavLink = { text: l.text || '', url: l.url || '' }
    if (children.length > 0) row.children = children
    return row
  }

  watch(
    () => props.selected,
    (v) => {
      const next = (v || []).map(Number).filter((n) => n > 0)
      if (JSON.stringify(next) !== JSON.stringify(typeIds.value)) typeIds.value = next
    },
    { immediate: true, deep: true },
  )

  watch(
    () => props.links,
    (v) => {
      links.value = (v || []).map((l) => normalizeLink(l))
    },
    { immediate: true, deep: true },
  )

  function emitNavbar() {
    emit('update', {
      type_ids: [...typeIds.value],
      links: links.value.map((l) => normalizeLink(l)),
    })
  }

  function onTypes(ids: number[]) {
    typeIds.value = ids
    emitNavbar()
  }

  function patchLink(index: number, key: 'text' | 'url', value: string) {
    links.value = links.value.map((link, i) => (i === index ? { ...link, [key]: value } : link))
    emitNavbar()
  }

  function removeLink(index: number) {
    links.value = links.value.filter((_, i) => i !== index)
    emitNavbar()
  }

  function addLink() {
    if (links.value.length >= MAX_LINKS) return
    links.value = [...links.value, { text: '', url: '' }]
    emitNavbar()
  }

  function addChild(index: number) {
    links.value = links.value.map((link, i) => {
      if (i !== index) return link
      const children = [...(link.children || [])]
      if (children.length >= MAX_CHILDREN) return link
      children.push({ text: '', url: '' })
      return { ...link, children }
    })
    emitNavbar()
  }

  function patchChild(index: number, cIdx: number, key: 'text' | 'url', value: string) {
    links.value = links.value.map((link, i) => {
      if (i !== index) return link
      const children = (link.children || []).map((c, j) => (j === cIdx ? { ...c, [key]: value } : c))
      return { ...link, children }
    })
    emitNavbar()
  }

  function removeChild(index: number, cIdx: number) {
    links.value = links.value.map((link, i) => {
      if (i !== index) return link
      const children = (link.children || []).filter((_, j) => j !== cIdx)
      const next: NavLink = { text: link.text, url: link.url }
      if (children.length > 0) next.children = children
      return next
    })
    emitNavbar()
  }

  onMounted(async () => {
    loading.value = true
    try {
      const res = (await adminTypeList()) as unknown as { items: TdCatNode[] }
      tree.value = (res.items || []).map((node) => ({
        ...node,
        id: Number(node.id),
        children: (node.children || []).map((c) => ({ ...c, id: Number(c.id) })),
      }))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.theme_design.design.steps.navbarStep.tip'))
    } finally {
      loading.value = false
    }
  })
</script>
