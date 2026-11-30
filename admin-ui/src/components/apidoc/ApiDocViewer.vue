<!--
  后台「API 文档」：内嵌 Swagger UI 浏览本站 `/api/*` 与 `api.php` 旧入口。
  文档端点需要后台令牌，所以先用带令牌的 http 取 JSON，再交给 SwaggerUIBundle({ spec })；Swagger UI 静态资源本地打包。
-->
<template>
  <div class="mac-apidoc-viewer">
    <div class="mac-apidoc-viewer__bar">
      <span>{{ $t('views.system.apidoc.apiBase') }}</span>
      <a-typography-text code copyable data-testid="apidoc-api-base">{{ apiBase }}</a-typography-text>
      <a-button :disabled="!spec" data-testid="apidoc-download-btn" @click="download">
        {{ $t('views.system.apidoc.downloadSpec') }}
      </a-button>
    </div>
    <a-alert v-if="errorText" type="error" :message="errorText" show-icon />
    <a-spin :spinning="loading">
      <div ref="container" class="mac-apidoc-viewer__ui" data-testid="apidoc-swagger" />
    </a-spin>
  </div>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref, shallowRef } from 'vue'
  import { http } from '@/adapters/http'
  import { withDeployPrefix } from '@/utils/deployPath'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'ApiDocViewer' })

  type SwaggerBundle = (options: Record<string, unknown>) => unknown
  type OpenApiDoc = { servers?: Array<{ url?: string }> } & Record<string, unknown>

  const { t } = useI18n()
  const container = ref<HTMLElement | null>(null)
  const spec = shallowRef<OpenApiDoc | null>(null)
  const loading = ref(false)
  const errorText = ref('')

  const apiBase = computed(() => spec.value?.servers?.[0]?.url ?? '')

  const ASSET_BASE = withDeployPrefix(`${import.meta.env.BASE_URL}static/swagger-ui/`)

  function loadAsset(tag: 'script' | 'link', url: string): Promise<void> {
    if (document.querySelector(`[data-swagger-asset="${url}"]`)) return Promise.resolve()
    return new Promise((resolve, reject) => {
      const el = document.createElement(tag)
      el.setAttribute('data-swagger-asset', url)
      if (el instanceof HTMLScriptElement) el.src = url
      else {
        el.rel = 'stylesheet'
        el.href = url
      }
      el.onload = () => resolve()
      el.onerror = () => reject(new Error(url))
      document.head.appendChild(el)
    })
  }

  async function load() {
    loading.value = true
    errorText.value = ''
    try {
      const [doc] = await Promise.all([
        // 响应体直接是 OpenAPI 对象、不套成功信封（同 v10），所以按 Blob 取再自己解析；鉴权与错误信封由 asBlob 分支处理
        http.get<Blob>('/admin/api-doc/openapi', { asBlob: true }).then(async (blob) => JSON.parse(await blob.text()) as OpenApiDoc),
        loadAsset('link', `${ASSET_BASE}swagger-ui.css`),
        loadAsset('script', `${ASSET_BASE}swagger-ui-bundle.js`),
      ])
      spec.value = doc
      const bundle = (window as unknown as { SwaggerUIBundle?: SwaggerBundle }).SwaggerUIBundle
      if (!bundle || !container.value) throw new Error('Swagger UI')
      bundle({ spec: doc, domNode: container.value, deepLinking: false, docExpansion: 'none', defaultModelsExpandDepth: -1 })
    } catch (e) {
      errorText.value = `${t('views.common.loadFailed')}${e instanceof Error && e.message ? `：${e.message}` : ''}`
    } finally {
      loading.value = false
    }
  }

  function download() {
    if (!spec.value) return
    const blob = new Blob([JSON.stringify(spec.value, null, 2)], { type: 'application/json' })
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = 'openapi.json'
    a.click()
    URL.revokeObjectURL(url)
  }

  onMounted(load)
</script>

<style scoped lang="less">
  .mac-apidoc-viewer__bar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    margin-bottom: 12px;
  }

  .mac-apidoc-viewer__ui {
    min-height: 300px;
  }
</style>
