#!/usr/bin/env bash
# ：发布脚本接入 admin-ui 构建的可 source 片段。
#
# 在 docker/release/release.sh 中：
#
#   SCRIPT_DIR=...
#   # shellcheck source=admin-ui.inc.sh
#   source "$SCRIPT_DIR/admin-ui.inc.sh"   # 或仓库内 docker/release/admin-ui.inc.sh
#
#   解析参数时增加：
#     --skip-admin-ui) SKIP_ADMIN_UI=1 ;;
#
#   build() 里 composer install 成功后、删除 admin-ui/ 之前：
#     cmsai_build_admin_ui "$BUILD_DIR" || return 1
#
#   组装 rsync 排除列表时：
#     cmsai_admin_ui_protect_args   # 默认空；--skip-admin-ui 时输出 --exclude=/public/admin/
#     并从「永久保护」列表去掉 /public/admin/ 与 /.pnpm-store/（默认随发布更新）
#
#   健康检查在首页 200 之后：
#     cmsai_healthcheck_admin_ui "$BASE_URL" || return 1
#

# 仓库根（含 docker/release/ 的那棵树）。发布源不是本仓库时可 export CMSAI_REPO=...
cmsai_repo_root() {
  if [[ -n "${CMSAI_REPO:-}" ]]; then
    cd "$CMSAI_REPO" && pwd
    return
  fi
  local here
  here="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
  echo "$here"
}

# BUILD_DIR: git archive 解压目录
cmsai_build_admin_ui() {
  local build_dir="${1:?BUILD_DIR}"
  local repo
  repo="$(cmsai_repo_root)"
  SKIP_ADMIN_UI="${SKIP_ADMIN_UI:-0}" BUILD_DIR="$build_dir" \
    bash "$repo/docker/release/build-admin-ui.sh"
}

# 默认：不保护 public/admin（随发布更新）。--skip-admin-ui 时保护线上旧产物。
cmsai_admin_ui_protect_args() {
  if [[ "${SKIP_ADMIN_UI:-0}" == "1" ]]; then
    printf '%s\n' --exclude=/public/admin/
  fi
}

# 从历史 PROTECT 列表应删除的项
cmsai_admin_ui_protect_removals() {
  printf '%s\n' /public/admin/ /.pnpm-store/
}

# BASE_URL 例如 https://example.com 或 http://127.0.0.1
cmsai_healthcheck_admin_ui() {
  local base="${1:?BASE_URL}"
  base="${base%/}"
  local code body
  code=$(curl -sS -o /tmp/cmsai-admin-health.body -w '%{http_code}' "$base/admin/" || true)
  body=$(cat /tmp/cmsai-admin-health.body 2>/dev/null || true)
  rm -f /tmp/cmsai-admin-health.body
  if [[ "$code" != "200" ]]; then
    echo "[admin-ui] 健康检查失败：GET /admin/ → HTTP $code" >&2
    return 1
  fi
  if [[ "${SKIP_ADMIN_UI:-0}" == "1" ]]; then
    echo "[admin-ui] 健康检查：/admin/ 200（--skip-admin-ui，不校验 assets）"
    return 0
  fi
  if ! grep -q '/admin/assets/' <<<"$body"; then
    echo "[admin-ui] 健康检查失败：/admin/ 200 但正文无 /admin/assets/（可能是骨架 JSON）" >&2
    return 1
  fi
  echo "[admin-ui] 健康检查：/admin/ 200 且含 /admin/assets/"
  return 0
}
