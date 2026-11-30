#!/usr/bin/env bash
# 远端脚本以单引号字符串经 stdin 交给部署主机的 bash，其中的 $1/$2 由远端展开，是有意为之（见 remote()）。
# shellcheck disable=SC2016
# v11（cmsai）发布：本机构建 + rsync 推送到部署主机，不在服务器上 git pull。
#
#   docker/release/release.sh                 dry-run（默认）：构建 HEAD，预览会同步的差异，
#                                             列出服务器 .env 缺失的键名（只比键名，不读值）；对服务器零写入
#   docker/release/release.sh --apply         发布：构建 → 备份数据库 → 备份当前代码 → rsync → 写 REVISION →
#                                             think clear → migrate:run → plugin:migrate → config:cache-bump / cache:bump-shapes →
#                                             重启 worker → 健康检查
#   docker/release/release.sh --rollback      把上一版代码 rsync 回去（不动数据库，打印恢复数据库的命令示例）
#   追加 --skip-admin-ui                      不构建 admin-ui，保护线上 public/admin/
#
# 配置：docker/release/release.env（gitignore；示例 release.env.example），或同名环境变量（环境变量优先）。
# 必填变量缺失时报错退出，脚本里没有任何真实主机/目录的默认值。
#
# 发布的是「构建目录」（git archive 导出 + composer install --no-dev 的产物），不是工作区本身；
# --apply 要求工作区干净，保证发布内容对应一个明确的提交。config/*.php 会随发布覆盖：
# 环境相关的值必须写在服务器 .env 里、由 env() 读取。
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

# release.env 只补环境里还没有的变量（环境变量优先，便于一次性覆盖）。
load_release_env() {
  local file="${RELEASE_ENV:-$SCRIPT_DIR/release.env}" key value
  [[ -f "$file" ]] || return 0
  while IFS= read -r line || [[ -n "$line" ]]; do
    [[ "$line" =~ ^[[:space:]]*([A-Z_][A-Z0-9_]*)=(.*)$ ]] || continue
    key="${BASH_REMATCH[1]}"
    value="${BASH_REMATCH[2]}"
    value="${value%\"}"; value="${value#\"}"; value="${value%\'}"; value="${value#\'}"
    [[ -n "${!key+x}" ]] || printf -v "$key" '%s' "$value"
  done <"$file"
}
load_release_env

SRC_REPO="$(cd "${SRC_REPO:-$SCRIPT_DIR/../..}" && pwd)"
DEPLOY_SSH="${DEPLOY_SSH:-ssh}"
DEPLOY_COMPOSE_ARGS="${DEPLOY_COMPOSE_ARGS:-}"
DEPLOY_PHP_SERVICE="${DEPLOY_PHP_SERVICE:-app}"
DEPLOY_MYSQL_SERVICE="${DEPLOY_MYSQL_SERVICE:-mysql}"
DEPLOY_WORKERS="${DEPLOY_WORKERS:-queue queue-ai-member queue-db queue-data scheduler}"
# 回滚默认激活的四个旧角色服务；回滚目标提交若含 queue-ai-member，rollback() 会动态把 queue-ai-member 一并加进激活清单。
ROLLBACK_WORKERS="${ROLLBACK_WORKERS:-queue queue-db queue-data scheduler}"
# ：进程启动时读取的运行时配置（php.ini、Caddy、fpm 池、nginx 模板）同步到这台主机的固定目录，
# 编排在该目录挂载；布局镜像仓库 docker/ 子树（<目录>/common/php/php.ini …）。没有默认值：主机目录只写在 release.env 里。
DEPLOY_CONFIG_DIR="${DEPLOY_CONFIG_DIR:-}"
DEPLOY_HEALTH_RESOLVE="${DEPLOY_HEALTH_RESOLVE:-}"
DEPLOY_HEALTH_CURL_OPTS="${DEPLOY_HEALTH_CURL_OPTS:-}"
BACKUP_KEEP="${BACKUP_KEEP:-7}"
BACKUP_MIN_BYTES="${BACKUP_MIN_BYTES:-1024}"
PHP_IMAGE="${PHP_IMAGE:-cmsai-frankenphp:php8.3}"
COMPOSER_IMAGE="${COMPOSER_IMAGE:-composer:2}"
# 容器内的代码路径（docker/frankenphp、docker/fpm 都把 CMSAI_APP_DIR 挂到这里）
CONTAINER_APP_DIR=/srv/cmsai

require_vars() {
  local missing=() v
  for v in DEPLOY_HOST DEPLOY_APP_DIR DEPLOY_CONFIG_DIR DEPLOY_COMPOSE_DIR DEPLOY_PREV_DIR DEPLOY_BACKUP_DIR DEPLOY_HEALTH_BASE; do
    [[ -n "${!v:-}" ]] || missing+=("$v")
  done
  if ((${#missing[@]})); then
    echo "缺少必填变量：${missing[*]}（写进 docker/release/release.env 或环境变量，见 release.env.example）" >&2
    exit 2
  fi
  [[ "$BACKUP_KEEP" =~ ^[1-9][0-9]*$ ]] || { echo "BACKUP_KEEP 必须是正整数：$BACKUP_KEEP" >&2; exit 2; }
  [[ "$BACKUP_MIN_BYTES" =~ ^[0-9]+$ ]] || { echo "BACKUP_MIN_BYTES 必须是非负整数：$BACKUP_MIN_BYTES" >&2; exit 2; }
  DEPLOY_APP_DIR="${DEPLOY_APP_DIR%/}"
  DEPLOY_CONFIG_DIR="${DEPLOY_CONFIG_DIR%/}"
  DEPLOY_PREV_DIR="${DEPLOY_PREV_DIR%/}"
  DEPLOY_BACKUP_DIR="${DEPLOY_BACKUP_DIR%/}"
  DEPLOY_HEALTH_BASE="${DEPLOY_HEALTH_BASE%/}"
}

# 在部署主机上用 bash 执行 stdin 里的脚本，位置参数原样传过去。ssh 会把参数拼成一个字符串交给远端 shell
# 重新分词，所以每个参数先 %q 转义（含空格的 DEPLOY_COMPOSE_ARGS 才能作为一个参数到达）。
# DEPLOY_SSH 可写成「ssh -p 2222 -i key」之类，按词拆分是有意为之。
remote() {
  local quoted
  quoted="$(printf ' %q' "$@")"
  # shellcheck disable=SC2086
  $DEPLOY_SSH "$DEPLOY_HOST" "bash -s --$quoted"
}

# 在部署主机上列出目标编排定义的服务（docker compose config --services，只读）。
# 预检与「回滚判断 queue-ai-member 是否已定义」共用，保证只读且失败即非零。
compose_services() {
  remote "$DEPLOY_COMPOSE_DIR" "$DEPLOY_COMPOSE_ARGS" <<'EOF'
COMPOSE_DIR=$1; COMPOSE_ARGS=$2
dc() { (cd "$COMPOSE_DIR" && eval "docker compose $COMPOSE_ARGS \"\$@\""); }
dc config --services
EOF
}

# /#2031：发布/回滚前预检目标编排必须已经定义要激活的每个服务（dc config --services 只读）。
# release.sh 只同步运行时配置与代码、不会创建编排服务；缺服务要在任何写入前拦截，避免「生产者已切、消费者未起」。
# 第一个参数是要检查的服务列表（默认 DEPLOY_WORKERS），第二个是错误信息里的标签（默认 DEPLOY_WORKERS）。
# 第三个参数可选：调用方已取到的服务列表（回滚只读一次，避免重复远端调用）；不传则本函数自己读。
preflight_workers() {
  local workers="${1:-$DEPLOY_WORKERS}" label="${2:-DEPLOY_WORKERS}" services missing=() svc
  if [[ ${3+x} == x ]]; then
    services="$3"
  else
    services="$(compose_services)" || {
      echo "目标编排无法解析（docker compose config --services 失败），拒绝继续" >&2
      return 1
    }
  fi
  for svc in $workers; do
    grep -qxF -- "$svc" <<<"$services" || missing+=("$svc")
  done
  if ((${#missing[@]})); then
    echo "目标编排缺少 $label 服务：${missing[*]}" >&2
    echo "请先在目标主机编排补上（参考 docker/common/workers.yml），或从 $label 移除该服务并保留兼容消费者。" >&2
    echo "本次未写入目标主机。" >&2
    return 1
  fi
}

# 远端脚本公用的开头：严格模式 + 在编排目录里调 docker compose 的函数 dc。
REMOTE_PRELUDE='set -euo pipefail
dc() { (cd "$COMPOSE_DIR" && eval "docker compose $COMPOSE_ARGS \"\$@\""); }'

# 远端执行 think 命令（容器内），输出直接透传。
think() {
  remote "$DEPLOY_COMPOSE_DIR" "$DEPLOY_COMPOSE_ARGS" "$DEPLOY_PHP_SERVICE" "$CONTAINER_APP_DIR" "$@" <<EOF
COMPOSE_DIR=\$1; COMPOSE_ARGS=\$2; SVC=\$3; APP=\$4; shift 4
$REMOTE_PRELUDE
dc exec -T "\$SVC" php "\$APP/think" "\$@"
EOF
}

# 服务器独有、绝不能被覆盖或删除
PROTECT_EXCLUDES=(
  --exclude=/.env
  --exclude=/runtime/
  --exclude=/REVISION
)

MODE=""
SKIP_ADMIN_UI=0
for arg in "$@"; do
  case "$arg" in
    --apply|--rollback|--check-config) MODE="$arg" ;;
    --skip-admin-ui) SKIP_ADMIN_UI=1 ;;
    *) echo "用法: $0 [--apply|--rollback|--check-config] [--skip-admin-ui]" >&2; exit 1 ;;
  esac
done
export SKIP_ADMIN_UI CMSAI_REPO="$SRC_REPO"
# shellcheck source=admin-ui.inc.sh
source "$SCRIPT_DIR/admin-ui.inc.sh"
# shellcheck source=build.inc.sh
source "$SCRIPT_DIR/build.inc.sh"
# 不上服务器的开发物（构建目录里已经删掉，rsync 再排除一次是双重保险）；清单唯一一份在 build.inc.sh。
DEV_EXCLUDES=()
for p in "${CMSAI_DEV_PATHS[@]}"; do
  DEV_EXCLUDES+=("--exclude=/$p")
done
mapfile -t ADMIN_UI_PROTECT < <(cmsai_admin_ui_protect_args)

RSYNC_SSH=(-e "$DEPLOY_SSH")

WORK_DIR=""
BUILD_DIR=""
cleanup() {
  [[ -n "$WORK_DIR" && -d "$WORK_DIR" ]] && rm -rf "$WORK_DIR"
  return 0
}
trap cleanup EXIT

# 构建见 build.inc.sh 的 cmsai_build（package.sh 打站长发布包用同一个函数，）。
build() {
  WORK_DIR="$(mktemp -d)"
  BUILD_DIR="$WORK_DIR/build"
  cmsai_build "$1" "$BUILD_DIR"
}

check_clean_workspace() {
  if [[ -n "$(git -C "$SRC_REPO" status --porcelain)" ]]; then
    echo "拒绝发布：工作区有未提交改动，发布内容必须对应一个明确的提交。" >&2
    git -C "$SRC_REPO" status --short >&2
    exit 1
  fi
}

# ：把 <提交> 的运行时配置（php.ini、Caddy、fpm 池、nginx 模板）导出到 stage 目录，布局镜像
# 仓库 docker/ 子树；清单写进 RUNTIME-CONFIG（首行注释为提交号与时间，其余是 sha256sum -c 兼容的行）。
stage_runtime_config() {
  RUNTIME_CONFIG_STAGE="$WORK_DIR/runtime-config"
  cmsai_stage_runtime_config "$1" "$RUNTIME_CONFIG_STAGE"
  {
    printf '# %s %s\n' "$1" "$(date -Iseconds)"
    cmsai_runtime_config_manifest "$RUNTIME_CONFIG_STAGE"
  } >"$RUNTIME_CONFIG_STAGE/RUNTIME-CONFIG"
}

# 在部署主机上按本次要发布的清单逐文件校验：缺文件或 SHA 不符即非零退出（sha256sum -c 会列出 FAILED 的文件）。
# 用本地清单而不是主机上的 RUNTIME-CONFIG 文件：后者可能属于上一版，只能证明主机自洽，证明不了与仓库同源。
verify_runtime_config() {
  local manifest
  manifest="$(sed -e '/^#/d' "$RUNTIME_CONFIG_STAGE/RUNTIME-CONFIG")"
  remote "$DEPLOY_CONFIG_DIR" "$manifest" <<'EOF'
set -euo pipefail
dir=$1; manifest=$2
[[ -d "$dir" ]] || { echo "配置目录不存在：$dir" >&2; exit 1; }
cd "$dir"
printf '%s\n' "$manifest" | sha256sum -c -
EOF
}

# 同步前主机上这些文件的 SHA（缺失的跳过）：用于判断本次改动是否要求人工重启 web PHP 进程。
# 路径清单以一个空格分隔的参数传进远端脚本（同 remote() 的 %q 约定），这里按词拆分是有意为之。
host_runtime_config_shas() {
  remote "$DEPLOY_CONFIG_DIR" "$(printf '%s ' "${CMSAI_RUNTIME_CONFIG_PATHS[@]}")" <<'EOF' 2>/dev/null || true
set -u
dir=$1; shift
cd "$dir" 2>/dev/null || exit 0
for p in $*; do
  [[ -f "$p" ]] || continue
  printf '%s  %s\n' "$(sha256sum "$p" | cut -d' ' -f1)" "$p"
done
EOF
}

# 同步不带 --delete：DEPLOY_CONFIG_DIR 里可能有主机自有的文件（如 official 的 override-official.yml、compose 文件），
# 删掉它们等于把编排一起删了。
sync_runtime_config() {
  rsync -az --itemize-changes "${RSYNC_SSH[@]}" "$RUNTIME_CONFIG_STAGE/" "$DEPLOY_HOST:$DEPLOY_CONFIG_DIR/"
}

# 两次清单的行对比，输出发生变化的相对路径（新增或内容变化）。
runtime_config_changes() {
  comm -13 <(printf '%s\n' "$1" | sed -e '/^$/d' | sort) <(printf '%s\n' "$2" | sort) | awk '{print $2}'
}

# 打印「仓库 .example.env 有、服务器 .env 没有」的键名；只比较键名，不读取任何值。
report_missing_env_keys() {
  local example_keys server_keys missing
  example_keys="$(grep -oE '^[A-Za-z_][A-Za-z0-9_]*' "$SRC_REPO/.example.env" | sort -u)"
  if ! server_keys="$(remote "$DEPLOY_APP_DIR/.env" <<<'grep -oE "^[A-Za-z_][A-Za-z0-9_]*" "$1"' 2>/dev/null)"; then
    echo "== 服务器 .env 不存在，无法比对键名 =="
    return
  fi
  server_keys="$(sort -u <<<"$server_keys")"
  missing="$(comm -23 <(echo "$example_keys") <(echo "$server_keys"))"
  echo "== 服务器 .env 缺失的键（仅键名，需手工补，脚本不写 .env） =="
  if [[ -n "$missing" ]]; then
    echo "$missing"
  else
    echo "（无缺失）"
  fi
}

# 发布前整库备份。在 mysql 容器内 mysqldump，root 密码取容器自己的环境变量、经 MYSQL_PWD 传给 mysqldump——
# 不出现在任何进程的命令行参数里，也不进日志。失败（导出失败、gzip 校验不过、文件过小）即非零退出，
# 调用方在任何同步之前调用它。成功时打印备份路径，并只保留最近 BACKUP_KEEP 份。
backup_database() {
  local rev_short="$1"
  echo "== 备份数据库 → $DEPLOY_BACKUP_DIR/cmsai-db-pre-$rev_short-<时间>.sql.gz =="
  remote "$DEPLOY_COMPOSE_DIR" "$DEPLOY_COMPOSE_ARGS" "$DEPLOY_MYSQL_SERVICE" "$DEPLOY_BACKUP_DIR" "$rev_short" "$BACKUP_KEEP" "$BACKUP_MIN_BYTES" <<EOF
COMPOSE_DIR=\$1; COMPOSE_ARGS=\$2; SVC=\$3; DIR=\$4; REV=\$5; KEEP=\$6; MIN=\$7
$REMOTE_PRELUDE
umask 077
mkdir -p "\$DIR"
f="\$DIR/cmsai-db-pre-\$REV-\$(date +%Y%m%d%H%M%S).sql.gz"
fail() { rm -f "\$f"; echo "数据库备份失败：\$1" >&2; exit 1; }
dc exec -T "\$SVC" sh -c 'MYSQL_PWD="\$MYSQL_ROOT_PASSWORD" exec mysqldump -uroot --single-transaction --routines --triggers "\$MYSQL_DATABASE"' </dev/null | gzip >"\$f" || fail "mysqldump 退出非零"
chmod 600 "\$f"
gzip -t "\$f" || fail "gzip -t 校验不通过"
size=\$(stat -c %s "\$f")
[ "\$size" -gt "\$MIN" ] || fail "文件只有 \$size 字节（阈值 \$MIN）"
ls -l "\$f"
echo "数据库备份：\$f"
ls -1t "\$DIR"/cmsai-db-pre-*.sql.gz | tail -n +\$((KEEP + 1)) | xargs -r rm -f --
echo "保留最近 \$KEEP 份，现有 \$(ls -1 "\$DIR"/cmsai-db-pre-*.sql.gz | wc -l) 份"
EOF
}

print_db_restore_hint() {
  echo "== 如需回滚数据库（脚本不自动恢复：迁移可能已执行、库里可能已有新数据，是否恢复由人决定） =="
  echo "   先在 $DEPLOY_HOST 上 ls -1t $DEPLOY_BACKUP_DIR/cmsai-db-pre-*.sql.gz 选一份，然后："
  # 反斜杠是打印给操作者复制执行的 shell 引号，要原样输出。
  # shellcheck disable=SC2028
  echo "   $DEPLOY_SSH $DEPLOY_HOST 'cd $DEPLOY_COMPOSE_DIR && gunzip -c <备份文件> | docker compose $DEPLOY_COMPOSE_ARGS exec -T $DEPLOY_MYSQL_SERVICE sh -c '\''MYSQL_PWD=\"\$MYSQL_ROOT_PASSWORD\" exec mysql -uroot \"\$MYSQL_DATABASE\"'\'''"
}

fail_with_rollback_hint() {
  echo "$1" >&2
  echo "回滚代码：$0 --rollback" >&2
  print_db_restore_hint >&2
  exit 1
}

# 健康检查都在部署主机上发起（DEPLOY_HEALTH_RESOLVE 让站点域名解析到本机，不依赖外部 DNS）。
# 输出「状态码」一行 + 正文；ssh/curl 失败记 000，统一走失败分支。
http_get() {
  remote "$DEPLOY_HEALTH_BASE$1" "$DEPLOY_HEALTH_RESOLVE" "$DEPLOY_HEALTH_CURL_OPTS" <<'EOF' || echo 000
url=$1; resolve=$2; opts=$3
args=(-s --connect-timeout 5 --max-time 15 -w '\n%{http_code}')
[ -n "$resolve" ] && args+=(--resolve "$resolve")
# shellcheck disable=SC2206
[ -n "$opts" ] && args+=($opts)
body=$(curl "${args[@]}" "$url") || body=$'\n000'
printf '%s\n' "${body##*$'\n'}"
printf '%s\n' "${body%$'\n'*}"
EOF
}

# ：只取响应头（curl -D - -o /dev/null）；失败时输出为空，由调用方按「取不到响应头」处理。
http_headers() {
  remote "$DEPLOY_HEALTH_BASE$1" "$DEPLOY_HEALTH_RESOLVE" "$DEPLOY_HEALTH_CURL_OPTS" <<'EOF' || true
url=$1; resolve=$2; opts=$3
args=(-s --connect-timeout 5 --max-time 15 -D - -o /dev/null)
[ -n "$resolve" ] && args+=(--resolve "$resolve")
# shellcheck disable=SC2206
[ -n "$opts" ] && args+=($opts)
curl "${args[@]}" "$url" || true
EOF
}

health_checks() {
  local out code
  out="$(http_get /)"; code="$(head -1 <<<"$out")"
  echo "首页 HTTP $code"
  [[ "$code" == "200" ]] || fail_with_rollback_hint "健康检查失败：首页 HTTP $code"

  out="$(http_get /healthz)"; code="$(head -1 <<<"$out")"
  echo "/healthz HTTP $code"
  [[ "$code" == "200" ]] || fail_with_rollback_hint "健康检查失败：/healthz HTTP $code"

  # ：#1392 的 expose_php=Off 只在 web PHP 进程重启后生效，而发布不重启 web；这里兜住「配置没生效」。
  # 回滚代码解决不了运行时配置问题，所以不走 fail_with_rollback_hint。
  local headers powered
  headers="$(http_headers /healthz)"
  [[ -n "$headers" ]] || { echo "健康检查失败：取不到 /healthz 的响应头" >&2; exit 1; }
  powered="$(grep -i '^x-powered-by:' <<<"$headers" | tr -d '\r' || true)"
  if [[ -n "$powered" ]]; then
    echo "健康检查失败：响应头暴露 PHP 版本（$powered）。" >&2
    echo "检查 compose 是否把仓库 docker/common/php/php.ini 挂成 conf.d/zz-app.ini（含 expose_php=Off），然后重启 web PHP 服务：" >&2
    echo "   $DEPLOY_SSH $DEPLOY_HOST 'cd $DEPLOY_COMPOSE_DIR && docker compose $DEPLOY_COMPOSE_ARGS restart $DEPLOY_PHP_SERVICE'" >&2
    exit 1
  fi
  echo "/healthz 响应头无 X-Powered-By"

  local status pending
  status="$(think migrate:status 2>&1)" || fail_with_rollback_hint "健康检查失败：migrate:status 执行失败"$'\n'"$status"
  # think-migration 的状态表每行以 up/down 开头，down = 未执行
  pending="$(grep -cE '^[[:space:]]*down[[:space:]]' <<<"$status" || true)"
  echo "migrate:status 未执行的迁移：$pending"
  [[ "$pending" == "0" ]] || fail_with_rollback_hint "健康检查失败：有 $pending 个迁移未执行"$'\n'"$(grep -E '^[[:space:]]*down[[:space:]]' <<<"$status")"

  # ：已安装内置插件的迁移记在各自的版本表里，migrate:status 看不到；--check 有待执行（或执行不了）即非零
  local plugin_status
  plugin_status="$(think plugin:migrate --check 2>&1 </dev/null)" || fail_with_rollback_hint "健康检查失败：已安装插件有未执行的迁移"$'\n'"$plugin_status"
  echo "plugin:migrate --check："$'\n'"$plugin_status"

  out="$(http_get /admin/)"; code="$(head -1 <<<"$out")"
  local assets
  assets="$(tail -n +2 <<<"$out" | grep -c '/admin/assets/' || true)"
  echo "后台 /admin/ HTTP $code，含 /admin/assets/ 的行数 $assets"
  if [[ "$code" != "200" ]] || { [[ "$SKIP_ADMIN_UI" != "1" ]] && [[ "$assets" == "0" ]]; }; then
    fail_with_rollback_hint "后台健康检查失败"
  fi
}

dry_run() {
  require_vars
  local rev rev_short
  rev="$(git -C "$SRC_REPO" rev-parse HEAD)"
  rev_short="$(git -C "$SRC_REPO" rev-parse --short HEAD)"
  if [[ -n "$(git -C "$SRC_REPO" status --porcelain)" ]]; then
    echo "注意：工作区有未提交改动，dry-run 用 HEAD（$rev_short）构建预览；--apply 会拒绝执行。" >&2
  fi

  build "$rev"
  stage_runtime_config "$rev"

  echo "== dry-run：$rev_short → $DEPLOY_HOST:$DEPLOY_APP_DIR/ =="
  rsync -az --delete --itemize-changes "${RSYNC_SSH[@]}" \
    "${PROTECT_EXCLUDES[@]}" "${DEV_EXCLUDES[@]}" ${ADMIN_UI_PROTECT[@]+"${ADMIN_UI_PROTECT[@]}"} \
    --dry-run "$BUILD_DIR/" "$DEPLOY_HOST:$DEPLOY_APP_DIR/"
  # ：运行时配置单独同步（不带 --delete，不会动主机自有文件）
  echo "== dry-run：运行时配置 → $DEPLOY_HOST:$DEPLOY_CONFIG_DIR/ =="
  rsync -az --itemize-changes "${RSYNC_SSH[@]}" --dry-run \
    "$RUNTIME_CONFIG_STAGE/" "$DEPLOY_HOST:$DEPLOY_CONFIG_DIR/"
  echo "== 以上为 dry-run，未对服务器做任何改动 =="

  report_missing_env_keys
}

worker_journal_read() {
  remote "$DEPLOY_CONFIG_DIR" <<'EOF'
set -euo pipefail
dir=$1
if [[ -f "$dir/.cmsai-workers-pending" ]]; then
  cat "$dir/.cmsai-workers-pending"
else
  printf '__CMSAI_NO_JOURNAL__\n'
fi
EOF
}

worker_journal_write() {
  local rev="$1" action="$2" phase="$3" content
  content="$(cmsai_worker_journal_render "$rev" "$action" "$phase")"
  remote "$DEPLOY_CONFIG_DIR" "$content" <<'EOF'
set -euo pipefail
dir=$1; content=$2
tmp="$dir/.cmsai-workers-pending.tmp"
printf '%s\n' "$content" >"$tmp"
mv -f "$tmp" "$dir/.cmsai-workers-pending"
EOF
}

worker_journal_clear() {
  remote "$DEPLOY_CONFIG_DIR" <<'EOF'
set -euo pipefail
rm -f "$1/.cmsai-workers-pending"
EOF
}

worker_journal_existing() {
  local raw parsed rev action phase
  local -a journal_fields
  if ! raw="$(worker_journal_read)"; then
    echo '读取 worker pending 台账失败，拒绝继续' >&2
    return 1
  fi
  if [[ "$raw" == __CMSAI_NO_JOURNAL__ ]]; then
    printf '\n'
    return 0
  fi
  parsed="$(cmsai_worker_journal_parse "$raw")" || return 1
  mapfile -t journal_fields <<<"$parsed"
  rev="${journal_fields[0]}"; action="${journal_fields[1]}"; phase="${journal_fields[2]}"
  printf '%s\n%s\n%s\n' "$rev" "$action" "$phase"
}

activate_workers() {
  local action="${1:?动作}" workers="${2:-$DEPLOY_WORKERS}" svc
  [[ "$action" == restart || "$action" == recreate ]] || return 1
  for svc in $workers; do
    remote "$DEPLOY_COMPOSE_DIR" "$DEPLOY_COMPOSE_ARGS" "$svc" "$action" <<'EOF' || return 1
set -euo pipefail
COMPOSE_DIR=$1; COMPOSE_ARGS=$2; SVC=$3; ACTION=$4
cd "$COMPOSE_DIR"
dc() { eval "docker compose $COMPOSE_ARGS \"\$@\""; }
if [[ "$ACTION" == recreate ]]; then
  dc up -d --no-deps --force-recreate "$SVC"
elif [[ -z "$(dc ps -q "$SVC" 2>/dev/null)" ]]; then
  # ：服务已定义但从未创建（operator 预同步了新版 workers.yml，激活退化为 restart）时，
  # docker compose restart 对未创建的服务退出 0 且不建容器；这里改走幂等的 up -d --no-deps 把它创建出来。
  dc up -d --no-deps "$SVC"
else
  dc restart "$SVC"
fi
dc ps --status running --services | grep -qx "$SVC"
EOF
  done
}

apply() {
  require_vars
  check_clean_workspace
  preflight_workers || { echo "发布前 worker 预检失败，未写入目标主机" >&2; exit 1; }

  local rev rev_short
  rev="$(git -C "$SRC_REPO" rev-parse HEAD)"
  rev_short="$(git -C "$SRC_REPO" rev-parse --short HEAD)"

  remote "$DEPLOY_APP_DIR/.env" <<<'test -f "$1"' || { echo "服务器缺少 $DEPLOY_APP_DIR/.env，先手工建好再发布" >&2; exit 1; }

  build "$rev"
  stage_runtime_config "$rev"

  local before_shas after_shas changed live_rev same_commit journal_state journal_action activation_action
  before_shas="$(host_runtime_config_shas)"
  after_shas="$(cmsai_runtime_config_manifest "$RUNTIME_CONFIG_STAGE")"
  changed="$(runtime_config_changes "$before_shas" "$after_shas")"
  live_rev="$(remote "$DEPLOY_APP_DIR/REVISION" <<<'cut -d" " -f1 "$1" 2>/dev/null || true')"
  [[ "$live_rev" == "$rev" ]] && same_commit=1 || same_commit=0
  if ! journal_state="$(worker_journal_existing)"; then
    echo '读取 worker pending 台账失败，拒绝继续' >&2
    exit 1
  fi
  journal_action=""
  if [[ -n "$journal_state" ]]; then
    mapfile -t journal_fields < <(printf '%s\n' "$journal_state")
    [[ "${journal_fields[0]}" == "$rev" && "${journal_fields[2]}" == apply ]] || {
      echo '已有 pending 台账与本次 apply 不匹配，拒绝覆盖' >&2
      exit 1
    }
    journal_action="${journal_fields[1]}"
  fi
  if ! activation_action="$(cmsai_worker_activation_action "$journal_action" "$changed" "$same_commit")"; then
    echo '计算 worker 激活动作失败，拒绝继续' >&2
    exit 1
  fi
  if [[ "$activation_action" != skip ]]; then
    worker_journal_write "$rev" "$activation_action" apply
  fi

  backup_database "$rev_short"

  if [[ "$live_rev" == "$rev" ]]; then
    echo "== 线上已是 $rev_short（重发同一提交），保留 $DEPLOY_PREV_DIR/ 里的上一版，不覆盖 =="
  else
    echo "== 备份服务器当前代码 → $DEPLOY_PREV_DIR/ =="
    remote "$DEPLOY_APP_DIR" "$DEPLOY_PREV_DIR" <<<'mkdir -p "$2" && rsync -a --delete --exclude=/runtime/ "$1/" "$2/"'
  fi

  echo "== 发布 $rev_short → $DEPLOY_HOST:$DEPLOY_APP_DIR/ =="
  rsync -az --delete --itemize-changes "${RSYNC_SSH[@]}" \
    "${PROTECT_EXCLUDES[@]}" "${DEV_EXCLUDES[@]}" ${ADMIN_UI_PROTECT[@]+"${ADMIN_UI_PROTECT[@]}"} \
    "$BUILD_DIR/" "$DEPLOY_HOST:$DEPLOY_APP_DIR/"
  remote "$DEPLOY_APP_DIR/REVISION" "$rev" <<<'echo "$2 $(date -Iseconds)" >"$1"'

  # ：运行时配置（php.ini / Caddy / fpm 池 / nginx 模板 / workers.yml）随发布同步到 DEPLOY_CONFIG_DIR。
  echo "== 同步运行时配置 → $DEPLOY_HOST:$DEPLOY_CONFIG_DIR/ =="
  sync_runtime_config || fail_with_rollback_hint "运行时配置同步失败"
  verify_runtime_config || fail_with_rollback_hint "运行时配置校验失败（主机文件与本次提交不一致）"
  if [[ -n "$changed" ]]; then
    echo "== 运行时配置有变化（进程启动时读取，发布不重启 web）："$'\n'"$changed"
  else
    echo "运行时配置与上一版相同"
  fi

  echo "== think clear =="
  think clear </dev/null || fail_with_rollback_hint "think clear 失败（代码已同步、REVISION 已写）"

  echo "== migrate:run =="
  think migrate:run </dev/null || fail_with_rollback_hint "migrate:run 失败"

  # ：内置插件随代码带来的新迁移（只对已安装的插件执行；核心迁移之后跑，插件表可能依赖核心表）
  echo "== plugin:migrate =="
  think plugin:migrate </dev/null || fail_with_rollback_hint "plugin:migrate 失败（核心迁移已执行）"

  echo "== config:cache-bump / cache:bump-shapes =="
  think config:cache-bump </dev/null || fail_with_rollback_hint "config:cache-bump 失败（迁移已执行，配置缓存版本未递增）"
  think cache:bump-shapes </dev/null || fail_with_rollback_hint "cache:bump-shapes 失败（迁移已执行）"

  if [[ "$activation_action" == recreate || "$activation_action" == restart ]]; then
    echo "== worker 激活：$activation_action =="
    activate_workers "$activation_action" || fail_with_rollback_hint "worker 激活失败"
  else
    echo '== worker 激活：skip（同提交、无运行时配置变化、无 pending 台账） =='
  fi

  echo "== 健康检查 =="
  health_checks
  if [[ "$activation_action" != skip ]]; then
    worker_journal_clear || { echo '清理 worker pending 台账失败' >&2; exit 1; }
  fi
  echo "== 发布完成：$rev_short =="
}

rollback() {
  require_vars
  local prev_rev before_shas after_shas changed journal_state activation_action journal_rev journal_action journal_phase
  local target_has_member rollback_workers services queue_registry
  prev_rev="$(remote "$DEPLOY_PREV_DIR/REVISION" <<<'cut -d" " -f1 "$1" 2>/dev/null || true')"
  [[ "$prev_rev" =~ ^[0-9a-f]{40}$ ]] || { echo "上一版 REVISION 不可解析：$prev_rev" >&2; exit 1; }
  git -C "$SRC_REPO" cat-file -e "$prev_rev^{commit}" 2>/dev/null || {
    echo "本地无法解析上一版提交 $prev_rev，请先 fetch；回滚未写入主机" >&2
    exit 1
  }

  # （审核 P1-1）：回滚目标是否含「会员 AI 队列」由目标提交决定，不能只看当前仓库。
  # QueueRegistry 的 ai.task.member 是唯一权威标记：目标含该队列 → 回滚后必须激活 queue-ai-member；
  # 目标不含 → 才允许停 queue-ai-member 并保留兼容消费者。读不到目标代码时，在任何写入前拒绝。
  if ! queue_registry="$(git -C "$SRC_REPO" show "$prev_rev:app/common/service/queue/QueueRegistry.php" 2>/dev/null)"; then
    echo "无法读取目标提交 $prev_rev 的 app/common/service/queue/QueueRegistry.php，无法判别回滚后需要的 worker 角色；回滚未写入主机" >&2
    echo "请先 git fetch 使该提交的代码可在本地解析，再重试。" >&2
    exit 1
  fi
  if grep -q 'ai.task.member' <<<"$queue_registry"; then
    target_has_member=1
  else
    target_has_member=0
  fi

  # 目标含新角色时，回滚后必须激活 queue-ai-member（restart/up -d），不能停它；缺它也要一并预检。
  rollback_workers="$ROLLBACK_WORKERS"
  if [[ "$target_has_member" == 1 && " $rollback_workers " != *" queue-ai-member "* ]]; then
    rollback_workers="$rollback_workers queue-ai-member"
  fi

  # ：回滚前只读预检——目标编排必须仍定义要激活的角色/服务；
  # 缺服务要在任何 stop/rsync/restore 之前拦截（避免写完代码、停完容器后才在 activate 阶段失败）。
  # 服务清单只读一次，预检与下面的停容器判断共用。
  services="$(compose_services)" || {
    echo "目标编排无法解析（docker compose config --services 失败），拒绝继续" >&2
    exit 1
  }
  preflight_workers "$rollback_workers" ROLLBACK_WORKERS "$services" || { echo "回滚 worker 预检失败，未写入目标主机" >&2; exit 1; }

  WORK_DIR="$(mktemp -d)"
  stage_runtime_config "$prev_rev"
  # ：回滚保留目标当前 workers.yml（仍含 queue-ai-member 定义），只回滚代码；旧代码不激活该角色。
  # 若把 workers.yml 回滚成旧版（无 queue-ai-member），而目标 compose 仍是新版 extends: queue-ai-member，
  # 整个 compose 解析会失败。sync_runtime_config 不带 --delete，删掉 stage 里的 workers.yml 后主机上的新版会保留。
  rm -f "$RUNTIME_CONFIG_STAGE/common/workers.yml"
  sed -i '\|  common/workers.yml$|d' "$RUNTIME_CONFIG_STAGE/RUNTIME-CONFIG"
  before_shas="$(host_runtime_config_shas)"
  # after_shas 改从回滚后的 RUNTIME-CONFIG 读取（已去掉 workers.yml 行），不能再跑 cmsai_runtime_config_manifest——
  # 它会按 CMSAI_RUNTIME_CONFIG_PATHS 重新 sha256sum 已删除的 workers.yml，从而非零退出。
  after_shas="$(sed -e '/^#/d' "$RUNTIME_CONFIG_STAGE/RUNTIME-CONFIG")"
  changed="$(runtime_config_changes "$before_shas" "$after_shas")"
  if ! journal_state="$(worker_journal_existing)"; then
    echo '读取 worker pending 台账失败，拒绝继续' >&2
    exit 1
  fi
  if [[ -n "$journal_state" ]]; then
    mapfile -t journal_fields < <(printf '%s\n' "$journal_state")
    journal_rev="${journal_fields[0]}"
    journal_action="${journal_fields[1]}"
    journal_phase="${journal_fields[2]}"
    if [[ "$journal_phase" == rollback ]]; then
      [[ "$journal_rev" == "$prev_rev" ]] || {
        echo '已有 rollback 台账与本次 rollback 不匹配，拒绝覆盖' >&2
        exit 1
      }
      activation_action="$journal_action"
    elif [[ "$journal_phase" == apply ]]; then
      echo "== 将未完成的 apply 台账转换为 rollback（$journal_rev → $prev_rev） =="
      if [[ "$journal_action" == recreate ]]; then
        activation_action=recreate
      else
        if ! activation_action="$(cmsai_worker_activation_action '' "$changed" 0)"; then
          echo '计算 rollback 激活动作失败，拒绝继续' >&2
          exit 1
        fi
      fi
      worker_journal_write "$prev_rev" "$activation_action" rollback
    else
      echo '已有 pending 台账阶段非法，拒绝覆盖' >&2
      exit 1
    fi
  else
    if ! activation_action="$(cmsai_worker_activation_action '' "$changed" 0)"; then
      echo '计算 rollback 激活动作失败，拒绝继续' >&2
      exit 1
    fi
    worker_journal_write "$prev_rev" "$activation_action" rollback
  fi

  if [[ "$target_has_member" == 0 ]]; then
    # /#2031（审核 P1-2）：旧版目标没有 queue-ai-member 角色，回滚后其启动命令会非 0 退出导致
    # crash-loop，必须停掉容器（保留编排定义）。仅「目标编排没定义该服务」可忽略；服务已定义但
    # dc stop/SSH 非零（容器可能仍在运行）必须失败并保留台账，不能吞掉后继续同步旧代码。
    if grep -qxF 'queue-ai-member' <<<"$services"; then
      remote "$DEPLOY_COMPOSE_DIR" "$DEPLOY_COMPOSE_ARGS" <<'EOF' || fail_with_rollback_hint "回滚时停止 queue-ai-member 失败（容器可能仍在运行），台账已保留供重试"
COMPOSE_DIR=$1; COMPOSE_ARGS=$2
dc() { (cd "$COMPOSE_DIR" && eval "docker compose $COMPOSE_ARGS \"\$@\""); }
dc stop queue-ai-member
EOF
    else
      echo 'queue-ai-member 未在目标编排定义，跳过停止'
    fi
  fi

  echo "== 回滚代码：$DEPLOY_PREV_DIR/ → $DEPLOY_HOST:$DEPLOY_APP_DIR/ =="
  remote "$DEPLOY_PREV_DIR" "$DEPLOY_APP_DIR" <<<'test -d "$1" || { echo "没有上一版：$1" >&2; exit 1; }; rsync -a --delete --exclude=/.env --exclude=/runtime/ "$1/" "$2/"'
  sync_runtime_config || { echo '回滚运行时配置同步失败' >&2; exit 1; }
  verify_runtime_config || { echo '回滚运行时配置校验失败' >&2; exit 1; }
  activate_workers "$activation_action" "$rollback_workers" || { echo '回滚 worker 激活失败' >&2; exit 1; }
  worker_journal_clear || { echo '清理 worker pending 台账失败' >&2; exit 1; }
  echo "== 代码与运行时配置回滚完成（数据库未动） =="
  print_db_restore_hint
}

# ：只读校验——部署主机上的运行时配置是否与某个提交（默认 HEAD）同源。两台主机通用，
# official 那套手工发布流程（docker 需 sudo）也用它做发布后核对。不一致即非零退出。
check_config() {
  require_vars
  local rev
  rev="$(git -C "$SRC_REPO" rev-parse "HEAD^{commit}")"
  WORK_DIR="$(mktemp -d)"
  stage_runtime_config "$rev"
  echo "== 校验 $DEPLOY_HOST:$DEPLOY_CONFIG_DIR/ 的运行时配置 = ${rev:0:9} =="
  if ! verify_runtime_config; then
    echo "运行时配置与该提交不一致（上列 FAILED 的文件）；release.sh --apply 会覆盖它们。" >&2
    exit 1
  fi
  echo "== 一致：${#CMSAI_RUNTIME_CONFIG_PATHS[@]} 个文件 SHA 与 ${rev:0:9} 相同 =="
}

if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then
  case "$MODE" in
    --apply) apply ;;
    --rollback) rollback ;;
    --check-config) check_config ;;
    *) dry_run ;;
  esac
fi
