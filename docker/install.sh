#!/usr/bin/env bash
# cmsai（maccms v11）安装与升级。在发布包根目录执行，说明见 README.md：
#
#   sudo bash docker/install.sh                                   安装（交互式询问域名、邮箱、后台账号）
#   sudo bash docker/install.sh --domain <域名> --email <邮箱> --admin <账号>
#   sudo bash docker/install.sh upgrade                           换上新版本代码后执行：备份数据库 → 迁移 → 刷新缓存 → 重启
#   sudo bash docker/install.sh status                            查看运行状态
#
# 用 FrankenPHP 一套（docker/frankenphp/compose.yml）。密钥自动生成，写在 CMSAI_SECRETS_DIR（权限 600），不打印。
# 重复执行是安全的：已有的密钥文件、.env、docker/.env 原样保留；已有管理员时不再新建。
#
# 退出码：0 成功；1 用法或前置条件；2 没装 Docker；3 端口被占用；4 内存不足；5 起站后检查不通过。
set -euo pipefail

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DATA_DIR="${CMSAI_DATA_DIR:-/var/lib/cmsai}"
LOG_DIR="${CMSAI_LOG_DIR:-/var/log/cmsai}"
SECRETS_DIR="${CMSAI_SECRETS_DIR:-/etc/cmsai}"
COMPOSE_ENV="$APP_DIR/docker/.env"
COMPOSE_FILE="$APP_DIR/docker/frankenphp/compose.yml"
IMAGE=cmsai-frankenphp:php8.3
S3_INIT_IMAGE=python:3.12-slim
S3_INIT_MINIO=minio==7.2.20
GUIDE="$APP_DIR/README.md"
# host 网络下各服务独占的端口：80/443 对外，其余只绑 127.0.0.1（docker/README.md「安全硬性要求」）。
PORTS=(80 443 3306 6379 7700 9000 9001)
MIN_MEM_MB=3400

say() { printf '\033[1;32m==>\033[0m %s\n' "$*"; }
warn() { printf '\033[1;33m注意：\033[0m%s\n' "$*" >&2; }
die() {
  local code=$1
  shift
  printf '\033[1;31m失败：\033[0m%s\n' "$*" >&2
  exit "$code"
}

dc() { docker compose --env-file "$COMPOSE_ENV" -f "$COMPOSE_FILE" "$@"; }
think() { dc exec -T app php /srv/cmsai/think "$@"; }

usage() { sed -n '2,13p' "$0"; }

# ---------------------------------------------------------------- 前置检查

need_root() {
  [[ $EUID -eq 0 ]] || die 1 "请在命令前加 sudo 再执行（安装要写 /etc、/var 下的目录）"
}

check_package() {
  [[ -f "$APP_DIR/vendor/autoload.php" && -f "$APP_DIR/think" ]] ||
    die 1 "$APP_DIR 不是完整的发布包（缺 vendor/ 或 think）。请用发布包，不要用源码仓库"
}

check_docker() {
  command -v docker >/dev/null 2>&1 || die 2 "找不到 docker 命令。先按指南「装 Docker」一节安装，见 $GUIDE 的「docker 命令找不到」"
  docker compose version >/dev/null 2>&1 || die 2 "找不到 docker compose 插件。按指南「装 Docker」一节重装，见 $GUIDE"
  docker info >/dev/null 2>&1 || die 2 "Docker 没有在运行：执行 systemctl start docker 后重试"
}

check_memory() {
  local mem_kb
  mem_kb="$(awk '/^MemTotal:/ {print $2}' /proc/meminfo)"
  if ((mem_kb / 1024 < MIN_MEM_MB)); then
    die 4 "内存只有 $((mem_kb / 1024)) MB，至少需要 4 GB（MySQL 缓冲池就占 2 GB）。见 $GUIDE 的「内存不够」"
  fi
}

check_disk() {
  local parent avail_kb
  parent="$(dirname "$DATA_DIR")"
  mkdir -p "$parent"
  avail_kb="$(df -Pk "$parent" | awk 'NR == 2 {print $4}')"
  ((avail_kb / 1024 / 1024 >= 10)) || warn "$parent 所在磁盘剩余不到 10 GB，装得上但很快会不够用"
}

stack_running() {
  [[ -f "$COMPOSE_ENV" ]] && [[ -n "$(dc ps -q --status running 2>/dev/null)" ]]
}

# 本站自己的容器已经在跑（重复执行安装）时端口当然被占着，不检查。
check_ports() {
  if stack_running; then
    say "本站容器已在运行，跳过端口检查"
    return
  fi
  local p busy=()
  for p in "${PORTS[@]}"; do
    if [[ -n "$(ss -ltnH "sport = :$p")" ]]; then
      busy+=("$p")
    fi
  done
  ((${#busy[@]} == 0)) && return
  echo "下面这些端口已经被别的程序占用：${busy[*]}" >&2
  local filter=""
  for p in "${busy[@]}"; do
    filter+="${filter:+ or }sport = :$p"
  done
  ss -ltnpH "( $filter )" >&2 || true
  die 3 "端口被占用，什么都没改。按 $GUIDE 的「80/443 被占用」处理后重新执行"
}

# ---------------------------------------------------------------- 参数与配置

DOMAIN=""
EMAIL=""
ADMIN=""

ask() {
  local prompt=$1 var=$2 default=${3:-}
  local value=""
  if [[ ! -t 0 ]]; then
    printf -v "$var" '%s' "$default"
    return
  fi
  read -r -p "$prompt${default:+（直接回车用 $default）}：" value
  printf -v "$var" '%s' "${value:-$default}"
}

valid_domain() {
  [[ "$1" =~ ^([A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z0-9-]{2,63}$ ]] || [[ "$1" =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]]
}

env_value() {
  sed -n "s/^[[:space:]]*$2[[:space:]]*=[[:space:]]*//p" "$1" | tail -1
}

collect_inputs() {
  if [[ -f "$COMPOSE_ENV" ]]; then
    local old_domain old_email
    old_domain="$(env_value "$COMPOSE_ENV" SITE_DOMAIN)"
    old_email="$(env_value "$COMPOSE_ENV" ACME_EMAIL)"
    if [[ -n "$DOMAIN" && "$DOMAIN" != "$old_domain" ]]; then
      warn "已安装过（docker/.env 里的域名是 $old_domain），沿用它，忽略 --domain $DOMAIN"
    fi
    DOMAIN="$old_domain"
    EMAIL="$old_email"
  fi
  [[ -n "$DOMAIN" ]] || ask "网站域名（例如 www.example.com，还没有域名就填服务器公网 IP）" DOMAIN
  [[ -n "$EMAIL" ]] || ask "你的邮箱（申请 HTTPS 证书用，证书快过期时会收到提醒）" EMAIL
  [[ -n "$ADMIN" ]] || ask "后台管理员账号" ADMIN admin
  valid_domain "$DOMAIN" || die 1 "域名格式不对：「$DOMAIN」。只写域名本身，不要带 http:// 和 /"
  [[ "$EMAIL" =~ ^[^@[:space:]]+@[^@[:space:]]+\.[^@[:space:]]+$ ]] || die 1 "邮箱格式不对：「$EMAIL」"
  [[ "$ADMIN" =~ ^[A-Za-z0-9_]{3,32}$ ]] || die 1 "管理员账号只能用 3-32 位字母、数字、下划线：「$ADMIN」"
}

rand_hex() { od -An -N"$1" -tx1 /dev/urandom | tr -d ' \n'; }

# 写一个只有 root 能读的文件（已存在就不动，保证重复执行不换密钥）。
write_secret_file() {
  local file=$1 content=$2
  if [[ -f "$file" ]]; then
    return
  fi
  (umask 077 && printf '%s\n' "$content" >"$file")
}

write_secrets() {
  install -d -m 700 "$SECRETS_DIR"
  write_secret_file "$SECRETS_DIR/mysql.env" "MYSQL_ROOT_PASSWORD=$(rand_hex 16)
MYSQL_DATABASE=cmsai
MYSQL_USER=cmsai
MYSQL_PASSWORD=$(rand_hex 16)"
  write_secret_file "$SECRETS_DIR/rustfs.env" "RUSTFS_ACCESS_KEY=cmsairoot$(rand_hex 4)
RUSTFS_SECRET_KEY=$(rand_hex 20)
RUSTFS_VOLUMES=/data
RUSTFS_OBS_LOG_DIRECTORY=/logs
RUSTFS_ADDRESS=127.0.0.1:9000
RUSTFS_CONSOLE_ADDRESS=127.0.0.1:9001"
  write_secret_file "$SECRETS_DIR/rustfs-app.env" "RUSTFS_APP_ACCESS_KEY=cmsaiapp$(rand_hex 4)
RUSTFS_APP_SECRET_KEY=$(rand_hex 20)"
  write_secret_file "$SECRETS_DIR/meili.env" "MEILI_MASTER_KEY=$(rand_hex 16)"
  say "密钥文件：$SECRETS_DIR/（只有 root 能读，请连同数据库一起备份）"
}

write_compose_env() {
  [[ -f "$COMPOSE_ENV" ]] && return
  (umask 077 && cat >"$COMPOSE_ENV" <<EOF
# 由 docker/install.sh 生成。变量说明见 docker/env.example。
SITE_DOMAIN=$DOMAIN
ACME_EMAIL=$EMAIL
CMSAI_APP_DIR=$APP_DIR
CMSAI_DATA_DIR=$DATA_DIR
CMSAI_LOG_DIR=$LOG_DIR
CMSAI_SECRETS_DIR=$SECRETS_DIR
HTTP_PORT=80
EOF
  )
}

# 把 .example.env 里的「键 = 值」改成新值（两种写法都认，值只会是十六进制或 URL，不含 sed 特殊字符 |）。
set_env_key() {
  local file=$1 key=$2 value=$3
  grep -qE "^[[:space:]]*${key}[[:space:]]*=" "$file" || die 1 "$file 里没有 $key 这一项"
  sed -i -E "s|^[[:space:]]*${key}[[:space:]]*=.*$|$key = $value|" "$file"
}

write_app_env() {
  local file="$APP_DIR/.env"
  [[ -f "$file" ]] && return
  local tmp
  tmp="$(mktemp "$APP_DIR/.env.XXXXXX")"
  cp "$APP_DIR/.example.env" "$tmp"
  set_env_key "$tmp" APP_DEBUG false
  set_env_key "$tmp" DB_PASS "$(env_value "$SECRETS_DIR/mysql.env" MYSQL_PASSWORD)"
  set_env_key "$tmp" FILESYSTEM_S3_KEY "$(env_value "$SECRETS_DIR/rustfs-app.env" RUSTFS_APP_ACCESS_KEY)"
  set_env_key "$tmp" FILESYSTEM_S3_SECRET "$(env_value "$SECRETS_DIR/rustfs-app.env" RUSTFS_APP_SECRET_KEY)"
  set_env_key "$tmp" FILESYSTEM_S3_ENDPOINT "http://127.0.0.1:9000"
  set_env_key "$tmp" FILESYSTEM_S3_URL "https://$DOMAIN/storage"
  set_env_key "$tmp" MEILI_MASTER_KEY "$(env_value "$SECRETS_DIR/meili.env" MEILI_MASTER_KEY)"
  chmod 600 "$tmp"
  mv "$tmp" "$file"
  say "应用配置：$file"
}

make_dirs() {
  install -d "$DATA_DIR"/{mysql,valkey,meili,backups} "$LOG_DIR"/caddy
  # mysql 镜像以 uid 999 写慢查询日志；rustfs 镜像以 uid 10001 运行（docker/README.md「起站」）。
  install -d -o 999 -g 999 "$LOG_DIR/mysql"
  install -d -o 10001 -g 10001 "$DATA_DIR/rustfs" "$LOG_DIR/rustfs"
  install -d "$APP_DIR/runtime"
}

# ---------------------------------------------------------------- 起站

build_image() {
  say "构建运行镜像 $IMAGE（第一次要下载 PHP 扩展，约 3-10 分钟）"
  docker build -q -t "$IMAGE" "$APP_DIR/docker/frankenphp" >/dev/null
}

wait_healthy() {
  local svc=$1 limit=$2 cid status i
  for ((i = 0; i < limit; i += 5)); do
    cid="$(dc ps -q "$svc")"
    status="$(docker inspect -f '{{if .State.Health}}{{.State.Health.Status}}{{else}}{{.State.Status}}{{end}}' "$cid" 2>/dev/null || true)"
    [[ "$status" == healthy ]] && return 0
    sleep 5
  done
  dc logs --tail 30 "$svc" >&2 || true
  die 5 "$svc 在 $limit 秒内没有就绪（状态：${status:-未知}），上面是它最后的日志"
}

start_backing() {
  say "启动数据库、缓存、对象存储、搜索引擎"
  dc up -d mysql valkey rustfs meili
  local svc
  for svc in mysql valkey rustfs meili; do
    wait_healthy "$svc" 240
  done
}

init_object_storage() {
  say "初始化对象存储（建 bucket 与应用专用账号）"
  local args=(--rm --network host
    -e S3_ENDPOINT=127.0.0.1:9000 -e S3_BUCKET=cmsai
    -e "S3_ROOT_KEY=$(env_value "$SECRETS_DIR/rustfs.env" RUSTFS_ACCESS_KEY)"
    -e "S3_ROOT_SECRET=$(env_value "$SECRETS_DIR/rustfs.env" RUSTFS_SECRET_KEY)"
    -e "S3_APP_KEY=$(env_value "$SECRETS_DIR/rustfs-app.env" RUSTFS_APP_ACCESS_KEY)"
    -e "S3_APP_SECRET=$(env_value "$SECRETS_DIR/rustfs-app.env" RUSTFS_APP_SECRET_KEY)"
    -v "$APP_DIR/docker/s3-init.py:/s3-init.py:ro")
  [[ -n "${PIP_INDEX_URL:-}" ]] && args+=(-e "PIP_INDEX_URL=$PIP_INDEX_URL")
  docker run "${args[@]}" "$S3_INIT_IMAGE" sh -c \
    "pip install -q --disable-pip-version-check --root-user-action=ignore '$S3_INIT_MINIO' && python /s3-init.py" ||
    die 5 "对象存储初始化失败。下载 Python 包超时的话见 $GUIDE 的「国内服务器下载很慢」"
}

start_all() {
  say "启动网站与后台进程"
  dc up -d
  wait_healthy app 300
}

# 单引号里的变量由容器内的 sh 展开（root 口令只在容器环境变量里，不出现在宿主命令行）。
# shellcheck disable=SC2016
admin_count() {
  dc exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysql -uroot -N -B -e "SELECT COUNT(*) FROM admin" "$MYSQL_DATABASE"' | tr -d '[:space:]'
}

create_admin() {
  local n
  n="$(admin_count)"
  if [[ "$n" != "0" ]]; then
    say "已有 $n 个管理员，不再新建（忘记密码见 $GUIDE 的「忘记后台密码」）"
    return
  fi
  say "创建后台管理员 $ADMIN"
  think admin:create "$ADMIN" --generate
}

# 只检查 HTTPS 通不通（-k：证书可能还在申请、或者是 IP 用的内部证书），证书是否受信任单独提示。
check_site() {
  local url="https://$DOMAIN" resolve="$DOMAIN:443:127.0.0.1" code i
  for ((i = 0; i < 120; i += 5)); do
    code="$(curl -sk -o /dev/null -w '%{http_code}' --resolve "$resolve" "$url/healthz" || true)"
    [[ "$code" == 200 ]] && break
    sleep 5
  done
  [[ "$code" == 200 ]] || die 5 "$url/healthz 返回 $code。见 $GUIDE 的「证书签不下来」与「怎么看日志」"
  say "/healthz 200"
  code="$(curl -sk -o /dev/null -w '%{http_code}' --resolve "$resolve" "$url/admin/" || true)"
  [[ "$code" == 200 ]] || die 5 "$url/admin/ 返回 $code"
  if ! curl -fsS -o /dev/null --resolve "$resolve" "$url/healthz" 2>/dev/null; then
    warn "HTTPS 证书还不受浏览器信任。用 IP 安装时这是正常的；用域名安装时等几分钟再访问，仍不行就看 $GUIDE 里的「证书签不下来」"
  fi
}

# 安全硬性要求：除 80/443 外，所有服务只能监听 127.0.0.1。
check_loopback() {
  local exposed
  exposed="$(ss -ltnH | awk '{print $4}' | grep -E '^(0\.0\.0\.0|\*|\[::\]):(3306|33060|6379|7700|9000|9001)$' || true)"
  [[ -z "$exposed" ]] || die 5 "下面的端口对公网开放了，立即停站排查：$exposed"
  say "端口检查：数据库、缓存、对象存储、搜索引擎只监听 127.0.0.1"
}

do_install() {
  need_root
  check_package
  check_docker
  check_memory
  check_ports
  collect_inputs
  check_disk
  write_secrets
  write_compose_env
  write_app_env
  make_dirs
  build_image
  start_backing
  init_object_storage
  start_all
  say "建表并写入出厂数据（migrate:run）"
  think migrate:run
  create_admin
  check_site
  check_loopback
  cat <<EOF

安装完成。
  首页：https://$DOMAIN/
  后台：https://$DOMAIN/admin/   （账号 $ADMIN；口令就是上面「自动生成的口令」那一行，只显示这一次）
  代码：$APP_DIR    数据：$DATA_DIR    日志：$LOG_DIR    密钥：$SECRETS_DIR
EOF
}

# ---------------------------------------------------------------- 升级

# shellcheck disable=SC2016  # 同 admin_count：变量在容器内展开
backup_database() {
  local f
  f="$DATA_DIR/backups/cmsai-db-$(date +%Y%m%d%H%M%S).sql.gz"
  say "备份数据库 → $f"
  (umask 077 && dc exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysqldump -uroot --single-transaction --routines --triggers "$MYSQL_DATABASE"' </dev/null | gzip >"$f") ||
    { rm -f "$f"; die 5 "数据库备份失败，什么都没改"; }
  gzip -t "$f" || { rm -f "$f"; die 5 "数据库备份文件校验不通过，什么都没改"; }
}

do_upgrade() {
  need_root
  check_package
  check_docker
  [[ -f "$COMPOSE_ENV" ]] || die 1 "还没安装过（找不到 docker/.env）。全新安装请执行：sudo bash docker/install.sh"
  DOMAIN="$(env_value "$COMPOSE_ENV" SITE_DOMAIN)"
  stack_running || dc up -d mysql
  wait_healthy mysql 240
  backup_database
  build_image
  dc up -d
  wait_healthy app 300
  say "think clear → migrate:run → 刷新配置与缓存版本"
  think clear
  think migrate:run
  think config:cache-bump
  think cache:bump-shapes
  dc restart queue queue-db queue-data scheduler
  check_site
  check_loopback
  say "升级完成"
}

do_status() {
  check_docker
  [[ -f "$COMPOSE_ENV" ]] || die 1 "还没安装过（找不到 docker/.env）"
  DOMAIN="$(env_value "$COMPOSE_ENV" SITE_DOMAIN)"
  dc ps
  check_site
  check_loopback
}

# ---------------------------------------------------------------- 入口

CMD=install
while (($#)); do
  case "$1" in
    install|upgrade|status) CMD=$1; shift ;;
    --domain) DOMAIN="${2:-}"; shift 2 ;;
    --email) EMAIL="${2:-}"; shift 2 ;;
    --admin) ADMIN="${2:-}"; shift 2 ;;
    -h|--help) usage; exit 0 ;;
    *) usage >&2; die 1 "不认识的参数：$1" ;;
  esac
done

cd "$APP_DIR"
case "$CMD" in
  install) do_install ;;
  upgrade) do_upgrade ;;
  status) do_status ;;
esac
