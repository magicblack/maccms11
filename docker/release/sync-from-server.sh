#!/usr/bin/env bash
# 把部署主机上「现行」的编排与配置拉到本地一个目录，用来与仓库 docker/ 比对（基线核对、排查漂移）。
#
#   docker/release/sync-from-server.sh <本地目录> [--with-secrets]
#
# 读 docker/release/release.env 的 DEPLOY_HOST、DEPLOY_SSH，以及 SYNC_REMOTE_ROOT（部署主机上的配置根目录）。
# 默认不拉任何密钥文件（*.env、.env）；--with-secrets 时单独拉取并 chmod 600——不要拉进仓库工作区。
# 绝不加 --delete：本地目录可能有服务器上没有的文件。只读服务器，不写。
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$SCRIPT_DIR/../.." && pwd)"

DEST="${1:-}"
WITH_SECRETS=0
[[ "${2:-}" == "--with-secrets" ]] && WITH_SECRETS=1
[[ -n "$DEST" ]] || { echo "用法: $0 <本地目录> [--with-secrets]" >&2; exit 2; }

if [[ -f "$SCRIPT_DIR/release.env" ]]; then
  while IFS= read -r line || [[ -n "$line" ]]; do
    [[ "$line" =~ ^[[:space:]]*([A-Z_][A-Z0-9_]*)=(.*)$ ]] || continue
    [[ -n "${!BASH_REMATCH[1]+x}" ]] || printf -v "${BASH_REMATCH[1]}" '%s' "${BASH_REMATCH[2]}"
  done <"$SCRIPT_DIR/release.env"
fi
: "${DEPLOY_HOST:?DEPLOY_HOST 未设置}"
: "${SYNC_REMOTE_ROOT:?SYNC_REMOTE_ROOT 未设置（部署主机上的编排配置根目录）}"
DEPLOY_SSH="${DEPLOY_SSH:-ssh}"

mkdir -p "$DEST"
DEST="$(cd "$DEST" && pwd)"
if [[ "$WITH_SECRETS" == "1" && "$DEST/" == "$REPO_ROOT/"* ]]; then
  echo "拒绝把密钥拉进仓库工作区：$DEST" >&2
  exit 2
fi

rsync -a -e "$DEPLOY_SSH" \
  --exclude=/www/ --exclude=/lib/ --exclude=/logs/ --exclude='*.env' --exclude='.env' \
  "$DEPLOY_HOST:${SYNC_REMOTE_ROOT%/}/" "$DEST/"

if [[ "$WITH_SECRETS" == "1" ]]; then
  # shellcheck disable=SC2086
  $DEPLOY_SSH "$DEPLOY_HOST" "cd '${SYNC_REMOTE_ROOT%/}' && find . -path ./www -prune -o -path ./lib -prune -o -path ./logs -prune -o \\( -name '*.env' -o -name .env \\) -type f -print" |
    while IFS= read -r f; do
      mkdir -p "$DEST/$(dirname "$f")"
      # shellcheck disable=SC2086
      $DEPLOY_SSH "$DEPLOY_HOST" "cat '${SYNC_REMOTE_ROOT%/}/$f'" >"$DEST/$f"
      chmod 600 "$DEST/$f"
    done
fi

echo "已拉取到 $DEST；与仓库比对：diff -r $DEST <仓库>/docker"
