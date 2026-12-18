# LTI 1.3 接入演示脚本

> 演示对象：本地联调环境（[lti-dev/README.md](../lti-dev/README.md)）。用 `http://localhost:8080` 上的 Moodle 扮演学校官方 Moodle。
> 时长：约 13 分钟（不含问答）。演示中的通信过程见 [lti-architecture.md](lti-architecture.md)。
> 辅助命令：`scripts/lti-demo.sh`。本文中的所有步骤都已在 2026-12-09 实际走过一遍；2026-12-16 起联调环境改用课程级工具注册，学生启动已重新验证。

## 演示要传达的三件事

1. **学生从官方 Moodle 点一下就能进入代码评测工具**：不用另外注册，也不用再输一次密码。
2. **身份和基础资料是通过 LTI 1.3 自动传过来的**：姓名、邮箱、学号、官方用户名、角色、来源课程都在一次签名消息里。
3. **我们自己几乎没写协议代码**：用的是 Moodle 自带的 LTI 工具功能。接下来要开发的是身份补充、看板显示和 Agent API 加固。

## 演示前准备（提前 10 分钟）

### 1. 环境

```bash
scripts/lti-demo.sh up
```

```bash
scripts/lti-demo.sh seed
```

```bash
scripts/lti-demo.sh check
```

```bash
scripts/lti-demo.sh reset
```

- 所有准备命令都通过 `scripts/lti-demo.sh` 执行。`up`、`seed`、`status`、`down` 会转交给 `scripts/lti-dev.sh`。
- `up` 第一次运行会安装 Moodle，需要 3–5 分钟。等待期间会打印 `.`，每 30 秒打印一行容器日志。之后再运行约 15 秒。
- `seed` 可以重复运行。它会创建演示账号和课程、把 `test` 课程发布为 LTI 资源，并在官方课程 `PROG101` 中注册课程级工具（与生产相同的步骤，规格 §8.2）。
- `check` 全部显示 ✓ 才能开始。如果提示没有注册，重新运行 `seed`。`reset` 不会删除注册。
- `reset` 把两边恢复到“还没有人启动过”的状态：
  - 删除官方课程里的外部工具活动。
  - 删除 LTI 自动创建的账号，解除教师绑定。
  - 让所有人退出登录。

### 2. 账号

```bash
scripts/lti-demo.sh accounts
```

这条命令会显示密码。**请在共享屏幕之前执行**，或者打印出来放在手边。

| 站点 | 身份 | 用户名 | 用途 |
|---|---|---|---|
| 模拟官方 Moodle | 教师 | `t.tanaka` | 场景 2：添加活动 |
| 模拟官方 Moodle | 学生 | `s.suzuki`（学号 S2026001） | 场景 3、5 |
| 自建 Moodle | 本地教师 | `ltidev_toolteacher` | 不在演示中使用；试用教师自助注册页面时登录 |

### 3. 浏览器

两个站点都在 `localhost` 上，Cookie 会互相影响，所以教师和学生要使用**互不共享 Cookie 的两个窗口**：

- **窗口 A（教师）**：Chrome 普通窗口。
- **窗口 B（学生）**：Chrome 无痕窗口。

另外准备：

- 两个窗口都允许 `localhost:8080` 弹出窗口。否则学生启动时要多点一次“在新窗口打开”链接。
- 一个字体调大的终端，用来运行 `scripts/lti-demo.sh show`。
- 可以提前在旁边打开 [lti-architecture.md](lti-architecture.md) 的图 4（学生启动时序图）。

## 场景 1：开场——两边已经“握过手”（2 分钟）

**操作**：在终端运行：

```bash
scripts/lti-demo.sh show
```

**讲解**：

- 第 1 节“平台注册”：官方课程的教师在自己的课程里添加了一个课程级工具，填入我们给的地址和 RSA 公钥；我们这边再记下官方 Moodle 生成的编号。不需要大学站点管理员。
  - `iss` 是官方 Moodle 的地址，`client_id` 是官方 Moodle 给这个课程级工具分配的编号，`deployment_id` 是这个工具的编号（typeid）。
  - 之后每条启动消息都要用官方 Moodle 的私钥签名，我们用它公开的公钥（JWKS）验证。
- 第 2 节“发布资源”：我们把 `test` 课程发布成了 LTI 资源，它有一个 uuid。官方课程里的工具只记录这个 uuid（“カスタムパラメータ” `id=…`），用来指定要打开哪门课程。（之前联调时发布过的测验级资源可能也会列出，不影响演示。）
- 第 3–5 节目前都是“（无）”：还没有任何人从官方 Moodle 进来过。

## 场景 2：教师在官方课程里添加活动（2 分钟）

**操作（窗口 A）**：

1. 打开 http://localhost:8080，用 `t.tanaka` 登录。
2. 进入 `Programming I (simulated official course)`。打开编辑模式，选择“添加活动或资源”，再选 “CodeRunner Agent (PROG101)” 这个课程级外部工具。
   - 也可以直接打开 `seed` 最后打印的添加活动链接。
3. 活动名填 `Programming exercises`，其他保持默认。
4. 点击 **Save and return to course**。

**讲解**：

- 打开哪门课程，已经在添加工具时由“カスタムパラメータ” `id=<uuid>` 定好（场景 1 第 2 节的 uuid），教师添加活动时不用再选择，也不用登录我们这边。学生进入课程后自己选择测验。
- 成绩不回传到官方成绩簿，以我们这边的成绩簿为准。这样教师添加工具和活动时要改的设置最少。

## 场景 3：学生一键进入（核心场景，4 分钟）

**可选准备（用于展示 id_token）**：在窗口 B 打开开发者工具 → Network，勾选 **Preserve log**。

**操作（窗口 B）**：

1. 打开 http://localhost:8080，用 `s.suzuki` 登录。
2. 进入课程，点击刚才添加的 **Programming exercises** 活动。
3. 新标签页打开后，**直接显示自建 Moodle 的 `test` 课程首页**，课程中列出 `test quiz`，没有出现登录页。
   - 如果浏览器拦截了弹窗，点击页面上的 “Open in new window” 链接。

**讲解**：

- 学生在我们这边从来没有账号，也没有输入过任何密码。
- 学生已经选入这门课程，可以打开课程中的任何测验。

**操作（终端）**：

```bash
scripts/lti-demo.sh show
```

**讲解**（对照输出）：

| 输出 | 说明 |
|---|---|
| 第 3 节：官方 sub 4 → 新建账号，`auth = lti`，用户名 `enrol_lti_13_…` | 第一次进入时自动建号。以 (官方地址, 官方用户 id) 作为唯一标识，以后每次进入都对应这个账号 |
| 姓名 Hanako Suzuki、邮箱 | 来自 LTI 消息，每次进入都会同步 |
| 学号 S2026001 | 官方 Moodle 发送的学号（`lis.person_sourcedid`），由本项目插件在登录时保存，并写入账号的 ID number（规格 §6.2） |
| 第 4 节：`lti` 选课，`student` 角色在“课程 #2” | 自动选课，角色作用于整门课程 |
| 第 5 节：官方活动和官方课程 | 启动消息还告诉我们学生是从官方哪门课、哪个活动进来的 |

**可选：展示 id_token 原文**

1. 在 Network 面板中找到对 `localhost/enrol/lti/launch.php` 的 **POST** 请求 → Payload → 复制 `id_token` 的值。
   - 注意：id_token 只有 60 秒有效期，但解码不受影响。
2. 在终端运行下面的命令并粘贴：

```bash
scripts/lti-demo.sh decode
```

讲解输出中的这几行：

- `学号 lis.person_sourcedid  S2026001`、`官方用户名 ext.user_username  s.suzuki`：官方 Moodle 确实发送了学号和用户名。
- `签名算法 RS256`：这是一条签名消息，篡改任何一个字段都会导致验证失败。

## 场景 4：在测验中使用 Agent（2 分钟，可选）

**操作（窗口 B）**：在课程首页打开 `test quiz`，点击 **Attempt quiz**，页面中出现 CodeRunner 编辑器和 “AI Learning Assistant” 面板。

**讲解**：Agent 面板识别出的就是刚才自动创建的账号。如果点击 “Ask Agent”：

- 会实际调用 OpenAI，产生费用。
- 调用后运行 `scripts/lti-demo.sh show`，第 6 节会出现这个账号的 `user_id` 和交互次数。

**讲解安全设计**（可打开 DevTools → Network 展示）：面板请求的是自建 Moodle 的 `/local/coderunner_agent/api.php`，不是 Agent API。请求里只有“哪次作答的第几题”和代码；是谁、哪门课、哪道题由服务器根据登录状态填写，浏览器改不了。Agent API 只接受带共享密钥的 Moodle 请求（规格 §6.4）。

**教师看板**（可选）：用自建 Moodle 管理员打开 http://localhost/local/coderunner_agent/index.php?course_id=2，学生列显示“Hanako Suzuki (S2026001)”，导出的 CSV 中也有姓名和学号列（规格 §6.3）。

## 场景 5：资料同步（2 分钟）

**操作**：

1. 在终端运行下面的命令，把学生在官方 Moodle 中的名字改为“花子”，并让她退出官方 Moodle：

```bash
scripts/lti-demo.sh rename 花子
```

2. 窗口 B：重新用 `s.suzuki` 登录 http://localhost:8080，再次点击 Programming exercises 活动。
3. 在终端运行：

```bash
scripts/lti-demo.sh show
```

**讲解**：

- 第 3 节中仍然是**同一个自建 id**，没有新建账号，但姓名已经变成“花子 Suzuki”。
- 为什么要重新登录：官方 Moodle 发送的是学生登录时缓存的资料。在官方端改名后，学生下次登录官方 Moodle，再进入工具时才会同步。

## 场景 6：收尾——现在能做到什么、还差什么（1 分钟）

| 已在本地验证 | 尚未完成或尚未验证 |
|---|---|
| 一键进入、自动建号、自动选课 | 在大学 Moodle 的课程中完成真实注册 |
| 姓名、邮箱自动同步；学号和官方用户名保存（§6.2） | HTTPS 与跨站 Cookie、Safari 下的表现（E10 等） |
| 教师在官方课程中添加活动，学生直接进入对应课程 | |
| 面板经 Moodle 代理、Agent API 共享密钥（§6.4） | |
| 看板和导出显示“姓名（学号）”（§6.3） | |

## 演示后

```bash
scripts/lti-demo.sh reset
```

如果短期内不再演示：

```bash
scripts/lti-demo.sh down
```

## 现场排障

| 现象 | 原因 | 处理 |
|---|---|---|
| 学生点活动后报 `missingid` | 课程级工具的“カスタムパラメータ”为空（旧版 `seed` 创建的工具） | 重新运行 `scripts/lti-demo.sh seed`，会把 `id=<课程 uuid>` 写入工具 |
| 学生点活动后没有反应 | 弹窗被拦截 | 点击页面上的 “Open in new window” 链接，或者允许 `localhost:8080` 弹窗 |
| 学生进入后显示的是教师身份，或者身份错乱 | 两个身份共用了同一个浏览器窗口的 Cookie | 学生使用无痕窗口；必要时运行 `scripts/lti-demo.sh reset` 并关闭所有无痕窗口 |
| 改名后再次进入，名字没有变 | 学生没有重新登录官方 Moodle | `rename` 已经让学生退出登录，在窗口 B 重新登录后再进入 |
| `check` 显示 `localhost:8080` 无法访问 | Platform 没有运行，或者有人单独执行了 `docker compose up -d moodle` | 运行 `scripts/lti-demo.sh up` |
