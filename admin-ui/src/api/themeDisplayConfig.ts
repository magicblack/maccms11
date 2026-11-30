import {
  adminConfigDisplayThemeShow,
  adminConfigDisplayThemeUpdate,
} from '@/api/generated/endpoints/admin-config-display'
import type { ThemeDisplayConfig } from '@/api/generated/models/themeDisplayConfig'
import type { ThemeDisplayConfigUpdate } from '@/api/generated/models/themeDisplayConfigUpdate'
import { openapiMutator } from '@/adapters/http/openapiMutator'

export async function fetchThemeDisplayConfig(): Promise<ThemeDisplayConfig> {
  return (await adminConfigDisplayThemeShow()) as unknown as ThemeDisplayConfig
}

export async function saveThemeDisplayConfig(
  patch: ThemeDisplayConfigUpdate,
): Promise<ThemeDisplayConfig> {
  return (await adminConfigDisplayThemeUpdate(patch)) as unknown as ThemeDisplayConfig
}

export type ThemeCompanionsPayload = {
  active: string
  companions: {
    slug: string
    name: string
    can_update: boolean
    schema: {
      key: string
      type: string
      label: string
      group?: string
      pair?: string
      mid?: number
    }[]
    values: Record<string, unknown>
  }[]
}

export async function fetchThemeCompanions(): Promise<ThemeCompanionsPayload> {
  const data = await openapiMutator<ThemeCompanionsPayload>('/admin/config-display/theme-companions')
  return {
    active: String(data?.active ?? ''),
    companions: Array.isArray(data?.companions) ? data.companions : [],
  }
}
