/**
 * Independent time operation tool to facilitate subsequent switch to dayjs
 */
import dayjs from 'dayjs';
import { PICKER_DATE_TIME_FORMAT, wallClockPickerValue } from './pickerDateTime';

const DATE_TIME_FORMAT = 'YYYY-MM-DD HH:mm:ss';
const DATE_FORMAT = 'YYYY-MM-DD';

export function formatToDateTime(date?: dayjs.ConfigType, format = DATE_TIME_FORMAT): string {
  return dayjs(date).format(format);
}

export function formatToDate(date?: dayjs.ConfigType, format = DATE_FORMAT): string {
  return dayjs(date).format(format);
}

/**
 * 后端 datetime（服务器时区墙钟 "Y-m-d H:i:s"）→ a-date-picker（value-format="YYYY-MM-DD HH:mm:ss"）的值；空/解析失败返回空串。
 * 按字面取，不按浏览器时区换算。
 */
export function toPickerDateTimeValue(raw?: string | number | null): string {
  if (raw === null || raw === undefined || raw === '') return '';
  const wall = typeof raw === 'string' ? wallClockPickerValue(raw) : null;
  if (wall !== null) return wall;
  const d = dayjs(raw);
  return d.isValid() ? d.format(PICKER_DATE_TIME_FORMAT) : '';
}

export const dateUtil = dayjs;

/**
 * Unix 秒 → 本地时间字符串（`YYYY-MM-DD HH:mm:ss`）；空值/0 返回 `—`。
 *
 * 从已删除的 v10 `api/userRest.ts` 迁来：它同时被 v11 侧的 card/notify/signMilestone 使用，
 * 且与 v10 无关（纯格式化）。
 */
export function formatMacTime(ts: number | string | null | undefined) {
  const n = Number(ts)
  if (!n) return '—'
  const d = new Date(n * 1000)
  const pad = (v: number) => String(v).padStart(2, '0')
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`
}
