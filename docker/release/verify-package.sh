#!/usr/bin/env bash
# 发布包内容核对：
#
#   docker/release/verify-package.sh <包目录> <zip>
#
# 1. zip 的文件清单 = 包目录提交进 git 后 clone 出来的 git ls-files（除 .git/）；
# 2. 必须有 vendor/autoload.php、public/admin/index.html、integrity-manifest.json、docker/install.sh；
# 3. 不得有 tests/、admin-ui/src/、.env、docker/.env、docker/secrets/*.env；
# 4. 解压 zip 后在运行时镜像里按同一口径重新扫描，与包内 integrity-manifest.json 的 files 完全一致。
# 任一项不过即非零退出。
set -euo pipefail

PKG="$(cd "${1:?包目录}" && pwd)"
ZIP="$(cd "$(dirname "${2:?zip 文件}")" && pwd)/$(basename "$2")"
PHP_IMAGE="${PHP_IMAGE:-cmsai-frankenphp:php8.3}"
fail=0
bad() { echo "✗ $*" >&2; fail=1; }
ok() { echo "✓ $*"; }

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

# 1. clone 形态与 zip 形态的文件清单
git init -q "$WORK/bare.git" --bare
git -C "$WORK" init -q staging
cp -a "$PKG/." "$WORK/staging/"
git -C "$WORK/staging" add -A
git -C "$WORK/staging" -c user.name=pkg -c user.email=pkg@localhost commit -qm package
git -C "$WORK/staging" push -q "$WORK/bare.git" HEAD:refs/heads/main
git clone -q -b main "$WORK/bare.git" "$WORK/clone"
git -C "$WORK/clone" ls-files | sort >"$WORK/clone.txt"
top="$(basename "$PKG")"
unzip -Z1 "$ZIP" | grep -v '/$' | sed "s|^$top/||" | sort >"$WORK/zip.txt"
if diff -u "$WORK/clone.txt" "$WORK/zip.txt" >"$WORK/list.diff"; then
  ok "zip 与 git clone 的文件清单一致（$(wc -l <"$WORK/zip.txt") 个文件）"
else
  bad "zip 与 git clone 的文件清单不一致："
  head -20 "$WORK/list.diff" >&2
fi

# 2/3. 必须有、不得有
for f in vendor/autoload.php public/admin/index.html integrity-manifest.json docker/install.sh docker/frankenphp/compose.yml think .example.env VERSION; do
  if grep -qxF "$f" "$WORK/zip.txt"; then ok "含 $f"; else bad "缺 $f"; fi
done
for pattern in '^tests/' '^admin-ui/src/' '^\.env$' '^docker/\.env$' '^docker/secrets/[^/]*\.env$' '^docker/test/' '^docker/release/'; do
  hit="$(grep -E "$pattern" "$WORK/zip.txt" | head -3 || true)"
  if [[ -z "$hit" ]]; then ok "不含 $pattern"; else bad "不应包含 $pattern：$hit"; fi
done

# 3b. ：VERSION 首行须合法且不是 dev（与 AppVersionService::isValid 同口径）
if [[ -f "$PKG/VERSION" ]]; then
  ver="$(head -n1 "$PKG/VERSION" | tr -d '\r')"
  if [[ "$ver" =~ ^[0-9A-Za-z._+-]{1,64}$ && "$ver" != "dev" ]]; then
    ok "VERSION 首行合法：$ver"
  else
    bad "VERSION 首行非法或为 dev：${ver:-<empty>}"
  fi
else
  bad "缺 VERSION（发布构建应写入）"
fi

# 4. 完整性清单零差异（在运行时镜像里按 IntegrityManifestService 同一口径重扫）
mkdir -p "$WORK/unzip"
unzip -q "$ZIP" -d "$WORK/unzip"
if [[ -f "$WORK/unzip/$top/integrity-manifest.json" ]]; then
  diff_out="$(docker run --rm --user "$(id -u):$(id -g)" -v "$WORK/unzip/$top:/srv:ro" -w /srv "$PHP_IMAGE" php -r '
    require "vendor/autoload.php";
    $app = new think\App("/srv/");
    $app->initialize();
    $svc = new app\common\service\security\IntegrityManifestService();
    $bundle = json_decode((string) file_get_contents("integrity-manifest.json"), true);
    $scan = $svc->scanLocalFiles((bool) $bundle["include_vendor"], "/srv");
    $want = $bundle["files"];
    ksort($scan); ksort($want);
    foreach (array_diff_key($want, $scan) as $k => $_) { echo "missing $k\n"; }
    foreach (array_diff_key($scan, $want) as $k => $_) { echo "extra $k\n"; }
    foreach (array_intersect_key($scan, $want) as $k => $h) { if ($want[$k] !== $h) { echo "modified $k\n"; } }
    echo "checked " . count($want) . "\n";
  ' 2>&1)" || bad "完整性比对执行失败：$diff_out"
  if grep -qE '^(missing|extra|modified) ' <<<"$diff_out"; then
    bad "完整性清单与包内文件不一致："
    grep -E '^(missing|extra|modified) ' <<<"$diff_out" | head -20 >&2
  else
    ok "完整性清单零差异（$(grep -oE 'checked [0-9]+' <<<"$diff_out")）"
  fi
else
  bad "zip 里没有 integrity-manifest.json，跳过完整性比对"
fi

if ((fail != 0)); then
  echo "== 发布包核对不通过 ==" >&2
  exit 1
fi
echo "== 发布包核对通过 =="
