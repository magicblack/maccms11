/**
 * 异步缓冲配置（v11 `GET/PUT /admin/config/buffer`）
 */
import { http } from '@/adapters/http'

export type V11BufferConfig = {
  driver: string
  interval: number
  batch_size: number
  backlog_multiplier: number
  chunk: number
  max_rows: number
}

export function fetchBufferConfig() {
  return http.get<V11BufferConfig>('/admin/config/buffer')
}

export function saveBufferConfig(body: Partial<V11BufferConfig>) {
  return http.put<V11BufferConfig>('/admin/config/buffer', body)
}
