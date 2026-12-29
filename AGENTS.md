# Tigshop Project - AI Agent & Architecture Guidelines

> **Notice for AI Assistants**: This document provides the full system architecture, deployment topology, environment configurations, troubleshooting gotchas, and standard operation procedures (SOP) for the **Tigshop** project. Read this carefully before making architectural modifications, deployment suggestions, or code updates.

---

## 0. 快速接入信息（AI 必读）

> ⚠️ **本仓库是公开仓库**：GitHub `gump2012/water` 与 Gitee 镜像 `gump_1_85150091/watergitee` 经 API 核实均为 `public`。
> 因此**本文件不存放任何登录密码**。SSH 密码由使用者在会话中临时提供，或保存在本机不受 git 跟踪的副本 `/Users/gump/Desktop/water/AGENTS.md`（权限 `600`）中。
> 向本仓库提交任何内容前，先确认不含密码、私钥、token 等凭据。

### SSH 登录

```bash
ssh root@39.96.41.191        # 密码不在本文件中，需另行提供
```

- 主机 `39.96.41.191`（华北2 北京），用户 `root` —— 即当前生产服务器。
- 改动服务器配置前，先执行 `dig +short lxxshop.com` 确认域名当前解析到的就是这台机器。
- 服务器**未配置**公钥免密登录，`ssh -o BatchMode=yes` 会直接返回 `Permission denied (publickey,password)`。
- **推荐改用密钥登录**，从根本上避免密码出现在任何文件里：
  ```bash
  ssh-copy-id root@39.96.41.191     # 输入一次密码后，后续免密
  ```

### 非交互式执行远程命令（macOS 注意事项）

开发机 **没有 `sshpass`**（`which sshpass` 为空），但有系统自带的 `/usr/bin/expect`。用 expect 包一层即可脚本化：

```bash
# 保存为 /tmp/rc.exp 并 chmod +x
#!/usr/bin/expect -f
set timeout 300
set cmd [lindex $argv 0]
spawn ssh -o StrictHostKeyChecking=accept-new -o ConnectTimeout=20 root@39.96.41.191 $cmd
expect {
    -re "(?i)password:" { send "$env(SSHPW)\r"; exp_continue }
    eof
}
catch wait result
exit [lindex $result 3]
```

调用方式：
```bash
export SSHPW='<会话中临时提供的密码>'
SCRIPT='<要在服务器上执行的命令>'
/tmp/rc.exp "echo $(printf '%s' "$SCRIPT" | base64) | base64 -d | bash"
```

> 关键技巧：远程命令先 `base64` 编码、到服务器再 `base64 -d | bash`。
> 否则 expect → ssh → bash → mysql 四层引号嵌套几乎无法正确转义（含 `"`、`$`、反引号、中文时尤其容易出错）。
> 密码只通过环境变量传入，不要写死在脚本里；用完 `rm -f /tmp/rc.exp`。
> 另注：macOS 的 zsh 默认开启 `nomatch`，`rm -f /tmp/a*.txt` 若无匹配会**中断整条命令**，清理临时文件时逐个写全路径更稳妥。

### 代码位置

| 位置 | 路径 | Git 远端 / 分支 |
| :--- | :--- | :--- |
| 本地主仓库 | `/Users/gump/Desktop/water/git/watergit/water` | `https://github.com/gump2012/water.git` / `main` |
| 本地 Gitee 镜像 | `/Users/gump/Desktop/water/git/watergitee/watergitee` | `https://gitee.com/gump_1_85150091/watergitee.git` / `develop` |
| 生产服务器 | `/www/water` | `https://github.com/gump2012/water.git` / `main` |
| 本文件（仓库副本） | `/Users/gump/Desktop/water/git/watergit/water/AGENTS.md` | 受 git 跟踪，push 到**公开**的 GitHub；不含密码 |
| 本机根目录副本 | `/Users/gump/Desktop/water/AGENTS.md` | 不在任何 git 仓库内，权限 `600`；比本文件多一条 SSH 密码 |

补充说明：

- GitHub 与 Gitee 是**两套彼此独立的仓库**，不是同一仓库的两个 remote。同步方式是文件级复制内容后，在 Gitee 侧提交到 `develop`。
- 服务器上 `/www/water` 是**单一 Git 仓库**，`php/`、`view/Tigshop-Admin/`、`view/Tigshop-Uniapp/` 都只是它的子目录，不是独立仓库（详见第 2 节 "Source Code Layout"）。
- 两份 AGENTS.md 的**除第 0 节密码那一行以外**的内容应保持一致；同步时不要整文件覆盖，否则会把密码带进公开仓库，或把本文件的公开性提示抹掉。
- 服务器数据库连接方式与账号见 `php/.env`；PHP CLI 为 `/www/server/php/82/bin/php`；supervisorctl 为 `/www/server/panel/pyenv/bin/supervisorctl -c /etc/supervisor/supervisord.conf`。

---

## 1. Project Overview

* **Project Name**: Tigshop E-Commerce Platform
* **Backend Stack**: ThinkPHP 8 (PHP 8.2), MySQL 5.7, Redis, Think-Queue, Swoole
* **Frontend Admin**: Vue 3 + Vite + TypeScript + Element Plus (SPA)
* **Frontend Mobile (H5)**: UniApp (Vue 3 + Vite + TypeScript)
* **Hosting Environment** *(核实于 2026-12-29)*:
  - **Active Production Server**: Ubuntu 22.04.5 LTS ECS Instance (`39.96.41.191`, 华北2 北京), hostname `iZ2zecz8zg17lpanquwnbmZ`, kernel `5.15.0-181-generic`
    - `lxxshop.com` 的 DNS A 记录当前解析到此 IP；80 / 443 / 8001 / 9527 四个站点全部由它提供服务。
    - **改动服务器配置前，务必先执行 `dig +short lxxshop.com` 确认当前生效的 IP**，不要假设下面列出的某台一定是生产机。
  - **Previous / Standby**: Ubuntu 24.04 LTS ECS Instance (`47.104.227.47`, 华北1 青岛) — 目前已不承接 `lxxshop.com` 流量。
  - Management: BT-Panel (宝塔面板)

---

## 2. System Architecture & Topology

```
[ Client Browser / Mobile User ]
       │
       ├── Main Domain (HTTP/S) ───>  https://lxxshop.com:80 / 443
       ├── Admin Panel (HTTPS)  ───>  https://lxxshop.com:9527
       └── UniApp H5 (HTTPS)    ───>  https://lxxshop.com:8001
                                               │
                                               ▼
┌───────────────────────────────────────────────────────────────────────────┐
│ Ubuntu 22.04.5 LTS ECS (`39.96.41.191`)  <-- LIVE                         │
│                                                                           │
│  ┌──────────────────────────────┐        ┌──────────────────────────────┐ │
│  │ Port 8001 (Nginx Site)       │        │ Port 9527 (Nginx Site)       │ │
│  │ UniApp H5 Static Web         │        │ Admin Panel Static Web       │ │
│  │ Root: /www/water/view/       │        │ Root: /www/water/view/       │ │
│  │ Tigshop-Uniapp/dist/build/h5 │        │ Tigshop-Admin/admin-dist     │ │
│  └──────────────┬───────────────┘        └──────────────┬───────────────┘ │
│                 │ /api Proxy                            │ /adminapi Proxy │
│                 └───────────────────┬───────────────────┘                 │
│                                     │                                     │
│  ┌──────────────────────────────┐   │                                     │
│  │ Port 80/443 (Nginx Site)     │   │                                     │
│  │ Let's Encrypt Host & Fallback│───┘                                     │
│  │ Root: /www/water/php         │                                         │
│  └──────────────┬───────────────┘                                         │
│                 │ /api Proxy                                              │
│                 ▼                                                         │
│ ┌──────────────────────────────┐                                          │
│ │ Port 8000 (PHP CLI Service)  │                                          │
│ │ ThinkPHP 8 Application API   │                                          │
│ │ Process Guard: Supervisor    │                                          │
│ └───────────────┬──────────────┘                                          │
│                 │ MySQL Connection                                        │
│                 ▼                                                         │
│ ┌──────────────────────────────┐                                          │
│ │ Port 3306 (MySQL Database)   │                                          │
│ │ DB: `user` | User: `user`    │                                          │
│ └──────────────────────────────┘                                          │
└───────────────────────────────────────────────────────────────────────────┘
```

### Component Breakdown & Credentials

| Component | Endpoint / Location | Tech & Process | Details |
| :--- | :--- | :--- | :--- |
| **MySQL DB** | `localhost:3306` | MySQL 5.7.43 | DB: `user` \| User: `user` \| Pass: `123456` |
| **PHP Backend API**| `http://127.0.0.1:8000` | ThinkPHP 8 / PHP 8.2.31 | Supervisor 守护，程序名 `water-php:water-php_00`；`command=/www/server/php/82/bin/php think run -p 8000`，`directory=/www/water/php/`，`user=www`，`autorestart=true`；配置文件 `/www/server/panel/plugin/supervisor/profile/water-php.ini` |
| **Main Web Entrance**| `https://lxxshop.com` (80/443) | PHP 8.2 + Nginx | Root: `/www/water/php`, Let's Encrypt validation & `/api/` fallback |
| **Admin Panel** | `https://lxxshop.com:9527` | Pure Static + Nginx | Root: `/www/water/view/Tigshop-Admin/admin-dist` |
| **UniApp H5** | `https://lxxshop.com:8001` | Pure Static + Nginx | Root: `/www/water/view/Tigshop-Uniapp/dist/build/h5` |

### Nginx Vhost Config Files (BT-Panel)

| 站点 | 配置文件 | listen | root |
| :--- | :--- | :--- | :--- |
| UniApp H5 | `/www/server/panel/vhost/nginx/lxxshop.com_8001.conf` | `8001 ssl`, `443 ssl`, `443 quic` | `/www/water/view/Tigshop-Uniapp/dist/build/h5` |
| Admin Panel | `/www/server/panel/vhost/nginx/lxxshop.com_9527.conf` | `9527 ssl`, `443 ssl`, `443 quic` | `/www/water/view/Tigshop-Admin/admin-dist` |
| 主站 / PHP | `/www/server/panel/vhost/nginx/lxxshop.com.conf` | `80`, `443 ssl`, `443 quic` | `/www/water/php` |

> ⚠️ 三个 vhost 的 `server_name` 都是 `lxxshop.com` 且都监听 443，实际由 Nginx 加载顺序决定 443 的默认站点。排查 443 行为异常时先确认命中了哪个 conf。

### Source Code Layout on the Server (重要)

`/www/water` 是**一个单一的 Git 仓库**，不是多个子仓库：

```
/www/water/                  ← 唯一的 .git 在这里
├── .git/                    origin = https://github.com/gump2012/water.git, branch = main
├── AGENTS.md
├── php/                     ← 子目录，不是独立仓库
└── view/
    ├── Tigshop-Admin/       ← 子目录，不是独立仓库
    └── Tigshop-Uniapp/      ← 子目录，不是独立仓库
```

**因此在任意子目录执行 `git pull`，拉取的都是整个仓库的全部内容**（`php/` + 两个前端）。
在 `view/Tigshop-Admin` 和 `view/Tigshop-Uniapp` 里各跑一次 `git pull` 是**冗余的**——第二次起只会输出 `Already up to date.`。正确做法是在 `/www/water` 拉一次。

验证命令：
```bash
git -C /www/water rev-parse --show-toplevel     # 应输出 /www/water
git -C /www/water/view/Tigshop-Admin rev-parse --show-toplevel   # 同样输出 /www/water
git -C /www/water remote -v && git -C /www/water branch -vv
```

### Server Toolchain Versions (核实于 2026-12-29)

| 组件 | 版本 | 路径 |
| :--- | :--- | :--- |
| Node.js | v24.18.0 | `/usr/bin/node`（已在默认 `$PATH` 中） |
| npm | 11.16.0 | `/usr/bin/npm` |
| PHP (CLI) | 8.2.31 | `/www/server/php/82/bin/php` |
| MySQL | 5.7.43 | 系统 `mysql` 客户端 |
| Supervisor | 运行中 | `/www/server/panel/pyenv/bin/supervisord -c /etc/supervisor/supervisord.conf` |

> Supervisor 主配置 `/etc/supervisor/supervisord.conf` 通过 `[include] files = /www/server/panel/plugin/supervisor/profile/*.ini` 加载各程序。
> 注意 `pgrep supervisord` **匹配不到**该进程（进程名是 pyenv 的 `python`），请用 `ps -eo pid,ppid,cmd | grep supervisor` 或 `supervisorctl status` 判断。

---

## 3. Core Environment Configurations

### 1) Backend PHP (`php/.env`)
```ini
[DB]
TYPE = mysql
HOST = localhost
NAME = user
USER = user
PASS = 123456
PORT = 3306
```

### 2) Admin Frontend (`view/Tigshop-Admin/.env.production`)
该文件**受 git 跟踪**，服务器与仓库内容一致（2026-12-29 核实）：
```env
VITE_NODE_ENV = production
# 接口请求域名
VITE_BASE_URL = https://lxxshop.com:9527
# 接口全局业务请求后缀
VITE_REQUEST_URL_PREFIX = /adminapi
# 后台地址基础目录
VITE_BASE_DIR = 
VITE_SOCKET_URL = 

# 是否多商户
VITE_IS_MERCHANT = 1
# 是否Pro版本
VITE_IS_PRO = 1
# 是否跨境
VITE_IS_OVERSEAS = 0
# 是否B2B
VITE_IS_B2B = 0
# 是否S2B2C
VITE_IS_VENDOR = 0
```

### 3) UniApp H5 Frontend (`view/Tigshop-Uniapp/.env.production` & `manifest.json`)
* **`.env.production`**（同样受 git 跟踪，服务器与仓库一致）:
  ```env
  VITE_NODE_ENV = production

  # api请求地址
  VITE_API_URL = https://lxxshop.com:8001
  # api请求地址前缀
  VITE_API_PREFIX = /api/
  # 图片请求地址
  VITE_STATIC_RESOURCE = static/mini
  # socket请求地址
  VITE_SOCKET_URL = 

  VITE_IS_MERCHANT = 0
  VITE_IS_PRO = 0
  VITE_IS_B2B = 0
  VITE_IS_OVERSEAS = 0
  VITE_PROXY = 0
  ```
  > ⚠️ **H5 的接口域名是 `:8001`，不是 `:9527`**（旧文档此处写错）。实测：`https://lxxshop.com:8001/api/home/home/index` 返回 JSON `code:0`；`:9527/api/...` 返回的是后台 SPA 的 HTML；`https://lxxshop.com/api/...` 返回 404。8001 站点自带 `/api` 反代到 8000 的 PHP 服务。
* **`src/manifest.json`**:
  ```json
  "h5" : {
      "router" : {
          "mode" : "history",
          "base" : "/"
      }
  }
  ```

---

## 4. Key Gotchas & Troubleshooting Knowledge (AI Instructions)

1. **SSL & Port Redirection Gotcha**:
   - When deploying SSL on custom ports (e.g. 9527, 8001), **NEVER** enable BT-Panel's "Force HTTPS" (强制 HTTPS) toggle. It injects a `rewrite ^(/.*)$ https://$host$1 permanent;` rule that strips the port number and causes 301 redirect loops to Port 443 (`https://lxxshop.com/`).
   - Always ensure `listen <port> ssl;` contains the **`ssl`** keyword in the Nginx site config.

2. **PHP Disabled Functions**:
   - ThinkPHP CLI commands require `passthru`, `exec`, `shell_exec`, `proc_open`, `system`. These must be removed from `disable_functions` in BT-Panel PHP Settings.

3. **PHP `fileinfo` Extension & Low RAM Compilation**:
   - The captcha module (`ajcaptcha`) requires the `fileinfo` PHP extension.
   - Compiling `fileinfo` on a 2GB RAM ECS causes OOM crashes. **Must** enable Swap space before compilation:
     ```bash
     dd if=/dev/zero of=/var/swapfile bs=1M count=2048 && chmod 600 /var/swapfile && mkswap /var/swapfile && swapon /var/swapfile
     ```

4. **UniApp Build Error (`.user.ini` Permission Blocked)**:
   - BT-Panel automatically locks `.user.ini` in web root directories using `chattr +i`.
   - If `npm run build:h5` fails with `EPERM: Operation not permitted`, unlock and remove the file:
     ```bash
     chattr -i /www/water/view/Tigshop-Uniapp/dist/build/h5/.user.ini
     rm -f /www/water/view/Tigshop-Uniapp/dist/build/h5/.user.ini
     ```

5. **Reset Admin Password**:
   - To reset the `admin` account password to `123456` via CLI:
     ```bash
     php -r '$hash = password_hash("123456", PASSWORD_DEFAULT); $m = new mysqli("127.0.0.1", "user", "123456", "user"); $s = $m->prepare("UPDATE admin_user SET password = ? WHERE username = \"admin\""); $s->bind_param("s", $hash); $s->execute();'
     ```

6. **PHP Swoole Extension Missing (`topthink/think-swoole`)**:
   - `composer install` fails with `topthink/think-swoole requires ext-swoole >= 4.4.8`.
   - **Fix**: Install the `swoole` extension in BT-Panel PHP 8.2 settings before running `composer install`. Also run `composer self-update` to eliminate PHP 8.2 return-type notices.

7. **Composer Disabled Functions**:
   - Running `composer install` requires `putenv`, `proc_open`, `proc_get_status` in addition to `passthru`, `exec`, `shell_exec`, `system`. All these must be removed from `disable_functions` in BT-Panel PHP 8.2 settings.

8. **Node.js & npm Path Environment in BT-Panel**:
   - **当前状态（2026-12-29 核实）**：服务器上 `node -v` = `v24.18.0`、`npm -v` = `11.16.0`，位置是 `/usr/bin/node` 与 `/usr/bin/npm`，**已经在默认 `$PATH` 中**，非交互式 SSH（`ssh host 'npm run build:h5'`）也能直接调用，通常无需再做下面的处理。
   - BT Node.js 版本管理器另外装在 `/www/server/nodejs/v24.18.0/`（注意是 `v24.18.0`，不是旧文档写的 `v24.18.1`）。如果哪天切回用 BT 管理的 Node，其 `bin` 目录不在默认 `$PATH`，才需要写全局 profile：
     ```bash
     cat >/etc/profile.d/nodejs.sh <<'EOF'
     export PATH=/www/server/nodejs/v24.18.0/bin:$PATH
     EOF
     chmod +x /etc/profile.d/nodejs.sh
     grep -q '/www/server/nodejs/v24.18.0/bin' /root/.bashrc || echo 'export PATH=/www/server/nodejs/v24.18.0/bin:$PATH' >> /root/.bashrc
     source /etc/profile.d/nodejs.sh && source /root/.bashrc
     ```
   - 排查顺序：先 `which node npm && node -v`，确认用的是哪一套，再决定要不要改 PATH。

9. **Static Storage Alias (`/storage/`) in Nginx**:
   - **当前状态（2026-12-29 核实）**：三个 vhost 里**都没有** `location /storage/` 配置块，且 `/www/water/php/public/storage/` 目录**不存在**。商品图等媒体资源实际走外部图床域名 `https://img.lxxshop.com/...`（OSS），不依赖本机 `storage` 目录，所以现在图片显示正常。
   - 一个容易误判的现象：`https://lxxshop.com:8001/storage/xxx` 会返回 **200**，但那不是真实文件——8001 是 SPA，`try_files` 兜底把 `index.html` 返回了。而 `https://lxxshop.com/storage/xxx` 返回 **404**。排查图片 404 时不要用 8001 的返回码判断文件是否存在。
   - **如果将来改成本地存储上传文件**，则必须：
     1. 创建目录 `/www/water/php/public/storage/`；
     2. 在 Admin(`9527`) 与 H5(`8001`) 两个 vhost 中都加上：
        ```nginx
        location /storage/ {
            alias /www/water/php/public/storage/;
        }
        ```
        否则 `https://lxxshop.com:9527/storage/...`、`https://lxxshop.com:8001/storage/...` 会 404 图裂。
     3. 注意两个 vhost 里已有的 `location ~* (...|\.env.*|...)$` 与 `location ~* /(\.git|node_modules|runtime)/` 拒绝规则，新增的 `/storage/` 前缀匹配优先级低于正则匹配，若冲突需改用 `^~ /storage/`。

10. **Supervisor / PHP 8000 端口管理**:
    - **正确的重启方式是用 supervisorctl，不要直接 `pkill`**（`autorestart=true` 会让 supervisor 立刻再拉起一个，和手工 nohup 的进程抢 8000 端口）：
      ```bash
      SUP="/www/server/panel/pyenv/bin/supervisorctl -c /etc/supervisor/supervisord.conf"
      $SUP status                      # 期望看到 water-php:water-php_00   RUNNING
      $SUP restart water-php:water-php_00
      $SUP tail -f water-php:water-php_00 stderr
      ```
      日志文件：`/www/server/panel/plugin/supervisor/log/water-php.out.log` 与 `water-php.err.log`（各限 2MB）。
    - 进程树长这样（`php think run` 是父进程，它再 fork 出真正监听 8000 的 PHP 内置服务器）：
      ```
      supervisord (1616)
        └── /www/server/php/82/bin/php think run -p 8000
              └── /www/server/php/82/bin/php -S 0.0.0.0:8000 -t /www/water/php/public /www/water/php/public/router.php
      ```
    - 如果端口 8000 被残留进程占住导致重启失败：
      ```bash
      lsof -i:8000 | awk 'NR>1 {print $2}' | xargs -r kill -9
      ```
      杀完再 `$SUP status` 确认 supervisor 已自动拉起，**不要**再手工 `nohup php think run`。
    - ⚠️ `pgrep supervisord` 匹配不到进程（实际进程名是 pyenv 的 `python`），别据此误判 supervisor 没在运行。

11. **服务器工作区有 200+ 个"已修改"文件（纯权限位噪声）**:
    - `git -C /www/water status` 会列出约 **234 个 `M` 文件**，全部集中在 `php/vendor/` 与 `php/runtime/`，例如：
      ```
      M php/vendor/bin/carbon
      M php/vendor/aliyuncs/oss-sdk-php/build-phar.sh
      ```
    - 用 `git -C /www/water diff --summary` 可确认这些**全是 `mode change 100755 => 100644` 之类的权限位变化，没有任何内容改动**，成因是仓库 `core.fileMode = true` 而服务器上这些文件的可执行位被改过（拷贝/解压/面板操作都可能触发）。
    - **影响**：`git pull` 在快进且不触碰这些文件时能成功；一旦上游提交改到了其中某个文件，就会报 `Your local changes to the following files would be overwritten by merge` 而中断部署。
    - **推荐处理**（让 git 忽略权限位，一次性消除噪声）：
      ```bash
      git -C /www/water config core.fileMode false
      git -C /www/water status --porcelain | wc -l    # 应大幅下降
      ```
      这是**仓库级本地配置**，不会提交、不影响其他人，也不会改动文件内容。
    - 若不想改配置，则部署前先确认这些改动确实只是权限位，再决定是否 `git stash` / `git checkout --`。
    - 另有两个未跟踪项，属正常遗留，`git pull` 不受影响：`php/.well-known/`（SSL 签发验证目录）、`php/database/demo.sql.bak`。

12. **首页装修数据（轮播图 / 广告位）不在代码里**:
    - H5 首页的轮播图、图片广告等由后台"装修"配置驱动，存放在 MySQL `decorate` 表（H5 首页为 `decorate_id=56`、`decorate_type=1`、`is_home=1`）的 JSON 字段中。
    - **两个字段职责不同**：`data` 是发布版（`getAppHomeDecorate()` 读取它渲染线上首页），`draft_data` 是草稿（后台编辑器读写它）。`publishDecorate()` 发布时会写入 `data` 并**清空** `draft_data`。
    - 所以直接改库时必须**同时更新 `data` 和 `draft_data`**，否则下次在后台点"发布"会用旧草稿把改动覆盖回去。
    - 数据库存的是 snake_case（`pic_list` / `pic_url` / `pic_link`），接口经 `Decorate` 模型的 `camelCase()` 转成 camelCase（`picList` / `picUrl` / `picLink`）后返回给前端。手写 JSON 入库要用 snake_case。
    - 这类改动是**纯数据变更，不需要重新 `npm run build:h5`**，刷新页面即生效。

---

## 5. Deployment SOP (Standard Operating Procedure)

> 全部命令都在**生产服务器 `39.96.41.191`** 上执行。登录：`ssh root@39.96.41.191`

### Step 0 — 部署前检查（每次都要做）

```bash
# 1) 确认当前 lxxshop.com 真的指向你要操作的这台机器
dig +short lxxshop.com                      # 期望输出 39.96.41.191

# 2) 确认仓库状态：分支、落后多少、有无本地改动
git -C /www/water branch -vv                # 期望 * main <sha> [origin/main]
git -C /www/water fetch --dry-run origin    # 看有没有新提交可拉
git -C /www/water status --porcelain | wc -l
```

⚠️ 第 3 条如果输出 200+，那是**纯权限位噪声**（见"Gotcha 11"），不是真的代码改动。先用 `git -C /www/water diff --summary | head` 确认全是 `mode change`，再执行 `git -C /www/water config core.fileMode false` 消除，否则 `git pull` 可能报 `Your local changes ... would be overwritten by merge` 而中断。

### Step 1 — 拉取代码（只需一次）

`/www/water` 是**单一仓库**，`php/`、`view/Tigshop-Admin/`、`view/Tigshop-Uniapp/` 都只是子目录。
所以**在仓库根拉一次就已经把后端和两个前端全部更新了**：

```bash
cd /www/water && git pull
```

下面这种"分别进各子目录各拉一次"的写法也能跑通（git 会自动向上找到 `/www/water/.git`），但**第 2、3 次是冗余的**，只会输出 `Already up to date.`：

```bash
cd /www/water/view/Tigshop-Admin  && git pull    # 冗余：内容已在上一步拉完
cd /www/water/view/Tigshop-Uniapp && git pull    # 冗余：同上
```

### Scenario A: 更新后端 PHP（`php/`）

PHP 是解释型语言，**不需要编译**：

```bash
cd /www/water && git pull
```

然后重启 API 服务。**必须用 supervisorctl，不要 `pkill` + `nohup`**（`autorestart=true` 会让 supervisor 立刻再拉一个进程，和手工起的抢 8000 端口）：

```bash
SUP="/www/server/panel/pyenv/bin/supervisorctl -c /etc/supervisor/supervisord.conf"
$SUP status                                # 期望 water-php:water-php_00   RUNNING
$SUP restart water-php:water-php_00
$SUP status                                # 再确认一次已回到 RUNNING
```

> 很多改动其实**连重启都不需要**：ThinkPHP 每次请求都重新加载 PHP 代码。只有改了 `.env`、`config/` 下的配置，或常驻内存的状态时才需要重启。
> 反过来，**改数据库里的装修数据（首页轮播图等）既不用重启也不用构建**，刷新页面即生效。

### Scenario B: 构建 Admin 后台（`view/Tigshop-Admin/`）

```bash
cd /www/water/view/Tigshop-Admin
npm run build:prod
```

- `build:prod` 实际执行 `vite build --mode production`，读取 `.env.production`。
- 输出目录 `admin-dist`（由 `vite.config.ts` 的 `outDir: "admin-dist"` 指定），正好是 9527 站点的 nginx root，**构建完即生效，无需重启 nginx**。
- `node_modules` 已存在；若报模块缺失再执行 `npm install`。
- 浏览器需强制刷新（`Cmd + Shift + R` / `Ctrl + F5`）。

### Scenario C: 构建 UniApp H5（`view/Tigshop-Uniapp/`）

```bash
cd /www/water/view/Tigshop-Uniapp
npm run build:h5
```

- `build:h5` 实际执行 `uni build`，读取 `.env.production`（注意 `VITE_API_URL = https://lxxshop.com:8001`）。
- 输出目录 `dist/build/h5`，正好是 8001 站点的 nginx root，**构建完即生效，无需重启 nginx**。
- ⚠️ 若报 `EPERM: Operation not permitted` 且指向 `.user.ini`，按 "Gotcha 4" 先 `chattr -i` 解锁再删（BT 面板会给 web 根目录的 `.user.ini` 加不可变属性）。当前该文件不存在，属预防性提示。
- 构建耗时较长（数分钟），建议在 `screen` / `tmux` 里跑，或用 `nohup ... > /tmp/build_h5.log 2>&1 &` 后 `tail -f` 观察。
- 浏览器需强制刷新（`Cmd + Shift + R` / `Ctrl + F5`）。

### Scenario D: 全栈一键部署

> ⚠️ 旧文档里的一键命令是 `... > /dev/null 2>&1 & && cd ...`，`& &&` 是 **bash 语法错误**（`syntax error near unexpected token '&&'`），整条命令根本无法执行。以下为修正版：

```bash
set -e
SUP="/www/server/panel/pyenv/bin/supervisorctl -c /etc/supervisor/supervisord.conf"

cd /www/water && git pull                                   # 一次拉全（后端 + 两个前端）
$SUP restart water-php:water-php_00                         # 重启 PHP API
cd /www/water/view/Tigshop-Admin  && npm run build:prod     # 构建后台
cd /www/water/view/Tigshop-Uniapp && npm run build:h5       # 构建 H5
$SUP status                                                 # 收尾确认
```

需要真正的一行式（例如通过 `ssh host '...'` 远程执行）时用这个：

```bash
bash -c 'set -e; SUP="/www/server/panel/pyenv/bin/supervisorctl -c /etc/supervisor/supervisord.conf"; cd /www/water && git pull && $SUP restart water-php:water-php_00 && cd view/Tigshop-Admin && npm run build:prod && cd ../Tigshop-Uniapp && npm run build:h5 && $SUP status'
```

### Step 2 — 部署后验证（必做）

```bash
# PHP API 存活
curl -s -o /dev/null -w "8000 -> %{http_code}\n" http://127.0.0.1:8000/

# H5 首页接口应返回 JSON（code:0），且 moduleList 非空
curl -sk "https://lxxshop.com:8001/api/home/home/index" | head -c 200; echo

# 三个站点的首页 HTTP 状态
for u in "https://lxxshop.com/" "https://lxxshop.com:9527/" "https://lxxshop.com:8001/"; do
  curl -sk -o /dev/null -w "$u -> %{http_code}\n" --max-time 15 "$u"
done

# 构建产物时间戳是否为刚刚
ls -la --time-style=long-iso /www/water/view/Tigshop-Admin/admin-dist/index.html
ls -la --time-style=long-iso /www/water/view/Tigshop-Uniapp/dist/build/h5/index.html
```

### 不需要构建/重启的改动（避免白跑一遍部署）

| 改动类型 | 需要做什么 |
| :--- | :--- |
| `php/` 下的 PHP 业务代码 | `git pull` 即可（ThinkPHP 每次请求重新加载） |
| 数据库数据（商品、装修/轮播图、配置表） | **什么都不用做**，刷新页面即生效 |
| `.env` / `config/` 配置 | `git pull` + `supervisorctl restart water-php:water-php_00` |
| Admin 前端源码 | `git pull` + `npm run build:prod` |
| UniApp H5 源码 | `git pull` + `npm run build:h5` |
| Nginx 配置 | 改完 `nginx -t && nginx -s reload` |
