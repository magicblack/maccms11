/** 侧栏菜单：后端下发 MacCMS auth 模块树 */

/** 与 admin_auth 权限串对齐（逗号分隔权限码） */
export function hasMacPermission(adminAuth: string | undefined, perm: string): boolean {
  if (!perm) return true
  if (!adminAuth) return false
  const codes = adminAuth.split(',').map((s) => s.trim()).filter(Boolean)
  return codes.includes(perm) || codes.includes('*')
}
