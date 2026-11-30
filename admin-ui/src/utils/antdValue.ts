/**
 * antd-vue 表单控件的 `value` 类型声明不含 `null`，但运行时把 `null` 当作受控的空值（InputNumber 清空时 emit 的也是 `null`），
 * 而 `undefined` 会让 InputNumber/Select 变成非受控、Select 显示一个空选中项与 placeholder 的差别也不同。
 * 模板绑定可能为 `null` 的状态时经这里转换：运行时的值原样不变，只把类型对齐到组件声明。
 */
export function nullableValue<T>(value: T | null): T {
  return value as T
}

/** InputNumber 的 `update:value` 声明为 `string | number`；非 stringMode 下运行时是 `number` 或 `null`。 */
export function toNumberOrNull(value: unknown): number | null {
  if (typeof value === 'number') return value
  if (value === null || value === undefined || value === '') return null
  const n = Number(value)
  return Number.isNaN(n) ? null : n
}

/** DatePicker 带 `value-format` 时 `update:value` 运行时是格式化后的字符串或 `null`。 */
export function toStringOrNull(value: unknown): string | null {
  return typeof value === 'string' ? value : null
}
