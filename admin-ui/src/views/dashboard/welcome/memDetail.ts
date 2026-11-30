/**
 * 欢迎页「系统状态 › 内存明细」。
 *
 * `GET /admin/system/resources` 的 `memory.limit_bytes` 在容器没有 cgroup 内存上限时是 `null`（契约原文「容器无限配额为 null」）。
 * 原先 `toMb(null)` 落成 0，页面显示 `24.28 MB / 0.00 MB`；这里把「没有值」保持为 `undefined`，总量缺失时显示「无上限」。
 *
 * 纯函数，供 node 测试（`tests/js/admin-ui-welcome-mem-nolimit-issue1421.test.mjs`）。
 */

/** 字节 → MB；不是数字（null / 缺失）返回 undefined，不当成 0。 */
export function bytesToMb(bytes: unknown): number | undefined {
  return typeof bytes === 'number' ? bytes / 1048576 : undefined
}

function round2(n: number): string {
  return (Math.round((n + Number.EPSILON) * 100) / 100).toFixed(2)
}

/**
 * `{已用} MB / {总量} MB`；总量缺失时 `{已用} MB / {noLimit}`；两者都缺失（没采到内存数据）时 `—`。
 * 已用缺失而总量有值时按 0 显示（同原写法）。
 */
export function memDetailText(usedMb: number | undefined, totalMb: number | undefined, noLimit: string): string {
  if (usedMb === undefined && totalMb === undefined) return '—'
  if (totalMb === undefined) return `${round2(usedMb ?? 0)} MB / ${noLimit}`
  return `${round2(usedMb ?? 0)} MB / ${round2(totalMb)} MB`
}
