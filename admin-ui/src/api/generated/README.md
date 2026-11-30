# 自动生成（勿手改）

由 `pnpm openapi:gen` 从 `maccmsAI/docs/contracts/openapi.yaml` 生成。

| 产物 | 说明 |
|------|------|
| `openapi.d.ts` | `paths` / `components` 类型（openapi-typescript） |
| `endpoints/*.ts` | 每个 OpenAPI tag 一个文件（Orval + `openapiMutator` → v11 `http`） |
| `models/` | 请求/响应 schema 类型别名 |

业务层优先 `import { … } from '@/api/generated/endpoints/admin-vod'` 或配合 `openapi.d.ts` 做类型约束；
现有手写 `src/api/*.ts` 可逐步迁移，不必一次替换。
