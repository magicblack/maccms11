#!/usr/bin/env bash
# 站长发布包：解压或 git clone 之后即可用 docker/install.sh 安装，宿主机不需要 PHP、composer、node。
#
#   docker/release/package.sh [--out <目录>] [<提交>]      默认提交 HEAD、输出到 ./dist
#
# 产物：<目录>/cmsai-<短提交号>/（目录树，原样 git init + commit 就是可 clone 的形态）与同内容的 <目录>/cmsai-<短提交号>.zip。
# 构建与 release.sh --apply 共用 build.inc.sh 的 cmsai_build（同一份开发物删除清单）；之后只追加站长运行所需的编排文件。
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SRC_REPO="$(cd "${SRC_REPO:-$SCRIPT_DIR/../..}" && pwd)"
PHP_IMAGE="${PHP_IMAGE:-cmsai-frankenphp:php8.3}"
COMPOSER_IMAGE="${COMPOSER_IMAGE:-composer:2}"

OUT_DIR="$SRC_REPO/dist"
REV=HEAD
while (($#)); do
  case "$1" in
    --out) OUT_DIR="${2:?--out 需要目录}"; shift 2 ;;
    -h|--help) sed -n '2,8p' "$0"; exit 0 ;;
    -*) echo "未知参数：$1" >&2; exit 1 ;;
    *) REV="$1"; shift ;;
  esac
done

export SKIP_ADMIN_UI=0 CMSAI_REPO="$SRC_REPO"
# shellcheck source=admin-ui.inc.sh
source "$SCRIPT_DIR/admin-ui.inc.sh"
# shellcheck source=build.inc.sh
source "$SCRIPT_DIR/build.inc.sh"

# 发布包里保留的 docker/ 内容（构建时 docker/ 整个作为开发物删掉，这里把站长运行要用的部分追加回来）。
# 不含 test/（测试编排）与 release/（开发机发布脚本）；secrets/ 只带 *.example；README.md 是安装指南「80/443 被占用」链接过去的进阶说明。
PACKAGE_DOCKER_PATHS=(README.md frankenphp fpm common host-limits env.example install.sh s3-init.py)

rev_full="$(git -C "$SRC_REPO" rev-parse --verify "$REV^{commit}")"
rev_short="$(git -C "$SRC_REPO" rev-parse --short "$rev_full")"
name="cmsai-$rev_short"
mkdir -p "$OUT_DIR"
OUT_DIR="$(cd "$OUT_DIR" && pwd)"
pkg="$OUT_DIR/$name"
zip_file="$OUT_DIR/$name.zip"
if [[ -e "$pkg" || -e "$zip_file" ]]; then
  echo "已存在：$pkg 或 $zip_file，先删掉再打包" >&2
  exit 1
fi

WORK_DIR="$(mktemp -d)"
trap 'rm -rf "$WORK_DIR"' EXIT
build_dir="$WORK_DIR/$name"

cmsai_build "$rev_full" "$build_dir"

src_tree="$WORK_DIR/src"
mkdir -p "$src_tree"
git -C "$SRC_REPO" archive "$rev_full" docker | tar -x -C "$src_tree"
mkdir -p "$build_dir/docker/secrets"
for p in "${PACKAGE_DOCKER_PATHS[@]}"; do
  cp -a "$src_tree/docker/$p" "$build_dir/docker/"
done
cp -a "$src_tree"/docker/secrets/*.env.example "$build_dir/docker/secrets/"
# 安装说明在仓库根 README.md，构建树里已经带有这份文件。

# 站点本地状态不进版本库：clone 的站长 git pull 升级时不会与它们冲突。
cat >"$build_dir/.gitignore" <<'GITIGNORE'
/.env
/runtime/
/docker/.env
GITIGNORE

mv "$build_dir" "$pkg"
# zip 保留文件权限（install.sh 等的可执行位）与符号链接；用 python3 的 zipfile，宿主不需要 zip 命令。
python3 - "$OUT_DIR" "$name" "$zip_file" <<'PY'
import os, stat, sys, time, zipfile
base, name, out = sys.argv[1:4]
with zipfile.ZipFile(out, "w", zipfile.ZIP_DEFLATED, compresslevel=6) as z:
    for root, dirs, files in os.walk(os.path.join(base, name)):
        dirs.sort()
        for entry in sorted(files) + [d for d in dirs if os.path.islink(os.path.join(root, d))]:
            path = os.path.join(root, entry)
            arc = os.path.relpath(path, base)
            st = os.lstat(path)
            # 用文件真实的修改时间：zip 方式升级时 rsync -a 按「大小 + 修改时间」判断要不要覆盖，时间写死会漏掉大小不变的改动。
            info = zipfile.ZipInfo(arc, date_time=time.localtime(max(st.st_mtime, 315532800))[:6])
            info.create_system = 3
            info.external_attr = (st.st_mode & 0xFFFF) << 16
            if stat.S_ISLNK(st.st_mode):
                z.writestr(info, os.readlink(path))
            else:
                info.compress_type = zipfile.ZIP_DEFLATED
                with open(path, "rb") as f:
                    z.writestr(info, f.read())
PY

echo "== 发布包 =="
echo "目录：$pkg"
echo "zip ：$zip_file（$(du -h "$zip_file" | cut -f1)）"
