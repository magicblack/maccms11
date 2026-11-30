/**
 * 子目录部署验收脚本：打开 `<BASE><PREFIX>admin/`，登录，按顶栏模块名进入各模块的第一个页面，
 * 统计同源请求里不以 PREFIX 开头的、4xx/5xx 响应与页面脚本错误。验收要求 `OUTSIDE PREFIX: 0` 且 `FAILS: 0`。
 *
 * 不在仓库的自动套件里（要浏览器、要先构建 admin-ui 到 public/admin/），在测试栈网络里的 node:22 容器手工跑：
 *
 *   npm i playwright@1 && npx playwright install --with-deps chromium
 *   BASE=http://<网关> PREFIX=/sub/ NAV=系统,视频 ADMIN_USER=... ADMIN_PASS=... node install-dir-probe.mjs
 *
 * 网关照 docker/README.md「子目录部署」：`handle_path /sub/* { reverse_proxy <v11> }`；`site.install_dir` 填 `/sub/`；
 * 测试库里先关掉 `security.admin_login_verify`（否则要验证码）。根目录部署回归：BASE 直连 v11、PREFIX=/、install_dir=/。
 */
import { chromium } from 'playwright'

const base = process.env.BASE || 'http://127.0.0.1'
const prefix = process.env.PREFIX || '/sub/'
const shots = process.env.SHOTS || ''
const origin = new URL(base).origin

async function main() {
const browser = await chromium.launch()
const page = await browser.newPage()
const requests = []
const fails = []
page.on('request', (r) => {
  const u = new URL(r.url())
  if (u.origin === origin) requests.push(`${r.method()} ${u.pathname}`)
})
page.on('response', (r) => {
  if (r.status() >= 400) fails.push(`${r.status()} ${new URL(r.url()).pathname}`)
})
page.on('pageerror', e => fails.push(`pageerror ${e.message}`))

await page.goto(`${base}${prefix}admin/`, { waitUntil: 'networkidle' })
await page.locator('input').first().fill(process.env.ADMIN_USER || 'qa666')
await page.locator('input[type=password]').first().fill(process.env.ADMIN_PASS || 'Qa666pass!x')
await page.keyboard.press('Enter')
await page.waitForTimeout(4000)
await page.waitForLoadState('networkidle')
console.log('URL after login:', page.url())
if (page.url().includes('#/login')) fails.push('login failed: still on #/login')

for (const label of (process.env.NAV || '').split(',').filter(Boolean)) {
  try {
    await page.getByText(label, { exact: true }).first().click({ timeout: 10000 })
    await page.waitForTimeout(1500)
    await page.locator('.ant-menu-item').first().click({ timeout: 10000 })
    await page.waitForLoadState('networkidle')
    await page.waitForTimeout(2000)
  }
  catch (e) {
    // 登录失败等情况下顶栏不存在：记一条失败，照样输出统计
    fails.push(`nav ${label}: ${e.message.split('\n')[0]}`)
    continue
  }
  if (shots) await page.screenshot({ path: `${shots}/nav-${label}.png` })
  const selected = await page.locator('.ant-menu-item-selected').first().innerText().catch(() => '?')
  console.log('visited', page.url(), 'menu:', selected.trim())
}
const home = await page.locator('a.mac-tool-btn[target=_blank]').first().getAttribute('href', { timeout: 5000 }).catch(() => null)
console.log('frontend home href:', home)
// 顶栏「网站首页」是跳到前台的链接，前台也在子目录下
if (home !== prefix) fails.push(`frontend home href ${home} !== ${prefix}`)

const outside = [...new Set(requests.filter(r => !r.split(' ')[1].startsWith(prefix)))]
console.log('TOTAL requests:', requests.length)
console.log('OUTSIDE PREFIX:', outside.length)
for (const r of outside) console.log('  ', r)
console.log('FAILS:', fails.length)
for (const f of [...new Set(fails)].slice(0, 40)) console.log('  ', f)
await browser.close()
}

void main().catch((error) => {
  console.error(error)
  process.exitCode = 1
})
