# 学校官方 Moodle 通过 LTI 1.3 接入 CodeRunner Agent：方案与规格

> 状态：第 1–5 阶段已实现；接入方式定为“课程级工具”（§8），已在本地预演通过（§14.2）。
> 适用版本：自建端 Moodle 4.5（`setup.sh` 拉取的 `MOODLE_405_STABLE`），官方端为学校的 Moodle 4.5（2026-12-11 从课程工具页面确认）。
> 本文所说的“代码评测工具”指本仓库部署出来的整套系统：自建 Moodle + CodeRunner + Agent 面板 + Agent API + Jobe。

## 0. 结论

1. **由自建 Moodle 作为 LTI 1.3 Tool，官方 Moodle 作为 Platform。** 不在 Agent API（FastAPI）里另写一套 LTI。原因是学生写代码、跑测试、使用 Agent 面板的页面都在自建 Moodle 里。LTI 启动后，学生必须进入自建 Moodle 的登录状态。
2. **LTI 1.3 协议部分直接使用 Moodle 4.5 自带的“Publish as LTI tool”**（`enrol_lti` + `auth_lti`，底层是 `packbackbooks/lti-1p3-tool`）。它已经实现了 OIDC 第三方发起登录、JWT 校验、按 `(iss, sub)` 绑定或创建账号、同步姓名、邮箱和头像、自动选课和分配角色、Deep Linking、成绩回传（AGS）和成员同步（NRPS）。其中 Deep Linking、成绩回传和成员同步本项目不使用（2026-12-19 决定，见 §7.3、§9）。
3. **本项目需要开发的只有四块**（见 §6）：
   - P0 部署与配置自动化：启用插件、HTTPS、Cookie、出站白名单。
   - P1 身份补充：保存学号和官方用户名。`auth_lti` 不保存这两个字段。
   - P1 教师看板与导出显示姓名、学号，不再只显示自建 Moodle 的内部 user id。
   - P1 Agent API 加固：学校全体学生都能访问后，当前“浏览器直连、`user_id` 由前端填写”的方式不再可接受。
4. **学生启动使用“新窗口”**，不嵌入 iframe。iframe 依赖第三方 Cookie，Safari 无法可靠使用（见 §7.3）。其他站点不能嵌入 Tool（§6.1）。
5. 第 1 阶段的本地联调已跑通 E1（学生首次启动）、E2（再次启动与资料同步），记录见 §14。
6. **接入方式：每门课程由教师添加“课程级工具”，公钥类型选 RSA key**（§8）。大学站点管理员不需要更改任何设置：LTI 1.3、共享姓名和邮箱都能在课程级工具中设置。学生总是进入自建 Moodle 的对应课程首页：工具的“カスタムパラメータ”固定为该课程的 `id=<uuid>`（§6.6），不支持直接进入某个测验，也不使用 Deep Linking。使用 RSA 公钥后，大学 Moodle 不需要从服务器端访问我方。教师在自建 Moodle 课程的“连接大学 Moodle”页面自助完成注册（§6.6）；运维和本地联调也可以用 `scripts/lti-course-tool.sh`。

## 1. 背景与目标

### 1.1 使用场景

1. 教师在官方 Moodle 的课程里添加一个“外部工具”活动，指向代码评测工具中的某门课程。
2. 学生在官方 Moodle 里点击该活动。
3. 浏览器跳转到代码评测工具，**学生不需要输入任何账号密码**，直接进入对应课程的首页，并且已登录、已选课，再自己选择 CodeRunner 测验。
4. 代码评测工具通过 LTI 启动消息拿到学生的身份和基础资料：姓名、邮箱、学号、官方用户名、角色、来源课程。

### 1.2 目标

| 编号 | 目标 |
|---|---|
| G1 | 学生和教师从官方 Moodle 一键进入，无需二次登录 |
| G2 | 首次进入时自动创建账号，之后每次进入都识别为同一账号 |
| G3 | 自动获取并同步姓名、邮箱、学号、官方用户名、角色 |
| G4 | 自动选入对应课程，并按官方角色分配学生或教师角色 |
| G5 | 官方课程的教师进入后能直接使用该课程的 Agent 看板 |
| G6 | ~~成绩回传到官方 Moodle 成绩簿~~：2026-12-19 决定不做，成绩以自建 Moodle 为准（§9） |
| G7 | 自建 Moodle 原有的本地账号登录继续可用 |

### 1.3 不做的事

- 不把自建 Moodle 作为 Platform 去启动其他工具。
- 不支持 LTI 1.1 / 1.0。Moodle 自带支持，但本文不考虑。
- 不改造官方 Moodle 的代码，也不修改它的站点设置。官方 Moodle 一侧只需要课程教师在课程中添加课程级工具（§8.2）。
- 不接入学校的 SSO（CAS、SAML、OIDC IdP）。身份完全来自官方 Moodle。

## 2. 现状

```
浏览器 ──HTTPS──► Apache（SSL 终止）
                    ├── /coderunner-agent/api/*  → Agent API（FastAPI，:8083）
                    └── /coderunner-agent/*      → 自建 Moodle（:8003）
                                                     ├── cra-jobe
                                                     └── cra-db
```

与本方案有关的现状：

| 项目 | 现状 | 对本方案的影响 |
|---|---|---|
| 登录 | 只有 Moodle 本地账号（`auth_manual`） | 需要启用 `auth_lti` |
| Agent 面板身份 | `agent_panel.php` 把 `$USER->id`、`$COURSE->id` 写进前端 JS，前端直接 `POST {agentUrl}/api/v1/feedback` | Agent API 无鉴权，任何人都能冒用 `user_id`，也能消耗 OpenAI 额度（§6.4） |
| 看板 | `dashboard.js` 只显示 `user_id`（自建 Moodle 内部 id） | LTI 账号的用户名是 `enrol_lti_13_<sha1>`，教师无法对应到具体学生（§6.3） |
| Moodle 代理 `api.php` | 有 `require_login()`，**没有** `sesskey` 校验 | LTI 启动后会话 Cookie 变成 `SameSite=None`，跨站 POST 会带上 Cookie，存在 CSRF 风险（§6.4） |
| 回复语言 | 面板取 `$USER->lang` | LTI 账号的 `lang` 来自“发布资源”的默认语言，需要正确设置（§5.2） |
| cron | 容器内每分钟执行一次 | 清理未完成连接等定时任务依赖 cron，已满足 |
| 生产部署 | `MOODLE_WWWROOT=https://<域名>/coderunner-agent`，`sslproxy=true` | LTI 1.3 要求 HTTPS，已满足；需要再设置 `cookiesecure` |

## 3. 方案选型

| | A. 自建 Moodle 用自带的 Publish as LTI tool（**采用**） | B. 在 Agent API（FastAPI）里实现 LTI Tool | C. 对接学校 SSO（SAML/CAS/OIDC） |
|---|---|---|---|
| 协议实现 | Moodle 核心自带，有官方测试和安全更新 | 自己用 `pylti1.3` 实现，自己维护 | 不涉及 LTI |
| 登录进自建 Moodle | 自带 | 还需要再做一套“FastAPI → Moodle”的 SSO 桥 | 自带（需要额外插件） |
| 选课与角色 | 自带 | 需要调用 Moodle Web Service 实现 | 需要另做 |
| 成绩回传和成员同步 | 自带（AGS / NRPS） | 自己实现 | 不支持 |
| 从官方课程一键进入指定课程 | 支持，自定义参数 `id=<uuid>` 指定 | 需要自己实现 | 不支持，只能登录 |
| 学校侧工作 | 课程教师在课程中添加课程级工具 | 同左 | 需要 IdP 管理员配合，通常更难申请 |
| 自研代码量 | 少（只做身份补充、看板和加固） | 多 | 中 |

选择 A。B 和 C 的工作量都包含 A 已经自带的部分，而且 B 中 LTI 校验的安全责任全部落在本项目上。

## 4. 总体架构

### 4.1 角色与端点

- **Platform**：学校官方 Moodle，下文记为 `https://lms.school.example`。
- **Tool**：自建 Moodle，`wwwroot` 记为 `https://tool.example/coderunner-agent`。

Tool 端点（全部由 `enrol_lti` 提供，无需开发）：

| 用途 | URL |
|---|---|
| OIDC 登录发起（Initiate login URL） | `{wwwroot}/enrol/lti/login.php?id=<注册唯一 id>`（`scripts/lti-course-tool.sh prepare` 输出） |
| 启动 / 重定向 URI（Tool URL / Redirection URI） | `{wwwroot}/enrol/lti/launch.php` |

`enrol_lti` 还提供 Deep Linking 端点 `launch_deeplink.php`，本项目不登记它，课程级工具也不开启 Deep Linking。

Platform 端点（官方 Moodle 的 `mod_lti` 提供，`scripts/lti-course-tool.sh complete` 按官方 `wwwroot` 登记）：

| 用途 | URL |
|---|---|
| Issuer（`iss`） | `https://lms.school.example`（即官方 `wwwroot`） |
| 授权端点 | `https://lms.school.example/mod/lti/auth.php` |
| Token 端点（只有 AGS/NRPS 使用，本项目不调用；`enrol_lti` 注册时要求填写） | `https://lms.school.example/mod/lti/token.php` |
| Platform 公钥 JWKS | `https://lms.school.example/mod/lti/certs.php` |

### 4.2 网络方向

| 方向 | 用途 | 要求 |
|---|---|---|
| 学生浏览器 → Tool | 登录发起、启动、之后的所有页面 | Tool 对学生可访问（公网或校园网） |
| Tool → Platform | 拉取 Platform JWKS | 自建服务器能出站访问官方 Moodle；Moodle 的 `curlsecurityblockedhosts` 不能拦截它（§7.2） |
| Platform → Tool | **无**。课程级工具使用教师粘贴的 RSA 公钥验证 Tool 的签名，不访问 Tool | 大学 Moodle 的 `curlsecurityblockedhosts` 不用改 |

## 5. 启动流程与身份映射

### 5.1 一次启动的完整流程

```mermaid
sequenceDiagram
    autonumber
    actor S as 学生浏览器
    participant P as 官方 Moodle（Platform）
    participant T as 自建 Moodle（Tool：enrol_lti / auth_lti）
    participant X as local_coderunner_agent（新增）

    S->>P: 点击课程中的“外部工具”活动
    P-->>S: 自动提交表单，目标为 Tool 登录发起地址<br/>iss, login_hint, target_link_uri, lti_message_hint, client_id
    S->>T: /enrol/lti/login.php
    T-->>S: 302 到 Platform 授权端点（state, nonce）<br/>设置 state Cookie（SameSite=None，Secure）
    S->>P: /mod/lti/auth.php（使用官方 Moodle 的登录状态）
    P-->>S: 自动 POST id_token（RS256 签名的 JWT）
    S->>T: POST /enrol/lti/launch.php（id_token, state）
    T->>P: GET /mod/lti/certs.php（取公钥，有缓存）
    T->>T: 校验签名、iss、aud、exp/iat、nonce、state、deployment_id
    T->>T: 根据 custom.id 找到要打开的发布资源
    T->>T: auth_lti：按 (iss, sub) 查找绑定账号，没有则创建<br/>每次启动都同步姓名、邮箱、头像<br/>complete_user_login() 触发 user_loggedin 事件
    T-)X: user_loggedin 观察者：保存学号、官方用户名、语言
    T->>T: enrol_lti：选课、分配角色，记录 context 和 resource link
    T-->>S: 302 到课程页（已登录）
```

第 1–6 步全部在浏览器里自动跳转，学生看不到中间页面。
如果学生没有登录官方 Moodle，第 5 步会先跳到官方 Moodle 的登录页。

### 5.2 LTI 声明（claim）与自建 Moodle 字段的对应关系

| LTI claim | 官方 Moodle 中的来源 | 自建 Moodle 中的去向 | 是否需要开发 |
|---|---|---|---|
| `iss` | 官方 `wwwroot` | `auth_lti_linked_login.issuer` | 已有 |
| `sub` | 官方 `user.id` | `auth_lti_linked_login.sub`；用户名为 `enrol_lti_13_` + sha1(`iss_sub`) | 已有 |
| `given_name` / `family_name` / `name` | 姓名。工具需设置“共享启动者姓名” | `user.firstname` / `lastname`，**每次启动都会更新** | 已有 |
| `email` | 邮箱。工具需设置“共享启动者邮箱” | `user.email`。未共享时填 `enrol_lti_13_…@example.com` | 已有 |
| `picture` | 头像 URL | 用户头像 | 已有 |
| `https://purl.imsglobal.org/spec/lti/claim/roles` | 官方课程中的角色 | 按发布资源的设置映射为“教师角色”和“学生角色” | 已有 |
| `…/claim/context` | 官方课程 id、简称、全名 | `enrol_lti_context` | 已有 |
| `…/claim/resource_link` | 官方活动 | `enrol_lti_resource_link` | 已有 |
| `…/claim/custom` 中的 `id` | 发布资源的 UUID（写在课程级工具的“カスタムパラメータ”中） | 决定打开哪门课程或哪个活动 | 已有，**必需** |
| `…/claim/lis` 中的 `person_sourcedid` | 官方 `user.idnumber`（通常是学号），**总是发送** | **新增**：写入 `user.idnumber` 和身份表 | §6.2 |
| `…/claim/ext` 中的 `user_username` | 官方 `user.username`（通常是学校登录名），共享姓名时才发送 | **新增**：写入身份表 | §6.2 |
| `…/claim/launch_presentation` 中的 `locale` | 学生在官方 Moodle 中当前使用的语言 | **新增（可选）**：语言包已安装时写入 `user.lang` | §6.2 |
| `…/claim/endpoint`（AGS） | 成绩服务地址 | 不使用：课程级工具不开启 AGS，消息中没有这一项（§9） | — |
| `…/claim/namesroleservice`（NRPS） | 成员服务地址 | 不使用（§9） | — |

说明：

- **账号的唯一标识是 `(iss, sub)`**。官方用户改名或改邮箱后，仍然对应同一个自建账号。
- 姓名和邮箱的同步时机：官方 Moodle 发送的是学生**当前会话中缓存的用户信息**。在官方端改名后，要等学生重新登录官方 Moodle，下一次启动才会带上新名字（联调 E2 已确认）。
- `auth_lti` 创建的账号 `auth = 'lti'`，没有密码，只能通过 LTI 登录。
- `auth_lti` 不写 `user.lang`。LTI 账号的语言来自发布资源的“默认语言”设置（`enrol_lti_tools.lang`）。Agent 面板根据 `$USER->lang` 决定回复语言，所以**每个发布资源都要把默认语言设为授课语言**。否则面板会按 `en` 回复。§6.2 的可选功能会改为按学生的 locale 设置语言。

### 5.3 账号创建策略（provisioning mode）

每个发布资源都可以分别为学生和教师设置首次进入时的账号处理方式：

| 对象 | 设置 | 理由 |
|---|---|---|
| 学生 | **Automatic only**（自动创建） | 学生在自建端没有账号，自动创建才能实现无缝登录 |
| 教师 | **Prompt for new or existing**（首次进入时选择新建，或绑定已有账号） | 教师可能已经在自建端有本地账号和看板。绑定已有账号后，以前的数据和权限都能继续使用 |

不要给学生使用“Prompt for existing only”。这会要求学生先有本地账号，失去无缝登录的意义。

教师的首次启动方式建议保持 “Prompt for new or existing”，并在开课前由自建端管理员为每位教师准备好本地账号，让教师绑定它（理由见 §5.4 的看板权限）。

### 5.4 角色映射

| 官方角色（LTI roles） | 自建 Moodle 角色 | 效果 |
|---|---|---|
| Learner | `student` | 能作答 CodeRunner、使用 Agent 面板 |
| Instructor / ContentDeveloper | `editingteacher` | 拥有 `local/coderunner_agent:viewdashboard`，能看该课程的看板 |
| Administrator（平台管理员） | 按 Instructor 处理 | `enrol_lti` **不会**授予自建 Moodle 站点管理员权限 |

角色分配在**发布资源所在的上下文**。本项目只发布整门课程（§6.6），所以角色都在课程上下文：教师进入后满足看板（G5）要求的课程级 `viewdashboard`，学生能看到课程中的所有测验。

（`enrol_lti` 也支持发布单个测验：角色只分配在该测验的上下文，页面布局强制为 `embedded`，教师打不开课程级看板。联调 E1 用的是这种方式。2026-12-19 起不再提供，以简化教师的选择和页面。）

## 6. 需要开发的内容

### 6.1 P0：部署与配置自动化

目标：新环境执行 `./setup.sh --prod` 后，LTI 相关开关就已打开，之后每门课程按 §8.2 注册即可。

**状态：已实现（第 2 阶段）。** 本地联调环境也走同一段代码（`docker-compose.lti-dev.yml` 设置 `LTI_ENABLED=true`）。

| 项目 | 做法 |
|---|---|
| 新增环境变量 | `.env.example` 的 PRODUCTION 块新增 `LTI_ENABLED`（默认 `false`）和 `LTI_PLATFORM_HOSTS`（官方 Moodle，逗号分隔；写主机名时默认 `https://`，也可以写完整 origin）。`docker-compose.yml` 把两者传给 `moodle` 容器 |
| 启用插件 | `moodle/entrypoint.sh` 的 `configure_lti()`：用 `admin/cli/cfg.php` 在 `auth` 和 `enrol_plugins_enabled` 中**追加** `lti`，不覆盖已有值，已存在时不重复添加 |
| Cookie | wwwroot 为 HTTPS 或 `MOODLE_SSL_PROXY=true` 时，用 `cfg.php` 设置 `cookiesecure=1`。`auth_lti` 只有在 `is_moodle_cookie_secure()` 为真时才会把会话 Cookie 设置为 `SameSite=None; Secure`。<br/>（原计划写进 `config.php` 的注入块；改用 `cfg.php`，因为注入块只在首次部署时写入，已有站点拿不到。）wwwroot 不是 HTTPS 时只打印警告 |
| 启动后直接跳转，且不被嵌入 | 设置 `allowframembedding=1`：`enrol/lti/launch.php` 只在这一项开启时才跳转到课程，否则停在 “To access the tool, please follow the link below” 中转页，学生还要再点一次 “Open tool”（2026-12-19 在联调环境中复现）。开启后 Moodle 不再发送 `X-Frame-Options: sameorigin`，所以 entrypoint 生成 `conf-enabled/zz-lti-frame-ancestors.conf`，由容器内 Apache 发送 `Content-Security-Policy: frame-ancestors 'self'`，效果与 Moodle 默认相同：其他站点（包括大学 Moodle）都不能嵌入。学生在新窗口中启动，不需要被嵌入。（早期为 Deep Linking 弹窗允许大学 Moodle 嵌入，2026-12-19 随 Deep Linking 移除。） |
| 允许的大学 Moodle | entrypoint 把 `LTI_PLATFORM_HOSTS` 写入插件配置 `lti_platform_origins`，注册页面只接受这些地址（§6.6）。为空时打印警告 |
| 出站白名单 | 解析 `LTI_PLATFORM_HOSTS` 中的主机，若是私有地址，打印需要从 `curlsecurityblockedhosts` 中移除的单个 IP（§7.2）。**只提示，不自动修改**，避免误开放 SSRF 防护 |
| 关闭时 | `LTI_ENABLED=false` 时不修改任何设置（管理员可能手动配置过），只删除上面的 CSP 配置文件 |
| 文档 | README 的 Deployment 一节增加 “Connecting to a school Moodle (LTI 1.3)” |

`configure_lti()` 每次容器启动都会执行，可以重复执行（幂等）。验证记录见 §14.1。

### 6.2 P1：LTI 身份补充（`local_coderunner_agent`）

**状态：已实现（第 4 阶段，插件版本 2026121000）。** 与下文设计的差异：

- 另外观察 `\core\event\user_deleted`，删除用户时一并删除身份行。
- 补充一个已知限制：教师第一次“绑定已有账号”时，登录发生在普通登录页，当时没有启动数据；绑定后的启动又因为已登录而不触发事件。所以教师的身份行要等下一次新会话启动时才会写入。学生（自动建号）不受影响。

**问题**：`auth_lti` 只保存 `(iss, sub)`、姓名、邮箱、头像，不保存学号（`lis.person_sourcedid`）和官方用户名（`ext.user_username`）。研究数据导出、与官方成绩对照、教师在看板里认人，都需要这两个字段。

**挂接点**：观察 `\core\event\user_loggedin`。`auth_lti` 自己也在这个事件上处理会话 Cookie（`auth/lti/db/events.php`），说明这是 Moodle 官方认可的挂接方式。在 `launch.php` 中，`complete_user_login()` 在 JWT 校验通过之后才调用。所以观察者执行时，同一请求中的 `id_token` 已经校验过。

**新增文件与修改**：

| 文件 | 内容 |
|---|---|
| `db/install.xml` | 新表 `local_cra_lti_identity`（结构见下） |
| `db/upgrade.php` | 新的升级步骤：表不存在时创建（兼容已安装的站点） |
| `db/events.php` | 注册观察者 `\core\event\user_loggedin` → `\local_coderunner_agent\lti\identity_observer::user_loggedin` |
| `classes/lti/identity_observer.php` | 观察者（逻辑见下） |
| `classes/lti/identity_repository.php` | 读写身份表；提供 `get_by_userids(array $ids)`，供看板和导出批量查询 |
| `classes/privacy/provider.php` | 实现隐私 API：声明身份表中的个人数据，并支持导出和删除 |
| `settings.php` | 新增设置：`lti_sync_idnumber`（默认开）、`lti_sync_lang`（默认关） |
| `version.php` | 提升版本号 |

**表 `local_cra_lti_identity`**：

| 字段 | 类型 | 说明 |
|---|---|---|
| `id` | int | 主键 |
| `userid` | int | 自建 Moodle 用户 id，唯一索引 |
| `issuer` | char(255) | `iss` |
| `sub` | char(255) | `sub`（官方 `user.id`） |
| `platform_username` | char(255)，可空 | `ext.user_username` |
| `platform_idnumber` | char(255)，可空 | `lis.person_sourcedid` |
| `locale` | char(30)，可空 | `launch_presentation.locale` |
| `last_context_id` / `last_context_title` | char(255)，可空 | 最近一次启动来自哪门官方课程 |
| `timecreated` / `timemodified` | int | 时间 |

**观察者逻辑**：

1. 只处理 `auth = 'lti'` 的用户，并且只在当前脚本是 `/enrol/lti/launch.php` 时处理。其他情况直接返回。
2. 读取启动数据：
   - 请求中有 `id_token`：取 JWT 的 payload 段，做 base64url 解码。签名已由 `launch.php` 在同一请求中校验，这里不再重复校验。
   - 只有 `launchid`（教师走“选择新建或绑定”流程时）：从 `launch_cache_session` 取缓存的启动数据。
   - 都没有：返回。
3. **一致性校验**：用 payload 里的 `(iss, sub)` 查 `auth_lti_linked_login`，确认它绑定的 `userid` 等于事件的 `userid`。不一致就丢弃，并记录调试信息。这样即使将来 `launch.php` 改动了调用顺序，也不会把一个人的资料写到另一个人身上。
4. 新建或更新 `local_cra_lti_identity`。claim 缺失时，对应字段保留旧值，不清空。
5. `lti_sync_idnumber` 开启且 `person_sourcedid` 非空时，更新 `user.idnumber`。只改 `auth = 'lti'` 的账号，并且只在值有变化时调用 `user_update_user()`。
6. `lti_sync_lang` 开启且 `locale` 对应的语言包已安装时（例如 `ja`、`zh_cn`），更新 `user.lang`。说明：`enrol_lti` 在本次启动的后续步骤里会用发布资源的语言覆盖它，所以要想让这一项生效，还需要在 `\core\event\course_viewed` 或 `\core\event\course_module_viewed` 上再执行一次（只针对 `auth = 'lti'` 的用户、并且身份表里有 `locale` 时）。如果所有学生都使用同一种授课语言，直接设置发布资源的默认语言即可，不必开启此项。
7. 观察者内的任何异常都只记录，不向外抛出，**不能影响登录**。

**已知限制**：如果同一个用户在自建 Moodle 中已经处于登录状态，`auth_lti` 会跳过 `complete_user_login()`，不触发事件，本次启动的资料不会刷新。学号和用户名很少变化，可以接受。姓名和邮箱由 `auth_lti` 自己每次更新，不受影响。

### 6.3 P1：看板与导出显示姓名和学号

**状态：已实现（第 5 阶段）。** 实现位置：`classes/identity_enricher.php`，由 `api.php` 调用。与下文设计的差异：

- `display_name` 总是返回，用 `fullname($user, has_capability('moodle/site:viewfullnames'))`，因为能看看板的教师在课程参与者页面本来就能看到姓名。
- `idnumber`、`platform_username` 只在有 `moodle/site:viewuseridentity` 时返回。`idnumber` 优先取 `user.idnumber`，为空时取身份表中的学号。
- 导出：原始数据在 `user_id` 后插入三列，按学生汇总在第一列后插入 Name、ID number、Platform username；按题目、按阶段汇总不变。CSV 按 RFC 4180 重新生成（不使用反斜杠转义，学生代码中的 `\` 保持原样），保留 UTF-8 BOM。

**现状**：Agent API 的 SQLite 只存自建 Moodle 的 `user_id`；`dashboard.js` 直接显示这个数字。

**做法**：在 Moodle 侧补充显示信息，**不把个人信息写入 Agent 的 SQLite**。这样 Agent 端保持匿名，隐私删除也只需要处理 Moodle 一侧。

| 位置 | 修改 |
|---|---|
| `api.php` | 对看板的学生列表和学生明细响应做后处理：收集响应中的 `user_id`，批量查询 `user` 表和 `local_cra_lti_identity`，在每条记录上加 `display_name`、`idnumber`、`platform_username` 后再返回 |
| `api.php`（导出） | CSV/JSON 导出增加同样三列。只有拥有 `viewdashboard` 权限的人能导出，这一点保持不变 |
| `amd/src/dashboard.js` | 学生列显示“姓名（学号）”；搜索框同时匹配 `user_id`、姓名、学号；重新构建 `amd/build/dashboard.min.js` |
| 权限 | 显示姓名需要 `moodle/site:viewfullnames`，显示学号需要 `moodle/user:viewhiddendetails` 或 `moodle/site:viewuseridentity`（课程上下文）。没有对应权限时，不返回该字段 |

### 6.4 P1：Agent API 加固（接入全校前必须完成）

**状态：H1–H7 已实现（第 3 阶段）。** 与下文设计的差异：

- H3：面板发送题目所在的作答（`qubaid` + `slot`），服务端加载这次作答，确认它属于当前用户且仍在进行中（测验 `quiz_attempts.state = inprogress`，并重新执行 `require_login($course, …, $cm)`），再从作答中取得题目 id、题目文本、课程。题库预览（`core_question_preview`）要求对该题有 `use` 权限。题目文本也由服务端读取，浏览器无法改写发给 LLM 的题目。
- H4：Agent API 的评分接口接收 `user_id`，只更新该用户自己的记录（`UPDATE … WHERE id = ? AND user_id = ?`），不匹配时返回 404。
- H5：`AGENT_SHARED_SECRET` 未设置时，Agent API 不校验并在启动日志中警告（兼容旧环境）；`setup.sh` 会自动生成。Moodle 端由 `moodle/entrypoint.sh` 写入插件配置 `agent_shared_secret`。Agent API 返回 401 时，代理向浏览器返回 502 和“检查 AGENT_SHARED_SECRET”的提示。
- H6：`docker-compose.yml` 中 agent 端口改为 `127.0.0.1:${AGENT_PORT}:8001`；`deploy/apache-coderunner-agent.conf` 删除了 `/coderunner-agent/api/` 规则。
- H7：插件设置 `feedback_rate_limit`（默认 10 次/分钟，0 为关闭），用 MUC 缓存 `feedbackrate` 计数，超出返回 429。
- 白名单之外的接口（例如 `/api/v1/logs`、`/api/v1/phases`）从浏览器一律返回 404。缺少 sesskey、没有看板权限时返回 JSON 403（不是 Moodle 的 HTML 错误页），面板和看板可以显示。
- 端到端测试中发现并修复了一个原有缺陷：Moodle 把 `arg_separator.output` 设为 `&amp;`，`agent_api` 用 `http_build_query()` 拼接查询串时，第一个之后的参数到 Agent API 都变成 `amp;xxx` 被忽略（看板的日期筛选、导出格式等不生效；`course_id` 恰好在第一个，所以课程隔离未受影响）。现在显式使用 `&`。

**问题**：

1. 面板从浏览器直接调用 Agent API，`user_id`、`course_id` 由前端填写。任何人都能伪造身份写入数据、给别人评分，或者大量调用、消耗 OpenAI 额度。现在使用者只有少数研究参与者，接入官方 Moodle 后变为全校学生。
2. LTI 启动后，`auth_lti` 会把会话 Cookie 改为 `SameSite=None; Secure`。`api.php` 的 POST 和 PATCH 没有 `sesskey` 校验，第三方网站可以诱导已登录学生的浏览器发起请求（CSRF）。

**做法**：

| 编号 | 修改 |
|---|---|
| H1 | `agent_panel.js` 不再直接请求 `agentUrl`，改为请求 `/local/coderunner_agent/api.php?endpoint=/api/v1/feedback`（评分请求同理），并带上 `M.cfg.sesskey` |
| H2 | `api.php` 的 POST 和 PATCH 请求调用 `require_sesskey()`；只允许白名单内的 endpoint（`/api/v1/feedback`、`/api/v1/feedback/{id}/rating`，以及看板用的 GET 接口） |
| H3 | `api.php` 转发 `/feedback` 前，用服务端的 `$USER->id` 覆盖请求体中的 `user_id`。`course_id` 由 `question_id` 所在的测验反查得到，再检查用户在该课程是否有作答权限。`session_key` 由服务端重新生成 |
| H4 | 评分接口：转发前检查该 `interaction_id` 是否属于当前用户。需要 Agent API 提供按 id 查询所属用户的接口，或者让 Agent API 接收并校验 `user_id` |
| H5 | Agent API 增加共享密钥：`.env` 新增 `AGENT_SHARED_SECRET`；`agent_api.php` 发出的每个请求带上 `X-CRA-Token`；FastAPI 用依赖项校验，`/health` 除外 |
| H6 | 删除 Apache 中 `/coderunner-agent/api/` 的公网反向代理规则，`docker-compose.yml` 中 agent 端口只绑定 `127.0.0.1`（或者不映射端口，只走 Docker 网络 `http://cra-agent:8001`）。`CORS_ORIGINS` 收紧为空 |
| H7 | （建议）`api.php` 对 `/feedback` 按用户限流，例如每人每分钟 10 次，用 Moodle 缓存（MUC）计数 |

H1–H3、H5、H6 是接入全校前的必要条件；H4、H7 可以紧接着完成。

### 6.5 本地联调环境（开发辅助）

新增 `docker-compose.lti-dev.yml`（只用于开发，不进入生产流程）：

- 增加一个 `platform-moodle` 服务。复用 `moodle/` 镜像和同一个 `moodle-src`，但使用独立的数据库和 moodledata，端口 `8080`，作为模拟的官方 Moodle。
- 两个容器都配置 `extra_hosts`，让 `platform.test` 和 `tool.test` 都指向 `host-gateway`；开发机的 `/etc/hosts` 也做同样映射。这样浏览器和容器访问的是同一套 URL。`iss` 必须和 Platform 的 `wwwroot` 完全一致，所以不能使用 `localhost` 和容器名混用的方式。
- 两边都在开发配置中清空 `curlsecurityblockedhosts`。

注册方式与生产相同，使用课程级工具：`scripts/lti-dev.sh seed` 自动执行 §8.2 的三步（`prepare` → 以教师 `t.tanaka` 的身份在 Platform 的 `PROG101` 中添加课程级工具 → `complete`）。

两个站点使用 HTTP，并且是同一 scheme 的同一站点。新窗口启动流程可以跑通，但 `SameSite=None; Secure` 的路径在这个环境里测不到。iframe 和 Cookie 的问题需要在 HTTPS 的预发布环境中验证。

另一种快速自测方式是用公开的 LTI 测试平台（例如 saLTIre）作为 Platform。只要求自建端能访问公网，适合在自建 Moodle 尚未公网可达时验证 JWT 和 claim 的处理。

### 6.6 P1：课程级工具的注册与管理页面

**状态：已实现（插件版本 2026121600，2026-12-16 在联调环境中验证，§14.2）。** 与设计的差异：跳转目标固定为课程首页，不保存（见下文“跳转目标”）；允许的大学 Moodle 由 entrypoint 根据 `LTI_PLATFORM_HOSTS` 写入插件配置 `lti_platform_origins`（空格分隔的 origin）。

**问题**：§8.2 的注册现在要靠我方在服务器上执行 `scripts/lti-course-tool.sh`。上线后课程多、教师多，每门课都找运维不现实。Moodle 自带的“Tool registration”页面（`enrol/lti/register_platform.php`）可以手动登记平台，但只有站点管理员能用，只显示 JWKS 地址而不显示课程级工具需要的 PEM 公钥，授权、令牌、公钥三个地址要手填，没有日文填写清单，也不检查能否取得大学公钥。

**做法**：在 `local_coderunner_agent` 中增加两个页面，和 CLI 共用同一个注册服务类。CLI 保留，用于运维和本地联调。

#### 页面 A：课程内的“连接大学 Moodle”（教师自助）

教师用的操作说明见 [lti-teacher-guide.md](lti-teacher-guide.md)。

入口：自建 Moodle 课程的“更多”菜单。地址 `local/coderunner_agent/lti.php?courseid=…`，需要课程级权限 `local/coderunner_agent:managelti`（默认授予 editingteacher、manager）。一门课可以有多个连接（例如对应大学的两个班）。

在连接列表中点“开始连接”后，向导只有两步（对应 §8.2 的第 2、3 步）：

- **开始连接**（不编号，只有一个按钮）：创建注册草稿，名称固定为 `CodeRunner`（也是清单中的ツール名），不让教师填写；同时在 `local_cra_lti_link` 中记下对应的课程和创建者。
1. **Step 1：在大学 Moodle 中添加工具**：先显示学生会到达的课程首页地址，然后显示填写清单（日文表单项，每项带复制按钮，需要改默认值的项高亮），包括 PEM 公钥和“カスタムパラメータ”（见下文“跳转目标”）。清单只列出要填写或要改默认值的项，其他项（包括成绩和名单服务）保持默认。课程还没发布为 LTI 资源时，这一步显示黄色提示和“用推荐设置发布”按钮。
2. **Step 2：回填**：教师粘贴大学 Moodle 中**工具编辑页的完整网址**（`…/mod/lti/coursetooledit.php?course=…&typeid=…`）和“クライアントID”。页面从网址中解析出大学 Moodle 的地址和 typeid（即 deployment ID），地址必须在 `LTI_PLATFORM_HOSTS` 中，否则拒绝。完成后实际拉取一次大学公钥，显示成功，或者显示失败原因和处理办法（例如要放行的 IP，§7.2）。

完成后页面显示状态卡片：大学 Moodle 地址、client ID、deployment、最近一次检查结果、最近一次启动的时间和到达的页面、已启动过的学生人数，以及“重新检查”按钮。教师可以删除自己课程的任何连接（草稿或已完成，按下文“删除规则”处理）；管理员可以在页面 B 删除所有连接。

#### 跳转目标：总是课程首页

LTI 1.3 中，ツールURL 固定为 `…/enrol/lti/launch.php`（必须与重定向 URI 一致）。启动后到哪里，只由 id_token 中的 `custom.id` 决定：它指向一个发布资源。另外，mod_lti 合并自定义参数时，**工具级的值会覆盖活动级的值**。本项目只发布整门课程，清单中的“カスタムパラメータ”固定为 `id=<课程资源 uuid>`，启动后到 `/course/view.php`，学生自己选择测验。

| 发布对象 | 工具的“カスタムパラメータ” | 效果 |
|---|---|---|
| 整门课程（唯一选项） | `id=<课程资源 uuid>` | 学生看到整门课程，自己选择测验。角色在课程上下文，教师从这里进入可以打开 Agent 看板。大学课程里只需一个活动。成绩不回传（§9） |

课程还没发布为 LTI 资源时，向导显示“用推荐设置发布”按钮，按 §8.3 的推荐值创建发布资源：LTI Advantage，学生 Automatic only，教师 Prompt for new or existing，角色 editingteacher / student，默认语言为课程语言（未设置时为站点语言），不开启 Grade synchronisation。清单中的 uuid 在显示时从发布资源中查出，`local_cra_lti_link` 不保存跳转目标。

早期设计还允许选择“某个测验”或 Deep Linking 作为跳转目标，2026-12-19（尚未部署）都移除了：测验级资源让教师打不开课程级看板，也让页面多一组选项；Deep Linking 要求教师第一次选择时绑定自建端的本地账号，并且需要允许 Tool 被嵌入。

#### 页面 B：站点管理中的“LTI 连接一览”（管理员）

位置：站点管理 → 插件 → 本地插件 → “LTI connections to the university Moodle”（`local/coderunner_agent/lti_admin.php`），需要 `moodle/site:config`。列出所有课程级注册：课程、名称、大学 Moodle、client ID、deployment、状态（草稿 / 已连接 / 公钥检查失败）、最近启动、创建者、创建时间。操作：查看清单、重新检查、删除。没有记录在 `local_cra_lti_link` 中的注册（例如用 Moodle 自带页面或旧版 CLI 创建的）也列出，课程一栏显示“—”。

#### 删除规则

Moodle 删除 deployment 时，会把最后一次通过它启动的 LTI 用户退课（`tool_deployment_service::delete_tool_deployment`）。同一个学生通过两个连接进入同一门课时，删除其中一个就会把他退课。所以删除连接时：

1. 先处理这些用户记录（`enrol_lti_users`）：同一个大学 Moodle 还有其他已完成的连接时，把记录改挂到其中一个连接的 deployment 下；没有时直接删除这些记录，不退课。学生下次启动时会重新生成记录。
2. 再删除注册及其 deployment、resource link、context。
3. 确认页显示受影响的用户人数，说明选课会保留，并提醒同时删除大学 Moodle 中的工具（否则学生点活动会报错）。

教师和管理员走同一个删除服务。最初的设计只允许管理员删除已完成的连接，2026-12-19 改为教师也可以删除：删除不会退课，也不会删作答记录，学生的账号绑定按 `(iss, sub)` 保留。误删后新建一个连接，把大学端工具的“ログイン開始URL”改成新清单中的值（其中的注册唯一 id 会变），再用原来的编辑页网址和 client ID 回填，即可恢复启动。

注意：`enrol_lti_users.ltideploymentid` 只在用户**第一次**通过该发布资源启动时写入，之后从别的连接启动也不会更新（2026-12-16 在联调环境中确认）。所以“受影响的用户”是记录挂在这个连接下的用户，不一定等于状态卡片上“已启动过的用户”。

草稿没有 deployment，可以直接删除。定时任务每天删除超过 30 天仍未完成的草稿（由本页面创建的草稿）。

#### 数据与代码

| 项目 | 内容 |
|---|---|
| 新表 `local_cra_lti_link` | `registrationid`（唯一）、`courseid`（CLI 创建的为空）、`createdby`、`lastcheck`、`lastcheckok`、`lastcheckmessage`、`timecreated`、`timemodified` |
| `classes/lti/course_tool_registration.php` | 注册服务：创建草稿、填写清单、解析工具编辑页网址、完成注册、检查大学公钥、列出连接、发布资源、删除连接。CLI 和两个页面都调用它 |
| `lti.php`、`lti_admin.php` | 页面 A、页面 B。所有写操作都是 POST 并校验 sesskey。共用的 HTML 片段在 `classes/output/lti_renderer_helper.php` |
| `db/access.php` | 新权限 `local/coderunner_agent:managelti`（`RISK_CONFIG`） |
| `db/tasks.php` | 定时任务：清理过期草稿 |
| 隐私 API | 新表中的 `createdby` 是个人数据：导出时列出该用户创建的连接，删除时把 `createdby` 置 0 |

#### 安全

- 注册是全站对象：任何完成的注册都能启动任何已发布资源，只要知道它的 uuid。这一点与 CLI 相同。用 `LTI_PLATFORM_HOSTS` 限定大学 Moodle 的地址，页面 B 可以看到全部连接。
- 教师只能看到、修改和删除自己课程的连接（按连接所属的课程检查，改 `regid` 也删不到别的课程的连接）。
- 教师填错 client ID 只影响自己的连接，可以在页面 A 重新回填。

#### 第二期

- 公钥指纹：记录每个连接建立时的公钥指纹，公钥轮换后列出需要更新公钥的教师。
- 日文界面（`lang/ja`）。

## 7. 部署与网络要求

### 7.1 基本要求

| 项目 | 要求 |
|---|---|
| HTTPS | Tool 和 Platform 都必须使用 HTTPS，证书必须由公共 CA 签发（官方 Moodle 的 curl 会校验证书） |
| `wwwroot` | 一旦向官方 Moodle 注册，**不能再修改**。登录发起地址、启动地址、JWKS 地址里都包含它，修改后需要重新注册 |
| 反向代理 | 现有规则 `/coderunner-agent/ → Moodle` 已覆盖 `/enrol/lti/*.php`；需确认 Apache 对跨站 POST 没有额外拦截（例如 WAF 规则） |
| 时钟 | 两台服务器都必须开启 NTP。JWT 的 `iat`/`exp` 校验对时钟偏差敏感 |
| cron | 已每分钟执行一次 |
| 私钥 | Tool 的签名私钥存放在 `config_plugins`（`enrol_lti / lti_13_privatekey`），会随数据库备份一起备份。轮换后，所有课程级工具中粘贴的 RSA 公钥都要更新（§8.2） |

### 7.2 出站访问与 `curlsecurityblockedhosts`

Moodle 默认禁止 curl 访问 `10.0.0.0/8`、`172.16.0.0/12`、`192.168.0.0/16` 等私有地址。如果官方 Moodle 在校园网内，从自建服务器解析到的是私有 IP，那么拉取 Platform JWKS 会失败，学生无法启动。错误信息通常是 “The URL is blocked”。

处理方式：在自建 Moodle 的“站点管理 → 安全 → HTTP 安全”中，只从屏蔽列表里**移除官方 Moodle 所在的单个 IP**（不要整段放开）。`scripts/lti-course-tool.sh complete` 会实际拉取一次大学公钥，被拦截时会提示要放行的 IP。

大学 Moodle 不访问我方：课程级工具选 RSA key，所以大学端的屏蔽列表不需要修改。另外，`curlsecurityallowedport` 默认只允许 80 和 443；如果官方 Moodle 使用其他端口，需要把该端口加进去。

### 7.3 新窗口还是 iframe

| | 新窗口（**学生启动的默认方式**） | iframe 嵌入 |
|---|---|---|
| Cookie | 第一方 Cookie，各浏览器都能正常工作 | 依赖第三方 Cookie。Chrome 下 `auth_lti` 使用 CHIPS（`Partitioned`）可以工作；Safari 默认阻止，会出现 Cookie 检查页，提示改为在新窗口打开 |
| 自建端配置 | `cookiesecure=true` | 需要 `allowframembedding=1`、`cookiesecure=true`，并且全程 HTTPS |
| 使用体验 | 新开标签页，CodeRunner 编辑器空间充足 | 在官方页面里显示，编辑器空间小 |

课程级工具的“デフォルト起動コンテナ”默认是“埋め込み (ブロックなし)”（iframe），教师添加工具时**必须改为“新しいウィンドウ”**（§8.2）。

Deep Linking（“Select content”）没有新窗口选项，官方 Moodle 总是在弹窗 iframe 中打开内容选择页面，所以 Tool 必须允许被嵌入。这是 2026-12-19 移除 Deep Linking 的原因之一：移除后 Tool 不再允许被嵌入（§6.1）。课程级工具中不要勾选“ディープリンクをサポートする”。

## 8. 注册与配置步骤（运维手册）

接入方式采用**课程级工具**（§0 第 6 点）：大学 Moodle 的课程教师在自己的课程中添加 LTI 1.3 工具，大学站点管理员不需要更改任何设置。每门课程注册一次，分两步，我方的操作用 `scripts/lti-course-tool.sh`。

### 8.1 自建 Moodle（Tool）管理员：一次性准备

1. 确认 §7 的条件都已满足，`.env` 中设置了 `LTI_ENABLED=true` 和 `LTI_PLATFORM_HOSTS=<大学 Moodle 的主机名>`，并已重启 `moodle` 容器（§6.1）。容器日志应出现 `[moodle] LTI enabled: …`。
2. 如果日志提示大学 Moodle 解析到内网地址：在“站点管理 → 安全 → HTTP 安全 → cURL blocked hosts”中，只移除那一个 IP（§7.2）。
3. 学生账号：保持“自动创建”（§5.3）。**不与原有本地账号绑定**（2026-12-11 决定，§13 Q8）：已在本站有本地账号的学生，首次从大学 Moodle 进入时会得到一个新的 LTI 账号，原来的记录留在旧账号下。

### 8.2 每门课程：注册课程级工具（两步）

上线后，教师在自建 Moodle 课程的“连接大学 Moodle”页面中自助完成下面三步（§6.6）。下文给出的是等价的命令行操作，用于运维和本地联调。

**第 1 步：我方生成填写清单**

```bash
scripts/lti-course-tool.sh prepare
```

创建名为 `CodeRunner` 的注册草稿，输出注册号、给教师的填写清单和我方的 RSA 公钥（PEM）。把清单发给该课程的教师。

**第 2 步：教师在大学 Moodle 添加工具**

课程 → More（更多）→ **LTI External tools** → **Add tool**（`mod/lti/coursetooledit.php`）。表单项按大学 Moodle 日文界面列出：

| 表单项 | 应设为 | 默认值 |
|---|---|---|
| ツール名 | 清单中的名称（`CodeRunner`，可以改） | — |
| ツールURL | `<自建 Moodle>/enrol/lti/launch.php` | — |
| LTIバージョン | **LTI 1.3** | LTI 1.0/1.1（**需修改**） |
| 公開鍵タイプ | **RSAキー** | 鍵セットURL（**需修改**） |
| 公開鍵 | 清单中的 PEM（含 BEGIN/END 行） | — |
| ログイン開始URL | `<自建 Moodle>/enrol/lti/login.php?id=<注册唯一 id>` | — |
| リダイレクトURI | `…/enrol/lti/launch.php` | — |
| カスタムパラメータ | `id=<课程资源 uuid>`（§6.6） | — |
| デフォルト起動コンテナ | **新しいウィンドウ** | 埋め込み (ブロックなし)（**需修改**） |
| ディープリンクをサポートする | 保持未勾选 | 未勾选 |
| IMS LTI課題および評定サービス | 保持默认（不开启，§9） | 使用しない |
| ランチャ名をツールと共有する | **常に** | なし（**不改就拿不到姓名**） |
| ランチャのメールをツールと共有する | **常に** | なし |

保存后，在 LTI External tools 列表中再次打开这个工具的编辑页，把两个值回传给我方：

- **client ID**：编辑页上的“クライアントID”。
- **deployment ID**：编辑页 URL `coursetooledit.php?course=…&typeid=…` 中的 `typeid`。

**第 3 步：我方完成注册**

```bash
scripts/lti-course-tool.sh complete <注册号> https://<大学 Moodle> <client ID> <deployment ID>
```

脚本会登记授权端点 `/mod/lti/auth.php`、令牌端点 `/mod/lti/token.php`、公钥 `/mod/lti/certs.php`，添加 deployment，并实际拉取一次大学公钥。失败时（例如被 `curlsecurityblockedhosts` 拦截）返回非 0，并提示要放行的 IP。`scripts/lti-course-tool.sh list` 列出所有注册和已发布资源的 `id=<uuid>`。

说明：

- 同一个学生从不同课程进入，对应的仍是同一个自建账号：账号绑定按 `(iss, sub)` 区分，与 client ID 无关（§14.2 已验证）。
- 我方公钥更换时（重新生成 `enrol_lti` 密钥），所有课程级工具中粘贴的公钥都要更新。`scripts/lti-course-tool.sh publickey` 输出当前公钥。

### 8.3 自建 Moodle 课程教师

1. 在要开放的课程中：课程 → 更多 → **Published as LTI tools** → 添加：
   - 发布对象：整门课程（§6.6，不发布单个测验）。
   - LTI 版本：**LTI Advantage**。
   - 学生首次进入：**Automatic only**；教师首次进入：**Prompt for new or existing**（§5.3）。
   - 教师角色：`editingteacher`；学生角色：`student`。
   - 默认语言：授课语言（§5.2）。
   - Grade synchronisation、User synchronisation：都不开启（§9）。
2. 保存后，列表中会显示该资源的启动信息，其中包括 **Custom properties `id=<uuid>`**。

### 8.4 官方 Moodle 课程教师

1. 课程 → 添加活动 → 选择 §8.2 添加的课程级工具（它会出现在活动选择器中）。学生会进入工具 `id=<uuid>` 指向的课程，不需要点 “Select content”。**工具缺少这个参数时，启动会报 `ltiadvlauncherror:missingid`**。
2. 活动设置中的 “Accept grades from the tool” 保持不勾选（§9）。

## 9. 成绩回传与成员同步：不使用

2026-12-19 决定不使用 LTI 的成绩服务（AGS）和名单服务（NRPS），以减少教师的设置项和需要维护的部分：

- **成绩回传**：课程级工具的“IMS LTI課題および評定サービス”保持“使用しない”，发布资源不开启 Grade synchronisation。学生成绩只保存在自建 Moodle，教师在自建课程的成绩簿中查看或导出。
- **成员同步**：工具不开启名单服务，发布资源不开启 User synchronisation。学生第一次启动时自动建号并选课（§5.3），看板中只出现启动过的学生。

`enrol_lti` 本身支持这两项（`sync_grades`、`sync_members` 定时任务）。以后需要时，在清单中加回 AGS / NRPS 设置并开启发布资源的同步即可，协议部分不需要开发。

## 10. 安全要点

| 风险 | 处理 |
|---|---|
| 伪造启动 | JWT 签名、`iss`、`aud`、`exp`、`nonce`、`state`、`deployment_id` 全部由 `enrol_lti`（packback 库）校验。本项目代码不解析未经校验的 token（§6.2 只读取同一请求中已校验过的 payload，并与绑定表交叉核对） |
| 重放 | `nonce` 在会话中只能使用一次，`state` 通过 Cookie 绑定浏览器 |
| 通过 LTI 冒充本地账号 | 学生使用 Automatic only，不能绑定已有账号；教师绑定已有账号时，必须输入该本地账号的密码 |
| 权限提升 | `enrol_lti` 只授予发布资源上设置的课程角色，不授予站点管理员权限 |
| 会话 Cookie 变为 SameSite=None 后的 CSRF | §6.4 H2：所有修改数据的请求都校验 `sesskey` |
| Agent API 被滥用 | §6.4 H1–H7 |
| SSRF | `curlsecurityblockedhosts` 只放行官方 Moodle 的单个 IP（§7.2） |
| 个人信息 | 姓名、邮箱、学号只保存在自建 Moodle 中，不写入 Agent 的 SQLite；新表实现 Moodle 隐私 API；研究数据导出时的匿名化另行规定 |

## 11. 测试计划

### 11.1 自动化测试

| 测试 | 内容 |
|---|---|
| PHPUnit：`identity_observer` | 用 `auth_lti` 的测试辅助方法构造启动数据；覆盖：首次启动写入身份表、再次启动更新字段、claim 缺失时不清空旧值、`(iss, sub)` 与事件用户不一致时丢弃、非 LTI 用户和非启动脚本不处理、观察者内部异常不影响登录 |
| PHPUnit：隐私 provider | 导出和删除 |
| PHPUnit：`api.php` 补充显示信息 | 有权限和无权限时返回的字段不同 |
| PHPUnit：`api.php` 加固 | 缺少 `sesskey` 时拒绝；`user_id` 被服务端覆盖；不在白名单内的 endpoint 被拒绝 |
| pytest：Agent API | 缺少或错误的 `X-CRA-Token` 返回 401；`/health` 不需要 token |

### 11.2 端到端测试（§6.5 联调环境和 HTTPS 预发布环境）

| 编号 | 场景 | 期望 |
|---|---|---|
| E1 | 学生首次从官方课程启动 | 自动创建账号并选课，落在课程首页；姓名、邮箱、学号正确 |
| E2 | 同一学生再次启动 | 不新建账号；官方改名后，自建端同步更新 |
| E3 | 学生使用 Agent 面板 | 请求经过 `api.php`；Agent 日志中的 `user_id` 是该学生；回复语言符合设置 |
| E4 | 官方教师首次启动，选择绑定已有本地教师账号 | 绑定成功，能打开该课程的看板 |
| E5 | 看板 | 显示“姓名（学号）”，可以按学号搜索 |
| E6 | ~~Deep Linking~~ | 2026-12-19 移除，不再测试 |
| E7 | 缺少 `custom.id`，或者 `id` 对应的资源已禁用 | 显示明确的错误，不创建账号 |
| E8 | ~~成绩回传~~ | 不使用（§9），不再测试 |
| E9 | 学生在自建端用本地账号登录的同时，从官方端以另一身份启动 | 切换为 LTI 绑定的账号，不串号 |
| E10 | Safari 和 Chrome、新窗口和 iframe | 新窗口在两者中都正常；iframe 在 Safari 中出现 Cookie 提示（符合预期） |
| E11 | 直接从公网访问 Agent API | 无法访问（H6），或返回 401（H5） |
| E12 | 官方服务器使用内网 IP | 未放行时启动失败并显示 “URL is blocked”；放行后正常 |

## 12. 实施计划

| 阶段 | 内容 | 产出 | 估计 |
|---|---|---|---|
| 1 | §6.5 联调环境 + 按 §8 手动走通 E1、E2、E6（**已完成**，见 §14；E6 Deep Linking 后来移除） | `docker-compose.lti-dev.yml`、`lti-dev/`、`scripts/lti-dev.sh` | 1–2 天 |
| 2 | §6.1 部署自动化（**已完成**） | entrypoint、`.env.example`、README | 0.5 天 |
| 3 | §6.4 Agent API 加固（**已完成**） | 面板、`api.php`、FastAPI 依赖项、compose、Apache 配置 | 2–3 天 |
| 4 | §6.2 身份补充（**已完成**） | 观察者、身份表、隐私 provider、测试 | 2 天 |
| 5 | §6.3 看板与导出（**已完成**） | `api.php` 后处理、`dashboard.js`、测试 | 1–2 天 |
| 6 | 课程级工具注册脚本 + 本地预演（**已完成**，见 §14.2） | `scripts/lti-course-tool.sh`、`cli/lti_course_tool.php` | 0.5 天 |
| 6b | §6.6 课程级工具的注册与管理页面 | `lti.php`、`lti_admin.php`、注册服务类、`local_cra_lti_link` | 2–3 天 |
| 7 | 把第 3–5 阶段部署到现有生产系统，暂不接 LTI；确认现有学生使用面板不受影响 | 部署记录 | 0.5 天 |
| 8 | 大学 Moodle 测试课程试点：按 §8.2 注册，确认学号字段（`decode`）、E1–E5、E7、E9、E11、E12 | 测试记录 | 视教师配合情况 |
| 9 | 真实课程试点，然后逐门推广 | — | — |

第 7 阶段的部署顺序：设置 `AGENT_SHARED_SECRET` → 升级插件并在生产服务器上重新运行 `apply_patch.py` → 最后删除服务器现有 Apache 配置中的 `/coderunner-agent/api/` 规则。顺序反过来，面板会在中间这段时间不可用。

## 13. 待确认事项

| 编号 | 问题 | 答复（2026-12-11） |
|---|---|---|
| Q1 | 官方 Moodle 的版本 | **4.5**（课程工具页面的帮助链接为 `docs.moodle.org/405/…`）。第一次启动时 `decode` 输出的“平台产品 / 版本号”给出精确版本 |
| Q2 | 是否需要学校管理员修改站点设置、共享姓名和邮箱 | **不能要求修改站点设置**。使用课程级工具，由教师在工具中把共享姓名、邮箱设为“常に”（§8.2） |
| Q3 | 学号存放在官方 `idnumber` 还是 `username` | **待试点实测**：第一次启动后用 `scripts/lti-demo.sh decode` 查看 `lis.person_sourcedid` 和 `ext.user_username` |
| Q4 | 双方网络是否双向可达，官方服务器是不是内网 IP | **双向可达，都在校园网内**。课程级工具使用 RSA 公钥，只需要我方访问大学；我方按 §7.2 放行大学服务器的单个 IP |
| Q5 | 是否需要成绩回传 | 未定（2026-12-11）。2026-12-19 决定不做（§9） |
| Q6 | 是否一定要 iframe 嵌入 | 新窗口。两边在同一注册域下（same-site），即使嵌入也不受第三方 Cookie 限制；但 2026-12-19 移除 Deep Linking 后，其他站点都不能嵌入 Tool（§6.1） |
| Q7 | 研究数据是否需要征得学生同意 | 未确认。不影响技术接入，但学生首次通过 LTI 进入前应确定 |
| Q8 | 原有本地账号是否与 LTI 账号合并 | **暂不合并**。学生首次进入时自动新建 LTI 账号（§8.1 第 3 步） |
| — | 证书 | 两边都是公共 CA 签发的 HTTPS 证书，无需额外配置 |

## 14. 联调记录

### 14.1 第 1 阶段：本地联调（2026-12-09）

环境：[lti-dev/README.md](../lti-dev/README.md)。

- Platform：模拟官方 Moodle，Moodle 4.5，http://localhost:8080。
- Tool：自建 Moodle，Moodle 4.5，http://localhost。
- 两个站点都使用 HTTP，并且属于同一站点；浏览器为 Chromium。

| 编号 | 结果 | 观察 |
|---|---|---|
| E6 Deep Linking（已移除） | 通过（修改配置后） | ① 第一次尝试时弹窗空白，控制台报 `X-Frame-Options: sameorigin`；Tool 设置 `allowframembedding=1` 后正常。② 只出现“使用已有账号”选项，用 `ltidev_toolteacher` 登录并绑定后，列表中出现该账号作为编辑教师的两个发布资源。③ 选择测验返回后，活动的 Custom parameters 自动填入 `id=<uuid>` |
| E1 学生首次启动 | 通过 | 不需要输入密码，直接到达 Tool 的测验页。自动创建 `auth=lti` 账号，用户名为 `enrol_lti_13_<sha1>`，姓名和邮箱正确，`idnumber` 为空（需 §6.2）。课程级 `lti` 选课，`student` 角色在测验上下文。页面为 `embedded` 布局；Agent 面板正常显示，`userId` 为 Tool 账号 id |
| E2 再次启动 | 通过 | 不新建账号。在 Platform 上改名后，**学生重新登录 Platform** 再启动，Tool 中的姓名和邮箱才会更新（§5.2） |
| E9 浏览器中已登录其他 Tool 账号 | 通过（顺带验证） | 浏览器里的 Tool 会话原本是教师账号，学生启动后会话切换为学生账号 |
| 部署自动化（§6.1） | 通过 | 把 `auth`、`enrol_plugins_enabled` 中的 `lti` 删掉、`allowframembedding` 设为 0 后重启容器，三项都恢复；再次重启不会重复添加。`LTI_ENABLED=false` 时不改设置，也不发送 CSP。CSP 为 `frame-ancestors 'self' http://localhost:8080`：从 Platform 页面嵌入正常，从其他站点（`127.0.0.1:8766`）嵌入被浏览器拦截。私有地址提示用 `10.1.2.3` 的测试主机验证 |
| Agent API 加固（§6.4） | 通过（自动化） | Agent API：pytest 65 项全部通过（新增 12 项：缺少或错误的 `X-CRA-Token` 返回 401，`/health` 不需要，未配置密钥时放行；评分只改本人记录）。Moodle：容器内 CLI 检查脚本，白名单 13 项、服务端构建反馈请求 11 项（伪造的 user_id/course_id/题目文本被忽略，他人作答、不存在的作答、错误 slot 被拒绝）、评分 3 项、限流 4 项全部通过。部署：未带密钥访问 Agent API 返回 401，Moodle 带密钥返回 200；端口只绑定 `127.0.0.1`；未登录访问代理被重定向到登录页 |
| 身份补充（§6.2） | 通过（自动化） | 声明提取、JWT 解码、语言映射；绑定正确时写入身份行并同步 `idnumber`；缺少的声明保留旧值；`sub` 未绑定到该用户、手动账号都被忽略；删除用户时身份行被删除 |
| 看板与导出（§6.3） | 通过（自动化） | 学生列表、学生明细、原始导出（CSV/JSON）、按学生汇总都补充了姓名和学号；含换行、引号、反斜杠、日文的代码在 CSV 往返后不变；没有 `viewuseridentity` 时只有姓名列 |
| 第 3–5 阶段浏览器端到端（2026-12-11） | 通过 | 测试 Moodle 的学生 `s.suzuki` 点活动 → 直接进入自建 Moodle 测验；身份表写入 `S2026001`、`s.suzuki`、来源课程，`user.idnumber = S2026001`。面板 Ask Agent 经 `api.php` 返回 200（一次真实 OpenAI 调用），Agent 记录中 `user_id=7`、`course_id=2`、题目 id 均由服务端填写；👍 评分写入本人记录。用学生会话发起的攻击：借用管理员作答并伪造 `user_id` → 403；评他人记录 → 404 且未改动；`/api/v1/logs` → 404；看板数据 → 403；缺少或错误 sesskey → 403；直连 Agent API → 401。管理员看板显示“Hanako Suzuki (S2026001) #7”，按学号、姓名搜索有效，明细标题正确；原始导出（CSV、JSON）和按学生汇总含姓名、学号、官方用户名，按题目汇总不变，CSV 以 UTF-8 BOM 开头 |

### 14.2 课程级工具本地预演（2026-12-11）

在联调环境（Platform 同为 Moodle 4.5）中按 §8.2 走了一遍，Platform 侧由教师账号按清单通过 `coursetooledit.php` 的保存逻辑创建课程级工具（LTI 1.3、RSA key、新窗口、Deep Linking、共享姓名和邮箱“常に”、成绩同步）。Deep Linking 和成绩同步后来都移除，现在的清单和 `seed` 不再开启它们。

| 项目 | 结果 | 说明 |
|---|---|---|
| `prepare` | 通过 | 生成注册草稿 2、登录发起地址和 PEM 公钥 |
| `complete` | 通过 | client ID、deployment 2 登记完成，并成功拉取 Platform 公钥 |
| 学生启动 | 通过 | `s.suzuki` 从课程级工具的活动进入，直接到达测验；resource link 记在新注册的 deployment 2 下；**仍是第 1 阶段创建的自建账号 7**（账号按 `(iss, sub)` 绑定，与注册无关），身份行已刷新 |
| 成绩回传令牌（RSA 公钥） | 通过 | 用新注册向 Platform `/mod/lti/token.php` 申请 AGS 令牌成功；Platform 用粘贴的 RSA 公钥验证了客户端断言 |
| Deep Linking 响应（RSA 公钥，已移除） | 通过 | 自建端用私钥签名的 `LtiDeepLinkingResponse`，Platform 按 `contentitem_return.php` 的方式验证通过，取得 `custom.id`；篡改内容后被拒绝（Signature verification failed） |
| 脚本异常处理 | 通过 | 重复的 client ID、非数字 deployment ID、不含协议的平台地址都被拒绝；Platform 地址被 `curlsecurityblockedhosts` 拦截时提示要放行的 IP，并返回非 0 |
| 注册页面（2026-12-16） | 通过 | 教师 `ltidev_toolteacher` 在课程 `test` 的页面 A 新建连接，选择“测验”为跳转目标；`t.tanaka` 在 Platform 浏览器中按清单添加课程级工具（RSA key、自定义参数 `id=<测验 uuid>` 等），把编辑页网址和 client ID 回填后连接完成，公钥检查通过。学生 `s.suzuki` 从使用该工具的活动启动，直接到达 `/mod/quiz/view.php?id=2`，状态卡片显示最近启动。删除：把一个用户记录挂到该连接后删除，记录改挂到同一 Platform 的另一个 deployment，选课保留；草稿可直接删除；清理草稿的定时任务可执行。页面 B 的表格、清单和删除影响在命令行中渲染检查，未在浏览器中打开 |
| 联调环境自动注册（2026-12-16） | 通过 | `scripts/lti-dev.sh seed` 自动完成三步，重复执行时更新同一个课程级工具，client ID 不变。学生从该工具的活动启动，在浏览器中直接到达测验；resource link 记在新注册的 deployment 下，账号不变 |
| 只保留课程首页（2026-12-19） | 通过 | `seed` 把课程级工具的“カスタムパラメータ”设为课程资源的 `id=<uuid>`。在 Platform 手动添加活动（当时工具还开启 AGS，活动勾选了 Accept grades from the tool、成绩类型 Point；不用 Select content），用脚本模拟学生 `s.suzuki` 的浏览器走完 OIDC 流程：到达 `/course/view.php?id=2`，新建的 LTI 账号已选课，`student` 角色在课程上下文，`idnumber = S2026001`；resource link 收到 AGS lineitem（`…/lineitems/10/lineitem`；之后决定不使用 AGS，§9）。之后用 `lti-demo.sh reset` 恢复 |
| 启动后直接跳转（2026-12-19） | 通过 | 关闭 `allowframembedding` 后，学生启动停在 `launch.php` 的 “follow the link below” 中转页。按 §6.1 改为开启并由 Apache 发送 `frame-ancestors 'self'` 后，`launch.php` 直接 303 到 `/course/view.php?id=2`；页面响应头只有 `Content-Security-Policy: frame-ancestors 'self'`，没有 `X-Frame-Options` |


### 14.3 待后续验证


- 大学 Moodle 测试课程试点（第 8 阶段）：学号所在字段（Q3）、E4、E7、E9、E11、E12。
