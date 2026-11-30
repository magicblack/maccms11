# 发布脚本与后台界面构建钩子

发布脚本 `release.sh`的用法、步骤、备份与回滚见 [`../README.md`](../README.md)「发布」；配置示例 `release.env.example`。
本文件以下部分是后台界面（admin-ui）构建钩子说明，`release.sh` 已按「接入」一节接好。

## 文件

| 文件 | 作用 |
|---|---|
| `build-admin-ui.sh` | Node 22 容器内 `pnpm install --frozen-lockfile && pnpm build`，产物 `public/admin/`，跑 `postbuild-check.mjs` |
| `release.sh` | 发布 / dry-run / 回滚 |
| `release.env.example` | `release.sh` 配置示例（真实配置 `release.env` 已 gitignore） |
| `sync-from-server.sh` | 只读拉取部署主机现行编排，与仓库比对 |
| `admin-ui.inc.sh` | 供 `release.sh` `source`：构建、`--skip-admin-ui` 保护参数、健康检查 |

## 构建约定

- Node：**22**（`admin-ui/.nvmrc`、`package.json` `engines.node`、`NODE_IMAGE=node:22.14.0-bookworm`）
- pnpm：沿用 `packageManager` 字段 `pnpm@10.32.1`，`corepack prepare`
- 校验：与 `admin-ui/postbuild-check.mjs` 同一份（存在 `index.html`、保留名齐全、资源全是 `/admin/`）
- 缓存：宿主 `~/.cache/cmsai-pnpm-store` 挂进容器，不进 git、不进发布树
- 建完删除构建树内 `admin-ui/node_modules`；`admin-ui/` 源码仍由发布脚本 `DEV_EXCLUDES` 排除

## 接入 `release.sh`（已接入）

1. 增加参数 `--skip-admin-ui` → `SKIP_ADMIN_UI=1`
2. `composer install` 之后、删 `admin-ui/` / 备份 / rsync **之前**：
   `bash
   source "$CMSAI_REPO/docker/release/admin-ui.inc.sh"
   cmsai_build_admin_ui "$BUILD_DIR" || exit 1
   `
3. **永久保护**列表去掉 `/public/admin/` 与 `/.pnpm-store/`；仅当 `SKIP_ADMIN_UI=1` 时临时 `--exclude=/public/admin/`（`cmsai_admin_ui_protect_args`）
4. 健康检查在首页 200 后调用 `cmsai_healthcheck_admin_ui "$BASE_URL"`
5. 日志已由 `build-admin-ui.sh` 打印耗时、产物大小、镜像与 pnpm 版本

## 本地冒烟（不碰服务器）

`bash
# 在仓库根：把当前提交 archive 到临时目录再构建
TMP=$(mktemp -d)
git archive HEAD | tar -x -C "$TMP"
BUILD_DIR="$TMP" ./docker/release/build-admin-ui.sh
# 破坏校验（应非零）：
rm "$TMP/public/admin/index.html"
( cd "$TMP/admin-ui" && node postbuild-check.mjs ); echo exit:$?
rm -rf "$TMP"
`

## 已知行为

发布会立刻删掉旧哈希静态资源；已打开旧 `index.html` 的后台标签页懒加载可能 404，刷新即可（入口 `Cache-Control: no-cache`）。
