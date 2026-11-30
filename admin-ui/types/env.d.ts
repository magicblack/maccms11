/// <reference types="vite/client" />

interface ImportMetaEnv {
  readonly VITE_APP_TITLE: string
  readonly VITE_BASE_URL: string
  readonly VITE_DROP_CONSOLE: string
  readonly VITE_ENABLE_MOCK: string
  readonly VITE_MAC_ADMIN_API_BASE: string
}

interface ImportMeta {
  readonly env: ImportMetaEnv
}
