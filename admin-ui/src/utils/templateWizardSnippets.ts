/**
 * #87-G / #28：标签向导片段生成（docs/contracts/admin-template.md「标签向导」）。
 * 纯前端；禁止输出 `{maccms:` taglib。
 */

import { i18n } from '@/locales'

/** 片段里给站长看的说明注释，按后台当前语言输出 */
function snippetNote(category: WizardCategoryKey): string {
  return i18n.global.t(`views.template.wizard.snippet.${category}`)
}

/** 生成的脚本里的兜底报错文案；单引号转义后嵌进 JS 字符串字面量 */
function snippetRequestFailed(): string {
  return i18n.global.t('views.template.wizard.snippet.requestFailed').replace(/\\/g, '\\\\').replace(/'/g, "\\'")
}

/** 仅展示有原生公开列表来源的类别（letter/area/lang/year/tag 无字典端点，UI 不提供） */
export type WizardCategoryKey = 'vod' | 'art' | 'topic' | 'link' | 'type' | 'gbook' | 'comment'

export type WizardOutputMode = 'twig' | 'script'

/** 影片/文章/专题列表排序字段（契约：旧 by 仅在此枚举内可转 order） */
export const WIZARD_LIST_ORDER_FIELDS = [
  'time',
  'hits',
  'hits_day',
  'hits_week',
  'hits_month',
  'score',
] as const

export type WizardListOrderField = (typeof WIZARD_LIST_ORDER_FIELDS)[number]

export type WizardSnippetParams = {
  order?: WizardListOrderField
  perPage?: number
  page?: number
  typeId?: number | null
  level?: number | null
  linkType?: 0 | 1 | null
  mid?: number | null
  rid?: number | null
}

export type WizardCategoryDef = {
  key: WizardCategoryKey
  /** i18n key under views.template.wizard.categories.<key> */
  labelKey: string
}

export const WIZARD_CATEGORIES: WizardCategoryDef[] = [
  { key: 'vod', labelKey: 'categories.vod' },
  { key: 'art', labelKey: 'categories.art' },
  { key: 'topic', labelKey: 'categories.topic' },
  { key: 'link', labelKey: 'categories.link' },
  { key: 'type', labelKey: 'categories.type' },
  { key: 'gbook', labelKey: 'categories.gbook' },
  { key: 'comment', labelKey: 'categories.comment' },
]

function clampPerPage(n: number | undefined): number {
  const v = Number(n)
  if (!Number.isFinite(v) || v < 1) return 12
  return Math.min(100, Math.floor(v))
}

function clampPage(n: number | undefined): number {
  const v = Number(n)
  if (!Number.isFinite(v) || v < 1) return 1
  return Math.floor(v)
}

function listOrder(params: WizardSnippetParams): WizardListOrderField {
  const o = params.order
  if (o && (WIZARD_LIST_ORDER_FIELDS as readonly string[]).includes(o)) return o
  return 'time'
}

function qs(parts: Array<[string, string | number | null | undefined]>): string {
  const sp = new URLSearchParams()
  for (const [k, v] of parts) {
    if (v === null || v === undefined || v === '') continue
    sp.set(k, String(v))
  }
  const s = sp.toString()
  return s ? `?${s}` : ''
}

function scriptShell(apiPath: string, query: string, containerId: string, nameField: string): string {
  return `async function renderWizardList() {
  const response = await fetch('${apiPath}${query}');
  const envelope = await response.json();
  if (!response.ok || envelope.status !== 'ok') {
    throw new Error(envelope.message || '${snippetRequestFailed()}');
  }
  const container = document.getElementById('${containerId}');
  if (!container) return;
  const fragment = document.createDocumentFragment();
  for (const item of envelope.data.items) {
    const entry = document.createElement('li');
    entry.textContent = item.${nameField};
    fragment.appendChild(entry);
  }
  container.replaceChildren(fragment);
}`
}

export function buildTwigSnippet(category: WizardCategoryKey, _params: WizardSnippetParams): string {
  switch (category) {
    case 'type':
      return `{# ${snippetNote('type')} #}
{% for category in categories %}
  <a href="{{ url_type(category) }}">{{ category.name }}</a>
{% endfor %}`
    case 'vod':
      return `{# ${snippetNote('vod')} #}
{% for vo in vods %}
  <a href="{{ url_vod(vo) }}">{{ vo.name }}</a>
{% endfor %}`
    case 'art':
      return `{# ${snippetNote('art')} #}
{% for vo in arts %}
  <a href="{{ url_art(vo) }}">{{ vo.name }}</a>
{% endfor %}`
    case 'topic':
      return `{# ${snippetNote('topic')} #}
{% for vo in topics %}
  <a href="{{ url_topic(vo) }}">{{ vo.name }}</a>
{% endfor %}`
    case 'link':
      return `{# ${snippetNote('link')} #}
{% for vo in links %}
  <a href="{{ vo.url }}" rel="nofollow">{{ vo.name }}</a>
{% endfor %}`
    case 'gbook':
      return `{# ${snippetNote('gbook')} #}
{% for vo in gbooks %}
  <div>{{ vo.user_name }}：{{ vo.content }}</div>
{% endfor %}`
    case 'comment':
      return `{# ${snippetNote('comment')} #}
{% for vo in comments %}
  <div>{{ vo.user_name }}：{{ vo.content }}</div>
{% endfor %}`
    default:
      return ''
  }
}

export function buildScriptSnippet(category: WizardCategoryKey, params: WizardSnippetParams): string {
  const perPage = clampPerPage(params.perPage)
  const page = clampPage(params.page)
  const order = listOrder(params)

  switch (category) {
    case 'vod': {
      const query = qs([
        ['order', order],
        ['per_page', perPage],
        ['page', page],
        ['type_id', params.typeId && params.typeId > 0 ? params.typeId : null],
        ['level', params.level != null && params.level >= 0 ? params.level : null],
      ])
      return scriptShell('/api/vods', query, 'wizard-vods', 'name')
    }
    case 'art': {
      const query = qs([
        ['order', order],
        ['per_page', perPage],
        ['page', page],
        ['type_id', params.typeId && params.typeId > 0 ? params.typeId : null],
        ['level', params.level != null && params.level >= 0 ? params.level : null],
      ])
      return scriptShell('/api/arts', query, 'wizard-arts', 'name')
    }
    case 'topic': {
      const query = qs([
        ['order', order],
        ['per_page', perPage],
        ['page', page],
        ['level', params.level != null && params.level >= 0 ? params.level : null],
      ])
      return scriptShell('/api/topics', query, 'wizard-topics', 'name')
    }
    case 'link': {
      const query = qs([['type', params.linkType === 0 || params.linkType === 1 ? params.linkType : null]])
      return scriptShell('/api/links', query, 'wizard-links', 'name')
    }
    case 'type': {
      const query = qs([['mid', params.mid && params.mid > 0 ? params.mid : null]])
      return scriptShell('/api/types', query, 'wizard-types', 'name')
    }
    case 'gbook': {
      const query = qs([
        ['rid', params.rid != null && params.rid >= 0 ? params.rid : 0],
        ['page', page],
        ['per_page', perPage],
      ])
      return scriptShell('/api/gbook', query, 'wizard-gbook', 'content')
    }
    case 'comment': {
      const mid = params.mid && params.mid > 0 ? params.mid : 1
      const rid = params.rid && params.rid > 0 ? params.rid : 1
      const query = qs([
        ['mid', mid],
        ['rid', rid],
        ['page', page],
        ['per_page', perPage],
      ])
      return scriptShell('/api/comments', query, 'wizard-comments', 'content')
    }
    default:
      return ''
  }
}

export function buildWizardSnippet(
  category: WizardCategoryKey,
  mode: WizardOutputMode,
  params: WizardSnippetParams,
): string {
  return mode === 'twig' ? buildTwigSnippet(category, params) : buildScriptSnippet(category, params)
}

/** 验收用：生成结果不得含 v10 taglib */
export function snippetContainsForbiddenTaglib(text: string): boolean {
  return /\{maccms:/i.test(text)
}
