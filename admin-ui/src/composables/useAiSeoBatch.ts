import { reactive, ref } from 'vue'

/**
 * 列表页「批量 AI SEO」：只处理本页勾选的行，逐条串行调用 `run(id)`；
 * 勾选「跳过已处理」时 `seo_ai_status` 为 1（已优化）或 2（降级）的行跳过；取消后不再发起剩余请求，已完成的结果保留。
 */
export type AiSeoBatchItem = { id: number; seoStatus?: number }

export type AiSeoBatchStats = { total: number; completed: number; ok: number; fail: number; skip: number; cancelled: boolean }

/** v10 `shouldSkipForBatch()`：只在勾选「跳过已处理」时生效，状态 1、2 跳过。 */
export function shouldSkipAiSeo(skipExisting: boolean, seoStatus?: number): boolean {
  if (!skipExisting) return false
  const st = Number(seoStatus) || 0
  return st === 1 || st === 2
}

export function useAiSeoBatch(run: (id: number, signal: AbortSignal) => Promise<void>) {
  const running = ref(false)
  const stats = reactive<AiSeoBatchStats>({ total: 0, completed: 0, ok: 0, fail: 0, skip: 0, cancelled: false })
  let controller: AbortController | null = null

  async function start(items: AiSeoBatchItem[], skipExisting: boolean): Promise<AiSeoBatchStats> {
    controller = new AbortController()
    const signal = controller.signal
    Object.assign(stats, { total: items.length, completed: 0, ok: 0, fail: 0, skip: 0, cancelled: false })
    running.value = true
    try {
      for (const item of items) {
        if (signal.aborted) break
        if (shouldSkipAiSeo(skipExisting, item.seoStatus)) {
          stats.skip++
        } else {
          try {
            await run(item.id, signal)
            stats.ok++
          } catch {
            if (signal.aborted) break
            stats.fail++
          }
        }
        stats.completed++
      }
      stats.cancelled = signal.aborted
    } finally {
      running.value = false
      controller = null
    }

    return { ...stats }
  }

  function cancel() {
    controller?.abort()
  }

  return { running, stats, start, cancel }
}
