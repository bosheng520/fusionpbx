# FusionPBX 容器化部署

本目录（以及仓库根目录的 `Dockerfile` / `docker-compose.yml`）提供了一套可直接运行的
FusionPBX **完整 PBX** 容器化方案：PHP 8.3 + Apache 运行 FusionPBX Web 管理界面，
PostgreSQL 作为数据库，FreeSWITCH 承载 SIP 注册与通话，首次启动时自动完成安装
（建表、创建域、应用默认配置、创建超级管理员、生成 FreeSWITCH 配置）。

```
            ┌──────────────┐        ESL 8021        ┌──────────────┐
 浏览器 ───▶│ app (Apache) │◀──────────────────────▶│  freeswitch  │◀── 话机 / 中继
            └──────┬───────┘        /etc/freeswitch │  SIP / RTP   │
                   │  pgsql                         └──────┬───────┘
            ┌──────▼───────┐        xml_cdr (HTTP)          │
            │      db      │◀───────────────────────────────┘  (lua 目录/拨号计划直连 PG)
            └──────────────┘
```

> 分机、拨号计划、网关等配置都存放在 PostgreSQL 中，FreeSWITCH 通过 FusionPBX 提供的
> Lua XML Handler（`languages/mod_lua`）实时读取，因此三个容器必须使用同一套
> `/etc/fusionpbx/config.conf`、`/etc/freeswitch` 与 `/usr/share/freeswitch/scripts`。

完整的使用教程（登录、建域、分机、拨号计划、注册、通话、话单、排障）见
[USAGE.md](USAGE.md)。

## 1. 组成

| 文件 | 作用 |
| --- | --- |
| `Dockerfile` | 基于 `php:8.3-apache`，安装 FusionPBX 需要的 PHP 扩展（pdo_pgsql、gd、intl、ldap、mbstring、opcache），配置 Apache 与 PHP |
| `docker-compose.yml` | 编排 `app`（FusionPBX Web）、`db`（PostgreSQL 16）与 `freeswitch`（SIP 服务），声明端口、健康检查与数据卷 |
| `.env.example` | 环境变量模板，复制为 `.env` 后按需修改 |
| `docker/apache.conf` | Apache 虚拟主机：`DocumentRoot=/var/www/fusionpbx`、`AllowOverride All`（`.htaccess` 需要） |
| `docker/php.ini` | PHP 运行参数（上传大小、内存、时区、OPcache） |
| `docker/docker-entrypoint.sh` | 容器入口：修正共享卷属主，以 `www-data` 执行初始化脚本，然后前台启动 Apache |
| `docker/fusionpbx-init.php` | 首次初始化脚本：生成配置、播种 FreeSWITCH 配置、等待数据库、建表、建域、应用默认数据、建管理员 |
| `docker/freeswitch.Dockerfile` | 从源码编译 FreeSWITCH（含 mod_lua、mod_sofia、mod_xml_cdr、pgsql 支持），Debian 布局 `/etc/freeswitch` |
| `docker/freeswitch-modules.conf` | 编译进 FreeSWITCH 镜像的模块清单，需与 init 脚本生成的 `modules.conf.xml` 保持一致 |
| `docker/freeswitch-entrypoint.sh` | FreeSWITCH 容器入口：等待 app 容器生成配置，然后前台启动 `freeswitch -nf` |
| `.dockerignore` | 构建上下文排除项（`.git`、`.env` 等） |

数据卷：

| 卷 | 挂载点 | 内容 |
| --- | --- | --- |
| `db_data` | `/var/lib/postgresql/data` | 数据库数据，**必须备份** |
| `fusionpbx_cache` | `/var/cache/fusionpbx` | FusionPBX 文件缓存，可随时清空 |
| `fusionpbx_config` | `/etc/fusionpbx` | 由 app 容器生成的 `config.conf`（数据库连接、ESL 口令、路径），FreeSWITCH 只读挂载 |
| `freeswitch_conf` | `/etc/freeswitch` | FreeSWITCH 配置目录，首次启动时从 `app/switch/resources/conf` 播种，之后由 app 容器维护 |
| `freeswitch_scripts` | `/usr/share/freeswitch/scripts` | FusionPBX 的 Lua 脚本（XML Handler、语音信箱等），由 app 容器复制，FreeSWITCH 只读挂载 |
| `freeswitch_data` | `/var/lib/freeswitch` | FreeSWITCH 的 sqlite 核心库、录音、语音留言等文件 |

## 2. 前置要求

- Docker Engine 24+，Docker Compose v2（`docker compose` 子命令）
- 建议至少 4 GB 可用内存（首次初始化会创建两百多张表；FreeSWITCH 编译需要约 10 分钟）
- 端口 `8080`（Web）、`5060`（SIP）、`5080`（SIP 中继）、`8021`（ESL）与
  `16384-16484/udp`（RTP）未被占用

## 3. 构建与启动（可直接照做的命令序列）

以下命令都在仓库根目录（`docker-compose.yml` 所在目录）执行。

### 步骤 1：准备环境变量

```bash
cp .env.example .env
```

作用：生成 compose 使用的变量文件。至少修改下面三项，其余保持默认即可。

```dotenv
DB_PASSWORD=换成你自己的数据库密码
ADMIN_PASSWORD=换成你自己的管理员密码
FUSIONPBX_DOMAIN=localhost        # 浏览器访问用的主机名
```

### 步骤 2：构建镜像

```bash
docker compose build
```

作用：构建两个镜像。

- `fusionpbx:local`：基于 `php:8.3-apache`，安装 pdo_pgsql / gd / intl / ldap / mbstring /
  opcache 扩展，写入 Apache 与 PHP 配置，并把 FusionPBX 代码复制到 `/var/www/fusionpbx`。
- `freeswitch:local`：从源码编译 FreeSWITCH 1.10.12（含 sofia-sip、spandsp、mod_lua、
  mod_sofia、mod_xml_cdr，并启用 PostgreSQL 支持），目录布局与 Debian 包一致
  （`/etc/freeswitch`、`/usr/share/freeswitch`、`/var/lib/freeswitch`）。首次构建需要
  下载源码并编译，约 10 分钟；之后会命中构建缓存。

### 步骤 3：启动服务

```bash
docker compose up -d
```

作用：启动三个容器。`db` 是 PostgreSQL 16，数据写入 `db_data` 卷；`app` 是 FusionPBX，
等待 `db` 健康检查通过后启动，并把容器 80 端口映射到宿主机 `${HTTP_PORT}`（默认 8080）；
`freeswitch` 等待 app 容器生成 `/etc/freeswitch` 与 `/etc/fusionpbx/config.conf` 后启动。
`docker compose up -d --build` 可以在启动前顺带重新构建。

确认状态：

```bash
docker compose ps
```

作用：三个服务都应为 `Up`（`app`、`freeswitch` 显示 `healthy`）。

### 步骤 4：等待首次初始化完成

```bash
docker compose logs -f app
```

作用：观察自动初始化过程。看到 `FusionPBX initialisation finished` 即可（首次约 1-2 分钟，
之后重启只需几秒）。`Ctrl+C` 退出日志跟踪，不会停止容器。

日志示例：

```
==> wrote /etc/fusionpbx/config.conf
==> seeded the FreeSWITCH configuration in /etc/freeswitch
==> copied the FreeSWITCH lua scripts to /usr/share/freeswitch/scripts
==> wrote the FreeSWITCH configuration files in /etc/freeswitch/autoload_configs
==> database is reachable
==> /var/www/fusionpbx/core/upgrade/upgrade_schema.php
==> configured the switch paths and the call detail record import
==> created domain localhost
==> /var/www/fusionpbx/core/upgrade/upgrade_domains.php
==> created the docker access control for the event socket

==============================================================
 FusionPBX initialisation finished
   URL:      http://localhost/
   Domain:   localhost
   Username: admin
   Password: (value of ADMIN_PASSWORD)
==============================================================
```

如果日志末尾是 `ERROR: ... failed with exit code ...`，说明初始化失败，容器会按重启策略
重试；先查看 `docker compose logs db` 与 `.env` 中的数据库配置。

### 步骤 5：访问并登录

在浏览器打开：

```
http://localhost:8080
```

作用：进入 FusionPBX 登录页。使用 `ADMIN_USERNAME` / `ADMIN_PASSWORD` 登录，登录后跳转到
`/core/dashboard/` 即表示 Web 应用、数据库和初始化数据全部正常。

未设置 `ADMIN_PASSWORD` 时，密码是初始化时随机生成的一次性密码，只在第一次创建管理员时打印在日志里（`docker compose logs app | grep Password`）。

> **域名必须与访问地址一致**：FusionPBX 会用浏览器请求的 Host 去 `v_domains` 表里匹配租户。
> 用 `http://localhost:8080` 访问就填 `FUSIONPBX_DOMAIN=localhost`；用局域网 IP 访问就填该 IP，
> 用域名访问就填域名。首次初始化后再改这个值不会自动创建新域，需要在界面「域」中新增。

## 4. 首次初始化做了哪些事

`docker/fusionpbx-init.php` 在每次容器启动时运行，所有步骤都是幂等的（不会覆盖已有数据）：

1. **生成配置**：把环境变量写成 `/etc/fusionpbx/config.conf`（数据库连接、缓存目录、
   `document.root=/var/www/fusionpbx`、ESL 地址与口令、会话 Cookie 策略等）。该文件每次
   启动都会重新生成，所以请以 `.env` 为准，不要在容器内手工修改。
2. **生成 FreeSWITCH 配置**：首次启动时把 `app/switch/resources/conf` 的模板复制到
   `/etc/freeswitch`（名为 volume `freeswitch_conf`，与 FreeSWITCH 容器共享）；随后每次
   启动重写 `autoload_configs/modules.conf.xml`、`event_socket.conf.xml`、
   `xml_cdr.conf.xml`，并把 `switch.conf.xml` 的 RTP 端口段设置为
   `FREESWITCH_RTP_*_PORT`。`FREESWITCH_EXTERNAL_IP` 非空时还会改写 `vars.xml` 的
   `external_rtp_ip` / `external_sip_ip`。
3. **等待数据库**：重试连接 PostgreSQL（默认 60 次 × 2 秒，可用 `DB_WAIT_RETRIES` /
   `DB_WAIT_INTERVAL` 调整）。
4. **创建/升级表结构**：执行 `core/upgrade/upgrade_schema.php`，首次会创建全部表、索引和视图；
   已初始化时用于升级表结构（`FUSIONPBX_RUN_UPGRADE=true`，默认开启）。
5. **创建初始域**：若 `v_domains` 中不存在 `FUSIONPBX_DOMAIN`，则创建并启用。
6. **应用默认数据**：执行 `core/upgrade/upgrade_domains.php`，写入默认设置、菜单、用户组
   （superadmin/admin/user/...）、权限以及各应用的默认数据；同一流程会把 Lua 脚本复制到
   `/usr/share/freeswitch/scripts` 供 FreeSWITCH 使用。
7. **创建管理员**：若用户不存在，则创建账号并加入 `superadmin` 组（密码使用
   `password_hash()`，与 FusionPBX 登录逻辑一致）。

## 5. 环境变量

| 变量 | 默认值 | 说明 |
| --- | --- | --- |
| `HTTP_PORT` | `8080` | 宿主机发布端口，映射到容器 80 |
| `DB_HOST` | `db` | 数据库主机（compose 内为服务名，一般不用改） |
| `DB_PORT` | `5432` | 数据库端口 |
| `DB_NAME` | `fusionpbx` | 数据库名 |
| `DB_USERNAME` | `fusionpbx` | 数据库用户 |
| `DB_PASSWORD` | `fusionpbx` | 数据库密码，**生产环境务必修改** |
| `DB_SSLMODE` | `prefer` | PostgreSQL SSL 模式（`disable` / `prefer` / `require` 等） |
| `ADMIN_USERNAME` | `admin` | 初始管理员用户名 |
| `ADMIN_PASSWORD` | 空（随机生成） | 初始管理员密码，建议显式设置 |
| `ADMIN_EMAIL` | 空 | 管理员邮箱（可选，用于找回密码） |
| `FUSIONPBX_DOMAIN` | `localhost` | 初始域名，必须与浏览器 Host 一致 |
| `FUSIONPBX_COOKIE_SECURE` | `false` | 通过 HTTPS 访问时设为 `true`（Cookie 仅走加密连接） |
| `FUSIONPBX_RUN_UPGRADE` | `true` | 启动时是否执行表结构/默认数据升级 |
| `FUSIONPBX_INIT` | `1` | 设为 `0` 时跳过初始化脚本（仅启动 Apache） |
| `ESL_HOST` | `freeswitch` | ESL 主机，容器内为服务名 |
| `ESL_PORT` | `8021` | ESL 端口，同时写入 FreeSWITCH 的 `event_socket.conf.xml` |
| `ESL_PASSWORD` | `ClueCon` | ESL 口令，**两边由同一变量生成**，修改后重启生效 |
| `FREESWITCH_CDR_URL` | `http://app/app/xml_cdr/xml_cdr_import.php` | 话单回调地址 |
| `FREESWITCH_RTP_START_PORT` | `16384` | RTP 起始端口，需与 compose 发布端口一致 |
| `FREESWITCH_RTP_END_PORT` | `16484` | RTP 结束端口 |
| `FREESWITCH_EXTERNAL_IP` | 空 | 对外通告的地址（宿主机/公网 IP），容器内检测的地址不可达时设置 |
| `FREESWITCH_WAIT_SECONDS` | `180` | FreeSWITCH 容器等待配置生成的最长秒数 |
| `TZ` | `UTC` | 容器时区 |

## 6. 常用运维操作

```bash
# 查看服务状态与健康检查
docker compose ps

# 查看应用日志
docker compose logs -f app

# 进入应用容器
docker compose exec app bash

# 进入数据库
docker compose exec db psql -U fusionpbx -d fusionpbx

# 修改 .env 后重启（例如调整管理员密码不会覆盖已有账号）
docker compose up -d

# 代码或 Dockerfile 变更后重新构建
docker compose build --pull && docker compose up -d

# 清空 FusionPBX 文件缓存
docker compose exec app sh -c 'rm -rf /var/cache/fusionpbx/*'
docker compose restart app

# FreeSWITCH 控制台（容器内）
docker compose exec freeswitch fs_cli
docker compose exec freeswitch fs_cli -x 'status'
docker compose exec freeswitch fs_cli -x 'sofia status'
docker compose exec freeswitch fs_cli -x 'show registrations'

# FreeSWITCH 日志
docker compose logs -f freeswitch

# 重新加载 XML 配置（界面改了分机/拨号计划后通常自动执行）
docker compose exec freeswitch fs_cli -x 'reloadxml'
docker compose exec freeswitch fs_cli -x 'sofia profile internal rescan'
```

宿主机也可以直接用 fs_cli（镜像里已包含）连接发布出的 ESL 端口：

```bash
docker run --rm -it --network host freeswitch:local \
  fs_cli -H 127.0.0.1 -P 8021 -p ClueCon -x 'status'
```

### 备份与恢复

```bash
# 备份数据库
docker compose exec -T db pg_dump -U fusionpbx -d fusionpbx > fusionpbx-$(date +%Y%m%d).sql

# 恢复数据库（会覆盖同名对象，建议先停掉 app）
docker compose stop app
cat fusionpbx-20260101.sql | docker compose exec -T db psql -U fusionpbx -d fusionpbx
docker compose start app
```

录音、语音信箱等文件位于 `freeswitch_data` 卷中，可用 `docker run --rm -v fusionpbx_freeswitch_data:/data -v ${PWD}:/backup alpine tar czf /backup/freeswitch-data.tgz -C /data .` 备份（卷名取决于 compose 项目名）。

### 重置环境

```bash
# 停止并删除容器 + 所有数据卷（数据库会清空，下次启动重新初始化）
docker compose down -v
docker compose up -d --build
```

## 7. HTTPS 与反向代理

容器只提供 HTTP。生产环境请在容器前面部署 Nginx / Traefik / Caddy 终止 TLS，并在 `.env` 中设置：

```dotenv
FUSIONPBX_DOMAIN=pbx.example.com
FUSIONPBX_COOKIE_SECURE=true
HTTP_PORT=8080
```

反向代理需要转发 `Host` 头（不要改写为容器 IP），否则 FusionPBX 无法匹配租户域。

## 8. 本地开发（可选）

需要直接修改代码而不重建镜像时，新增 `compose.override.yml`：

```yaml
services:
  app:
    volumes:
      - .:/var/www/fusionpbx
```

然后 `docker compose up -d`。注意：宿主目录会覆盖镜像内的代码，Windows / macOS 上挂载的
文件属主与容器内 `www-data` 不一致时，请确保宿主文件对所有人可读（必要时执行
`docker compose exec app chown -R www-data:www-data /var/www/fusionpbx`）。

## 9. 已知限制

- 没有编译音频提示音（MOH、语音信箱问候语）。需要放音时把 FreeSWITCH 的
  `sounds` 包解压到 `/usr/share/freeswitch/sounds`（`freeswitch_data` 卷之外，可
  自行挂载），否则相关功能能执行但听不到声音。
- 没有编译 `mod_spandsp`（FreeSWITCH 1.10 需要 spandsp 3.0 接口，而仓库只发布 3.1），
  因此**传真**、`tone_detect` 等依赖它的功能不可用；其余 FusionPBX 常用模块都在。
- 没有编译视频相关模块（`mod_av`、`mod_vpx`），`post_load_modules.conf.xml` 由初始化
  脚本写成空文件，避免启动时报模块缺失。
- FreeSWITCH 在容器内运行，SDP 中通告的是容器地址。话机与 Docker 宿主机不在同一
  网络时，需要在 `.env` 中设置 `FREESWITCH_EXTERNAL_IP=宿主机IP` 才能听到声音。
- 单实例部署：PHP 会话保存在容器内，横向扩容需要共享会话（如 Redis）和外置缓存。
- 修改 `FUSIONPBX_DOMAIN` 不会重命名已有域，请在界面中管理域。
- 修改 `.env` 中的 `DB_*` 后，旧数据仍在原数据库中；更换数据库名等同于全新安装。
- `/etc/freeswitch` 下的 `modules.conf.xml`、`post_load_modules.conf.xml`、
  `event_socket.conf.xml`、`xml_cdr.conf.xml` 由 app 容器在每次启动时重写
  （`.env` 是唯一来源），其它配置文件（如 `sip_profiles/`、`vars.xml`）只在首次
  播种时生成，可自由编辑。
- `v_default_settings` 里的 `switch/*` 路径、`cdr/http_enabled`、`cdr/cidr` 与
  ESL 用的 `docker` 访问控制也由 app 容器维护，界面改动会在下次启动时被覆盖。
