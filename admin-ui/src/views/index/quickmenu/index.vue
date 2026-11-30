<template>
  <MacPageShell :title="pageTitle" :loading="loading" :show-footer="false">
    <a-alert
      type="info"
      show-icon
      class="mac-quickmenu__tip"
      :message="$t('views.index.quickmenu.kb1a369')"
      :description="$t('views.index.quickmenu.kc13365')"
    />

    <a-form layout="vertical" class="mac-quickmenu__form" data-testid="quickmenu-form">
      <a-form-item :label="$t('views.index.quickmenu.k6685e3')">
        <a-textarea
          v-model:value="quickmenuText"
          :rows="24"
          :placeholder="$t('views.index.quickmenu.kf3971e')"
          data-testid="quickmenu-textarea"
        />
      </a-form-item>
      <a-form-item>
        <a-space>
          <a-button type="primary" data-testid="quickmenu-save-btn" :loading="saving" @click="submit">
            {{ $t('views.common.save') }}
          </a-button>
          <a-button data-testid="quickmenu-reset-btn" @click="reset">{{ $t('views.common.reset') }}</a-button>
        </a-space>
      </a-form-item>
    </a-form>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, ref } from 'vue'
  import { message } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { linesToList, listToLines } from '@/api/adminScopedConfig'
  import { fetchQuickmenuConfig, saveQuickmenuConfig } from '@/api/quickmenu'
  import { useI18n } from '@/hooks/useI18n'
  import { useMenuStore } from '@/store/modules/menu'

  const { t } = useI18n()

  defineOptions({ name: 'IndexQuickmenuPage' })

  const pageTitle = computed(() => t('views.index.quickmenu.k6ec5bc'))
  const loading = ref(false)
  const saving = ref(false)
  const quickmenuText = ref('')
  /** 最近一次 GET 回填的文本，「重置」回到这里（不是回到上次保存的内容） */
  const initialText = ref('')

  /** `items` 原样存字符串数组：每行一条「名称,地址」，前端不解析条目内容 */
  async function load() {
    loading.value = true
    try {
      const data = await fetchQuickmenuConfig()
      const text = listToLines(data?.items)
      quickmenuText.value = text
      initialText.value = text
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  function reset() {
    quickmenuText.value = initialText.value
  }

  async function submit() {
    saving.value = true
    try {
      // 一行一项、去空行；条目内容不解析（后端只存不解析，地址段格式不限）
      await saveQuickmenuConfig(linesToList(quickmenuText.value))
      message.success(t('views.common.saveSuccess'))
      await load()
      // ：快捷菜单显示在首页侧栏，保存后立即刷新
      await useMenuStore().loadQuickMenu()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  .mac-quickmenu__tip {
    margin-bottom: 16px;
  }

  .mac-quickmenu__form {
    max-width: 960px;
  }
</style>
