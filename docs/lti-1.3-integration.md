# 学校官方 Moodle 通过 LTI 1.3 接入 CodeRunner Agent：方案与规格

> 状态：设计稿（未实施）
> 适用版本：自建端 Moodle 4.5（`setup.sh` 拉取的 `MOODLE_405_STABLE`），官方端为学校的 Moodle（≥ 4.1，以 4.x 为前提编写）。
> 本文所说的“代码评测工具”指本仓库部署出来的整套系统：自建 Moodle + CodeRunner + Agent 面板 + Agent API + Jobe。

## 0. 结论

1. **由自建 Moodle 作为 LTI 1.3 Tool，官方 Moodle 作为 Platform。** 不在 Agent API（FastAPI）里另写一套 LTI。原因是学生写代码、跑测试、使用 Agent 面板的页面都在自建 Moodle 里。LTI 启动后，学生必须进入自建 Moodle 的登录状态。
2. **LTI 1.3 协议部分直接使用 Moodle 4.5 自带的“Publish as LTI tool”**（`enrol_lti` + `auth_lti`，底层是 `packbackbooks/lti-1p3-tool`）。它已经实现了 OIDC 第三方发起登录、JWT 校验、按 `(iss, sub)` 绑定或创建账号、同步姓名、邮箱和头像、自动选课和分配角色、Deep Linking、成绩回传（AGS）和成员同步（NRPS）。
3. **本项目需要开发的只有四块**（见 §6）：
   - P0 部署与配置自动化：启用插件、HTTPS、Cookie、出站白名单。
   - P1 身份补充：保存学号和官方用户名。`auth_lti` 不保存这两个字段。
   - P1 教师看板与导出显示姓名、学号，不再只显示自建 Moodle 的内部 user id。
   - P1 Agent API 加固：学校全体学生都能访问后，当前“浏览器直连、`user_id` 由前端填写”的方式不再可接受。
4. **学生启动默认使用“新窗口”**，不嵌入 iframe。iframe 依赖第三方 Cookie，Safari 无法可靠使用（见 §7.3）。但教师使用 Deep Linking（“Select content”）时，官方 Moodle 一定会用 iframe 打开 Tool，所以 Tool 必须允许被嵌入（§6.1、§7.3）。
5. 第 1 阶段的本地联调已跑通 E1（学生首次启动）、E2（再次启动与资料同步）、E6（Deep Linking），记录见 §14。

## 1. 背景与目标

### 1.1 使用场景

1. 教师在官方 Moodle 的课程里添加一个“外部工具”活动，指向代码评测工具中的某门课程或某个 CodeRunner 测验。
2. 学生在官方 Moodle 里点击该活动。
3. 浏览器跳转到代码评测工具，**学生不需要输入任何账号密码**，直接进入对应课程或测验，并且已登录、已选课。
4. 代码评测工具通过 LTI 启动消息拿到学生的身份和基础资料：姓名、邮箱、学号、官方用户名、角色、来源课程。

### 1.2 目标

| 编号 | 目标 |
|---|---|
| G1 | 学生和教师从官方 Moodle 一键进入，无需二次登录 |
| G2 | 首次进入时自动创建账号，之后每次进入都识别为同一账号 |
| G3 | 自动获取并同步姓名、邮箱、学号、官方用户名、角色 |
| G4 | 自动选入对应课程，并按官方角色分配学生或教师角色 |
| G5 | 官方课程的教师进入后能直接使用该课程的 Agent 看板 |
| G6 | （可选）CodeRunner 测验成绩回传到官方 Moodle 成绩簿 |
| G7 | 自建 Moodle 原有的本地账号登录继续可用 |

### 1.3 不做的事

- 不把自建 Moodle 作为 Platform 去启动其他工具。
- 不支持 LTI 1.1 / 1.0。Moodle 自带支持，但本文不考虑。
- 不改造官方 Moodle 的代码。官方 Moodle 只需要管理员做配置。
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
| cron | 容器内每分钟执行一次 | 成绩回传和成员同步任务依赖 cron，已满足 |
| 生产部署 | `MOODLE_WWWROOT=https://<域名>/coderunner-agent`，`sslproxy=true` | LTI 1.3 要求 HTTPS，已满足；需要再设置 `cookiesecure` |

## 3. 方案选型

| | A. 自建 Moodle 用自带的 Publish as LTI tool（**采用**） | B. 在 Agent API（FastAPI）里实现 LTI Tool | C. 对接学校 SSO（SAML/CAS/OIDC） |
|---|---|---|---|
| 协议实现 | Moodle 核心自带，有官方测试和安全更新 | 自己用 `pylti1.3` 实现，自己维护 | 不涉及 LTI |
| 登录进自建 Moodle | 自带 | 还需要再做一套“FastAPI → Moodle”的 SSO 桥 | 自带（需要额外插件） |
| 选课与角色 | 自带 | 需要调用 Moodle Web Service 实现 | 需要另做 |
| 成绩回传和成员同步 | 自带（AGS / NRPS） | 自己实现 | 不支持 |
| 从官方课程一键进入指定测验 | 支持，Deep Linking 可选择内容 | 需要自己实现 | 不支持，只能登录 |
| 学校侧工作 | 管理员注册一个外部工具 | 同左 | 需要 IdP 管理员配合，通常更难申请 |
| 自研代码量 | 少（只做身份补充、看板和加固） | 多 | 中 |

选择 A。B 和 C 的工作量都包含 A 已经自带的部分，而且 B 中 LTI 校验的安全责任全部落在本项目上。

## 4. 总体架构

### 4.1 角色与端点

- **Platform**：学校官方 Moodle，下文记为 `https://lms.school.example`。
- **Tool**：自建 Moodle，`wwwroot` 记为 `https://tool.example/coderunner-agent`。

Tool 端点（全部由 `enrol_lti` 提供，无需开发）：

| 用途 | URL |
|---|---|
| 动态注册（Dynamic Registration） | `{wwwroot}/enrol/lti/register.php?token=…`（在自建 Moodle 后台生成，一次性使用） |
| OIDC 登录发起（Initiate login URL） | `{wwwroot}/enrol/lti/login.php` |
| 启动 / 重定向 URI（Tool URL / Redirection URI） | `{wwwroot}/enrol/lti/launch.php` |
| Deep Linking 启动 | `{wwwroot}/enrol/lti/launch_deeplink.php` |
| Tool 公钥 JWKS | `{wwwroot}/enrol/lti/jwks.php` |

Platform 端点（官方 Moodle 的 `mod_lti` 提供，动态注册时会自动交换）：

| 用途 | URL |
|---|---|
| Issuer（`iss`） | `https://lms.school.example`（即官方 `wwwroot`） |
| 授权端点 | `https://lms.school.example/mod/lti/auth.php` |
| Token 端点（AGS/NRPS 使用） | `https://lms.school.example/mod/lti/token.php` |
| Platform 公钥 JWKS | `https://lms.school.example/mod/lti/certs.php` |

### 4.2 网络方向

| 方向 | 用途 | 要求 |
|---|---|---|
| 学生浏览器 → Tool | 登录发起、启动、之后的所有页面 | Tool 对学生可访问（公网或校园网） |
| Tool → Platform | 拉取 Platform JWKS；AGS 和 NRPS 的 token 请求和 API 调用 | 自建服务器能出站访问官方 Moodle；Moodle 的 `curlsecurityblockedhosts` 不能拦截它（§7.2） |
| Platform → Tool | 拉取 Tool JWKS（校验 Deep Linking 返回和服务调用的客户端断言）；动态注册时访问 `register.php` | 官方服务器能访问自建服务器 |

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
    T-->>S: 302 到课程页或 CodeRunner 测验页（已登录）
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
| `…/claim/custom` 中的 `id` | 发布资源的 UUID（Deep Linking 自动写入，手动配置时需要填写） | 决定打开哪门课程或哪个活动 | 已有，**必需** |
| `…/claim/lis` 中的 `person_sourcedid` | 官方 `user.idnumber`（通常是学号），**总是发送** | **新增**：写入 `user.idnumber` 和身份表 | §6.2 |
| `…/claim/ext` 中的 `user_username` | 官方 `user.username`（通常是学校登录名），共享姓名时才发送 | **新增**：写入身份表 | §6.2 |
| `…/claim/launch_presentation` 中的 `locale` | 学生在官方 Moodle 中当前使用的语言 | **新增（可选）**：语言包已安装时写入 `user.lang` | §6.2 |
| `…/claim/endpoint`（AGS） | 成绩服务地址 | 成绩回传 | 已有，需开启 |
| `…/claim/namesroleservice`（NRPS） | 成员服务地址 | 成员同步 | 已有，需开启 |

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

**Deep Linking 的例外**：教师在官方端点击 “Select content” 时，`launch_deeplink.php` 固定使用 “existing accounts only” 模式，不受上表设置影响。并且选择列表只显示该账号在对应课程中拥有 `enrol/lti:config` 权限（默认即编辑教师）的发布资源。所以：

- 教师第一次使用 Deep Linking 时，必须绑定一个**自建端已有的本地账号**，并且该账号是目标课程的编辑教师。
- 绑定完成后，之后的普通启动和 Deep Linking 都会直接识别为这个账号。
- 如果教师之前已经通过普通启动自动创建了 LTI 账号（`auth = lti`），这个账号无法用于 Deep Linking 的绑定（它没有密码）。需要由自建端管理员为该账号所在的课程分配编辑教师角色，或者让教师改用本地账号重新绑定。

因此，教师的首次启动方式建议保持 “Prompt for new or existing”，并在开课前由自建端管理员为每位教师准备好本地账号。

### 5.4 角色映射

| 官方角色（LTI roles） | 自建 Moodle 角色 | 效果 |
|---|---|---|
| Learner | `student` | 能作答 CodeRunner、使用 Agent 面板 |
| Instructor / ContentDeveloper | `editingteacher` | 拥有 `local/coderunner_agent:viewdashboard`，能看该课程的看板 |
| Administrator（平台管理员） | 按 Instructor 处理 | `enrol_lti` **不会**授予自建 Moodle 站点管理员权限 |

角色分配在**发布资源所在的上下文**：

- 发布整门课程：角色分配在课程上下文。
- 发布单个测验：选课仍然是课程级的，但角色只分配在该测验的上下文（联调 E1 已确认，`contextlevel = 70`）。学生只能使用这个测验，看不到课程里的其他活动。

这对教师看板（G5）有影响：看板要求在**课程上下文**拥有 `viewdashboard`。如果教师通过测验级资源自动创建账号，就只在该测验上有编辑教师角色，打不开看板。所以：

- 让教师绑定自建端已有的本地账号（§5.3），该账号本来就有课程级角色；或者
- 另外发布一个课程级资源，供教师进入。

另外，**学生**从测验级资源启动后，`enrol_lti` 会把整个会话的页面布局强制设为 `embedded`（没有导航栏和侧栏）。联调已确认，在这种布局下 CodeRunner 编辑器和 Agent 面板都能正常显示，面板拿到的 `userId` 是 LTI 账号在自建端的 id。

## 6. 需要开发的内容

### 6.1 P0：部署与配置自动化

目标：新环境执行 `./setup.sh --prod` 后，LTI 相关开关就已打开，管理员只需要在后台完成注册（§8）。

**状态：已实现（第 2 阶段）。** 本地联调环境也走同一段代码（`docker-compose.lti-dev.yml` 设置 `LTI_ENABLED=true`）。

| 项目 | 做法 |
|---|---|
| 新增环境变量 | `.env.example` 的 PRODUCTION 块新增 `LTI_ENABLED`（默认 `false`）和 `LTI_PLATFORM_HOSTS`（官方 Moodle，逗号分隔；写主机名时默认 `https://`，也可以写完整 origin）。`docker-compose.yml` 把两者传给 `moodle` 容器 |
| 启用插件 | `moodle/entrypoint.sh` 的 `configure_lti()`：用 `admin/cli/cfg.php` 在 `auth` 和 `enrol_plugins_enabled` 中**追加** `lti`，不覆盖已有值，已存在时不重复添加 |
| Cookie | wwwroot 为 HTTPS 或 `MOODLE_SSL_PROXY=true` 时，用 `cfg.php` 设置 `cookiesecure=1`。`auth_lti` 只有在 `is_moodle_cookie_secure()` 为真时才会把会话 Cookie 设置为 `SameSite=None; Secure`。<br/>（原计划写进 `config.php` 的注入块；改用 `cfg.php`，因为注入块只在首次部署时写入，已有站点拿不到。）wwwroot 不是 HTTPS 时只打印警告 |
| 允许被嵌入 | 设置 `allowframembedding=1`。官方 Moodle 的 Deep Linking（“Select content”）在弹窗 iframe 中打开 Tool；不开启时，Tool 返回 `X-Frame-Options: sameorigin`，弹窗一片空白（联调已复现） |
| 限制嵌入方 | 开启嵌入后 Moodle 不再发送防嵌入的响应头。entrypoint 根据 `LTI_PLATFORM_HOSTS` 在**容器内的 Apache** 生成 `conf-enabled/zz-lti-frame-ancestors.conf`：`Content-Security-Policy: frame-ancestors 'self' <官方 Moodle>`，防止点击劫持（镜像启用了 `mod_headers`）。`LTI_PLATFORM_HOSTS` 为空时打印警告 |
| 出站白名单 | 解析 `LTI_PLATFORM_HOSTS` 中的主机，若是私有地址，打印需要从 `curlsecurityblockedhosts` 中移除的单个 IP（§7.2）。**只提示，不自动修改**，避免误开放 SSRF 防护 |
| 关闭时 | `LTI_ENABLED=false` 时不修改任何设置（管理员可能手动配置过），只删除 CSP 配置文件 |
| 文档 | README 的 Deployment 一节增加 “Connecting to a school Moodle (LTI 1.3)” |

`configure_lti()` 每次容器启动都会执行，可以重复执行（幂等）。验证记录见 §14.1。

### 6.2 P1：LTI 身份补充（`local_coderunner_agent`）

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

**现状**：Agent API 的 SQLite 只存自建 Moodle 的 `user_id`；`dashboard.js` 直接显示这个数字。

**做法**：在 Moodle 侧补充显示信息，**不把个人信息写入 Agent 的 SQLite**。这样 Agent 端保持匿名，隐私删除也只需要处理 Moodle 一侧。

| 位置 | 修改 |
|---|---|
| `api.php` | 对看板的学生列表和学生明细响应做后处理：收集响应中的 `user_id`，批量查询 `user` 表和 `local_cra_lti_identity`，在每条记录上加 `display_name`、`idnumber`、`platform_username` 后再返回 |
| `api.php`（导出） | CSV/JSON 导出增加同样三列。只有拥有 `viewdashboard` 权限的人能导出，这一点保持不变 |
| `amd/src/dashboard.js` | 学生列显示“姓名（学号）”；搜索框同时匹配 `user_id`、姓名、学号；重新构建 `amd/build/dashboard.min.js` |
| 权限 | 显示姓名需要 `moodle/site:viewfullnames`，显示学号需要 `moodle/user:viewhiddendetails` 或 `moodle/site:viewuseridentity`（课程上下文）。没有对应权限时，不返回该字段 |

### 6.4 P1：Agent API 加固（接入全校前必须完成）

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

两个站点使用 HTTP，并且是同一 scheme 的同一站点。新窗口启动流程可以跑通，但 `SameSite=None; Secure` 的路径在这个环境里测不到。iframe 和 Cookie 的问题需要在 HTTPS 的预发布环境中验证。

另一种快速自测方式是用公开的 LTI 测试平台（例如 saLTIre）作为 Platform。只要求自建端能访问公网，适合在自建 Moodle 尚未公网可达时验证 JWT 和 claim 的处理。

## 7. 部署与网络要求

### 7.1 基本要求

| 项目 | 要求 |
|---|---|
| HTTPS | Tool 和 Platform 都必须使用 HTTPS，证书必须由公共 CA 签发（官方 Moodle 的 curl 会校验证书） |
| `wwwroot` | 一旦向官方 Moodle 注册，**不能再修改**。登录发起地址、启动地址、JWKS 地址里都包含它，修改后需要重新注册 |
| 反向代理 | 现有规则 `/coderunner-agent/ → Moodle` 已覆盖 `/enrol/lti/*.php`；需确认 Apache 对跨站 POST 没有额外拦截（例如 WAF 规则） |
| 时钟 | 两台服务器都必须开启 NTP。JWT 的 `iat`/`exp` 校验对时钟偏差敏感 |
| cron | 已每分钟执行一次，满足成绩回传和成员同步的需要 |
| 私钥 | Tool 的签名私钥存放在 `config_plugins`（`enrol_lti / lti_13_privatekey`），会随数据库备份一起备份。需要轮换时，用 Moodle 后台的功能重新生成，并让官方端重新拉取 JWKS（官方端按 JWKS URL 拉取，一般无需手动操作） |

### 7.2 出站访问与 `curlsecurityblockedhosts`

Moodle 默认禁止 curl 访问 `10.0.0.0/8`、`172.16.0.0/12`、`192.168.0.0/16` 等私有地址。如果官方 Moodle 在校园网内，从自建服务器解析到的是私有 IP，那么拉取 Platform JWKS、成绩回传等调用都会失败。错误信息通常是 “The URL is blocked”。

处理方式：在自建 Moodle 的“站点管理 → 安全 → HTTP 安全”中，只从屏蔽列表里**移除官方 Moodle 所在的单个 IP**（不要整段放开）。另外，`curlsecurityallowedport` 默认只允许 80 和 443；如果官方 Moodle 使用其他端口，需要把该端口加进去。

### 7.3 新窗口还是 iframe

| | 新窗口（**学生启动的默认方式**） | iframe 嵌入 |
|---|---|---|
| Cookie | 第一方 Cookie，各浏览器都能正常工作 | 依赖第三方 Cookie。Chrome 下 `auth_lti` 使用 CHIPS（`Partitioned`）可以工作；Safari 默认阻止，会出现 Cookie 检查页，提示改为在新窗口打开 |
| 自建端配置 | `cookiesecure=true` | 需要 `allowframembedding=1`、`cookiesecure=true`，并且全程 HTTPS |
| 使用体验 | 新开标签页，CodeRunner 编辑器空间充足 | 在官方页面里显示，编辑器空间小 |

官方 Moodle 端在工具配置中把“默认启动容器”设为 **New window**。动态注册时，官方端默认会把它设为 “Embed, without blocks”（iframe），**注册后必须手动改**（联调已确认）。

**Deep Linking 没有新窗口选项**：官方 Moodle 总是在弹窗 iframe 中打开内容选择页面。所以：

- 自建端必须设置 `allowframembedding=1`（§6.1）。
- 生产环境两边是不同站点，教师的浏览器需要允许第三方 Cookie。Chrome 可以（CHIPS）；Safari 下内容选择可能失败。
- 失败时的退路：教师改用 Chrome，或者按 §8.4 第 3 步手动填写 `id=<uuid>`。

本地联调环境中两个站点同属 `localhost`，不会遇到第三方 Cookie 问题，所以这一点要在 HTTPS 预发布环境中验证（E10）。

## 8. 注册与配置步骤（运维手册）

### 8.1 自建 Moodle（Tool）管理员

1. 确认 §7 的条件都已满足，`.env` 中设置了 `LTI_ENABLED=true` 和 `LTI_PLATFORM_HOSTS`，并已重启 `moodle` 容器（§6.1）。容器日志应出现 `[moodle] LTI enabled: …`；若有私有地址提示，按提示处理（§7.2）。
2. （第 1 步已自动完成，未使用 `LTI_ENABLED` 时手动操作）站点管理 → 插件 → 认证 → 管理认证：启用 **LTI**。
3. （同上）站点管理 → 插件 → 选课方式 → 管理选课插件：启用 **Publish as LTI tool**；站点管理 → 安全 → HTTP 安全：勾选 **Allow frame embedding**。
4. 站点管理 → 插件 → 选课方式 → Publish as LTI tool → **Tool registration** → **Register a platform**：填写名称（例如“学校官方 Moodle”），得到一个**动态注册 URL**（只能使用一次）。
5. 把动态注册 URL 交给官方 Moodle 管理员。

### 8.2 官方 Moodle（Platform）管理员

1. 站点管理 → 插件 → 活动模块 → 外部工具 → 管理工具：在 “Tool URL” 中粘贴动态注册 URL → **Add LTI Advantage** → 确认注册。
2. 在工具卡片上点击 **Activate**。
3. 编辑工具配置。“动态注册后的值”一列是联调时 Moodle 4.5 → Moodle 4.5 动态注册自动写入的值：

   | 设置 | 应设为 | 动态注册后的值 | 理由 |
   |---|---|---|---|
   | Tool configuration usage | **在活动选择器中显示，并作为预配置工具** | 仅作为预配置工具（**需修改**） | 教师能在活动选择器里直接选到 |
   | Default launch container | **New window** | Embed, without blocks（**需修改**） | §7.3 |
   | Supports Deep Linking | 是 | 是 | 教师能直接选择具体测验 |
   | Share launcher's name with tool | **Always** | Always | 否则姓名和官方用户名都不会发送 |
   | Share launcher's email with tool | **Always** | Always | 否则邮箱为占位地址 |
   | Accept grades from the tool | Delegate to teacher 或 Always | 需要成绩回传时设置 |
   | IMS LTI Assignment and Grade Services | Use this service for grade sync and column management | 需要成绩回传时设置 |
   | IMS LTI Names and Role Provisioning | Use this service to retrieve members' information as per privacy settings | 需要成员同步时设置 |

4. 确认官方 Moodle 中学生的学号存放在 `idnumber`。如果学校把学号放在 `username` 里，§6.2 中的 `platform_username` 就是学号。

### 8.3 自建 Moodle 课程教师

1. 在要开放的课程中：课程 → 更多 → **Published as LTI tools** → 添加：
   - 发布对象：整门课程，或其中某个 CodeRunner 测验。需要成绩回传时，发布到测验级别。
   - LTI 版本：**LTI Advantage**。
   - 学生首次进入：**Automatic only**；教师首次进入：**Prompt for new or existing**（§5.3）。
   - 教师角色：`editingteacher`；学生角色：`student`。
   - 默认语言：授课语言（§5.2）。
   - Grade synchronisation：需要时开启。
   - User synchronisation：需要提前创建全班账号时开启（通过 NRPS 定时同步）。
2. 保存后，列表中会显示该资源的启动信息，其中包括 **Custom properties `id=<uuid>`**。

### 8.4 官方 Moodle 课程教师

1. 课程 → 添加活动 → 选择已注册的工具。
2. 点击 **Select content**（Deep Linking）。第一次使用时，弹出的自建 Moodle 页面会要求用**自建端已有的教师账号**登录并绑定（§5.3）。之后选择要开放的课程或测验，`custom.id` 会自动填入。
3. 如果不使用 Deep Linking：手动把 §8.3 第 2 步的 `id=<uuid>` 填进活动的 “Custom parameters”。**缺少这个参数时，启动会报 `ltiadvlauncherror:missingid`**。

## 9. 成绩回传与成员同步（可选）

- **成绩回传**：在测验级别的发布资源上开启 Grade synchronisation，官方端开启 AGS。自建 Moodle 的 `sync_grades` 定时任务会把测验成绩写回官方成绩簿中对应活动的成绩列。回传对象是 `enrol_lti` 中已关联到该 resource link 的学生；学生从该链接启动过一次即会建立关联。上线前需在 E8 中确认 NRPS 提前创建的账号在首次启动前是否也会回传。
- **成员同步**：开启 User synchronisation 和 NRPS 后，`sync_members` 任务会按官方课程名单提前创建账号并选课，或退课。好处是教师在学生首次进入之前就能在看板中看到全班名单；代价是每次同步都会向官方 Moodle 请求名单。通过 NRPS 创建的账号同样走 `auth_lti`，资料来自 NRPS 的成员信息。§6.2 的观察者不会处理这类账号，学号会在学生第一次启动时补齐。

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
| E1 | 学生首次从官方课程启动 | 自动创建账号并选课，落在指定测验页；姓名、邮箱、学号正确 |
| E2 | 同一学生再次启动 | 不新建账号；官方改名后，自建端同步更新 |
| E3 | 学生使用 Agent 面板 | 请求经过 `api.php`；Agent 日志中的 `user_id` 是该学生；回复语言符合设置 |
| E4 | 官方教师首次启动，选择绑定已有本地教师账号 | 绑定成功，能打开该课程的看板 |
| E5 | 看板 | 显示“姓名（学号）”，可以按学号搜索 |
| E6 | Deep Linking | 教师在官方端选择内容后，活动直接打开对应测验 |
| E7 | 缺少 `custom.id`，或者 `id` 对应的资源已禁用 | 显示明确的错误，不创建账号 |
| E8 | 成绩回传 | 学生提交测验后，下一次 cron 执行后官方成绩簿出现成绩 |
| E9 | 学生在自建端用本地账号登录的同时，从官方端以另一身份启动 | 切换为 LTI 绑定的账号，不串号 |
| E10 | Safari 和 Chrome、新窗口和 iframe | 新窗口在两者中都正常；iframe 在 Safari 中出现 Cookie 提示（符合预期） |
| E11 | 直接从公网访问 Agent API | 无法访问（H6），或返回 401（H5） |
| E12 | 官方服务器使用内网 IP | 未放行时启动失败并显示 “URL is blocked”；放行后正常 |

## 12. 实施计划

| 阶段 | 内容 | 产出 | 估计 |
|---|---|---|---|
| 1 | §6.5 联调环境 + 按 §8 手动走通 E1、E2、E6（**已完成**，见 §14） | `docker-compose.lti-dev.yml`、`lti-dev/`、`scripts/lti-dev.sh` | 1–2 天 |
| 2 | §6.1 部署自动化（**已完成**） | entrypoint、`.env.example`、README | 0.5 天 |
| 3 | §6.4 Agent API 加固 | 面板、`api.php`、FastAPI 依赖项、compose、Apache 配置 | 2–3 天 |
| 4 | §6.2 身份补充 | 观察者、身份表、隐私 provider、测试 | 2 天 |
| 5 | §6.3 看板与导出 | `api.php` 后处理、`dashboard.js`、测试 | 1–2 天 |
| 6 | HTTPS 预发布环境联调（E1–E12）+ 与学校管理员完成注册 | 测试记录 | 视学校配合情况 |

阶段 3 必须在开放给全校学生之前完成；阶段 4、5 可以和阶段 6 并行。

## 13. 待确认事项

| 编号 | 问题 | 影响 |
|---|---|---|
| Q1 | 官方 Moodle 的版本？（4.1 及以上可以直接按本文操作；3.x 版本的 1.3 支持不完整） | §8.2 的操作路径 |
| Q2 | 学校管理员是否愿意注册站点级外部工具，并把“共享姓名”和“共享邮箱”设为 Always？ | 不共享时，姓名和学号都拿不到，只能看到官方 user id |
| Q3 | 学号存放在官方 `idnumber` 还是 `username`？ | §6.2 的字段取值 |
| Q4 | 官方 Moodle 与自建服务器之间的网络是否双向可达？官方服务器解析到的是公网 IP 还是内网 IP？ | §4.2、§7.2 |
| Q5 | 是否需要成绩回传？发布到课程级还是测验级？ | §8.3、§9 |
| Q6 | 是否一定要在官方页面内嵌显示（iframe）？ | §7.3；如果需要，Safari 用户无法使用 |
| Q7 | 研究数据是否需要征得学生同意？由谁、在哪里取得？ | 可能需要在首次启动时显示同意页（不在本文范围内） |
| Q8 | 自建 Moodle 原有的本地账号学生，是否需要和 LTI 账号合并？ | 默认不合并；需要合并时，另写一次性迁移脚本，按学号匹配 |

## 14. 联调记录

### 14.1 第 1 阶段：本地联调（2026-12-09）

环境：[lti-dev/README.md](../lti-dev/README.md)。

- Platform：模拟官方 Moodle，Moodle 4.5，http://localhost:8080。
- Tool：自建 Moodle，Moodle 4.5，http://localhost。
- 两个站点都使用 HTTP，并且属于同一站点；浏览器为 Chromium。

| 编号 | 结果 | 观察 |
|---|---|---|
| 注册 | 通过 | 把 Tool 的动态注册 URL 粘贴到 Platform 后，两边都显示注册完成（Tool 端状态 COMPLETE，`iss=http://localhost:8080`）。Platform 端工具需要手动 Activate；启动容器和可见性需要手动修改（§8.2） |
| E6 Deep Linking | 通过（修改配置后） | ① 第一次尝试时弹窗空白，控制台报 `X-Frame-Options: sameorigin`；Tool 设置 `allowframembedding=1` 后正常。② 只出现“使用已有账号”选项，用 `ltidev_toolteacher` 登录并绑定后，列表中出现该账号作为编辑教师的两个发布资源。③ 选择测验返回后，活动的 Custom parameters 自动填入 `id=<uuid>` |
| E1 学生首次启动 | 通过 | 不需要输入密码，直接到达 Tool 的测验页。自动创建 `auth=lti` 账号，用户名为 `enrol_lti_13_<sha1>`，姓名和邮箱正确，`idnumber` 为空（需 §6.2）。课程级 `lti` 选课，`student` 角色在测验上下文。页面为 `embedded` 布局；Agent 面板正常显示，`userId` 为 Tool 账号 id |
| E2 再次启动 | 通过 | 不新建账号。在 Platform 上改名后，**学生重新登录 Platform** 再启动，Tool 中的姓名和邮箱才会更新（§5.2） |
| E9 浏览器中已登录其他 Tool 账号 | 通过（顺带验证） | 浏览器里的 Tool 会话原本是教师账号，学生启动后会话切换为学生账号 |
| 部署自动化（§6.1） | 通过 | 把 `auth`、`enrol_plugins_enabled` 中的 `lti` 删掉、`allowframembedding` 设为 0 后重启容器，三项都恢复；再次重启不会重复添加。`LTI_ENABLED=false` 时不改设置，也不发送 CSP。CSP 为 `frame-ancestors 'self' http://localhost:8080`：从 Platform 页面嵌入正常，从其他站点（`127.0.0.1:8766`）嵌入被浏览器拦截。私有地址提示用 `10.1.2.3` 的测试主机验证 |

### 14.2 待后续验证

- E8 成绩回传：Deep Linking 时勾选“Add to gradebook”（会同时勾选“Add to course”）后，Platform 活动 `grade=10`，Tool 端 resource link 收到 AGS lineitem（演示彩排时确认，见 [lti-demo-script.md](lti-demo-script.md)）。第一次联调时出现 `grade=0`、lineitem 为空，原因是操作顺序，而不是流程问题。实际的成绩回传（`sync_grades` 任务把分数写回 Platform 成绩簿）尚未验证。
- E3–E5、E7、E8、E10–E12，以及所有与 HTTPS、`SameSite=None` 有关的行为，需要在第 3–5 阶段完成后，在 HTTPS 预发布环境中验证。
