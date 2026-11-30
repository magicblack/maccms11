#!/usr/bin/env bash
# ：官方安全更新的宿主侧最小权限执行器（协议 §9、§11、§13）。
#
# 只消费服务端已验签的受限任务行；不接受 URL/路径/shell/compose 参数。Web/queue/scheduler
# 进程不调用本脚本，也没有 docker socket。执行前用 `think update:task verify` 重新验签/复核授权，
# 解包前做路径穿越/链接/超限检查，迁移前备份数据库，切换用 `current` 符号链接原子替换。
#
#   update-executor.sh --once            执行一个排队任务
#   update-executor.sh --status          打印当前版本与最近任务
#   update-executor.sh --rollback <id>   切回上一版（数据库不自动回滚）
#
# 配置见 update-executor.env.example；必填变量缺失直接退出。
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
load_env() {
    local file="${UPDATE_EXECUTOR_ENV:-$SCRIPT_DIR/update-executor.env}" key value
    [[ -f "$file" ]] || return 0
    while IFS= read -r line || [[ -n "$line" ]]; do
        [[ "$line" =~ ^[[:space:]]*([A-Z_][A-Z0-9_]*)=(.*)$ ]] || continue
        key="${BASH_REMATCH[1]}"
        value="${BASH_REMATCH[2]}"
        value="${value%\"}"; value="${value#\"}"; value="${value%\'}"; value="${value#\'}"
        [[ -n "${!key+x}" ]] || printf -v "$key" '%s' "$value"
    done <"$file"
}
load_env

COMPOSE_DIR="${COMPOSE_DIR:-}"
COMPOSE_ARGS="${COMPOSE_ARGS:-}"
APP_SERVICE="${APP_SERVICE:-app}"
MYSQL_SERVICE="${MYSQL_SERVICE:-mysql}"
SERVICES="${SERVICES:-app queue queue-db queue-data scheduler}"
# 需要校验 VERSION 的角色；nginx 等只挂 public 的纯网关不在此列。
VERSION_SERVICES="${VERSION_SERVICES:-$SERVICES}"
APP_DIR="${APP_DIR:-}"
RELEASES_DIR="${RELEASES_DIR:-}"
BACKUP_DIR="${BACKUP_DIR:-}"
HEALTH_URL="${HEALTH_URL:-}"
HEALTH_CURL_OPTS="${HEALTH_CURL_OPTS:-}"
EXECUTOR_ID="${EXECUTOR_ID:-$(hostname)}"
HEARTBEAT_PID=""
RUNTIME="${RUNTIME:-frankenphp}"
UPDATE_TRUST_ROOT_PATH="${UPDATE_TRUST_ROOT_PATH:-}"
UPDATE_PINNED_ROOTS="${UPDATE_PINNED_ROOTS:-}"
UPDATE_CONFIRM_VERSION="${UPDATE_CONFIRM_VERSION:-}"
HEARTBEAT_SECONDS="${HEARTBEAT_SECONDS:-60}"
HEALTH_RETRIES="${HEALTH_RETRIES:-30}"

die() { echo "update-executor: $*" >&2; exit 2; }
require_vars() {
    local missing=() v
    for v in COMPOSE_DIR APP_DIR RELEASES_DIR BACKUP_DIR HEALTH_URL; do
        [[ -n "${!v:-}" ]] || missing+=("$v")
    done
    ((${#missing[@]} == 0)) || die "缺少必填变量：${missing[*]}"
}
[[ $# -ge 1 ]] || die "用法：$0 --once|--status|--rollback <task_id>"

COMPOSE_CMD=(docker compose --project-directory "$COMPOSE_DIR")
# shellcheck disable=SC2206
if [[ -n "$COMPOSE_ARGS" ]]; then
    # shellcheck disable=SC2206
    COMPOSE_CMD+=($COMPOSE_ARGS)
fi
dc() { "${COMPOSE_CMD[@]}" "$@"; }
think() {
    dc exec -T \
        -e "UPDATE_RUNTIME=$RUNTIME" \
        -e "UPDATE_TRUST_ROOT_PATH=$UPDATE_TRUST_ROOT_PATH" \
        -e "UPDATE_PINNED_ROOTS=$UPDATE_PINNED_ROOTS" \
        -e "UPDATE_CONFIRM_VERSION=$UPDATE_CONFIRM_VERSION" \
        "$APP_SERVICE" php /srv/cmsai/think "$@"
}
run_think() {
    dc run --rm --no-deps \
        -v "$RELEASES_DIR:$RELEASES_DIR" \
        -e "UPDATE_RUNTIME=$RUNTIME" \
        -e "UPDATE_TRUST_ROOT_PATH=$UPDATE_TRUST_ROOT_PATH" \
        -e "UPDATE_PINNED_ROOTS=$UPDATE_PINNED_ROOTS" \
        -e "UPDATE_CONFIRM_VERSION=$UPDATE_CONFIRM_VERSION" \
        -e "UPDATE_DOWNLOAD_DIR=${DOWNLOAD_DIR:-$RELEASES_DIR/.downloads}" \
        "$APP_SERVICE" php /srv/cmsai/think "$@"
}
kv() { sed -n "s/^$1=//p" "$2" | head -n1; }
timestamp() { date +%Y%m%d-%H%M%S; }

current_target() { readlink -f "$APP_DIR" 2>/dev/null || true; }

switch_to() {
    local target=$1 tmp="$APP_DIR.switch.$$"
    [[ -d "$target" ]] || die "目标版本目录不存在：$target"
    ln -sfn "$target" "$tmp"
    mv -Tf "$tmp" "$APP_DIR"
    # compose 的 bind mount 在容器创建时解析；restart 不会换挂载，必须 force-recreate。
    # shellcheck disable=SC2086
    dc up -d --no-deps --force-recreate $SERVICES >/dev/null
}

health_check() {
    local expected=$1 i code version
    for ((i = 1; i <= HEALTH_RETRIES; i++)); do
        # shellcheck disable=SC2086
        code=$(curl -fsS -o /dev/null -w '%{http_code}' $HEALTH_CURL_OPTS "$HEALTH_URL" 2>/dev/null || true)
        [[ "$code" == "200" ]] && break
        sleep 2
    done
    [[ "$code" == "200" ]] || return 1

    local status pending
    status=$(think migrate:status 2>&1) || return 1
    pending=$(grep -cE '^[[:space:]]*down[[:space:]]' <<<"$status" || true)
    [[ "$pending" == "0" ]] || { echo "有 $pending 个迁移未执行" >&2; return 1; }
    think plugin:migrate --check </dev/null >/dev/null || return 1

    for service in $VERSION_SERVICES; do
        version=$(dc exec -T "$service" sh -c 'cat /srv/cmsai/VERSION 2>/dev/null || echo dev' 2>/dev/null | tr -d '\r\n')
        [[ "$version" == "$expected" ]] || { echo "服务 $service 版本 $version != $expected" >&2; return 1; }
    done
    return 0
}

backup_database() {
    local version=$1 file="$BACKUP_DIR/db-$1-$(timestamp).sql.gz"
    mkdir -p "$BACKUP_DIR"
    dc exec -T "$MYSQL_SERVICE" sh -c 'exec mysqldump --single-transaction -uroot -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"' \
        </dev/null | gzip >"$file"
    [[ -s "$file" ]] || return 1
    gzip -t "$file" || return 1
    echo "$file"
}

fail_task() {
    local code=$1 message=${2:-}
    echo "update-executor: 失败 $code $message" >&2
    if [[ "${SWITCHED:-0}" == "1" && -n "${PREVIOUS_TARGET:-}" ]]; then
        echo "update-executor: 切回上一版 $PREVIOUS_TARGET" >&2
        switch_to "$PREVIOUS_TARGET" || true
        think update:task fail --task="$TASK_ID" --error=update_rollback_required --actor="$EXECUTOR_ID" || true
    else
        think update:task fail --task="$TASK_ID" --error="$code" --actor="$EXECUTOR_ID" || true
    fi
    exit 1
}

run_once() {
    require_vars
    mkdir -p "$RELEASES_DIR" "$BACKUP_DIR"

    local claim="$RELEASES_DIR/.claim.$$"
    think update:task claim --executor="$EXECUTOR_ID" >"$claim" 2>/dev/null || { rm -f "$claim"; die "claim 失败"; }
    if grep -q '^NONE=1$' "$claim"; then
        rm -f "$claim"
        echo "没有排队任务"
        return 0
    fi
    TASK_ID=$(kv TASK_ID "$claim")
    VERSION=$(kv VERSION "$claim")
    CHANNEL=$(kv CHANNEL "$claim")
    ARTIFACT_SHA=$(kv ARTIFACT_SHA256 "$claim")
    MANIFEST_SHA=$(kv MANIFEST_SHA256 "$claim")
    rm -f "$claim"
    [[ -n "$TASK_ID" && -n "$VERSION" ]] || die "claim 输出不完整"

    echo "== 任务 $TASK_ID：$CHANNEL $VERSION =="
    heartbeat_loop() {
        while sleep "$HEARTBEAT_SECONDS"; do
            think update:task heartbeat --task="$TASK_ID" --executor="$EXECUTOR_ID" >/dev/null 2>&1 || true
        done
    }
    heartbeat_loop &
    HEARTBEAT_PID=$!
    trap 'kill "${HEARTBEAT_PID:-}" 2>/dev/null || true' EXIT

    local verify="$RELEASES_DIR/.verify.$$"
    think update:task verify --task="$TASK_ID" >"$verify" 2>/dev/null || { rm -f "$verify"; fail_task update_signature_invalid "verify"; }
    local verified_version artifact_url artifact_sha artifact_size artifact_format
    verified_version=$(kv VERIFIED_VERSION "$verify")
    artifact_url=$(kv ARTIFACT_URL "$verify")
    artifact_sha=$(kv ARTIFACT_SHA256 "$verify")
    artifact_size=$(kv ARTIFACT_SIZE "$verify")
    artifact_format=$(kv ARTIFACT_FORMAT "$verify")
    rm -f "$verify"
    [[ "$verified_version" == "$VERSION" && "$artifact_sha" == "$ARTIFACT_SHA" ]] || fail_task update_signature_invalid "version/sha mismatch"
    echo "== 复核通过：$verified_version $artifact_format $artifact_size B =="

    # 取消检查：切换点之前（尚未迁移/替换 current）允许停止。
    local state
    state=$(think update:task show --task="$TASK_ID" | kv STATUS /dev/stdin)
    if [[ "$state" == "cancel_requested" ]]; then
        think update:task ack-cancel --task="$TASK_ID" --actor="$EXECUTOR_ID" >/dev/null
        echo "已取消（切换点之前）"
        return 0
    fi

    local download_dir="$RELEASES_DIR/.downloads"
    mkdir -p "$download_dir"
    local artifact="$download_dir/artifact.$VERSION.$artifact_format"
    if [[ -f "$artifact" ]] && [[ "$(sha256sum "$artifact" | awk '{print $1}')" == "$artifact_sha" ]]; then
        echo "== 使用已校验的暂存制品 $artifact =="
    else
        echo "== 下载并校验制品 =="
        run_think update:task download --task="$TASK_ID" >/dev/null || fail_task update_artifact_hash_mismatch "download"
        artifact="$download_dir/artifact.$VERSION.$artifact_format"
        [[ -f "$artifact" ]] || fail_task update_artifact_hash_mismatch "download missing"
        [[ "$(sha256sum "$artifact" | awk '{print $1}')" == "$artifact_sha" ]] || fail_task update_artifact_hash_mismatch "sha256"
    fi

    local staging="$RELEASES_DIR/$VERSION.staging" final="$RELEASES_DIR/$VERSION"
    rm -rf "$staging" "$final.tmp"
    echo "== 解包到 $staging =="
    run_think update:task extract --archive="$artifact" --dest="$staging" >/dev/null || fail_task update_install_failed "extract"
    [[ -f "$staging/VERSION" ]] || fail_task update_install_failed "artifact missing VERSION"
    [[ "$(tr -d '\r\n' <"$staging/VERSION")" == "$VERSION" ]] || fail_task update_install_failed "artifact VERSION mismatch"
    [[ ! -e "$final" ]] || fail_task update_install_failed "version directory already exists"
    mv "$staging" "$final"

    state=$(think update:task show --task="$TASK_ID" | kv STATUS /dev/stdin)
    if [[ "$state" == "cancel_requested" ]]; then
        think update:task ack-cancel --task="$TASK_ID" --actor="$EXECUTOR_ID" >/dev/null
        rm -rf "$final"
        echo "已取消（迁移/切换之前）"
        return 0
    fi

    local backup
    backup=$(backup_database "$VERSION") || fail_task update_install_failed "backup"
    echo "== 数据库备份：$backup =="

    echo "== 在暂存版本执行迁移 =="
    CMSAI_APP_DIR="$final" dc run --rm --no-deps "$APP_SERVICE" php /srv/cmsai/think migrate:run </dev/null >/dev/null \
        || fail_task update_install_failed "migrate"
    CMSAI_APP_DIR="$final" dc run --rm --no-deps "$APP_SERVICE" php /srv/cmsai/think plugin:migrate </dev/null >/dev/null \
        || fail_task update_install_failed "plugin-migrate"

    PREVIOUS_TARGET=$(current_target)
    echo "$PREVIOUS_TARGET" >"$RELEASES_DIR/.previous"
    echo "== 切换到 $final（上一版 $PREVIOUS_TARGET） =="
    SWITCHED=1
    switch_to "$final" || fail_task update_install_failed "switch"

    echo "== 健康检查与角色版本 =="
    health_check "$VERSION" || fail_task update_install_failed "health"
    think update:task finish --task="$TASK_ID" --actor="$EXECUTOR_ID" >/dev/null
    echo "== 安装完成：$VERSION =="
}

rollback_task() {
    require_vars
    local task_id=$1 previous
    previous=$(cat "$RELEASES_DIR/.previous" 2>/dev/null || true)
    [[ -n "$previous" && -d "$previous" ]] || die "没有可回滚的上一版"
    local version
    version=$(tr -d '\r\n' <"$previous/VERSION")
    echo "== 回滚到 $previous =="
    switch_to "$previous" || die "切换失败"
    health_check "$version" || die "回滚后健康检查失败"
    think update:task rollback --task="$task_id" --actor="$EXECUTOR_ID" >/dev/null
    echo "== 代码回滚完成；数据库未自动回滚 =="
}

status() {
    require_vars
    echo "COMPOSE_DIR=$COMPOSE_DIR"
    echo "APP_DIR=$APP_DIR -> $(current_target)"
    if [[ -f "$APP_DIR/VERSION" ]]; then
        echo "VERSION=$(tr -d '\r\n' <"$APP_DIR/VERSION")"
    fi
    think update:task list --limit="${1:-10}" 2>/dev/null || true
}

case "$1" in
    --once) run_once ;;
    --rollback) [[ -n "${2:-}" ]] || die "--rollback 需要 task_id"; rollback_task "$2" ;;
    --status) status "${2:-10}" ;;
    *) die "未知参数：$1" ;;
esac
