/**
 * 子目录部署：站点装在 `site.install_dir`（如 `/maccms/`）下时，后台入口是
 * `<前缀>admin/`，网关去掉前缀后再交给 v11。后台发出的接口请求、运行时拼的资源地址、跳到前台的链接都要带上这个前缀。
 */

declare global {
  interface Window {
    /** `InstallDirPrefix` 中间件注入的部署前缀（以 `/` 开头、以 `/` 结尾）；install_dir 为 `/` 时没有。 */
    MAC_PATH?: string
  }
}

/**
 * 部署前缀（以 `/` 开头、以 `/` 结尾）。后台是 hash 路由，入口地址的 `pathname` 恒为 `<前缀>admin/`，以浏览器实际访问的地址为准；
 * 取不到（开发服务器挂在 `/`）时用注入的 `window.MAC_PATH`，再取不到为 `/`。入口 HTML 里的资源地址仍由后端按 `site.install_dir` 改写，
 * 所以子目录部署必须照 `docker/README.md` 填安装目录。
 */
export function deployPrefix(): string {
  const m = /^(\/(?:.*\/)?)admin\/(?:index\.html)?$/.exec(window.location.pathname)
  if (m) return m[1]
  const injected = window.MAC_PATH
  return typeof injected === 'string' && injected.startsWith('/') && injected.endsWith('/') ? injected : '/'
}

/**
 * 以单个 `/` 开头的站内路径加部署前缀；`//host`、`http(s):`、相对路径原样返回。
 * 不判断「已经带了前缀」：调用方传的都是应用内路径，install_dir 恰好是 `/admin/` 时那种判断会把 `/admin/auth/login` 误当成已带前缀。
 */
export function withDeployPrefix(path: string): string {
  if (!path.startsWith('/') || path.startsWith('//')) return path
  const prefix = deployPrefix()
  return prefix === '/' ? path : prefix + path.slice(1)
}
