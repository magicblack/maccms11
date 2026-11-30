#!/usr/bin/env node
/**
 * 增量 lint：只对「相对基线发生过变动的文件」跑 ESLint。
 *
 * 用法：
 *   pnpm lint:changed              # 基线默认 origin/main
 *   pnpm lint:changed HEAD~1       # 指定基线
 *   pnpm lint:changed main
 *
 * 覆盖两类变动，缺一不可：
 *   1. 已跟踪文件相对基线的差异（含工作区未提交、已暂存）
 *      `git diff --name-only --diff-filter=ACMR <base> --`
 *   2. 未跟踪的新文件（新写的页面/模块还没 add 时也要查）
 *      `git ls-files --others --exclude-standard`
 *
 * 注意 git 的路径口径：仓库根目录下执行时拿到的是「相对仓库根」的路径（`admin-ui/src/...`），
 * 而 ESLint 要在 `admin-ui/` 下执行、只认相对 `admin-ui/` 的路径——所以这里统一从仓库根取，
 * 再折算成本工程内的相对路径。
 *
 * 为什么要它：全量 `pnpm lint` 在 10 核机器上热缓存约 1.2s、冷缓存约 7s；CI 里对 PR
 * 只查改动文件可以把这一步压到亚秒级。它与 `--cache` 互补而不是重复：
 * 缓存省「没变的内容」，本脚本省「没碰的目录」，而且不受缓存失效影响。
 */
import { execFileSync, spawnSync } from 'node:child_process'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const adminUiRoot = path.dirname(fileURLToPath(import.meta.url))
const wanted = /\.(?:vue|ts|tsx|js|jsx|mjs|cjs)$/i
const ESLINT_FLAGS = ['--concurrency=auto', '--cache', '--cache-location', 'node_modules/.cache/eslint/']

const repoRoot = execFileSync('git', ['rev-parse', '--show-toplevel'], { cwd: adminUiRoot, encoding: 'utf8' }).trim()

function git(args) {
  return execFileSync('git', args, { cwd: repoRoot, encoding: 'utf8' })
}

function resolveBase(input) {
  const candidates = input ? [input] : ['origin/main', 'main', 'HEAD']
  for (const ref of candidates) {
    try {
      execFileSync('git', ['rev-parse', '--verify', '--quiet', `${ref}^{commit}`], { cwd: repoRoot, encoding: 'utf8' })
      return ref
    }
    catch {
      // 换下一个候选
    }
  }
  console.error('lint:changed 找不到可用基线（试过 origin/main、main、HEAD）；请显式传入，例如 `pnpm lint:changed HEAD~1`')
  process.exit(2)
}

const base = resolveBase(process.argv[2])

const repoRelative = new Set()
for (const line of git(['diff', '--name-only', '--diff-filter=ACMR', base, '--']).split('\n')) {
  if (line.trim())
    repoRelative.add(line.trim())
}
for (const line of git(['ls-files', '--others', '--exclude-standard']).split('\n')) {
  if (line.trim())
    repoRelative.add(line.trim())
}

// 折算成 admin-ui/ 内的相对路径：只留本工程、可 lint、且当前确实存在的文件
const targets = [...repoRelative]
  .map(file => path.relative(adminUiRoot, path.join(repoRoot, file)))
  .filter(file => file && !file.startsWith('..') && !path.isAbsolute(file))
  .filter(file => wanted.test(file))
  .filter(file => fs.existsSync(path.join(adminUiRoot, file)))
  .sort()

if (targets.length === 0) {
  console.log(`lint:changed —— 相对 ${base} 在 admin-ui/ 下没有可 lint 的变动文件，跳过。`)
  process.exit(0)
}

console.log(`lint:changed —— 相对 ${base} 的 ${targets.length} 个变动文件：`)
for (const file of targets)
  console.log(`  ${file}`)

const result = spawnSync('npx', ['eslint', ...ESLINT_FLAGS, ...targets], { cwd: adminUiRoot, stdio: 'inherit' })

process.exit(result.status ?? 1)
