import { http } from '@/adapters/http'

export type ThemeDesignCreateFromPresetResult = {
  dir: string
  new_theme: string
  version: string
  history_ts: string
}

export function adminThemeDesignCreateFromPreset(body: {
  preset_id: string
  new_dir: string
  new_name: string
  new_intro?: string
  /** 克隆底座：当前正在编辑的 PB 主题包（非 default 时传入） */
  base_dir?: string
}) {
  return http.post<ThemeDesignCreateFromPresetResult>('/admin/theme-design/create-from-preset', body)
}
