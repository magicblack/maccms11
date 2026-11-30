/**
 * 后台日期时间控件的墙钟语义。
 *
 * 后端 datetime 是服务器时区的墙钟时间（`Y-m-d H:i:s`，不带时区）。v10 用 `<input type="datetime-local">` 提交同样不带时区的
 * 墙钟时间，后端按服务器时区存，存几次都不变。所以控件的 `value-format` 用 {@link PICKER_DATE_TIME_FORMAT}（不带 `Z`），
 * 回填时按字面取年月日时分秒，**不**按浏览器时区换算——否则浏览器与服务器时区不同时，不改直接保存也会平移并累积。
 */
export const PICKER_DATE_TIME_FORMAT = 'YYYY-MM-DD HH:mm:ss'

const WALL_CLOCK = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?/

/** 后端墙钟串 → 控件值（`YYYY-MM-DD HH:mm:ss`）；不是墙钟形状时返回 null，由调用方兜底。 */
export function wallClockPickerValue(raw: string): string | null {
  const m = WALL_CLOCK.exec(raw.trim())
  if (!m) return null
  return `${m[1]}-${m[2]}-${m[3]} ${m[4]}:${m[5]}:${m[6] ?? '00'}`
}
