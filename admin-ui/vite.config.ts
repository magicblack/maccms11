import { resolve } from 'node:path'
import vue from '@vitejs/plugin-vue'
import vueJsx from '@vitejs/plugin-vue-jsx'
import Unocss from 'unocss/vite'
import { AntDesignVueResolver } from 'unplugin-vue-components/resolvers'
import Components from 'unplugin-vue-components/vite'
import { defineConfig, loadEnv } from 'vite'
import { createSvgIconsPlugin } from 'vite-plugin-svg-icons'

const CWD = process.cwd()

export default defineConfig(({ mode }) => {
  const { VITE_BASE_URL, VITE_DROP_CONSOLE, VITE_V11_API_TARGET } = loadEnv(mode, CWD)
  const v11Target = VITE_V11_API_TARGET || 'http://127.0.0.1:8099'
  const isProd = mode === 'production'
  const v11Proxy = {
    target: v11Target,
    changeOrigin: true,
    ...(v11Target.startsWith('https:') ? { secure: false } : {}),
  }

  return {
    base: VITE_BASE_URL || (isProd ? '/admin/' : '/'),
    resolve: {
      alias: {
        '@': resolve(__dirname, './src'),
      },
    },
    plugins: [
      vue(),
      vueJsx(),
      Unocss(),
      createSvgIconsPlugin({
        iconDirs: [resolve(CWD, 'src/assets/icons')],
        symbolId: 'svg-icon-[dir]-[name]',
      }),
      Components({
        dts: 'types/components.d.ts',
        resolvers: [
          AntDesignVueResolver({
            importStyle: false,
          }),
        ],
      }),
    ],
    css: {
      preprocessorOptions: {
        less: {
          javascriptEnabled: true,
        },
      },
    },
    server: {
      host: '0.0.0.0',
      port: 9327,
      open: false,
      proxy: {
        '/admin': v11Proxy,
        '/api': v11Proxy,
        '^/(xyadmin\\.php|index\\.php)': v11Proxy,
        '/static_new': v11Proxy,
        // 主题搭建 iframe 若误用 dev server origin，仍能把前台会员/内容页转到 v11
        '/user': v11Proxy,
        '/td-pkg-asset': v11Proxy,
        '/theme': v11Proxy,
        '/vod': v11Proxy,
        '/art': v11Proxy,
        '/manga': v11Proxy,
        '/type': v11Proxy,
        '/search': v11Proxy,
      },
    },
    // 子目录部署：JS/CSS 里的资源地址、懒加载 chunk 与 modulepreload 依赖按 `import.meta.url`/CSS 文件相对解析，
    // 后台挂在 `<install_dir>admin/` 下照样能加载；入口 index.html 仍是 `/admin/...`（由后端 `InstallDirPrefix` 改写，postbuild-check 照旧）。
    experimental: {
      renderBuiltUrl: (_filename, { hostType }) => (hostType === 'html' ? undefined : { relative: true }),
    },
    optimizeDeps: {
      include: ['lodash-es', 'ant-design-vue/es/locale/zh_CN', 'ant-design-vue/es/locale/en_US'],
    },
    esbuild: {
      pure: VITE_DROP_CONSOLE === 'true' ? ['console.log'] : [],
      drop: VITE_DROP_CONSOLE === 'true' ? ['debugger'] : [],
    },
    build: {
      // 直接产出到 PHP 的 web 根（public/）下：仓库内一个目录树伺服，build 完 8099/生产都能直接访问 /admin/
      // 与后端约定（config/adminui.php 的 `adminui.path` 空串、AdminUiService::basePath()、
      // 阶段 18O 保留名清单）一致：目录 public/admin/、资源基路径 /admin/。
      // 构建后由 postbuild 的 postbuild-check.mjs 断言，改回去会构建失败。
      outDir: resolve(__dirname, '../public/admin'),
      emptyOutDir: true,
      chunkSizeWarningLimit: 2000,
    },
  }
})
