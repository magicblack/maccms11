/**
 * v11 成功响应为 `{ status: 'ok', data, trace_id }`。
 * Orval 生成的函数返回类型是完整信封；`openapiMutator` 运行时只返回 `data`。
 */
export type V11Data<T> = T extends { data: infer D } ? D : T
