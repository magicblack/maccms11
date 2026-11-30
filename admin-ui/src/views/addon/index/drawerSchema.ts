/** 通用抽屉不画 media_rows，也不把 pair 画成同一行（这些只在主题配置页）。 */
export function drawerSchemaFields<T extends { type: string; pair?: string }>(fields: T[]): T[] {
  return fields.filter((field) => field.type !== 'media_rows' && !field.pair)
}
