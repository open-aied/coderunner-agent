# LTI 1.3 本地联调环境

> 仅用于开发。设计依据见 [docs/lti-1.3-integration.md](../docs/lti-1.3-integration.md) §6.5。
> 通信架构图见 [docs/lti-architecture.md](../docs/lti-architecture.md)；演示流程见 [docs/lti-demo-script.md](../docs/lti-demo-script.md)（配套 `scripts/lti-demo.sh`）。

在本机再起一个 Moodle，模拟学校的官方 Moodle（LTI Platform），用它通过 LTI 1.3 启动本项目的自建 Moodle（LTI Tool）。

| 角色 | 地址 | 容器 |
|---|---|---|
| Tool：自建 Moodle（CodeRunner Agent） | http://localhost | `cra-moodle` |
| Platform：模拟官方 Moodle | http://localhost:8080 | `cra-lti-platform` |

## 为什么这样搭

- LTI 1.3 中，`iss`、登录发起地址、JWKS 地址等 URL 必须在**浏览器和服务器两边都指向同一台机器**。如果用 `localhost` 加容器名的组合，浏览器访问的是一个地址，容器内 curl 访问的却是另一个地址，签名校验会失败。
- 所以 Platform 容器使用 `network_mode: service:moodle`，和 Tool 共享同一个网络命名空间。这样 `localhost:80` 和 `localhost:8080` 在浏览器和两个容器里含义完全相同。
- 两个站点的主机名都是 `localhost`，Cookie 会互相可见，所以 Platform 的会话 Cookie 名改为 `MoodleSessionplt`。
- Platform 使用单独的代码目录（`.lti-dev/platform-src`，从 `moodle-src` 浅克隆）、单独的数据库（`moodle_lti_platform`）和单独的数据卷，不会写入 Tool 的数据。
- 两边都放开了 Moodle 对 localhost 的 curl 拦截，Tool 还额外允许访问 8080 端口。**生产环境不能这样做**（规格 §7.2）。
- 两个站点都是 HTTP，并且属于同一站点（same-site）。新窗口启动可以完整跑通，但 `SameSite=None; Secure` 和 iframe 相关的行为要到 HTTPS 预发布环境再验证。

## 用法

前提：已经用 `./setup.sh` 搭好本地环境，并且 `.env` 中 `MOODLE_WWWROOT=http://localhost`，`MOODLE_PORT` 为 80。

```bash
scripts/lti-dev.sh up
```

```bash
scripts/lti-dev.sh seed
```

`up` 会重建 `cra-moodle` 以开放 8080 端口（数据卷保留）。首次启动时会安装 Platform，大约需要 3–5 分钟。

`seed` 可以重复执行，会完成以下工作：

- **Platform**：创建课程 `PROG101`，教师 `t.tanaka`（学号 `T0001`），学生 `s.suzuki`（学号 `S2026001`）。
- **Tool**：
  - 启用 `auth_lti` 和 `enrol_lti`。
  - 创建教师 `ltidev_toolteacher`，并加入 `test` 课程。
  - 把 `test` 课程和其中第一个测验发布为 LTI Advantage 资源。
- **课程级工具注册**（与生产相同的三步，规格 §8.2）：
  1. Tool：创建注册草稿 `CodeRunner Agent (PROG101)`（相当于 `scripts/lti-course-tool.sh prepare`）。
  2. Platform：以教师 `t.tanaka` 的身份在 `PROG101` 中添加课程级工具，各项按教师填写清单设置（LTI 1.3、RSA 公钥、新窗口、Deep Linking、共享姓名和邮箱“常に”、成绩同步）。
  3. Tool：用该工具的 client ID 和 typeid 执行 `scripts/lti-course-tool.sh complete`，并检查能否取得 Platform 公钥。

  重复执行时更新同一个课程级工具，client ID 不变。最后打印在 `PROG101` 中添加活动的直接链接。

可以用 `--course=<shortname> --cmid=<id>` 指定其他课程或测验。

所有测试账号的密码都是随机生成的，保存在 `.lti-dev/credentials.env`（已加入 gitignore）。Platform 管理员账号是 `admin`。

其他命令：

```bash
scripts/lti-dev.sh status
```

```bash
scripts/lti-dev.sh down
```

```bash
scripts/lti-dev.sh purge
```

`status` 显示容器状态，以及 Tool 端的注册和发布资源（`scripts/lti-course-tool.sh list`）。`down` 停掉 Platform，并把 `cra-moodle` 恢复为只用 `docker-compose.yml` 时的配置。`purge` 还会删除 Platform 的数据库、数据卷和 `config.php`。Tool 端的改动（启用的插件、发布资源、注册、LTI 账号）不会被清除；下次 `seed` 会在新的 Platform 上重新添加课程级工具，并把注册更新为新的 client ID。

**注意**：只要 Platform 在运行，就不要单独执行 `docker compose up -d moodle`。这会把 `cra-moodle` 重建成不带 8080 端口的配置，Platform 会失去网络。需要时重新执行 `scripts/lti-dev.sh up` 即可。

## 手动联调步骤

`seed` 已经完成课程级工具注册（规格 §8.2），接下来按规格 §8.4 在浏览器中操作。想手动演练教师自助注册的过程时，用 `ltidev_toolteacher` 登录 http://localhost，在课程 `test` → More → Connect to the university Moodle 中新建连接并选择跳转目标，再用 `t.tanaka` 在 `PROG101` → More → LTI External tools → Add tool 中按页面上的清单填写，保存后把编辑页网址和 client ID 填回页面（规格 §6.6）。命令行的等价做法是 `scripts/lti-course-tool.sh prepare "<名称>"` 和 `complete`。

### 1. 在 Platform 课程中添加活动（Platform 教师，E6）

1. 用 `t.tanaka` 登录，进入 `PROG101`，添加活动，选择课程级工具 `CodeRunner Agent (PROG101)`（或者直接打开 `seed` 最后打印的链接）。
2. 点击 **Select content**。弹窗中的 Tool 页面只提供“Use existing account”：点 Log in，用 `ltidev_toolteacher` 登录，再点 **Link this account** → Continue。
   - 弹窗空白时，检查 Tool 是否设置了 `allowframembedding=1`。容器启动时的 `configure_lti()`（联调环境设置了 `LTI_ENABLED=true`）和 `seed` 都会设置这一项；浏览器控制台出现 `frame-ancestors` 报错时，检查 `LTI_PLATFORM_HOSTS`。
3. 在 “Published content” 中勾选测验的 “Add to course”，点 **Add content**，然后保存活动。

### 2. 学生启动（E1、E2）

1. 用 `s.suzuki` 登录 Platform，打开该活动。
2. 新窗口中应直接进入 Tool 的测验页面，并且已经登录。
3. 在 Tool 中确认：
   - 用户名形如 `enrol_lti_13_<sha1>`。
   - 姓名为 Hanako Suzuki，邮箱正确。
   - 已选入 `test` 课程，角色为 student。
4. 再次启动：Tool 中不新建账号。在 Platform 上修改学生姓名后，**学生需要先重新登录 Platform**，再启动时 Tool 中的姓名才会更新。

查看 Tool 端结果的命令：

```bash
docker exec cra-moodle php -r 'define("CLI_SCRIPT",1); require "/var/www/html/moodle/config.php"; foreach ($DB->get_records_sql("SELECT u.id,u.username,u.auth,u.firstname,u.lastname,u.email,u.idnumber,l.issuer,l.sub FROM {user} u JOIN {auth_lti_linked_login} l ON l.userid=u.id") as $r) echo json_encode($r),"\n";'
```

## 联调结果

结果和发现记录在规格的 [§14 联调记录](../docs/lti-1.3-integration.md#14-联调记录)。

已知的开发环境噪音：`seed` 选课时会输出 `email_to_user(): Invalid address: (From): noreply@localhost`。这是选课欢迎邮件在 localhost 上无法生成发件地址，不影响结果。
