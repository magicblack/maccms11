#!/usr/bin/env bash
# ：在构建目录里用固定版本 Node 容器构建 admin-ui → public/admin/
#
# 由发布脚本在 `composer install` 之后、删除 admin-ui/ 与 rsync 之前调用：
#   BUILD_DIR=<git-archive 树> "$REPO_ROOT/docker/release/build-admin-ui.sh"
#
# 环境变量：
#   BUILD_DIR       必填：含 admin-ui/ 的干净树（通常是 git archive 解压目录）
#   NODE_IMAGE      默认 node:22.14.0-bookworm（钉死标签，不用 latest）
#   PNPM_STORE_DIR  宿主 pnpm store 缓存目录（默认 ~/.cache/cmsai-pnpm-store）
#   SKIP_ADMIN_UI   若为 1，直接退出 0（配合 release.sh --skip-admin-ui）
#
# 退出码：0 成功；非 0 构建或 postbuild-check 失败（此时不应 rsync）。
set -euo pipefail

if [[ "${SKIP_ADMIN_UI:-0}" == "1" ]]; then
  echo "[admin-ui] SKIP_ADMIN_UI=1，跳过构建"
  exit 0
fi

BUILD_DIR="${BUILD_DIR:-}"
if [[ -z "$BUILD_DIR" || ! -d "$BUILD_DIR/admin-ui" ]]; then
  echo "[admin-ui] BUILD_DIR 必须指向含 admin-ui/ 的目录，当前：${BUILD_DIR:-"(空)"}" >&2
  exit 1
fi

BUILD_DIR="$(cd "$BUILD_DIR" && pwd)"
NODE_IMAGE="${NODE_IMAGE:-node:22.14.0-bookworm}"
PNPM_STORE_DIR="${PNPM_STORE_DIR:-${HOME}/.cache/cmsai-pnpm-store}"
mkdir -p "$PNPM_STORE_DIR"

# 期望版本：与 admin-ui/.nvmrc / package.json engines 对齐
EXPECTED_NODE_MAJOR=22

echo "[admin-ui] BUILD_DIR=$BUILD_DIR"
echo "[admin-ui] NODE_IMAGE=$NODE_IMAGE"
echo "[admin-ui] PNPM_STORE_DIR=$PNPM_STORE_DIR"

start_ts=$(date +%s)

# corepack 启用 packageManager 字段里的 pnpm@10.32.1（registry 与 admin-ui/.npmrc 一致）
docker run --rm \
  -v "$BUILD_DIR:/src:rw" \
  -v "$PNPM_STORE_DIR:/pnpm-store:rw" \
  -w /src/admin-ui \
  -e npm_config_store_dir=/pnpm-store \
  -e npm_config_registry=https://registry.npmmirror.com \
  -e COREPACK_NPM_REGISTRY=https://registry.npmmirror.com \
  -e CI=1 \
  "$NODE_IMAGE" \
  bash -lc '
    set -euo pipefail
    node -v
    major=$(node -p "process.versions.node.split(\".\")[0]")
    if [[ "$major" != "'"$EXPECTED_NODE_MAJOR"'" ]]; then
      echo "Node 主版本必须是 '"$EXPECTED_NODE_MAJOR"'，当前 $major" >&2
      exit 1
    fi
    corepack enable
    corepack prepare pnpm@10.32.1 --activate
    pnpm -v
    pnpm install --frozen-lockfile
    pnpm build
    # postbuild 已跑 postbuild-check.mjs；再显式跑一次便于日志定位
    node postbuild-check.mjs
    rm -rf node_modules
  '

end_ts=$(date +%s)
elapsed=$((end_ts - start_ts))

admin_out="$BUILD_DIR/public/admin"
if [[ ! -f "$admin_out/index.html" ]]; then
  echo "[admin-ui] 构建后缺少 $admin_out/index.html" >&2
  exit 1
fi

size=$(du -sh "$admin_out" | awk '{print $1}')
echo "[admin-ui] 构建完成：耗时 ${elapsed}s，产物 ${admin_out} 大小 ${size}"
echo "[admin-ui] Node 镜像 ${NODE_IMAGE}，pnpm 10.32.1（packageManager）"
