import { escapeHtml, openModal, apiFetch } from "./utils.js";
import { applyTheme, currentTheme } from "./theme.js";

    const I18N = {
      "zh-CN": {
        "workspaces": "工作区",
        "directories": "项目目录",
        "sessions": "历史会话",
        "new_session": "新建会话",
        "search_sessions": "搜索",
        "search_sessions_title": "搜索会话 (⌘K)",
        "search_sessions_placeholder": "搜索会话标题或内容...",
        "scheduled_tasks": "定时任务",
        "scheduled_tasks_title": "定时任务",
        "sched_card_declined": "已取消",
        "sched_card_done": "已批准",
        "sched_card_confirm_btn": "确认",
        "sched_card_schedule_btn": "安排",
        "sched_card_truncated": "输入内容过长，未完整显示 — 批准前请仔细检查。",
        "sched_card_details": "详情",
        "sched_card_instructions": "指令",
        "sched_card_your_request": "您的请求",
        "sched_card_source": "来源",
        "sched_card_your_computer": "您的电脑",
        "sched_card_where": "运行位置",
        "sched_card_schedule": "时间表",
        "sched_card_task": "任务",
        "sched_card_run": "pig 想要立即运行一个计划任务",
        "sched_card_disable": "pig 想要停用一个计划任务",
        "sched_card_enable": "pig 想要启用一个计划任务",
        "sched_card_delete": "pig 想要删除一个计划任务",
        "sched_card_update": "pig 想要修改一个计划任务",
        "sched_card_create": "pig 想要创建一个计划任务",
        "sched_and": "；",
        "sched_create": "创建",
        "sched_trigger_incomplete": "有一个触发方式还没填完整。",
        "sched_advanced": "高级设置",
        "sched_minute_suffix": "分",
        "sched_minute_prefix": "第",
        "sched_remove_trigger": "移除这个触发方式",
        "sched_add_trigger": "添加触发方式",
        "sched_kind_manual_hint": "只在你点「立即运行」时运行",
        "sched_kind_once_hint": "在指定的时间运行一次",
        "sched_kind_cron_hint": "按固定的时间表重复运行",
        "sched_kind_manual": "仅手动",
        "sched_kind_once": "单次",
        "sched_kind_cron": "定时",
        "sched_trigger": "触发方式",
        "sched_use_chat_instead": "改用 pig 设置",
        "sched_edit_title": "编辑定时任务",
        "sched_new_title": "新建定时任务",
        "sched_delete_body": "任务和它的运行记录会被删除，运行写下的会话会保留。",
        "sched_delete_title": "删除定时任务「{name}」？",
        "sched_task_gone": "这个任务已经不在了。",
        "sched_banner_ask": "在此任务中，pig 遇到需要批准的操作会暂停，等你确认后再继续。",
        "sched_banner_auto": "在此任务中，pig 将直接工作，不会暂停等待批准。",
        "sched_perm_ask_hint": "需要批准时暂停，等你确认。",
        "sched_perm_auto_hint": "无需询问即可运行。",
        "sched_perm_ask": "手动",
        "sched_perm_auto": "自动",
        "sched_permission": "权限",
        "sched_repeat": "重复频率",
        "sched_instructions": "指令",
        "sched_history": "历史记录",
        "sched_task": "任务",
        "sched_recent": "最近执行",
        "sched_never": "尚未运行",
        "sched_answer": "等你回答",
        "sched_view_result": "查看结果",
        "sched_last_failed": "上次失败",
        "sched_no_next": "暂无下次运行",
        "sched_off": "已停用",
        "sched_on": "已启用",
        "sched_yesterday_at": "昨天 {time}",
        "sched_tomorrow_at": "明天 {time}",
        "sched_today_at": "今天 {time}",
        "sched_next_run_label": "下次运行：{when}",
        "sched_computer_ready": "这台电脑上的 pig web 正在运行，任务会按时执行",
        "sched_needs_computer": "需要您的电脑",
        "sched_chat_prompt": "帮我设置一个定时任务。问我它应该做什么、多久运行一次以及在什么时间运行，然后创建它。",
        "sched_create_manually": "手动设置",
        "sched_create_with_chat": "与 pig 一起创建",
        "sched_no_match": "没有符合条件的任务。",
        "sched_sort_created": "创建时间",
        "sched_sort_name": "名称",
        "sched_sort_next": "下次运行",
        "sched_sort": "排序",
        "sched_filter_paused": "已停用",
        "sched_filter_enabled": "已启用",
        "sched_filter_all": "全部任务",
        "sched_filter": "筛选",
        "sched_search_placeholder": "搜索任务",
        "sched_search": "搜索",
        "sched_intro": "按时间表自动运行的提示词。每个任务有自己的会话，每次运行都接着在里面进行。",
        "sched_open_task_conversation": "打开会话",
        "sched_new": "新建任务",
        "sched_not_owner": "定时任务由同一主目录下的另一个 pig web 服务运行，这里只能查看。",
        "sched_empty": "还没有定时任务。",
        "sched_next": "下次：{when}",
        "sched_paused": "已暂停",
        "sched_enabled": "启用",
        "sched_back": "‹ 全部任务",
        "sched_run_now": "立即运行",
        "sched_edit": "编辑",
        "sched_delete": "删除",
        "sched_delete_confirm": "再点一次删除",
        "sched_frequency": "频率",
        "sched_next_run": "下次运行",
        "sched_folder": "工作目录",
        "sched_model": "模型",
        "sched_default_model": "默认模型",
        "sched_prompt": "提示词",
        "sched_runs": "运行记录",
        "sched_runs_failed": "加载运行记录失败",
        "sched_no_runs": "暂无运行记录",
        "sched_trigger_manual": "手动",
        "sched_open_conversation": "打开这次运行所在的会话",
        "sched_name": "名称",
        "sched_name_placeholder": "每日简报",
        "sched_prompt_placeholder": "提供指令，说明您希望如何完成此任务",
        "sched_thinking": "思考强度",
        "sched_default_thinking": "默认",
        "sched_freq_manual": "仅手动",
        "sched_freq_hourly": "每小时",
        "sched_freq_daily": "每天",
        "sched_freq_weekdays": "工作日",
        "sched_freq_weekly": "每周",
        "sched_freq_once": "仅一次",
        "sched_freq_custom": "自定义 (cron)",
        "sched_time": "时间",
        "sched_weekday": "星期",
        "sched_minute": "第几分钟",
        "sched_when": "日期和时间",
        "sched_cron": "cron 表达式",
        "sched_timezone": "按 {tz} 时间运行；只在 pig web 服务运行时执行，错过的运行会在恢复后补跑一次。",
        "sched_save": "保存",
        "sched_manual": "仅手动运行",
        "sched_once_at": "仅一次，{when}",
        "sched_hourly_at": "每小时第 {minute} 分",
        "sched_daily_at": "每天 {time}",
        "sched_weekdays_at": "工作日 {time}",
        "sched_weekly_at": "每{day} {time}",
        "sched_custom_desc": "cron {cron}",
        "sched_status_running": "运行中",
        "sched_status_needs_input": "等待你的回答",
        "sched_status_done": "已完成",
        "sched_status_error": "失败",
        "sched_status_skipped": "已跳过",
        "sched_started_by": "由定时任务「{name}」运行",
        "sched_unread": "有新的运行结果",
        "all_sessions": "全部会话",
        "today": "今天",
        "yesterday": "昨天",
        "view_all": "查看全部 ({count})",
        "load_more": "加载更多（剩余 {count} 条）",
        "no_results": "没有匹配的会话",
        "new_session_title": "创建新会话",
        "system_prompt_title": "系统提示词、工具和技能",
        "system_prompt_section": "系统提示词",
        "system_prompt_chars": "{count} 个字符",
        "system_prompt_empty": "（空）",
        "system_prompt_tools": "提供给模型的工具",
        "system_prompt_no_tools": "这个会话没有工具",
        "system_prompt_not_offered": "已注册但未提供：",
        "system_prompt_required": "必填",
        "system_prompt_optional": "可选",
        "system_prompt_skills": "技能",
        "system_prompt_not_in_prompt": "（不在提示词里：disable-model-invocation）",
        "system_prompt_no_skills": "没有加载技能",
        "new_custom_session": "新建自定义会话",
        "new_custom_session_title": "选择普通或隐身会话，以及启用哪些工具和扩展",
        "session_mode": "会话模式",
        "custom_session_normal": "普通会话",
        "custom_session_private": "隐身会话：不在这台机器上留下会话文件、日志和崩溃记录",
        "custom_session_tools": "内置工具",
        "custom_session_extensions": "扩展：勾选的加载，并启用它的全部工具",
        "custom_session_builtin": "内置",
        "custom_session_no_extensions": "当前会话没有加载扩展",
        "custom_session_unavailable": "读不到当前会话加载的工具和扩展（{reason}），只能按所选模式的默认设置开启。",
        "custom_session_start": "开启会话",
        "no_active_session": "没有已连接的会话",
        "incognito": "隐身",
        "incognito_notice": "这个会话不会保存在这台机器上：没有会话文件、日志和崩溃记录，较长的工具输出在会话结束时删除。发送的内容仍会发给模型服务商，按它自己的条款处理。",
        "more_options": "更多操作",
        "menu_theme": "主题",
        "menu_lang": "语言",
        "back_workspaces": "‹ 返回工作区",
        "sessions_count": "{count} 个会话",
        "loading_folders": "正在加载工作区...",
        "failed_folders": "加载工作区失败",
        "loading_sessions": "正在加载会话...",
        "failed_sessions": "加载会话失败",
        "no_sessions": "暂无会话",
        "rename": "重命名",
        "rename_session": "重命名会话",
        "delete_session": "删除会话",
        "delete_confirm": "确定要将此会话移至废纸篓吗？",
        "delete_hint": "此操作会将对应的 .jsonl 会话文件移入系统回收站（废纸篓），以便安全恢复。",
        "rename_label": "请输入此会话的新标题：",
        "rename_placeholder": "会话标题...",
        "file_label": "文件：",
        "save": "保存",
        "cancel": "取消",
        "confirm": "确定",
        "delete": "删除",
        "terminal": "终端",
        "terminal_title": "网页终端 (Ctrl+`)",
        "toggle_sidebar": "展开/折叠侧边栏",
        "workspace_heading": "工作区",
        "ws_messages": "消息",
        "ws_images": "图片",
        "ws_videos": "视频",
        "ws_search": "搜索我发过的消息",
        "ws_none": "还没有消息",
        "ws_no_images": "暂无图片",
        "ws_no_videos": "暂无视频",
        "ws_not_found": "没有匹配的消息",
        "ws_all": "全部",
        "ws_user": "我发送的",
        "ws_assistant": "AI 返回",
        "ws_original": "查看原消息",
        "ws_previous": "上一张",
        "ws_next": "下一张",
        "ws_save": "下载原图",
        "ws_play": "播放视频",
        "video_previous": "上一个视频",
        "video_next": "下一个视频",
        "video_speed": "播放速度",
        "video_rewind": "快退 10 秒",
        "video_forward": "快进 10 秒",
        "ws_unavailable": "图片不可用",
        "ws_retry": "重试",
        "ws_more": "加载后续消息",
        "ws_missing": "找不到原消息，请重新加载会话。",
        "workspace_toggle": "展开/折叠工作区",
        "workspace_close": "关闭工作区",
        "workspace_resize": "调整工作区宽度",
        "workspace_empty": "此会话的工作区内容将在这里显示。",
        "click_to_copy": "点击复制会话文件路径",
        "loading_session": "正在加载会话...",
        "copy": "复制",
        "copy_command": "复制命令",
        "copy_output": "复制输出",
        "copied": "已复制",
        "nodes": "SSH 节点",
        "nodes_title": "SSH 节点工作台",
        "add_node": "添加节点",
        "edit_node": "编辑节点",
        "node_name": "名称",
        "node_group": "分组",
        "node_host": "主机地址",
        "node_port": "端口",
        "node_user": "用户名",
        "node_auth": "认证方式",
        "node_key_path": "私钥路径",
        "node_password": "密码 / 口令",
        "node_default_dir": "默认目录",
        "node_connect": "连接",
        "node_disconnect": "断开",
        "node_connected": "SSH 进程运行中",
        "node_starting": "正在启动 SSH",
        "node_ssh_failed": "SSH 异常退出（255）",
        "node_keepalive": "SSH 保活 {interval}秒 × {countMax}",
        "node_keepalive_off": "SSH 保活未启用",
        "node_discard_changes": "放弃尚未保存的修改？",
        "node_session_changed": "SSH 目标已变更，操作已取消。请先检查原终端，断开旧连接后再刷新目录或重新打开文件。",
        "node_target_changed": "目标节点已变更，未保存。请重新打开文件。",
        "node_connecting": "连接中...",
        "node_trust": "信任并连接",
        "node_fingerprint_prompt": "检测到未信任的主机密钥指纹，请核对：",
        "node_sftp": "SFTP 文件",
        "node_browse": "浏览",
        "node_terminal": "SSH 终端",
        "node_refresh_ssh": "刷新 ~/.ssh/config",
        "scroll_bottom": "↓ 查看新消息",
        "provider": "服务商",
        "model": "模型",
        "search_model": "搜索模型",
        "search_provider": "搜索服务商",
        "choice_empty": "没有匹配的选项",
        "thinking_level": "思考等级",
        "service_tier": "加速模式",
        "service_tier_default": "标准",
        "service_tier_fast": "快速",
        "service_tier_ultrafast": "超快",
        "service_tier_priority": "优先",
        "service_tier_flex": "弹性",
        "placeholder": "向 pig 提问...",
        "attach_title": "添加附件（支持拖拽与粘贴）",
        "attach_media": "照片和视频",
        "attach_camera": "拍照或录像",
        "attach_photo": "拍照",
        "attach_video": "录像",
        "attach_files": "浏览文件",
        "send_title": "发送消息（Enter）",
        "stop_title": "停止生成（Escape）",
        "hud_title": "⌘ 快捷键速查",
        "hud_hint": "松开 ⌘ 键关闭",
        "hud_send": "发送消息 / 加入跟进队列",
        "hud_newline": "输入换行",
        "hud_enter": "发送消息 / 提交提示词",
        "hud_stop": "停止生成 / 关闭弹窗",
        "hud_clear": "清空输入 / 打断",
        "hud_tools": "展开 / 折叠工具详情",
        "hud_model": "切换模型",
        "tool_executing": "... 正在执行命令",
        "tool_reading": "正在读取文件...",
        "tool_writing": "正在写入文件...",
        "tool_searching": "正在搜索...",
        "tool_finding": "正在查找文件...",
        "tool_listing": "正在列出目录...",
        "tool_web_searching": "正在进行网络搜索...",
        "tool_fetching_page": "正在获取网页正文...",
        "tool_rendering_dom": "正在浏览器中渲染网页 DOM...",
        "tool_computer_action": "正在执行浏览器自动化操作...",
        "tool_running": "⏳ 执行中...",
        "tool_done": "✔ 完成",
        "tool_failed": "✖ 失败",
        "thinking": "思考过程...",
        "thinking_done": "已深度思考",
        "thinking_duration": "{seconds} 秒",
        "words_count": "{count} 字",
        "tool_output_copied": "已复制输出",
        "empty_welcome_title": "今天有什么我可以帮您的？",
        "empty_resources_context": "上下文",
        "empty_resources_skills": "技能",
        "empty_resources_prompts": "提示模板",
        "empty_resources_extensions": "扩展",
        "empty_resources_tools": "工具",
        "empty_welcome_subtitle": "在下方输入任务，或点击快捷指令快速开始",
        "empty_chip_git": "查看 Git 状态与最近提交",
        "empty_chip_tests": "运行单元测试套件",
        "empty_chip_files": "查看项目核心文件与架构",
        "empty_chip_doctor": "诊断系统与环境状态 (/doctor)",
        "retrying_banner": "⟳ 将在 {delay} 秒后重试（第 {attempt}/{maxAttempts} 次）：{error}",
        "compacting_banner": "正在压缩上下文…",
        "compacting_after_reply": "回复已完成 · 正在压缩上下文…",
        "summarising_branch_banner": "正在生成分支摘要...",
        "model_fallback_notice": "{from} 配额已用尽 — 已切换到 {to}",
        "stopped_mid_run": "这次运行在中途停了。",
        "continue_run": "继续",
        "continue_finished": "上次运行已经结束，没有需要继续的内容。",
        "session_reloaded": "已重新加载当前会话的扩展和资源。",
        "slash_no_args": "{command} 不接受参数。",
        "slash_attachments": "请先移除附件再执行命令。",
        "slash_unavailable": "当前会话不支持 {command}。",
        "slash_unknown_theme": "未找到主题：{name}",
        "slash_session": "{messages} 条消息 · {tools} 次工具调用 · {tokens} tokens · ${cost}",
        "slash_unnamed": "会话未命名。使用 /name 名称 设置。",
        "slash_no_changes": "暂无更新日志。",
        "branch_empty": "暂无可选的会话节点。",
        "branch_search": "搜索消息或标签",
        "branch_summarize": "让模型总结离开的分支",
        "branch_cancelled": "已取消切换。",
        "branch_copied": "已切换到副本，原会话保留。",
        "mem_enabled": "启用记忆",
        "mem_recall": "自动回忆",
        "mem_extract": "后台提取",
        "mem_auto_dream": "自动整理",
        "mem_activity": "后台活动",
        "mem_global": "全局记忆",
        "mem_project": "项目记忆",
        "mem_back": "返回",
        "mem_check": "检查索引",
        "mem_index_ok": "索引未发现问题。",
        "mem_truncated": "仅预览前 25 KB。",
        "mem_edit": "编辑",
        "mem_delete": "删除主题",
        "mem_refresh": "刷新",
        "mem_last": "上次整理",
        "mem_cancel": "取消后台任务并丢弃待处理批次",
        "compacted_from": "已压缩原有 {count} tokens 的上下文",
        "compacted_done": "上下文已压缩",
        "branch_summary_done": "分支摘要",
        "full_output": "完整输出：{path}",
        "full_output_error": "无法保存完整输出：{error}",
        "truncated_showing": "已截断：显示 {total} 行中的 {shown} 行",
        "truncated_shown": "已截断：显示 {shown} 行（{size} 上限）",
        "truncated_read_lines": "已截断：显示 {total} 行中的 {shown} 行（{max} 行上限）",
        "first_line_exceeds": "第一行超过 {size} 上限",
        "truncated_limits": "已截断：{what}",
        "limit_entries": "{count} 条目上限",
        "limit_results": "{count} 个结果上限",
        "limit_matches": "{count} 处匹配上限",
        "limit_size": "{size} 上限",
        "limit_long_lines": "部分行被截断",
        "invalid_content_arg": "[content 参数无效——应为字符串]",
        "response_truncated": "响应在完成前被截断。",
        "operation_aborted": "操作已中止",
        "connecting": "正在连接服务器...",
        "disconnected": "与服务器断开连接，正在重连...",
        "unreachable": "无法连接到 pig：{error} — 正在重连…",
        "sidebar_extensions": "扩展",
        "panel_refresh": "刷新",
        "panel_unreachable": "无法连接 pig。",
        "logout": "退出登录",
        "queue_dequeue": "撤回到输入框",
        "api_keys": "API Key",
        "keys_ask_admin": "还没有可用的模型。API Key 由管理员配置，请联系管理员。",
        "accounts": "账号",
        "accounts_add": "添加账号",
        "account_name": "账号名",
        "account_password": "密码（至少 8 位）",
        "account_admin": "管理员",
        "account_runtime_hint": "Docker：这个账号的命令和文件都在它自己的容器里，碰不到这台机器上的其他东西，除非你在「文件夹」里给它。SSH：以另一个系统用户的身份通过 SSH 运行，可以是本机的其他用户，也可以是别的机器，权限就是那个用户的权限。宿主机：直接在这台机器上运行，和服务器同一个系统用户。",
        "runtime_docker": "Docker",
        "runtime_ssh": "SSH",
        "account_runtime": "运行环境",
        "runtime_host": "宿主机",
        "account_ssh": "连接",
        "account_ssh_unset": "未设置",
        "account_ssh_hint": "这个账号的工具通过 SSH 在那边运行，以那边的用户身份；对话、模型和 Key 留在本服务器。私钥填服务器上的路径，留空就用服务器用户自己的 ~/.ssh。第一次连接时会记下对方的主机指纹，之后指纹变了就拒绝连接。",
        "account_ssh_host": "主机",
        "account_ssh_port": "端口",
        "account_ssh_user": "用户",
        "account_ssh_key": "私钥路径（服务器上，可留空）",
        "account_ssh_workspace": "工作目录（那边的完整路径）",
        "account_ssh_test": "保存并测试连接",
        "account_ssh_testing": "连接中…",
        "account_ssh_ok": "连上了，工作目录已就绪",
        "account_reset_password": "重设密码",
        "account_remove_confirm": "删除账号 {name}？它会被立即登出。它的对话会保留，但谁都看不到。",
        "account_you": "（你）",
        "account_folders": "文件夹",
        "account_folders_hint": "这台机器上的文件夹，以同样的路径挂进这个账号的容器：它能在里面开对话、跑命令。只读的只能看不能改。保存后，下次用到容器时会按新的文件夹重建它，正在跑的命令会停掉。",
        "account_folders_none": "还没有给它文件夹，它只能用自己的目录。",
        "account_folder_readonly": "只读",
        "account_folder_add": "添加",
        "what_keys": "API Key 列表",
        "keys_none_hint": "还没有可用的模型。选一个服务商，填入它的 API Key。",
        "key_placeholder": "粘贴 API Key",
        "keys_configured": "已配置",
        "keys_empty": "还没有配置任何 Key",
        "key_stored": "已保存 Key",
        "key_oauth": "已用订阅登录（在终端用 /logout 退出）",
        "key_env": "来自环境变量 {env}",
        "key_none": "未配置",
        "loading": "加载中…",
        "node_search_placeholder": "搜索节点…",
        "node_disconnected": "未连接",
        "node_new_terminal": "新建 SSH 终端",
        "node_empty_desc": "在左侧选择或添加远程 SSH 节点，连接终端或管理 SFTP 文件。",
        "node_up": "上一级",
        "node_ssh_error": "SSH 错误：{message}",
        "node_operation_failed": "操作失败",
        "node_file_conflict": "远程文件已更改或正在保存，未覆盖。请先复制你的修改，再重新打开文件。",
        "node_empty_first": "点击顶部 + 添加第一台 SSH 节点",
        "node_no_match": "未找到匹配节点",
        "node_delete_confirm": "确定删除该节点吗？",
        "node_empty_dir": "空目录",
        "node_size": "大小",
        "node_save_remote": "保存写回远端",
        "node_verify_fp": "验证主机密钥指纹",
        "node_name_placeholder": "生产服务器",
        "node_auth_key": "私钥",
        "node_auth_password": "密码",
        "node_ssh_password": "SSH 密码（在服务器上明文保存）",
        "node_passphrase": "密钥口令（可选，在服务器上明文保存）",
        "node_secret_keep": "（保持不变请留空）",
        "node_alias_removed": "别名已移除，仅保留现有终端",
        "node_config_trust": "由 OpenSSH 严格验证主机密钥。新主机请先在本地终端核对指纹。",
        "agent_exited": "这个会话的 agent 已退出{reason}。发一条消息即可重新启动。",
        "what_command_list": "命令列表",
        "what_session_state": "会话状态",
        "what_conversation": "会话内容",
        "what_model_list": "模型列表",
        "what_server": "服务器",
        "remove_image": "移除",
        "remove_file": "移除文件",
        "remove_named": "移除 {name}",
        "file_lines": "{n} 行",
        "file_no_preview": "此类型的文件不提供预览。",
        "file_video_failed": "无法播放此视频。请下载原文件后尝试播放。",
        "file_preview_too_large": "文件超过 4 MiB，请下载查看。",
        "file_preview_failed": "无法读取文件：{error}",
        "file_download": "下载文件",
        "file_open_pdf": "在新标签页打开 PDF",
        "file_fullscreen": "全屏",
        "file_exit_fullscreen": "退出全屏",
        "clipboard_image": "剪贴板图片：{path}",
        "open_full_image": "点击查看大图",
        "generation_error": "生成时出错。",
        "bug_include_transcript": "在问题报告里附上会话记录吗？\n\n其中包含你的消息、模型的输出，以及本次会话读取过的所有文件和命令结果。",
        "export_pr_generating": "正在根据会话生成 Pull Request 描述…",
        "exporting": "正在导出…",
        "doctor_status": "诊断",
        "ws_hidden": "进入后台",
        "ws_visible": "回到前台",
        "ws_offline": "浏览器报告离线",
        "ws_open": "新连接已建立",
        "ws_reused": "原连接探测成功",
        "ws_error": "浏览器报告连接错误",
        "ws_close": "浏览器报告连接关闭（{code}）",
        "ws_not_open": "探测前连接已关闭或正在关闭",
        "ws_wake_timeout": "前台探测超时（3 秒），pig 发起重连",
        "ws_heartbeat_timeout": "常规探测超时，pig 发起重连",
        "ws_connect_timeout": "建立连接超时",
        "ws_server_timeout": "服务端心跳超时（{code}）",
        "diff_status": "工作区",
        "diff_empty": "工作区没有改动。",
        "diff_untracked": "未跟踪文件（不在 diff 里）：",
        "nested_args_omitted": "（参数 {size}，未记录）",
        "nested_incomplete": "记录不完整：有调用被省略或未结束",
        "send_failed": "消息发送失败。",
        "command_running": "已有命令在运行，请先点停止。",
        "agent_unreachable": "连不上这个会话的 agent。",
        "bang_not_added": "!! — 不加入会话",
        "hook_yes": "是",
        "hook_no": "否",
        "hook_ok": "确定",
        "hook_submit": "提交",
        "hook_asks": "扩展提问",
        "hook_hint_confirm": "回车 是 · Esc 否",
        "hook_hint_select": "↑↓ 移动 · 回车 选择 · Esc 取消",
        "hook_hint_input": "回车 提交 · Esc 取消",
        "hook_hint_editor": "Ctrl+回车 提交 · Esc 取消",
        "close_tab": "关闭标签页",
        "rename_failed": "重命名失败",
        "delete_failed": "删除失败",
        "thinking_level_suffix": "思考 {level}",
        "term_new_tab": "新建终端标签页",
        "term_copy_path": "点击复制路径",
        "term_clear": "清屏 (Ctrl+L)",
        "term_fullscreen": "切换全屏",
        "term_clipboard": "复制或粘贴",
        "term_paste_hint": "长按上方文字可复制，粘贴到此处可预览",
        "term_paste": "粘贴到终端",
        "term_confirm_paste": "内容包含换行或控制字符，可能立即执行命令。仍要粘贴吗？",
        "term_exit_code": "进程已退出，退出码：{code}",
        "term_unavailable": "终端已结束或不可用，请新建终端",
        "close_esc": "关闭 (Esc)",
        "image_preview": "预览",
        "cwd_pick_title": "选择工作目录",
        "cwd_use": "在此目录开始",
        "cwd_path_placeholder": "输入路径，回车使用",
        "cwd_recent": "最近用过的目录",
        "cwd_no_recent": "还没有用过的目录。",
        "cwd_sessions": "{n} 个会话",
        "cwd_chip_title": "新会话的工作目录，发出第一条消息前可以更换",
        "panel_move_header": "放到 ⋯ 菜单",
        "panel_move_sidebar": "放到侧边栏",
        "switch_lang": "语言",
        "switch_lang_title": "语言与语言包设置",
        "tab_new_session": "新会话",
        "tab_private_session": "隐身会话",
        "in_memory": "（内存暂存）",
        "in_memory_hint": "会话尚未保存至磁盘（首轮回复后自动写入）",
        "delete_permanently": "永久删除",
        "delete_warning": "此操作无法撤销。该文件中的所有历史对话记录将被永久删除。",
        "lang_settings_title": "语言与语言包设置",
        "lang_select_label": "界面显示语言",
        "lang_zh_cn": "简体中文 (Simplified Chinese)",
        "lang_en": "English (英语)",
        "lang_custom_badge": "自定义",
        "lang_ext_badge": "扩展提供",
        "import_pack_btn": "📥 导入语言包 (.json)",
        "export_pack_btn": "📤 导出当前语言包 (.json)",
        "import_pack_hint": "支持导入 Telegram 风格的 JSON 键值语言包文件。",
        "import_success": "成功导入语言包：{name}！",
        "import_error": "导入失败：文件必须是包含有效词条的 JSON 字典对象",
        "delete_custom_lang": "删除此自定义语言包",
        "delete_custom_confirm": "确定删除自定义语言包「{name}」吗？",
        "translate_section": "翻译消息",
        "translate_do_not": "不翻译",
        "translate_entire": "翻译整个对话",
        "translate_hint": "用当前模型把回答翻译成界面语言；关闭时每条回答下有「翻译」按钮，「不翻译」里的语言原样显示。",
        "translate_btn": "翻译",
        "translate_original": "显示原文",
        "translating": "翻译中…",
        "translate_same": "已是你的语言",
        "close": "关闭",
        "theme_settings": "界面主题设置",
        "theme_select_label": "选择界面配色方案：",
        "theme_dark": "暗黑",
        "theme_dark_desc": "默认暗色主题，低对比度护眼，紫色与青色高光",
        "theme_labra": "墨绿",
        "theme_labra_desc": "来自 omarchy-labra 的极简墨绿配洋红粉高光",
        "theme_light": "浅色",
        "theme_light_desc": "优雅明亮主题，适合日间采光与高清晰度阅读",
        "theme_dark_short": "暗黑",
        "theme_labra_short": "墨绿",
        "theme_light_short": "浅色"
      },
      "en": {
        "workspaces": "Workspaces",
        "directories": "Directories",
        "sessions": "Sessions",
        "new_session": "New session",
        "search_sessions": "Search",
        "search_sessions_title": "Search sessions (⌘K)",
        "search_sessions_placeholder": "Search titles and contents...",
        "scheduled_tasks": "Scheduled",
        "scheduled_tasks_title": "Scheduled tasks",
        "sched_card_declined": "Cancelled",
        "sched_card_done": "Approved",
        "sched_card_confirm_btn": "Confirm",
        "sched_card_schedule_btn": "Schedule",
        "sched_card_truncated": "Input truncated — the full tool arguments are too long to display. Review carefully before approving.",
        "sched_card_details": "Details",
        "sched_card_instructions": "Instructions",
        "sched_card_your_request": "Your request",
        "sched_card_source": "Source",
        "sched_card_your_computer": "Your computer",
        "sched_card_where": "Runs on",
        "sched_card_schedule": "Schedule",
        "sched_card_task": "Task",
        "sched_card_run": "pig wants to run a scheduled task now",
        "sched_card_disable": "pig wants to disable a scheduled task",
        "sched_card_enable": "pig wants to enable a scheduled task",
        "sched_card_delete": "pig wants to delete a scheduled task",
        "sched_card_update": "pig wants to change a scheduled task",
        "sched_card_create": "pig wants to create a scheduled task",
        "sched_and": "; ",
        "sched_create": "Create",
        "sched_trigger_incomplete": "A trigger is not filled in yet.",
        "sched_advanced": "Advanced settings",
        "sched_minute_suffix": "",
        "sched_minute_prefix": "at minute",
        "sched_remove_trigger": "Remove this trigger",
        "sched_add_trigger": "Add a trigger",
        "sched_kind_manual_hint": "Runs only when you press Run now",
        "sched_kind_once_hint": "Runs once at a given time",
        "sched_kind_cron_hint": "Repeats on a fixed schedule",
        "sched_kind_manual": "Manual only",
        "sched_kind_once": "Once",
        "sched_kind_cron": "Schedule",
        "sched_trigger": "Trigger",
        "sched_use_chat_instead": "Set up with pig instead",
        "sched_edit_title": "Edit scheduled task",
        "sched_new_title": "New scheduled task",
        "sched_delete_body": "The task and the record of its runs are removed. Conversations its runs wrote are kept.",
        "sched_delete_title": "Delete scheduled task “{name}”?",
        "sched_task_gone": "This task is no longer there.",
        "sched_banner_ask": "In this task, pig pauses at anything that needs approval and carries on once you answer.",
        "sched_banner_auto": "In this task, pig works directly and does not pause to wait for approval.",
        "sched_perm_ask_hint": "Pauses for approval until you answer.",
        "sched_perm_auto_hint": "Runs without asking.",
        "sched_perm_ask": "Manual",
        "sched_perm_auto": "Auto",
        "sched_permission": "Permissions",
        "sched_repeat": "Repeats",
        "sched_instructions": "Instructions",
        "sched_history": "History",
        "sched_task": "Task",
        "sched_recent": "Latest run",
        "sched_never": "Not run yet",
        "sched_answer": "Reply needed",
        "sched_view_result": "View result",
        "sched_last_failed": "Last run failed",
        "sched_no_next": "No next run",
        "sched_off": "Disabled",
        "sched_on": "Enabled",
        "sched_yesterday_at": "Yesterday {time}",
        "sched_tomorrow_at": "Tomorrow {time}",
        "sched_today_at": "Today {time}",
        "sched_next_run_label": "Next run: {when}",
        "sched_computer_ready": "pig web is running on this computer; tasks run on time",
        "sched_needs_computer": "Needs your computer",
        "sched_chat_prompt": "Help me set up a scheduled task. Ask me what it should do, how often it should run and at what time, then create it.",
        "sched_create_manually": "Set up manually",
        "sched_create_with_chat": "Create with pig",
        "sched_no_match": "No tasks match.",
        "sched_sort_created": "Date created",
        "sched_sort_name": "Name",
        "sched_sort_next": "Next run",
        "sched_sort": "Sort",
        "sched_filter_paused": "Disabled",
        "sched_filter_enabled": "Enabled",
        "sched_filter_all": "All tasks",
        "sched_filter": "Filter",
        "sched_search_placeholder": "Search tasks",
        "sched_search": "Search",
        "sched_intro": "Prompts that run on a schedule. Each task has a conversation of its own, and every run carries on in it.",
        "sched_open_task_conversation": "Open conversation",
        "sched_new": "New task",
        "sched_not_owner": "Another pig web server in this home runs the scheduled tasks; they can only be viewed here.",
        "sched_empty": "No scheduled tasks yet.",
        "sched_next": "Next: {when}",
        "sched_paused": "Paused",
        "sched_enabled": "Enabled",
        "sched_back": "‹ All tasks",
        "sched_run_now": "Run now",
        "sched_edit": "Edit",
        "sched_delete": "Delete",
        "sched_delete_confirm": "Click again to delete",
        "sched_frequency": "Frequency",
        "sched_next_run": "Next run",
        "sched_folder": "Folder",
        "sched_model": "Model",
        "sched_default_model": "Default model",
        "sched_prompt": "Prompt",
        "sched_runs": "Runs",
        "sched_runs_failed": "Failed to load the runs",
        "sched_no_runs": "No runs yet",
        "sched_trigger_manual": "manual",
        "sched_open_conversation": "Open the conversation this run is in",
        "sched_name": "Name",
        "sched_name_placeholder": "Daily brief",
        "sched_prompt_placeholder": "Give instructions for how this task should be done",
        "sched_thinking": "Thinking",
        "sched_default_thinking": "Default",
        "sched_freq_manual": "Manual only",
        "sched_freq_hourly": "Hourly",
        "sched_freq_daily": "Daily",
        "sched_freq_weekdays": "Weekdays",
        "sched_freq_weekly": "Weekly",
        "sched_freq_once": "Once",
        "sched_freq_custom": "Custom (cron)",
        "sched_time": "Time",
        "sched_weekday": "Day",
        "sched_minute": "Minute",
        "sched_when": "Date and time",
        "sched_cron": "Cron expression",
        "sched_timezone": "Runs in {tz} time, only while the pig web server is running. A missed run happens once when it is back.",
        "sched_save": "Save",
        "sched_manual": "Runs only when asked",
        "sched_once_at": "Once, {when}",
        "sched_hourly_at": "Every hour at :{minute}",
        "sched_daily_at": "Every day at {time}",
        "sched_weekdays_at": "Weekdays at {time}",
        "sched_weekly_at": "Every {day} at {time}",
        "sched_custom_desc": "cron {cron}",
        "sched_status_running": "Running",
        "sched_status_needs_input": "Waiting for your answer",
        "sched_status_done": "Done",
        "sched_status_error": "Failed",
        "sched_status_skipped": "Skipped",
        "sched_started_by": "Started by the scheduled task “{name}”",
        "sched_unread": "New results",
        "all_sessions": "All sessions",
        "today": "Today",
        "yesterday": "Yesterday",
        "view_all": "View all ({count})",
        "load_more": "Load more ({count} left)",
        "no_results": "No matching sessions",
        "new_session_title": "Create a new session",
        "system_prompt_title": "System prompt, tools and skills",
        "system_prompt_section": "System prompt",
        "system_prompt_chars": "{count} characters",
        "system_prompt_empty": "(empty)",
        "system_prompt_tools": "Tools offered to the model",
        "system_prompt_no_tools": "This session has no tools",
        "system_prompt_not_offered": "Registered, not offered:",
        "system_prompt_required": "required",
        "system_prompt_optional": "optional",
        "system_prompt_skills": "Skills",
        "system_prompt_not_in_prompt": "(not in the prompt: disable-model-invocation)",
        "system_prompt_no_skills": "No skills loaded",
        "new_custom_session": "New custom session",
        "new_custom_session_title": "Choose a normal or private session, and which tools and extensions it has",
        "session_mode": "Session mode",
        "custom_session_normal": "Normal session",
        "custom_session_private": "Private session: no session file, logs or crash records left on this machine",
        "custom_session_tools": "Built-in tools",
        "custom_session_extensions": "Extensions: a ticked one loads, with all its tools on",
        "custom_session_builtin": "built-in",
        "custom_session_no_extensions": "The current session loaded no extensions",
        "custom_session_unavailable": "Could not read the tools and extensions the current session loaded ({reason}); the session starts with the chosen mode's defaults.",
        "custom_session_start": "Start session",
        "no_active_session": "no connected session",
        "incognito": "Incognito",
        "incognito_notice": "nothing about this session is saved on this machine: no session file, no logs or crash records, and long tool output is removed when it ends. What you send still goes to the model provider, under its own terms.",
        "more_options": "More options",
        "menu_theme": "Theme",
        "menu_lang": "Language",
        "back_workspaces": "‹ Workspaces",
        "sessions_count": "{count} sessions",
        "loading_folders": "Loading workspaces...",
        "failed_folders": "Failed to load folders",
        "loading_sessions": "Loading sessions...",
        "failed_sessions": "Failed to load sessions",
        "no_sessions": "No sessions yet",
        "rename": "Rename",
        "rename_session": "Rename Session",
        "delete_session": "Delete Session",
        "delete_confirm": "Are you sure you want to move this session to Trash?",
        "delete_hint": "This will move the session file to your system Trash / Recycle Bin for safe recovery.",
        "rename_label": "Enter a new title for this session:",
        "rename_placeholder": "Session title...",
        "file_label": "File: ",
        "save": "Save",
        "cancel": "Cancel",
        "confirm": "Confirm",
        "delete": "Delete",
        "terminal": "Terminal",
        "terminal_title": "Web Terminal (Ctrl+`)",
        "toggle_sidebar": "Toggle Sidebar",
        "workspace_heading": "Workspace",
        "ws_messages": "Messages",
        "ws_images": "Images",
        "ws_videos": "Videos",
        "ws_search": "Search my messages",
        "ws_none": "No messages yet",
        "ws_no_images": "No images",
        "ws_no_videos": "No videos",
        "ws_not_found": "No matching messages",
        "ws_all": "All",
        "ws_user": "Sent by me",
        "ws_assistant": "From AI",
        "ws_original": "Show original message",
        "ws_previous": "Previous image",
        "ws_next": "Next image",
        "ws_save": "Download original",
        "ws_play": "Play video",
        "video_previous": "Previous video",
        "video_next": "Next video",
        "video_speed": "Playback speed",
        "video_rewind": "Rewind 10 seconds",
        "video_forward": "Forward 10 seconds",
        "ws_unavailable": "Image unavailable",
        "ws_retry": "Retry",
        "ws_more": "Load newer messages",
        "ws_missing": "Original message not found. Reload this conversation.",
        "workspace_toggle": "Toggle Workspace",
        "workspace_close": "Close Workspace",
        "workspace_resize": "Resize Workspace",
        "workspace_empty": "Workspace panels for this conversation appear here.",
        "click_to_copy": "Click to copy session file path",
        "loading_session": "Loading session...",
        "copy": "Copy",
        "copy_command": "Copy command",
        "copy_output": "Copy output",
        "copied": "Copied!",
        "nodes": "SSH Nodes",
        "nodes_title": "SSH Node Workbench",
        "add_node": "Add Node",
        "edit_node": "Edit Node",
        "node_name": "Name",
        "node_group": "Group",
        "node_host": "Host",
        "node_port": "Port",
        "node_user": "Username",
        "node_auth": "Auth Method",
        "node_key_path": "Private Key Path",
        "node_password": "Password / Passphrase",
        "node_default_dir": "Default Directory",
        "node_connect": "Connect",
        "node_disconnect": "Disconnect",
        "node_connected": "SSH process running",
        "node_starting": "Starting SSH",
        "node_ssh_failed": "SSH exited with status 255",
        "node_keepalive": "SSH keepalive {interval}s × {countMax}",
        "node_keepalive_off": "SSH keepalive off",
        "node_discard_changes": "Discard unsaved changes?",
        "node_session_changed": "SSH target changed. Operation cancelled. Check and disconnect any old shells before refreshing the directory or reopening the file.",
        "node_target_changed": "Target changed. Nothing was saved. Reopen the file.",
        "node_connecting": "Connecting...",
        "node_trust": "Trust & Connect",
        "node_fingerprint_prompt": "Untrusted host key fingerprint detected, please verify:",
        "node_sftp": "SFTP Files",
        "node_browse": "Browse",
        "node_terminal": "SSH Terminal",
        "node_refresh_ssh": "Refresh ~/.ssh/config",
        "scroll_bottom": "↓ New messages",
        "provider": "Provider",
        "model": "Model",
        "search_model": "Search models",
        "search_provider": "Search providers",
        "choice_empty": "No matching options",
        "thinking_level": "Thinking Level",
        "service_tier": "Service Tier",
        "service_tier_default": "Standard",
        "service_tier_fast": "Fast",
        "service_tier_ultrafast": "Ultrafast",
        "service_tier_priority": "Priority",
        "service_tier_flex": "Flex",
        "placeholder": "Ask pig a question",
        "attach_title": "Add attachments (drop or paste)",
        "attach_media": "Photos and videos",
        "attach_camera": "Take photo or video",
        "attach_photo": "Take photo",
        "attach_video": "Record video",
        "attach_files": "Browse files",
        "send_title": "Send message (Enter)",
        "stop_title": "Stop (Escape)",
        "hud_title": "⌘ Shortcuts",
        "hud_hint": "Release ⌘ to close",
        "hud_send": "Send message / Follow-up queue",
        "hud_newline": "Insert newline",
        "hud_enter": "Send message / Submit prompt",
        "hud_stop": "Stop turn / Close dialog",
        "hud_clear": "Clear prompt / Interrupt",
        "hud_tools": "Expand / collapse tools",
        "hud_model": "Model selector",
        "tool_executing": "... executing command",
        "tool_reading": "Reading file...",
        "tool_writing": "Writing to file...",
        "tool_searching": "Searching...",
        "tool_finding": "Finding files...",
        "tool_listing": "Listing directory...",
        "tool_web_searching": "Searching web...",
        "tool_fetching_page": "Fetching web page...",
        "tool_rendering_dom": "Rendering live DOM in browser...",
        "tool_computer_action": "Executing browser action...",
        "tool_running": "⏳ Running...",
        "tool_done": "✔ Done",
        "tool_failed": "✖ Failed",
        "thinking": "Thinking...",
        "thinking_done": "Thought",
        "thinking_duration": "{seconds}s",
        "words_count": "{count} words",
        "tool_output_copied": "Output copied",
        "empty_welcome_title": "How can I help you today?",
        "empty_resources_context": "Context",
        "empty_resources_skills": "Skills",
        "empty_resources_prompts": "Prompts",
        "empty_resources_extensions": "Extensions",
        "empty_resources_tools": "Tools",
        "empty_welcome_subtitle": "Type a prompt below or pick a quick start option",
        "empty_chip_git": "Check Git status and recent commits",
        "empty_chip_tests": "Run test suite",
        "empty_chip_files": "Review project structure and core files",
        "empty_chip_doctor": "Diagnose system status (/doctor)",
        "retrying_banner": "⟳ Retrying in {delay}s (attempt {attempt}/{maxAttempts}): {error}",
        "compacting_banner": "Compacting context…",
        "compacting_after_reply": "Reply complete · compacting context…",
        "summarising_branch_banner": "Summarizing branch...",
        "model_fallback_notice": "Quota reached on {from} — model: {to}",
        "stopped_mid_run": "This conversation stopped in the middle of a run.",
        "continue_run": "Continue",
        "continue_finished": "The last run had finished; there is nothing to carry on.",
        "session_reloaded": "Reloaded extensions and resources for this conversation.",
        "slash_no_args": "{command} takes no arguments.",
        "slash_attachments": "Remove attachments before running a command.",
        "slash_unavailable": "{command} is unavailable in this conversation.",
        "slash_unknown_theme": "Unknown theme: {name}",
        "slash_session": "{messages} messages · {tools} tool calls · {tokens} tokens · ${cost}",
        "slash_unnamed": "This conversation has no name. Use /name <title>.",
        "slash_no_changes": "No changelog entries found.",
        "branch_empty": "No conversation points to choose from.",
        "branch_search": "Search messages or labels",
        "branch_summarize": "Ask the model to summarize the branch being left",
        "branch_cancelled": "Switch cancelled.",
        "branch_copied": "Now in the copy. The original conversation is unchanged.",
        "mem_enabled": "Enable memory",
        "mem_recall": "Automatic recall",
        "mem_extract": "Background extraction",
        "mem_auto_dream": "Auto-dream",
        "mem_activity": "Background activity",
        "mem_global": "Global memory",
        "mem_project": "Project memory",
        "mem_back": "Back",
        "mem_check": "Check index",
        "mem_index_ok": "No index issues found.",
        "mem_truncated": "Showing the first 25 KB.",
        "mem_edit": "Edit",
        "mem_delete": "Delete topic",
        "mem_refresh": "Refresh",
        "mem_last": "Last consolidation",
        "mem_cancel": "Cancel background tasks and discard the pending batch",
        "compacted_from": "Compacted from {count} tokens",
        "compacted_done": "Context compacted",
        "branch_summary_done": "Branch summary",
        "full_output": "Full output: {path}",
        "full_output_error": "Could not save the full output: {error}",
        "truncated_showing": "Truncated: showing {shown} of {total} lines",
        "truncated_shown": "Truncated: {shown} lines shown ({size} limit)",
        "truncated_read_lines": "Truncated: showing {shown} of {total} lines ({max} line limit)",
        "first_line_exceeds": "First line exceeds {size} limit",
        "truncated_limits": "Truncated: {what}",
        "limit_entries": "{count} entries limit",
        "limit_results": "{count} results limit",
        "limit_matches": "{count} matches limit",
        "limit_size": "{size} limit",
        "limit_long_lines": "some lines truncated",
        "invalid_content_arg": "[invalid content arg - expected string]",
        "response_truncated": "Response was truncated before completion.",
        "operation_aborted": "Operation aborted",
        "connecting": "Connecting to server...",
        "disconnected": "Disconnected from server. Retrying...",
        "unreachable": "Cannot reach pig: {error} — retrying…",
        "sidebar_extensions": "Extensions",
        "panel_refresh": "Refresh",
        "panel_unreachable": "Could not reach pig.",
        "logout": "Log out",
        "queue_dequeue": "Edit queued messages",
        "api_keys": "API Keys",
        "keys_ask_admin": "No model is available yet. The API keys are set by an admin; ask one.",
        "accounts": "Accounts",
        "accounts_add": "Add account",
        "account_name": "Name",
        "account_password": "Password (8 characters or more)",
        "account_admin": "Admin",
        "account_runtime_hint": "Docker: the account's commands and files are in a container of its own, away from everything else on this machine but the folders you give it. SSH: as another system user reached over SSH — another user of this machine, or another machine — with that user's permissions. Host: right on this machine, as the server's own system user.",
        "runtime_docker": "Docker",
        "runtime_ssh": "SSH",
        "account_runtime": "Runtime",
        "runtime_host": "Host",
        "account_ssh": "Connection",
        "account_ssh_unset": "not set",
        "account_ssh_hint": "This account's tools run there over SSH, as that user; its conversations, the models and the keys stay on this server. The key is a path on this server; leave it empty for the server user's own ~/.ssh. The machine's host key is learnt on the first connection, and a changed one is refused after.",
        "account_ssh_host": "Host",
        "account_ssh_port": "Port",
        "account_ssh_user": "User",
        "account_ssh_key": "Private key path (on this server, optional)",
        "account_ssh_workspace": "Workspace (whole path there)",
        "account_ssh_test": "Save and test",
        "account_ssh_testing": "Connecting…",
        "account_ssh_ok": "Connected; the workspace is ready",
        "account_reset_password": "Reset password",
        "account_remove_confirm": "Remove the account {name}? It is logged out at once. Its conversations are kept, but nobody can see them.",
        "account_you": "(you)",
        "account_folders": "Folders",
        "account_folders_hint": "Folders of this machine, mounted in the account's container at the same path: it can start conversations and run commands in them. Read-only ones it can read but not change. Once saved, the container is made again with them the next time it is needed, stopping what is running in it.",
        "account_folders_none": "None yet: it has only its own directory.",
        "account_folder_readonly": "Read-only",
        "account_folder_add": "Add",
        "what_keys": "the API key list",
        "keys_none_hint": "No model is available yet. Pick a provider and paste its API key.",
        "key_placeholder": "Paste the API key",
        "keys_configured": "Configured",
        "keys_empty": "No key is configured yet",
        "key_stored": "Key saved",
        "key_oauth": "Signed in with a subscription (/logout in the terminal to sign out)",
        "key_env": "From the environment: {env}",
        "key_none": "Not configured",
        "loading": "Loading…",
        "node_search_placeholder": "Search nodes…",
        "node_disconnected": "Not connected",
        "node_new_terminal": "New SSH terminal",
        "node_empty_desc": "Pick or add a remote SSH node on the left to open a terminal or manage files over SFTP.",
        "node_up": "Up one level",
        "node_ssh_error": "SSH error: {message}",
        "node_operation_failed": "Operation failed",
        "node_file_conflict": "The remote file changed or is being saved. Nothing was overwritten. Copy your edits before reopening the file.",
        "node_empty_first": "Click + above to add your first SSH node",
        "node_no_match": "No matching nodes",
        "node_delete_confirm": "Delete this node?",
        "node_empty_dir": "Empty directory",
        "node_size": "Size",
        "node_save_remote": "Save to remote",
        "node_verify_fp": "Verify the host key fingerprint",
        "node_name_placeholder": "Production server",
        "node_auth_key": "Private key",
        "node_auth_password": "Password",
        "node_ssh_password": "SSH password (stored unencrypted on the server)",
        "node_passphrase": "Key passphrase (optional, stored unencrypted on the server)",
        "node_secret_keep": "(leave empty to keep it)",
        "node_alias_removed": "Alias removed · existing terminals only",
        "node_config_trust": "OpenSSH strictly verifies host keys. For a new host, verify its fingerprint in the local terminal first.",
        "agent_exited": "The agent for this conversation exited{reason}. Send a message to start it again.",
        "what_command_list": "the command list",
        "what_session_state": "the session state",
        "what_conversation": "the conversation",
        "what_model_list": "the model list",
        "what_server": "the server",
        "remove_image": "Remove",
        "remove_file": "Remove file",
        "remove_named": "Remove {name}",
        "file_lines": "{n} lines",
        "file_no_preview": "No preview for this kind of file.",
        "file_video_failed": "Cannot play this video. Try downloading the original file.",
        "file_preview_too_large": "This file is over 4 MiB. Download it to read it.",
        "file_preview_failed": "Could not read file: {error}",
        "file_download": "Download file",
        "file_open_pdf": "Open PDF in new tab",
        "file_fullscreen": "Fullscreen",
        "file_exit_fullscreen": "Exit fullscreen",
        "clipboard_image": "Clipboard image: {path}",
        "open_full_image": "Click to view full size",
        "generation_error": "An error occurred during generation.",
        "bug_include_transcript": "Include the session transcript in the bug report?\n\nIt holds your messages, the model's output, and every file and command result read this session.",
        "export_pr_generating": "Generating Pull Request description from session…",
        "exporting": "Exporting…",
        "doctor_status": "diagnostics",
        "ws_hidden": "Page hidden",
        "ws_visible": "Page visible",
        "ws_offline": "Browser reported offline",
        "ws_open": "New connection opened",
        "ws_reused": "Existing connection answered",
        "ws_error": "Browser reported a connection error",
        "ws_close": "Browser reported a close ({code})",
        "ws_not_open": "Socket already closed or closing before the check",
        "ws_wake_timeout": "Foreground probe timed out (3 s), pig reconnecting",
        "ws_heartbeat_timeout": "Regular probe timed out, pig reconnecting",
        "ws_connect_timeout": "Connection attempt timed out",
        "ws_server_timeout": "Close {code}: server heartbeat timed out",
        "diff_status": "working tree",
        "diff_empty": "No git changes in working tree.",
        "diff_untracked": "Untracked (not in the diff): ",
        "nested_args_omitted": "(arguments {size}, not kept)",
        "nested_incomplete": "record incomplete: calls were dropped or had not finished",
        "send_failed": "Failed to send message.",
        "command_running": "A command is already running. Press Stop first.",
        "agent_unreachable": "Could not reach the agent for this conversation.",
        "bang_not_added": "!! — not added to the conversation",
        "hook_yes": "Yes",
        "hook_no": "No",
        "hook_ok": "OK",
        "hook_submit": "Submit",
        "hook_asks": "A hook asks",
        "hook_hint_confirm": "enter yes · esc no",
        "hook_hint_select": "↑↓ move · enter choose · esc cancel",
        "hook_hint_input": "enter submit · esc cancel",
        "hook_hint_editor": "ctrl+enter submit · esc cancel",
        "close_tab": "Close tab",
        "rename_failed": "Failed to rename session",
        "delete_failed": "Failed to delete session",
        "thinking_level_suffix": "thinking {level}",
        "term_new_tab": "New terminal tab",
        "term_copy_path": "Click to copy path",
        "term_clear": "Clear (Ctrl+L)",
        "term_fullscreen": "Toggle fullscreen",
        "term_clipboard": "Copy or paste",
        "term_paste_hint": "Long-press the text above to copy. Paste here to preview.",
        "term_paste": "Paste into terminal",
        "term_confirm_paste": "This paste contains line breaks or control characters and may run commands immediately. Paste anyway?",
        "term_exit_code": "Process exited with code {code}",
        "term_unavailable": "Terminal ended or is unavailable. Open a new terminal.",
        "close_esc": "Close (Esc)",
        "image_preview": "Preview",
        "cwd_pick_title": "Choose a working directory",
        "cwd_use": "Start here",
        "cwd_path_placeholder": "Type a path, Enter to use it",
        "cwd_recent": "Recent folders",
        "cwd_no_recent": "No folders used yet.",
        "cwd_sessions": "{n} sessions",
        "cwd_chip_title": "Where this new conversation runs — change it before the first message",
        "panel_move_header": "Move to ⋯ menu",
        "panel_move_sidebar": "Move to sidebar",
        "switch_lang": "Language",
        "switch_lang_title": "Language & Language Pack Settings",
        "tab_new_session": "new session",
        "tab_private_session": "private session",
        "in_memory": "(in-memory)",
        "in_memory_hint": "Session not yet saved to disk (will save on first turn)",
        "delete_permanently": "Delete Permanently",
        "delete_warning": "This action cannot be undone. All conversation records in this file will be permanently removed.",
        "lang_settings_title": "Language & Language Packs",
        "lang_select_label": "Display Language",
        "lang_zh_cn": "简体中文 (Simplified Chinese)",
        "lang_en": "English",
        "lang_custom_badge": "Custom",
        "lang_ext_badge": "Extension",
        "import_pack_btn": "📥 Import Language Pack (.json)",
        "export_pack_btn": "📤 Export Current Pack (.json)",
        "import_pack_hint": "Supports importing Telegram-style key-value JSON language packs.",
        "import_success": "Successfully imported language pack: {name}!",
        "import_error": "Failed to import: file is not a valid JSON dictionary",
        "delete_custom_lang": "Delete this custom language pack",
        "delete_custom_confirm": "Delete custom language pack '{name}'?",
        "translate_section": "Translate messages",
        "translate_do_not": "Do not translate",
        "translate_entire": "Translate entire chats",
        "translate_hint": "Answers are translated into the display language by the current model; off, each answer has a Translate button. A language under \"Do not translate\" is shown as it is.",
        "translate_btn": "Translate",
        "translate_original": "Show original",
        "translating": "Translating…",
        "translate_same": "Already in your language",
        "close": "Close",
        "theme_settings": "Theme Settings",
        "theme_select_label": "Select interface color scheme:",
        "theme_dark": "Dark",
        "theme_dark_desc": "Default dark theme with balanced contrast, violet & teal accents",
        "theme_labra": "Labra",
        "theme_labra_desc": "Minimalist deep green-black background with vibrant hot pink highlights",
        "theme_light": "Light",
        "theme_light_desc": "Clean and bright theme for daylight and high-contrast reading",
        "theme_dark_short": "Dark",
        "theme_labra_short": "Labra",
        "theme_light_short": "Light"
      }
    };

    // ---- Locale & Language Pack Management (Telegram-inspired) -----------------------------
    let customLocales = {};
    try {
      customLocales = JSON.parse(localStorage.getItem("pig_web_custom_locales") || "{}");
      for (const [loc, pack] of Object.entries(customLocales)) {
        if (pack && pack.translations) {
          I18N[loc] = { ...(I18N["en"] || {}), ...pack.translations };
        }
      }
    } catch (e) { customLocales = {}; }

    let extensionLocales = {};
    async function loadExtensionLocales() {
      try {
        const res = await apiFetch("/api/locales");
        const data = await res.json();
        if (data.success && data.locales) {
          extensionLocales = data.locales;
          for (const [loc, pack] of Object.entries(extensionLocales)) {
            if (pack && pack.translations) {
              I18N[loc] = { ...(I18N["en"] || {}), ...pack.translations };
            }
          }
          applyI18n();
        }
      } catch (e) {}
    }

    let currentLocale = localStorage.getItem("pig_web_locale");
    if (!currentLocale) {
      currentLocale = (navigator.language && navigator.language.startsWith("zh")) ? "zh-CN" : "en";
    }

    // ---- Translate messages (Telegram's setting) ---------------------------------------------
    //
    // The target is the display language; `doNotTranslate` are the languages the reader does not
    // need translated — the display language unless they chose otherwise. The model decides what
    // language a message is in (`Translation.php`), so these are names it reads, not codes.
    const TRANSLATE_LANGUAGES = [
      ["en", "English"], ["zh-CN", "简体中文"], ["zh-TW", "繁體中文"], ["ja", "日本語"], ["ko", "한국어"],
      ["fr", "Français"], ["de", "Deutsch"], ["es", "Español"], ["pt", "Português"], ["ru", "Русский"],
      ["it", "Italiano"], ["vi", "Tiếng Việt"], ["th", "ไทย"], ["id", "Bahasa Indonesia"], ["ar", "العربية"],
    ];
    const translateSettings = { entireChats: false, doNotTranslate: null };
    try { Object.assign(translateSettings, JSON.parse(localStorage.getItem("pig_web_translate") || "{}")); } catch (e) {}
    function saveTranslateSettings() {
      localStorage.setItem("pig_web_translate", JSON.stringify(translateSettings));
    }
    /** The language's name as the model reads it: the list's, a custom pack's label, else the code. */
    function languageName(code) {
      return TRANSLATE_LANGUAGES.find(([c]) => c === code)?.[1] ?? customLocales[code]?.label ?? extensionLocales[code]?.label ?? code;
    }
    /**
     * The script a language is written in, for `needsTranslation()`. Latin covers more than
     * English, so English text in French clothing is taken for English; a wrong guess there costs
     * one untranslated message, the right one saves a model call for every message in the
     * reader's own language, which is most of them.
     */
    const SCRIPTS = { han: /\p{Script=Han}/u, kana: /[\p{Script=Hiragana}\p{Script=Katakana}]/u, hangul: /\p{Script=Hangul}/u, cyrillic: /\p{Script=Cyrillic}/u, thai: /\p{Script=Thai}/u, arabic: /\p{Script=Arabic}/u, latin: /\p{Script=Latin}/u };
    const SCRIPT_OF = { zh: "han", ja: "kana", ko: "hangul", ru: "cyrillic", uk: "cyrillic", th: "thai", ar: "arabic", fa: "arabic", en: "latin", fr: "latin", de: "latin", es: "latin", pt: "latin", it: "latin", vi: "latin", id: "latin", nl: "latin", pl: "latin", tr: "latin" };
    /** By the code's language subtag, so a language pack's `ja-JP` or `zh-HK` is placed too. */
    const scriptOf = (code) => SCRIPT_OF[code] ?? SCRIPT_OF[code.split("-")[0].toLowerCase()];
    /** The languages "Do not translate" offers: the list, then any language pack not already in it. */
    function translateChoices() {
      const choices = [...TRANSLATE_LANGUAGES];
      for (const code of [...Object.keys(extensionLocales), ...Object.keys(customLocales)]) {
        if (!choices.some(([c]) => c === code)) choices.push([code, languageName(code)]);
      }
      return choices;
    }
    /**
     * Whether `text` is in a language the reader needs translated, as far as its script says —
     * false when most of its letters are in the script of a "Do not translate" language (Japanese
     * is kana over han, since kana are its own). True when the script decides nothing, and the
     * model answers `SAME` or not.
     */
    function needsTranslation(text) {
      const skip = new Set((translateSettings.doNotTranslate ?? [currentLocale]).map(scriptOf).filter(Boolean));
      if (skip.size === 0) return true;
      const counts = {};
      // Code is not prose: an identifier-heavy Chinese answer is still Chinese.
      for (const ch of text.replace(/```[\s\S]*?```|`[^`\n]*`/g, "")) {
        for (const [script, re] of Object.entries(SCRIPTS)) {
          if (re.test(ch)) { counts[script] = (counts[script] || 0) + 1; break; }
        }
      }
      if (counts.kana) { counts.kana += counts.han || 0; delete counts.han; }
      const dominant = Object.entries(counts).sort((a, b) => b[1] - a[1])[0]?.[0];
      return dominant === undefined || !skip.has(dominant);
    }
    /** `{language, doNotTranslate}` for a `translate` command, in the display language of the moment. */
    function translateRequest() {
      const codes = translateSettings.doNotTranslate ?? [currentLocale];
      return { language: languageName(currentLocale), doNotTranslate: codes.map(languageName) };
    }

    function __t(key, params = {}) {
      const dict = I18N[currentLocale] || I18N["zh-CN"] || {};
      let str = dict[key] ?? (I18N["en"]?.[key] ?? key);
      for (const [k, v] of Object.entries(params)) {
        str = str.replaceAll(`{${k}}`, v);
      }
      return str;
    }
    const t = __t;

    const localeListeners = new Set();
    function onLocaleChanged(cb) {
      localeListeners.add(cb);
      return () => localeListeners.delete(cb);
    }

    function setLocale(lang) {
      if (!I18N[lang]) lang = "zh-CN";
      currentLocale = lang;
      localStorage.setItem("pig_web_locale", lang);
      document.documentElement.lang = lang;
      applyI18n();
      for (const cb of localeListeners) {
        try { cb(lang); } catch (e) {}
      }
    }

    /**
     * Translate the `data-i18n` / `data-i18n-attr` elements under `root` — the whole page, or a
     * component's own markup once it has built it (`NodeWorkbench`), which the page-wide pass at
     * startup ran before.
     */
    /** One element's `data-i18n` text and `data-i18n-attr` attributes. */
    function translateElement(el) {
      if (el.dataset?.i18n) el.textContent = t(el.dataset.i18n);
      if (el.dataset?.i18nAttr) {
        for (const pair of el.dataset.i18nAttr.split(",")) {
          const [attr, key] = pair.split(":");
          if (attr && key) el.setAttribute(attr.trim(), t(key.trim()));
        }
      }
    }

    function applyI18n(root = document) {
      if (root !== document) {
        for (const el of [root, ...root.querySelectorAll("[data-i18n], [data-i18n-attr]")]) translateElement(el);
        return;
      }
      // 1. Text content
      document.querySelectorAll("[data-i18n]").forEach(el => {
        const key = el.dataset.i18n;
        if (key) el.textContent = t(key);
      });

      // 2. Attributes
      document.querySelectorAll("[data-i18n-attr]").forEach(el => {
        const pairs = el.dataset.i18nAttr.split(",");
        for (const pair of pairs) {
          const [attr, key] = pair.split(":");
          if (attr && key) {
            el.setAttribute(attr.trim(), t(key.trim()));
          }
        }
      });

      // 3. Update lang switch button
      const langBtn = document.getElementById("lang-btn");
      if (langBtn) {
        langBtn.textContent = `🌐 ${t("switch_lang")}`;
        langBtn.title = t("switch_lang_title");
      }

      // 4. Update sidebar subtitle
      const sub = document.getElementById("sidebar-subtitle");
      if (sub && (typeof window !== "undefined" && (window.__currentView === "workspaces" || !window.__currentView))) {
        sub.textContent = t("directories");
      }

      // 5. Update theme switch button label
      try {
        applyTheme(currentTheme);
      } catch (e) {}
    }

    /** Export active locale translations as a Telegram-style JSON language pack */
    function exportLanguagePack() {
      const activeDict = I18N[currentLocale] || I18N["zh-CN"];
      const label = currentLocale === "zh-CN"
        ? "简体中文"
        : (currentLocale === "en" ? "English" : (customLocales[currentLocale]?.label || currentLocale));

      const payload = {
        _meta: {
          locale: currentLocale,
          label: label,
          author: "pig user",
          version: "1.0.0",
          exported_at: new Date().toISOString()
        },
        ...activeDict
      };

      const blob = new Blob([JSON.stringify(payload, null, 2)], { type: "application/json" });
      const url = URL.createObjectURL(blob);
      const a = document.createElement("a");
      a.href = url;
      a.download = `pig-locale-${currentLocale}.json`;
      document.body.appendChild(a);
      a.click();
      a.remove();
      URL.revokeObjectURL(url);
    }

    /** Import a Telegram-style JSON language pack file and apply immediately */
    function importLanguagePackFile(file) {
      if (!file) return;
      const reader = new FileReader();
      reader.onload = (e) => {
        try {
          const data = JSON.parse(e.target.result);
          if (!data || typeof data !== "object" || Array.isArray(data)) {
            alert(t("import_error"));
            return;
          }

          let locale = data._meta?.locale;
          let label = data._meta?.label;

          // If no _meta, derive from filename e.g. pig-locale-ja.json -> ja
          if (!locale) {
            const m = file.name.match(/(?:locale-)?([a-zA-Z0-9_-]+)\.json$/i);
            locale = m ? m[1] : "custom-" + Date.now();
          }
          if (!label) label = locale;

          const translations = {};
          for (const [k, v] of Object.entries(data)) {
            if (k !== "_meta" && typeof v === "string") {
              translations[k] = v;
            }
          }

          if (Object.keys(translations).length === 0) {
            alert(t("import_error"));
            return;
          }

          customLocales[locale] = { label, translations };
          localStorage.setItem("pig_web_custom_locales", JSON.stringify(customLocales));

          // Merge into live I18N
          I18N[locale] = { ...(I18N["en"] || {}), ...translations };

          setLocale(locale);
          alert(t("import_success", { name: label }));
        } catch (err) {
          alert(t("import_error") + ": " + err.message);
        }
      };
      reader.readAsText(file);
    }

    /** Telegram-style Language & Language Packs Management Modal */
    function openLanguageModal() {
      const renderModalBody = () => {
        const doNot = translateSettings.doNotTranslate ?? [currentLocale];
        let html = `
          <div style="font-size:var(--text-sm); color:var(--color-text-secondary); margin-bottom:10px; font-weight:600;">
            ${escapeHtml(t("translate_section"))}
          </div>
          <div id="translate-do-not" class="lang-item-row">
            <span>${escapeHtml(t("translate_do_not"))}</span>
            <span style="color:var(--color-dim); font-size:var(--text-sm);">${escapeHtml(doNot.map(languageName).join(", "))} ›</span>
          </div>
          <div id="translate-do-not-list" style="display:none; flex-wrap:wrap; gap:4px 14px; padding:4px 14px 12px;">
            ${translateChoices().map(([code, name]) => `
              <label style="display:flex; align-items:center; gap:6px; font-size:var(--text-base); width:46%; cursor:pointer;">
                <input type="checkbox" class="sched-toggle" data-code="${escapeHtml(code)}" ${doNot.includes(code) ? "checked" : ""}>${escapeHtml(name)}
              </label>`).join("")}
          </div>
          <label class="lang-item-row" style="cursor:pointer;">
            <span>${escapeHtml(t("translate_entire"))}</span>
            <input type="checkbox" class="sched-toggle" id="translate-entire" ${translateSettings.entireChats ? "checked" : ""}>
          </label>
          <div style="font-size:var(--text-xs); color:var(--color-dim); line-height:1.4; margin-bottom:18px;">
            ${escapeHtml(t("translate_hint"))}
          </div>
          <div style="font-size:var(--text-sm); color:var(--color-text-secondary); margin-bottom:10px; font-weight:600;">
            ${escapeHtml(t("lang_select_label"))}
          </div>
          <div id="lang-list-container" style="display:flex; flex-direction:column; gap:6px; margin-bottom:18px;">
            <div class="lang-item-row ${currentLocale === 'zh-CN' ? 'active' : ''}" data-loc="zh-CN">
              <span>${escapeHtml(t("lang_zh_cn"))}</span>
              ${currentLocale === 'zh-CN' ? '<span>✓</span>' : ''}
            </div>
            <div class="lang-item-row ${currentLocale === 'en' ? 'active' : ''}" data-loc="en">
              <span>${escapeHtml(t("lang_en"))}</span>
              ${currentLocale === 'en' ? '<span>✓</span>' : ''}
            </div>
        `;

        // Render extension locales
        for (const [loc, pack] of Object.entries(extensionLocales)) {
          if (loc === "zh-CN" || loc === "en") continue;
          const isActive = currentLocale === loc;
          html += `
            <div class="lang-item-row ${isActive ? 'active' : ''}" data-loc="${escapeHtml(loc)}">
              <span>${escapeHtml(pack.label || loc)}</span>
              <div style="display:flex; gap:6px; align-items:center;">
                <span class="lang-badge">${escapeHtml(t("lang_ext_badge"))}</span>
                ${isActive ? '<span>✓</span>' : ''}
              </div>
            </div>
          `;
        }

        // Render custom imported locales
        for (const [loc, pack] of Object.entries(customLocales)) {
          if (loc === "zh-CN" || loc === "en") continue;
          const isActive = currentLocale === loc;
          html += `
            <div class="lang-item-row ${isActive ? 'active' : ''}" data-loc="${escapeHtml(loc)}">
              <span>${escapeHtml(pack.label || loc)}</span>
              <div style="display:flex; gap:6px; align-items:center;">
                <span class="lang-badge">${escapeHtml(t("lang_custom_badge"))}</span>
                <button class="mini-btn danger del-custom-lang" data-del="${escapeHtml(loc)}" title="${escapeHtml(t("delete_custom_lang"))}" style="padding:1px 5px; font-size:var(--text-xs);">×</button>
                ${isActive ? '<span>✓</span>' : ''}
              </div>
            </div>
          `;
        }

        html += `
          </div>
          <div style="border-top:1px solid var(--color-border); padding-top:14px; display:flex; flex-direction:column; gap:10px;">
            <div style="font-size:var(--text-xs); color:var(--color-dim); line-height:1.4;">
              ${escapeHtml(t("import_pack_hint"))}
            </div>
            <div style="display:flex; gap:8px;">
              <input type="file" id="lang-pack-input" accept=".json" style="display:none;">
              <button id="import-pack-btn" class="mini-btn" style="flex:1; padding:8px 12px; font-size:var(--text-sm); font-weight:600;">
                ${escapeHtml(t("import_pack_btn"))}
              </button>
              <button id="export-pack-btn" class="mini-btn" style="flex:1; padding:8px 12px; font-size:var(--text-sm); font-weight:600;">
                ${escapeHtml(t("export_pack_btn"))}
              </button>
            </div>
          </div>
        `;
        return html;
      };

      const modalInstance = openModal({
        title: t("lang_settings_title"),
        bodyHtml: renderModalBody(),
        hideFooter: true,
        width: "420px",
        onOpen: (modalEl, closeFn) => {
          const bindEvents = () => {
            const doNotRow = modalEl.querySelector("#translate-do-not");
            const doNotList = modalEl.querySelector("#translate-do-not-list");
            doNotRow.addEventListener("click", () => {
              const open = doNotList.style.display === "none";
              doNotList.style.display = open ? "flex" : "none";
            });
            doNotList.querySelectorAll("input[data-code]").forEach(box => {
              box.addEventListener("change", () => {
                translateSettings.doNotTranslate = [...doNotList.querySelectorAll("input[data-code]:checked")].map(b => b.dataset.code);
                saveTranslateSettings();
                doNotRow.lastElementChild.textContent = translateSettings.doNotTranslate.map(languageName).join(", ") + " ›";
              });
            });
            modalEl.querySelector("#translate-entire").addEventListener("change", (e) => {
              translateSettings.entireChats = e.target.checked;
              saveTranslateSettings();
            });

            modalEl.querySelectorAll(".lang-item-row[data-loc]").forEach(row => {
              row.addEventListener("click", (e) => {
                if (e.target.closest(".del-custom-lang")) return;
                const loc = row.dataset.loc;
                if (loc) {
                  setLocale(loc);
                  modalEl.querySelector(".modal-body").innerHTML = renderModalBody();
                  bindEvents();
                }
              });
            });

            modalEl.querySelectorAll(".del-custom-lang").forEach(btn => {
              btn.addEventListener("click", (e) => {
                e.stopPropagation();
                const loc = btn.dataset.del;
                const name = customLocales[loc]?.label || loc;
                if (confirm(t("delete_custom_confirm", { name }))) {
                  delete customLocales[loc];
                  delete I18N[loc];
                  localStorage.setItem("pig_web_custom_locales", JSON.stringify(customLocales));
                  if (currentLocale === loc) setLocale("zh-CN");
                  modalEl.querySelector(".modal-body").innerHTML = renderModalBody();
                  bindEvents();
                }
              });
            });

            const importBtn = modalEl.querySelector("#import-pack-btn");
            const packInput = modalEl.querySelector("#lang-pack-input");
            const exportBtn = modalEl.querySelector("#export-pack-btn");

            if (importBtn && packInput) {
              importBtn.addEventListener("click", () => packInput.click());
              packInput.addEventListener("change", () => {
                if (packInput.files && packInput.files[0]) {
                  importLanguagePackFile(packInput.files[0]);
                  closeFn();
                }
              });
            }

            if (exportBtn) {
              exportBtn.addEventListener("click", () => exportLanguagePack());
            }
          };

          bindEvents();
        }
      });
    }

export { I18N, currentLocale, t, __t, setLocale, applyI18n, onLocaleChanged, loadExtensionLocales, openLanguageModal as openLangModal, openLanguageModal, customLocales, extensionLocales, translateSettings, translateRequest, needsTranslation };
