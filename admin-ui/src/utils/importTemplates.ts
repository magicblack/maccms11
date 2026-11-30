import type { VodConfigModule } from '@/api/vodConfig'
import { SITE_EXPORT_FILENAME } from '@/api/site'
import { i18n } from '@/locales'

export type ImportTemplateSpec = {
  filename: string
  content: string
  mime?: string
}

/**
 * JSON 导入示例（也支持 base64 导出文本，见列表「导出」）。
 * 字段形状与 OpenAPI `*WriteRequest` 一致。
 */
export function getVodConfigImportTemplate(module: VodConfigModule): ImportTemplateSpec {
  if (module === 'vodplayer') {
    return {
      filename: 'mac_player_import_example.json',
      content: `${JSON.stringify(
        {
          code: 'dplayer',
          name: i18n.global.t('component.importTemplate.examplePlayer'),
          show_name: 'DPlayer',
          status: 1,
          sort: 0,
          target: '_self',
          parse_url: '',
          is_parse: 0,
          tip: '',
          options: {},
        },
        null,
        2,
      )}\n`,
    }
  }
  if (module === 'vodserver') {
    return {
      filename: 'mac_playserver_import_example.json',
      content: `${JSON.stringify(
        {
          code: 'server1',
          name: i18n.global.t('component.importTemplate.exampleServerGroup'),
          status: 1,
          sort: 0,
          options: {},
        },
        null,
        2,
      )}\n`,
    }
  }
  return {
    filename: 'mac_downloader_import_example.json',
    content: `${JSON.stringify(
      {
        code: 'http',
        name: i18n.global.t('component.importTemplate.exampleDownloader'),
        show_name: 'HTTP',
        status: 1,
        sort: 0,
        options: { description: i18n.global.t('component.importTemplate.codeHint') },
      },
      null,
      2,
    )}\n`,
  }
}

/** 站群批量导入：每行 10 段，字段用 `$` 分隔 */
export function getSiteImportTemplate(): ImportTemplateSpec {
  const line = [
    'www.example.com',
    i18n.global.t('component.importTemplate.exampleSite'),
    i18n.global.t('component.importTemplate.exampleKeywords'),
    i18n.global.t('component.importTemplate.exampleDescription'),
    'default',
    'html',
    'ads',
    'map',
    'default',
    'm.example.com',
  ].join('$')
  return {
    filename: SITE_EXPORT_FILENAME.replace('.txt', '_template.txt'),
    content: `${line}\n`,
  }
}

export function downloadImportTemplate(spec: ImportTemplateSpec) {
  const mime = spec.mime || 'text/plain;charset=utf-8'
  const blob = new Blob([spec.content], { type: mime })
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = spec.filename
  document.body.appendChild(a)
  a.click()
  document.body.removeChild(a)
  URL.revokeObjectURL(url)
}
