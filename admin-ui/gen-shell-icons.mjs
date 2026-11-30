#!/usr/bin/env node
/**
 * 生成后台壳层图标子集 `src/components/basic/icon/src/shell-icons.json`。
 *
 * 入口只 `addCollection()` 这个子集，不再同步打包全量 `@iconify-json/ant-design`。所以代码里新用一个
 * `ant-design:*` 图标后要重跑本脚本，否则该图标离线时空白、联网时被 Iconify 转去公网 API 拉取。
 * `tests/js/admin-shell-icons-issue1450.test.mjs` 会拦下没重跑的情况。
 *
 * 用法：pnpm icons:shell
 */
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const adminUiRoot = path.dirname(fileURLToPath(import.meta.url))
export const SUBSET_PATH = path.join(adminUiRoot, 'src/components/basic/icon/src/shell-icons.json')
const SRC_DIR = path.join(adminUiRoot, 'src')

/** 源码里出现的 `ant-design:<name>` / `ep:<name>`（排除 `@iconify-json/ep/...` 这类包路径与子集文件本身）。 */
export function scanUsedIcons(dir = SRC_DIR) {
  const used = { 'ant-design': new Set(), ep: new Set() }
  const walk = (d) => {
    for (const name of fs.readdirSync(d)) {
      const p = path.join(d, name)
      if (fs.statSync(p).isDirectory()) { walk(p); continue }
      if (!/\.(vue|ts|tsx|js|mjs|json)$/.test(name) || p === SUBSET_PATH) continue
      const text = fs.readFileSync(p, 'utf8')
      for (const m of text.matchAll(/(?<![\w/@-])(ant-design|ep):([a-z0-9]+(?:-[a-z0-9]+)*)/g))
        used[m[1]].add(m[2])
    }
  }
  walk(dir)
  return used
}

/** 从全量集合取出 names（别名连同它指向的图标一起带上），输出与全量同构的 IconifyJSON。 */
export function buildSubset(full, names) {
  const icons = {}
  const aliases = {}
  for (const n of [...names].sort()) {
    let cur = n
    while (full.aliases?.[cur] && !full.icons[cur]) {
      aliases[cur] = full.aliases[cur]
      cur = full.aliases[cur].parent
    }
    if (!full.icons[cur]) throw new Error(`ant-design:${n} 在 @iconify-json/ant-design 里不存在`)
    icons[cur] = full.icons[cur]
  }
  const out = { prefix: full.prefix, icons: Object.fromEntries(Object.entries(icons).sort(([a], [b]) => a.localeCompare(b))) }
  if (Object.keys(aliases).length) out.aliases = aliases
  out.width = full.width
  out.height = full.height
  return out
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  const used = scanUsedIcons()
  if (used.ep.size) {
    console.error(`壳层不打包 Element Plus 图标，请改用 ant-design：${[...used.ep].map(n => `ep:${n}`).join(' ')}`)
    process.exit(1)
  }
  const full = JSON.parse(fs.readFileSync(path.join(adminUiRoot, 'node_modules/@iconify-json/ant-design/icons.json'), 'utf8'))
  fs.writeFileSync(SUBSET_PATH, `${JSON.stringify(buildSubset(full, used['ant-design']))}\n`)
  console.log(`shell-icons.json：${used['ant-design'].size} 个 ant-design 图标`)
}
