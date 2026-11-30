# 容器编排与发布

> 第一次安装看仓库根目录的 README。本文件写给要自己改编排的人。

两套运行时共用同一份代码、同一组外部服务与后台角色，只换 web 运行时。

| 目录 | 职责 |
|---|---|
| `frankenphp/` | FrankenPHP classic 一套：`compose.yml`、`Dockerfile`（镜像 `cmsai-frankenphp:php8.3`，也是测试镜像的基础）、`caddy/`（全局配置 + 站点块） |
| `fpm/` | nginx + php-fpm 一套：`compose.yml`、`Dockerfile`（镜像 `cmsai-fpm:php8.3`）、`nginx/`、`php-fpm/` |
| `common/` | 两套共用：`backing.yml`（mysql、valkey、rustfs、meili，`include` 引入）、`workers.yml`（queue、queue-ai-member、queue-db、queue-data、scheduler，`extends` 引入）、`php/php.ini`、`mysql/conf.d/my.cnf`、`valkey/valkey.conf` |
| `env.example` | 编排插值变量示例（站点域名、ACME 邮箱、代码/数据/日志/密钥目录、fpm 的 HTTP 端口） |
| `secrets/*.env.example` | 密钥文件键名示例（mysql、rustfs、rustfs 应用账号、meili）；真实文件放 `CMSAI_SECRETS_DIR`，不入库 |
| `host-limits/` | 宿主 nofile 限制（`/etc/security/limits.d/`、`/etc/systemd/system.conf.d/`） |
| `release/` | 发布脚本 `release.sh`、配置示例 `release.env.example`、拉服务器现行配置的 `sync-from-server.sh`、admin-ui 构建钩子 |

## 安全硬性要求（新增服务同样适用）

全部服务 `network_mode: host`。host 网络下 `ports` 映射无效、没有端口隔离，所以每个外部服务**只能靠自己的配置绑 127.0.0.1**：

| 服务 | 端口 | 在哪里绑 |
|---|---|---|
| MySQL | 3306（X 协议 33060 关闭） | `common/mysql/conf.d/my.cnf`：`bind-address = 127.0.0.1`、`mysqlx = OFF` |
| Valkey | 6379 | `common/valkey/valkey.conf`：`bind 127.0.0.1` |
| Meilisearch | 7700 | `common/backing.yml`：`MEILI_HTTP_ADDR: 127.0.0.1:7700` |
| RustFS | 9000 / 9001 | 密钥文件 `rustfs.env`：`RUSTFS_ADDRESS`、`RUSTFS_CONSOLE_ADDRESS` |
| php-fpm（fpm 一套） | 9100 / 9101 | `fpm/php-fpm/zz-cmsai.conf`：`www` 池 `listen = 127.0.0.1:9100`；SSE 专用的 `sse` 池 `listen = 127.0.0.1:9101` |

对公网只开 web 端口（frankenphp 80/443，fpm 为 `HTTP_PORT`）。起站后用 `ss -ltn` 核对，不得出现 `0.0.0.0:3306/6379/7700/9000`。

自建安装会在本机起 Valkey。如果改用外部 Valkey，不要启动本地 `valkey` 容器，把 `.env` 的 `CACHE_HOST` 指到那台实例。核对版本用 `INFO server` 的 `server_name=valkey` 与 `valkey_version=8.x`；Valkey 为兼容 Redis 客户端会报告 `redis_version=7.2.4`，不能据此判定为 Redis。

**PHP 并发与 SSE 长连接**：一条 SSE 连接从头到尾占住一个 PHP worker 或线程（`sse.max_lifetime_sec`，出厂 300 秒），所以两套都给 SSE 单独封顶，
剩下的留给普通页面。fpm：`www` 池 32 个、`sse` 池 64 个（SSE 上限 60），见 `fpm/php-fpm/zz-cmsai.conf`。
frankenphp：`frankenphp/caddy/Caddyfile` 的 `num_threads 96`，加上 `frankenphp/compose.yml` 的 `PHP_SSE_POOL_MAX_CONNECTIONS=60`。
不写 `num_threads` 时默认是 2×CPU 核数，4 核只有 8 个线程。调大 SSE 上限时，线程数或 worker 数要一起调大。

所有含密码或真实环境值的文件都不入库：`docker/.env`、`docker/release/release.env`、`docker/secrets/*.env` 已在 `.gitignore`。

## 起站（干净机器）

`bash
# 1. 镜像（只凭仓库内容）
docker build -t cmsai-frankenphp:php8.3 docker/frankenphp

# 2. 变量与密钥
cp docker/env.example docker/.env                      # 按实际填写，路径写绝对路径
install -d -m 700 <CMSAI_SECRETS_DIR>
for f in docker/secrets/*.env.example; do install -m 600 "$f" "<CMSAI_SECRETS_DIR>/$(basename "$f" .example)"; done
# 填密钥；应用 .env 放 <CMSAI_APP_DIR>/.env（键名见仓库根 .example.env），DB/MEILI 值与密钥文件一致
install -d -o 10001 -g 10001 <CMSAI_DATA_DIR>/rustfs <CMSAI_LOG_DIR>/rustfs   # rustfs 镜像以 uid 10001 运行

# 3. 代码：用发布脚本推到 CMSAI_APP_DIR（见下文），或在本机 git archive + composer install --no-dev，
#    手工构建时在代码目录里再执行一次 php think integrity:manifest --bundle（文件完整性基线清单，#838）

# 4. 起站
docker compose --env-file docker/.env -f docker/frankenphp/compose.yml up -d
docker compose --env-file docker/.env -f docker/frankenphp/compose.yml exec -T app php /srv/cmsai/think migrate:run
curl -fsS --resolve <SITE_DOMAIN>:443:127.0.0.1 https://<SITE_DOMAIN>/healthz
`

对象存储的 bucket、应用专用账号与匿名只读策略按  建（不给匿名 ListBucket；
`/storage/` 匿名访问应为 403）。

**fpm 一套**：`docker build -t cmsai-fpm:php8.3 docker/fpm`，然后把上面的 `frankenphp/compose.yml` 换成 `fpm/compose.yml`，
think 命令的服务名是 `php-fpm`。nginx 只做 HTTP（`HTTP_PORT`），TLS 由前置网关终止。两套都是 host 网络，同一台主机只起一套。

两套 compose 的项目名都是 `cmsai`（`name:` 字段），容器名形如 `cmsai-queue-1`，与目录名无关。

**取真实客户端 IP（`TRUSTED_PROXIES`， / #1847）**：应用侧 `ClientIp` 默认不信任任何代理，直接用连接层地址；
只有 `REMOTE_ADDR` 命中可信代理列表时，才采信 `X-Forwarded-For`（取最右侧一个不在列表内的合法 IP）与 `X-Real-IP`。
fpm 一套的容器 Nginx 会把这两个请求头原样交给 php-fpm（`fastcgi_param HTTP_X_FORWARDED_FOR` / `HTTP_X_REAL_IP`），
所以要把**本站 Web 服务器之前每一跳的地址**填进 `.env` 的 `TRUSTED_PROXIES`：同机网关是 `127.0.0.1`，CDN / 负载均衡
填它们的回源网段。漏填时访客 IP 退化成网关地址，按 IP 的限流（如 `POST /api/events` 的 `analytics.rate_limit_ip`）
与访问统计会全站共用一个桶。

## 子目录部署

v10 站点装在子目录（`site.install_dir`，如 `/maccms/`）时，v11 照样可以挂在同一个子目录下。做法是：v11 照本文件起站，监听自己的端口或域名；
在对外的那台 Web 服务器上，把该子目录反代到 v11，并**去掉子目录前缀**。然后在后台「网站参数 → 安装目录」填同一个子目录
（迁移会从 v10 的 `install_dir` 带过来）。

v11 收到的请求带不带前缀都能工作（`app\Request` 会去掉），但静态文件（`/theme/`、`/static/`、`/storage/`、v10 旧上传地址 `/upload/`）由 v11 前面的
Caddy/nginx 直接返回，只认不带前缀的路径，所以网关要去掉前缀。v11 输出的链接、跳转地址、sitemap、RSS、canonical 会自动带上子目录
（`app\common\middleware\InstallDirPrefix`、`app\common\util\InstallDir`）。

nginx（对外的那台）：

`nginx
location /maccms/ {
    proxy_pass http://127.0.0.1:8080/;      # 末尾的 / 表示去掉 /maccms 前缀
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
}
`

Caddy（对外的那台）：

`caddyfile
example.com {
    handle_path /maccms/* {                 # handle_path 会去掉 /maccms 前缀
        reverse_proxy 127.0.0.1:8080
    }
}
`

后台单页应用同样在子目录下：访问 `<子目录>admin/`（如 `/maccms/admin/`）。后台的接口请求、懒加载资源、跳到前台的链接按浏览器实际访问的地址带上子目录。

## 发布

`bash
cp docker/release/release.env.example docker/release/release.env   # 填部署主机与目录
docker/release/release.sh                  # dry-run：构建 HEAD、预览同步差异、列出服务器 .env 缺的键；对服务器零写入
docker/release/release.sh --apply          # 发布（要求工作区干净）
docker/release/release.sh --rollback       # 回滚代码到上一版
`

`--apply` 的步骤与顺序：

1. 本机 `git archive` 导出 HEAD → 运行时镜像里 `composer install --no-dev` → 构建 admin-ui 到 `public/admin/`→ 删开发物 →
   生成发布包自带的文件完整性清单 `integrity-manifest.json`（`php think integrity:manifest --bundle`，#838；后台「文件安全检测」开箱即可比对）；
2. **写入 worker 激活台账**（`DEPLOY_CONFIG_DIR/.cmsai-workers-pending`）后再做任何远端写入；台账原子记录目标提交、`restart`/`recreate` 意图和阶段。台账写失败即中止，成功激活并健康检查通过后才删除；已有台账优先重试且不降低 `recreate` 意图；
3. **数据库备份**：mysql 容器内 `mysqldump --single-transaction --routines --triggers`，root 密码取容器自己的环境变量、经 `MYSQL_PWD` 传入（不出现在命令行与日志里）；gzip、`chmod 600`、`gzip -t` 与大小阈值 `BACKUP_MIN_BYTES` 校验；文件名 `cmsai-db-pre-<短提交号>-<时间>.sql.gz`，保留最近 `BACKUP_KEEP`（默认 7）份。备份失败即中止，台账保留供重试；
4. 备份当前代码到 `DEPLOY_PREV_DIR`（不含 `runtime/`，同提交重发不覆盖上一版）；
5. `rsync -az --delete` 到 `DEPLOY_APP_DIR`，保护 `/.env`、`/runtime/`、`/REVISION`；写 `REVISION`（提交号 + 时间）；
6. **同步运行时配置**：把 `common/php/php.ini`、`common/workers.yml`、`frankenphp/caddy/`（Caddyfile 与站点块）、`fpm/php-fpm/zz-cmsai.conf`、
   `fpm/nginx/cmsai.conf.template` 随发布推到 `DEPLOY_CONFIG_DIR`（布局镜像仓库 `docker/` 子树，清单唯一一份在 `build.inc.sh` 的
   `CMSAI_RUNTIME_CONFIG_PATHS`），写完留一份首行注释加 6 条 SHA 记录的 `RUNTIME-CONFIG`，并在主机上按**本次提交的清单**逐文件校验 SHA，不一致即非零退出。同步**不带 `--delete`**：`DEPLOY_CONFIG_DIR` 里主机自有的文件
   （official 的 `override-official.yml`、compose 文件）不会被删；`workers.yml` 或 `php.ini` 变化会逐个 `up -d --no-deps --force-recreate` 对应的 worker 服务，其它运行时配置变化只逐个 restart；web 进程仍不自动重启。`workers.yml` 只提供 worker 定义、**不会创建编排服务**，目标编排必须已经包含 `DEPLOY_WORKERS` 里的每个服务，`--apply` 在写入前用 `docker compose config --services` 预检，缺服务即退出；
7. `think clear` → `migrate:run` → `plugin:migrate`（已安装内置插件的新迁移，#1491）→ `config:cache-bump` → `cache:bump-shapes`；
8. worker 激活后逐服务确认 `running`，台账存在时按台账重试；同提交、无配置变化且无台账时跳过；
9. 健康检查：首页 200、`/healthz` 200、`/healthz` 响应头无 `X-Powered-By`、`migrate:status` 无未执行迁移、`plugin:migrate --check` 退出码 0、`/admin/` 200 且含 `/admin/assets/`（`--skip-admin-ui` 时只看 200）。

**发布不重启 web 的 PHP 进程**（`DEPLOY_PHP_SERVICE`，即 `app` / `php-fpm`）：代码是每次请求重新加载的，不需要重启；
但 `common/php/php.ini`（挂成 `conf.d/zz-app.ini`）、php-fpm 池配置这类**进程启动时读取的配置**，发布带上新文件后
web 进程仍是旧值，必须手工 `docker compose restart <DEPLOY_PHP_SERVICE>`（FrankenPHP 的 Caddy 是 `admin off`，无法热重载，
重启期间约一分钟不可用，所以不放进每次发布）。#1392 的 `expose_php=Off` 就是因此在线上两周没有生效；
健康检查的 `X-Powered-By` 一项会兜住这一种，其它 ini 项改动没有自动检查，发布者要自己记得重启。

除 `X-Powered-By` 一项外，任一步失败都非零退出，并打印回滚命令与「用某份备份恢复数据库」的命令示例（`X-Powered-By` 一项也非零退出，但打印的是「检查 php.ini 挂载并重启 web PHP 服务」的命令——回滚代码解决不了运行时配置问题）。`--rollback` 会恢复上一版代码、清单内运行时配置并逐服务激活对应 worker，不自动恢复数据库；
（迁移可能已执行、库里可能已有新数据，恢复与否由人决定）。打印的恢复命令把备份导回同名库：备份里有的表会先 `DROP` 再重建，
**备份之后新建的表不会被删掉**，要回到备份时的完整状态需先手工清掉它们（或建空库后再导入）。

**回滚语义**：`release.sh --rollback` 会把上一版代码、清单内其余 5 个运行时配置（`common/workers.yml` 刻意保留目标当前版本）和 worker 生效状态恢复为同一提交；若发现未完成的 `apply` 台账，会先原子转换成目标 `rollback` 台账，且已有 `recreate` 意图不得降级；不回滚数据库、不清缓存、不跑健康检查，pending 台账在逐服务激活完成后由脚本清理。回滚要激活哪些 worker 由**目标提交**决定：脚本读上一版 `QueueRegistry` 是否含 `ai.task.member`——含则必须激活 `queue-ai-member` 且不停它，不含则停掉 `queue-ai-member`（目标编排没定义时跳过；`dc stop`/SSH 非零即中止并保留台账）。上一版提交无法在本地解析、或读不到其 `QueueRegistry.php` 因而无法判别角色时，在任何主机写入前拒绝。

**运行时配置的来源校验**：`release.sh --check-config` 只读校验部署主机上那 6 个运行时配置是否与当前提交同源
（用本地生成的清单在主机上 `sha256sum -c`，不一致即非零退出并列出 FAILED 的文件）。改完主机配置、或手工发布（official 那套 docker 需 `sudo`）之后
用它核对，不必再逐个 `sha256sum`：

`bash
docker/release/release.sh --check-config     # 需要 release.env 里的 DEPLOY_* 与 DEPLOY_CONFIG_DIR
ssh <host> 'cd <DEPLOY_CONFIG_DIR> && sha256sum -c RUNTIME-CONFIG'   # 主机侧只看自己那份清单
`

## queue worker

`config/queue.php` 默认连接 `redis`（Valkey）。队列消费不跑在 web 节点里，单独一个角色，同一份代码、同一个镜像，只是
启动命令不同（规范第四章「1..N × queue worker」）。四个 worker 的命令在 `common/workers.yml`，队列清单在容器启动时由
`php think queue:names --role=<角色>` 从 `app\common\service\queue\QueueRegistry` 读出，**不在编排里硬编码队列名**——
阶段 10、12F、18J 都踩过「新队列没加进 `--queue=`，接口照常 200 但任务永远没人消费」，改成注册表驱动后新增队列随代码发布自动生效。

- `--tries=3`：失败重试 3 次后写入 `failed_jobs` 表（`config/queue.php` 的 `failed.type=database`）。
- `--timeout` 必须小于对应连接的 `retry_after`（redis 600、data 900、db 3600 秒）——否则一个正常但较慢的任务会先被判定丢失、
  重新投递。镜像装了 `pcntl`，`--timeout` 生效。
- `queue-db`、`queue-data` 必须单副本（状态判定依赖「每个队列名只有一个消费者进程」，见 `common/workers.yml` 注释）。
- worker 是常驻进程，但仍须遵守无状态铁律：Job 内不往本地磁盘写状态，临时文件在 `finally` 里删除。
- 手工验证：`docker compose ... exec -T app php think queue:work redis --queue=<...> --once`。

角色标记：`NODE_ROLE=web|queue|scheduler`（HM-1 节点资源端点使用），未设置或非法值回退 web；容器可设 `PHP_NODE_ROLE`。
仓库内编排已显式设置：web（两套运行时的 web 容器）为 `web`，四个 queue 为 `queue`，scheduler 为 `scheduler`。

资源采样：web 与四个 queue 角色的容器启动命令里各带一个每分钟的
`php /srv/cmsai/think metric:sample-resources` 循环（独立子进程，不搭在请求路径或队列事件上），scheduler 由
`ScheduleRegistry` 每分钟执行，不重复。这样后台「服务器性能」里的 `sys.*` 是宿主口径、节点快照也有各容器自己的
cgroup 指标，合计覆盖 `docs/contracts/admin-metrics.md`「部署清单」的要求。

### 会员 / 后台 AI 队列隔离

后台 AI 任务与会员 AI 任务分属两条队列、两个独立 worker，不再在「同队列先来先服务」下互相排队阻塞：

| 队列 | 生产者（Job） | worker 角色 |
|---|---|---|
| `ai.task` | `TaskJob` / `ThemeAiJob` / `ThemeAiImageJob`（后台） | `queue` |
| `ai.task.member` | `MemberAiImageJob` / `MemberPlaylistJob`（会员） | `queue-ai-member` |

两者都走默认 `redis` 连接；`queue` 角色清单**不含** `ai.task.member`（唯一权威在 `QueueRegistry`）。

发布过渡：`release.sh --apply` 的 rsync 后生产者代码**立即**生效（web 不重启），而新 worker `queue-ai-member` 在后面的
激活阶段才出现，因此**发布前**先在旧代码上起一个兼容消费者，只消费新队列。`workers.yml` 只提供 worker 定义，
**不会创建编排服务**：目标主机的编排
必须已经包含 `queue-ai-member` 服务；`release.sh --apply` 会在**任何写入前**用 `docker compose config --services`
预检 `DEPLOY_WORKERS`，缺服务即退出。

激活窗口：真正创建 `queue-ai-member` 此前依赖 `common/workers.yml` 旧→新触发 `recreate`；若 operator
提前同步了新版 `workers.yml`，激活会退化为 `restart`，而 `docker compose restart` 对「已定义但从未创建」的服务退出 0
且不建容器。**#2031 起激活对「已定义但未创建」的服务改走幂等的 `up -d --no-deps`**——只要 `--apply` 真正走到 worker 激活
（`restart`/`recreate`）这一步，就不再需要把编排里 `extends` 路径的 `workers.yml` 保持旧版到 `--apply` 时点。

**`DEPLOY_WORKERS` 必须包含 `queue-ai-member`**：`release.env` 里的 `DEPLOY_WORKERS` 会**覆盖** `release.sh` 的默认值；
用旧版 `release.env.example`（四服务）复制出的值会漏掉 `queue-ai-member`，预检与激活都跳过它，而生产者已 push `ai.task.member`。
发布前核对 `docker/release/release.env` 的 `DEPLOY_WORKERS` 含全部五个服务：`queue queue-ai-member queue-db queue-data scheduler`。

**例外（skip 不创建服务）**：`--apply` 只在「同提交（线上已是该提交）且无运行时配置变化且无 pending 台账」时选择 `skip`，
跳过 worker 激活；此时即使某个 worker 服务「已定义但从未创建」，也不会走 `up -d --no-deps` 把它建出来。所以首次切换
`extends` 时若已提前同步新版 `workers.yml`、且目标提交与线上同提交，必须手工确认/创建该服务：
`cd "$DEPLOY_COMPOSE_DIR" && docker compose $DEPLOY_COMPOSE_ARGS up -d --no-deps queue-ai-member`，或先让运行时配置
（如 `workers.yml`）产生一次真实变化以触发 `recreate`，不要依赖 skip。

发布前置步骤：

1. 在目标主机编排补上 `queue-ai-member`（与 `docker/common/workers.yml` 同定义）。
2. 在旧代码上起兼容消费者（`--entrypoint php` 是关键：queue 服务默认 entrypoint 是 `sh -c`，没有它只会执行裸 `php`）：

`bash
cd "$DEPLOY_COMPOSE_DIR"
docker compose $DEPLOY_COMPOSE_ARGS run -d --name cmsai-ai-member-compat \
  --no-deps --entrypoint php queue \
  think queue:work redis --queue=ai.task.member --tries=3 --sleep=3 --timeout=540 --memory=256
`

   确认在跑：`docker ps --filter name=cmsai-ai-member-compat`（`docker compose ps` 不列 `run` 容器）。
3. 再执行 `release.sh --apply`；发布后确认 `queue-ai-member` running、消费正常后 `docker rm -f cmsai-ai-member-compat`。

回滚（`release.sh --rollback`）：worker 角色按**回滚目标提交**决定，不再一律停 `queue-ai-member`——

- 目标**已含** `ai.task.member`：回滚后必须激活 `queue-ai-member`（restart/up -d），**不停**它；
- 目标**不含**：把两个生产者切回 `ai.task`，**停掉** `queue-ai-member`（目标编排没定义该服务时跳过；
  停失败即中止并保留台账）。此时**保留**兼容消费者直到 `ai.task.member` 队列排空：六个键都为 0 才可停消费者，
  **不清队列**、不 `DEL` 键：

`bash
docker compose $DEPLOY_COMPOSE_ARGS exec -T valkey valkey-cli LLEN  '{queues:ai.task.member}'
docker compose $DEPLOY_COMPOSE_ARGS exec -T valkey valkey-cli ZCARD '{queues:ai.task.member}:delayed'
docker compose $DEPLOY_COMPOSE_ARGS exec -T valkey valkey-cli ZCARD '{queues:ai.task.member}:reserved'
docker compose $DEPLOY_COMPOSE_ARGS exec -T valkey valkey-cli LLEN  '{queues:ai.task}'
docker compose $DEPLOY_COMPOSE_ARGS exec -T valkey valkey-cli ZCARD '{queues:ai.task}:delayed'
docker compose $DEPLOY_COMPOSE_ARGS exec -T valkey valkey-cli ZCARD '{queues:ai.task}:reserved'
`

正常 `--apply` 成功后兼容消费者已被 `docker rm -f cmsai-ai-member-compat` 删除；回滚到 #2022 之前的目标前要先确认它存在并在运行，
不存在时按上面「发布前置步骤」第 2 步重新创建并 `docker ps` 核对，否则 pending/delayed/reserved 的会员任务无法排空。

如果 Valkey 不在本机 compose 里（`docker compose ... exec -T valkey` 读不到队列）：队列连接实际取
`config/queue.php` 的 `CACHE_HOST`/`CACHE_PORT`/`CACHE_PASSWORD`（`.env` 同名键），按
`valkey-cli -h "$CACHE_HOST" -p "$CACHE_PORT" -a "$CACHE_PASSWORD" --no-auth-warning <命令>` 读同样六个键（无密码省略 `-a`，
或改用 `REDISCLI_AUTH` 环境变量传密码，避免密码进 shell 历史）；核对错误实例的零值不是排空证据。
回滚后 `ai.task` 的旧任务由 `queue` 正常消费，不断档。

## 后台界面随发布构建

`admin-ui/` 构建产物不进 git，发布时构建进 `public/admin/`，与后端同一提交。说明见 [`release/README.md`](release/README.md)。

## 官方更新执行器

受控更新在**宿主侧**执行：Web/queue/scheduler 不挂 docker socket、不能执行宿主命令，只把已验签的受限任务写进共享 MySQL。

部署布局（首版两套 Compose 相同）：

`
/srv/cmsai/current -> /srv/cmsai/releases/<version>   # compose 的 CMSAI_APP_DIR 指向 current
/srv/cmsai/releases/<version>/                        # 执行器从签名制品解包，不就地覆盖
/srv/cmsai/backups/                                   # 迁移前 mysqldump（gzip）
`

- 执行器 `release/update-executor.sh`：`--once`（claim→复核→解包→备份→暂存迁移→原子切换→重启全部角色→健康/版本检查）、`--rollback <task_id>`、`--status`；失败自动切回上一版并记 `update_rollback_required`，数据库不自动回滚。
- 配置见 `release/update-executor.env.example`；`UPDATE_PINNED_ROOTS`/`UPDATE_TRUST_ROOT_PATH` 必须指向发行物内的官方信任根，未配置时任务会以 `update_trust_unavailable` 拒绝。
- `VERSION_SERVICES` 只列承载代码的角色；`nginx` 等纯网关不要放进去。
- 演练：`tests/tools/update-executor-drill.sh frankenphp|fpm`（隔离项目/临时目录，结束 `down -v`）。
