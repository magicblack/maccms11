/** 由路由 meta 拼旧后台 xyadmin iframe 地址 */
export function buildLegacyAdminUrl(
  controller: string,
  action: string,
  param?: string,
): string {
  let actionPath = action
  let query = ''
  if (action.includes('?')) {
    const idx = action.indexOf('?')
    actionPath = action.slice(0, idx)
    query = action.slice(idx + 1)
  }
  if (param) {
    query = query ? `${query}&${param}` : param
  }
  const base = `/xyadmin.php/admin/${controller}/${actionPath}`
  return query ? `${base}?${query}` : base
}
