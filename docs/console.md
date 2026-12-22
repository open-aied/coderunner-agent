# CodeRunner 管理台

评测站教师和管理员的起始页。它是一个**导航页**：顶部选课程、看服务状态，下面每个功能一块卡片，卡片上只有一两个数字和通往 Moodle 原有页面的链接。题目、测验、成绩都在 Moodle 自己的页面上查看和编辑。

- 地址：`/local/coderunner_agent/console.php`（可加 `?courseid=<id>` 直接打开某门课）
- 入口：顶部导航栏的 **CodeRunner Portal**（打开时标签下方有蓝色指示条）；课程内 **More → CodeRunner Portal**
- 谁能看到：在某门课中有 `moodle/course:update` 权限的人（Teacher / Manager）、能在某个类别中新建课程的人（Course creator）和站点管理员。其他已登录用户（学生）打开这个地址会被转到 **My courses**，访客会被转到课程列表，所以可以放心把它设为首页（见下文“精简站点”）。导航栏入口是否显示会在会话中缓存 5 分钟，刚被加为教师的人最多等 5 分钟就会看到

评测站页面有英文、日文和简体中文三种语言（右上角用户菜单 → **Language**，或个人资料中的首选语言），下文给出英文界面上的名称。语言包由容器启动时安装，见 `.env.example` 中的 `MOODLE_LANGS`。

## 1. 顶部

| 部分 | 内容 |
|---|---|
| **Course** 下拉框 | 切换课程（记住上次选的课程），课程再多也只占一行 |
| **New course** | 新建课程（有建课权限时） |
| 服务状态 | **Jobe**（判题服务器，鼠标悬停显示地址和支持的语言）、**Agent API**、**University Moodle (LTI)** 是否正常。页面打开后再异步检查，服务慢也不会拖慢页面 |

## 2. 课程卡片

| 卡片 | 显示 | 链接 |
|---|---|---|
| **Course** | 学生数 | Open course、Participants（含手动加学生）、Settings |
| **Questions** | 课程题库中的 CodeRunner 题数（不含原型题） | Question bank、New CodeRunner question（直接打开 CodeRunner 题目表单）、Import |
| **Quizzes** | 测验数、正在开放的测验数、已交卷次数（不含教师预览） | All quizzes（各测验和成绩报告）、Add a quiz |
| **Grades** | — | Gradebook（成绩簿）、Export grades（导出 Excel/CSV 等） |
| **AI learning assistant** | 开/关、本课程向 Agent 提问的次数 | Agent Dashboard；**Turn off / Turn on for this course** |
| **Connect to the university Moodle** | 已连接数、未完成的连接 | Manage connections，步骤见 [lti-teacher-guide-zh.md](lti-teacher-guide-zh.md) |

**Turn off / Turn on for this course** 在这门课中隐藏或显示 CodeRunner 题目旁的 Agent 面板。关闭后，这门课的测验和题目预览中都不再显示面板，评测站也会拒绝这门课测验中的 Agent 提问；已有的记录和统计不受影响。默认开启。

没有权限的卡片和链接不显示（例如没有成绩权限就没有 Grades 卡片；站点未开启 LTI 就没有大学 Moodle 卡片）。

## 3. 站点工具（仅管理员）

| 卡片 | 链接 |
|---|---|
| **CodeRunner and Jobe** | CodeRunner and Jobe settings、Test all CodeRunner questions（批量测试所有题目）、Site question bank（站点级共享题库） |
| **AI learning assistant** | Agent Dashboard (all courses)、Agent Settings |
| **Users and courses** | 用户列表、批量上传用户、课程和类别管理 |
| **Connect to the university Moodle** | 全站的 LTI 连接 |
| **CodeRunner site profile** | 是否已应用；**View and change** 打开精简站点页面（见下文） |
| **Site administration** | Notifications（插件升级等）、站点管理 |

### 精简站点（CodeRunner site profile）

评测站只用 Moodle 的一小部分功能。精简站点页面（管理台的 **CodeRunner site profile → View and change**，或 Site administration → Plugins → Local plugins → CodeRunner site profile，`/local/coderunner_agent/site_profile.php`）列出它改动的每一项，**Apply the profile** 一键隐藏不相关的部分。不卸载插件，不删除任何数据。

| 类别 | 内容 |
|---|---|
| 隐藏的活动类型 | Book、Choice、Database、Feedback、Glossary、H5P、IMS content package、Lesson、SCORM、Wiki、Workshop（保留 Quiz、Assignment、Page、URL、File、Folder、Text and media area、Forum、External tool）。这些类型已有的活动也一并隐藏，撤销时每个活动恢复原来的可见状态（包括隐藏章节中的活动） |
| 隐藏的区块 | 博客、徽章、评论、标签、在线用户、私人文件、最近活动、学习计划、全站搜索、Flickr 等社交类区块 |
| 关闭的题型（不能再新建，已有题目照常使用） | Calculated 系列、拖放系列、Select missing words、Matching、Cloze、Ordering、Random short-answer matching（保留 CodeRunner、Multiple choice、True/False、Short answer、Numerical、Essay、Description） |
| 站点设置 | 关闭 Blogs、Badges、Notes、Analytics、Course requests、Custom reports、Competencies、Dashboard；首页设为本管理台（学生会转到 My courses） |

- **What the profile changes** 列出每一项：● 已按精简方案设置，○ 尚未设置（或已被手动改回）
- 应用后有人手动改回了某些项，会提示数量，可以 **Apply again**
- **Undo the profile** 把精简方案改过的每一项恢复成应用前的值。应用后又被手动改过的项保持不动，页面会提示有几项没有恢复；应用前本来就符合方案的项，精简方案没有改，撤销时也不会动

也可以在命令行操作：

```bash
docker exec -u www-data cra-moodle php /var/www/html/moodle/local/coderunner_agent/cli/site_profile.php --status
docker exec -u www-data cra-moodle php /var/www/html/moodle/local/coderunner_agent/cli/site_profile.php --apply
docker exec -u www-data cra-moodle php /var/www/html/moodle/local/coderunner_agent/cli/site_profile.php --revert
```

新部署时在 `.env` 中设置 `CRA_SITE_PROFILE=coderunner`，容器第一次启动时自动应用。只应用一次：之后管理员的修改或撤销在重启后保留。

不想应用整个精简方案时，也可以只把管理台设为首页：Site administration → Appearance → Navigation → **Start page for users** 选 **CodeRunner Portal**。

注意：首页设为某个页面（URL）时，Moodle 会把所有人（包括访客）从站点首页转走，站点首页（Site home）就看不到了；首页设置仍可在 Site administration → Appearance → Navigation 中修改。评测站一般不需要站点首页，如果需要，把 **Start page for users** 改回 **Home** 即可。

## 4. 实现说明

| 文件（`plugins/local_coderunner_agent/`） | 作用 |
|---|---|
| `console.php`、`templates/console.mustache`、`templates/console_tile.mustache`、`amd/src/console.js` | 页面、卡片模板、课程切换和异步状态 |
| `console_status.php` | Jobe / Agent API / LTI 状态（JSON） |
| `classes/console/repository.php` | 课程列表和卡片上的计数 |
| `classes/console/service_status.php` | 服务检查 |
| `classes/course_settings.php` | 每门课的 Agent 开关（插件配置 `agentoff_<courseid>`），学生面板（`coderunner-patch/agent_panel.php`）和 `api.php` 都检查它 |
| `classes/site_profile.php`、`site_profile.php`、`cli/site_profile.php` | 精简站点：改动前先记下将要改动的值和相关活动的可见状态（插件配置 `siteprofile_backup`），撤销时恢复 |
| `classes/hook_callbacks.php`、`db/hooks.php` | 顶部导航入口；把管理台加入“首页”选项 |
