/** 资源站中心是否走本地演示数据（无 spa/resource_hub 后端或 MSW 未开时） */
let active = false

export function isResourceHubDemoMode(): boolean {
  return active
}

export function setResourceHubDemoMode(value: boolean): void {
  active = value
}

export function shouldTryResourceHubDemoFallback(): boolean {
  return import.meta.env.DEV || import.meta.env.VITE_ENABLE_MOCK === 'true'
}
