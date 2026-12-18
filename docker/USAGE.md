# FusionPBX 使用教程（Docker 版）

本文从零开始，讲解如何用本仓库的 compose 栈跑起一套完整 PBX：登录、建域、分机、
拨号计划、出局路由、话机注册、内外线通话、话单查询与常见故障排查。

- 部署结构、环境变量与运维命令见 [README.md](README.md)
- 所有命令都在仓库根目录（`docker-compose.yml` 所在目录）执行
- 示例中的域名是 `localhost`，分机是 `1001` / `1002`，请按自己的环境替换

---

## 1. 启动与登录

### 1.1 启动

```bash
cp .env.example .env          # 首次部署时执行
docker compose build          # 构建 fusionpbx:local 与 freeswitch:local
docker compose up -d          # 启动 db / app / freeswitch
docker compose ps             # 三个服务都应为 Up，app、freeswitch 为 healthy
```

首次启动的等待顺序：

```
db(健康) → app(建表/建域/写配置，1~2 分钟) → freeswitch(读到配置后启动)
```

跟踪初始化日志：

```bash
docker compose logs -f app
# 看到 FusionPBX initialisation finished 即完成
```

跟踪交换机日志（首次可见 `FreeSWITCH Started`、`[sofia] ... internal` 等）：

```bash
docker compose logs -f freeswitch
```

### 1.2 登录 Web 界面

浏览器打开 `http://localhost:8080`，用 `.env` 中的 `ADMIN_USERNAME` / `ADMIN_PASSWORD`
登录（默认 `admin` / 你在 `.env` 里设置的值）。登录后进入 `/core/dashboard/` 即正常。

> **域名必须与浏览地址一致**：FusionPBX 用浏览器请求的 Host 去 `v_domains` 匹配租户。
> 用 `http://localhost:8080` 访问就要有 `localhost` 域（容器首次启动已自动创建）；
> 用 `http://192.168.1.10:8080` 访问就要有 `192.168.1.10` 域，否则登录后提示域名不存在。

界面语言：右上角用户菜单 → **Language**（或 Settings）选择 `Chinese (China)` 后，
菜单变为「账户 / 拨号计划 / 应用 / 高级 / 状态」等中文，下文的英文名称在括号中给出。

登录后建议先看两处状态：

- **状态 → SIP 状态**（Status → SIP Status）：能看到 `internal`（5060）与
  `external`（5080）两个 profile 处于 `RUNNING`，说明 FreeSWITCH 已连上数据库并生成配置。
- **状态 → 注册**（Status → Registrations）：之后话机注册成功会显示在这里。

---

## 2. 建域（Domains）

界面路径：**高级 → 域**（Advanced → Domains）

容器启动时已自动创建 `.env` 中 `FUSIONPBX_DOMAIN` 指定的域。多租户时新增域：

| 字段 | 示例 | 说明 |
| --- | --- | --- |
| Name | `pbx.example.com` | **必须**与访问 Web 界面用的主机名一致 |
| Enabled | `true` | 关闭后该域的分机无法注册 |

保存后，该域的分机、网关、拨号计划都是独立的（数据库按 `domain_uuid` 隔离）。

新增域后，如果要用「域管理员」登录管理，需要在 **账户 → 用户**（Accounts → Users）
里给用户分配该域和 `admin` 组。

---

## 3. SIP Profile（5060 / 5080）

界面路径：**高级 → SIP Profiles**（Advanced → SIP Profiles）

| Profile | 端口 | 用途 |
| --- | --- | --- |
| `internal` | 5060/udp+tcp | 内部分机注册与通话 |
| `external` | 5080/udp+tcp | 对接运营商/中继（网关） |

点击 `internal` 可编辑参数（Parameters 列表），影响容器化部署的关键项：

| 参数 | 默认值 | 说明 |
| --- | --- | --- |
| `sip-port` | `5060` | 必须与 compose 发布的端口一致 |
| `context` | `public` | 未匹配到分机时使用的拨号计划上下文 |
| `rtp-ip` | `$${local_ip_v4}` | 容器内网卡地址，不要填宿主机 IP |
| `ext-rtp-ip` | `$${external_rtp_ip}` | **SDP 里通告的媒体地址**，见 10.3「单通/无声」 |
| `ext-sip-ip` | `$${external_sip_ip}` | SDP 里通告的信令地址，同上 |
| `tls` | `false` | 需要 SIP over TLS 时改为 true 并发布 5061 端口 |

参数修改后点保存，FusionPBX 会自动执行 `reloadxml` + `sofia profile ... rescan`。
若没生效，手动执行（见 11.1）。

> RTP 端口段不是 profile 参数，而是 `switch.conf.xml` 的 `rtp-start-port` /
> `rtp-end-port`。本方案由 `.env` 的 `FREESWITCH_RTP_START_PORT` /
> `FREESWITCH_RTP_END_PORT` 生成，默认 `16384-16484`，与 compose 发布端口一致。

---

## 4. 分机（Extensions）

界面路径：**账户 → 扩展（分机）**（Accounts → Extensions）→ **Add**

新增分机 `1001` 时，最少填这几项：

| 字段 | 示例 | 说明 |
| --- | --- | --- |
| Extension | `1001` | 分机号，也是 SIP 用户名 |
| Password | `Test1001` | **SIP 认证密码**，话机里要填一样的 |
| Number Alias | 空或 `81001` | 对外可拨的别名（例如运营商只给了一个号码） |
| User Context | `localhost` | 默认等于域名；分机通话使用这个上下文找拨号计划 |
| Effective Caller ID Name / Number | `1001` / `1001` | 主叫显示 |
| Voicemail Password | 自动生成 | 语音信箱密码，可改 |
| Enabled | `true` | 关闭后无法注册 |

保存一次即可，**不需要重启 FreeSWITCH**：分机信息存在 PostgreSQL，交换机通过
FusionPBX 的 Lua XML Handler 在注册/呼叫时实时查询。

建议同时创建 `1001`、`1002` 两个分机做内线测试。

可选：**账户 → 用户**（Accounts → Users）创建用户，然后编辑分机 → **Extension User**
把用户和分机绑定，这样就可以用这个账号登录 Web 界面查看自己的语音信箱/话单。

---

## 5. 拨号计划（Dialplan）

界面路径：**拨号计划 → 拨号计划管理器**（Dialplan → Dialplan Manager）

初始化后已有 88 条默认拨号计划，其中常用的：

| 名称 | 作用 |
| --- | --- |
| `local_extension` | 内线互拨（`1001` 拨 `1002`） |
| `user_exists` | 目标分机是否存在检查 |
| `extension-to-voicemail` / `vmain` | 语音信箱 |
| `echo` | 拨 `9196` 回声测试（**无话机时最有用**） |
| `milliwatt` | 拨 `9196` 之外的测试音 |
| `not-found` | 拨错号时的提示 |

查看某条拨号计划的真实 XML：在列表中点 `local_extension`，页面下方有
**Dialplan XML**（也可直接访问 `/app/dialplans/dialplan_xml.php?id=...`）。
排查「拨号没反应」时，先确认这里能生成 XML，说明数据库→交换机的链路正常。

新增自定义拨号计划（例如给某号码加前缀）：

1. Dialplan Manager → **Add**
2. Name：`my-test`；Domain：`localhost`（或 `Global`）；Context：`localhost`；Enabled：`true`
3. Number：`8000`；保存后在详情里 Add → **Action**：`Type=transfer`、`Data=9196`
4. 用分机拨 `8000` 应听到回声

---

## 6. 出局路由与网关（外线）

### 6.1 先建网关（对接运营商 / 上级 SIP）

界面路径：**账户 → 网关**（Accounts → Gateways）→ **Add**

| 字段 | 示例 | 说明 |
| --- | --- | --- |
| Gateway | `provider1` | 网关名，拨号计划里引用 |
| Username / Password | 运营商给的账号 | 注册鉴权 |
| Proxy | `sip.provider.com:5060` 或 `1.2.3.4:5060` | 运营商 SIP 地址 |
| Register | `true` | 需要向运营商注册时开启 |
| From Domain | `sip.provider.com` | 多数运营商要求 |
| Context | `public` | 来电路由的上下文 |
| Enabled | `true` | |

保存后状态可在 **状态 → SIP 状态 → Gateways** 看是否为 `REGED`，
或命令行：

```bash
docker compose exec freeswitch fs_cli -x 'sofia status gateway provider1'
```

### 6.2 再建出局路由

界面路径：**拨号计划 → 出局路由**（Dialplan → Outbound Routes）→ **Add**

| 字段 | 示例 | 说明 |
| --- | --- | --- |
| Route Name | `mobile-9` | 名称 |
| Domain | `localhost` | 生效的域 |
| Dialplan Expression | `^9(\d{11})$` | 匹配 9 开头 + 11 位手机号 |
| Number Translation | Prefix=`空`，Strip=`1` | 去掉前缀 9 后再送出 |
| Gateway | `provider1` | 送到哪个网关 |
| Enabled | `true` | |

保存后在列表里确认路由顺序（自上而下匹配）。然后分机拨 `913812345678`
就会走 `provider1` 出局。

> 没有真实运营商时，可以用「自己注册自己」的方式验证出局链路：
> 网关 Proxy 填 `127.0.0.1:5060`、Username/Password 填某个分机，
> 拨号目标填 `9196`（回声），整条 SIP 链路、拨号计划、话单都会被真实执行一遍。

---

## 7. 话机 / 软电话注册

先取宿主机地址：Windows 上执行 `ipconfig` 找到局域网 IP（例如 `192.168.1.10`）。
软电话按下面的参数填写（以 MicroSIP / Zoiper / Linphone 为例）：

| 参数 | 值 |
| --- | --- |
| 服务器 / SIP Server | `192.168.1.10`（或 `localhost`，仅当软电话也跑在宿主机） |
| 端口 | `5060`，传输 `UDP` |
| 用户名 / 认证名 | `1001` |
| 密码 | 分机 `1001` 的 Password |
| 域 / Domain / Realm | `localhost`（**必须等于创建分机时的域名**） |
| 显示名 | 任意 |
| 编解码 | 勾选 `PCMU`、`PCMA`（G.711），可选 `G722` |

保存后软电话应显示「已注册」。验证：

```bash
# 交换机看到的注册（两条记录：1001、1002）
docker compose exec freeswitch fs_cli -x 'show registrations'

# 某个分机的联系地址
docker compose exec freeswitch fs_cli -x 'sofia_contact 1001@localhost'
```

界面上：**状态 → 注册**（Status → Registrations）也能看到。

> 注册成功但通话没声音，99% 是 SDP 里的地址不对，见 10.3。

---

## 8. 通话验证

### 8.1 内线互拨

两个软电话分别注册 `1001`、`1002`，`1001` 拨 `1002`：

```bash
# 实时看通话（应有两条 channel）
docker compose exec freeswitch fs_cli -x 'show channels'

# 看当前呼叫
docker compose exec freeswitch fs_cli -x 'show calls'

# 看拨号计划匹配情况（排查没反应时打开）
docker compose exec freeswitch fs_cli -x 'console loglevel debug'
docker compose logs -f freeswitch
```

### 8.2 没有话机时的自测（真实 SIP 呼叫 + 真实话单）

FusionPBX 默认已经有 `*9196` 回声测试（拨 `*9196` 会听到自己的声音），可以直接用
交换机自身的回环端点验证「拨号计划 → 接通 → 话单」整条链路：

```bash
# 1) 发起呼叫（loopback 端点会经过域名 localhost 的拨号计划）
docker compose exec freeswitch fs_cli -x 'originate {origination_caller_id_number=1001,origination_caller_id_name=1001}loopback/*9196/localhost &echo'

# 2) 应看到 2 条 channel（a/b leg）
docker compose exec freeswitch fs_cli -x 'show channels'

# 3) 挂断，等待话单入库
docker compose exec freeswitch fs_cli -x 'hupall'
sleep 10

# 4) 两条话单记录（a/b leg），billsec 大于 0 说明确实接通了
docker compose exec -T db psql -U fusionpbx -d fusionpbx -c "select start_stamp, caller_id_number, destination_number, duration, billsec, hangup_cause from v_xml_cdr order by start_stamp desc limit 5;"
```

> 要验证「SIP 注册 + 密码鉴权」，最省事的办法是用手机软电话（第 7 章）；
> 命令行环境下也可以用任意 SIP 客户端向 `宿主机IP:5060` 发 REGISTER，
> 第一次会收到 `401`（带 nonce），带上 Digest 再发就会收到 `200 OK`。

---

## 9. 话单（CDR）

界面路径：**应用 → 通话详单**（Applications → Call Detail Records）

命令行查询：

```bash
docker compose exec -T db psql -U fusionpbx -d fusionpbx -c "
select start_stamp, caller_id_number, destination_number, duration, billsec, hangup_cause
from v_xml_cdr
order by start_stamp desc
limit 10;"
```

字段含义：`duration` 总时长、`billsec` 接通时长（大于 0 说明真的通了）、
`hangup_cause` 挂断原因（`NORMAL_CLEARING` 正常、`USER_BUSY` 忙、`NO_ANSWER` 无应答、
`CALL_REJECTED` 被拒、`SUBSCRIBER_ABSENT` 目标未注册）。

录音文件在 `freeswitch_data` 卷里（`/var/lib/freeswitch/recordings`），界面上
**应用 → 录音**（Applications → Recordings）可试听。

---

## 10. 常见问题排查

### 10.1 ESL 连不上（Web 界面看不到交换机状态）

现象：Dashboard 显示交换机离线，或日志 `Unable to connect to FreeSWITCH`。

```bash
# 1) 交换机是否在监听 8021
docker compose exec freeswitch fs_cli -x 'status'

# 2) app 容器能否连到 freeswitch 的 8021（应为 "Connected"）
docker compose exec app php -r '$f=@fsockopen("freeswitch",8021,$e,$s,3); echo $f?"Connected\n":"FAILED $e $s\n";'

# 3) 口令是否一致（两处必须相同）
docker compose exec app sh -c 'grep event_socket /etc/fusionpbx/config.conf'
docker compose exec freeswitch sh -c 'grep password /etc/freeswitch/autoload_configs/event_socket.conf.xml'
```

常见原因：

- `ESL_PASSWORD` 改过但没重启：`docker compose up -d`（app 重写 config.conf 与
  `event_socket.conf.xml`），再 `docker compose restart freeswitch`。
- `listen-ip` 不是 `0.0.0.0`（必须是 `0.0.0.0`，否则只有交换机自己能连）。
- 交换机没起来：`docker compose logs freeswitch` 看是否有语法错误、端口占用。

### 10.2 分机注册失败

| 现象 | 原因与处理 |
| --- | --- |
| `401/407` 反复 | 密码错；或分机 `Enabled=false` |
| `404 Not Found` | 域名不匹配：软电话的 Domain 与分机的域名（如 `localhost`）不一致，目录里查不到该分机 |
| `403 Forbidden` | 分机的 `auth_acl` / `cidr` 限制了来源 IP |
| 超时、无响应 | 5060/udp 没发布、宿主机防火墙、软电话服务器地址填错；`docker compose ps` 确认端口映射 |
| 注册成功但立刻掉线 | 分机 `max_registrations` 限制；或网络抖动导致 `sip_force_expires` |

排查命令：

```bash
docker compose exec freeswitch fs_cli -x 'sofia profile internal siptrace on'
docker compose logs -f freeswitch      # 观察 REGISTER 与 401/200
docker compose exec freeswitch fs_cli -x 'show registrations'
docker compose exec freeswitch fs_cli -x 'user_exists id 1001 localhost'   # true 表示目录里有
```

### 10.3 单通 / 没有声音

FreeSWITCH 跑在容器里，`vars.xml` 的 `external_rtp_ip` 默认取容器地址（`172.x.x.x`），
宿主机或 LAN 上的话机无法访问这个地址，于是 SDP 里给的媒体地址不可达 → 单通。

处理办法（二选一）：

```bash
# 方式 1：在 .env 里指定宿主机可达地址，然后重启
FREESWITCH_EXTERNAL_IP=192.168.1.10
docker compose up -d
```

```bash
# 方式 2：界面上改（高级 → SIP Profiles → internal → ext-rtp-ip / ext-sip-ip）
# 然后执行
docker compose exec freeswitch fs_cli -x 'sofia profile internal restart'
```

其他检查：

- compose 是否发布了 RTP 段：`docker compose ps` 应看到 `16384-16484/udp`；
- 交换机侧 RTP 端口段是否一致：
  `docker compose exec freeswitch sh -c 'grep rtp- /etc/freeswitch/autoload_configs/switch.conf.xml'`；
- 只通单向时，确认话机开启了对称 RTP（Symmetric RTP）或 NAT 穿透；
- `docker compose exec freeswitch fs_cli -x 'sofia profile internal siptrace on'`
  观察 SDP 中的 `c=` 行是否为可达地址。

### 10.4 话单不入库（v_xml_cdr 为空）

```bash
# 1) 交换机是否配置了回调地址
docker compose exec freeswitch sh -c 'grep -A2 url /etc/freeswitch/autoload_configs/xml_cdr.conf.xml'

# 2) app 容器能否收到（应返回 "access denied" 或空页，不能是连接失败）
docker compose exec freeswitch curl -s -o /dev/null -w '%{http_code}\n' http://app/app/xml_cdr/xml_cdr_import.php

# 3) 交换机日志里的 xml_cdr 报错
docker compose logs freeswitch | grep -i cdr
```

常见原因：

- `FREESWITCH_CDR_URL` 被改错（必须是 `http://app/...`，`app` 是 compose 服务名）；
- 话单回调需要 `cdr http_enabled` 为 `true`、`cdr cidr` 为关闭状态，这两个默认设置由
  容器初始化脚本维护（每次启动都会写回），不要只改其中一半；
- 密码不一致：`xml_cdr.conf.xml` 的 `cred`（`freeswitch:<ESL_PASSWORD>`）必须和
  `xml_cdr_import.php` 读取的值一致，二者都来自同一个 `.env` 变量，改完要**重启
  freeswitch 容器**（模块只在启动时读取配置）；
- 只有「接通时长 > 0」的通话才会有完整话单，未接通的也会有记录，但 `billsec=0`；
- 数据库里查错了域：`select count(*) from v_xml_cdr;`；
- app 容器重启中（Apache 未就绪），交换机投递失败后会按 `retries` 重投。

> 判断「到底有没有投递」最快的方法：看 app 容器的访问日志
> `docker compose logs app | Select-String xml_cdr`，
> 返回 `401` 是口令不一致，`200` 但库里没有记录则是话单内容/设置问题。
> 同一次通话有时会出现 `500` 重投（uuid 已存在），此时话单已经入库，
> `docker compose exec freeswitch grep xml_cdr /var/log/freeswitch/freeswitch.log`
> 看到的 `Got error [500] posting` 属于正常现象，可以忽略。

### 10.5 界面改了配置但交换机没反应

FusionPBX 保存分机/网关/拨号计划后，一般会自动执行 `reloadxml`。如果没生效：

```bash
docker compose exec freeswitch fs_cli -x 'reloadxml'
docker compose exec freeswitch fs_cli -x 'sofia profile internal rescan'
docker compose exec freeswitch fs_cli -x 'sofia profile external rescan'
```

还要确认 `/etc/freeswitch` 是同一个卷：

```bash
docker compose exec app sh -c 'ls -l /etc/freeswitch/freeswitch.xml'
docker compose exec freeswitch sh -c 'ls -l /etc/freeswitch/freeswitch.xml'
```

### 10.6 语音信箱 / 音乐保持没有声音

镜像里没有打包 FreeSWITCH 的提示音（`sounds`）。功能会执行，但听不到语音。
需要时把 FreeSWITCH 的 sounds 包解压到容器的 `/usr/share/freeswitch/sounds`
（例如用 bind mount 挂载到该目录），然后
`docker compose exec freeswitch fs_cli -x 'reloadxml'`。

### 10.7 启动日志里出现 module 加载失败

`modules.conf.xml` 由 app 容器按 `docker/freeswitch-modules.conf` 生成，两者必须一致。
如果手动改过 `/etc/freeswitch/autoload_configs/modules.conf.xml` 引用了镜像里没有编译的模块，
重启 app 容器即可恢复（app 每次启动都会重写该文件）。

### 10.8 端口被占用

```bash
docker compose logs freeswitch | Select-String -Pattern 'bind|Address already in use'
```

Windows 上 5060 常见占用者：其他 SIP 软件、Skype、某些杀毒软件。改 `.env` 里的
`HTTP_PORT` 只能改 Web 端口；SIP 端口需要改 compose 的端口映射并同步修改
`v_sip_profile_settings` 里的 `sip-port`。

---

## 11. 常用命令速查

```bash
# 服务
docker compose ps
docker compose logs -f app
docker compose logs -f freeswitch
docker compose restart freeswitch
docker compose down            # 停止（保留数据）
docker compose down -v         # 停止并清空所有卷（等于重装）

# 交换机
docker compose exec freeswitch fs_cli
docker compose exec freeswitch fs_cli -x 'status'
docker compose exec freeswitch fs_cli -x 'sofia status'
docker compose exec freeswitch fs_cli -x 'sofia status profile internal'
docker compose exec freeswitch fs_cli -x 'show registrations'
docker compose exec freeswitch fs_cli -x 'show channels'
docker compose exec freeswitch fs_cli -x 'show calls'
docker compose exec freeswitch fs_cli -x 'sofia profile internal siptrace on'
docker compose exec freeswitch fs_cli -x 'hupall'
docker compose exec freeswitch fs_cli -x 'reloadxml'

# 数据库
docker compose exec db psql -U fusionpbx -d fusionpbx
docker compose exec -T db psql -U fusionpbx -d fusionpbx -c 'select count(*) from v_xml_cdr;'
docker compose exec -T db pg_dump -U fusionpbx -d fusionpbx > fusionpbx-backup.sql

# 配置
docker compose exec app sh -c 'cat /etc/fusionpbx/config.conf'
docker compose exec freeswitch sh -c 'ls /etc/freeswitch/autoload_configs'
```

---

## 12. 安全提示

- 生产环境务必修改 `ESL_PASSWORD`（默认 `ClueCon` 是公开口令），并**不要**把 8021
  发布到公网（删掉 compose 里的 `8021:8021`，只保留容器内访问）。
- 修改 `DB_PASSWORD`、`ADMIN_PASSWORD`；`ADMIN_PASSWORD` 对已存在的账号无效，
  需要在界面上改密码。
- 对外暴露 5060/5080/RTP 时，建议在 `internal` profile 上配置 `apply-inbound-acl`
  与 `fail2ban`，或只允许固定 IP 段访问。
- 需要 HTTPS 时在容器前面加 Nginx/Traefik/Caddy，并设置 `FUSIONPBX_COOKIE_SECURE=true`。
