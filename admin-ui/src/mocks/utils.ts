import { HttpResponse, delay } from 'msw'
import type { MacApiResponse } from '@/adapters/mac/types'
import type { ApiSuccessEnvelope } from '@/adapters/http/types'

export function v11Ok<T>(data: T) {
  const body: ApiSuccessEnvelope<T> = { status: 'ok', data }
  return HttpResponse.json(body)
}

export function macOk<T>(data: T, msg = 'ok') {
  const body: MacApiResponse<T> = { code: 1, msg, data }
  return HttpResponse.json(body)
}

export function macFail(code: number, msg: string) {
  const body: MacApiResponse<null> = { code, msg, data: null }
  return HttpResponse.json(body, { status: 200 })
}

export async function withDelay(ms = 200): Promise<void> {
  await delay(ms)
}
