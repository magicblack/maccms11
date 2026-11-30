/** 解析菜单 macParam（如 lock=1&status=0） */
export function parseMacParam(param?: string): Record<string, string> {
  if (!param) return {}
  const out: Record<string, string> = {}
  for (const part of param.split('&')) {
    const [k, v] = part.split('=')
    if (k) out[k] = v ?? ''
  }
  return out
}
