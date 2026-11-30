<template>
  <MacPageShell :title="pageTitle" :loading="loading" :saving="saving" wide @save="save" @reset="load">
    <template #headerExtra>
      <a-button data-testid="webpush-vapid-generate-btn" :loading="generating" @click="onGenerateVapid">{{ $t('views.system.configpush.generateVapid') }}</a-button>
      <a-button data-testid="pushqueue-open-btn" @click="queueOpen = true">{{ $t('views.system.configpush.k8b98a8') }}</a-button>
    </template>

    <a-alert
      type="info"
      show-icon
      class="mac-sys-form__banner"
      :message="$t('views.system.configpush.ka55f20')"
    />
    <SystemConfigFields :fields="activeFields" :config="form" @update="setVal" />

    <!-- 推送批次：本页的下钻视图，用抽屉而不是新占菜单项 -->
    <a-drawer v-model:open="queueOpen" :title="$t('views.system.configpush.k8b98a8')" width="1040" destroy-on-close>
      <PushQueuePanel />
    </a-drawer>
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed, onMounted, reactive, ref } from 'vue'
  import { message, Modal } from 'ant-design-vue'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import SystemConfigFields from '@/components/mac/SystemConfigFields.vue'
  import PushQueuePanel from '@/components/push/PushQueuePanel.vue'
  import type { ConfigField } from '@/composables/useConfigFieldHelpers'
  import { WEBPUSH_FIELDS, fetchWebpushConfig, generateVapidKeys, saveWebpushConfig } from '@/api/webpushConfig'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'SystemConfigpushPage' })

  const pageTitle = computed(() => t('views.system.configpush.k26b572'))
  const loading = ref(false)
  const saving = ref(false)
  const queueOpen = ref(false)
  const form = reactive<Record<string, string>>({})
  const loaded = ref<Record<string, string>>({})

  /** 数值走短文本、私钥走密码框、总开关走 a-switch（口径：数值用 a-input，不用 a-input-number） */
  const activeFields = computed<ConfigField[]>(() =>
    WEBPUSH_FIELDS.map((def) => {
      const base = { key: def.key, name: def.key, label: def.label, tip: def.tip, testid: def.testid }
      if (def.kind === 'secret') return { ...base, type: 'text', secret: true }
      if (def.kind === 'switch') return { ...base, type: 'switch' }
      return { ...base, type: 'text' }
    }),
  )

  function setVal(key: string, value: unknown) {
    form[key] = String(value ?? '')
  }

  async function load() {
    loading.value = true
    try {
      const cfg = await fetchWebpushConfig()
      Object.keys(form).forEach((k) => delete form[k])
      Object.assign(form, cfg)
      loaded.value = { ...cfg }
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.loadFailed'))
    } finally {
      loading.value = false
    }
  }

  /** 只提交改动过的键：私钥没动就不进 patch，不会被写成星号 */
  async function save() {
    const patch: Record<string, string> = {}
    for (const key of Object.keys(form)) {
      if (form[key] !== loaded.value[key]) patch[key] = form[key]
    }
    if (!Object.keys(patch).length) {
      message.info(t('views.system.configpush.k2a9b22'))
      return
    }
    saving.value = true
    try {
      const cfg = await saveWebpushConfig(patch)
      Object.keys(form).forEach((k) => delete form[k])
      Object.assign(form, cfg)
      loaded.value = { ...cfg }
      message.success(t('views.common.saveSuccess'))
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('views.common.saveFailed'))
    } finally {
      saving.value = false
    }
  }

  /** ：服务端生成并直接保存密钥对，只回公钥；换钥后已有订阅失效，先二次确认 */
  const generating = ref(false)
  function onGenerateVapid() {
    Modal.confirm({
      title: t('views.system.configpush.generateVapid'),
      content: t('views.system.configpush.generateVapidConfirm'),
      okType: 'danger',
      onOk: async () => {
        generating.value = true
        try {
          await generateVapidKeys()
          message.success(t('views.system.configpush.generateVapidDone'))
          await load()
        } catch (e) {
          message.error(e instanceof Error ? e.message : t('views.common.operateFailed'))
        } finally {
          generating.value = false
        }
      },
    })
  }

  onMounted(load)
</script>

<style lang="less" scoped>
  @import '@/styles/system-config-form.less';

  .mac-sys-form__banner {
    margin-bottom: 16px;
  }
</style>
