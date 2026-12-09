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
| [图 3](#图-3一次性注册动态注册) | 一次性注册（动态注册） |
| [图 4](#图-4学生启动核心流程) | 学生启动（核心流程） |
| [图 5](#图-5教师选择内容deep-linking) | 教师选择内容（Deep Linking） |
| [图 6](#图-6密钥与信任关系) | 密钥与信任关系 |
| [图 7](#图-7身份数据从哪里来存到哪里) | 身份数据从哪里来、存到哪里 |
| [图 8](#图-8agent-面板的调用路径) | Agent 面板的调用路径（现状与规划） |
| [图 9](#图-9后台服务调用成绩与名单) | 后台服务调用：成绩与名单（尚未验证） |

## 角色与术语

| 术语 | 本项目中对应的系统 | 本地联调地址 |
|---|---|---|
| **Platform**（平台）🟦 | **大学官方 Moodle**。本地用另一个 Moodle（`cra-lti-platform`）模拟 | http://localhost:8080 |
| **Tool**（工具）🟩 | **自建 Moodle**（CodeRunner + Agent 面板），即“代码评测工具” | http://localhost |
| **Agent API** | FastAPI 后端，负责调用 LLM 并记录交互 | http://localhost:8001 |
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
    B -- "http://localhost:8001<br/>面板直接请求（现状）" --> A
    T <-- "localhost:80 ⇄ localhost:8080<br/>服务器之间：JWKS、注册、令牌" --> P
    T --> DB
    P --> DB
    T -- "http://cra-jobe 运行代码" --> J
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
        L["<b>大学官方 Moodle</b><br/>https://lms.school.example<br/>= LTI Platform"]
    end

    subgraph H["我方自建服务器 https://tool.example"]
        direction TB
        AP["Apache（SSL 终止）<br/>CSP frame-ancestors 只允许大学 Moodle"]
        T["<b>自建 Moodle</b> :8003<br/>/coderunner-agent/<br/>= LTI Tool"]
        A["Agent API :8083<br/>（不再对公网开放）"]
        J["Jobe"]
        D[("MySQL")]
        AP --> T
        T -- "Docker 网络 + 共享密钥" --> A
        T --> J
        T --> D
    end

    S -- "HTTPS" --> L
    S -- "HTTPS：LTI 启动 / 作答 / 面板" --> AP
    T <-- "HTTPS：JWKS、注册、令牌、成绩、名单" --> L
    S -. "现状：/coderunner-agent/api/ 直连<br/>上线前删除（规格 §6.4 H6）" .-> A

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
| 大学官方 Moodle | 本地容器 `cra-lti-platform`（:8080）模拟 | 学校真正的 Moodle，由学校管理员完成图 3 的注册 |
| 协议 | HTTP，两个站点同属一个站点（same-site） | HTTPS，跨站，会话 Cookie 为 `SameSite=None; Secure` |
| 服务器之间互访 | 共享网络命名空间，走 localhost | 走公网或校园网；`curlsecurityblockedhosts` 只放行大学 Moodle 的单个 IP |
| 被嵌入（Deep Linking 弹窗） | `allowframembedding=1` | 同左，并在 Apache 上用 CSP 限制只允许大学 Moodle 嵌入 |
| Agent API | 浏览器直连 :8001 | 只能通过 Moodle 访问（规格 §6.4） |

## 图 3：一次性注册（动态注册）

只需要做一次，之后的启动都依赖这次交换得到的信息。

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
| 自建 Moodle 的 JWKS `…/enrol/lti/jwks.php` | 大学 Moodle 的 JWKS `/mod/lti/certs.php` |
| 共享姓名和邮箱：Always（自动写入） | 大学 Moodle 令牌端点 `/mod/lti/token.php` |
| 成绩服务、名单服务：开启（自动写入） | `deployment_id` = `1` |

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
    P->>T: GET /enrol/lti/jwks.php（用自建 Moodle 公钥验证签名）
    P-->>Te: 关闭弹窗，自动填好活动名和 custom 参数 id=（资源 uuid）
```

## 图 6：密钥与信任关系

```mermaid
flowchart LR
    subgraph TL["🟩 自建 Moodle（Tool）"]
        TK["自建 Moodle 私钥<br/>config_plugins: enrol_lti / lti_13_privatekey"]
        TJ["/enrol/lti/jwks.php<br/>自建 Moodle 公钥（JWKS）"]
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

- 双方都**不交换私钥**，也没有共享密码。信任来自注册时登记的 JWKS 地址：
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
    C3 -.-> D5
    C4 -.-> D5
    D2 --> AG

    classDef uni fill:#dbeafe,stroke:#2563eb,color:#1e3a8a
    classDef ours fill:#dcfce7,stroke:#16a34a,color:#14532d
    class U1,U2,U3,U4,U5 uni
    class D1,D2,D3,D4,D5,AG ours
    style SRC fill:#eff6ff,stroke:#2563eb
    style DST fill:#f0fdf4,stroke:#16a34a
```

- 实线部分是 Moodle 自带功能已经保存的数据。学号和官方用户名**已经随 id_token 送达**（演示中可以用 `scripts/lti-demo.sh decode` 查看），但**还没有保存**（虚线，规格 §6.2）。
- Agent 只记录自建 Moodle 的 `user.id`，不记录姓名和学号。教师看板要显示“姓名（学号）”时，由 Moodle 侧补充（规格 §6.3）。

## 图 8：Agent 面板的调用路径

这一步完全发生在我方（绿色）内部，**大学官方 Moodle 不参与**。学生经图 4 进入自建 Moodle 后，面板只和自建 Moodle、Agent API 通信。

```mermaid
flowchart TB
    subgraph NOW["现状（已实现）"]
        direction LR
        B1["学生浏览器<br/>agent_panel.js"] -- "POST /api/v1/feedback<br/>body 中的 user_id、course_id 由页面填写<br/>无鉴权" --> A1["Agent API"]
        M1["自建 Moodle<br/>agent_panel.php"] -. "渲染页面时写入<br/>userId = $USER->id" .-> B1
        A1 --> O1(["OpenAI"])
    end
    class M1,A1 ours

    subgraph PLAN["规划（规格 §6.4，接入全校前完成）"]
        direction LR
        B2["学生浏览器"] -- "POST /local/coderunner_agent/api.php<br/>+ sesskey" --> M2["自建 Moodle<br/>require_login + require_sesskey<br/>用服务端 $USER 覆盖 user_id"]
        M2 -- "X-CRA-Token 共享密钥<br/>仅 Docker 网络" --> A2["Agent API"]
        A2 --> O2(["OpenAI"])
    end
    class M2,A2 ours

    classDef ours fill:#dcfce7,stroke:#16a34a,color:#14532d
```

联调已确认：LTI 账号进入测验后，面板拿到的 `userId` 是这个 LTI 账号在自建 Moodle 中的 id，`preferredLanguage` 来自发布资源的默认语言。

## 图 9：后台服务调用：成绩与名单（尚未验证）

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
    P->>T: GET /enrol/lti/jwks.php（验证断言）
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
| `localhost:8080/mod/lti/token.php` | 🟦 大学 Moodle（模拟） | 自建 Moodle 服务器 | 服务访问令牌（尚未验证） |
| `localhost:8080/mod/lti/openid-configuration.php`、`openid-registration.php` | 🟦 大学 Moodle（模拟） | 自建 Moodle 服务器 | 动态注册 |
| `localhost:8080/mod/lti/contentitem_return.php` | 🟦 大学 Moodle（模拟） | 浏览器（iframe） | Deep Linking 返回 |
| `localhost/enrol/lti/register.php` | 🟩 自建 Moodle | 浏览器（管理员） | 动态注册入口 |
| `localhost/enrol/lti/login.php` | 🟩 自建 Moodle | 浏览器 | OIDC 登录发起 |
| `localhost/enrol/lti/launch.php` | 🟩 自建 Moodle | 浏览器 | 接收 id_token，登录并跳转 |
| `localhost/enrol/lti/launch_deeplink.php` | 🟩 自建 Moodle | 浏览器（iframe） | Deep Linking 选择页 |
| `localhost/enrol/lti/jwks.php` | 🟩 自建 Moodle | 大学 Moodle 服务器 | 自建 Moodle 公钥 |
| `localhost:8001/api/v1/feedback` | 🟩 Agent API | 浏览器（现状） | 面板请求 LLM 反馈 |
| `http://cra-jobe` | 🟩 Jobe | 自建 Moodle 服务器（仅 Docker 网络） | 运行学生代码 |
