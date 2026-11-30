# shellcheck shell=bash
# 发布构建（release.sh --apply 推给服务器的内容，与 package.sh 打出的站长发布包同源，）。
# 由调用方 source；调用方须已 source admin-ui.inc.sh 并设好 SRC_REPO、PHP_IMAGE、COMPOSER_IMAGE。
#
#   cmsai_build <提交> <构建目录>
#
# 步骤：git archive 导出干净树 → 运行时镜像里 composer install --no-dev → 构建 admin-ui 到 public/admin/→
# 契约随包→ 删开发物 → Twig 预编译→ 生成发布包自带的完整性清单。

# 不上服务器、也不进发布包的开发物（唯一一份清单；release.sh 的 rsync 排除由它派生）。
CMSAI_DEV_PATHS=(tests docs admin-ui docker phpunit.xml phpstan.neon .php-cs-fixer.php   .gitignore)

# ：进程启动时读取、必须与仓库同源的运行时配置，随发布同步到部署主机的 DEPLOY_CONFIG_DIR
# （目录布局镜像仓库 docker/ 子树：<配置目录>/common/php/php.ini …）。唯一一份清单，release.sh 的同步与
# --check-config 都从它派生，文档也引它。
# 不含 common/valkey/valkey.conf 与 common/mysql/conf.d/my.cnf：两台主机把它们放在 /var/local/etc/ 下，
# 与 docker/ 子树不对应，改挂载要动主机编排，不属本 issue（见 ）。
CMSAI_RUNTIME_CONFIG_PATHS=(
  common/php/php.ini
  common/workers.yml
  frankenphp/caddy/Caddyfile
  frankenphp/caddy/sites/cmsai.caddy
  fpm/php-fpm/zz-cmsai.conf
  fpm/nginx/cmsai.conf.template
)

CMSAI_WORKER_RUNTIME_CONFIG_PATHS=(
  common/workers.yml
  common/php/php.ini
)

cmsai_worker_journal_render() {
  local rev="${1:?提交}" action="${2:?动作}" phase="${3:?阶段}"
  [[ "$rev" =~ ^[0-9a-f]{40}$ ]] || { echo "非法台账提交：$rev" >&2; return 1; }
  [[ "$action" == restart || "$action" == recreate ]] || { echo "非法台账动作：$action" >&2; return 1; }
  [[ "$phase" == apply || "$phase" == rollback ]] || { echo "非法台账阶段：$phase" >&2; return 1; }
  printf 'REV=%s\nACTION=%s\nPHASE=%s\n' "$rev" "$action" "$phase"
}

cmsai_worker_journal_parse() {
  local journal="${1-}" rev action phase
  local -a lines
  [[ -n "$journal" ]] || journal="$(cat)"
  mapfile -t lines <<<"$journal"
  ((${#lines[@]} == 3)) || { echo '台账必须正好包含 3 行' >&2; return 1; }
  [[ "${lines[0]}" == REV=* && "${lines[1]}" == ACTION=* && "${lines[2]}" == PHASE=* ]] || {
    echo '台账字段不完整' >&2
    return 1
  }
  rev="${lines[0]#REV=}"; action="${lines[1]#ACTION=}"; phase="${lines[2]#PHASE=}"
  [[ "$rev" =~ ^[0-9a-f]{40}$ ]] || { echo '台账 REV 非法' >&2; return 1; }
  [[ "$action" == restart || "$action" == recreate ]] || { echo '台账 ACTION 非法' >&2; return 1; }
  [[ "$phase" == apply || "$phase" == rollback ]] || { echo '台账 PHASE 非法' >&2; return 1; }
  printf '%s\n%s\n%s\n' "$rev" "$action" "$phase"
}

cmsai_worker_activation_action() {
  local journal_action="${1-}" changed="${2-}" same_commit="${3-}" path worker_path
  [[ -z "$journal_action" || "$journal_action" == restart || "$journal_action" == recreate ]] || {
    echo "非法台账动作：$journal_action" >&2
    return 1
  }
  if [[ "$journal_action" == recreate ]]; then
    printf 'recreate\n'
    return 0
  fi
  while IFS= read -r path; do
    for worker_path in "${CMSAI_WORKER_RUNTIME_CONFIG_PATHS[@]}"; do
      [[ "$path" == "$worker_path" ]] && { printf 'recreate\n'; return 0; }
    done
  done <<<"$changed"
  if [[ "$journal_action" == restart || "$same_commit" != 1 ]]; then
    printf 'restart\n'
  else
    printf 'skip\n'
  fi
}

# 把 <提交> 的运行时配置导出到 <目录>（布局 = 仓库 docker/ 子树，供 rsync 到 DEPLOY_CONFIG_DIR）。
cmsai_stage_runtime_config() {
  local rev="${1:?提交}" stage="${2:?目录}"
  # 下面会 rm -rf 这个目录：只接受普通路径，禁止根目录/相对当前目录这种手滑值。
  case "$stage" in
    /|.|..) echo "拒绝把 stage 目录设成 $stage" >&2; return 1 ;;
  esac
  local paths=() p
  for p in "${CMSAI_RUNTIME_CONFIG_PATHS[@]}"; do
    paths+=("docker/$p")
  done
  rm -rf "$stage"
  mkdir -p "$stage"
  git -C "$SRC_REPO" archive "$rev" -- "${paths[@]}" | tar -x -C "$stage" --strip-components=1
}

# 运行时配置清单：`sha256sum -c` 兼容的行（<sha256>  <相对路径>），供部署主机校验。
cmsai_runtime_config_manifest() {
  local stage="${1:?目录}"
  ( cd "$stage" && sha256sum "${CMSAI_RUNTIME_CONFIG_PATHS[@]}" )
}

# ：解析发布版本号——优先指向该提交的合法 tag，否则短 SHA。
# 合法字符集与 AppVersionService::isValid 一致：[0-9A-Za-z._+-]{1,64}。
cmsai_resolve_version() {
  local rev="${1:?提交}" tag
  while IFS= read -r tag; do
    [[ -n "$tag" ]] || continue
    if [[ "$tag" =~ ^[0-9A-Za-z._+-]{1,64}$ ]]; then
      printf '%s\n' "$tag"
      return 0
    fi
  done < <(git -C "$SRC_REPO" tag --points-at "$rev" --sort=-version:refname 2>/dev/null || true)
  git -C "$SRC_REPO" rev-parse --short "$rev"
}

# 本机没有运行时镜像时按仓库内 Dockerfile 现建（干净机器上也能直接构建）。
cmsai_ensure_php_image() {
  if ! docker image inspect "$PHP_IMAGE" >/dev/null 2>&1; then
    local dir=frankenphp
    [[ "$PHP_IMAGE" == *fpm* ]] && dir=fpm
    echo "== 本机没有 $PHP_IMAGE，用 docker/$dir/Dockerfile 构建 =="
    docker build -t "$PHP_IMAGE" "$SRC_REPO/docker/$dir"
  fi
}

# 容器以 root 写文件，装完把属主收回宿主用户，避免残留 root 文件。
cmsai_build() {
  local rev="${1:?提交}" build_dir="${2:?构建目录}"
  local cbin_dir="$build_dir.composer-bin"
  mkdir -p "$build_dir" "$cbin_dir"

  git -C "$SRC_REPO" archive "$rev" | tar -x -C "$build_dir"

  cmsai_ensure_php_image
  local cid
  cid="$(docker create "$COMPOSER_IMAGE")"
  docker cp "$cid:/usr/bin/composer" "$cbin_dir/composer"
  docker rm "$cid" >/dev/null

  docker run --rm \
    -v "$build_dir:/srv" \
    -v "$cbin_dir/composer:/usr/bin/composer:ro" \
    -w /srv \
    "$PHP_IMAGE" composer install --no-dev --optimize-autoloader --no-interaction
  rm -rf "$cbin_dir"

  # #80：admin-ui 在删除开发物之前构建，产物落 public/admin/
  cmsai_build_admin_ui "$build_dir"

  docker run --rm -v "$build_dir:/srv" "$PHP_IMAGE" chown -R "$(id -u):$(id -g)" /srv

  # #840：运行时要读的契约（/openapi/v1/spec、后台 API 文档）随包发布，清单同 app/common/util/ContractFiles::BUNDLED。
  mkdir -p "$build_dir/app/common/resource/contracts"
  cp "$build_dir/docs/contracts/openapi.yaml" "$build_dir/docs/contracts/legacy-entrypoints.md" "$build_dir/app/common/resource/contracts/"

  local p
  for p in "${CMSAI_DEV_PATHS[@]}"; do
    rm -rf "${build_dir:?}/$p"
  done
  # 各级 .gitignore 只对开发仓库有意义：仓库里有被强制提交、却落在忽略规则里的文件（如 public/static/images/face/*.gif），
  # 发布包原样提交进新仓库时会被 git add 漏掉。
  find "$build_dir" -name .gitignore -type f -delete

  # #1430：欢迎页「程序版本」读根 VERSION（AppVersionService）；tag 优先，否则短 SHA。须在完整性清单之前写入。
  printf '%s\n' "$(cmsai_resolve_version "$rev")" >"$build_dir/VERSION"

  # #1120：内建主题包的 Twig 预编译缓存随包分发（规范第四章「编译缓存构建期产出，运行期只读」），在完整性清单之前生成以便收进清单。
  docker run --rm --user "$(id -u):$(id -g)" -v "$build_dir:/srv" -w /srv "$PHP_IMAGE" php think theme:compile

  # #838：发布包自带文件完整性清单（删开发物之后生成，清单只含真正发布出去的文件），后台「文件安全检测」开箱即可比对。
  docker run --rm --user "$(id -u):$(id -g)" -v "$build_dir:/srv" -w /srv "$PHP_IMAGE" php think integrity:manifest --bundle
}
