# 数据库自动备份到 GitHub 与 Gitee（双异地副本）

> 建立日期：2026-12-31
> 适用服务器：`39.96.41.191`（Ubuntu 22.04.5 LTS，时区 `Asia/Shanghai`）
> 推送目标（**两个都是公开仓库**）：
> - GitHub `https://github.com/gump2012/water` → 分支 `db-backups`
> - Gitee `https://gitee.com/gump_1_85150091/watergitee` → 分支 `db_backup`
>
> 本文不含任何密码或 token 明文；凭据位置见第 2 节，均以权限位保护。

---

## 0. 一句话概览

宝塔面板每天 **04:00** 把 MySQL `user` 库导出为 `.sql.gz`；系统 cron 每天 **12:00** 运行
`/root/db_backup_to_github.sh`，把**最新一份**备份同时推送到 GitHub 与 Gitee 的独立备份分支。
每个分支永远只有 1 个文件、1 个 commit，因此两个平台上保存的都是"最近一天的异地副本"，
而不是历史归档。

```
[宝塔 cron 04:00]                       [系统 cron 12:00]
/www/server/cron/7da93cf0...    ──►     /root/db_backup_to_github.sh
        │                                        │
        ▼                                        │  取最新一份 .gz，孤儿提交
/www/backup/database/mysql/                      │
  crontab_backup/user/                           ├── 先推 ──► Gitee  watergitee / db_backup
  user_YYYY-MM-DD_04-00-01_mysql_data.sql.gz     │            （国内，可靠）
        （本地归档，逐日累积）                      │
                                                 └── 后推 ──► GitHub water / db-backups
                                                              （境外，带 3 次重试）
```

**为什么用独立分支而不是各仓库的主分支**：备份若进主分支，任何人 clone 代码仓库都会被迫
下载全部历史备份，代码仓库被永久撑大；独立分支 + 每天孤儿提交，使主分支历史完全不受污染，
且被替换掉的旧备份变成不可达对象，平台回收后真正消失。

**为什么 Gitee 先推、GitHub 后推**：服务器位于华北2，到 `github.com:443` 的连接间歇性超时
（实测出现过 `Failed to connect ... after 129786 ms`），而 Gitee 是国内服务、稳定可达。
先推可靠的一边，保证至少有一个异地副本当天落地；GitHub 一边带重试，失败只记 `FAIL`
不影响 Gitee。

### 0.1 设计定位：简单兜底，不是逐日归档

本方案每个分支**只保留最新一份**备份，定位是"服务器整台丢失时能捞回最近一天数据"的
简单兜底，**不承担逐日归档职责**。由此带来两个已知限制（知情接受，不做复杂化）：

1. **某平台当天不可达，则该天快照在该平台缺失，且之后不会补推。**
   例如 12:00 运行时 github.com 不通：Gitee 会拿到当天备份，GitHub 拿不到；次日两边
   分支都会被替换成次日的文件，于是"缺失的那天"在 GitHub 上永久不存在。
   重试（每平台 3 次）只能吸收瞬时抖动，吸收不了持续数小时的不可达。
2. **逐日历史只存在于服务器本地** `/www/backup/database/mysql/crontab_backup/user/`。
   需要回溯某一天时以本地归档为准；若本地已被轮转清掉，则该天数据在两个平台上都找不到。

若日后需要"缺天可补、窗口可回溯"，把"只取最新一份"改为保留 N 天即可（改法见 7.2），
那是唯一需要动脚本的地方。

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
| `/root/.db_backup_token` | `600` | **GitHub** PAT 明文，唯一存放处 |
| `/root/.db_backup_gitee_token` | `600` | **Gitee** 私人令牌明文，唯一存放处 |
| `/root/db-backup-git/` | root | 独立 git 工作目录；两个 remote 的 URL 内嵌各自 token，故整个目录必须保持 root 私有 |
| `/root/db_backup_to_github.log` | `600` | 脚本自记日志（OK / RETRY / FAIL / ABORT / SKIP / WARN） |
| `/root/db_backup_to_github.cron.log` | — | cron 拉起脚本时的 stdout/stderr；**首次自动运行后才会创建** |
| `/root/db_backup_to_github.lock` | — | flock 锁文件，防并发 |
| `/www/watergitee/` | root | Gitee 代码镜像 clone（见下），与备份推送**无关**，仅供代码用途 |

刻意**不**把凭据或备份工作目录放在 `/www/water` 下：该目录是代码仓库，任何落进去的凭据
都有被 `git add` 带进公开仓库的风险。

### 2.1 关于 `/www/watergitee` 这个 clone

```bash
git clone https://gitee.com/gump_1_85150091/watergitee.git /www/watergitee
cd /www/watergitee && git checkout develop && git branch --set-upstream-to=origin/develop develop
```

两点注意：

- 仓库默认分支是 `master`，但它只有 `Initial commit`（2 个 README 文件）；**真正的代码在
  `develop`**（26000+ 文件），所以 clone 后必须切到 `develop`，否则得到的是一个空壳。
- 公开仓库 clone 不需要认证。这个 clone **不参与备份推送**——推送走 `/root/db-backup-git`
  那个最小工作目录（孤儿提交会重写分支，若在这个 clone 里做会把代码工作区搞乱）。

---

## 3. cron 是如何配置的

### 3.1 为什么是 cron 而不是 Supervisor / 宝塔进程守护

Supervisor（含宝塔「进程守护管理器」）解决的是**常驻进程死了自动拉起**，没有"几点几分
执行一次"的调度能力。定时执行是 cron 的职责——宝塔自己的 04:00 备份底层同样是一条
crontab。本任务直接写进系统 crontab，因此**不会出现在宝塔面板的「计划任务」列表里**，
管理它只能用 `crontab` 命令（见第 7、8 节）。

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

**一条 cron 任务同时负责两个平台**，不需要为 Gitee 再加一条。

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
| `/root/db_backup_to_github.log` | 脚本自己 | 结构化结果：`OK:` / `RETRY:` / `FAIL:` / `ABORT:` / `SKIP:` / `WARN:` |
| `/root/db_backup_to_github.cron.log` | cron 的重定向 | 脚本的 stdout/stderr；正常应为空或极少内容 |

**`cron.log` 在首次自动运行前不存在是正常现象**，它的出现本身即可证明 cron 确实触发过。

---

## 4. 脚本的建立过程

### 4.1 前置：确认两个 token 的权限

```bash
# GitHub
curl -sI -H "Authorization: token <GITHUB_TOKEN>" https://api.github.com/user | grep -i x-oauth-scopes
# 期望包含 repo（或至少 public_repo）

# Gitee
curl -s "https://gitee.com/api/v5/user?access_token=<GITEE_TOKEN>"
curl -s "https://gitee.com/api/v5/repos/gump_1_85150091/watergitee/branches?access_token=<GITEE_TOKEN>"
# 能列出分支即代表 token 有效；推送权限在首次 push 时验证
```

### 4.2 写入两个 token 文件

```bash
printf '%s' '<GITHUB_TOKEN>' > /root/.db_backup_token          # 不加换行
chmod 600 /root/.db_backup_token
printf '%s' '<GITEE_TOKEN>'  > /root/.db_backup_gitee_token
chmod 600 /root/.db_backup_gitee_token
```

### 4.3 传输脚本到服务器

脚本含中文注释与 `${}`、引号，直接经 `expect → ssh → bash` 多层传递极易转义出错。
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
/root/db_backup_to_github.sh             # 手动跑一次（GitHub 不通时最长约 5 分钟）
tail -6 /root/db_backup_to_github.log    # 期望两条 OK（Gitee、GitHub 各一）

# GitHub 侧验证（分支应只有 1 个 commit、1 个文件）
curl -s -H "Authorization: token <GITHUB_TOKEN>" \
  "https://api.github.com/repos/gump2012/water/commits?sha=db-backups&per_page=3"
curl -s -H "Authorization: token <GITHUB_TOKEN>" \
  "https://api.github.com/repos/gump2012/water/contents/backups?ref=db-backups"

# Gitee 侧验证
curl -s "https://gitee.com/api/v5/repos/gump_1_85150091/watergitee/branches/db_backup?access_token=<GITEE_TOKEN>"
# 注意：Gitee 的 contents 接口对 .gz 这类二进制文件可能报 size=0，属接口问题；
# 可靠的校验方式是直接下载比对 md5：
curl -sL -o /tmp/dl.gz "https://gitee.com/gump_1_85150091/watergitee/raw/db_backup/backups/<文件名>"
md5sum /tmp/dl.gz   # 与服务器上源文件 md5sum 比对，应完全一致
gzip -t /tmp/dl.gz  # 完整性校验

# 确认两个仓库的主分支未被波及
curl -s -H "Authorization: token <GITHUB_TOKEN>" https://api.github.com/repos/gump2012/water/branches/main
```

连跑两次以验证幂等：第二次应正常替换分支（孤儿提交 + 强推），两边历史仍各为 1 个 commit。

---

## 5. 脚本全文

以下为服务器 `/root/db_backup_to_github.sh` 的逐字内容（md5 `edd78f4898e5db55fff299941ba17301`，LF 换行）：

```bash
#!/bin/bash
# 每天 12:00 由 root crontab 调用：
# 把宝塔最新的 MySQL 备份同时推送到两个公开仓库的独立备份分支：
#   Gitee   gump_1_85150091/watergitee    分支 db_backup   （国内，先推，可靠）
#   GitHub  gump2012/water                分支 db-backups  （境外，后推，带重试）
# 每个分支上只保留最新一份备份文件；采用孤儿提交 + 强制推送，历史永远只有 1 个
# commit，因此被替换掉的旧备份会变成不可达对象，被平台回收后真正消失。
set -uo pipefail

GH_TOKEN_FILE=/root/.db_backup_token
GITEE_TOKEN_FILE=/root/.db_backup_gitee_token
GH_USER=gump2012
GH_REPO=water
GITEE_USER=gump_1_85150091
GITEE_REPO=watergitee
GH_BRANCH=db-backups
GITEE_BRANCH=db_backup
WORK=/root/db-backup-git
SRC=/www/backup/database/mysql/crontab_backup/user
LOG=/root/db_backup_to_github.log
ATTEMPTS=3          # 每个远端的推送尝试次数
ATTEMPT_TIMEOUT=90  # 单次推送的硬超时（秒），避免 TCP 连接挂死拖垮整轮任务
RETRY_GAP=20        # 两次尝试之间的间隔（秒）

log() { echo "$(date '+%F %T') $*" >> "$LOG"; }

# 防止并发（flock 非阻塞拿不到锁就直接退出）
exec 9>/root/db_backup_to_github.lock
flock -n 9 || { log "SKIP: 已有实例在运行"; exit 0; }

mkdir -p "$WORK"
cd "$WORK" || { log "ABORT: 无法进入 $WORK"; exit 1; }
[ -d .git ] || git init -q .

git config user.name "db-backup-bot"
git config user.email "85150091@qq.com"

# 两个 remote 的 URL 内嵌各自 token，每次运行重写，token 只存于 600 权限文件
if [ -r "$GH_TOKEN_FILE" ]; then
    GH_URL="https://x-access-token:$(cat "$GH_TOKEN_FILE")@github.com/${GH_USER}/${GH_REPO}.git"
    if git remote get-url origin >/dev/null 2>&1; then git remote set-url origin "$GH_URL"; else git remote add origin "$GH_URL"; fi
else
    log "WARN: 缺少 $GH_TOKEN_FILE，本次跳过 GitHub 推送"
fi
if [ -r "$GITEE_TOKEN_FILE" ]; then
    GITEE_URL="https://${GITEE_USER}:$(cat "$GITEE_TOKEN_FILE")@gitee.com/${GITEE_USER}/${GITEE_REPO}.git"
    if git remote get-url gitee >/dev/null 2>&1; then git remote set-url gitee "$GITEE_URL"; else git remote add gitee "$GITEE_URL"; fi
else
    log "WARN: 缺少 $GITEE_TOKEN_FILE，本次跳过 Gitee 推送"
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
git branch -M tmp-backup "$GH_BRANCH"

# 带重试的推送：$1=remote  $2=refspec  $3=平台名  $4=远端分支名
push_with_retry() {
    local remote=$1 refspec=$2 label=$3 branch=$4 i
    for i in $(seq 1 "$ATTEMPTS"); do
        if timeout "$ATTEMPT_TIMEOUT" git push -fq "$remote" "$refspec" >>"$LOG" 2>&1; then
            log "OK: 已推送最新备份 ${NAME} 到 ${label} ${branch} 分支（第 ${i} 次尝试）"
            return 0
        fi
        log "RETRY: ${label} 第 ${i}/${ATTEMPTS} 次推送失败，${RETRY_GAP}s 后重试"
        sleep "$RETRY_GAP"
    done
    log "FAIL: ${label} 推送 ${ATTEMPTS} 次均失败（GitHub 常见原因：服务器到 github.com:443 连接超时），详见上方 git 输出"
    return 1
}

# 先推国内 Gitee（可靠），再推境外 GitHub（带重试）；一边失败不影响另一边
if git remote get-url gitee >/dev/null 2>&1; then
    push_with_retry gitee "${GH_BRANCH}:${GITEE_BRANCH}" Gitee "$GITEE_BRANCH"
fi
if git remote get-url origin >/dev/null 2>&1; then
    push_with_retry origin "$GH_BRANCH" GitHub "$GH_BRANCH"
fi

# 抹掉日志里可能残留的 token（兼容 github 的 x-access-token: 与 gitee 的 user: 两种形式）
sed -i -E 's#(https://)[^@/]+:[^@]+@#\1***:***@#g' "$LOG" 2>/dev/null
exit 0
```

---

## 6. 脚本的保险机制（逐条）

| # | 机制 | 代码位置 | 防的是什么 |
| :--- | :--- | :--- | :--- |
| 1 | `flock -n` 非阻塞锁 | `exec 9>...lock` + `flock -n 9` | 上一次运行卡住（如 GitHub 连接挂死）时，12:00 的新触发不会并发互踩，记 `SKIP` 后退出 |
| 2 | 两个 token 都只存 600 文件，脚本内无明文 | `$(cat "$GH_TOKEN_FILE")` 等 | 脚本被误提交/误展示时不泄露凭据 |
| 3 | 每次运行后对日志脱敏 | 末尾 `sed -i -E` | git push 的错误/回显输出可能带 token 的 URL，脱敏后才留在日志里；正则同时覆盖 GitHub 的 `x-access-token:` 与 Gitee 的 `user:` 两种形式 |
| 4 | 缺某个 token 只记 `WARN` 跳过该平台 | 两个 `if [ -r ... ]` | 一边凭据失效不影响另一边继续备份 |
| 5 | 找不到备份即 `ABORT`，**不 push** | `if [ -z "$LATEST" ]` | 宝塔当天备份失败时，不会用空目录强推、把两个平台上仅存的旧备份覆盖掉 |
| 6 | 孤儿提交 + `push -f` | `checkout --orphan` + `branch -M` + `push -fq` | 分支历史恒为 1 个 commit；旧备份不可达后被平台回收，实现真删除；同时避免历史无限膨胀 |
| 7 | 独立工作目录 `/root/db-backup-git` | `WORK=` 变量 | 内嵌 token 的 remote URL 只存在于该目录的 `.git/config`，绝不污染代码仓库 `/www/water` 与镜像 `/www/watergitee` |
| 8 | `set -uo pipefail` 而**不用** `-e` | 第 10 行 | 某个 push 失败时脚本仍能继续推另一个平台并正常记日志，而不是中途崩掉 |
| 9 | 单次推送套 `timeout 90` | `push_with_retry` 内 | 服务器到 github.com 的 TCP 连接可能挂死 130 秒以上；硬超时保证整轮任务不会无限拖长 |
| 10 | 每个平台 3 次重试、间隔 20s | `ATTEMPTS=3` / `RETRY_GAP=20` | 境外网络瞬时抖动（实测发生过一次）可自愈；最坏单平台耗时约 5.5 分钟 |
| 11 | **Gitee 先推、GitHub 后推** | 末尾两个 `if` 的顺序 | 国内链路可靠，保证当天至少有一个异地副本落地；GitHub 失败只降级为"今天少一个副本" |
| 12 | 先 `rm -rf stage backups` 再组装 | 第 57 行 | 不残留上一次的旧文件，保证分支内容与"本次最新备份"严格一致 |
| 13 | 只 `cp` 不 `mv` 源备份 | 第 65 行 | 宝塔的本地归档不被本任务消耗或破坏 |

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

把脚本中"只取最新的一份备份"那段：

```bash
LATEST=$(ls -t "$SRC"/user_*_mysql_data.sql.gz 2>/dev/null | head -1)
...
cp "$LATEST" stage/backups/
```

替换为：

```bash
find "$SRC" -maxdepth 1 -name 'user_*_mysql_data.sql.gz' -mtime -30 -exec cp {} stage/backups/ \;
```

并删掉 `cp "$LATEST" stage/backups/` 一行。改完 `bash -n` 检查语法，手动跑一次确认
两个分支的文件数都变成 30 以内。

### 7.3 改目标仓库或分支

脚本顶部变量集中定义：`GH_USER` / `GH_REPO` / `GH_BRANCH`、`GITEE_USER` / `GITEE_REPO` /
`GITEE_BRANCH`，以及两个 token 文件路径。改分支名后，旧分支需手动删除（见 8.3）。

### 7.4 轮换 token

- **GitHub**：Settings → Developer settings → Personal access tokens 撤销旧 token、生成新 token
  （scope 勾选 `repo`），然后：
  ```bash
  printf '%s' '<新GITHUB_TOKEN>' > /root/.db_backup_token && chmod 600 /root/.db_backup_token
  ```
- **Gitee**：设置 → 私人令牌 撤销并重建（权限勾选 `projects`），然后：
  ```bash
  printf '%s' '<新GITEE_TOKEN>' > /root/.db_backup_gitee_token && chmod 600 /root/.db_backup_gitee_token
  ```

脚本无需任何改动（每次运行都重新读 token 文件并重写 remote URL）。改完手动跑一次验证：

```bash
/root/db_backup_to_github.sh && tail -4 /root/db_backup_to_github.log
```

### 7.5 手动立即跑一次

```bash
/root/db_backup_to_github.sh
tail -6 /root/db_backup_to_github.log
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

# 2) 删除脚本、两个 token、工作目录、日志、锁
rm -f  /root/db_backup_to_github.sh
rm -f  /root/.db_backup_token /root/.db_backup_gitee_token
rm -rf /root/db-backup-git
rm -f  /root/db_backup_to_github.log /root/db_backup_to_github.cron.log /root/db_backup_to_github.lock

# 3) 如不再需要 Gitee 代码镜像（可选）
rm -rf /www/watergitee
```

宝塔的 04:00 本地备份**不受影响**，仍会继续产生。

### 8.3 停止对外公开（删除两个平台的备份分支）

```bash
git push https://github.com/gump2012/water.git --delete db-backups
git push https://gitee.com/gump_1_85150091/watergitee.git --delete db_backup
```

注意删除分支只是让提交**不可达**：平台会在一段时间后才回收这些 blob，期间知道 commit
SHA 的人理论上仍可取到。若要立即彻底清除，只能重建仓库或联系平台支持。
两个仓库的主分支（`main` / `develop`）自始至终未包含任何备份，删除备份分支不影响代码。

---

## 9. 故障排查

| 现象 | 原因 | 处理 |
| :--- | :--- | :--- |
| 日志 `SKIP: 已有实例在运行` | 上一次运行未结束（多为 GitHub 连接挂死） | `ps aux \| grep db_backup` 看是否真在跑；确认无进程后 `rm -f /root/db_backup_to_github.lock` 再手动执行 |
| 日志 `ABORT: ... 没有任何备份文件` | 宝塔 04:00 备份当天没跑 | `ls -lt /www/backup/database/mysql/crontab_backup/user/` 确认；到宝塔面板检查该计划任务与磁盘空间 |
| 日志 `WARN: 缺少 ...token...` | 对应 token 文件被删或权限不对 | 按 7.4 重建；`chmod 600` |
| 日志 `RETRY:` 后跟 `OK:` | 境外网络瞬时抖动，重试后自愈 | 无需处理 |
| 日志 `FAIL: GitHub 推送 3 次均失败` 但 Gitee 是 `OK` | 服务器到 `github.com:443` 不通（北京 ECS 的常见间歇性问题） | Gitee 副本已落地，数据不丢；稍后手动跑 7.5 补推 GitHub；长期频繁失败可考虑给服务器配代理或接受"GitHub 为尽力而为的第二副本" |
| 分支上缺某一天的快照 | **预期行为**，见 0.1：只保留最新一份，缺的天不会补推 | 需要该天数据时从服务器本地归档 `/www/backup/database/mysql/crontab_backup/user/` 取；若要求窗口可回溯，按 7.2 改为保留 N 天 |
| 日志 `FAIL: Gitee ...` | Gitee token 失效或限流 | 用 4.1 的 curl 验证 token；Gitee 对推送频率有限流，正常每天一次不会触发 |
| 12:00 后日志无任何新行 | cron 没触发 | `systemctl is-active cron`；`grep CRON /var/log/syslog \| tail`；确认 `crontab -l` 里那行还在、未被注释 |
| Gitee contents API 报文件 `size: 0` | Gitee 接口对二进制文件的已知 quirks | 不是真损坏；按 4.4 的方式下载文件比对 md5 验证 |
| 某分支 commit 数 > 1 | 有人改用了普通提交 | 本脚本设计为恒 1 个；若被手工 push 过普通 commit，手动跑一次脚本即恢复孤儿提交 |
| `/www/watergitee` 里只有 2 个 README | 停在默认分支 `master`（空壳） | `cd /www/watergitee && git checkout develop` |

---

## 10. 安全须知（重要）

1. **备份内容是公开的。** `gump2012/water`（GitHub）与 `gump_1_85150091/watergitee`（Gitee）
   经各自 API 核实均为 public。任何匿名访问者打开
   `github.com/gump2012/water/tree/db-backups/backups` 或
   `gitee.com/gump_1_85150091/watergitee/raw/db_backup/backups/<文件名>` 即可下载当日备份。
   备份内含真实业务数据（建立时点：6 个用户手机号、3 条收货地址、20 笔订单、admin 密码哈希）。
   这是知情后的选择；若日后店铺产生真实客户数据，应改为私有仓库或加密后上传。
2. **两个 token 都曾出现在聊天记录中。** 建议尽快按 7.4 轮换。
3. **不要把 token 或 SSH 密码写进任何 git 跟踪的文件**（含 `AGENTS.md`、本目录文档）。
   本文档刻意只写占位符 `<GITHUB_TOKEN>` / `<GITEE_TOKEN>`。
4. `/root/db-backup-git/.git/config` 的两个 remote URL 内嵌 token，该目录权限必须保持 root
   私有；切勿把它复制、打包或提交到任何地方。
5. `/www/watergitee` 是完整代码镜像，其中 `php/.env` 含数据库与 JWT 凭据；该目录不要配置成
   任何站点的 web root。

---

## 11. 从零重建（迁移到新服务器时）

按顺序执行：

```bash
# 1. 两个 token 文件
printf '%s' '<GITHUB_TOKEN>' > /root/.db_backup_token        && chmod 600 /root/.db_backup_token
printf '%s' '<GITEE_TOKEN>'  > /root/.db_backup_gitee_token  && chmod 600 /root/.db_backup_gitee_token

# 2. Gitee 代码镜像（可选，但注意切到 develop）
git clone https://gitee.com/gump_1_85150091/watergitee.git /www/watergitee
git -C /www/watergitee checkout develop

# 3. 脚本（内容见第 5 节；用 base64 方式传输，见 4.3）
#    落盘后：
chmod 700 /root/db_backup_to_github.sh && bash -n /root/db_backup_to_github.sh

# 4. 手动验证一次（期望日志出现两条 OK）
/root/db_backup_to_github.sh && tail -4 /root/db_backup_to_github.log

# 5. 登记 cron
LINE="0 12 * * * /root/db_backup_to_github.sh >> /root/db_backup_to_github.cron.log 2>&1"
( crontab -l 2>/dev/null; echo "$LINE" ) | crontab -

# 6. 确认
crontab -l | grep db_backup && systemctl is-active cron
```

前提条件：服务器已存在宝塔的每日数据库备份（第 1 节的目录与命名规则），
且 `git`、`flock`（util-linux 自带）、`timeout`（coreutils 自带）、`curl` 可用。
