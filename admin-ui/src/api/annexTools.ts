/**
 * 附件台账运维工具（verify / init / scan），封装 Orval 端点与轮询。
 * Orval 返回类型是信封；`openapiMutator` 运行时已解包为 `data`。
 */
import { ApiError } from '@/adapters/http/types'
import type { AnnexToolExecutionTask } from '@/api/generated/models/annexToolExecutionTask'
import type { AnnexToolPreviewTask } from '@/api/generated/models/annexToolPreviewTask'
import type { AnnexToolPreviewTaskStatus } from '@/api/generated/models/annexToolPreviewTaskStatus'
import type { AnnexToolExecutionTaskStatus } from '@/api/generated/models/annexToolExecutionTaskStatus'
import {
  adminAnnexesInit,
  adminAnnexesInitExecute,
  adminAnnexesInitExecutionShow,
  adminAnnexesInitShow,
  adminAnnexesScan,
  adminAnnexesScanExecute,
  adminAnnexesScanExecutionShow,
  adminAnnexesScanShow,
  adminAnnexesVerify,
  adminAnnexesVerifyExecute,
  adminAnnexesVerifyExecutionShow,
  adminAnnexesVerifyShow,
} from '@/api/generated/endpoints/admin-upload'

export type AnnexToolKind = 'verify' | 'init' | 'scan'

function asPreview(raw: unknown): AnnexToolPreviewTask {
  return raw as AnnexToolPreviewTask
}

function asExecution(raw: unknown): AnnexToolExecutionTask {
  return raw as AnnexToolExecutionTask
}

export function isAnnexPreviewFinished(status: AnnexToolPreviewTaskStatus): boolean {
  return status === 'done' || status === 'failed'
}

export function isAnnexExecutionFinished(status: AnnexToolExecutionTaskStatus): boolean {
  return status === 'done' || status === 'failed'
}

export async function startAnnexToolPreview(kind: AnnexToolKind): Promise<AnnexToolPreviewTask> {
  if (kind === 'verify') return asPreview(await adminAnnexesVerify())
  if (kind === 'init') return asPreview(await adminAnnexesInit())
  return asPreview(await adminAnnexesScan())
}

export async function fetchAnnexToolPreview(kind: AnnexToolKind, id: number): Promise<AnnexToolPreviewTask> {
  if (kind === 'verify') return asPreview(await adminAnnexesVerifyShow(id))
  if (kind === 'init') return asPreview(await adminAnnexesInitShow(id))
  return asPreview(await adminAnnexesScanShow(id))
}

export async function executeAnnexTool(
  kind: AnnexToolKind,
  taskId: number,
  fingerprint: string,
): Promise<AnnexToolExecutionTask> {
  const body = { task_id: taskId, fingerprint }
  if (kind === 'verify') return asExecution(await adminAnnexesVerifyExecute(body))
  if (kind === 'init') return asExecution(await adminAnnexesInitExecute(body))
  return asExecution(await adminAnnexesScanExecute(body))
}

export async function fetchAnnexToolExecution(kind: AnnexToolKind, id: number): Promise<AnnexToolExecutionTask> {
  if (kind === 'verify') return asExecution(await adminAnnexesVerifyExecutionShow(id))
  if (kind === 'init') return asExecution(await adminAnnexesInitExecutionShow(id))
  return asExecution(await adminAnnexesScanExecutionShow(id))
}

export function isAnnexToolFingerprintStale(error: unknown): boolean {
  return error instanceof ApiError && error.error === 'annex_tool_fingerprint_stale'
}

const POLL_MS = 2000

export function pollAnnexToolPreview(
  kind: AnnexToolKind,
  id: number,
  onUpdate: (task: AnnexToolPreviewTask) => void,
): { stop: () => void } {
  let timer: ReturnType<typeof setInterval> | null = null

  const tick = async () => {
    try {
      const task = await fetchAnnexToolPreview(kind, id)
      onUpdate(task)
      if (isAnnexPreviewFinished(task.status)) stop()
    } catch {
      stop()
    }
  }

  const stop = () => {
    if (timer != null) {
      clearInterval(timer)
      timer = null
    }
  }

  void tick()
  timer = setInterval(() => void tick(), POLL_MS)
  return { stop }
}

export function pollAnnexToolExecution(
  kind: AnnexToolKind,
  id: number,
  onUpdate: (task: AnnexToolExecutionTask) => void,
): { stop: () => void } {
  let timer: ReturnType<typeof setInterval> | null = null

  const tick = async () => {
    try {
      const task = await fetchAnnexToolExecution(kind, id)
      onUpdate(task)
      if (isAnnexExecutionFinished(task.status)) stop()
    } catch {
      stop()
    }
  }

  const stop = () => {
    if (timer != null) {
      clearInterval(timer)
      timer = null
    }
  }

  void tick()
  timer = setInterval(() => void tick(), POLL_MS)
  return { stop }
}
