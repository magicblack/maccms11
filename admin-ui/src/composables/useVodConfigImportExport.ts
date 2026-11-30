import { ref } from 'vue'
import { message } from 'ant-design-vue'
import {
  exportVodConfig,
  importVodConfig,
  type VodConfigExportFormat,
  type VodConfigModule,
  type VodConfigRow,
} from '@/api/vodConfig'
import { useI18n } from '@/hooks/useI18n'
import { downloadImportTemplate, getVodConfigImportTemplate } from '@/utils/importTemplates'

export function useVodConfigImportExport(module: VodConfigModule, reload: () => Promise<void>) {
  const { t } = useI18n()
  const importOpen = ref(false)
  const importText = ref('')
  const importing = ref(false)

  function onImport() {
    importText.value = ''
    importOpen.value = true
  }

  function downloadTemplate() {
    downloadImportTemplate(getVodConfigImportTemplate(module))
  }

  async function submitImport() {
    if (!importText.value.trim()) {
      message.warning(t('components.configFields.pleaseUploadOrPaste'))
      return
    }
    importing.value = true
    try {
      const res = await importVodConfig(module, importText.value)
      message.success(res.message || t('components.configFields.importSuccess'))
      importOpen.value = false
      await reload()
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('components.configFields.importFailed'))
    } finally {
      importing.value = false
    }
  }

  /** 默认 v10 格式（`mac_<code>.txt`，base64，可导回 v10）；可选 v11 JSON */
  async function onExport(record: VodConfigRow, format: VodConfigExportFormat = 'v10') {
    try {
      const res = await exportVodConfig(module, record.from, format)
      const content = res.content || ''
      if (!content) {
        message.warning(t('components.configFields.exportEmpty'))
        return
      }
      const blob = new Blob([content], { type: format === 'v10' ? 'text/plain;charset=utf-8' : 'application/json;charset=utf-8' })
      const url = URL.createObjectURL(blob)
      const a = document.createElement('a')
      a.href = url
      a.download = res.filename
      a.click()
      URL.revokeObjectURL(url)
    } catch (e) {
      message.error(e instanceof Error ? e.message : t('components.configFields.exportFailed'))
    }
  }

  return {
    importOpen,
    importText,
    importing,
    onImport,
    submitImport,
    downloadTemplate,
    onExport,
  }
}
