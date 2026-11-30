# maccms v11

苹果 CMS 的下一代。基于 ThinkPHP 8 重写，后台是 JSON 接口，前台用 Twig 主题。

| 层 | 选型 |
|---|---|
| 框架 | ThinkPHP 8、think-orm 4 |
| 运行时 | PHP 8.3。默认 FrankenPHP；也可以换 nginx + php-fpm |
| 数据库 | MySQL 8.4（不要用 MariaDB） |
| 缓存 / 会话 / 队列 | Valkey 8（Redis 协议） |
| 模板 | Twig 3 |
| 搜索 | Meilisearch，未启用时搜索走 MySQL |
| 上传 | S3 兼容对象存储。单机可以改成本地磁盘，多节点不要这样做 |
| 协议 | Apache-2.0 |

随包主题有 `default`、`kanju`、`lulu`，在后台切换。克隆地址：

```bash
git clone https://github.com/magicblack/maccms11.git
```

zip：`https://github.com/magicblack/maccms11/archive/refs/heads/main.zip`

服务器建议 Ubuntu 24.04 或 Debian 12，64 位，至少 4 GB 内存、2 核、20 GB 空闲磁盘。安装前把域名 A 记录指到这台机器，并在安全组放行 **80** 和 **443**。其它端口不要对公网开放。

## 安装

先装 Docker：

```bash
curl -fsSL https://get.docker.com | sudo sh
sudo docker version
sudo docker compose version
```

国内机器下载慢时：

```bash
curl -fsSL https://get.docker.com | sudo sh -s -- --mirror Aliyun
```

下载代码到 `/opt/cmsai`（二选一）：

```bash
sudo git clone https://github.com/magicblack/maccms11.git /opt/cmsai
```

```bash
sudo apt-get update && sudo apt-get install -y unzip
cd /tmp && wget -O cmsai.zip https://github.com/magicblack/maccms11/archive/refs/heads/main.zip
sudo rm -rf /opt/cmsai-unpack && sudo unzip -q cmsai.zip -d /opt/cmsai-unpack
sudo mv /opt/cmsai-unpack/maccms11-main /opt/cmsai
```

一条命令安装。把域名、邮箱、后台账号换成你的。邮箱只用来申请 HTTPS 证书。

```bash
cd /opt/cmsai && sudo bash docker/install.sh --domain "www.example.com" --email "me@example.com" --admin admin
```

第一次大约 5–15 分钟。脚本会检查内存和端口，生成数据库、对象存储、搜索的口令（写在 `/etc/cmsai/`，只有 root 能读），建表，创建管理员，申请证书。屏幕上「自动生成的口令」下面那一行是后台密码，只显示一次，马上抄下来。

中途失败时，看红字提示，处理后**再执行同一条命令**。已经生成的口令和数据不会被覆盖。

装完核对：

1. 打开 `https://你的域名/`，能看到首页。
2. 打开 `https://你的域名/admin/`，用上面的账号和口令登录。
3. 在服务器上执行 `cd /opt/cmsai && sudo bash docker/install.sh status`，应看到端口只监听 `127.0.0.1`，以及 `/healthz 200`。

数据库 3306、缓存 6379、搜索 7700、对象存储 9000 只能本机访问。`sudo ss -ltn` 里，只有 80 和 443 可以是 `0.0.0.0`。

还没有域名、想先用 IP 体验时，`--domain` 填服务器 IP。证书不会被浏览器信任，点「高级 → 继续访问」即可。正式使用前再换成域名。

源码仓库不含 `vendor/`。`docker/install.sh` 会在镜像里装依赖。若你不走这条安装脚本、只在本机跑 PHP，需要 PHP 8.3 和 `composer install`。

## 使用

网站目录是 `/opt/cmsai`。数据在 `/var/lib/cmsai/`，口令在 `/etc/cmsai/`。这三个目录一起备份；丢了 `/etc/cmsai/`，数据就打不开。

| 要做什么 | 命令 |
|---|---|
| 看状态 | `cd /opt/cmsai && sudo bash docker/install.sh status` |
| 停站 | `sudo docker compose --env-file docker/.env -f docker/frankenphp/compose.yml stop` |
| 启动 | `sudo docker compose --env-file docker/.env -f docker/frankenphp/compose.yml start` |
| 重启 | `sudo docker compose --env-file docker/.env -f docker/frankenphp/compose.yml restart` |
| 看网站日志 | `sudo docker compose --env-file docker/.env -f docker/frankenphp/compose.yml logs --tail 100 app` |

服务器重启后容器会自己起来。

登录后台之后：

- 「系统 → 网站参数」填网站名称和关键词。
- 主题在后台切换。默认是 `default`。
- 影片、文章、漫画、会员、采集、订单都在后台对应菜单里。
- 配置模板是仓库根目录的 `.example.env`（数据库、缓存、对象存储、搜索、`TRUSTED_PROXIES`）和 `docker/env.example`（域名、证书邮箱）。真实 `.env` 不进仓库，安装脚本会生成。前面有反向代理或 CDN 时，把那些回源地址填进 `TRUSTED_PROXIES`，否则访客 IP 会变成网关地址。

升级本仓库的新版本：

```bash
cd /opt/cmsai && sudo git pull && sudo bash docker/install.sh upgrade
```

用 zip 安装的，下载新 zip 后：

```bash
cd /tmp && wget -O cmsai-new.zip https://github.com/magicblack/maccms11/archive/refs/heads/main.zip
sudo rm -rf /tmp/cmsai-new && sudo unzip -q cmsai-new.zip -d /tmp/cmsai-new
sudo rsync -a --delete --exclude=/.env --exclude=/runtime/ --exclude=/docker/.env /tmp/cmsai-new/maccms11-main/ /opt/cmsai/
cd /opt/cmsai && sudo bash docker/install.sh upgrade
```

`upgrade` 会先备份数据库到 `/var/lib/cmsai/backups/`，再迁移表结构并重启。

自己改编排、不用 `install.sh` 时，看 `docker/README.md`。对公网只开网站端口；MySQL、Valkey、Meilisearch、对象存储必须绑 `127.0.0.1`。

### docker 命令找不到

第三节的 Docker 没装成功。重新执行上面的 `curl` 安装命令。国内机器加上 `--mirror Aliyun`。

### 内存不够

安装提示内存不足：机器至少要 4 GB。数据库缓冲池大约占 2 GB，2 GB 的机器装不下。

### 80/443 被占用

最常见的是宝塔自带的 Nginx 和 MySQL。若这台机器只跑本程序，停掉它们（宝塔面板本身还在）：

```bash
for s in nginx httpd mysqld; do [ -x /etc/init.d/$s ] && sudo /etc/init.d/$s stop || true; done
sudo systemctl disable nginx httpd mysqld 2>/dev/null || true
```

然后重新执行安装命令。这台机器上还有别的网站要继续用原来的 Nginx 时，改用 `docker/fpm/` 那一套，让现有 Nginx 反代过来，见 `docker/README.md`。

### 证书签不下来

1. `getent hosts 你的域名` 打出来的 IP 必须是这台服务器。
2. 安全组放行 80 和 443。证书申请要走 80 端口。
3. 国内服务器的域名需要备案，否则 80/443 会被云厂商拦住。
4. 等几分钟再执行 `sudo bash docker/install.sh status`。仍不行：

```bash
sudo docker compose --env-file docker/.env -f docker/frankenphp/compose.yml logs app | grep -i acme | tail -20
```

### 国内服务器下载很慢

在云厂商控制台复制镜像加速地址，然后：

```bash
echo '{"registry-mirrors": ["https://你的加速地址"]}' | sudo tee /etc/docker/daemon.json
sudo systemctl restart docker
```

安装对象存储那一步要下 Python 包。慢的话：

```bash
cd /opt/cmsai && sudo env PIP_INDEX_URL=https://mirrors.aliyun.com/pypi/simple/ bash docker/install.sh --domain "www.example.com" --email "me@example.com" --admin admin
```

### 忘记后台密码

再建一个管理员，登录后在「系统 → 管理员」里改原账号密码：

```bash
cd /opt/cmsai && sudo docker compose --env-file docker/.env -f docker/frankenphp/compose.yml exec -T app php think admin:create admin2 --generate
```

最后一行是新口令。

### 怎么看日志

用上面「使用」一节里的 `logs --tail 100 app`。

## 从 maccms v10 升级

做法是**另装一套 v11，只读迁移 v10 的库和文件，验收后再把域名切过来**。迁移连接会被设成只读，也不会改 v10 站点目录。域名切过去之前，v10 一直能用。

支持的 v10 版本是 `2026.1000.4056`（后台首页，或 `application/extra/version.php` 里的 `code`）。更低的版本先在 v10「系统 → 在线升级」升到最新，并执行全部数据库升级。更高的版本可以继续，以预检没有缺表、缺列为准。

下面命令都在 v11 代码目录执行。

```bash
DC="docker compose --env-file docker/.env -f docker/frankenphp/compose.yml"
```

### 备份

```bash
mysqldump --single-transaction --routines --triggers -u用户 -p v10库名 | gzip > v10-db-$(date +%Y%m%d%H%M).sql.gz
tar czf v10-site-$(date +%Y%m%d%H%M).tar.gz -C /v10站点根目录 upload application/extra application/data addons template
```

### 告诉 v11 去哪里读 v10

在 v11 的 `.env` 里填写（安装脚本生成的文件上追加，不要提交这个文件）：

| 键 | 填什么 |
|---|---|
| `V10_DB_HOST` `V10_DB_PORT` `V10_DB_NAME` | v10 数据库 |
| `V10_DB_USER` `V10_DB_PASS` | 只有 `SELECT` 权限的账号 |
| `V10_DB_PREFIX` | 默认 `mac_` |
| `V10_DB_CHARSET` | 保持 `utf8mb4` |
| `FILESYSTEM_S3_URL` | 对外图片地址，例如 `https://你的域名/storage`。留空则旧图指向 `/upload/`，v11 上没有这个目录，图片会裂 |

v10 站点目录用一次性容器只读挂进去，不用改正式编排：

```bash
V10=/v10站点根目录
REPORTS=/root/v10-migrate-reports
mkdir -p "$REPORTS"
MIGRATE="$DC run --rm --no-deps -v $V10:/srv/v10:ro -v $REPORTS:/reports app"
```

挂载的必须是完整站点根目录，里面要有 `application/extra/version.php`。

### 预检和迁移

先停掉会写库的后台进程，web 可以继续跑：

```bash
$DC stop scheduler queue queue-ai-member queue-db queue-data
```

```bash
$MIGRATE php /srv/cmsai/think v10:precheck --v10-root=/srv/v10 --report=/reports/precheck.json
```

退出码要是 0，`$REPORTS/precheck.md` 里不能有 error。warn 逐条看。

```bash
$MIGRATE php /srv/cmsai/think v10:migrate --v10-root=/srv/v10 --report=/reports/migrate.json
```

命令会按固定顺序迁完分类、管理员、会员、内容、订单、配置和上传文件。可以重跑，已迁过的不会重复插入。内存不够时改成 `php -d memory_limit=1024M`，或加 `--chunk=200`（默认 500，范围 1–2000）。

全量迁移成功后会自动刷新配置缓存、重算计数、重建搜索索引。退出码不是 0 时，看报告里的重试命令。报告在 `$REPORTS/migrate.md`。

某一步拒绝写入时，先备份 `config` 表和对应目标表。迁移账本在 `config` 表，`scope` 为 `migration`，`name` 为 `v10.` 加步骤名。被站长删掉的行，从账本摘掉该 id 后重跑，会按 v10 写回；目标表多出来的行，确认不需要后删掉再重跑；被站长改过的行，删掉该行及关联数据，并从账本摘掉该 id，再重跑。不需要覆盖的就保持现状，不要重跑这一步。

迁完再启动后台进程：

```bash
$DC up -d scheduler queue queue-ai-member queue-db queue-data
```

管理员用原来的口令登录 `/admin/`。会员第一次登录后口令会升级成新格式。v10 当时是关站的，v11 迁完也会停在维护模式，验收后再在后台关掉。

### 模板和插件

v11 主题是 Twig，不能直接用 v10 的 `.html`。没改过的默认模板，v11 自带主题已经覆盖。改过或用了第三方模板的，转成 v11 模板包后再在后台启用：

```bash
$DC run --rm --no-deps -v $V10/template/模板名:/srv/v10tpl:ro -v $REPORTS:/reports app \
  php /srv/cmsai/think template:convert-v10 /srv/v10tpl /reports/模板名 --report=/reports/模板名.report.md
```

报告里标成「未转换」的 `{php}` 块要手改。

v10 自带的 adminloginbg、aicontent、socialws 会迁配置和启用状态。v10 的 mpt（AI 短视频）迁到 v11 插件 `aivideo`；v11 里的 `mpt` 是会员付费点播，不是同一个功能。`addons/` 里其它插件不迁移，需要的话按 v11 插件方式重写。

### 切换和回滚

先在不停 v10 的情况下完整演练一遍，记下耗时。正式切换时：

1. 把 DNS 的 TTL 提前调短。
2. v10 后台把站点状态设为关闭，停掉 v10 的采集和计划任务。
3. 演练库里已经有人改过数据时，清空 v11 库，执行 `migrate:run` 建表，再重新预检和迁移。对象存储里已经传过的文件会跳过。
4. 按下面清单验收，再把域名指到 v11，并关闭维护模式。

| 检查 | 通过标准 |
|---|---|
| 行数 | `mac_vod`/`vod`、`mac_art`/`art`、`mac_user`/`user`、`mac_comment`/`comment` 的 `COUNT(*)` 一致，或差值等于报告里被拒绝的行数 |
| 内容 | 抽几部影片、几篇文章，标题和播放列表与 v10 相同 id 一致 |
| 图片 | 封面和正文图能打开 |
| 登录 | 一个会员、一个管理员用原口令能登录 |
| 搜索 | 三个已知片名能搜到 |
| 旧链接 | v10 的详情、分类、`index.php?m=...` 地址返回 200 或 301 |
| 报告 | `migrate.md` 没有 error |

切换前随时可以放弃：把 v10 站点状态改回开启即可。切换之后，v11 上新注册的会员、新订单、新评论**不能自动回到 v10**。要回滚就把域名切回 v10，并先把 v11 数据库导出留档，已付款的订单在 v10 后台手工补。

这些数据不迁：会员画像（v11 会重算）、联合搜索缓存、质量分（迁完会重算）、监控运行状态、第三方插件的表、v10 的 `runtime/` 缓存。
