#!/usr/bin/env node
/**
 * 从 maccmsAI/docs/contracts/openapi.yaml 生成前端类型与 Orval 客户端。
 *
 * 产物：
 * - src/api/generated/openapi.d.ts（openapi-typescript）
 * - src/api/generated/endpoints/*.ts + models/**（Orval 每个 tag 一个 ts 文件）
 * - src/api/generated/README.md
 * - src/api/generated/helpers.ts（若已存在则保留，不覆盖）
 *
 * 用法：pnpm openapi:gen（见 package.json）
 * 注意：勿放在 scripts/ —— 根 .gitignore 忽略了 /admin-ui/scripts/
 */
import { spawnSync } from 'node:child_process'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const __dirname = path.dirname(fileURLToPath(import.meta.url))
const adminUiRoot = __dirname
const openApiPath = path.resolve(adminUiRoot, '../docs/contracts/openapi.yaml')
const outDir = path.join(adminUiRoot, 'src/api/generated')
const openapiDts = path.join(outDir, 'openapi.d.ts')
const helpersPath = path.join(outDir, 'helpers.ts')
const readmePath = path.join(outDir, 'README.md')

function run(cmd, args) {
  const r = spawnSync(cmd, args, {
    cwd: adminUiRoot,
    stdio: 'inherit',
    shell: process.platform === 'win32',
  })
  if (r.status !== 0) {
    process.exit(r.status ?? 1)
  }
}

if (!fs.existsSync(openApiPath)) {
  console.error(`OpenAPI not found: ${openApiPath}`)
  process.exit(1)
}

fs.mkdirSync(outDir, { recursive: true })

console.log('→ openapi-typescript')
run('pnpm', ['exec', 'openapi-typescript', openApiPath, '-o', openapiDts])

console.log('→ orval')
run('pnpm', ['exec', 'orval', '--config', 'orval.config.cjs'])

if (!fs.existsSync(helpersPath)) {
  fs.writeFileSync(
    helpersPath,
    `/**
 * v11 成功响应为 \`{ status: 'ok', data, trace_id }\`。
 * Orval 生成的函数返回类型是完整信封；\`openapiMutator\` 运行时只返回 \`data\`。
 */
export type V11Data<T> = T extends { data: infer D } ? D : T
`,
  )
}

fs.writeFileSync(
  readmePath,
  `# 自动生成（勿手改）

由 \`pnpm openapi:gen\` 从 \`maccmsAI/docs/contracts/openapi.yaml\` 生成。

| 产物 | 说明 |
|------|------|
| \`openapi.d.ts\` | \`paths\` / \`components\` 类型（openapi-typescript） |
| \`endpoints/*.ts\` | 每个 OpenAPI tag 一个文件（Orval + \`openapiMutator\` → v11 \`http\`） |
| \`models/\` | 请求/响应 schema 类型别名 |

业务层优先 \`import { … } from '@/api/generated/endpoints/admin-vod'\` 或配合 \`openapi.d.ts\` 做类型约束；
现有手写 \`src/api/*.ts\` 可逐步迁移，不必一次替换。
`,
)

console.log('✓ OpenAPI sync done → src/api/generated/')
