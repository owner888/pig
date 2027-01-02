# pig — PHP AI Agent (智能体)

[English](README.md) · **简体中文** · **官方网站与文档：** [pigagent.dev](https://pigagent.dev)

[pi](https://github.com/earendil-works/pi) 的完整高性能纯 PHP 移植版。相同架构、相同目录结构，专为 PHP >= 8.3 设计。SQL 存储使用独立的 `omniphp/query-builder` 包，无需引入整个 OmniPHP 框架。

> **当前状态：100% 生产就绪。** `pig` 拥有 sub-500ms（毫秒级）超快首帧启动速度，支持流式对话、实时工具调用回显、代码修改可视化 Diff、按 Escape 实时中断、生成期间打字追问队列，且完全双向兼容上游 `pi` 的会话文件（`.jsonl`）、登录凭据（`auth.json`）、自定义模型（`models.json`）、项目授权信任（`trust.json`）与全局设置（`settings.json`）。

---

## 核心特性

- **纯 PHP 实现**：使用 `ext-json`、`ext-mbstring`、`ext-openssl`、`ext-pcntl`、`ext-pcre` 与 PDO。SQL 存储另需对应的 PDO 驱动。
- **毫秒级秒开（`pig -c` < 500ms）**：基于 O(1) 会话树回溯优化与轻量级 mtime 首行探测，即使加载包含数万行历史对话的 70MB+ 超大历史会话也仅需不到 0.5 秒。
- **三种交互体验**：
  - **终端 TUI 交互模式**：基于差异化增量渲染的高性能 ANSI 终端界面，支持动态动画、可视化 Diff、快捷键自定义与原生输入法（IME）光标防跳。
  - **持久化 Web UI 界面与 PTY 工作台（`pig web start -d` / `/web`）**：常驻后台守护进程，单物理长连接多 Tab 并行会话、内置 xterm.js 原生 PTY 终端抽屉、SSH 远程节点工作台与 SFTP 文件浏览器。
  - **CLI 命令行与自动化集成**：单次快速回答模式（`-p`）、JSON 事件行流式模式（`--mode json`）、长生命周期标准双向通信管道（`--mode rpc`）与 MCP server 模式（`--mode mcp`，让别的 agent 把 pig 当工具调用）。
- **完善的纯 PHP 内置扩展生态**：
  - `pig-codemode`：PHP 原生沙盒批量执行代码模式（`open_basedir`、`disable_functions`），成倍降低长上下文消耗。
  - 扩展可通过 `$ctx->toolExecutionRenderer()` 在终端和 Web/RPC 实时展示外部工具事件（可通过 `persist: true` 保存仅用于展示的历史），或通过 `createToolExecutionComponent()` 复用原生终端卡片，无需重复执行工具。
  - `pig-mcp`：原生 Model Context Protocol 客户端，支持标准 stdio 与可流式 HTTP MCP 服务，支持 OAuth 登录——服务端支持时用 pig 的 Client ID Metadata Document，否则动态注册客户端（`mcp.json` 里的 `oauth.clientRegistration`、`oauth.clientName`）。
- **工业级故障隔离与日志**：借鉴 Workerman 设计的结构化边界故障隔离（Fault Isolation），底层 Socket/SSL 瞬态断连自动重试，以及统一的五级彩色日志工具（`Pig\Logger`）。

---

## 安装与快速上手

### 快速一键安装（推荐）

```bash
curl -fsSL https://pigagent.dev/install.sh | sh
```

该安装脚本会自动检测您的 PHP 版本（>= 8.3）与必需扩展（macOS 下缺少 PHP 且检测到 Homebrew 时提示一键代安装）；若系统未安装 Composer 将通过官方程序（纯 PHP 方案）自动自举安装；随后通过 Composer 全局安装 `pigagent/pig`，并自动帮您将 Composer 全局 bin 路径加入 `PATH` 环境变量。

### Composer 全局安装

```bash
composer global require pigagent/pig
echo "export PATH=\"$(composer global config bin-dir --absolute):\$PATH\"" >> ~/.zshrc
exec $SHELL
```

### 源码克隆安装

```bash
git clone https://github.com/owner888/pig.git && cd pig
composer install
./bin/pig
```

### 一键升级更新

```bash
pig update               # 只更新 pig 本体（包会被跳过，并会提示）
pig update --extensions  # 更新已安装的包，以及内置扩展的副本
pig update --all         # 更新 pig 和全部包
pig update <source>      # 只更新一个包
pig update --models      # 刷新并重新对齐模型目录
```

用别的工具（mise、Nix…）装的 pig，可以用你自己的命令更新：`PIG_SELF_UPDATE_COMMAND`，或 `~/.pig/agent/settings.json`
里 argv 形式的 `selfUpdateCommand`，比如 `["mise", "use", "-g", "composer:{packageName}@{version}"]`。
会填入 `{packageName}`、`{version}`（最新版本）和 `{installSpec}`（`{packageName}:{version}`）。

**升级到 2.0.68：** 对齐上游的扩展 API 存在不兼容变更。请使用 `pig update --all` 同时更新核心和已安装的包。自定义扩展需参照 [CHANGELOG.md](CHANGELOG.md) 和[扩展文档](https://pigagent.dev/docs/latest/extensions)中的签名及行为迁移说明。迁移 Antigravity 旧账号前须停止其他会话及旧扩展，再显式执行 `/antigravity.accounts migrate`，通过 `/accounts` 统一管理。pig-agy 的新模型缓存及独立思考选择器需要匹配的核心与扩展版本。

### 包管理

扩展、技能、提示模板、主题可以打成一个**包**一起分发——和 pi 一样，可以是 Composer 包、git 仓库或本地目录，Composer 对应 pi 的 npm：

```bash
pig install composer:user/pig-tools              # composer require 到 ~/.pig/agent/composer
pig install composer:user/pig-tools@^1.2         # 版本约束；写确切版本（@1.2.3）就是钉住
pig install git:github.com/user/pig-tools        # 克隆到 ~/.pig/agent/git/github.com/user/pig-tools
pig install git:github.com/user/pig-tools@v1     # 钉住：update 只对齐到 v1，不会往前走
pig install https://github.com/user/pig-tools    # URL 按 git 处理
pig install ./my-tools                           # 原地加载，不拷贝
pig install git:github.com/user/pig-tools -l     # 写进项目的 .pig/settings.json（需要先信任项目）
pig list                                         # 两个作用域各配置了什么、装在哪
pig remove git:github.com/user/pig-tools
pig config                                       # 逐个开关包里的资源（Tab 切到项目覆盖）
pig -e git:github.com/user/pig-tools             # 只在这一次运行里试用一个包，不写 settings
```

一个包就是一个目录，里面有 `extensions/`（`.php` 文件，或带 `index.php` 的文件夹）、`skills/`、`prompts/`、`themes/` 中的任意几个；或者在 `composer.json` 里显式声明：

```json
{
  "name": "user/pig-tools",
  "keywords": ["pig-package"],
  "extra": {
    "pig": {
      "extensions": ["./src/Extension.php", "src/more/*.php", "!src/more/legacy.php"],
      "skills": ["./resources/skills"],
      "prompts": ["./prompts/*.md"],
      "themes": ["./themes/*.json"]
    }
  }
}
```

#### 上架一个包

[pigagent.dev/packages](https://pigagent.dev/packages) 对应 pi 的 npm 关键字 `pi-package`，只是换成 git：
所有打了 GitHub topic `pig-package` 的仓库都会被收录，不用登记，没有审核。

1. 把包放进一个独立的 GitHub 仓库——上面的约定目录，或带 `extra.pig` 的 `composer.json`。需要第三方库的包自己把 `vendor/` 提交进去。
2. 确认能装：`pig install git:github.com/user/repo`，再 `pig list` 看资源有没有被识别。
3. 在仓库页面（About → Topics）加上 topic `pig-package`。列表每小时刷新；卡片上的描述、star、最后推送时间都来自 GitHub，所以仓库 description 就是卡片文案。
4. 也可以再提交到 [Packagist](https://packagist.org)，这样就能用 `pig install composer:user/repo` 安装并带版本约束——相当于 pi 的 `npm publish`。这样发布的包把依赖写在 `require` 里，不提交 `vendor/`。

`composer.json` 里可选的 `extra.pig.image` / `extra.pig.video`（仓库内路径或 `https://` 地址）给卡片加预览，pig 本体忽略它们。`extra.pig.changelogPath`（默认 `CHANGELOG.md`，`""` 表示不显示）会在包版本变化后 pig 第一次启动时显示在 "Extension Updates" 下。去掉 topic 就下架。只收录 GitHub——别的 git 托管上的包能装，但市场里搜不到。

包还可以带自己的命令：`extra.pig.cli` 把命令名映射到包里的一个 PHP 文件，文件返回
`fn (array $args, Pig\CodingAgent\Cli\CliContext $cli): int`，`pig <name> …` 就运行它——`pig vless start -d`
就是 `pig-vless` 的。`$cli->daemon()` 给它一份 `~/.pig/agent/` 下的 pid 文件和日志，和 `pig web start -d` 一样。
pig 自己的子命令优先，项目里的包只在项目已被信任时才算。

settings 里的条目可以收窄要加载的内容，语法与 pi 相同——省略某类=全部加载，`[]`=一个不要，`!glob` 排除，`+path` / `-path` 精确增减一个文件：

```json
{ "packages": [{ "source": "git:github.com/user/pig-tools", "extensions": ["!extensions/legacy.php"], "skills": [] }] }
```

`composer:` 包用 Composer 安装（需要在 PATH 上），每个作用域共用一个 Composer 项目——`~/.pig/agent/composer`，加 `-l` 时是 `.pig/composer`。这个项目的 `composer.json` 用 `replace` 声明替代 `pigagent/pig`，所以依赖 pig 的包拿到的是正在运行的 pig，而不会再装一份；同时禁用 Composer 插件。包的依赖来自这个项目的 `vendor/`；两个包要求同一个库的不兼容版本时，Composer 在安装时就会拒绝。`pig update` 会重新 require 没钉住的包——有约束就在约束内更新，没有约束就更新到最新版。

pig 不会在 git 包和本地包里跑任何包管理器：需要第三方库的这类包自带 `vendor/`（有 `vendor/autoload.php` pig 会 require），`Pig\*` 由宿主提供——这类包里不要 `require` `pigagent/pig`。包只支持 PHP；`npm:` 来源会被按名拒绝。

---

## 使用指南

### 1. 终端交互模式（默认）

在项目所在目录中直接启动 `pig`：

```bash
pig
```

- **配置 API Key**：启动时通过环境变量传入 `ANTHROPIC_API_KEY=sk-... pig`（`ANTHROPIC_AUTH_TOKEN` 以 Bearer 令牌发送），或用 `--api-key <key>` 配合 `--model` 为当前运行单独设置而不写入磁盘。
- **Google Vertex AI 与 Amazon Bedrock**：与 pi 一致，云平台自己的凭据在场时无需 Key。Vertex 读 `GOOGLE_CLOUD_API_KEY`，或 Application Default Credentials（`gcloud auth application-default login`、`GOOGLE_APPLICATION_CREDENTIALS` 指向的服务账号文件、或元数据服务器），并需 `GOOGLE_CLOUD_PROJECT` 与 `GOOGLE_CLOUD_LOCATION`。Bedrock 读 `AWS_BEARER_TOKEN_BEDROCK`，或 AWS SDK 的凭据链——`AWS_ACCESS_KEY_ID`/`AWS_SECRET_ACCESS_KEY`、`AWS_PROFILE` 与 `~/.aws`（assume role、`credential_process`、SSO）、web identity、ECS/EKS 与 EC2 角色——区域取 `AWS_REGION` 或 profile。选模型写作 `google-vertex/gemini-2.5-pro` 或 `amazon-bedrock/us.anthropic.claude-sonnet-4-5-20250929-v1:0`。
- **Azure OpenAI**：与 pi 一致。Azure 读 `AZURE_OPENAI_API_KEY`，端点取 `AZURE_OPENAI_BASE_URL` 或 `AZURE_OPENAI_RESOURCE_NAME`（`https://<name>.openai.azure.com/openai/v1`），API 版本取 `AZURE_OPENAI_API_VERSION`（默认 `v1`），部署名与模型不同时写在 `AZURE_OPENAI_DEPLOYMENT_NAME_MAP`（`gpt-5.4=prod,o3=reasoning`）；选模型写作 `azure/gpt-5.4`。pi 的 Radius 网关没有移植：pig 不使用 pi 的任何服务。
- **pi 在这些 API 上内置的其余 provider**：各读 pi 的 Key 变量，选模型写作 `<provider>/<id>`（裸 id 指模型厂商自己的 provider）。DeepSeek `DEEPSEEK_API_KEY`、OpenRouter `OPENROUTER_API_KEY`（`openrouter/moonshotai/kimi-k2.6`；有 key 时只列出这个 key 能用的模型，以及它的上下文长度和价格）、Vercel AI Gateway `AI_GATEWAY_API_KEY`、Together `TOGETHER_API_KEY`、Fireworks `FIREWORKS_API_KEY`、Baseten `BASETEN_API_KEY`、Hugging Face `HF_TOKEN`、NVIDIA `NVIDIA_API_KEY`、MiniMax `MINIMAX_API_KEY` / `MINIMAX_CN_API_KEY`（`minimax-cn`）、Moonshot `MOONSHOT_API_KEY`（`moonshotai` 默认使用 `kimi-k3.1-pro`，`moonshotai-cn` 默认使用 `kimi-k2.7-code`）、Kimi For Coding `KIMI_API_KEY`（`kimi-coding`）、Meta `META_API_KEY`、OpenCode Zen 与 Go `OPENCODE_API_KEY`（`opencode`、`opencode-go`）、小米 MiMo `XIAOMI_API_KEY` 及其 Token Plan `XIAOMI_TOKEN_PLAN_CN_API_KEY` / `_AMS_` / `_SGP_`（`xiaomi-token-plan-cn` …）、通义 Token Plan `QWEN_TOKEN_PLAN_TEAM_API_KEY`（`qwen-token-plan`）、`QWEN_TOKEN_PLAN_TEAM_CN_API_KEY`（`qwen-token-plan-cn`）、`QWEN_TOKEN_PLAN_INDIVIDUAL_API_KEY`（`qwen-token-plan-individual`）与 `QWEN_TOKEN_PLAN_INDIVIDUAL_CN_API_KEY`（`qwen-token-plan-individual-cn`），未设置时各自回退到旧的 `QWEN_TOKEN_PLAN_API_KEY` / `QWEN_TOKEN_PLAN_CN_API_KEY`、智谱国内编程套餐 `ZAI_CODING_CN_API_KEY`（`zai-coding-cn`）、Ant Ling `ANT_LING_API_KEY`。OpenRouter、Kimi、Meta、xAI 的登录没有移植，Key 可用。xAI 的模型（`XAI_API_KEY`）与 pi 一致走它的 Responses API。
- **Cloudflare Workers AI 与 AI Gateway**：`CLOUDFLARE_API_KEY` 加 `CLOUDFLARE_ACCOUNT_ID`，网关还要 `CLOUDFLARE_GATEWAY_ID`（pi 保存这两个 ID 的登录没有移植）；选模型写作 `cloudflare-workers-ai/@cf/openai/gpt-oss-120b` 或 `cloudflare-ai-gateway/claude-sonnet-4-6`。
- **分类器与图片模型**（`Pig\Ai\Models::classify()`、`Models::generateImages()`，供基于 `pig/ai` 写的代码调用）：TypeSafe 的 System One `TYPESAFE_API_KEY`（`typesafe/jev-latest`，以及 OpenRouter、Vercel AI Gateway、OpenCode Zen、Workers AI 上的 Jev 与 decision 模型），llama.cpp `llama-server` 上按下一 token 概率读答案的对话模型（`llama-cpp-classify`），以及 OpenRouter 的图片模型。它们不是对话模型，`/model` 不列出。
- **订阅账号直接登录**：在对话中输入 `/login`，支持免配置 Key 直接登录 Claude Pro/Max、GitHub Copilot、用 Sign in with ChatGPT 登录 ChatGPT 套餐（用于 `openai` 模型，OpenAI 会为 pig 注册一个专属客户端）、用旧方式登录 ChatGPT Plus/Pro（用于 `openai-codex` 模型，如 `openai-codex/gpt-6.1-sol`——浏览器回调到 `localhost:1455`，或在无浏览器的机器上用设备码）、Kimi Code（用于 `kimi-coding` 模型，设备码登录）、Google AI Ultra plan（用于 `google-ai-ultra` 模型，需要在 `PIG_GOOGLE_AI_ULTRA_CLIENT_ID` 和 `PIG_GOOGLE_AI_ULTRA_CLIENT_SECRET` 中提供获 Google 批准的客户端：pig 自己还没有获批的客户端）或（安装 `pig-antigravity` 包之后）Google Antigravity。Claude 登录与 pi 1.0 一致提供两种方式：浏览器回调到 `localhost:53692`（默认），或在无浏览器的机器上从 Anthropic 页面复制代码粘贴。凭据自动安全持久化于 `~/.pig/agent/auth.json`（或与 `~/.pi/agent/auth.json` 互通共享）。
- **恢复与续接历史会话**：
  - `pig -c` / `pig --continue`：毫秒级秒开接上当前目录下最新修改的历史会话。
  - `pig -r` / `pig --resume`：唤出历史会话选择器——支持模糊词、`"短语"` 或 `re:<正则>` 搜索；Tab 在本目录与全部项目之间切换，`Ctrl+S` 循环切换树状 / 最近 / 模糊排序，`Ctrl+N` 只看已命名会话，`Ctrl+D` 删除。已安装的扩展也可清理与该本地会话明确关联的资源，例如 Antigravity 会话。
  - 已安装扩展可通过 `registerSessionDeletionHandler()` 注册关联会话清理：用户完成原有删除确认后，先清理确切归属所选本地会话的外部对话，再删除 JSONL；失败时保留本地会话。外部删除可能是永久性的，即使 JSONL 进入废纸篓。
  - `pig --session <id|path>`：按会话 ID 前缀或文件路径打开会话；只在别的项目里找到的 ID 会询问是否分叉到当前项目。恢复的会话在它自己的工作目录里继续。
  - `pig --fork <id|path>` 把一个会话复制成当前项目的新会话；`pig --session-id <id>` 打开或新建该 ID 的会话；`pig --no-session` 运行但不保存对话。
  - `/discard` 是事后决定不保存：确认后退出，并把这次会话的文件移到废纸篓，适合问完不想留在 `/resume` 里的小问题。
  - `pig --incognito` 是隐身会话，类似 Chrome 的隐身窗口：不写会话文件、日志和崩溃记录，较长的工具输出在会话结束时删除；`/incognito` 把当前会话中途转为隐身（已写的文件移到废纸篓），Web UI 的「新建自定义会话」选「隐身会话」即可开一个，同一个弹窗还能选新会话启用哪些内置工具和扩展。底栏和输入框边框会标出来。请求仍会发给模型服务商。已选择外部 Agent 的会话不能原地转换，应新建隐私会话。扩展可以用 `$pig->isIncognito()` 判断，生成的文件存到 `$pig->artifactsDirectory()`。
- **模型选择与动态切换**：
  - `pig --model sonnet`、`pig --model google/gemini-3.8-flash`，或 `pig --provider openai --model gpt-5.5`
  - `pig --model sonnet:high`（同时设置模型与思考强度）
  - 按 `Ctrl+L` 呼出模型选择菜单；按 `Ctrl+P` / `Shift+Ctrl+P` 快捷切换上一/下一模型。
  - 已安装扩展可在 `/model` 中提供外部 Agent 选项，不伪造模型 Provider；激活的 Agent 使用原有底栏模型行，支持时通过独立的 `/thinking` 或 Web 思考下拉框选择其会话实际公布的档位。
  - `pig --list-models [query]`：查看当前已配置密钥的所有可用模型、上下文上限与定价。
- **生成期间实时交互与输入快捷键**：
  - **长按 `⌘`（Command）键 ~0.85s**：如同 **Blink Shell / iPadOS** 般在屏幕中央弹出快捷键速查面板（HUD），松开即自动消失，支持 TUI 终端与 Web 界面。
  - 按 **Shift+Enter**：输入框内**换行**（多行自由编写 Prompt 或粘贴代码块，绝不误发）。
  - 手机 / 平板的**屏幕键盘**（Web UI）没有 Shift：**Enter** 为换行，点 **➔** 按钮发送；接上实体键盘时，Enter 仍按下面的方式发送。如果切换 App 后 iPad 主屏幕版无法使用实体键盘输入，可改用 Safari 打开 pig。
  - 空闲时按 **回车（Enter）** 或 **Command+Enter**（`⌘+Enter` / `Ctrl+Enter`）：发送消息（Submit）。
  - 模型生成期间按 **Command+Enter**（或 **Ctrl+Enter**）：**排队追问（Follow-up）**（加入后续队列，等本轮完全结束后再自动处理）。
  - 模型生成期间按 **回车（Enter）**：**抢占转向（Steer）**（当前工具执行完立刻优先处理你的新指令）。
  - 按 **Alt+Up**：将已排队的待发送内容全部撤回编辑输入框。
  - 按 **Escape**：立即终止当前生成轮次或取消重试等待。
  - 按 **Ctrl+G**：将输入框内容调起外部编辑器（支持在 `settings.json` 中配置 `"externalEditor": "vim"`，支持 `$VISUAL` 或 `$EDITOR`，未配置时自动回退至系统可用编辑器）进行长文本编辑，保存即自动带回。
  - 编辑器具备上游的编辑键——撤销、可 yank / yank-pop 的 kill ring、向前删词、跳到指定字符——所有按键（包括编辑键）都可以在 `~/.pig/agent/keybindings.json` 里按 pi 的 action id 重新绑定。
- **常用会话控制命令**：
  - `/name <新标题>`：查看或修改当前会话标题（终端底部与 Web 界面即时联动更新）。
  - `/label <标签名>`：为当前会话树节点打上书签标记。
  - `/tree`：将整场会话各分支以树状图可视化展示，可随时回跳到任意历史分支。
  - `/fork`：选一条你发过的消息，把会话截至该消息之前的部分物理分叉成一个独立的新会话文件，并把该消息放回输入框改写重问；`/clone` 把当前会话原样复制成一个新会话文件继续。新文件的头部以 `parentSession` 记录来源文件。
  - `/compact`：手动触发会话上下文智能压缩摘要。
  - `/continue`：接着跑一次因 pig 停掉（崩溃、被杀、机器休眠）而中断的运行。打开一个中途停掉的会话时，会话下方会提示这一点，你不说就什么都不执行；停在中途的工具调用只有只读工具会重跑，其他的连同已经输出的内容告诉模型「被中断」。Web 界面显示同样的提示和一个「继续」按钮。
  - `/export [file.html|file.jsonl]`：将当前会话导出为离线单文件 HTML（自带语法高亮与折叠），或把当前分支导出为会话文件。
  - `/import <file.jsonl>`：把会话文件复制进当前项目并恢复它。`/share`：分享 HTML 导出。先列出其中看起来像密钥或令牌的内容，可选打码、照原样或取消。默认存到 pigagent.dev，保留 30、7 或 1 天，在本机加密，密钥只在链接里（`https://pigagent.dev/s/<id>#<key>`），服务器读不到内容；`/unshare` 可在到期前删除自己的分享。`sessionShareDestination: "gist"`（`/settings` 里也有这一项）改为上传 GitHub 私密 gist（需要 `gh`）。
  - `/scoped-models`：选择 `Ctrl+P` 循环的模型范围，并可保存为 `enabledModels`。
  - `/reload`：不重启进程，热重载所有扩展、Skills、提示模板、主题、快捷键、工具与项目上下文文件（`CLAUDE.md` / `AGENTS.md`）。声明了 PHP 类的扩展在重载后仍运行启动时加载的那个版本（PHP 无法卸载类）；文件已改动时重载会明确提示，重启 `pig` 即可生效。
  - `/doctor`：运行全面系统诊断，排查 PHP 扩展、网络端点、权限与外部工具依赖。
  - `/system-prompt`：完整显示发给模型的内容：下一次请求会发出的系统提示词（含技能和上下文文件）、提供给模型的每个工具及其参数，以及技能列表（不在提示词里的会标出来）。Web UI 里以弹窗显示。

### 2. Web UI 界面模式（`pig web`）

`pig` 自带高颜值 Web 聊天界面，对齐 `pi-web`，支持多工作区目录树、多 Tab 并行对话、内联重命名/删除会话以及全双工流式通信：

```bash
# 前台启动（自动启动服务并在系统默认浏览器中打开页面）
pig --mode web
# 或在终端交互模式下随时键入 /web 启动并自动唤起浏览器

# 生产级后台持久守护进程（推荐）
pig web start -d              # 后台常驻启动（默认监听 127.0.0.1:8088，支持 --port / --host）
pig web status                # 查看守护进程运行状态与 PID
pig web restart               # 重启 Web 服务
pig web stop                  # 安全平滑终止 Web 进程
pig web password <name>       # 设置或修改账号的密码（第一个账号是管理员）

# macOS：做成登录服务，电脑重启后自动起来
pig web install               # launchd LaunchAgent（同样支持 --port / --host）
pig web uninstall             # 移除服务
```

`pig web install` 写入 `~/Library/LaunchAgents/dev.pigagent.web.plist` 并加载：登录时由 launchd 启动服务，进程退出会被自动拉起，工作目录是执行 `install` 时所在的目录，并沿用当时 shell 的 `PATH` 和代理设置。shell 里导出的 API 密钥不会写进 plist——请用 `/login` 登录或放在 `auth.json` 里。安装后 `start`、`stop`、`status`、`restart` 都通过 `launchctl` 操作；`stop` 只到下次登录或 `pig web start` 为止，换端口就再执行一次 `pig web install --port N`。

使用浏览器或手机访问 `http://localhost:8088`：
- **登录**：Web UI 能在你的机器上开终端、跑 agent，所以始终要求账号和密码。第一次打开网页时直接创建管理员账号（也可以在服务器上运行 `pig web password <name>` 创建）；之前版本设置过的密码，变成账号 `admin` 的密码。来自其他网站的请求一律拒绝。
- **上下文压缩**：回复完成后，Web 单独显示「回复已完成 · 正在压缩上下文」，重连后也能恢复提示。摘要保留下轮接手所需的信息，不重写整段历史。
- **本地交互式 PTY 终端抽屉**：随时按快捷键 <code>Ctrl+`</code> 或 <code>Cmd+`</code>（或点击顶栏终端图标）呼出集成 `xterm.js` 的全功能多标签页伪终端，原生支持 `vim`、`nvim`、`nano`、`htop`、`tmux` 等全屏按键控制。同一浏览器标签页刷新后可接回仍保留的本地和 SSH 终端。触屏上长按终端输出可选字复制，点 ⎘ 可查看当前屏幕的文字快照或预览粘贴内容。快捷键栏提供 Esc、Tab、Ctrl、Alt 和方向键。本地及 SSH 终端都能全屏显示。
- **SSH 远程节点工作台与 SFTP 文件管理**：点击顶栏 `🖥️ 节点` 管理远程服务器资产，直接用系统 OpenSSH 连接 `~/.ssh/config` 中的别名，手动节点按 SHA-256 指纹验证主机公钥（OpenSSH 8.5+），按节点切换 SSH 终端标签（`ssh -tt`），在线浏览和编辑 SFTP 文件（上限 512 KiB）。别名改指新目标时，请先检查并断开旧连接。**断开** 只会结束当前工作台中所选节点的终端。
- **自动唤起默认浏览器**：在终端 TUI 会话中敲 `/web` 会在端口绑定后自动唤起系统默认浏览器打开界面，无需手动复制 URL。
- **模型选择**：触屏设备上，轻点输入框下方的选择器，底部弹窗会自动定位当前选项。设置和表单也使用同一套底部弹窗。模型和服务商（包括 API Key 设置中的服务商）支持搜索。桌面端仍使用下拉菜单。
- **添加附件**：点 📎 选择照片和视频，或浏览全部文件。触屏设备上可选择「拍照或录像」，在浏览器支持时直接打开相机。
- **文件下载**：在会话里索取文件时，Web 默认提示词会让智能体直接给出服务器上的文件链接，除非你明确要求，否则不上传到外部平台。点击 APK、ZIP 等附件时，直接使用当前浏览器或主屏幕应用的登录状态下载。下载按浏览器的接收速度流式传输，宿主机文件支持拖动播放进度和断点续传。Pig Web 在进程内按 256 KiB 分块读取本地文件，不为每次下载启动 PHP 子进程。文件系统响应慢时可能阻塞 Web 事件循环。上传时的 4 MiB 限制针对单个分片，不限制整个文件的大小。
- **历史会话**：重新打开会话时先显示最近的消息，向上滚动可查看更早的内容。修改关键词会取消上一次搜索。本地 JSONL 搜索会在内存中复用未变更的会话摘要，最后一次搜索后最多保留 60 秒。使用 [SQLite 存储](docs/sessions.md#sqlite-history-search) 时，给短语加英文双引号即可搜索当前标题及用户、助手消息的完整正文。启用记忆后，已保存的本地 SQLite 会话可用 `session_search` 从同一账号、同一目录下的其他会话中读取最多 8 个片段，优先覆盖不同会话和发言方。上下文压缩后，JSONL 和 SQLite 都会按需加载较早的消息正文。默认存储仍是 JSONL。
- **切换应用**：切回 pig Web 时会先检测原连接，在前台等待 3 秒仍无回应才发起新连接。点击工具确认框外部不会关闭弹窗。请选择「是」或「否」，按 Esc 等同于「否」。
- **切回应用**：从其他 App 切回时，pig Web 会复用正常连接。若连接已断开，会立即重连并保留草稿和阅读位置。1.5 秒内恢复不显示断线提示。
- **连接诊断**：重连后先别刷新页面，输入 `/doctor`，在 WebSocket 部分查看当前页面最近 12 条连接和前后台切换记录。
- **斜杠命令**：输入 `/help` 查看 Web 支持的命令。`/reload` 只重载当前会话，无需重启服务。用 `/tree`、`/fork`、`/clone` 或 `/continue` 回到之前的工作，用 `/memory` 管理记忆、`/dream` 让模型整理记忆。`/commit` 会先请你确认，再暂存并提交。
- **排查卡顿**：Web 默认记录耗时达到 100 毫秒的回调。使用 `PIG_STALL_LOG=1 pig web` 启动可将阈值降至 20 毫秒。
- **单长连接多 Tab 并行**：在同一页面内自由切换多个工作区与会话，后台任务互不干扰；新建会话可通过输入框上的 📁 胶囊自由选定任意工作目录（历史项目、路径补全或目录树浏览器）。新会话的欢迎页会列出它加载了什么：上下文文件、技能、提示模板、扩展和当前激活的工具，与终端启动时标题下的列表一致。
- **原生中英文双语一键切换**：支持顶部导航 `[中 / EN]` 即时无刷新切换界面语言，默认自适应浏览器首选语言。
- **翻译消息**（同 Telegram），在语言设置里：每条回答下有「翻译」按钮，把它译成界面语言（「显示原文」换回来）；打开「翻译整个对话」则每条回答一到就翻。已经是「不翻译」语言（默认为界面语言，也可自选）的回答不显示按钮。翻译由当前会话的模型来做，每次多一个请求；你自己发的问题也有按钮；工具输出和思考块不翻。
- **Claude 风格侧边栏**：顶部是新建会话、搜索（`⌘K`）、定时任务；下方是所有项目的会话，按今天 / 昨天 / 日期分组并标出所在目录；「查看全部」和搜索打开同一个面板，可搜标题和内容。鼠标悬停（或手机触屏点击）即可重命名（`✏️`）或删除（`🗑️`）。
- **Web 会话记录**：在工作区搜索自己发过的消息，按来源浏览会话里的图片和视频。点击视频首帧封面即可播放或续播，支持倍速、快进快退 10 秒和切换视频。聊天区和工作区在预览加载完成前显示骨架图。本地缩略图由独立的子进程生成，不占用下载队列。从聊天或图库打开图片，左右滑动或用方向键切换，支持缩放、下载原图和跳转到原消息。
- **Web / TUI 公共 Workspace**：扩展可发布当前会话的文字分区。Web 聊天区域左、右上角的箭头控制两侧栏，拖动 Workspace 分隔线调整宽度。全屏 TUI 支持点击或拖动分隔线，也可用 `F2` / `Alt+W` 折叠展开，宽屏时用 `Alt+Shift+Left` / `Right` 调整宽度。通过 `pig install git:github.com/owner888/pig-todo` 安装可选任务计划扩展，再在会话中执行 `/todo on`。详见[扩展接口](https://pigagent.dev/docs/latest/extensions)及[终端操作](https://pigagent.dev/docs/latest/tui)。
- **定时任务**：点侧边栏的「定时任务」打开列表（可搜索、筛选、排序）。每行同时显示下次运行时间和最近执行状态。点任务名看详情，点「等你回答」「运行中」或「查看结果」进入会话，点「上次失败」查看对应的错误记录。通过「新建任务」→「与 pig 一起创建」（开一个新对话，由 pig 问你做什么、多久一次、什么时间）或「手动设置」：一段提示词，加一个或多个触发方式——每小时、每天、工作日、每周、单次或自定义 cron——再选权限（「自动」会替运行中的确认回答「是」，不停下等批准；「手动」等你确认）、模型，「高级设置」里是工作目录和思考强度。每个任务有自己的会话，任务一保存就出现在侧边栏（带时钟标记），点它打开任务详情页（历史记录、指令、重复频率、权限、「立即运行」和启用开关），每次运行都接着在里面进行，能看到上次运行的结果（到点时你正在这个会话里说话，就跳过这一次）；运行结束后会话旁会出现蓝点，打开后消失；「手动」权限的任务运行中遇到钩子提问会停下等你回答，侧边栏显示提示点。修改权限从下一轮起生效；后续触发即使被跳过，也不会盖住本轮的等待提示。跨时区编辑不会改变周期规则的原时区；单次日期按浏览器本地时间显示。共用配置目录的其他 Web 实例每分钟检查一次调度锁，释放后自动接管。子进程意外退出或卡住时，核对本轮记录后自动换一个子进程续跑一次。任务只在 Web 服务运行时执行——用 `pig web start -d` 常驻——机器休眠期间错过的运行会在醒来后补跑一次，守护进程重启后，只会续跑能在会话中核对到本轮指令的任务；无法核对就记为失败，不重发，也不拿上轮结果顶替（停在中途的工具调用只有只读工具——`read`、`grep`、`find`、`ls`——会重跑；其他的连同已经输出的内容告诉模型「被中断、可能已执行一部分」，不会把命令重跑一遍）。保存在 `~/.pig/agent/scheduled-tasks.json`。也可以直接在网页的对话里说——「每天早上 9 点看看 owner/repo 有什么更新，告诉我本地代码要不要跟」：`schedule` 工具（`builtin:schedule`，只在网页的会话里有，只负责创建）先把任务给你确认（网页里是对话中的一张卡片，「取消」Esc、「安排」⌘/Ctrl+Enter），再交给正在运行的 `pig web` 保存。切回会话或重新连接后，仍可回答待确认的问题。
- **手机端深度适配**：针对手机和平板优化布局与触控响应。iPad 上的 Safari 和主屏幕版都会在模型栏下方预留空间，实体键盘的输入法胶囊出现或收起时，消息和输入框保持原位。即使 iPadOS 缩短了网页的可用高度，也能在侧栏内滚动到最后一条会话，无需滚动整个页面。文字使用相对根字号，浏览器默认根字号时聊天正文和输入框均为 16px，横竖屏一致，不再因窄屏而缩小正文。
- **系统通知与 Web Push**：当 `pig-notify` 等扩展调用 `systemNotify()` 或定时任务结束而你切在别的窗口时，标签页会显示 `(n) ✓` 角标、图标绿点与提示音，并在 `localhost` 或 HTTPS 授权通知后通过 Service Worker 弹出通知；没有任何页面在看或手机锁屏/页面被冻结时，由服务端直接通过 Web Push（RFC 8291 / 8292，保存在 `~/.pig/agent/web-push.json`）推送。
- **文件预览**：点击附件或本地文件链接可直接播放视频，或预览 HTML、PDF、文本和代码，支持切换全屏和下载原件。图片在全屏查看器里打开，可右键选择「复制图片」。详见 [Web UI 文档](https://pigagent.dev/docs/latest/web)。
- **Web 插件面板**：打开「插件」面板时按需检查扩展更新，只有确认有新版才显示「更新」。详见 [Web UI 文档](https://pigagent.dev/docs/latest/web)。
- **模型账号**：`/accounts` 打开终端统一 OAuth 账号管理器或 Web 顶部 ⋯ 菜单的「模型账号」面板（Web 仅管理员）。显式选择或移除指定账号；终端 `/accounts add <provider>` 添加账号。需要稳定身份，不自动切换账号。
- **扩展 Web 面板**：扩展通过 `registerWebPanel()` 添加自己的面板，页面按主题渲染，用户可将面板在顶部 ⋯ 菜单和侧边栏之间移动。内置面板和扩展面板统一使用更宽的桌面布局，手机上操作按钮移到标题下方。本机交互式面板可以打开已保存的会话，或在其中发起新一轮对话。

### 3. 非交互式命令行与管道集成

```bash
# 纯文本单次回答模式：直接将结果输出到 stdout 并退出
pig -p "简述本项目的架构设计" | pbcopy
pig -p @error.log "分析该崩溃日志的根本原因"
git diff | pig -p "审查这些改动"           # 管道输入的内容排在消息最前面

# 不启动会话，检查某个 provider 的凭据
pig auth check --provider anthropic

# 显式管理 OAuth 多账号（提供稳定账号 ID 的 provider）
pig auth login openai-codex --add-account
pig auth accounts list openai-codex
# 选择列表中的确切 ID：pig auth accounts select openai-codex <account-id>

# JSON 结构化流式模式：将每轮事件以 JSON 行流式输出
pig --mode json -p "解析 index.php"

# 长生命周期标准双向 RPC 管道模式（适合外部编辑器或宿主调用）
pig --mode rpc

# MCP server 模式：把当前对话作为 MCP server 提供给别的 agent（唯一工具 `ask`）
pig --mode mcp                            # Streamable HTTP，http://127.0.0.1:8089/mcp
pig --mode mcp --mcp-host 0.0.0.0 --mcp-port 9000
pig --mode mcp --mcp-stdio                # stdin/stdout 上的 JSON-RPC 行，给会自己拉起子进程的宿主
pig --mode mcp --session <id>             # 在已有对话上继续（`-c` 取最近一个）
```

在对方 agent 的 MCP 配置里注册即可——Claude Code 是
`claude mcp add --transport http pig http://127.0.0.1:8089/mcp`，或
`claude mcp add pig -- pig --mode mcp --mcp-stdio`——它会得到一个 `ask` 工具，每次调用都是同一个
pig 会话里的一轮对话，背后是 pig 自己的工具、hooks 和扩展；一轮进行中再来的 `ask` 排队等，不会失败。详见[作为 MCP Server 提供服务](https://pigagent.dev/docs/latest/mcp-server)。

### 4. 给手机用的 VLESS 入站（`pig-vless`）

`pig-vless` 包（`pig install git:github.com/owner888/pig-vless`）在 agent 旁边开一个 [VLESS](https://xtls.github.io/development/protocols/vless.html) 入站，让跑 Shadowrocket、v2rayNG 或 sing-box 的手机通过 pig 所在的这台机器上网。支持 TCP 或 WebSocket（`vless.wsPath`）、单 UUID、非阻塞 TLS 与异步 DNS。

```text
/vless start      # 开端口（不开口不监听）
/vless status     # 配置、状态，以及给手机的 vless:// 链接
/vless stop       # 关掉；会话结束也会关
/vless restart
```

服务器上没人开会话时，在 shell 里用同样的命令——`start -d` 放到后台，和 `pig web start -d` 一样：

```bash
pig vless start -d   # pid 和日志在 ~/.pig/agent/vless.pid、vless.log
pig vless status
pig vless stop
```

第一个会话会把 `vless.listen`（`0.0.0.0:10086`）和自动生成的 `vless.uuid` 写进 `settings.json`；要 TLS 加 `vless.cert` / `vless.key`（PEM），要 WebSocket 加 `vless.wsPath`（如 `"/vless"`）。详见[让手机通过 pig 上网](https://pigagent.dev/docs/latest/vless)。

---

## 纯原生扩展生态（100% 零依赖）

`pig` 的所有扩展均采用纯 PHP 编写，**绝不引入任何 Node.js、npm 或外部 composer 依赖**：

| 扩展组件 | 命名空间 / 路径 | 核心能力说明 |
| :--- | :--- | :--- |
| **`pig-llama`** · `builtin:llama.cpp` | `extensions/pig-llama/` | `llama.cpp` provider：模型来自运行中的 `llama-server` router，`/login llama.cpp` 填地址和 key，`/llama` 加载、卸载、下载模型（含 Hugging Face 搜索）。 |
| **`pig-codemode`** · `builtin:codemode` | `extensions/pig-codemode/` | 在安全沙箱子进程（`open_basedir`, `disable_functions`）中批量并行执行多工具代码，节省巨量上下文。 |
| **`pig-tool-search`** · `builtin:tool-search` | `extensions/pig-tool-search/` | `tool_search`：在已注册、暴露方式为 `codemode` 或 `deferred` 且尚未启用的工具（如 MCP 工具）里做 BM25 检索，并启用命中的工具。`toolExposure` 设置可以把任何工具设为延后。 |
| **`pig-mcp`** · `builtin:mcp` | `extensions/pig-mcp/` | Model Context Protocol 原生客户端，连接标准 stdio 与 HTTP MCP 服务，支持动态 OAuth 换票（`mcp.json`）。 |
| **`pig-schedule`** · `builtin:schedule` | `extensions/pig-schedule/` | `schedule` 工具（仅 `pig web` 的会话里有）：聊天里直接创建定时任务，创建前先确认，由运行中的 `pig web` 保存；修改、暂停、删除在定时任务页面里做。pig 自有。 |

标了 `builtin:` 的五个是**内置扩展**，与 pi 一致（`schedule` 是 pig 自有的）：每次都从 pig 自身加载、排在所有扩展之后，`pig update` 不再把它们复制到任何地方。在 `extensions` 设置里写 `-builtin:mcp`（或 `!builtin:*`）关掉，项目里的 `+`/`-` 条目优先于你的，`pig config` 在 *Built-in* 分组列出它们，`-e builtin:<name>` 在 `--no-extensions` 下也能单独加载，`--no-mcp` 不加载 `mcp`。若另一个扩展注册了同名工具或命令，`codemode`、`tool-search`、`mcp` 会让位并给出警告。`~/.pig/agent/extensions` 里残留的旧副本不会加载，pig 会提示，删掉即可。

### 扩展能做什么

一个扩展是一个返回 `function (ExtensionApi $pig)` 的 PHP 文件（或带 `index.php` 的目录）。API 对齐 pi 的 `ExtensionAPI`：

| | |
| :--- | :--- |
| **自带 provider** | `registerProvider(new Provider(id, name, models, api: StreamApi, oauth: OauthFlow, envKeys, resold, apiKeyAuth: ApiKeyAuth, classifiers))`——模型进注册表、协议挂在 `Api::Extension` 后面、登录（OAuth 或 api-key 流程）进 `/login` 列表。`unregisterProvider()` 收回。OAuth Provider 可用 `managedAccounts: true` 启用核心多账号管理，注册返回限定 Provider 的 `ProviderAccountAccess`，而非 `Auth`。 |
| **工具、命令、渲染器** | `registerTool()`（上游 `execute(id, params, signal, onUpdate, ctx)` 及可选 `prepareArguments`；以 `hidden` 暴露级别重新注册即可撤回工具）、`registerCommand(name, options)`、`registerShortcut(key, options)`、`registerMessageRenderer()`、`registerLocale()`。 |
| **事件** | `on('…')`：会话生命周期、agent 循环、工具调用与结果、`context`，以及与上游一致的 provider 事件——`before_provider_request`（替换请求 payload）、`before_provider_headers`（原地改 header）、`after_provider_response`（状态码与 header）、`provider_stream_event`（每个原始流事件）——还有 `model_select`、`thinking_level_select`。 |
| **命令行参数** | `registerFlag('name', ['type' => 'boolean'|'string', 'description' => ..., 'default' => ...])` 声明 `--name`；handler 里用 `getFlag()` 读。 |
| **会话** | `getSettings()`（独立的有效设置快照）、`isIncognito()`、`artifactsDirectory()`、`$ctx->model`、`setModel()`、`getThinkingLevel()`、`setThinkingLevel()`、`sendUserMessage(content, ['deliverAs' => 'steer'|'followUp', 'expandPromptTemplates' => bool])`、`sendMessage(message, options)`、`setLabel()`、`getCommands()`（含来源的命令元数据）、`exec(command, args, options)`、`$ctx->compact(options)`。 |
| **Web UI** | `registerWebPanel(id, title, render, action, icon, commands, placement, label)` 在 `pig web` 侧边栏或页头放一个面板（用户可以自己挪位置）：`render` 返回区块（文字、带按钮的列表、进度条、卡片、延迟加载的段落），由页面按自己的主题画出来；按钮的 `action` 会拿到一个 `$ui`，和 `$ctx->ui` 一样可以 `confirm`、`select`、`input`、`notify`。 |
| **模型注册表** | `$ctx->modelRegistry` 解析请求认证，提供当前只读 `getProvider()` 视图、Provider 状态及配置诊断，并支持 `stream()`、`streamSimple()`、`complete()`、`classify()` 和 `generateImages()`，不暴露可修改的认证存储。 |
| **扩展实际模型用量** | 上游 `appendUsage(new UsageRecord(kind, provider, model, usage, note))` 将独立模型消耗计入会话和底栏，不进入大模型上下文。 |
| **套餐用量** | `registerUsage(id, title, fn (ModelRegistry) => UsageReport, status: bool)` 报告订阅的额度——一组组进度条，每根是剩余比例和重置时间——由 pig 统一绘制，每个扩展都一样：终端的 `/usage`、`status: true` 时底部状态栏的一行，以及 `pig web` 的「用量」面板。 |

---

## 统一日志系统（`Pig\Logger`）

`pig` 内置完全对齐 `OmniPHP\Logger` 规范的企业级静态日志工具，可在任何扩展、工具或代码中直接使用：

```php
use Pig\Logger;

Logger::info("会话已初始化", ['id' => $sessionId]);
Logger::debug("正在调用工具", ['tool' => 'bash']);
Logger::warning("网络发生抖动，正在安排自动重试...");
Logger::error("API 请求发生故障", ['error' => $e->getMessage()]);

// 性能耗时分析打点
Logger::time('benchmark');
// ... 执行核心业务 ...
Logger::timeEnd('benchmark');
```

- **5 个标准日志级别**：`VERBOSE`（蓝色）、`DEBUG`（青色）、`INFO`（绿色）、`WARNING`（黄色）、`ERROR`（红色）。
- **动态级别过滤**：通过环境变量 `PIG_LOG_LEVEL=debug` 或 `LOG_LEVEL=info` 自由切换。
- **自动按天轮转与保存**：持久化保存在 `~/.pig/agent/logs/pig-YYYY-MM-DD.log`，默认保留 5 天（可通过 `PIG_LOG_KEEP_DAYS` 配置）。
- **TUI 界面防污染保护**：在终端交互模式下自动静音控制台输出（`Logger::setConsoleOutput(false)`），确保磁盘完整记录日志的同时绝不干扰 TUI 渲染。

---

## 配置文件与完全互通兼容

`pig` 与上游 `pi` 在会话文件、登录凭据和自定义配置上保持 **100% 格式与目录互通**。agent 目录是 `~/.pig/agent`，设置了 `PIG_CODING_AGENT_DIR`（对应 pi 的 `PI_CODING_AGENT_DIR`）时以它为准；环境变量一律是 pi 的 `PI_*` 对应的 `PIG_*` 写法：

| 配置文件路径 | 用途说明 |
| :--- | :--- |
| `~/.pig/agent/settings.json` | 全局偏好设置（主题、默认模型、思考强度、自动压缩、自动重试）。 |
| `~/.pig/agent/auth.json` | 各提供商当前的 API Key 与 OAuth Token（与 `~/.pi/agent/auth.json` 互通共享）。 |
| `auth.json.accounts.json`（在实际认证文件旁） | 核心管理的非当前 OAuth 账号，私有权限，仅在显式选择后才刷新。 |
| `~/.pig/agent/models.json` | 在 pi 的 `~/.pi/agent/models.json` 之后读取，为 pi 声明的 provider 在这里同样可用；两个文件都有的 provider 整个以 pig 的为准。自定义 OpenAI 兼容端点或本地模型（llama.cpp、vLLM、Ollama），以及对内置 provider 的覆盖（`modelOverrides`）。`apiKey` 与 headers 用 `$NAME` / `${NAME}` 引用环境变量，用 `!command` 取命令输出；其余写法（包括裸变量名）一律按字面值使用。 |
| `~/.pig/agent/mcp.json` | 标准 MCP 服务配置（stdio 与 HTTP）。 |
| `~/.pig/agent/trust.json` | 项目资源信任授权记录。 |
| `~/.pig/agent/keybindings.json` | 快捷键自定义映射表。 |
| `~/.pig/agent/themes/` | 自定义主题 JSON 目录（内置 `dark`、`light`、`labra`，支持任意第三方主题）。 |
| `~/.pig/agent/prompts/` | 提示模板：`review.md` 即 `/review`，支持 `$1`、`$@`、`${1:-默认值}`、`${@:2}` 等替换。 |
| `~/.pig/agent/skills/`、`~/.agents/skills/` | 技能（含 `SKILL.md` 的文件夹）；受信任项目的 `.pig/skills` 以及直到仓库根目录的各级 `.agents/skills` 也会读取。 |
| `~/.pig/agent/SYSTEM.md`、`APPEND_SYSTEM.md` | 替换或追加系统提示（受信任项目 `.pig/` 下的同名文件优先）；`--system-prompt` / `--append-system-prompt` 只对本次运行生效。 |
| `~/.pig/agent/memory/`、`~/.pig/agent/projects/<slug>/memory/` | 持久化文件记忆（全局跨项目与单项目双作用域，同一 Git 仓库的 linked worktree 共用项目记忆）；每个目录维护 `MEMORY.md` 索引（上限 200 行 / 25 KB）与主题 `.md` 文件。与主请求并行预取相关记忆，工具执行后只注入已就绪的结果（`memory.autoRecall`）。后台提取（`memory.autoExtract`）每 3 次有效提问合并检查一次，识别到明确偏好、记忆请求或纠正时立即检查。提取请求只包含待处理轮次，不含关闭记忆或提取期间的对话。恢复原会话分支后可继续处理未完成批次；主动取消或关闭提取则丢弃该批次。定期整理（`autoDream`，默认满 24 小时且累计 5 个会话，也可手动 `/dream`）合并重复内容并清理过期条目。在终端用 `/memory` 预览、编辑或删除主题，检查索引，开关自动化功能，查看任务结果或取消任务。用 `/session` 查看记忆用量和费用明细。可通过 `memory.enabled: false`、`/settings` 或 `PIG_DISABLE_MEMORY=1` 关闭。 |
| `~/.pig/agent/sessions/` | 遵循标准 `.jsonl` 格式的持久化会话树日志。 |

**提示缓存预热。** 工具运行时间超过提供商的缓存寿命（Anthropic 为五分钟）时，pig 会在缓存条目过期前，以 1 个 token 的上限重发上一次请求——只在预计能省下至少 $0.05 时才发——让下一次请求从缓存读取提示，而不是再付一次写入的全价。每次预热都记在会话文件里，计入 `/session` 的花费。全局 `settings.json` 的 `cacheWarming`（或 `/settings` 里的 *Cache warming* 一行）默认 `streaming`（agent 运行期间），可设为 `idle`（两次运行之间也预热，最多 30 分钟）或 `off`。扩展可以通过 `cache_warming_decision` 事件否决或强制每一次预热。`-p` 从不预热。

**缓存花了多少。** `notices.cacheMisses: true` 会在本该从缓存读取的提示被重新计费时（2 万 token 或 1 角钱以上）加一行提示，`notices.cacheWarming` 在预热时、`notices.compactionCosts` 在压缩或分支摘要计费时、`notices.reasoningDrops` 在 provider 从请求中丢弃推理内容时各加一行；`/session` 显示重新计费的总额。旧的 `showCacheMissNotices` 仍会同时开关这四项。其他沿用 pi 键名的显示设置：`quietStartup`（`true` 或 `header`）、`autocompleteMaxVisible`、`doubleEscapeAction`（`tree`、`fork`、`none`）、`treeFilterMode`、`markdown.codeBlockIndent`、`terminal.imageWidthCells`、`terminal.showTerminalProgress`（在终端标签页显示进度），以及覆盖 pig 自动检测结果的 `terminal.images` / `trueColor` / `hyperlinks`。

**按模型、按工具。** `modelThinkingLevels` 按 `provider/id` 记住思考等级（`/settings` 里也有这一行），`thinkingBudgets` 按等级替换 token 预算，`enabledModels` 是没输入 `--models` 时的范围，`defaultTools` 设定内置工具（`["read", "bash"]`，或 `["+grep", "-write"]` 这样的增减；`-name` 也能去掉自定义工具）。`/skill:name 参数` 把技能当作消息发送（`enableSkillCommands`）。`compaction.modelOverrides` 按模型设定压缩预算，`branchSummary.reserveTokens` 和 `branchSummary.skipPrompt` 设定分支摘要的，`warnings.anthropicExtraUsage: false` 关掉 Claude 订阅提醒。压缩在上下文超过「窗口 − `reserveTokens`」时开始，`reserveTokens` 也只管这一件事，所以大窗口模型可以借它提早压缩：`"compaction": {"modelOverrides": {"google/gemini-3.1-pro-preview": {"reserveTokens": 800000}}}` 让 1M 窗口的 Gemini 在约 200k 时就压缩，而不是每次请求都发出接近一百万 token。pi 也认这个键。

**图片、shell、会话。** 来自 `read`、`@file`、提示或任何工具的图片会在进入对话时缩到提供方的限制以内（2000×2000，或模型自己的），需要缩小时依赖 PHP 的 `gd` 扩展；`images.autoResize: false` 原样发送，`images.blockImages: true` 一张都不发。`shellCommandPrefix` 在每条命令前先跑一行（比如 `shopt -s expand_aliases`），`sessionDir`、`PIG_CODING_AGENT_SESSION_DIR` 或 `--session-dir <dir>` 把所有项目的会话放进同一个目录，`storage`（`"sqlite:pig.db"`、`mysql:` DSN，或带 `$NAME` 环境变量的 `{dsn, user, password}`）则把它们存进数据库，用于服务器。MySQL 连接请求使用原生预处理，并禁止一次执行多条 SQL 语句。`defaultProjectTrust`（`ask`、`always`、`never`）决定还没被决定过的项目（`-a`/`--approve` 或 `-na`/`--no-approve` 只替这一次运行决定，什么都不保存），`collapseChangelog: true` 在升级后只显示一行而不是完整更新说明，`steeringMode` / `followUpMode`（`one-at-a-time` 或 `all`）决定排队消息怎么交出去，`httpProxy` 是 `--proxy` 和环境变量都没给时用的代理，`transport`（`auto`、`websocket`、`websocket-cached`、`sse`）决定怎么连 ChatGPT 的 Codex 后端——默认走为会话保留的 WebSocket，失败时退回 SSE——`websocketConnectTimeoutMs` 是它握手的时限。`serviceTier`（`default`、`fast`、`ultrafast`、`priority`、`flex`，也可用 `--service-tier`、`/service-tier` 和 Web 加速模式选择器切换）控制 OpenAI Responses 与 Codex 的加速档位（`default` 不发送 `service_tier`，其他提供方忽略）。

**图表、参数、署名。** 消息里的 ```mermaid 代码块会画成 Unicode 图（流程图、带复合状态的状态图、类图、ER 图、时序图、饼图、思维导图、时间线和 gitGraph——pi 所用渲染器的纯 PHP 移植——外加 pig 自己实现的用户旅程和看板；作者写的 `classDef` 颜色和 `click` 链接都会保留）；`markdown.mermaid` 可选 `streaming`（默认）、`final` 或 `off`。pi 的短参数全部可用：`-t`/`-xt` 选工具，`-nt`/`--no-tools` 不带任何工具启动，`-nbt`/`--no-builtin-tools` 不带内置工具，`-ns`、`-np`、`-nc`、`-ne` 分别不加载技能、提示模板、`AGENTS.md`/`CLAUDE.md` 和扩展，`-n`/`--name` 给会话命名。`--skill`、`--prompt-template` 和 `--theme` 为本次运行加载一个文件或目录（都可重复，`-e` 现在也可以，且 `-ne` 下 `-e` 仍会加载）；启动用的主题是 `--use-theme <name>`，`--no-themes` 除内置主题和 `--theme` 指定的之外不找任何主题。同样来自 pi 的还有：`--provider`、`--system-prompt`、`--append-system-prompt`、`--tui-mode regular|fullscreen`、`--verbose`、`--offline`（启动时不联网，等同 `PIG_OFFLINE=1`）和 `--update-check`。内置模型列表会从 pigagent.dev 自动更新——每个 provider 最多四小时查一次，且只在比 pig 自带的更新时才使用；`PIG_MODEL_CATALOG_URL` 可指定别的目录服务器，设为 `off` 则关闭。`bash` 命令能通过 `PIG_SESSION_ID`、`PIG_SESSION_FILE`、`PIG_PROVIDER`、`PIG_MODEL` 和 `PIG_REASONING_LEVEL` 得知当前会话；在 Windows 上可以用 `--tools` 或 `defaultTools` 打开 `powershell` 工具。pig 会告诉 OpenRouter、NVIDIA NIM 和 OpenCode 调用方是 pig，且不向任何地方发送遥测数据。

### 登录

`/login` 先问用哪种方式，与 pi 一致：**Sign in with an account**（账号）或 **Sign in with an API key**（API Key）（pi 的第三种 Radius 没有移植）。API Key 列表包含所有内置提供商（Anthropic、OpenAI、Gemini、DeepSeek、OpenRouter、Groq、Moonshot、Z.AI……）和扩展注册的提供商，可搜索，每一行标出是否已配置及来源（`✓ env: OPENAI_API_KEY`、`✓ configured`）；Key 保存在 `auth.json`。自定义 OpenAI 兼容网关可直接通过 `/login <name>` 或 `+ Add custom provider...` 快速接入，向导会交互式提示录入 Base URL 和 API Key，并自动请求端点拉取模型写入配置。`/login <provider>` 直接进入该提供商。尚未选择模型时，登录后自动切到该提供商的默认模型。Amazon Bedrock、Google Vertex AI 和 Cloudflare 两个提供商只从环境变量配置。

账号登录——`/login`，或在没有终端 UI 的机器上用 `pig-ai login <provider>`——流程均与 pi 一致：

| 提供商 | 方式 | 说明 |
| :--- | :--- | :--- |
| **Anthropic（Claude Pro/Max）** | **浏览器**（默认）：pig 监听 `http://localhost:53692/callback`，打开 `claude.ai`，授权码自动回传。同时保留一个粘贴框——浏览器在另一台机器上时，把最终跳转的 URL 粘贴进去即可。**复制代码**（无头机器）：浏览器停在 Anthropic 自己的页面上，显示 `code#state`，复制粘贴。 | 令牌以 Claude Code 的身份发出——`claude-cli` User-Agent、两个 beta 头、工具名按 `Read`/`Bash`/`Edit`/`Write` 拼写——因为 Anthropic 就是把它签发给 Claude Code 的。53692 端口已在 Anthropic 注册，不可更改。 |
| **GitHub Copilot** | 设备码：pig 显示一个代码，你到 `github.com/login/device` 输入，pig 轮询直到通过。Enterprise 提示处留空即 `github.com`。 | 登录后自动为账号开通 Claude 与 Grok 系列模型。 |
| **OpenAI（ChatGPT Plus/Pro）** | **浏览器**（默认）：pig 监听 `http://localhost:1455/auth/callback`（设置了 `PIG_OAUTH_CALLBACK_HOST` 时监听该地址），打开 `auth.openai.com`，授权码自动回传；同时保留粘贴框，可粘贴跳转 URL 或授权码。1455 端口被占用时（Codex CLI 也用它），只靠粘贴框完成登录。**设备码**（无头机器）：pig 显示一个代码，你到 `auth.openai.com/codex/device` 输入，pig 轮询直到通过。 | 只用于 `openai-codex` 模型——ChatGPT 的 Codex 后端，账号 id 从令牌里读出。 |
| **OpenAI（ChatGPT subscription）** | Sign in with ChatGPT。**浏览器**：pig 监听 `http://127.0.0.1:1455/auth/callback`，打开 `auth.openai.com`，登录结果自动回传；同时保留粘贴框，可粘贴完整的最终跳转 URL。1455 端口被占用时（Codex CLI 也用它），pig 会直接说明，不会开始登录。 | 用于 `openai` 模型，走 OpenAI API。OpenAI 会为这台机器上的 pig 注册一个名为 `pig` 的客户端（`settings.json` 里的 `deviceId`），请求消耗套餐用量；ChatGPT 设置里能看到 pig，可以设上限或断开。 |
| **Kimi Code（订阅）** | 设备码：pig 显示带着代码的 `kimi.com` 地址，并轮询 `auth.kimi.com` 直到授权通过（`KIMI_CODE_OAUTH_HOST` 可指向别的主机）。 | 用于 `kimi-coding` 模型，可代替 `KIMI_API_KEY`。 |
| **Google AI Ultra plan** | 浏览器：pig 在空闲端口监听 `127.0.0.1:<端口>/oauth2callback`，旁边保留粘贴框，可粘贴最终 URL。只有设置了 `PIG_GOOGLE_AI_ULTRA_CLIENT_ID` 和 `PIG_GOOGLE_AI_ULTRA_CLIENT_SECRET` 才提供：Google 只批准每个应用自己的客户端，pig 还没有获批的客户端。 | 用于 `google-ai-ultra` 模型（Gemini 4 Hydrogen、Neon、Carbon、Gemini 3.5 Flash-Lite），消耗套餐每月额度。 |
| **Antigravity**（包） | 浏览器回调 `localhost:51121/oauth-callback`。这一行只在装了 `pig-antigravity` 包（`pig install git:github.com/owner888/pig-antigravity`）之后出现——它是那个包的 provider，不是核心的。 | 需要环境变量 `ANTIGRAVITY_CLIENT_ID` / `ANTIGRAVITY_CLIENT_SECRET`，或 `settings.json` 里的 `antigravity.clientId` / `antigravity.clientSecret`；pig 不内置。 |

令牌过期自动续期；文件与 pi 共用，任一工具登录即两边都已登录。`/logout` 删除已保存的登录或 API Key，环境变量和 `models.json` 不受影响。

## 1.0 承诺什么

从 1.0 起，下面这些（且只有这些）遵循语义化版本：小版本只增不改，删除或改变只在大版本里发生。

- **扩展 API**：`ExtensionApi`（扩展里的 `$pig`）与 `ExtensionContext`（处理函数里的 `$ctx`）、`ToolDefinition`、事件名及 `Extensions/Events` 下的事件类，以及扩展实现的 `Provider` / `StreamApi` / `OauthFlow`。标了 `@internal` 的 public 方法属于宿主，不属于扩展。
- **`~/.pig/agent` 里的文件**：`settings.json`、`models.json`、`keybindings.json`、`mcp.json` 和主题，以已发布的 JSON Schema 为准（`https://pigagent.dev/schemas/<名字>.schema.json`，写在文件的 `$schema` 里，编辑器就能补全和检查）；`auth.json`、`trust.json`。
- **会话文件**：`.jsonl` 格式第 3 版，与 pi 相同——任一方写的会话另一方都能打开。
- **RPC 协议**：`--mode rpc` 的命令、响应与事件，以及 `--mode json` 输出的 JSON 行。
- **命令行**：参数、子命令和 `PIG_*` 环境变量。

其余一切——这些背后的 PHP 类、Web UI 的 HTTP 路由、TUI 组件、日志行——都是内部实现，任何版本都可能改变。

---

## 系统架构与包划分

`pig` 在 `packages/` 目录下按清晰的职责分层组织：

- `packages/async/` (`Pig\Async\`): 协程运行时、非阻塞 TLS Socket、Future、Deferred、基于 Fiber 的原生事件循环，以及供其他宿主嵌入的调度器接口。
- `packages/ai/` (`Pig\Ai\`): 统一 LLM 协议驱动（Anthropic、OpenAI Completions、OpenAI Responses、Gemini、Vertex AI、Mistral、Amazon Bedrock ConverseStream——SigV4 签名与 AWS 凭据链均为纯 PHP 实现——Azure OpenAI Responses、ChatGPT Codex 后端，以及 pi 自己的 `pi-messages` 协议），以及 `Pig\Ai\Extension\`——扩展自带 provider 时实现的 `Provider`/`StreamApi`/`OauthFlow`。
- `packages/agent-core/` (`Pig\Agent\`): Agent 核心循环、工具生命周期与 JSON Schema 参数校验。
- `packages/tui/` (`Pig\Tui\`): 差异化终端渲染引擎、ANSI 样式与键盘输入事件解析器。
- `packages/coding-agent/` (`Pig\CodingAgent\`): CLI 调度器、会话树、自动上下文压缩、Web 守护进程与核心工具集。
- `packages/evals/` (`Pig\Evals\`): 行为与文档提升（Documentation-Lift）评测套件（含 `smoke`、`documentation-audit` 及 `without_docs` vs `with_docs` 对照评测）。

---

## 环境要求与开发者指南

- **PHP >= 8.3**
- 必需扩展：`ext-json`、`ext-mbstring`、`ext-openssl`、`ext-pcntl`、`ext-pcre`、`ext-pdo`。
- 支持 macOS、Linux 和 Android（Termux）。不支持原生 Windows——Windows 上的 PHP 没有 `ext-pcntl`，而终端界面需要它——在 Windows 上请用 WSL 运行 pig。
- 可选扩展：`ext-posix`（仅后台守护运行 `pig web start -d` 需要）；`ext-gd`，或在 PHP 没有 GD 时用 ImageMagick，用来把大图压到模型服务商的限制以内——缺 GD 时安装脚本会自动装 ImageMagick。
- 外部二进制工具：`stty`。（`fd` 与 `rg` 若系统未预装，pig 会在初次使用时自动下载至 `~/.pig/agent/bin/`）。

```bash
# 运行完整单元测试套件
vendor/bin/phpunit

# 扫描全项目语法
php test/lint.php

# 运行真实模型提供商端到端测试（需要配置对应 API Key）
php test/live.php

# 运行 agent 评测用例（需要 API Key；--host / --docs 运行 packages/evals，或运行 evals/ 下的 CASE.md）
php scripts/eval.php
php scripts/eval.php --host --provider anthropic --model claude-opus-5-5
php scripts/eval.php --docs --provider anthropic --model claude-opus-5-5
```

---

## 官方文档与资源

完整使用手册、扩展开发指南与 SDK 说明请访问官方网站：
- **官方文档**：[https://pigagent.dev/docs](https://pigagent.dev/docs)。同样的页面（英文）随包放在 `docs/` 下，你问 pig 关于它自己的问题时（比如“默认开启 codemode”），它读的就是这里。
- **模型大全**：[https://pigagent.dev/models](https://pigagent.dev/models)
- **扩展目录**：[https://pigagent.dev/packages](https://pigagent.dev/packages)
- **更新日志**：[https://pigagent.dev/changelog](https://pigagent.dev/changelog)

---

## 开源协议

MIT © [owner888](https://github.com/owner888)
