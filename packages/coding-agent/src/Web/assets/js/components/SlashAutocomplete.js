import { escapeHtml } from "../utils.js";
import { currentLocale } from "../i18n.js";

/**
 * Filtered command list optimized for the Web UI.
 * Pure TUI-only commands (`web`, `hotkeys`, `exit`, `quit`, `label`, `resume`, `copy`, `login`, `logout`)
 * are excluded to keep the list focused, safe, and actionable in a browser.
 */
export const COMMANDS = [
  { name: "memory", descZh: "管理记忆、索引和后台任务", descEn: "Manage memory, indexes and background tasks" },
  { name: "dream", descZh: "让模型整理全局和项目记忆", descEn: "Ask the model to consolidate global and project memory" },
  { name: "tree", descZh: "浏览会话树并切换分支", descEn: "Browse the conversation tree and switch branches" },
  { name: "fork", descZh: "从一条历史提问前分叉，原问题放回输入框", descEn: "Fork before an earlier question and edit it" },
  { name: "clone", descZh: "复制当前分支到独立会话", descEn: "Copy this branch into a new conversation" },
  { name: "continue", descZh: "继续中断的任务", descEn: "Resume an interrupted run" },
  {
    name: "compact",
    descZh: "压缩会话历史，释放上下文空间",
    descEn: "Summarise the conversation so far to save context",
  },
  {
    name: "export",
    descZh: "导出会话为 HTML、Markdown 或 PR 说明 (/export [md|pr])",
    descEn: "Export conversation as HTML, Markdown, or PR description (/export [md|pr])",
  },
  {
    name: "name",
    descZh: "查看或修改当前会话名称 (/name [新标题])",
    descEn: "Show or set current session title (/name [title])",
  },
  {
    name: "model",
    descZh: "选择模型或指定模型 ID (/model [provider/id])",
    descEn: "Choose a model or switch by ID (/model [provider/id])",
  },
  {
    name: "thinking",
    descZh: "设置深度思考等级 (/thinking [off|low|medium|high])",
    descEn: "Set thinking level (/thinking [off|low|medium|high])",
  },
  {
    name: "service-tier",
    descZh: "设置 OpenAI / Codex 加速模式 (/service-tier [default|fast|ultrafast|priority|flex])",
    descEn: "Set OpenAI / Codex speed tier (/service-tier [default|fast|ultrafast|priority|flex])",
  },
  {
    name: "diff",
    descZh: "查看 Git 工作区代码修改差异 (/diff [--staged])",
    descEn: "Show git working tree changes (/diff [--staged])",
  },
  {
    name: "commit",
    descZh: "确认后暂存并提交全部变更；省略说明时由模型生成 (/commit [说明])",
    descEn: "Confirm and commit all changes. Omit the message to generate it (/commit [message])",
  },
  {
    name: "session",
    descZh: "查看当前会话消耗的 Token 数量与费用",
    descEn: "Show token usage and cost for this session",
  },
  {
    name: "doctor",
    descZh: "系统运行环境与依赖健康体检",
    descEn: "Inspect system health, PHP runtime, binaries, and auth tokens",
  },
  {
    name: "theme",
    descZh: "切换界面配色主题 (/theme [dark|light|labra])",
    descEn: "Switch theme (/theme [dark|light|labra])",
  },
  {
    name: "skills",
    descZh: "查看当前可用的 Agent 技能列表",
    descEn: "List available skills loaded into context",
  },
  {
    name: "tools",
    descZh: "查看模型当前可调用的全部工具列表",
    descEn: "List tools available to the model",
  },
  {
    name: "system-prompt",
    descZh: "查看发给模型的完整系统提示词、工具和技能",
    descEn: "The system prompt, tools and skills the model is given, in full",
  },
  {
    name: "changelog",
    descZh: "查看 pig 版本更新日志",
    descEn: "View pig release changelog",
  },
  {
    name: "reload",
    descZh: "热重载扩展插件、技能与自定义指令",
    descEn: "Reload extensions, skills, commands, and context files",
  },
  {
    name: "bug",
    descZh: "生成错误报告并提交 GitHub Issue (/bug [问题说明])",
    descEn: "Generate bug report and open GitHub issue (/bug [details])",
  },
  {
    name: "new",
    descZh: "在当前目录新开会话标签页",
    descEn: "Open a fresh conversation tab in this directory",
  },
  {
    name: "help",
    descZh: "查看所有指令与快捷键帮助",
    descEn: "Show keys and available commands",
  },
];

/**
 * SlashAutocomplete Component
 *
 * Provides floating auto-completion for slash commands when typing '/'
 * with full keyboard navigation (Up/Down/Enter/Tab/Esc) and fuzzy filtering.
 *
 * The prompt owns key dispatch. Like the TUI editor, hardware Enter completes the command
 * before the caller submits it; Tab and a click only complete it.
 */
export class SlashAutocomplete {
  constructor({ inputElement, anchorElement }) {
    this.input = inputElement;
    this.anchor = anchorElement || inputElement;
    this.isOpen = false;
    this.selectedIndex = 0;
    this.filteredCommands = [];
    this.filteredValue = "";
    this.extraCommands = [];

    this.popup = document.createElement("div");
    this.popup.className = "slash-autocomplete-popup";
    this.popup.style.display = "none";

    document.body.appendChild(this.popup);

    this.bindEvents();
  }

  bindEvents() {
    this.input.addEventListener("input", () => this.handleInput());

    // Close when clicking outside
    document.addEventListener("click", (e) => {
      if (this.isOpen && !this.popup.contains(e.target) && e.target !== this.input) {
        this.close();
      }
    });

    window.addEventListener("resize", () => {
      if (this.isOpen) this.updatePosition();
    });
  }

  handleInput() {
    const val = this.input.value;

    // Check if input starts with slash and has no space yet (or currently editing slash command)
    if (val.startsWith("/") && !val.includes(" ") && !val.includes("\n")) {
      const query = val.slice(1).toLowerCase();
      this.filter(query);
    } else {
      this.close();
    }
  }

  /**
   * The active conversation's own commands — `get_commands`: what its extensions registered, its
   * prompt templates and its `skill:` commands — listed after the built-ins, as the TUI's list
   * has them. A name a built-in already has is the built-in's.
   */
  setExtraCommands(commands) {
    const builtIn = new Set(COMMANDS.map((c) => c.name));
    this.extraCommands = (commands || []).filter((c) => !builtIn.has(c.name));
    if (this.isOpen) this.handleInput();
  }

  filter(query) {
    this.filteredValue = this.input.value;
    this.filteredCommands = [...COMMANDS, ...this.extraCommands].filter((cmd) => {
      if (!query) return true;
      return cmd.name.toLowerCase().includes(query) || this.describe(cmd).toLowerCase().includes(query);
    });

    if (this.filteredCommands.length === 0) {
      this.close();
      return;
    }

    this.selectedIndex = 0;
    this.render();
    this.open();
  }

  describe(cmd) {
    if (cmd.description !== undefined) return cmd.description;
    return currentLocale === "zh-CN" ? cmd.descZh : cmd.descEn;
  }

  render() {
    const isZh = currentLocale === "zh-CN";

    let html = '<div class="slash-popup-list">';
    this.filteredCommands.forEach((cmd, idx) => {
      const isSelected = idx === this.selectedIndex;
      const desc = this.describe(cmd);
      html += `
        <div class="slash-popup-item ${isSelected ? 'active' : ''}" data-index="${idx}">
          <span class="slash-item-name">/${escapeHtml(cmd.name)}</span>
          <span class="slash-item-desc">${escapeHtml(desc)}</span>
        </div>
      `;
    });
    html += '</div>';

    const hintText = isZh ? "↑↓ 选择 · Enter 执行 · Tab 补全 · Esc 关闭" : "↑↓ Navigate · Enter Run · Tab Complete · Esc Close";
    html += `<div class="slash-popup-hint">${escapeHtml(hintText)}</div>`;

    this.popup.innerHTML = html;

    this.popup.querySelectorAll(".slash-popup-item").forEach((el) => {
      el.addEventListener("mouseenter", () => {
        const idx = Number(el.dataset.index);
        this.setSelectedIndex(idx, false);
      });
      el.addEventListener("click", (e) => {
        e.preventDefault();
        e.stopPropagation();
        const idx = Number(el.dataset.index);
        this.selectCommand(this.filteredCommands[idx]);
      });
    });
  }

  isCurrent() {
    // Programmatic draft changes do not fire input; never apply the previous draft's suggestion.
    if (this.isOpen && this.input.value !== this.filteredValue) this.close();
    return this.isOpen;
  }

  handleKeyDown(e) {
    if (e.shiftKey || e.altKey || e.ctrlKey || e.metaKey || !this.isCurrent()) return;
    if (e.key === "ArrowDown") {
      e.preventDefault();
      this.setSelectedIndex((this.selectedIndex + 1) % this.filteredCommands.length, true);
    } else if (e.key === "ArrowUp") {
      e.preventDefault();
      this.setSelectedIndex((this.selectedIndex - 1 + this.filteredCommands.length) % this.filteredCommands.length, true);
    } else if (e.key === "Enter" || e.key === "Tab") {
      if (e.key === "Tab") e.preventDefault();
      this.selectCommand(this.filteredCommands[this.selectedIndex]);
    } else if (e.key === "Escape") {
      e.preventDefault();
      this.close();
    }
  }

  setSelectedIndex(index, scrollTo) {
    this.selectedIndex = index;
    const items = this.popup.querySelectorAll(".slash-popup-item");
    items.forEach((el, idx) => {
      el.classList.toggle("active", idx === index);
    });

    if (scrollTo && items[index]) {
      items[index].scrollIntoView({ block: "nearest" });
    }
  }

  selectCommand(cmd) {
    if (!cmd || !this.isCurrent()) return;
    const completion = `/${cmd.name} `;
    this.input.value = completion;
    this.input.focus();
    this.input.selectionStart = this.input.selectionEnd = completion.length;
    this.close();
  }

  updatePosition() {
    const rect = this.anchor.getBoundingClientRect();
    const margin = 8;
    this.popup.style.left = `${Math.max(16, rect.left)}px`;
    this.popup.style.bottom = `${window.innerHeight - rect.top + margin}px`;
    this.popup.style.width = `${Math.min(520, Math.max(340, rect.width))}px`;
  }

  open() {
    this.updatePosition();
    this.popup.style.display = "flex";
    this.isOpen = true;
  }

  close() {
    this.popup.style.display = "none";
    this.isOpen = false;
  }

  destroy() {
    this.popup.remove();
  }
}
