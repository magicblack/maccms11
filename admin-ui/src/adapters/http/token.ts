const STORAGE_KEY = 'mac-admin-v11-token'

export function getV11Token(): string {
  return localStorage.getItem(STORAGE_KEY) || ''
}

export function setV11Token(token: string): void {
  localStorage.setItem(STORAGE_KEY, token)
}

export function clearV11Token(): void {
  localStorage.removeItem(STORAGE_KEY)
}
