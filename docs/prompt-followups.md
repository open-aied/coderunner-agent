# Prompt 相关的后续方案与工作记录

> 本文记录尚未实施的方案、讨论结论和相关工作备注。已提交的 prompt 结构变更见 [prompt-changes.md](prompt-changes.md)。

## 1. 缓存策略（讨论中，未实施）

### 问题
是否应该让多名学生共用缓存？所有学生的请求开头相同，但对话进行几轮后，各自的历史肯定不同。共用的开头会不会反而降低整体命中率？

### 缓存机制要点
- 缓存按**前缀**匹配。学生 A 第 N 轮的请求是 `[instructions][A 的历史][本轮输入]`：开头部分可以和其他学生共用，历史部分只能命中 A 自己上一轮留下的缓存。两者是叠加关系，不冲突。
- 真正会降低命中率的是**路由和溢出**：缓存存在单台机器上，请求按前缀哈希和 `prompt_cache_key` 分配到机器。官方建议每个 key 的总流量控制在约 15 次/分钟；超过后请求可能被分到其他机器，那台机器上没有该学生的历史缓存。如果全班的开头完全相同又不设 key，上课高峰时就会出现这种情况。
- 文档没有提到“单个 API key 能维护多少份缓存”这类上限。15 次/分钟是针对 `prompt_cache_key` 的调优建议，不是硬性上限。
- 保留时间：非零数据保留（ZDR）组织默认 24 小时；扩展保留通常约 30 分钟，最长 24 小时。GPT-5.6 起改为 `prompt_cache_options.ttl`，并且不再需要用 key 优化路由。当前使用的 `gpt-5.4-mini` 仍属于旧机制。
- 即使条件都满足，也不保证每次都命中。
- 参考：[Prompt caching 指南](https://developers.openai.com/api/docs/guides/prompt-caching)、[Prompt Caching 201](https://developers.openai.com/cookbook/examples/prompt_caching_201)、[社区报告：偶发 cached_tokens=0](https://community.openai.com/t/prompt-caching-returns-cached-tokens-0-intermittently-same-static-prefix-same-prompt-cache-key/1386029)

### 与当前实现的关系
- 当前 instructions 约 800 token，第 1 轮总长不到 1,024，**第 1、2 轮无法命中缓存**，从第 3 轮起命中自己的历史。
- 所以**平均对话轮数**决定了优化方向：
  - 平均 ≤2 轮：只有让共用开头超过 1,024 token 才有收益，而且请求要能落到已有缓存的机器上。
  - 平均 ≥4 轮：开销主要在历史，重点是让同一个学生的请求稳定落到同一台机器。

### 候选方案
| 方案 | 做法 | 优点 | 缺点 |
|---|---|---|---|
| A. 按会话设 key | `prompt_cache_key = session_key`（学生 + 题目 + 语言） | 每个 key 流量极低，同一对话的历史命中最稳定 | 跨学生共享开头只能随机发生 |
| B. 按题目分片 | `prompt_cache_key = f"{question_id}:{hash(user_id) % N}"` | 同一道题的学生分组共享开头，同时控制每个 key 的流量 | 只有开头足够长时才有意义；N 需要按班级规模调整 |
| C. 加长共用开头 | 加入对质量有帮助的内容（如 few-shot 示例），使 instructions 超过 1,024 token | 第 1 轮也可缓存 | 不应为凑长度而加入无关内容 |

### 决策前需要的数据
- 每个会话的轮数（平均值、分位数）
- 相邻两轮的时间间隔，与缓存保留时间比较
- 上课高峰时的每分钟请求数
- 每次请求的 `input_tokens` / `cached_tokens`：**目前 `interactions` 表没有记录**，需要先加进日志

另外要先看成本量级：mini 模型每次约 1,000 输入 token，一个班的总费用本来就低。缓存更明显的价值可能是降低首字延迟。

## 2. 前端

| 项目 | 现状 | 建议 |
|---|---|---|
| 测试结果被压成一行 | `agent_panel.js` 的 `readTestResults()` 用 `replace(/\s+/g, ' ')`，表格的行列结构丢失 | 保留换行，只压缩空格和制表符。需要修改 JS 并重新构建 AMD。**暂不修改**（已确认） |
| 学生无法输入问题 | `custom_question` 写死为 `''` | 如果以后开放，后端的“先判断是否索要代码、再决定是否拒绝”规则会自动生效 |
| 不发送期望输出 | `expected_output` 从不发送 | 目前测试结果里已经包含期望值，暂无必要 |

## 3. Prompt 内容（未实施）

| 项目 | 说明 |
|---|---|
| `<learner_state>` | 提供尝试次数、Check 失败趋势等，让“随进展调整支架”有依据。需要 router 或数据库提供数据 |
| few-shot 示例 | 可以提高格式稳定性；也可能顺带让 instructions 超过缓存门槛（见方案 C） |
| guardrail 漏检 | `guardrails.py` 只检测 ```` ``` ```` 代码块，缩进代码和行内代码检测不到；改写时没有带上回复格式要求 |
| 用文字说出正确条件 | **已确认允许**（规则 1），不改 |

## 4. 设计记录

- **放弃“把全部阶段和策略放入 instructions”。** 重构过程中曾这样做（约 7,800 字符），目的是让 instructions 固定、可跨学生缓存。但每次请求实际只用到 1 个阶段和 1 个策略，其余 3 个阶段和 12 个策略都是无关内容。最终改为 instructions 只放通用规则，当前的阶段和策略放进每轮的 `<turn_context>`。代价是第 1 轮无法缓存（见第 1 节）。
- **拒绝规则按条件加入。** 规则只在学生输入了问题时才加入。放在 input 末尾后，规则变得更显眼，曾导致概念性问题被误拒（1/2）；改成“先判断问题类型，再决定是否拒绝”后为 0/9。

## 5. 其它工作备注

- **部署环境的 `.env`**：需要手动把 `OPENAI_REASONING_EFFORT` 改成 `low`（`.env` 不进 git；本地已改）。
- **真实模型评测脚本**：脚本放在会话的临时目录，没有入库。如果需要复现，应把脚本整理后放进仓库（例如 `agent/scripts/`）。
- **分支**：prompt 重构在 `prompt-restructure` 分支（提交 `e5b12c7`）。`cursor/localhost-agent-url` 分支上另有一个尚未推送的提交 `5fe6116`（把学生端 agent URL 指向 localhost），与本次重构无关。
