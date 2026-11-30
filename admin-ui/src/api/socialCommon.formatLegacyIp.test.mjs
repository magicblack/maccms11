// #1825：formatLegacyIp 取值表，以及六个后台列表都调用这一处。
// 运行：node admin-ui/src/api/socialCommon.formatLegacyIp.test.mjs
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'

const src = readFileSync(new URL('./socialCommon.ts', import.meta.url), 'utf8')
const matched = src.match(/export function formatLegacyIp[\s\S]*?\n\}/)
assert.ok(matched, 'formatLegacyIp 不在 socialCommon.ts')
const body = matched[0]
  .replace('export function', 'function')
  .replace('(raw: number | string | undefined | null): string', '(raw)')
const formatLegacyIp = new Function(`${body}\nreturn formatLegacyIp;`)()

const cases = [
  ['::1', '::1'],
  ['2001:db8::1', '2001:db8::1'],
  ['10.0.249.92', '10.0.249.92'],
  [167837953, '10.1.1.1'],
  ['167837953', '10.1.1.1'],
  ['1', '0.0.0.1'],
  ['', '—'],
  [0, '—'],
  ['0', '—'],
  [null, '—'],
  ['abc', '—'],
  ['1e3', '—'],
  ['4294967296', '—'],
  ['192.168.0.1', '192.168.0.1'],
]

for (const [input, expected] of cases) {
  assert.equal(formatLegacyIp(input), expected, `formatLegacyIp(${JSON.stringify(input)})`)
}

const callers = [
  '../views/comment/index.vue',
  '../views/gbook/index.vue',
  '../views/danmaku/index.vue',
  '../views/chatroom/index.vue',
  './share.ts',
  './pm.ts',
]

for (const file of callers) {
  const text = readFileSync(new URL(file, import.meta.url), 'utf8')
  assert.match(text, /formatLegacyIp\(/, file)
}

console.log('formatLegacyIp ok')
