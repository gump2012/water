# 数据库自动备份到 GitHub（`db-backups` 分支）

> 建立日期：2026-12-31
> 适用服务器：`39.96.41.191`（Ubuntu 22.04.5 LTS，时区 `Asia/Shanghai`）
> 目标仓库：`https://github.com/gump2012/water`（**公开仓库**）的 `db-backups` 分支
> 本文不含任何密码或 token 明文；凭据位置见第 2 节，均以权限位保护。

---

## 0. 一句话概览

宝塔面板每天 **04:00** 把 MySQL `user` 库导出为 `.sql.gz`；系统 cron 每天 **12:00** 运行
`/root/db_backup_to_github.sh`，把**最新一份**备份推送到 GitHub 的 `db-backups` 分支。
该分支永远只有 1 个文件、1 个 commit，因此 GitHub 上保存的始终是"最近一天的异地副本"，
而不是历史归档。

```
[宝塔 cron 04:00]                      [系统 cron 12:00]
/www/server/cron/7da93cf0...    ──►    /root/db_backup_to_github.sh
        │                                       │
        ▼                                       │  取最新一份 .gz
/www/backup/database/mysql/                     │
  crontab_backup/user/                          ▼
  user_YYYY-MM-DD_04-00-01_mysql_data.sql.gz    /root/db-backup-git/  （独立 git 工作目录）
        （本地归档，逐日累积）                     │  孤儿提交 + push -f
                                                ▼
                                    GitHub gump2012/water
                                      分支 db-backups/backups/
                                      （仅 1 个文件、1 个 commit）
```

**为什么用独立分支而不是 `main`**：备份若进 `main`，任何人 clone 代码仓库都会被迫下载
全部历史备份，代码仓库被永久撑大；独立分支 + 每天孤儿提交，使 `main` 的历史完全不受污染，
且被替换掉的旧备份变成不可达对象，GitHub 回收后真正消失。

---

## 1. 备份源：宝塔的每日数据库备份

宝塔「计划任务」里有一条每天 04:00 的备份任务，它在系统 crontab 中体现为：

```
0 4 * * *  /www/server/cron/7da93cf0c8b6c800ef85840af2de03de >> /www/server/cron/7da93cf0....log 2>&1
```

产物落在：

```
/www/backup/database/mysql/crontab_backup/user/user_YYYY-MM-DD_04-00-01_mysql_data.sql.gz
```

单份约 244 KB（gzip 后）。本脚本**只读取、不修改、不删除**这个目录。

查看现有备份：

```bash
ls -lt /www/backup/database/mysql/crontab_backup/user/
```

---

## 2. 服务器上的文件清单

| 路径 | 权限 | 作用 |
| :--- | :--- | :--- |
| `/root/db_backup_to_github.sh` | `700` | 推送脚本本体（全文见第 5 节） |
| `/root/.db_backup_token` | `600` | GitHub PAT 明文，**唯一存放处**；脚本运行时读取 |
| `/root/db-backup-git/` | root | 独立 git 工作目录；`.git/config` 的 remote URL 内嵌 token，故整个目录必须保持 root 私有 |
| `/root/db_backup_to_github.log` | `600` | 脚本自记日志（OK / FAIL / ABORT / SKIP） |
| `/root/db_backup_to_github.cron.log` | — | cron 拉起脚本时的 stdout/stderr；**首次自动运行后才会创建** |
| `/root/db_backup_to_github.lock` | — | flock 锁文件，防并发 |

刻意**不**放在 `/www/water` 下：该目录是代码仓库，任何落进去的凭据都有被 `git add` 带进
公开仓库的风险。

---

## 3. cron 是如何配置的

### 3.1 为什么是 cron 而不是 Supervisor / 宝塔进程守护

Supervisor（含宝塔「进程守护管理器」）解决的是**常驻进程死了自动拉起**，没有"几点几分
执行一次"的调度能力。定时执行是 cron 的职责——宝塔自己的 04:00 备份底层同样是一条
crontab。本任务直接写进系统 crontab，因此**不会出现在宝塔面板的「计划任务」列表里**，
管理它只能用 `crontab` 命令（见第 6 节）。

### 3.2 实际执行的配置命令

添加时采用"读出 → 追加 → 装回"的方式，避免覆盖宝塔已有的两条任务：

```bash
CRON_LINE="0 12 * * * /root/db_backup_to_github.sh >> /root/db_backup_to_github.cron.log 2>&1"

crontab -l > /tmp/cron.cur 2>/dev/null || : > /tmp/cron.cur
if grep -qF "db_backup_to_github.sh" /tmp/cron.cur; then
    echo "已存在，跳过添加"
else
    { cat /tmp/cron.cur; echo "$CRON_LINE"; } > /tmp/cron.new
    crontab /tmp/cron.new
fi
rm -f /tmp/cron.cur /tmp/cron.new
```

### 3.3 五个字段的含义

```
0  12  *  *  *   /root/db_backup_to_github.sh ...
│  │   │  │  │
│  │   │  │  └─ 星期几：* = 每天
│  │   │  └─── 月份：  * = 每月
│  │   └───── 日期：  * = 每天
│  └───────── 小时：  12
└──────────── 分钟：  0
```

即每天 **12:00:00** 触发一次。服务器时区经 `timedatectl` 核实为 `Asia/Shanghai (CST, +0800)`，
所以这就是北京时间 12 点，不是 UTC。

### 3.4 配置后的验证命令

```bash
systemctl is-active cron        # 期望 active；cron 守护进程本身由 systemd 托管
crontab -l | grep db_backup     # 期望看到 0 12 * * * 那一行
timedatectl | grep -E "Time zone|Local time"
```

### 3.5 两个日志文件的区别

| 文件 | 谁写 | 内容 |
| :--- | :--- | :--- |
| `/root/db_backup_to_github.log` | 脚本自己 | 结构化结果：`OK:` / `FAIL:` / `ABORT:` / `SKIP:` |
| `/root/db_backup_to_github.cron.log` | cron 的重定向 | 脚本的 stdout/stderr；正常应为空或极少内容 |

**`cron.log` 在首次自动运行前不存在是正常现象**，它的出现本身即可证明 cron 确实触发过。

---

## 4. `db_backup_to_github.sh` 的建立过程

### 4.1 前置：确认 token 权限

```bash
curl -sI -H "Authorization: token <GITHUB_TOKEN>" https://api.github.com/user | grep -i x-oauth-scopes
# 期望包含 repo（或至少 public_repo）

curl -s -H "Authorization: token <GITHUB_TOKEN>" https://api.github.com/repos/gump2012/water \
  | grep -o '"push":true'
# 期望命中，表示有推送权限
```

### 4.2 写入 token 文件

```bash
printf '%s' '<GITHUB_TOKEN>' > /root/.db_backup_token   # 不加换行
chmod 600 /root/.db_backup_token
```

### 4.3 传输脚本到服务器

脚本含中文注释与 `${}`、引号，直接经 `expect → ssh → bash` 三层传递极易转义出错。
采用的办法是**本地 base64 编码、服务器端解码落盘**，再用 md5 校验完整性：

```bash
# 本地
B64=$(base64 -i db_backup_to_github.sh | tr -d '\n')
ssh root@39.96.41.191 "echo '$B64' | base64 -d > /root/db_backup_to_github.sh"

# 服务器
chmod 700 /root/db_backup_to_github.sh
md5sum /root/db_backup_to_github.sh      # 与本地 md5 比对
bash -n /root/db_backup_to_github.sh     # 语法检查，期望 No syntax errors
```

### 4.4 手动测试与线上验证

```bash
/root/db_backup_to_github.sh             # 手动跑一次
tail -5 /root/db_backup_to_github.log    # 期望 OK: 已推送最新备份 ...

# GitHub 侧验证（分支应只有 1 个 commit、1 个文件）
curl -s -H "Authorization: token <GITHUB_TOKEN>" \
  "https://api.github.com/repos/gump2012/water/commits?sha=db-backups&per_page=3"
curl -s -H "Authorization: token <GITHUB_TOKEN>" \
  "https://api.github.com/repos/gump2012/water/contents/backups?ref=db-backups"

# 确认 main 未被波及
curl -s -H "Authorization: token <GITHUB_TOKEN>" \
  https://api.github.com/repos/gump2012/water/branches/main
```

连跑两次以验证幂等：第二次应正常替换分支（孤儿提交 + 强推），历史仍为 1 个 commit。

---

## 5. 脚本全文

以下为服务器 `/root/db_backup_to_github.sh` 的逐字内容（md5 `fc296172506893d2b3322213bb4815c6`，LF 换行）：

```bash
#!/bin/bash
# 每天 12:00 由 root crontab 调用：
# 把宝塔最新的 MySQL 备份推送到 GitHub 仓库 gump2012/water 的 db-backups 分支。
# 分支上只保留最新一份备份文件；采用孤儿提交 + 强制推送，历史永远只有 1 个
# commit，因此被替换掉的旧备份会变成不可达对象，被 GitHub 回收后真正消失。
set -uo pipefail

TOKEN_FILE=/root/.db_backup_token
WORK=/root/db-backup-git
SRC=/www/backup/database/mysql/crontab_backup/user
BRANCH=db-backups
LOG=/root/db_backup_to_github.log

log() { echo "$(date '+%F %T') $*" >> "$LOG"; }

# 防止并发（flock 非阻塞拿不到锁就直接退出）
exec 9>/root/db_backup_to_github.lock
flock -n 9 || { log "SKIP: 已有实例在运行"; exit 0; }

[ -r "$TOKEN_FILE" ] || { log "ABORT: 缺少 $TOKEN_FILE"; exit 1; }
TOKEN=$(cat "$TOKEN_FILE")

mkdir -p "$WORK"
cd "$WORK" || { log "ABORT: 无法进入 $WORK"; exit 1; }
[ -d .git ] || git init -q .

git config user.name "db-backup-bot"
git config user.email "85150091@qq.com"
URL="https://x-access-token:${TOKEN}@github.com/gump2012/water.git"
if git remote get-url origin >/dev/null 2>&1; then
    git remote set-url origin "$URL"
else
    git remote add origin "$URL"
fi

# 只取最新的一份备份
rm -rf stage backups
mkdir -p stage/backups
LATEST=$(ls -t "$SRC"/user_*_mysql_data.sql.gz 2>/dev/null | head -1)
if [ -z "$LATEST" ]; then
    log "ABORT: $SRC 下没有任何备份文件"
    rm -rf stage
    exit 1
fi
cp "$LATEST" stage/backups/
NAME=$(basename "$LATEST")

# 孤儿提交：历史只保留当前这一个 commit
git branch -D tmp-backup >/dev/null 2>&1
git checkout --orphan tmp-backup >/dev/null 2>&1
git rm -rfq --cached . >/dev/null 2>&1
mv stage/backups backups
rmdir stage
git add -A backups
git commit -qm "db backup $(date '+%Y-%m-%d %H:%M') | latest: ${NAME}"
git branch -M tmp-backup "$BRANCH"

if git push -fq origin "$BRANCH" >>"$LOG" 2>&1; then
    log "OK: 已推送最新备份 ${NAME} 到 ${BRANCH} 分支"
else
    log "FAIL: push 失败，详见上方 git 输出"
fi

# 抹掉日志里可能残留的 token
sed -i 's#x-access-token:[^@]*@#x-access-token:***@#g' "$LOG" 2>/dev/null
exit 0
```

---

## 6. 脚本的保险机制（逐条）

| # | 机制 | 代码位置 | 防的是什么 |
| :--- | :--- | :--- | :--- |
| 1 | `flock -n` 非阻塞锁 | `exec 9>...lock` + `flock -n 9` | 上一次运行卡住（如网络挂起）时，12:00 的新触发不会并发互踩，记 `SKIP` 后退出 |
| 2 | token 只存 600 文件，脚本内无明文 | `TOKEN=$(cat "$TOKEN_FILE")` | 脚本被误提交/误展示时不泄露凭据 |
| 3 | 每次运行后对日志脱敏 | `sed -i 's#x-access-token:...#'` | git push 的错误输出可能回显带 token 的 URL，脱敏后才落盘 |
| 4 | 缺 token 即 `ABORT` 退出 | `[ -r "$TOKEN_FILE" ] \|\| ...` | 不会带着空凭据去 push 产生一堆认证失败噪声 |
| 5 | 找不到备份即 `ABORT`，**不 push** | `if [ -z "$LATEST" ]` | 宝塔当天备份失败时，不会用空目录强推、把 GitHub 上仅存的旧备份覆盖掉 |
| 6 | 孤儿提交 + `push -f` | `checkout --orphan` + `branch -M` + `push -fq` | 分支历史恒为 1 个 commit；旧备份不可达后被 GitHub 回收，实现真删除；同时避免历史无限膨胀 |
| 7 | 独立工作目录 `/root/db-backup-git` | `WORK=` 变量 | token 内嵌的 remote URL 只存在于该目录的 `.git/config`，绝不污染代码仓库 `/www/water` |
| 8 | `set -uo pipefail` 而**不用** `-e` | 第 6 行 | push 失败时脚本仍能走到 `FAIL:` 日志分支并正常退出，而不是中途崩掉留下半截状态 |
| 9 | 先 `rm -rf stage backups` 再组装 | 第 37 行 | 不残留上一次的旧文件，保证分支内容与"本次最新备份"严格一致 |
| 10 | 只 `cp` 不 `mv` 源备份 | 第 45 行 | 宝塔的本地归档不被本任务消耗或破坏 |

---

## 7. 如何修改

### 7.1 改执行时间

```bash
crontab -e        # 编辑 root 的 crontab，改 0 12 * * * 那两个数字
```

常见改法：

| 需求 | 写法 |
| :--- | :--- |
| 每天 13:30 | `30 13 * * *` |
| 每天 12:00 和 20:00 各一次 | `0 12,20 * * *` |
| 每 6 小时一次 | `0 */6 * * *` |
| 仅工作日 12:00 | `0 12 * * 1-5` |

改完无需重启任何服务，cron 每分钟重读 crontab，下一次触发即生效。

### 7.2 改保留策略（恢复成保留 30 天）

把脚本第 39 行：

```bash
LATEST=$(ls -t "$SRC"/user_*_mysql_data.sql.gz 2>/dev/null | head -1)
```

替换为：

```bash
find "$SRC" -maxdepth 1 -name 'user_*_mysql_data.sql.gz' -mtime -30 -exec cp {} stage/backups/ \;
```

并删掉紧随其后的 `cp "$LATEST" stage/backups/` 一行即可。改完 `bash -n` 检查语法，
手动跑一次确认分支文件数变成 30 以内。

### 7.3 改目标仓库或分支

脚本顶部变量：`BRANCH=db-backups`；第 29 行 URL 中的 `gump2012/water.git`。
改分支名后，旧分支需手动删除（见 8.3）。

### 7.4 轮换 token

GitHub → Settings → Developer settings → Personal access tokens 撤销旧 token、生成新 token
（scope 勾选 `repo`），然后：

```bash
printf '%s' '<新TOKEN>' > /root/.db_backup_token
chmod 600 /root/.db_backup_token
/root/db_backup_to_github.sh && tail -1 /root/db_backup_to_github.log   # 立即验证
```

脚本无需任何改动（每次运行都重新读 token 文件并重写 remote URL）。

### 7.5 手动立即跑一次

```bash
/root/db_backup_to_github.sh
tail -3 /root/db_backup_to_github.log
```

---

## 8. 如何停用与删除

### 8.1 暂停（保留配置，暂不执行）

```bash
crontab -e
# 在该行行首加 # 注释掉：
# 0 12 * * * /root/db_backup_to_github.sh >> /root/db_backup_to_github.cron.log 2>&1
```

### 8.2 彻底删除任务

```bash
# 1) 移除 crontab 行（保留宝塔原有任务）
crontab -l | grep -v db_backup_to_github | crontab -

# 2) 删除脚本、token、工作目录、日志、锁
rm -f  /root/db_backup_to_github.sh
rm -f  /root/.db_backup_token
rm -rf /root/db-backup-git
rm -f  /root/db_backup_to_github.log /root/db_backup_to_github.cron.log /root/db_backup_to_github.lock
```

宝塔的 04:00 本地备份**不受影响**，仍会继续产生。

### 8.3 停止对外公开（删除 GitHub 分支）

```bash
git push https://github.com/gump2012/water.git --delete db-backups
```

注意删除分支只是让提交**不可达**：GitHub 会在一段时间后才回收这些 blob，期间知道 commit
SHA 的人理论上仍可取到。若要立即彻底清除，只能重建仓库或联系 GitHub 支持。
`main` 分支自始至终未包含任何备份，删除 `db-backups` 不影响代码。

---

## 9. 故障排查

| 现象 | 原因 | 处理 |
| :--- | :--- | :--- |
| 日志出现 `SKIP: 已有实例在运行` | 上一次运行未结束（多为网络卡住） | `ps aux \| grep db_backup` 看是否真在跑；确认无进程后 `rm -f /root/db_backup_to_github.lock` 再手动执行 |
| 日志出现 `ABORT: ... 没有任何备份文件` | 宝塔 04:00 备份当天没跑 | `ls -lt /www/backup/database/mysql/crontab_backup/user/` 确认；到宝塔面板检查该计划任务与磁盘空间 |
| 日志出现 `ABORT: 缺少 /root/.db_backup_token` | token 文件被删或权限不对 | 按 7.4 重建；`chmod 600` |
| 日志出现 `FAIL: push 失败` | token 失效 / 无权限 / 网络 | 日志里 `FAIL` 上方即 git 原始报错；用 4.1 的两条 curl 验证 token 与权限 |
| 12:00 后日志无任何新行 | cron 没触发 | `systemctl is-active cron`；`grep CRON /var/log/syslog \| tail`；确认 `crontab -l` 里那行还在、未被注释 |
| GitHub 分支文件不是最新的 | 当天脚本未成功运行 | 看日志最后一条的时间戳；必要时按 7.5 手动补跑 |
| 分支 commit 数 > 1 | 有人改用了普通提交 | 本脚本设计为恒 1 个；若被手工 push 过普通 commit，手动跑一次脚本即恢复孤儿提交 |

---

## 10. 安全须知（重要）

1. **备份内容是公开的。** `gump2012/water` 经 GitHub API 核实为 `public`，任何匿名访问者
   打开 `github.com/gump2012/water/tree/db-backups/backups` 即可下载当日备份。备份内含真实
   业务数据（建立时点：6 个用户手机号、3 条收货地址、20 笔订单、admin 密码哈希）。
   这是知情后的选择；若日后店铺产生真实客户数据，应改为私有仓库或加密后上传。
2. **token 曾出现在聊天记录中。** 建议尽快按 7.4 轮换。
3. **不要把 token 或 SSH 密码写进任何 git 跟踪的文件**（含 `AGENTS.md`、本目录文档）。
   本文档刻意只写路径与占位符 `<GITHUB_TOKEN>`。
4. `/root/db-backup-git/.git/config` 的 remote URL 内嵌 token，该目录权限必须保持 root 私有；
   切勿把它复制、打包或提交到任何地方。

---

## 11. 从零重建（迁移到新服务器时）

按顺序执行：

```bash
# 1. token 文件
printf '%s' '<GITHUB_TOKEN>' > /root/.db_backup_token && chmod 600 /root/.db_backup_token

# 2. 脚本（内容见第 5 节；用 base64 方式传输，见 4.3）
#    落盘后：
chmod 700 /root/db_backup_to_github.sh && bash -n /root/db_backup_to_github.sh

# 3. 手动验证一次
/root/db_backup_to_github.sh && tail -2 /root/db_backup_to_github.log

# 4. 登记 cron
LINE="0 12 * * * /root/db_backup_to_github.sh >> /root/db_backup_to_github.cron.log 2>&1"
( crontab -l 2>/dev/null; echo "$LINE" ) | crontab -

# 5. 确认
crontab -l | grep db_backup && systemctl is-active cron
```

前提条件：服务器已存在宝塔的每日数据库备份（第 1 节的目录与命名规则），
且 `git`、`flock`（util-linux 自带）、`curl` 可用。
