/**
 * 模板包广告位脚本（`asset/{ads_dir}/*.js`，阶段 19 TPL-1；目录跟站点配置 `ads_dir`，）。
 */
import {
  adminTemplateAdsDestroy,
  adminTemplateAdsList,
  adminTemplateAdsSave,
} from '@/api/generated/endpoints/admin-template'
import type { TemplateAdsEntry } from '@/api/generated/models/templateAdsEntry'
import type { TemplateFileSaveResult } from '@/api/generated/models/templateFileSaveResult'

export async function fetchTemplateAds(dir: string): Promise<{ items: TemplateAdsEntry[]; adsDir: string }> {
  const data = (await adminTemplateAdsList(dir)) as unknown as { items?: TemplateAdsEntry[]; ads_dir?: string }
  return { items: data?.items || [], adsDir: data?.ads_dir || 'ads' }
}

export async function saveTemplateAd(
  dir: string,
  name: string,
  content: string,
): Promise<TemplateFileSaveResult> {
  return (await adminTemplateAdsSave(dir, name, { content })) as unknown as TemplateFileSaveResult
}

export async function deleteTemplateAd(dir: string, name: string): Promise<TemplateFileSaveResult> {
  return (await adminTemplateAdsDestroy(dir, name)) as unknown as TemplateFileSaveResult
}

/** v11 调用代码：优先公开 URL；未提升时回退相对路径说明 */
export function adsCallCode(entry: TemplateAdsEntry): string {
  if (entry.url) return `<script src="${entry.url}"></script>`
  return `<!-- ${entry.path} -->`
}

export const ADS_NAME_PATTERN = /^[A-Za-z0-9_-]{1,60}$/
