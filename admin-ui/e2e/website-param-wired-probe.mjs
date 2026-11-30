/**
 *  验收脚本：网站参数页（性能优化、预留参数）此前置灰的字段，逐个在界面改值并保存，再用 `GET /admin/config/{scope}`
 * （或 `/admin/options/vod_weekday`）读回。另统计三个网站参数 tab 内被禁用的表单控件数。
 *
 * 不在仓库的自动套件里（要浏览器、要先 `vite build` 到 public/admin/），在测试栈网络里的 node:22 容器手工跑：
 *
 *   npm i playwright@1 && npx playwright install --with-deps chromium
 *   BASE=http://<v11> ADMIN_USER=... ADMIN_PASS=... node website-param-wired-probe.mjs
 *
 * 测试库先关掉 `security.admin_login_verify`。脚本开头经 API 把各字段重置成与目标值不同的基线，所以连跑多次不会被上一次的写入骗过。
 * 输出：每字段 `OK <键>` / `FAIL <键> <原因>`，`DISABLED <n>`，最后一行 `SUMMARY ok=<n> fail=<m>`。
 */
import { chromium } from 'playwright'

const base = process.env.BASE || 'http://127.0.0.1:8080'
const user = process.env.ADMIN_USER || 'admin'
const pass = process.env.ADMIN_PASS || ''

async function api(method, path, token, body) {
  const res = await fetch(`${base}${path}`, {
    method,
    headers: { 'Content-Type': 'application/json', ...(token ? { Authorization: `Bearer ${token}` } : {}) },
    body: body === undefined ? undefined : JSON.stringify(body),
  })
  const json = await res.json().catch(() => ({}))
  if (!res.ok) throw new Error(`${method} ${path} ${res.status} ${JSON.stringify(json).slice(0, 200)}`)
  return json.data
}

const BASELINE = {
  site: { copyright_status: 1, copyright_notice: 'base1051' },
  content_list: { popedom_filter: false },
  search: { search_len: 50, timespan: 3, match_vod: ['en', 'sub'], match_art: ['en', 'sub'], vod_search_optimise: ['frontend', 'collect'], cache_minutes: 5 },
  security: {
    anti_scrape_api_enabled: false, anti_scrape_api_window_sec: 60, anti_scrape_api_max: 120, anti_scrape_api_search_window_sec: 60,
    anti_scrape_api_search_max: 30, anti_scrape_api_exempt: 'timming/index', anti_scrape_index_enabled: false,
    anti_scrape_index_window_sec: 60, anti_scrape_index_max: 60,
  },
  legacy: { browser_jump: false, jwt_enabled: false, jwt_secret: '', jwt_ttl: 7200, jwt_iss: 'maccms', player_sort: true, encrypt: '0', extra_var: '' },
}
const WEEKDAY_BASELINE = ['一', '二', '三', '四', '五', '六', '日']

const same = (a, b) => JSON.stringify(a) === JSON.stringify(b)

// [tab, 界面键, 操作, 值, 读回 scope, 读回键, 期望]
const FIELDS = [
  ['config_2', 'popedom_filter', 'radio', '1', 'content_list', 'popedom_filter', true],
  ['config_2', 'search_len', 'text', '33', 'search', 'search_len', 33],
  ['config_2', 'search_timespan', 'text', '7', 'search', 'timespan', 7],
  ['config_2', 'search_vod_rule', 'check', 'vod_tag', 'search', 'match_vod', (v) => same([...v].sort(), ['en', 'sub', 'tag'])],
  ['config_2', 'search_art_rule', 'check', 'art_tag', 'search', 'match_art', (v) => same([...v].sort(), ['en', 'sub', 'tag'])],
  ['config_2', 'vod_search_optimise', 'check', 'collect', 'search', 'vod_search_optimise', ['frontend']],
  ['config_2', 'vod_search_optimise_cache_minutes', 'text', '90', 'search', 'cache_minutes', 90],
  ['config_2', 'copyright_status', 'radio', '0', 'site', 'copyright_status', 0],
  ['config_2', 'copyright_notice', 'text', 'QA1051 版权', 'site', 'copyright_notice', 'QA1051 版权'],
  ['config_2', 'browser_junmp', 'radio', '1', 'legacy', 'browser_jump', true],
  ['config_2', 'anti_scrape_api_enabled', 'radio', '1', 'security', 'anti_scrape_api_enabled', true],
  ['config_2', 'anti_scrape_api_window_sec', 'text', '30', 'security', 'anti_scrape_api_window_sec', 30],
  ['config_2', 'anti_scrape_api_max', 'text', '77', 'security', 'anti_scrape_api_max', 77],
  ['config_2', 'anti_scrape_api_search_window_sec', 'text', '40', 'security', 'anti_scrape_api_search_window_sec', 40],
  ['config_2', 'anti_scrape_api_search_max', 'text', '11', 'security', 'anti_scrape_api_search_max', 11],
  ['config_2', 'anti_scrape_api_exempt', 'text', 'timming/index,qa/x', 'security', 'anti_scrape_api_exempt', 'timming/index,qa/x'],
  ['config_2', 'anti_scrape_index_enabled', 'radio', '1', 'security', 'anti_scrape_index_enabled', true],
  ['config_2', 'anti_scrape_index_window_sec', 'text', '50', 'security', 'anti_scrape_index_window_sec', 50],
  ['config_2', 'anti_scrape_index_max', 'text', '66', 'security', 'anti_scrape_index_max', 66],
  ['config_2', 'api_jwt_enabled', 'radio', '1', 'legacy', 'jwt_enabled', true],
  ['config_2', 'api_jwt_secret', 'text', 'q'.repeat(40), 'legacy', 'jwt_secret', '********'],
  ['config_2', 'api_jwt_ttl', 'text', '3600', 'legacy', 'jwt_ttl', 3600],
  ['config_2', 'api_jwt_iss', 'text', 'qa1051', 'legacy', 'jwt_iss', 'qa1051'],
  ['config_3', 'player_sort', 'radio', '0', 'legacy', 'player_sort', false],
  ['config_3', 'encrypt', 'select', 'base64', 'legacy', 'encrypt', '2'],
  ['config_3', 'extra_var', 'textarea', 'k1$$$v1', 'legacy', 'extra_var', 'k1$$$v1'],
  ['config_3', 'vod_extend_weekday', 'text', '周一,周三', 'options', 'vod_weekday', ['周一', '周三']],
]

async function main() {
const login = await api('POST', '/admin/auth/login', null, { name: user, password: pass })
const token = login.token
for (const [scope, body] of Object.entries(BASELINE)) await api('PUT', `/admin/config/${scope}`, token, body)
await api('PUT', '/admin/options/vod_weekday', token, WEEKDAY_BASELINE)

const browser = await chromium.launch()
const page = await browser.newPage()
const errors = []
page.on('pageerror', (e) => errors.push(String(e)))
await page.goto(`${base}/admin/`)
await page.evaluate((t) => localStorage.setItem('mac-admin-v11-token', t), token)

/** 每个 tab 里一个必定存在的字段，用来确认已切到该 tab */
const TAB_PROBE = { config_1: 'cfg-site-site-url', config_2: 'cfg-app-popedom-filter', config_3: 'cfg-app-player-sort' }

/** 系统模块的菜单 id 随菜单数据变化，逐个试；首次进入路由守卫有时跳到 welcome，重进几次 */
async function openTab(tab) {
  for (let id = 1; id <= 30; id++) {
    for (let attempt = 0; attempt < 2; attempt++) {
      await page.goto(`${base}/admin/#/mac/${id}/system/config?tab=${tab}`)
      await page.reload()
      const found = await page.locator(`[data-testid="${TAB_PROBE[tab]}"]`).first().waitFor({ timeout: 5000 }).then(() => true, () => false)
      if (found) {
        await page.waitForLoadState('networkidle')
        await page.waitForTimeout(500)
        return
      }
      if (!page.url().includes('/welcome')) break
    }
  }
  throw new Error(`找不到网站参数页 ${tab}`)
}

async function countDisabled() {
  return page.locator('.ant-form-item').evaluateAll((items) =>
    items.filter((el) => el.querySelector('input:disabled, textarea:disabled, .ant-select-disabled, .ant-radio-wrapper-disabled, .ant-checkbox-wrapper-disabled')).length,
  )
}

const tid = (key) => `cfg-app-${key.replace(/[^A-Za-z0-9]+/g, '-')}`
const results = []
let disabled = 0

for (const tab of ['config_1', 'config_2', 'config_3']) {
  await openTab(tab)
  disabled += await countDisabled()
  const fields = FIELDS.filter((f) => f[0] === tab)
  for (const [, key, op, value] of fields) {
    const id = tid(key)
    try {
      if (op === 'radio') await page.locator(`[data-testid="${id}"] .ant-radio-wrapper:has(input[value="${value}"])`).click({ timeout: 3000 })
      else if (op === 'check') await page.locator(`[data-testid="${id}"] .ant-checkbox-wrapper:has(input[value="${value}"])`).click({ timeout: 3000 })
      else if (op === 'text') await page.locator(`input[data-testid="${id}"], [data-testid="${id}"] input`).first().fill(value, { timeout: 3000 })
      else if (op === 'textarea') await page.locator(`textarea[data-testid="${id}"], [data-testid="${id}"] textarea`).first().fill(value, { timeout: 3000 })
      else if (op === 'select') {
        await page.locator(`[data-testid="${id}"]`).click({ timeout: 3000 })
        await page.locator(`.ant-select-dropdown:visible .ant-select-item-option[title="${value}"]`).click({ timeout: 3000 })
      }
    } catch (e) {
      results.push([key, `控件不可操作：${String(e.message).split('\n')[0].slice(0, 80)}`])
    }
  }
  if (!fields.length) continue
  await page.locator('button.ant-btn-primary:visible', { hasText: /保\s*存/ }).first().click()
  await page.waitForLoadState('networkidle')
  await page.waitForTimeout(800)
}

const scopes = {}
for (const scope of Object.keys(BASELINE)) scopes[scope] = await api('GET', `/admin/config/${scope}`, token)
scopes.options = { vod_weekday: await api('GET', '/admin/options/vod_weekday', token) }

let ok = 0
let fail = 0
for (const [, key, , , scope, field, want] of FIELDS) {
  const pre = results.find((r) => r[0] === key)
  const got = scopes[scope]?.[field]
  const pass = !pre && (typeof want === 'function' ? want(got) : same(got, want))
  if (pass) {
    ok++
    console.log(`OK app.${key}`)
  } else {
    fail++
    console.log(`FAIL app.${key} ${pre ? pre[1] : `读回 ${JSON.stringify(got)}`}`)
  }
}
console.log(`DISABLED ${disabled}`)
if (errors.length) console.log(`PAGEERRORS ${errors.length} ${errors[0].slice(0, 120)}`)
console.log(`SUMMARY ok=${ok} fail=${fail}`)
await browser.close()
}

void main().catch((error) => {
  console.error(error)
  process.exitCode = 1
})
