# LTI 1.3 接入：当前通信架构

> 本文描述**截至 2026-12-09 已经实现并在本地联调中验证过的**通信方式，以及与生产目标的差异。设计依据和待开发内容见 [lti-1.3-integration.md](lti-1.3-integration.md)，演示步骤见 [lti-demo-script.md](lti-demo-script.md)。
> 图中**实线**表示已实现，**虚线**表示规划中或尚未验证。

**颜色约定（所有图通用）**

| 颜色 | 是谁 | LTI 角色 | 本地联调中由谁扮演 |
|---|---|---|---|
| 🟦 蓝色 | **大学官方 Moodle**（学校的 Moodle，学生平时登录的地方） | Platform（平台） | 容器 `cra-lti-platform`，http://localhost:8080 |
| 🟩 绿色 | **自建 Moodle**（代码评测工具）及其后端 Agent API、Jobe | Tool（工具） | 容器 `cra-moodle`、`cra-agent`、`cra-jobe`，http://localhost |
| 无色 | 浏览器、外部服务 | — | — |

文中的“Platform”都指大学官方 Moodle，“Tool”都指自建 Moodle。

## 目录

| 图 | 内容 |
|---|---|
| [图 1](#图-1本地联调环境的部署) | 本地联调环境的部署：容器、端口、网络 |
| [图 2](#图-2生产目标部署) | 生产目标部署 |
| [图 3](#图-3一次性注册) | 一次性注册：课程级工具（正式采用）、动态注册（备选） |
| [图 4](#图-4学生启动核心流程) | 学生启动（核心流程） |
| [图 5](#图-5教师选择内容deep-linking) | 教师选择内容（Deep Linking） |
| [图 6](#图-6密钥与信任关系) | 密钥与信任关系 |
| [图 7](#图-7身份数据从哪里来存到哪里) | 身份数据从哪里来、存到哪里 |
| [图 8](#图-8agent-面板的调用路径) | Agent 面板和看板的调用路径（经 Moodle 代理） |
| [图 9](#图-9后台服务调用成绩与名单令牌已验证成绩写入尚未验证) | 后台服务调用：成绩与名单（令牌已验证，成绩写入尚未验证） |

## 角色与术语

| 术语 | 本项目中对应的系统 | 本地联调地址 |
|---|---|---|
| **Platform**（平台）🟦 | **大学官方 Moodle**。本地用另一个 Moodle（`cra-lti-platform`）模拟 | http://localhost:8080 |
| **Tool**（工具）🟩 | **自建 Moodle**（CodeRunner + Agent 面板），即“代码评测工具” | http://localhost |
| **Agent API** | FastAPI 后端，负责调用 LLM 并记录交互。只接受自建 Moodle 带共享密钥的请求 | `http://cra-agent:8001`（Docker 网络）；宿主机 `127.0.0.1:8001` 仅供调试 |
| **id_token** | 大学 Moodle 用私钥签名的 JWT，携带用户身份和上下文，每次启动都会发送一次 | — |
| **JWKS** | 一方公开的公钥集合，供另一方验证签名 | — |
| **iss / client_id / deployment_id** | 平台标识、平台分配给工具的编号、平台上的部署编号，三者共同确定“哪个平台的哪次安装” | `http://localhost:8080` / 注册时分配 / `1` |

## 图 1：本地联调环境的部署

```mermaid
flowchart LR
    B["开发机浏览器<br/>教师：普通窗口<br/>学生：无痕窗口"]

    subgraph NS["共享网络命名空间（network_mode: service:moodle）"]
        direction TB
        P["cra-lti-platform :8080<br/><b>大学官方 Moodle（模拟）</b><br/>= LTI Platform<br/>mod_lti"]
        T["cra-moodle :80<br/><b>自建 Moodle（代码评测工具）</b><br/>= LTI Tool<br/>CodeRunner + Agent 面板<br/>enrol_lti / auth_lti"]
    end

    DB[("cra-db（MySQL，两边共用一个容器）<br/>库 moodle_lti_platform → 大学官方 Moodle<br/>库 moodle → 自建 Moodle")]
    A["cra-agent<br/><b>Agent API</b>（FastAPI :8001）<br/>SQLite interactions.db"]
    J["cra-jobe<br/>代码沙箱"]
    O(["OpenAI API"])

    B -- "http://localhost:8080<br/>登录大学 Moodle、点活动" --> P
    B -- "http://localhost<br/>LTI 登录 / 启动 / 作答" --> T
    T <-- "localhost:80 ⇄ localhost:8080<br/>服务器之间：JWKS、注册、令牌" --> P
    T --> DB
    P --> DB
    T -- "http://cra-jobe 运行代码" --> J
    T -- "http://cra-agent:8001<br/>X-CRA-Token 共享密钥" --> A
    A --> O

    classDef uni fill:#dbeafe,stroke:#2563eb,color:#1e3a8a
    classDef ours fill:#dcfce7,stroke:#16a34a,color:#14532d
    class P uni
    class T,A,J ours
```

要点：

- 蓝色的 `cra-lti-platform` 就是本地扮演的**大学官方 Moodle**。正式接入时它会换成学校真正的 Moodle（图 2），绿色部分保持不变。
- 两个 Moodle **共享同一个网络命名空间**。因此对浏览器和对服务器来说，`localhost:80` 都指向自建 Moodle，`localhost:8080` 都指向模拟的大学 Moodle。LTI 要求两边使用完全一致的 URL（`iss`、回调地址、JWKS 地址），这是本地能跑通的前提。
- 两个站点的主机名都是 `localhost`，所以模拟大学 Moodle 的会话 Cookie 改名为 `MoodleSessionplt`，自建 Moodle 的是 `MoodleSessioncra`。
- 开发环境放开了 Moodle 对 localhost 的出站访问限制，自建 Moodle 还允许访问 8080 端口。**生产环境不这样做**，见规格 §7.2。

## 图 2：生产目标部署

```mermaid
flowchart LR
    S["学生 / 教师浏览器"]

    subgraph U["大学（学校信息中心管理）"]
        L["<b>大学官方 Moodle</b>（4.5）<br/>https://lms.school.example<br/>= LTI Platform<br/>每门课程一个课程级工具"]
    end

    subgraph H["我方自建服务器 https://tool.school.example（校园网）"]
        direction TB
        AP["Apache（SSL 终止）<br/>CSP frame-ancestors 只允许大学 Moodle"]
        T["<b>自建 Moodle</b> :8003<br/>/coderunner-agent/<br/>= LTI Tool"]
        A["Agent API<br/>（只在 Docker 网络内）"]
        J["Jobe"]
        D[("MySQL")]
        AP --> T
        T -- "Docker 网络 + 共享密钥" --> A
        T --> J
        T --> D
    end

    S -- "HTTPS" --> L
    S -- "HTTPS：LTI 启动 / 作答 / 面板" --> AP
    T -- "HTTPS：大学公钥、令牌、成绩、名单<br/>（只有我方访问大学）" --> L

    classDef uni fill:#dbeafe,stroke:#2563eb,color:#1e3a8a
    classDef ours fill:#dcfce7,stroke:#16a34a,color:#14532d
    class L uni
    class AP,T,A,J,D ours
    style U fill:#eff6ff,stroke:#2563eb
    style H fill:#f0fdf4,stroke:#16a34a
```

与本地环境的差异：

| 项目 | 本地联调 | 生产目标 |
|---|---|---|
| 大学官方 Moodle | 本地容器 `cra-lti-platform`（:8080）模拟 | 学校真正的 Moodle 4.5。由课程教师在课程中添加课程级工具（图 3），不需要站点管理员 |
| 协议 | HTTP，两个站点同属一个站点（same-site） | HTTPS（公共 CA 证书）。两边在同一注册域下，也是 same-site，Deep Linking 弹窗不受第三方 Cookie 限制 |
| 服务器之间互访 | 共享网络命名空间，走 localhost | 走校园网，只有自建 Moodle 访问大学 Moodle；自建端的 `curlsecurityblockedhosts` 只放行大学 Moodle 的单个 IP。课程级工具使用 RSA 公钥，大学 Moodle 不访问自建端 |
| 被嵌入（Deep Linking 弹窗） | `allowframembedding=1` | 同左，并在 Apache 上用 CSP 限制只允许大学 Moodle 嵌入 |
| Agent API | 只能通过 Moodle 访问；宿主机端口只绑定 `127.0.0.1:8001`，供调试 | 只能通过 Moodle 访问，不发布到公网（规格 §6.4） |

## 图 3：一次性注册

每门课程做一次，之后的启动都依赖这次交换得到的信息。

### 正式采用：课程级工具（不需要大学站点管理员）

大学 Moodle 的课程教师有 `mod/lti:addcoursetool` 权限，可以在自己的课程中添加 LTI 1.3 工具，不需要站点管理员审批。课程级工具不能动态注册，client ID 要在保存后才生成，所以分两步。我方的操作用 `scripts/lti-course-tool.sh` 完成（规格 §8）。

```mermaid
sequenceDiagram
    autonumber
    box rgb(220,252,231) 🟩 我方
    actor Op as 自建 Moodle 管理员
    participant T as 自建 Moodle<br/>Tool（enrol_lti）
    end
    box rgb(219,234,254) 🟦 大学侧
    actor Te as 课程教师
    participant P as 大学官方 Moodle<br/>Platform（mod_lti）
    end

    Op->>T: lti-course-tool.sh prepare "课程名"
    T-->>Op: 注册草稿 + 填写清单<br/>（启动地址、登录发起地址、重定向 URI、RSA 公钥）
    Op-->>Te: 发送填写清单
    Te->>P: 课程 → More → LTI External tools → Add tool<br/>LTI 1.3、公钥类型 RSA key、新窗口、共享姓名和邮箱：常に
    P-->>Te: 保存后生成 client ID；编辑页 URL 中的 typeid 即 deployment ID
    Te-->>Op: 回传 client ID 和 deployment ID
    Op->>T: lti-course-tool.sh complete 注册号 大学地址 client ID deployment ID
    T->>P: GET /mod/lti/certs.php（检查能否取得大学公钥）
    T->>T: 草稿 → 已完成，并添加 deployment
```

大学 Moodle 从不访问我方：它用教师粘贴的 RSA 公钥验证我方签名（Deep Linking 响应、成绩回传的令牌请求）。同一个学生从不同课程进入，对应的仍是同一个自建账号，因为账号绑定按 `(iss, sub)` 区分，与 client ID 无关。

### 备选：站点级工具（动态注册，需要大学站点管理员）

第 1 阶段联调使用的方式。只有大学站点管理员能操作，本项目不采用，保留作对照。

```mermaid
sequenceDiagram
    autonumber
    box rgb(219,234,254) 🟦 大学侧
    actor Admin as 大学 Moodle 管理员
    participant P as 大学官方 Moodle<br/>Platform（mod_lti）
    end
    box rgb(220,252,231) 🟩 我方
    participant T as 自建 Moodle<br/>Tool（enrol_lti）
    end

    Note over T: 事先由自建 Moodle 管理员或 seed 脚本<br/>创建注册草稿，得到一次性 token
    Admin->>P: 在“管理工具”页粘贴<br/>http://localhost/enrol/lti/register.php?token=…
    P->>Admin: 打开自建 Moodle 的注册页<br/>（附带 openid_configuration 和 registration_token）
    Admin->>T: GET /enrol/lti/register.php?token=…&openid_configuration=…
    T->>P: GET /mod/lti/openid-configuration.php<br/>取得 issuer、授权端点、令牌端点、JWKS、注册端点
    T->>P: POST /mod/lti/openid-registration.php<br/>（Bearer registration_token）<br/>提交登录发起地址、启动地址、Deep Linking 地址、自建 Moodle 的 JWKS
    P-->>T: 返回 client_id、deployment_id
    T->>T: 保存：iss、client_id、大学 Moodle 的 JWKS、授权端点、令牌端点<br/>草稿 → 已完成
    T-->>Admin: postMessage 'org.imsglobal.lti.close'，关闭注册窗口
    Admin->>P: 点击 Activate，并修改两项设置<br/>（启动方式改为新窗口；在活动选择器中显示）
```

注册完成后，两边各自记住了什么：

| 🟦 大学官方 Moodle 记住的（`lti_types` / `lti_types_config`） | 🟩 自建 Moodle 记住的（`enrol_lti_app_registration` / `enrol_lti_deployment`） |
|---|---|
| 自建 Moodle 的登录发起地址 `…/enrol/lti/login.php?id=…` | `iss` = `http://localhost:8080` |
| 启动地址 `…/enrol/lti/launch.php` | `client_id` |
| Deep Linking 地址 `…/enrol/lti/launch_deeplink.php` | 大学 Moodle 授权端点 `/mod/lti/auth.php` |
| 自建 Moodle 的公钥：课程级工具是粘贴的 RSA 公钥；动态注册是 JWKS 地址 `…/enrol/lti/jwks.php` | 大学 Moodle 的 JWKS `/mod/lti/certs.php` |
| 共享姓名和邮箱：Always（课程级工具由教师选择；动态注册自动写入） | 大学 Moodle 令牌端点 `/mod/lti/token.php` |
| 成绩服务、名单服务（课程级工具由教师选择；动态注册自动写入） | `deployment_id` = 工具的 typeid |

## 图 4：学生启动（核心流程）

这是 OIDC 第三方发起登录加 id_token 的流程。第 2–7 步都由浏览器自动完成，学生看不到。

```mermaid
sequenceDiagram
    autonumber
    actor S as 学生浏览器
    box rgb(219,234,254) 🟦 大学侧
    participant P as 大学官方 Moodle<br/>Platform（本地 :8080 模拟）
    end
    box rgb(220,252,231) 🟩 我方
    participant T as 自建 Moodle<br/>Tool（localhost）
    participant DB as 自建 Moodle 数据库
    end

    S->>P: 在大学 Moodle 的课程中点击 test quiz 活动（/mod/lti/view.php）
    P-->>S: window.open 新窗口，自动提交表单
    S->>T: POST /enrol/lti/login.php<br/>iss, login_hint=4, target_link_uri,<br/>lti_message_hint, client_id
    T-->>S: 302 → 大学 Moodle 授权端点<br/>附带 state、nonce；设置 state Cookie
    S->>P: GET /mod/lti/auth.php?scope=openid&response_type=id_token<br/>&response_mode=form_post&prompt=none&…
    Note over P: 检查学生在大学 Moodle 的登录状态<br/>组装声明，用大学 Moodle 私钥签名（RS256，有效期 60 秒）
    P-->>S: 自动提交表单
    S->>T: POST /enrol/lti/launch.php<br/>id_token, state
    T->>P: GET /mod/lti/certs.php（取大学 Moodle 公钥，有缓存）
    Note over T: 校验签名、iss、aud=client_id、exp/iat、<br/>nonce、state、deployment_id
    T->>DB: auth_lti：按 (iss, sub) 查找绑定<br/>首次：新建 enrol_lti_13_… 账号并绑定<br/>以后：同步姓名、邮箱、头像
    T->>DB: enrol_lti：按 custom.id 找到发布资源<br/>选课、分配角色，记录 context、resource link、<br/>成绩服务和名单服务地址
    T-->>S: 302 → /mod/quiz/view.php（已登录，embedded 布局）
    S->>T: 作答 CodeRunner，打开 Agent 面板（见图 8）
```

学生在这个流程中看到的只有第 1 步在大学 Moodle 中的点击，以及最后出现的自建 Moodle 测验页。

## 图 5：教师选择内容（Deep Linking）

```mermaid
sequenceDiagram
    autonumber
    actor Te as 教师浏览器
    box rgb(219,234,254) 🟦 大学侧
    participant P as 大学官方 Moodle<br/>Platform
    end
    box rgb(220,252,231) 🟩 我方
    participant T as 自建 Moodle<br/>Tool
    end

    Te->>P: 在大学 Moodle 课程中新建外部工具活动，点击 Select content
    P-->>Te: 打开弹窗（iframe）
    Te->>T: 在 iframe 中走完与图 4 第 3–7 步相同的 OIDC 流程<br/>消息类型 LtiDeepLinkingRequest → /enrol/lti/launch_deeplink.php
    Note over T: 需要 allowframembedding=1，<br/>否则返回 X-Frame-Options: sameorigin，弹窗空白
    T-->>Te: 首次：只允许“绑定已有账号”<br/>（launch_deeplink 固定使用 existing-only 模式）
    Te->>T: 用本地教师账号 ltidev_toolteacher 登录并绑定
    T-->>Te: 列出该账号拥有 enrol/lti:config 权限的发布资源
    Te->>T: 勾选 test quiz（Add to course + Add to gradebook）
    Note over T: 用自建 Moodle 私钥签名 LtiDeepLinkingResponse<br/>（内容项：启动地址 + custom.id + 成绩项）
    T-->>Te: 自动提交表单
    Te->>P: POST /mod/lti/contentitem_return.php（JWT）
    Note over P: 用自建 Moodle 公钥验证签名<br/>课程级工具：注册时粘贴的 RSA 公钥（不访问自建 Moodle）<br/>动态注册：GET /enrol/lti/jwks.php
    P-->>Te: 关闭弹窗，自动填好活动名和 custom 参数 id=（资源 uuid）
```

## 图 6：密钥与信任关系

```mermaid
flowchart LR
    subgraph TL["🟩 自建 Moodle（Tool）"]
        TK["自建 Moodle 私钥<br/>config_plugins: enrol_lti / lti_13_privatekey"]
        TJ["自建 Moodle 公钥<br/>课程级工具：粘贴到大学端（RSA key）<br/>动态注册：/enrol/lti/jwks.php"]
    end
    subgraph PL["🟦 大学官方 Moodle（Platform）"]
        PK["大学 Moodle 私钥"]
        PJ["/mod/lti/certs.php<br/>大学 Moodle 公钥（JWKS）"]
    end

    PK -- "签名" --> M1["id_token<br/>（启动、Deep Linking 请求）<br/>大学 → 自建"]
    M1 -- "自建 Moodle 用大学公钥验证" --> PJ
    TK -- "签名" --> M2["Deep Linking 响应<br/>服务令牌的客户端断言<br/>自建 → 大学"]
    M2 -- "大学 Moodle 用自建公钥验证" --> TJ

    classDef uni fill:#dbeafe,stroke:#2563eb,color:#1e3a8a
    classDef ours fill:#dcfce7,stroke:#16a34a,color:#14532d
    class PK,PJ uni
    class TK,TJ ours
    style PL fill:#eff6ff,stroke:#2563eb
    style TL fill:#f0fdf4,stroke:#16a34a
```

- 双方都**不交换私钥**，也没有共享密码。信任来自注册时登记的公钥（自建端登记大学的 JWKS 地址；大学端登记自建端的 RSA 公钥，动态注册时是 JWKS 地址）：
  - 自建 Moodle 只接受用大学 Moodle 公钥能验证的 id_token。
  - 大学 Moodle 只接受用自建 Moodle 公钥能验证的响应和令牌请求。
- id_token 有效期为 60 秒，并且有 nonce，不能重放。state Cookie 把一次启动绑定到发起它的那个浏览器。

## 图 7：身份数据从哪里来、存到哪里

```mermaid
flowchart LR
    subgraph SRC["🟦 大学官方 Moodle"]
        U1["用户 s.suzuki<br/>user.id = 4"]
        U2["姓名 / 邮箱"]
        U3["idnumber = S2026001"]
        U4["username = s.suzuki"]
        U5["课程角色 Learner"]
    end

    subgraph JWT["id_token 声明（经浏览器）"]
        C1["sub"]
        C2["given_name / family_name / email"]
        C3["lis.person_sourcedid"]
        C4["ext.user_username"]
        C5["roles / context / resource_link<br/>custom.id / AGS / NRPS"]
    end

    subgraph DST["🟩 自建 Moodle 数据库"]
        D1["auth_lti_linked_login<br/>(iss, sub) → userid"]
        D2["user<br/>username = enrol_lti_13_sha1(iss_sub)<br/>firstname / lastname / email"]
        D3["enrol_lti_users / user_enrolments<br/>role_assignments"]
        D4["enrol_lti_context<br/>enrol_lti_resource_link"]
        D5["local_cra_lti_identity<br/>user.idnumber"]
    end

    AG[("🟩 Agent SQLite<br/>interactions.user_id<br/>= 自建 user.id")]

    U1 --> C1 --> D1
    U2 --> C2 --> D2
    U5 --> C5 --> D3
    C5 --> D4
    U3 --> C3
    U4 --> C4
    C3 --> D5
    C4 --> D5
    D2 --> AG

    classDef uni fill:#dbeafe,stroke:#2563eb,color:#1e3a8a
    classDef ours fill:#dcfce7,stroke:#16a34a,color:#14532d
    class U1,U2,U3,U4,U5 uni
    class D1,D2,D3,D4,D5,AG ours
    style SRC fill:#eff6ff,stroke:#2563eb
    style DST fill:#f0fdf4,stroke:#16a34a
```

- D1–D4 由 Moodle 自带的 `auth_lti`、`enrol_lti` 保存。学号和官方用户名由本项目插件在 LTI 登录时保存到 `local_cra_lti_identity`，学号同时写入 `user.idnumber`（规格 §6.2）。
- Agent 只记录自建 Moodle 的 `user.id`，不记录姓名和学号。教师看板和导出中的“姓名（学号）”由 Moodle 在返回给浏览器前补充（规格 §6.3）。

## 图 8：Agent 面板和看板的调用路径

这一步完全发生在我方（绿色）内部，**大学官方 Moodle 不参与**。浏览器只和自建 Moodle 通信；Agent API 只接受自建 Moodle 带共享密钥的请求（规格 §6.4）。

```mermaid
flowchart LR
    B["学生 / 教师浏览器<br/>agent_panel.js、dashboard.js"]
    subgraph M["🟩 自建 Moodle：/local/coderunner_agent/api.php"]
        direction TB
        R["① 白名单：只放行 4 类接口"]
        W["② 面板写请求：校验 sesskey<br/>按 qubaid + slot 找到本人进行中的作答<br/>用户、课程、题目由服务端填写<br/>每人每分钟限 10 次"]
        D["② 看板读请求：viewdashboard 权限<br/>强制本课程 course_id"]
        E["③ 补充姓名、学号<br/>（学号需 viewuseridentity）"]
        R --> W
        R --> D
        D --> E
    end
    A["🟩 Agent API<br/>cra-agent:8001<br/>校验 X-CRA-Token<br/>评分只改本人记录"]
    O(["OpenAI"])

    B -- "POST feedback / PATCH rating<br/>?sesskey=…" --> R
    B -- "GET analytics / export" --> R
    W -- "X-CRA-Token" --> A
    D -- "X-CRA-Token" --> A
    A --> O

    classDef ours fill:#dcfce7,stroke:#16a34a,color:#14532d
    class R,W,D,E,A ours
    style M fill:#f0fdf4,stroke:#16a34a
```

| 浏览器发送的 | 服务端决定的 |
|---|---|
| `qubaid`、`slot`（题目所在的作答）、代码、测试结果、阶段、策略、语言 | `user_id`（当前登录用户）、`course_id`、`exercise_id`、题目文本、会话键 |

## 图 9：后台服务调用：成绩与名单（令牌已验证，成绩写入尚未验证）

启动消息里已经带上了服务地址（演示中 `show` 命令的第 5 节可以看到），但实际调用还没有验证（规格 E8）。

```mermaid
sequenceDiagram
    autonumber
    box rgb(220,252,231) 🟩 我方
    participant Cron as 自建 Moodle 定时任务<br/>（每分钟执行 cron）
    participant T as 自建 Moodle<br/>Tool
    end
    box rgb(219,234,254) 🟦 大学侧
    participant P as 大学官方 Moodle<br/>Platform
    end

    Cron->>T: sync_grades / sync_members
    T->>P: POST /mod/lti/token.php<br/>grant_type=client_credentials<br/>client_assertion = 用自建 Moodle 私钥签名的 JWT
    Note over P: 用自建 Moodle 公钥验证断言<br/>（课程级工具：粘贴的 RSA 公钥；动态注册：GET /enrol/lti/jwks.php）
    P-->>T: access_token（带 scope）
    T--)P: AGS：POST …/lineitems/{id}/lineitem/scores（把成绩写进大学 Moodle 成绩簿）
    T--)P: NRPS：GET …/bindings/{id}/memberships（从大学 Moodle 取课程名单）
```

## 端口与地址一览（本地联调）

| 地址 | 提供方 | 调用方 | 用途 |
|---|---|---|---|
| `localhost:8080/mod/lti/view.php`、`launch.php` | 🟦 大学 Moodle（模拟） | 浏览器 | 学生点活动，发起启动 |
| `localhost:8080/mod/lti/auth.php` | 🟦 大学 Moodle（模拟） | 浏览器（由自建 Moodle 重定向） | OIDC 授权，签发 id_token |
| `localhost:8080/mod/lti/certs.php` | 🟦 大学 Moodle（模拟） | 自建 Moodle 服务器 | 大学 Moodle 公钥 |
| `localhost:8080/mod/lti/token.php` | 🟦 大学 Moodle（模拟） | 自建 Moodle 服务器 | 服务访问令牌（课程级和站点级注册都已验证） |
| `localhost:8080/mod/lti/openid-configuration.php`、`openid-registration.php` | 🟦 大学 Moodle（模拟） | 自建 Moodle 服务器 | 动态注册 |
| `localhost:8080/mod/lti/contentitem_return.php` | 🟦 大学 Moodle（模拟） | 浏览器（iframe） | Deep Linking 返回 |
| `localhost/enrol/lti/register.php` | 🟩 自建 Moodle | 浏览器（管理员） | 动态注册入口 |
| `localhost/enrol/lti/login.php` | 🟩 自建 Moodle | 浏览器 | OIDC 登录发起 |
| `localhost/enrol/lti/launch.php` | 🟩 自建 Moodle | 浏览器 | 接收 id_token，登录并跳转 |
| `localhost/enrol/lti/launch_deeplink.php` | 🟩 自建 Moodle | 浏览器（iframe） | Deep Linking 选择页 |
| `localhost/enrol/lti/jwks.php` | 🟩 自建 Moodle | 大学 Moodle 服务器 | 自建 Moodle 公钥 |
| `localhost/local/coderunner_agent/api.php` | 🟩 自建 Moodle | 浏览器 | 面板和看板访问 Agent API 的唯一入口 |
| `cra-agent:8001/api/v1/…` | 🟩 Agent API | 自建 Moodle 服务器（`X-CRA-Token`） | 反馈、评分、统计、导出 |
| `http://cra-jobe` | 🟩 Jobe | 自建 Moodle 服务器（仅 Docker 网络） | 运行学生代码 |
