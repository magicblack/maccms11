#!/usr/bin/env node
/**
 * 构建后断言——由 `package.json` 的 `postbuild` 调用。
 *
 * 断言：
 * 1. 产物落在 `public/admin/`（与后端 `config/adminui.php` 的 `adminui.path` 空串、
 *    `AdminUiService::basePath()`、阶段 18O 的入口约定一致）；
 * 2. `index.html` 存在；
 * 3. 顶层含阶段 18O 保留名清单的全部条目：`assets static favicon.ico iconfont.js mockServiceWorker.js`；
 * 4. `index.html` 里所有站内资源地址都以 `/admin/` 开头（不含 `/admin-ui/`，不含裸 `/assets/`）；
 * 5. 入口 JS（index.html 直接引用的主 JS，通常 `assets/index-*.js`）gzip ≤ 250 KB。
 *
 * 谁把 `vite.config.ts` 的 `outDir` / `base` 或 `.env.production` 的 `VITE_BASE_URL`
 * 改回 `admin-ui`，这里就会拦下来。
 *
 * 用法：`pnpm build`（自动执行）；单独跑 `node postbuild-check.mjs`
 * 注意：勿放在 `scripts/` —— 仓库根 `.gitignore` 忽略了 `/admin-ui/scripts/`。
 */
import fs from 'node:fs'
import path from 'node:path'
import zlib from 'node:zlib'
import { fileURLToPath } from 'node:url'

const adminUiRoot = path.dirname(fileURLToPath(import.meta.url))
const outDir = path.resolve(adminUiRoot, '../public/admin')
const outDirLabel = path.relative(path.resolve(adminUiRoot, '..'), outDir)
const expectedBase = '/admin/'
/** 阶段 18O「后台界面构建产物保留名」，见  决策记录 5 */
const requiredEntries = ['assets', 'static', 'favicon.ico', 'iconfont.js', 'mockServiceWorker.js']
/** ：入口 JS gzip 上限 */
const ENTRY_GZIP_MAX_BYTES = 250 * 1024

const problems = []
const ok = []

if (!fs.existsSync(outDir) || !fs.statSync(outDir).isDirectory()) {
  problems.push(`产物目录不存在：${outDirLabel}/（检查 vite.config.ts 的 build.outDir）`)
}
else {
  ok.push(`产物目录 ${outDirLabel}/`)
}

const indexPath = path.join(outDir, 'index.html')
let html = ''

if (!fs.existsSync(indexPath)) {
  problems.push(`入口文件不存在：${outDirLabel}/index.html`)
}
else {
  html = fs.readFileSync(indexPath, 'utf8')
  ok.push(`入口 ${outDirLabel}/index.html`)
}

if (html !== '') {
  const missing = requiredEntries.filter(name => !fs.existsSync(path.join(outDir, name)))
  if (missing.length > 0)
    problems.push(`顶层缺少保留名条目：${missing.join(' ')}（应为 assets static favicon.ico iconfont.js mockServiceWorker.js）`)
  else
    ok.push(`顶层保留名齐全：${requiredEntries.join(' ')}`)

  const refs = [...html.matchAll(/(?:src|href)="([^"]*)"/g)].map(m => m[1])
  const external = /^(?:[a-z][a-z0-9+.-]*:|\/\/|#)/i
  const internal = refs.filter(u => u !== '' && !external.test(u))

  const badBase = internal.filter(u => !u.startsWith(expectedBase))
  if (badBase.length > 0)
    problems.push(`站内资源地址不是 ${expectedBase} 开头：${badBase.join(' , ')}`)

  const legacyBase = internal.filter(u => u.includes('/admin-ui/'))
  if (legacyBase.length > 0)
    problems.push(`站内资源地址仍含 /admin-ui/：${legacyBase.join(' , ')}`)

  if (badBase.length === 0 && legacyBase.length === 0)
    ok.push(`站内资源地址 ${internal.length} 条全部以 ${expectedBase} 开头`)

  if (internal.length === 0)
    problems.push('index.html 里没有找到任何站内资源地址，构建结果可疑')

  // ：入口 JS gzip ≤ 250 KB
  const entryJsRefs = internal.filter(u => /\.js(?:\?|$)/.test(u) && /\/index[^/]*\.js(?:\?|$)/.test(u))
  // 回退：若命名不含 index-，取 index.html 里第一个 module script
  let entryCandidates = entryJsRefs
  if (entryCandidates.length === 0) {
    const moduleSrcs = [...html.matchAll(/<script[^>]*type="module"[^>]*src="([^"]+)"/g)].map(m => m[1])
    entryCandidates = moduleSrcs.filter(u => u !== '' && !external.test(u))
  }
  if (entryCandidates.length === 0) {
    problems.push('未找到入口 JS（index.html 中无 index-*.js / type=module script）')
  }
  else {
    for (const ref of entryCandidates) {
      const rel = ref.startsWith(expectedBase) ? ref.slice(expectedBase.length) : ref.replace(/^\//, '')
      const abs = path.join(outDir, rel)
      if (!fs.existsSync(abs)) {
        problems.push(`入口 JS 文件不存在：${ref} → ${path.relative(outDir, abs)}`)
        continue
      }
      const raw = fs.readFileSync(abs)
      const gzipped = zlib.gzipSync(raw, { level: 9 })
      const rawKb = (raw.length / 1024).toFixed(1)
      const gzipKb = (gzipped.length / 1024).toFixed(1)
      const label = `${path.basename(abs)} raw ${raw.length} B (${rawKb} KB) / gzip ${gzipped.length} B (${gzipKb} KB)`
      if (gzipped.length > ENTRY_GZIP_MAX_BYTES) {
        problems.push(
          `入口 JS gzip 超限：${label}，上限 ${ENTRY_GZIP_MAX_BYTES} B (250 KB)`,
        )
      }
      else {
        ok.push(`入口 JS gzip 达标：${label} ≤ 250 KB`)
      }
    }
  }
}

for (const line of ok)
  console.log(`  ok  ${line}`)

if (problems.length > 0) {
  console.error(`\npostbuild 断言失败（${problems.length} 条）：`)
  for (const line of problems)
    console.error(`  !!  ${line}`)
  console.error('\n后台界面必须产出到 public/admin/ 且资源基路径为 /admin/（阶段 18O 约定），不要改回 admin-ui。')
  console.error('入口 JS gzip 须 ≤ 250 KB。')
  process.exit(1)
}

console.log('\npostbuild 断言通过：后台界面产物与 /admin/ 基路径一致，入口 JS gzip ≤ 250 KB。')
